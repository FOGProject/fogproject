<?php
/**
 * Barcode selection through the real management dispatcher on a scratch DB.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/web-page-form-cgi.php';
require_once __DIR__ . '/lib/node-report-rig.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host list selection: FOG_TEST_DSN not set\n";
    exit(0);
}
if (PHP_SAPI === 'cgi-fcgi') {
    require_once __DIR__ . '/lib/directory-db-connect.php';
    if (!preg_match('/^fog_nodereport_host_list_selection_[0-9]+$/D', directoryTestDatabase())) {
        throw new \RuntimeException('Expected the scratch host selection database');
    }
    FogTestHarness::boot('host-list-selection-child');
    directoryTestBindPdodb(directoryTestPdo());
    if (getenv('FOG_TEST_HIDE_HOST')) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function (array $scope): void {
                if ($scope['node'] === 'host' && (int)$scope['id'] === 102) {
                    $scope['allowed'] = false;
                }
            }
        );
    }
    webPageFormDispatch(new User(2), getenv('FOG_TEST_NO_VIEW') ? ['host.edit'] : ['host.view']);
    exit;
}
if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('host list selection');
    echo "SKIP host list selection: php-cgi not available\n";
    exit(0);
}

$db = nodeReportRigOpen('host_list_selection');
$checks = new FogChecks();
$db->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'selection-operator', 'fixture')");
$db->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'Visible site'), (20, 'Other site')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 2)');
$db->exec("INSERT INTO hosts (hostID, hostName, hostPending, hostMaintenanceOnly) VALUES
    (101, 'selection-a', 0, 0), (102, 'selection-b', 0, 0), (103, 'selection-c', 0, 0),
    (104, 'selection-d', 0, 0), (105, 'selection-pend', 1, 0), (106, 'selection-temp', 0, 1)");
$db->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES
    (10, 101), (10, 102), (20, 103), (10, 104), (10, 105), (10, 106)');
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES
    (101, '02:00:00:00:01:0a', 1, 0), (101, '02:00:00:00:01:0b', 0, 0),
    (102, '02:00:00:00:01:0c', 0, 1), (103, '02:00:00:00:01:0d', 1, 0)");
$db->exec("INSERT INTO inventory (iHostID, iSysserial, iCaseasset, iOtherTag, iOtherTag1) VALUES
    (101, '000101', 'CASE-101', '000101', 'tag-a'),
    (102, 'SER&amp;2', 'CASE-102', '101', 'tag-a'),
    (103, 'PRIVATE-SN', 'PRIVATE-TAG', '000101', 'private'),
    (104, 'To be filled by O.E.M.', 'CASE-104', '000104', 'tag-d')");

$fixture = [
    'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
    'FOG_TEST_USER' => getenv('FOG_TEST_USER') === false ? 'root' : (string)getenv('FOG_TEST_USER'),
    'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
    'FOG_DIRECTORY_TEST_DB' => directoryTestDatabase(),
];
$post = static function (array $fields, array $env = []) use ($fixture): array {
    return webPageFormPost(__FILE__, ['node' => 'host', 'sub' => 'getHostListSelection'], $fields, $env + $fixture);
};
$check = static function (
    string $type,
    string $input,
    array $statuses,
    array $ids,
    array $env = []
) use ($post, $checks): void {
    $reply = $post(['type' => $type, 'identifiers' => $input], $env);
    $body = json_decode($reply['body'], true);
    $rows = $body['results'] ?? [];
    $checks->check(
        "$type resolves through the scoped page: " . $reply['status'] . ' ' . $reply['body'],
        $reply['status'] === 200 && array_column($rows, 'status') === $statuses
        && array_column($rows, 'id') === $ids && count(array_column($rows, 'name')) === count($ids)
    );
};

$check('name', " SELECTION-A\r\n\rselection-a\nselection-c\nselection-pend\nselection-temp\nselection",
    ['found', 'duplicate', 'notFound', 'notFound', 'notFound', 'notFound'], [101]);
$check('mac', "02-00-00-00-01-0A\n0200.0000.010a\n02000000010a\n02:00:00:00:01:0b\n02:00:00:00:01:0c\n02:00:00:00:01:0d\nmalformed",
    ['found', 'duplicate', 'duplicate', 'duplicate', 'notFound', 'notFound', 'notFound'], [101]);
$check('serial', "000101\n101\nSER&2\nTo be filled by O.E.M.\nPRIVATE-SN",
    ['found', 'notFound', 'found', 'notFound', 'notFound'], [101, 102]);
$check('asset', "CASE-101 \t\ncase-101\nPRIVATE-TAG\nCASE-10",
    ['found', 'notFound', 'notFound', 'notFound'], [101]);
$check('other1', "\t 000101\r101\n000101\n00010",
    ['found', 'found', 'duplicate', 'notFound'], [101, 102]);
$check('other2', "tag-a\ntag-d\nprivate", ['ambiguous', 'found', 'notFound'], [104]);
$check('other2', "tag-a\nprivate", ['found', 'notFound'], [101], ['FOG_TEST_HIDE_HOST' => '1']);
$check('name', 'selection-b', ['notFound'], [], ['FOG_TEST_HIDE_HOST' => '1']);

$edge = $post(['type' => 'name', 'identifiers' => str_repeat("selection-a\n", 500)]);
$edgeRows = json_decode($edge['body'], true)['results'] ?? [];
$checks->check('exactly 500 lines are accepted without losing their order',
    $edge['status'] === 200 && count($edgeRows) === 500
    && $edgeRows[0]['status'] === 'found' && $edgeRows[499]['status'] === 'duplicate');
foreach ([
    ['type' => 'invalid', 'identifiers' => 'selection-a'],
    ['type' => ['name'], 'identifiers' => 'selection-a'],
    ['type' => 'name', 'identifiers' => ['selection-a']],
    ['type' => 'name'],
    ['type' => 'name', 'identifiers' => " \r\n\t "],
    ['type' => 'name', 'identifiers' => "\xff"],
    ['type' => 'name', 'identifiers' => "a\0b"],
    ['type' => 'name', 'identifiers' => str_repeat("selection-a\n", 501)],
    ['type' => 'name', 'identifiers' => str_repeat('a', 65537)],
] as $index => $fields) {
    $reply = $post($fields);
    $body = json_decode($reply['body'], true);
    $checks->check("invalid batch $index returns a request error",
        $reply['status'] === 400 && isset($body['error']) && !isset($body['results']));
}
$fields = ['type' => 'name', 'identifiers' => 'selection-a'];
$denied = $post($fields, ['FOG_TEST_NO_VIEW' => '1']);
$checks->check('host.edit alone cannot resolve host identifiers',
    $denied['status'] === 403 && strpos($denied['body'], 'selection-a') === false);
$denied = $post($fields + ['_csrf' => 'invalid']);
$checks->check('invalid CSRF is refused without revealing a host',
    in_array($denied['status'], [403, 419], true) && strpos($denied['body'], 'selection-a') === false);
$checks->check('preview left task and inventory rows untouched',
    (int)$db->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM inventory')->fetchColumn() === 4);
$checks->finish();
