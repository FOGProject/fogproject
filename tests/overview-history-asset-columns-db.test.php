<?php
/**
 * Overview and history asset grids through DataTables CGI on a scratch database.
 *
 * Set FOG_TEST_DSN and, if needed, FOG_TEST_USER and FOG_TEST_PASS.
 */

use FOG\Base\FOGPage;
use FOG\Items\Group;
use FOG\Items\Snapin;
use FOG\Items\Software;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\SnapinManagement;
use FOG\Pages\SoftwareManagement;
use FOG\Pages\TaskManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP overview and history asset columns: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

$cases = [
    'offline' => [HostManagement::class, 'getOverviewOfflineGrid', null, 'name'],
    'agent' => [HostManagement::class, 'getOverviewAgentGrid', null, 'name'],
    'members' => [GroupManagement::class, 'getOverviewMemberGrid', Group::class, 'name'],
    'recent' => [GroupManagement::class, 'getOverviewRecentGrid', Group::class, 'host'],
    'runs' => [SnapinManagement::class, 'getOverviewRunsGrid', Snapin::class, 'host'],
    'targets' => [SoftwareManagement::class, 'getOverviewHostGrid', Software::class, 'name'],
    'login' => [GroupManagement::class, 'getLoginHist', Group::class, 'username'],
    'image' => [GroupManagement::class, 'getImageHist', Group::class, 'imageName'],
    'snapin' => [GroupManagement::class, 'getSnapinHist', Group::class, 'snapinLink'],
    'software' => [SoftwareManagement::class, 'getStatusList', Software::class, 'status'],
    'logs' => [TaskManagement::class, 'getTaskLogs', null, 'hostname'],
];

if ($database = getenv('FOG_OVERVIEW_ASSET_DB')) {
    FogTestHarness::boot('overview-history-asset-child');
    efdBind(wsafePdo($database), $database);
    FogTestHarness::setStatic('FOGBase', 'fogpingactive', true);
    $mode = (string)getenv('FOG_OVERVIEW_ASSET_MODE');
    if ($mode !== '') {
        $permissions = ['group.view', 'task.view', 'snapin.view', 'software.view', 'usertracking.view'];
        if ($mode === 'site') {
            $permissions[] = 'host.view';
        }
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
    }
    [$pageClass, $method, $owner] = $cases[(string)getenv('FOG_OVERVIEW_ASSET_CASE')];
    $page = (new \ReflectionClass($pageClass))->newInstanceWithoutConstructor();
    if ($owner !== null) {
        $obj = new \ReflectionProperty(FOGPage::class, 'obj');
        $obj->setAccessible(true);
        $obj->setValue($page, new $owner(1));
    }
    $page->{$method}();
    exit(0);
}

if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('overview and history asset columns');
    echo "SKIP overview and history asset columns: php-cgi not found\n";
    exit(0);
}

$pdo = efdBoot('overviewassets');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (1, 'Zeta Model'), (2, 'Alpha Model')");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostHardwareModelID, hostPingCode, hostAgentFingerprint)
    VALUES (1, 'example-a', 1, '113', 'example'), (2, 'example-b', 2, '113', 'example')");
$pdo->exec("INSERT INTO inventory (iHostID, iOtherTag, iOtherTag1)
    VALUES (1, 'ASSET-Z', 'aux-a'), (2, 'ASSET-A', 'aux-b')");
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (1, 'Example Group')");
$pdo->exec('INSERT INTO groupMembers (gmGroupID, gmHostID) VALUES (1,1), (1,2), (1,9)');
$pdo->exec("INSERT INTO snapins (sID, sName, sFilePath) VALUES (1, 'Example Snapin', 'example.snapin')");
$pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (1,1,4), (2,2,4), (9,9,4)');
$pdo->exec("INSERT INTO snapinTasks (stJobID, stSnapinID, stState, stCompleteDate)
    VALUES (1,1,4,NOW()), (2,1,4,NOW()), (9,1,4,NOW())");
$pdo->exec("INSERT INTO software (swID, swName, swPackage) VALUES (1, 'Example Software', 'example')");
$pdo->exec('INSERT INTO softwareAssoc (swaHostID, swaSoftwareID) VALUES (1,1), (2,1)');
$pdo->exec("INSERT INTO softwareStatus (sstHostID, sstSoftwareID, sstStatus) VALUES
    (1,1,'installed'), (2,1,'failed'), (9,1,'installed')");
$pdo->exec("INSERT INTO userTracking (utHostID, utUserName, utHostName) VALUES
    (1,'example','example-a'), (2,'example','example-b'), (9,'example','deleted-example')");
$pdo->exec("INSERT INTO taskLog (taskID, taskStateID, logHostID, logHostName, logTaskTypeName) VALUES
    (11,4,1,'example-a','Deploy'), (12,4,2,'example-b','Deploy'), (19,4,9,'deleted-example','Deploy')");
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (1, 'Local'), (2, 'Remote')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1,1), (2,2)');

$t = new FogChecks();
$call = static function (string $case, array $extras = [], string $mode = '') use ($database, $cases): array {
    $base = ['searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']];
    $columns = [
        ['data' => $cases[$case][3]] + $base,
        ['data' => 'otherTag1', 'globalSearch' => 'true'] + $base
    ];
    $result = problemCgi(
        __FILE__,
        $case,
        wsafeEnv($database, [
            'FOG_OVERVIEW_ASSET_DB' => $database,
            'FOG_OVERVIEW_ASSET_CASE' => $case,
            'FOG_OVERVIEW_ASSET_MODE' => $mode,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]),
        http_build_query($extras + ['columns' => $columns, 'start' => 0, 'length' => 10, 'logtypes' => 'all'])
    );
    $payload = json_decode($result['body'], true);
    if (!is_array($payload) || !isset($payload['data'])) {
        fwrite(STDERR, "$case CGI status {$result['status']}: {$result['log']}\n");
    }
    return is_array($payload) ? $payload : [];
};

foreach ($cases as $case => $config) {
    $match = $call($case, ['length' => 1, 'search' => ['value' => 'ASSET-A']]);
    $t->check("$case searches the full scoped result before paging",
        ($match['recordsFiltered'] ?? null) === 1 && ($match['data'][0]['otherTag1'] ?? null) === 'ASSET-A');

    $columns = [
        ['data' => $config[3], 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']],
        ['data' => 'otherTag1', 'globalSearch' => 'false', 'searchable' => 'true', 'orderable' => 'true',
            'search' => ['value' => '']]
    ];
    $hidden = $call($case, ['columns' => $columns, 'search' => ['value' => 'ASSET-A']]);
    $t->check("$case excludes hidden assets from global search", ($hidden['recordsFiltered'] ?? null) === 0);
    $columns[1]['search']['value'] = 'ASSET-A';
    $explicit = $call($case, ['columns' => $columns]);
    $t->check("$case retains explicit searches on a hidden column",
        ($explicit['recordsFiltered'] ?? null) === 1 && ($explicit['data'][0]['otherTag1'] ?? null) === 'ASSET-A');
    $columns[1]['search']['value'] = '';
    $sorted = $call($case, ['columns' => $columns, 'order' => [['column' => 1, 'dir' => 'desc']], 'length' => 1]);
    $t->check("$case sorts the full result on a hidden column", ($sorted['data'][0]['otherTag1'] ?? null) === 'ASSET-Z');

    if (!in_array($case, ['offline', 'agent'], true)) {
        // ASSET-Z is on a host in the user's own site, so only the
        // permission check can hide it.
        $restricted = $call($case, ['search' => ['value' => 'ASSET-Z']], 'denied');
        $t->check("$case refuses a requested asset field without host.view",
            isset($restricted['recordsFiltered']) && $restricted['recordsFiltered'] === 0);
    }
    $scoped = $call($case, ['search' => ['value' => 'ASSET-A']], 'site');
    $t->check("$case never matches an asset from another site", ($scoped['recordsFiltered'] ?? null) === 0);
    $own = $call($case, ['search' => ['value' => 'ASSET-Z']], 'site');
    $t->check("$case matches an asset from the user's site", ($own['recordsFiltered'] ?? null) === 1);
    $t->check("$case counts only the user's site", ($own['recordsTotal'] ?? null) === 1);
}

foreach (['recent', 'runs', 'login', 'image', 'snapin', 'software', 'logs'] as $case) {
    $history = $call($case);
    $rows = array_filter($history['data'] ?? [], static function ($row) {
        return array_key_exists('otherTag1', $row) && $row['otherTag1'] === null;
    });
    $t->check("$case keeps the orphan row with empty assets", count($rows) === 1);
}

// A temporary firmware host (#3146) is not an ordinary host.
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly = 1 WHERE hostID = 2');
foreach (['offline', 'agent'] as $case) {
    $grid = $call($case);
    $t->check("$case leaves out a temporary firmware host",
        ($grid['recordsTotal'] ?? null) === 1 && array_column($grid['data'] ?? [], 'name') === ['example-a']);
}
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly = 0 WHERE hostID = 2');

$pdo->exec('RENAME TABLE hardwareModels TO disabledModels, inventory TO disabledInventory');
try {
    foreach ($cases as $case => $config) {
        $payload = $call($case, ['columns' => [
            ['data' => $config[3], 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']]
        ]]);
        $t->check("$case runs without the asset tables when no asset field is used", !empty($payload['data']));
    }
} finally {
    $pdo->exec('RENAME TABLE disabledModels TO hardwareModels, disabledInventory TO inventory');
}

// More rows than each pane's cap. The added hosts are in the user's site.
// The one failed host sorts last by name, but a problem comes first.
$hosts = $links = $sites = $jobs = $runs = $members = $logs = [];
for ($i = 100; $i < 305; ++$i) {
    $hosts[] = "($i, 'cap-$i')";
    $links[] = "($i, 1)";
    $sites[] = "(1, $i)";
}
for ($i = 100; $i < 115; ++$i) {
    $jobs[] = "($i, $i, 4)";
    $runs[] = "($i, 1, 4, NOW())";
    $members[] = "(1, $i)";
    $logs[] = "($i, 4, $i, 'cap-$i', 'Deploy')";
}
$hosts[] = "(400, 'zzz-failed')";
$links[] = '(400, 1)';
$sites[] = '(1, 400)';
$pdo->exec('INSERT INTO hosts (hostID, hostName) VALUES ' . implode(',', $hosts));
$pdo->exec('INSERT INTO softwareAssoc (swaHostID, swaSoftwareID) VALUES ' . implode(',', $links));
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES ' . implode(',', $sites));
$pdo->exec("INSERT INTO softwareStatus (sstHostID, sstSoftwareID, sstStatus) VALUES (400, 1, 'failed')");
$pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ' . implode(',', $jobs));
$pdo->exec('INSERT INTO snapinTasks (stJobID, stSnapinID, stState, stCompleteDate) VALUES ' . implode(',', $runs));
$pdo->exec('INSERT INTO groupMembers (gmGroupID, gmHostID) VALUES ' . implode(',', $members));
$pdo->exec('INSERT INTO taskLog (taskID, taskStateID, logHostID, logHostName, logTaskTypeName) VALUES '
    . implode(',', $logs));

// Site rows: targets 207 (host 1 and the 206 added), runs and recent 16.
$caps = [
    'targets' => [SoftwareManagement::OVERVIEW_HOST_ROWS, 207],
    'runs' => [SnapinManagement::OVERVIEW_RECENT_RUNS, 16],
    'recent' => [GroupManagement::OVERVIEW_RECENT_TASKS, 16]
];
foreach ($caps as $case => [$cap, $all]) {
    $capped = $call($case, ['length' => -1], 'denied');
    $t->check("$case keeps its cap without host.view",
        count($capped['data'] ?? []) === $cap
        && ($capped['recordsTotal'] ?? null) === $cap
        && ($capped['recordsFiltered'] ?? null) === $cap);
    $full = $call($case, ['length' => -1], 'site');
    $t->check("$case lists every row with host.view",
        count($full['data'] ?? []) === $all
        && ($full['recordsTotal'] ?? null) === $all
        && ($full['recordsFiltered'] ?? null) === $all);
}
$capped = $call('targets', ['length' => -1], 'denied');
$t->check('the capped targets keep the problem hosts',
    in_array('zzz-failed', array_column($capped['data'] ?? [], 'name'), true));

$t->finish();
