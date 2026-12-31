<?php
/**
 * Every writer of a sealed credential seals it (#3156).
 *
 * A static check of the source, for the write sites:
 *
 *   - FOGController::save() seals a dirty sealed field, on a new row and on an
 *     edit, and compares the opened stored value so an unchanged value is not
 *     rewritten
 *   - FOGManagerController::update() and insertBatch() seal the sealed columns
 *   - setSetting(), Setting::save() (through the sealed field), the generated
 *     secret and ETag::key() seal or never replace a sealed value
 *   - the settings page masks every key of StoredSecret::SETTINGS, keeps the
 *     stored value when the mask comes back, and turns a seal() refusal into
 *     a normal save error
 *   - NodeCreds seals a new node key, NodeRegisterEndpoint compares the opened
 *     password in PHP and writes it sealed, bin/fog-node-key.php --set seals
 *   - no SQL compares a sealed column by equality (the seal has a random IV)
 *
 * Usage: php tests/stored-secret-write-paths.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web/src';
$read = function (string $path): string {
    return (string)file_get_contents($path);
};

$ctl = $read($web . '/Base/FOGController.php');
$t->check(
    'save() seals on an edit and on a new row',
    2 === substr_count(
        $ctl,
        '$val = StoredSecret::sealFor($this->databaseTable, $column, $val);'
    )
);
$t->check(
    'save() binds sealed text a caller holds, not the empty value it opens to',
    false !== strpos($ctl, '$held = trim((string)($this->data[$key] ?? \'\'));')
);
$t->check(
    'save() compares the opened stored value',
    false !== strpos($ctl, 'StoredSecret::open($this->original[$key])')
);

$mgr = $read($web . '/Base/FOGManagerController.php');
$t->check(
    'update() seals through sealForField()',
    // #3216 keeps the trimmed plain value beside it, for the webhook event's
    // changed-only check.
    false !== strpos($mgr, '$plainVals[$field] = self::_trimValue($value);')
    && false !== strpos($mgr, '$this->sealForField($field, $plainVals[$field])')
);
$t->check(
    'insertBatch() seals the sealed positions',
    false !== strpos($mgr, 'isset($sealedAt[$i])')
    && false !== strpos($mgr, 'StoredSecret::sealFor(')
);

$base = $read($web . '/Base/FOGBase.php');
$t->check(
    'setSetting() seals a key of StoredSecret::SETTINGS',
    1 === preg_match('/function setSetting\(.*?StoredSecret::isSecretSetting\(\$key\).*?StoredSecret::seal\(\$value, \$key\)/s', $base)
);
$t->check(
    'generatedSecret() seals the candidate before the INSERT',
    1 === preg_match('/INSERT IGNORE INTO `globalSettings`.*?StoredSecret::seal\(\$candidate, \$key\).*?forgetSetting\(\$key\)/s', $base)
);

$setting = $read($web . '/Items/Setting.php');
$t->check(
    'Setting::save() seals through the sealed field, and has no seal of its own',
    false !== strpos($setting, 'function _isSealedField')
    && false === strpos($setting, 'StoredSecret::seal(')
);

$etag = $read($web . '/Router/ETag.php');
$t->check(
    'ETag::key() checks the stored text before it makes a key',
    1 === preg_match('/StoredSecret::isSealed\(trim\(\$raw\)\).*?\(new Setting\(\)\)/s', $etag)
);

$page = $read($web . '/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page masks every key of StoredSecret::SETTINGS',
    false !== strpos($page, 'if (StoredSecret::isSecretSetting($row[\'settingKey\'])) {')
);
$t->check(
    'a posted mask keeps the stored value',
    1 === preg_match('/StoredSecret::isSecretSetting\(\$name\)\s*&& preg_match\(\'\/\^\\\\\*\{32\}\$\/\'/', $page)
);
$t->check(
    'the settings page seals before it batches the row',
    1 === preg_match('/StoredSecret::seal\(\(string\)\$set, \(string\)\$name\).*?\$items\[\] = \[/s', $page)
);
$t->check(
    'and a seal() refusal is a normal save error',
    false !== strpos($page, 'catch (\InvalidArgumentException $e) {')
    && false !== strpos($page, 'throw new \Exception($name . \' \' . $e->getMessage());')
);
$t->check(
    'the old unmasking of the two keys is gone',
    false === strpos($page, "case 'FOG_AD_DEFAULT_PASSWORD':")
);

$creds = $read($web . '/Net/NodeCreds.php');
$t->check(
    'NodeCreds seals a new node key',
    false !== strpos($creds, 'StoredSecret::seal($candidate, ')
);
$reg = $read($web . '/Net/NodeRegisterEndpoint.php');
$t->check(
    'NodeRegisterEndpoint compares the opened password in PHP',
    false !== strpos($reg, 'StoredSecret::open($storedPass) === $pass')
);
$t->check(
    'and writes it sealed, with no SQL compare of the password text',
    false !== strpos($reg, 'StoredSecret::seal($pass, ')
    && false === strpos($reg, '`ngmPass` <> ?')
);
$key = $read($root . '/bin/fog-node-key.php');
$t->check(
    'fog-node-key.php --set seals and reads back the opened value',
    false !== strpos($key, '$stored = $sealer::seal($set);')
    && false !== strpos($key, '$landed = trim((string)$sealer::open($landed));')
);

// No SQL equality on a sealed column: the seal has a random IV, so it never
// matches after the sweep. A WHERE on the empty value is safe.
$columns = ['hostSecToken', 'hostSecTokenPrev', 'hostPubKey', 'hostADPass', 'hostADPassLegacy',
    'hostProductKey', 'ngmPass', 'ngmKey'];
$bad = [];
$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($root . '/packages/web', \FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    $path = (string)$file;
    if ('php' !== $file->getExtension()
        || false !== strpos($path, '/commons/schema')
        || false !== strpos($path, '/lib/plugins/')
        || false !== strpos($path, '/Util/StoredSecret.php')
        || false !== strpos($path, '/Db/NodeReadSchema.php')
    ) {
        continue;
    }
    $text = (string)file_get_contents($path);
    // A SET assignment is a write. BINARY col = ? is the compare-and-set on
    // the stored text that was just read, which a seal matches exactly.
    $text = (string)preg_replace('/SET\\s+`?\\w+`?\\s*=\\s*\\?(?:\\s*,\\s*`?\\w+`?\\s*=\\s*\\?)*/i', 'SET', $text);
    $text = (string)preg_replace('/BINARY\\s+`?\\w+`?\\s*=\\s*\\?/i', 'BINARY', $text);
    foreach ($columns as $column) {
        // =, LIKE against a bound value or a printf slot, and <> or != against
        // a bound value. The old NodeRegisterEndpoint compared with
        // `ngmPass` <> ?, which a pattern for = and LIKE alone did not see.
        // A <> %s slot is the empty-value test (escape('')), which is safe.
        if (preg_match('/`?' . $column . '`?\\s*(?:(?:=|LIKE)\\s*(?:\\?|:\\w|%s)|(?:<>|!=)\\s*(?:\\?|:\\w))/i', $text)) {
            $bad[] = substr($path, strlen($root) + 1) . ': ' . $column;
        }
    }
}
// The canary is an internal setting: not an editable field on FOG
// Configuration, and not offered over REST.
$cfg = $read($web . '/Pages/FOGConfigurationPage.php');
$t->check(
    'FOG Configuration skips the canary row',
    1 === preg_match(
        '/\$row\[\'settingKey\'\] === StoredSecret::CANARY_SETTING\)\s*\{\s*continue;/',
        $cfg
    )
);
$route = fogRouteSource();
$t->check(
    'the canary is a sensitive setting for REST',
    false !== strpos($route, "'FOG_STORED_SECRET_CHECK',")
    && false !== strpos(
        $read($web . '/Util/StoredSecret.php'),
        "CANARY_SETTING = 'FOG_STORED_SECRET_CHECK'"
    )
);
// The notice (#3974) rests on the canary, so a server whose only sealed
// values are a plugin's still warns, and it scans no column.
$notices = $read($web . '/Util/Notices.php');
$t->check(
    'the stored key notice rests on the canary row',
    false !== strpos($notices, 'StoredSecret::hasCanary()')
    && false === strpos($notices, 'StoredSecret::COLUMNS')
);
// A sweep, a deploy and a plugin install seal quietly; none repeats the
// try/catch of its own.
$updater = $read($web . '/Pages/SchemaUpdaterPage.php');
$plugin = $read($web . '/Items/Plugin.php');
$t->check(
    'the deploy, the plugin install and the step use sweepQuietly()',
    2 === substr_count($updater, 'StoredSecret::sweepQuietly(')
    && 2 === substr_count($plugin, 'StoredSecret::sweepQuietly(')
    && false !== strpos($read($root . '/packages/web/commons/schema-named/gh3156-seal-stored-secrets.php'), 'sweepQuietly(')
);
// One list of sealed columns: the models' $sealedFields.
$t->check(
    'StoredSecret derives the core sweep targets from the models',
    false === strpos($read($web . '/Util/StoredSecret.php'), 'const COLUMNS')
    && false !== strpos($read($web . '/Util/StoredSecret.php'), 'const CORE_CLASSES')
);
$t->check('no SQL filters on a sealed column by equality' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''), [] === $bad);

$t->finish();
