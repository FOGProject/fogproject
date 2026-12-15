<?php
/**
 * /setting/ids must not hand back the value of a credential setting.
 *
 * A setting secret is per ROW (Route::isSensitiveSetting()), not a column. So
 * the unfilterableFields() refusal in Route::ids() does not cover `value`, and
 * the ids payload carries no row names for stripSensitivePayload() to act on:
 *
 *   GET /fog/setting/ids/name=FOG_STORAGENODE_MYSQLPASS/value
 *
 * returned the stored credential. The list route masks the same value.
 *
 * Drives the real router against a real per-run database, on both URL
 * prefixes. A sentinel is seeded into every kind of credential setting (the
 * pattern, the include list) and into one ordinary setting. The sentinel must
 * be in no response body. The ordinary value must still answer, and the output
 * shape (a bare list of scalars, or a list of maps for an array getField) must
 * not change.
 *
 * Needs FOG_TEST_DSN (SKIP without it). Creates its own database per process
 * (tests/lib/api-write-safety-db.php) and drops it.
 *
 * Usage: FOG_TEST_DSN=... php tests/setting-ids-value-secret-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP setting ids value secret: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$insert = $pdo->prepare(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (?, '', ?, 'Test')"
);
$secret = 'SENTINEL-secret-123';
$ordinary = 'ordinary-value-456';
$secrets = [
    'FOG_STORAGENODE_MYSQLPASS',
    'FOG_NODE_API_KEY',
    'FOG_API_ETAG_KEY',
    'FOG_TFTP_FTP_PASSWORD',
    'FOG_TEST_SECRET_SETTING',
    'FOG_TEST_TOKEN_SETTING',
    // Only PWD matches the Route pattern (and not the FOGBase rule).
    'FOG_TEST_DB_PWD',
    // Only FOGBase::_isSensitiveSettingKey() matches: the union covers it.
    'FOG_TEST_APIKEY_UNION',
];
// Replace any seeded row so the sentinel is the value under test.
$delete = $pdo->prepare('DELETE FROM `globalSettings` WHERE `settingKey` = ?');
foreach ($secrets as $key) {
    $delete->execute([$key]);
    $insert->execute([$key, $secret]);
}
$delete->execute(['FOG_ORDINARY_TEST_SETTING']);
$insert->execute(['FOG_ORDINARY_TEST_SETTING', $ordinary]);

foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $get = static function ($path, $body = '') use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, 'GET', $prefix . $path, $body)['body'];
    };
    $cases = [];
    foreach ($secrets as $key) {
        $cases["$key by name, value"] = '/setting/ids/name=' . $key . '/value';
    }
    foreach ($cases as $label => $path) {
        $body = (string)$get($path);
        $t->check("$prefix $label: the sentinel is not in the body (got " . substr($body, 0, 100) . ')', false === strpos($body, $secret));
    }
    // A value filter in the BODY is the same oracle as one in the URL: a
    // LIKE prefix read of a credential, one character at a time. It must be
    // refused after the body is merged, whatever getField projects.
    foreach (['name', 'id'] as $field) {
        $res = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/setting/ids', json_encode(['value' => 'SENTINEL*', 'getField' => $field]));
        $t->check("$prefix body value filter, getField $field: answers 400 (got " . $res['status'] . ')', 400 === (int)$res['status']);
        $t->check("$prefix body value filter, getField $field: leaks no name", false === strpos((string)$res['body'], 'FOG_STORAGENODE_MYSQLPASS') && false === strpos((string)$res['body'], $secret));
    }
    // getField as an array: only an internal caller passes one, and a
    // request body can name one field. The body field is still tried.
    $arr = (string)$get('/setting/ids', json_encode(['getField' => ['name', 'value']]));
    $t->check("$prefix array getField in the body: no sentinel", false === strpos($arr, $secret));
    foreach ($secrets as $key) {
        $t->check("$prefix array getField in the body: the name $key is absent", false === strpos($arr, $key));
    }
    $one = (string)$get('/setting/ids/name=FOG_STORAGENODE_MYSQLPASS', json_encode(['getField' => 'value']));
    $t->check("$prefix getField in the body: no sentinel", false === strpos($one, $secret));

    // A non-secret value still answers, with the shape unchanged.
    $res = json_decode((string)$get('/setting/ids/name=FOG_ORDINARY_TEST_SETTING/value'), true);
    $t->check("$prefix ordinary value still returned, shape unchanged (got " . json_encode($res) . ')', ['data' => [$ordinary]] === $res);
    // No filter, every value: only a body getField reaches this, because
    // /setting/ids/value reads `value` as a filter and answers 400.
    $rawAll = (string)$get('/setting/ids', json_encode(['getField' => 'value']));
    $t->check("$prefix all values: no sentinel", false === strpos($rawAll, $secret));
    $all = json_decode($rawAll, true);
    $t->check("$prefix all values still holds the ordinary value", in_array($ordinary, (array)($all['data'] ?? []), true));
    $pairs = json_decode((string)$get('/setting/ids', json_encode(['getField' => ['name', 'value']])), true);
    $ordinaryRows = array_values(array_filter(
        (array)($pairs['data'] ?? []),
        static function ($r) {
            return 'FOG_ORDINARY_TEST_SETTING' === ($r['name'] ?? '');
        }
    ));
    $t->check(
        "$prefix array getField keeps its name/value maps (got " . json_encode($ordinaryRows) . ')',
        [['name' => 'FOG_ORDINARY_TEST_SETTING', 'value' => $ordinary]] === $ordinaryRows
    );
    $t->check("$prefix all values is a bare list of scalars", [] === array_filter((array)($all['data'] ?? []), 'is_array'));
    // An id projection is untouched.
    $ids = json_decode((string)$get('/setting/ids/name=FOG_STORAGENODE_MYSQLPASS'), true);
    $t->check("$prefix the id of a credential setting is still listed (got " . json_encode($ids) . ')', 1 === count((array)($ids['data'] ?? [])));
    // A sensitive host column is refused before the SELECT, and v1 typing
    // (scorecard row 13) is armed only after that refusal.
    $tok = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/host/ids/id=1/sec_tok');
    $t->check("$prefix host ids sec_tok: answers 400 (got " . $tok['status'] . ')', 400 === (int)$tok['status']);
    $t->check("$prefix host ids sec_tok: no data key", !array_key_exists('data', (array)json_decode((string)$tok['body'], true)));
}

$t->finish();
