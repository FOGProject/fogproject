<?php
/**
 * Every reader of a sealed credential opens it first (#3156).
 *
 * A static check of the source. The reader sites are:
 *
 *   - FOGBase::decodeStoredText() opens before it decodes
 *   - FOGBase::getSetting() opens the keys of StoredSecret::SETTINGS, in the
 *     string and the array form, and the cache keeps the stored form
 *   - FOGController::get($key) opens the fields of $sealedFields and never
 *     writes the opened value into $this->data; info() logs [sealed]
 *   - Setting names its value as a sealed field by the row's own name
 *   - Route::getList() and Route::getItem() open the class's sealed fields
 *   - the raw SQL readers: the node signing keys, NodeCreds, the Product
 *     Keys report, bin/fog-node-key.php --show
 *   - Host and StorageNode name their sealed fields, and each name is a key
 *     of $databaseFields
 *
 * Usage: php tests/stored-secret-readers.test.php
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

/**
 * The text of one method, from its signature to the next method.
 */
$method = function (string $file, string $name): string {
    $src = (string)file_get_contents($file);
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\(.*?(?=\n    (?:public|protected|private)[^\n]*function |\n}\s*$)/s',
        $src,
        $m
    )) {
        return '';
    }
    return $m[0];
};
$read = function (string $path): string {
    return (string)file_get_contents($path);
};

$base = $web . '/Base/FOGBase.php';
$decode = $method($base, 'decodeStoredText');
$t->check(
    'decodeStoredText() opens before aesdecrypt()',
    false !== strpos($decode, 'StoredSecret::open(')
    && strpos($decode, 'StoredSecret::open(') < strpos($decode, 'aesdecrypt(')
);

$get = $method($base, 'getSetting');
$t->check(
    'getSetting() opens through _openSetting() in the string form',
    1 === preg_match('/is_string\(\$key\)\) \{\s*return isset\(self::\$_settingsCache\[\$key\]\)\s*\? self::_openSetting\(\$key,/', $get)
);
$t->check(
    'getSetting() opens through _openSetting() in the array form',
    false !== strpos($get, 'self::_openSetting($k, self::$_settingsCache[$k][\'value\'])')
);
$t->check(
    'the cache is filled with the stored form',
    false === strpos($get, 'StoredSecret::open')
);
$open = $method($base, '_openSetting');
$t->check(
    '_openSetting() opens only the keys of StoredSecret::SETTINGS',
    false !== strpos($open, 'in_array($key, StoredSecret::SETTINGS, true)')
    && false !== strpos($open, 'StoredSecret::open($value)')
);

$ctl = $read($web . '/Base/FOGController.php');
$ctlGet = $method($web . '/Base/FOGController.php', 'get');
$t->check('FOGController declares $sealedFields', 1 === preg_match('/protected \$sealedFields = \[\];/', $ctl));
$t->check(
    'FOGController::get() opens a sealed field',
    false !== strpos($ctlGet, 'StoredSecret::open($retVal)')
);
$t->check(
    'and never writes the opened value into $this->data',
    1 !== preg_match('/\$this->data\[[^\]]+\]\s*=\s*StoredSecret::open/', $ctl)
    && false === strpos($ctlGet, '$this->data[$key] =')
);
$t->check(
    'and the log line shows [sealed]',
    false !== strpos($ctlGet, "'[sealed]'")
);
$t->check(
    'the load snapshot is opened for the sealed fields',
    false !== strpos($ctl, '_openSealedOriginal()')
);

$setting = $read($web . '/Items/Setting.php');
$t->check(
    'Setting names its value as sealed by the row name',
    false !== strpos($setting, "'value' !== \$key")
    && false !== strpos($setting, 'StoredSecret::SETTINGS')
);

$getList = $method($web . '/Router/Route.php', 'getList');
$getItem = $method($web . '/Router/Route.php', 'getItem');
$t->check('Route::getList() opens each row', false !== strpos($getList, '_openSealedRow($class, $row)'));
$t->check('Route::getItem() opens the row', false !== strpos($getItem, '_openSealedRow($class, $data)'));
$t->check(
    'the API emitters do not open',
    '' !== $method($web . '/Router/Route.php', 'indiv')
    && false === strpos($method($web . '/Router/Route.php', 'indiv'), '_openSealedRow')
    && '' !== $method($web . '/Router/Route.php', 'listem')
    && false === strpos($method($web . '/Router/Route.php', 'listem'), '_openSealedRow')
);

$sign = $method($base, 'nodeSigningKeyFor');
$t->check('nodeSigningKeyFor() opens ngmKey', false !== strpos($sign, 'StoredSecret::open('));
$keys = $method($base, '_nodeVerificationKeys');
$t->check('_nodeVerificationKeys() opens ngmKey', false !== strpos($keys, 'StoredSecret::open('));

$creds = $read($web . '/Net/NodeCreds.php');
$t->check(
    'NodeCreds opens ngmKey and ngmPass',
    2 === substr_count($creds, 'StoredSecret::open(')
);
$t->check(
    'Product Keys report opens productKey',
    false !== strpos($read($web . '/Reports/Product_Keys.php'), 'StoredSecret::open($row[\'productKey\'])')
);
$nodeKey = $read($root . '/bin/fog-node-key.php');
$t->check(
    'fog-node-key.php --show opens the value',
    false !== strpos($nodeKey, '$sealer::open($value)')
);

// The model names.
foreach ([
    'Host' => ['ADPass', 'ADPassLegacy', 'productKey', 'pub_key', 'sec_tok', 'prev_sec_tok'],
    'StorageNode' => ['pass', 'key'],
] as $class => $names) {
    $src = $read($web . "/Items/$class.php");
    preg_match('/protected \$sealedFields = \[(.*?)\];/s', $src, $m);
    $declared = array_map(
        function ($s) {
            return trim($s, " \t\n'\"");
        },
        explode(',', $m[1] ?? '')
    );
    $t->check("$class names its sealed fields", $declared === $names);
    preg_match('/protected \$databaseFields = \[(.*?)\n    \];/s', $src, $f);
    foreach ($names as $name) {
        $t->check(
            "$class: $name is a key of \$databaseFields",
            1 === preg_match("/'" . preg_quote($name, '/') . "'\s*=>/", $f[1] ?? '')
        );
    }
}

// The manager mirrors the model's sealed fields.
$mgr = $read($web . '/Base/FOGManagerController.php');
$t->check(
    'the manager mirrors $sealedFields from the model',
    false !== strpos($mgr, "\$classVars['sealedFields']")
);

$t->finish();
