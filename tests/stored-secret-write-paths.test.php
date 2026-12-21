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

$t = new FogChecks();
$root = dirname(__DIR__);
$web = $root . '/packages/web/src';
$read = function (string $path): string {
    return (string)file_get_contents($path);
};

$ctl = $read($web . '/Base/FOGController.php');
$t->check(
    'save() seals on an edit and on a new row',
    2 === substr_count($ctl, '$val = StoredSecret::seal($val);')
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
    false !== strpos($mgr, '$this->sealForField($field, self::_trimValue($value))')
);
$t->check(
    'insertBatch() seals the sealed positions',
    false !== strpos($mgr, 'isset($sealedAt[$i])')
    && false !== strpos($mgr, 'StoredSecret::seal($val)')
);

$base = $read($web . '/Base/FOGBase.php');
$t->check(
    'setSetting() seals a key of StoredSecret::SETTINGS',
    1 === preg_match('/function setSetting\(.*?in_array\(\$key, StoredSecret::SETTINGS, true\).*?StoredSecret::seal\(\$value\)/s', $base)
);
$t->check(
    'generatedSecret() seals the candidate before the INSERT',
    1 === preg_match('/INSERT IGNORE INTO `globalSettings`.*?StoredSecret::seal\(\$candidate\).*?forgetSetting\(\$key\)/s', $base)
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
    false !== strpos($page, 'case (in_array($row[\'settingKey\'], StoredSecret::SETTINGS, true)):')
);
$t->check(
    'a posted mask keeps the stored value',
    1 === preg_match('/in_array\(\$name, StoredSecret::SETTINGS, true\)\s*&& preg_match\(\'\/\^\\\\\*\{32\}\$\/\'/', $page)
);
$t->check(
    'the settings page seals before it batches the row',
    1 === preg_match('/StoredSecret::seal\(\(string\)\$set\).*?\$items\[\] = \[/s', $page)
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
    false !== strpos($creds, 'StoredSecret::seal($candidate)')
);
$reg = $read($web . '/Net/NodeRegisterEndpoint.php');
$t->check(
    'NodeRegisterEndpoint compares the opened password in PHP',
    false !== strpos($reg, 'StoredSecret::open($storedPass) === $pass')
);
$t->check(
    'and writes it sealed, with no SQL compare of the password text',
    false !== strpos($reg, 'StoredSecret::seal($pass)')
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
        if (preg_match('/`?' . $column . '`?\\s*(?:=|LIKE)\\s*(?:\\?|:\\w|%s)/i', $text)) {
            $bad[] = substr($path, strlen($root) + 1) . ': ' . $column;
        }
    }
}
$t->check('no SQL filters on a sealed column by equality' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''), [] === $bad);

$t->finish();
