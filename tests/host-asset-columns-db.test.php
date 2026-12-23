<?php
/**
 * Host grid and CSV asset fields against a scratch database (#3205).
 *
 * Set FOG_TEST_DSN and, if needed, FOG_TEST_USER and FOG_TEST_PASS.
 * The DataTables request runs in a CGI child so php://input supplies the
 * real request, including the offset, column search, and Filter conditions.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host asset columns: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Pages\HostManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

if (getenv('ASSET_GRID_DB')) {
    $database = (string)getenv('ASSET_GRID_DB');
    FogTestHarness::boot('host-asset-columns-child');
    efdBind(wsafePdo($database), $database);
    if ('1' === getenv('ASSET_GRID_SITE')) {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view', 'host.export']]);
    }
    if ('export' === getenv('ASSET_GRID_CASE')) {
        (new HostManagement())->exportAll();
    }
    Route::listemGrid('Host');
    header('Content-Type: application/json');
    echo Route::getData();
    exit(0);
}

if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('host asset columns');
    echo "SKIP host asset columns: php-cgi not found\n";
    exit(0);
}

$pdo = efdBoot('hostassets');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec(
    "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (2, 'Zeta Model'), (3, 'Alpha Model')"
);
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`) VALUES "
    . "(1, 'asset-zeta', 2), (2, 'asset-alpha', 3), (3, 'asset-empty', NULL), (4, 'asset-remote', 2)"
);
$raw = '  00042, "<tag>" &amp;  ';
$inventory = $pdo->prepare(
    'INSERT INTO `inventory` (`iHostID`, `iOtherTag`, `iOtherTag1`) VALUES (?, ?, ?)'
);
$inventory->execute([1, 'INV-0042', $raw]);
$inventory->execute([2, 'INV-0057', 'storage']);
$inventory->execute([4, 'INV-0042', 'remote-only']);
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'local'), (2, 'remote')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1)');
$pdo->exec(
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 1), (1, 2), (1, 3), (2, 4)'
);

$t = new FogChecks();
$keys = ['mainlink', 'hardwareModel', 'otherTag1', 'otherTag2'];
$requestColumns = array_map(static function ($key) {
    return ['data' => $key, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']];
}, $keys);
$call = static function (array $request, bool $scoped = false, string $kind = 'grid') use ($database, $requestColumns) {
    return problemCgi(
        __FILE__,
        $kind,
        wsafeEnv($database, [
            'ASSET_GRID_DB' => $database,
            'ASSET_GRID_CASE' => $kind,
            'ASSET_GRID_SITE' => $scoped ? '1' : '',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]),
        http_build_query($request + ['columns' => $requestColumns, 'start' => 0, 'length' => 10])
    );
};
$grid = static function (array $request, bool $scoped = false) use ($call, $t): array {
    $response = $call($request, $scoped);
    $result = json_decode($response['body'], true);
    $t->check('host grid returns rows and counts', $response['status'] === 200 && isset($result['data']));
    return is_array($result) ? $result : [];
};
$ids = static function (array $data): array {
    return array_map('intval', array_column($data['data'] ?? [], 'id'));
};
$condition = static function (string $key, string $operator, string $value = ''): array {
    return ['origData' => $key, 'condition' => $operator, 'value' => [$value]];
};

$all = $grid([]);
$rows = array_column($all['data'] ?? [], null, 'id');
$t->check('joins keep every host exactly once', count($rows) === 4 && ($all['recordsTotal'] ?? null) === 4);
$t->check('all three fields have the server-side string type', array_intersect_key(
    $all['_searchtypes'] ?? [],
    array_flip(array_slice($keys, 1))
) === ['hardwareModel' => 'string', 'otherTag1' => 'string', 'otherTag2' => 'string']);
$t->check('assigned model and tags are read as plain text', ($rows[1]['hardwareModel'] ?? '') === 'Zeta Model'
    && ($rows[1]['otherTag1'] ?? '') === 'INV-0042' && ($rows[1]['otherTag2'] ?? '') === $raw);
$t->check('host without a model or inventory has three empty cells', isset($rows[3]['id'])
    && array_intersect_key($rows[3], array_flip(array_slice($keys, 1)))
        === ['hardwareModel' => null, 'otherTag1' => null, 'otherTag2' => null]);

foreach (['Zeta Model' => [1, 4], 'INV-0042' => [1, 4], '0042' => [1, 4], 'storage' => [2]] as $term => $expected) {
    $result = $grid(['search' => ['value' => $term]]);
    $found = $ids($result);
    sort($found);
    $t->check('global search for ' . $term, $found === $expected && ($result['recordsFiltered'] ?? null) === count($expected));
}
$hidden = $requestColumns;
foreach ([1, 2, 3] as $index) {
    $hidden[$index]['globalSearch'] = 'false';
}
$t->check('global search skips hidden asset columns', $ids($grid([
    'search' => ['value' => '0042'], 'columns' => $hidden,
])) === []);

foreach ([1 => 'Alpha Model', 2 => 'INV-0057', 3 => 'storage'] as $index => $value) {
    $columns = $requestColumns;
    $columns[$index]['search']['value'] = $value;
    $t->check('column search for ' . $keys[$index], $ids($grid(['columns' => $columns])) === [2]);
    $t->check('Filter for ' . $keys[$index], $ids($grid(['searchBuilder' => [
        'logic' => 'AND', 'criteria' => [$condition($keys[$index], '=', $value)],
    ]])) === [2]);
}
$combined = [
    'logic' => 'AND',
    'criteria' => [
        $condition('hardwareModel', 'starts', 'Zeta'),
        $condition('otherTag1', 'ends', '42'),
        $condition('otherTag2', 'contains', '00042'),
    ],
];
$t->check('combined Filter returns a single match', $ids($grid(['searchBuilder' => $combined])) === [1]);
$t->check('Filter can find a missing inventory field', $ids($grid(['searchBuilder' => [
    'logic' => 'AND', 'criteria' => [$condition('otherTag1', 'null')],
]])) === [3]);

foreach ([1 => [3, 2, 1, 4], 2 => [3, 1, 4, 2], 3 => [3, 1, 4, 2]] as $index => $ascending) {
    $expectedDesc = [1 => [1, 4, 2, 3], 2 => [2, 1, 4, 3], 3 => [2, 4, 1, 3]];
    foreach (['asc' => $ascending, 'desc' => $expectedDesc[$index]] as $direction => $expected) {
        $order = ['order' => [['column' => $index, 'dir' => $direction]]];
        $first = $grid($order + ['start' => 0, 'length' => 2]);
        $next = $grid($order + ['start' => 2, 'length' => 2]);
        $t->check('stable paged ' . $direction . ' sort by ' . $keys[$index],
            array_merge($ids($first), $ids($next)) === $expected && ($next['recordsFiltered'] ?? null) === 4);
    }
}
$scoped = $grid(['search' => ['value' => '0042']], true);
$t->check('site scope applies before paging and to both counts', $ids($scoped) === [1]
    && ($scoped['recordsFiltered'] ?? null) === 1 && ($scoped['recordsTotal'] ?? null) === 3);
$t->check('another site tag cannot match the restricted filter', $ids($grid([
    'searchBuilder' => ['logic' => 'AND', 'criteria' => [$condition('otherTag2', '=', 'remote-only')]],
], true)) === []);

$response = $call(['search' => ['value' => '0042']], true, 'export');
$csv = fopen('php://temp', 'w+b');
fwrite($csv, substr($response['body'], 3));
rewind($csv);
$headers = fgetcsv($csv, 0, ',', '"', '');
$values = fgetcsv($csv, 0, ',', '"', '');
$export = is_array($headers) && is_array($values) && count($headers) === count($values)
    ? array_combine($headers, $values) : [];
$t->check('download uses plain CSV with raw tag text and the portable model name',
    $response['status'] === 200 && ($export['hardwareModelID'] ?? '') === 'Zeta Model'
    && ($export['otherTag1'] ?? '') === 'INV-0042' && ($export['otherTag2'] ?? '') === $raw);
$t->check('CSV search applies the same site boundary', fgetcsv($csv, 0, ',', '"', '') === false);
fclose($csv);

$t->finish();
