<?php
/**
 * Stored credentials are sealed on every write path and open on every read (#3156).
 *
 * Runs the real classes against a real database, with a key file this test
 * owns:
 *
 *   - FOGController::save() seals a sealed field on a new row and on an edit,
 *     and get() opens it. A save that changes nothing does not rewrite it.
 *     A sealed value of another server fails the save and writes nothing.
 *   - FOGManagerController::update() and insertBatch() seal the sealed columns.
 *   - setSetting(), Setting::save() and the generated secret seal a secret
 *     setting, and getSetting() opens it. The settings cache keeps the sealed
 *     form.
 *   - NodeCreds writes a new node key sealed and hands the node the plain key.
 *   - NodeRegisterEndpoint compares the opened password and writes it sealed.
 *   - ETag::key() never replaces a sealed key it cannot open.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The rig makes the scratch database, named per run with getmypid(), and
 * drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/stored-secret-write-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Setting;
use FOG\Items\StorageNode;
use FOG\Managers\HostManager;
use FOG\Net\NodeCreds;
use FOG\Net\NodeRegisterEndpoint;
use FOG\Router\ETag;
use FOG\Util\StoredSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP stored secret write DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// Before boot, so init.php's own default does not take the name.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-stored-write-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
mkdir($keyDir, 0700, true);
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('stsecret');
$t = new FogChecks();

$cls = StoredSecret::class;
// A process keeps what it opened. The test changes keys, so it clears that.
$reset = function () use ($cls) {
    FogTestHarness::setStatic($cls, 'opened', []);
    FogTestHarness::setStatic($cls, 'usable', false);
    FogTestHarness::setStatic($cls, 'logged', []);
    StoredSecret::useCanary('');
};
$reset();

/**
 * One stored value, as the database holds it.
 */
$raw = function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
};

// ------------------------------------------------------------------ a model

$host = new Host();
$host->set('name', 'sealhost1')->set('ADPass', 'ad-pass-1')->set('productKey', 'KEY-1');
$t->check('a new host saves', false !== $host->save());
$id = (int)$host->get('id');
$stored = (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$id]);
$t->check('a new row stores ADPass sealed', StoredSecret::isSealed($stored));
$t->check(
    'a new row stores productKey sealed',
    StoredSecret::isSealed((string)$raw('SELECT hostProductKey FROM hosts WHERE hostID = ?', [$id]))
);
$t->check('the stored text is not the value', false === strpos($stored, 'ad-pass-1'));

$load = new Host($id);
$t->check('get() opens a sealed field', 'ad-pass-1' === $load->get('ADPass'));
$whole = $load->get();
$t->check('the whole-row get() stays sealed', StoredSecret::isSealed((string)$whole['ADPass']));
$t->check('a field nobody sealed reads as it is', 'sealhost1' === $load->get('name'));

// An edit seals; an edit that changes nothing does not rewrite.
$load->set('ADPass', 'ad-pass-2');
$t->check('an edit saves', false !== $load->save());
$stored2 = (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$id]);
$t->check('an edit stores a new sealed value', StoredSecret::isSealed($stored2) && $stored2 !== $stored);
$t->check('and it reads back', 'ad-pass-2' === (new Host($id))->get('ADPass'));
$again = new Host($id);
$again->set('ADPass', 'ad-pass-2');
$again->save();
$t->check(
    'a save of the same value does not rewrite the stored text',
    $stored2 === (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$id])
);

// A sealed value of another server fails the save.
$foreign = $stored2;
$newKey = bin2hex(random_bytes(32));
$oldKey = (string)file_get_contents($keyFile);
file_put_contents($keyFile, $newKey . "\n");
$reset();
$t->check('under another key the field reads as an empty string', '' === (new Host($id))->get('ADPass'));
$bad = new Host($id);
$bad->set('ADPass', $foreign);
$t->check('a value sealed under another key fails the save', false === $bad->save());
$t->check(
    'and nothing is written',
    $stored2 === (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$id])
);
file_put_contents($keyFile, $oldKey);
$reset();

// A column too narrow for the sealed text (an un-upgraded VARCHAR) keeps the
// plain value, logs once, and never raises 1406.
$pdo->exec("ALTER TABLE hosts MODIFY hostPubKey varchar(40) NOT NULL DEFAULT ''");
$narrow = new Host($id);
$narrow->set('pub_key', 'narrow-key');
$t->check('a save into a column too narrow for the sealed text succeeds', false !== $narrow->save());
$t->check(
    'and the value stays plain',
    'narrow-key' === (string)$raw('SELECT hostPubKey FROM hosts WHERE hostID = ?', [$id])
);
$t->check(
    'and logs it once',
    isset(FogTestHarness::getStatic($cls, 'logged')['width-hosts-hostPubKey'])
);
// NULL, not NOT NULL: MySQL 8.0.13 takes no literal TEXT default, and a NOT
// NULL column without one fails the insertBatch below in strict mode.
$pdo->exec('ALTER TABLE hosts MODIFY hostPubKey longtext NULL');
$wide = new Host($id);
$wide->set('pub_key', 'wide-key');
$wide->save();
$t->check(
    'in a column wide enough, the same save seals it',
    StoredSecret::isSealed((string)$raw('SELECT hostPubKey FROM hosts WHERE hostID = ?', [$id]))
);

// ------------------------------------------------------------------ managers

(new HostManager())->update(['id' => [$id]], '', ['ADPass' => 'ad-mass', 'sec_tok' => 'tok-mass']);
$t->check(
    'update() seals ADPass',
    StoredSecret::isSealed((string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$id]))
);
$t->check(
    'update() seals sec_tok',
    StoredSecret::isSealed((string)$raw('SELECT hostSecToken FROM hosts WHERE hostID = ?', [$id]))
);
$t->check('and get() reads them open', 'tok-mass' === (new Host($id))->get('sec_tok'));
(new HostManager())->update(['id' => [$id]], '', ['sec_tok' => '']);
$t->check('update() leaves an empty value empty', '' === (string)$raw('SELECT hostSecToken FROM hosts WHERE hostID = ?', [$id]));
(new HostManager())->insertBatch(['name', 'ADPass'], [['sealhost2', 'ad-batch']]);
$t->check(
    'insertBatch() seals ADPass',
    StoredSecret::isSealed((string)$raw("SELECT hostADPass FROM hosts WHERE hostName = 'sealhost2'"))
);

// -------------------------------------------------------------- storage node

// Untyped: other tests declare a stub StorageNode that phpstan also sees.
/** @var \FOG\Base\FOGController $node */
$node = (new \ReflectionClass(StorageNode::class))->newInstance();
$node->set('name', 'sealnode')->set('ip', '10.9.9.9')->set('path', '/images')
    ->set('ftppath', '/images')->set('user', 'u')->set('pass', 'node-pass')
    ->set('key', 'node-key')->set('storagegroupID', 1);
$node->save();
$nid = (int)$node->get('id');
$t->check('a node saves', $nid > 0);
$t->check(
    'a node stores pass and key sealed',
    StoredSecret::isSealed((string)$raw('SELECT ngmPass FROM nfsGroupMembers WHERE ngmID = ?', [$nid]))
    && StoredSecret::isSealed((string)$raw('SELECT ngmKey FROM nfsGroupMembers WHERE ngmID = ?', [$nid]))
);
$t->check('and reads them open', 'node-pass' === (new StorageNode($nid))->get('pass'));

// ------------------------------------------------------------------ settings

$pdo->exec(
    "INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory)"
    . " VALUES ('FOG_PROXY_PASSWORD', 'd', '', 'Proxy'), ('FOG_TFTP_FTP_PASSWORD', 'd', 'legacy-plain', 'TFTP'),"
    . " ('FOG_NOT_SECRET', 'd', '', 'X')"
);
FOGBase::clearSettingsCache();
$t->check('a plain value in a secret setting reads as it is', 'legacy-plain' === FOGBase::getSetting('FOG_TFTP_FTP_PASSWORD'));
$t->check('setSetting() answers true', true === FOGBase::setSetting('FOG_PROXY_PASSWORD', 'proxy-pw'));
$t->check(
    'setSetting() stores a secret setting sealed',
    StoredSecret::isSealed((string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_PROXY_PASSWORD'"))
);
$t->check('getSetting() opens it', 'proxy-pw' === FOGBase::getSetting('FOG_PROXY_PASSWORD'));
$cached = FogTestHarness::getStatic(FOGBase::class, '_settingsCache');
$t->check(
    'the settings cache keeps the sealed form',
    StoredSecret::isSealed((string)($cached['FOG_PROXY_PASSWORD']['value'] ?? ''))
);
$both = FOGBase::getSetting(['FOG_PROXY_PASSWORD', 'FOG_NOT_SECRET']);
$t->check('the array form opens it too', 'proxy-pw' === $both[0]);
FOGBase::setSetting('FOG_NOT_SECRET', 'plain-value');
$t->check(
    'setSetting() leaves another setting as it is',
    'plain-value' === (string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_NOT_SECRET'")
);

$sid = (int)$raw("SELECT settingID FROM globalSettings WHERE settingKey = 'FOG_TFTP_FTP_PASSWORD'");
$setting = new Setting($sid);
$t->check('Setting::get(value) opens by name', 'legacy-plain' === $setting->get('value'));
$setting->set('value', 'tftp-new');
$t->check('Setting::save() saves', false !== $setting->save());
$t->check(
    'and stores the value sealed',
    StoredSecret::isSealed((string)$raw('SELECT settingValue FROM globalSettings WHERE settingID = ?', [$sid]))
);
$t->check('and it reads back', 'tftp-new' === (new Setting($sid))->get('value'));

// The generated secret: sealed in the row, plain from the reader.
FOGBase::clearSettingsCache();
$apiKey = FOGBase::nodeApiKey();
$t->check('the generated node key is 64 hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', $apiKey));
$t->check(
    'and the row holds it sealed',
    StoredSecret::isSealed((string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_NODE_API_KEY'"))
);
FOGBase::clearSettingsCache();
$t->check('and a second read gives the same key', $apiKey === FOGBase::nodeApiKey());

// ETag: a sealed key that does not open is never replaced.
FOGBase::clearSettingsCache();
$etag = ETag::key();
$etagStored = (string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_API_ETAG_KEY'");
$t->check('the ETag key is stored sealed', StoredSecret::isSealed($etagStored));
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
$reset();
FOGBase::clearSettingsCache();
FogTestHarness::setStatic(ETag::class, '_key', null);
ETag::key();
$t->check(
    'a sealed ETag key that does not open is not replaced',
    $etagStored === (string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_API_ETAG_KEY'")
);
file_put_contents($keyFile, $oldKey);
$reset();
FOGBase::clearSettingsCache();

// ------------------------------------------------------------- raw SQL sites

$pdo->exec("UPDATE nfsGroupMembers SET ngmKey = '' WHERE ngmID = " . $nid);
$res = NodeCreds::run(['op' => 'nodeCreds'], [$nid]);
$nodeKey = (string)($res['creds']['nodes'][(string)$nid]['key'] ?? '');
$t->check('NodeCreds makes a node key and hands over the plain one', 1 === preg_match('/^[0-9a-f]{64}$/', $nodeKey));
$t->check(
    'and stores it sealed',
    StoredSecret::isSealed((string)$raw('SELECT ngmKey FROM nfsGroupMembers WHERE ngmID = ?', [$nid]))
);
$res2 = NodeCreds::run(['op' => 'nodeCreds'], [$nid]);
$t->check('a second request returns the same key', $nodeKey === ($res2['creds']['nodes'][(string)$nid]['key'] ?? ''));
$t->check('and signing reads the opened key', $nodeKey === FOGBase::nodeSigningKeyFor('10.9.9.9'));

$pass = new \ReflectionMethod(NodeRegisterEndpoint::class, '_nodePass');
$pass->setAccessible(true);
$r = $pass->invoke(null, ['ip' => '10.9.9.9', 'user' => 'u', 'pass' => 'node-pass'], '10.9.9.9');
$t->check('a node password equal to the opened one is no change', [200, false] === $r);
$r = $pass->invoke(null, ['ip' => '10.9.9.9', 'user' => 'u', 'pass' => 'node-pass-2'], '10.9.9.9');
$t->check('a new node password is a change', [200, true] === $r);
$t->check(
    'and is stored sealed',
    StoredSecret::isSealed((string)$raw('SELECT ngmPass FROM nfsGroupMembers WHERE ngmID = ?', [$nid]))
    && 'node-pass-2' === (new StorageNode($nid))->get('pass')
);

$t->finish();
