<?php
/**
 * The entity tag is keyed (phase 4, item A, security review finding).
 *
 * THE RISK. ETag::forEntity() hashes every STORED field, including the ones the
 * response strips: a storage node's `pass`, a host's ADPass and productKey, an
 * LDAP bind password. With a bare sha256 the tag of the row was public, so a
 * reader could compute the tag for a guessed password and compare it with the
 * tag the API sent: an offline guess oracle. The fix keys the tag with a
 * per-install secret (FOG_API_ETAG_KEY, generated on first use) and keeps
 * every stored field in the input, so a concurrent change to a hidden field
 * still fails If-Match.
 *
 * This test boots FOG in this process against a real scratch database
 * (tests/lib/api-write-safety-db.php) and calls ETag::forEntity() with an
 * entity whose row it controls, so the unkeyed formula can be computed here
 * and compared. The router-level cases (the key never reaches the settings
 * API) are in tests/api-etag.test.php.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-etag-key.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api etag key: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\ETag;
use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('api-etag-key');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

/**
 * An entity that answers get() with a row the test chose.
 */
class EtagKeyStubEntity
{
    private $_row;

    public function __construct(array $row)
    {
        $this->_row = $row;
    }

    public function get()
    {
        return $this->_row;
    }
}
$fields = ['id', 'name', 'pass'];
$entity = static function ($pass) {
    return new EtagKeyStubEntity(['id' => '3', 'name' => 'node1', 'pass' => $pass]);
};
$row = static function ($pass) {
    return json_encode(
        ['id' => '3', 'name' => 'node1', 'pass' => $pass],
        JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    );
};
$stored = static function () use ($pdo) {
    $s = $pdo->prepare("SELECT `settingValue`, `settingDesc`, `settingCategory` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
    $s->execute();

    return $s->fetch(\PDO::FETCH_ASSOC);
};

// The key is generated on first use and saved as an API System setting.
$t->check('no key exists before the first tag', false === $stored());
$tag = ETag::forEntity($entity('hunter2'), $fields);
$saved = $stored();
$t->check('the first tag saved FOG_API_ETAG_KEY', is_array($saved));
$key = (string)($saved['settingValue'] ?? '');
$t->check('the key is 64 hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', $key));
$t->check('the key is in the API System category', 'API System' === ($saved['settingCategory'] ?? ''));
$t->check(
    'the key description says do not edit and what a change does',
    'Auto-generated key for API ETags. Do not edit; changing it only invalidates outstanding ETags.' === ($saved['settingDesc'] ?? '')
);
$t->check('the key is not FOG_NODE_SECRET and the two are not shared', 0 === (int)$pdo->query("SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'FOG_NODE_SECRET'")->fetchColumn());
$t->check('the tag is 32 hex characters in quotes', 1 === preg_match('/^"[0-9a-f]{32}"$/', $tag));
$t->check('a second tag in the request reuses the key', $tag === ETag::forEntity($entity('hunter2'), $fields) && $key === (string)$stored()['settingValue']);
$t->check('ETag::key() returns the stored key', $key === ETag::key());
$t->check('a second key is never created', 1 === (int)$pdo->query("SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'")->fetchColumn());

// The tag is the HMAC of the stored row under that key.
$expected = '"' . substr(hash_hmac('sha256', $row('hunter2'), $key), 0, 32) . '"';
$t->check('the tag is the first 32 hex of HMAC-SHA256(row, key)', $expected === $tag);

// Not computable without the key: the old unkeyed formula no longer matches,
// so a guess at the stored password cannot be confirmed from the tag.
$unkeyed = static function ($pass) use ($row) {
    return '"' . substr(hash('sha256', $row($pass)), 0, 32) . '"';
};
$t->check('the tag is not the unkeyed sha256 of the row', $unkeyed('hunter2') !== $tag);
$t->check('a RIGHT password guess, tagged the old way, does not equal the tag', $unkeyed('hunter2') !== ETag::forEntity($entity('hunter2'), $fields));
$t->check('a wrong guess is not distinguishable: neither old-way tag equals it', $unkeyed('hunter3') !== $tag && $unkeyed('hunter2') !== $tag);
$t->check('the tag is not the HMAC under another key (it is keyed with this install\'s key)', '"' . substr(hash_hmac('sha256', $row('hunter2'), str_repeat('0', 64)), 0, 32) . '"' !== $tag);
$t->check('the tag is not keyed with the empty string', '"' . substr(hash_hmac('sha256', $row('hunter2'), ''), 0, 32) . '"' !== $tag);

// A hidden field still decides the tag: a change to it fails If-Match.
$other = ETag::forEntity($entity('hunter3'), $fields);
$t->check('two rows identical except a hidden field have different tags', $other !== $tag);
$t->check('the same row has the same tag', $tag === ETag::forEntity($entity('hunter2'), $fields));
// A field outside the declared fields is not part of the row.
$t->check('a field that is not declared is not hashed', $tag === ETag::forEntity(new EtagKeyStubEntity(['id' => '3', 'name' => 'node1', 'pass' => 'hunter2', 'extra' => 'x']), $fields));

// A cursor key lasts. It is the tag key, and stays one key when that one is
// sealed and does not open.
$t->check('the lasting key is the tag key', $key === ETag::lastingKey());
$next = static function () {
    FogTestHarness::setStatic('FOG\Router\ETag', '_key', null);
    FogTestHarness::setStatic('FOG\Router\ETag', '_sealed', null);
    \FOG\Base\FOGBase::clearSettingsCache();
};
$pdo->prepare("UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = 'FOG_API_ETAG_KEY'")->execute([\FOG\Util\StoredSecret::PREFIX . str_repeat('0', 32) . '|' . str_repeat('ab', 32)]);
$next();
$one = [ETag::key(), ETag::lastingKey()];
$next();
$two = [ETag::key(), ETag::lastingKey()];
$t->check('a sealed key that does not open gives a new tag key in each request', $one[0] !== $two[0]);
$t->check('and one lasting key', $one[1] === $two[1] && 64 === strlen($one[1]));
$next();

// A key that changes invalidates tags and nothing else.
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '" . str_repeat('a', 64) . "' WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
FogTestHarness::setStatic('FOG\Router\ETag', '_key', null);
\FOG\Base\FOGBase::clearSettingsCache();
$t->check('a changed key gives another tag for the same row', ETag::forEntity($entity('hunter2'), $fields) !== $tag);

// The setting is kept out of every place a credential setting is kept out of.
$t->check('the settings API treats the key as sensitive', Route::isSensitiveSetting('FOG_API_ETAG_KEY'));
$masked = Route::maskSensitiveSetting(['name' => 'FOG_API_ETAG_KEY', 'value' => $key, 'description' => 'd']);
$t->check('the settings API drops its value and keeps its name', !array_key_exists('value', $masked) && 'FOG_API_ETAG_KEY' === $masked['name']);
$t->check('the settings disk cache never holds it', true === FogTestHarness::callStatic('FOGBase', '_isSensitiveSettingKey', ['FOG_API_ETAG_KEY']));
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders the key as a mask and keeps it when the mask comes back',
    // Every key of StoredSecret::SETTINGS renders as the mask (#3156), and a
    // posted mask keeps the stored value.
    in_array('FOG_API_ETAG_KEY', (array)(new \ReflectionClassConstant(\FOG\Util\StoredSecret::class, 'SETTINGS'))->getValue(), true)
    && in_array('FOG_AD_DEFAULT_PASSWORD', (array)(new \ReflectionClassConstant(\FOG\Util\StoredSecret::class, 'SETTINGS'))->getValue(), true)
    && 1 === substr_count($page, "if (StoredSecret::isSecretSetting(\$row['settingKey'])) {")
    && 1 === substr_count($page, "preg_match('/^\\*{32}\$/', (string)(\$set ?? ''))")
);

$t->finish();
