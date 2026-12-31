<?php
/**
 * The task lists, the reports and the audit pages show a person the rows of
 * their sites (#3414).
 *
 * THE RULE. A list, its total, its tab badge, a tile, a chart and an export
 * agree. A row that stores a host follows the host. An audit or a history row
 * follows its subject: a subject class with an owner is judged through that
 * owner, and the row is hidden when the owner cannot be found. A subject class
 * with no owner stays visible. A row that names no subject, or a subject that
 * is deleted, is shown to the person who made it.
 *
 * Every row of the south site carries the word "south" in a field that the
 * surface prints. So one check covers each surface: a person of the north
 * never reads "south", and an administrator does.
 *
 * The world is the one of tests/lib/site-walk.php, plus the rows of
 * traSeed(). The five people are the same.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. It makes its own database,
 * fog_editfield_taskreports_<pid>.
 *
 * Usage: php tests/task-report-audit-scope-db.test.php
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

use FOG\Pages\ActivityManagement;
use FOG\Pages\AgentActivityManagement;
use FOG\Pages\AuditManagement;
use FOG\Pages\DashboardPage;
use FOG\Pages\ImageManagement;
use FOG\Pages\StorageNodeManagement;
use FOG\Pages\TaskManagement;
use FOG\Reports\Audit_Report;
use FOG\Reports\Client_Authentication;
use FOG\Reports\Directory_Membership;
use FOG\Reports\Fleet_Report;
use FOG\Reports\Hardware_Report;
use FOG\Reports\History_Report;
use FOG\Reports\Imaging_Report;
use FOG\Reports\Installed_Software;
use FOG\Reports\Performance_Report;
use FOG\Reports\Printer_Deployment;
use FOG\Reports\Run_History;
use FOG\Reports\Snapin_Report;
use FOG\Reports\Software_Report;
use FOG\Reports\User_Sessions;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task, report and audit scope: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/site-walk.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
siteWalkChild();

$pdo = efdBoot('taskreports');
$t = new FogChecks();
$people = siteWalkPeople();
$scoped = ['member', 'role', 'usergroup'];

/**
 * The rows this test adds to the world.
 *
 * @param \PDO $pdo   the connection
 * @param bool $sites false for an install with no sites
 *
 * @return void
 */
function traSeed(\PDO $pdo, $sites = true)
{
    siteWalkSeed($pdo, $sites);
    foreach ([
        'images', 'snapins', 'snapinJobs', 'snapinTasks', 'multicastSessions', 'multicastSessionsAssoc',
        'auditLog', 'auditChange', 'history', 'hostSoftware', 'hostUserSession', 'hostDirectory', 'apiTokens',
        'architectures', 'networkReservations', 'hostPerfTests',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // Run History shows the last day.
    $when = '(NOW() - INTERVAL 2 HOUR)';
    foreach ([
        "INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (3, 'In-Progress'), (4, 'Complete')",
        "INSERT INTO `taskTypes` (`ttID`, `ttName`) VALUES (8, 'Multi-Cast')",
        // Host 6 is in no site.
        "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (6, 'southless')",
        "UPDATE `hosts` SET `hostUseAD` = '1', `hostPrinterLevel` = '1', `hostAuthFailCount` = 1, `hostCreateDate` = $when",
        "INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64'), (2, 'arm64')",
        "INSERT INTO `images` (`imageID`, `imageName`, `imageArchID`) VALUES (1, 'shared', 2)",
        'UPDATE `hosts` SET `hostImage` = 1, `hostArchID` = 1 WHERE `hostID` IN (1, 2)',
        "UPDATE `inventory` SET `iSysman` = IF(`iHostID` = 1, 'acme', 'south-make'), `iCreateDate` = $when",
        "UPDATE `softwareStatus` SET `sstChecked` = $when",
        "INSERT INTO `hostPerfTests` (`hptHostID`, `hptDateTime`, `hptDiskMBps`) VALUES (1, $when, 500), (2, $when, 500)",
        // Tasks 11, 12 and 13 have ended. 13 has no host.
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES '
            . "(11, 'n-done', 1, 4, 1), (12, 'south-done', 2, 4, 1), (13, 'south-none', NULL, 4, 1), "
            . "(14, 'n-mc', 1, 1, 8), (15, 'n-mixed', 1, 1, 8), (16, 'south-mixed', 2, 1, 8), (17, 'southless', 6, 1, 8)",
        "UPDATE `tasks` SET `taskName` = 'south-task' WHERE `taskID` IN (2, 3)",
        "UPDATE `tasks` SET `taskCreateTime` = $when",
        // The runs of tasks 11, 12, 88 (a deleted south host), 13 (no host)
        // and 77 (the task is gone, its north host is not).
        'INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logHostID`, `logHostName`, `logImageName`, `logTaskTypeID`, `createTime`) VALUES '
            . "(21, 11, 4, 1, 'north-1', 'shared', 1, $when), (22, 12, 4, 2, 'south-1', 'south-img', 1, $when), "
            . "(23, 88, 4, 99, 'south-gone', 'south-img', 1, $when), (24, 13, 4, NULL, 'south-none', 'south-img', 1, $when), "
            . "(25, 77, 4, 1, 'north-1', 'shared', 1, $when)",
        "INSERT INTO `snapins` (`sID`, `sName`) VALUES (1, 'app'), (2, 'south-app'), (3, 'app-3'), (4, 'south-app-4')",
        "INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`, `sjCreateTime`) VALUES (1, 1, 1, $when), (2, 2, 1, $when)",
        // 3 and 4 have ended and failed.
        'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stSnapinID`, `stState`, `stReturnCode`, `stCheckinDate`, `stCompleteDate`) VALUES '
            . "(1, 1, 1, 1, 0, $when, NULL), (2, 2, 2, 1, 0, $when, NULL), "
            . "(3, 1, 3, 4, 1, $when, $when), (4, 2, 4, 4, 1, $when, $when)",
        // 1 and 6 are of the north, 2 of the south, the others of every site.
        // 1, 2 and 3 have no host, 4 has a north host, 5 a host of each site,
        // and 6 a host that is in no site. 7 has ended.
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msState`, `msNFSGroupID`, `msSiteID`, `msStartDateTime`) VALUES '
            . "(1, 'n-empty', 1, 1, 10, $when), (2, 'south-empty', 1, 1, 11, $when), (3, 'open', 1, 1, NULL, $when), "
            . "(4, 'n-host', 1, 1, NULL, $when), (5, 'south-too', 1, 1, NULL, $when), (6, 'n-siteless', 1, 1, 10, $when), "
            . "(7, 'n-ended', 4, 1, 10, $when)",
        'INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (4, 14), (5, 15), (5, 16), (6, 17)',
        'INSERT INTO `hostSoftware` (`hsHostID`, `hsName`, `hsVersion`) VALUES '
            . "(1, 'editor', '1'), (2, 'editor', '1'), (2, 'south-tool', '1')",
        "INSERT INTO `hostUserSession` (`husHostID`, `husUserName`, `husStartedAt`) VALUES (1, 'ann', $when), (2, 'south-bob', $when)",
        "INSERT INTO `apiTokens` (`atID`, `atUserID`, `atName`, `atHash`) VALUES (1, 5, 'south', 'h1')",
        'INSERT INTO `networkReservations` (`nrID`, `nrFamily`, `nrClient`, `nrAddress`, `nrHostID`) VALUES '
            . "(1, 'v4', '02:00:00:00:00:01', '192.0.2.11', 1), (2, 'v4', '02:00:00:00:00:02', '192.0.2.12', 2)",
    ] as $sql) {
        $pdo->exec($sql);
    }
    $audit = $pdo->prepare(
        'INSERT INTO `auditLog` (`alID`, `alType`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alCreatedBy`, `alCreatedTime`) '
        . "VALUES (?, ?, ?, ?, ?, ?, $when)"
    );
    foreach (traAudit() as $id => $row) {
        $audit->execute([$id, $row[0], $row[1], $row[2], $row[3], $row[4]]);
    }
    $history = $pdo->prepare(
        'INSERT INTO `history` (`hID`, `hText`, `hType`, `hSubjectType`, `hSubjectID`, `hSubjectLabel`, `hUser`) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ([
        1 => ['saved', 'saved', 'host', 1, 'north-1', 'admin'], 2 => ['saved south', 'saved', 'host', 2, 'south-1', 'admin'],
        3 => ['saved', 'saved', 'setting', 5, 'A_SETTING', 'admin'], 4 => ['old line', '', '', null, '', 'member'],
        5 => ['old line on south', '', '', null, '', 'southerner'], 6 => ['removed south', 'deleted', 'host', 99, 'south-gone', 'admin'],
        7 => ['saved', 'saved', 'inventory', 1, '', 'admin'], 8 => ['saved south', 'saved', 'inventory', 2, '', 'admin'],
        // The member deleted the subjects of 9 and 11. The subject of 10 exists.
        9 => ['removed', 'deleted', 'host', 98, 'gone', 'member'], 10 => ['saved south', 'saved', 'host', 2, 'south-1', 'member'],
        11 => ['removed', 'deleted', 'inventory', 98, '', 'member'],
    ] as $id => $row) {
        $history->execute(array_merge([$id], $row));
    }
    // Header 1 covers a host of each site.
    $pdo->exec(
        'INSERT INTO `auditChange` (`acID`, `acAuditID`, `acSubjectType`, `acSubjectID`, `acSubjectLabel`, `acField`, `acNewValue`) VALUES '
        . "(1, 1, 'host', 1, 'north-1', 'name', 'x'), (2, 1, 'host', 2, 'south-1', 'name', 'x'), "
        . "(3, 2, 'host', 2, 'south-1', 'name', 'x'), (4, 4, 'setting', 5, 'A_SETTING', 'value', 'x'), "
        . "(5, 2, 'setting', 5, 'under a south header', 'value', 'x'), (6, 15, '', 0, 'mine', 'name', 'x'), "
        . "(7, 28, 'host', 98, 'gone', 'name', 'x'), (8, 28, 'host', 2, 'south-1', 'name', 'x'), "
        . "(9, 35, 'setting', 1, 'reservation', 'name', 'x'), (10, 35, 'setting', 2, 'south reservation', 'name', 'x'), "
        . "(11, 36, 'setting', 2, 'south reservation', 'name', 'x')"
    );
}

/**
 * The audit rows: id => [type, subject class, subject id, label, actor].
 *
 * @return array
 */
function traAudit()
{
    return [
        1 => ['agent.checkin', 'host', 1, 'north-1', 'admin'],
        2 => ['agent.checkin', 'host', 2, 'south-1', 'admin'],
        3 => ['agent.checkin', 'host', 99, 'south-gone', 'admin'],
        4 => ['access.page', 'setting', 5, 'A_SETTING', 'admin'],
        5 => ['access.page', 'macaddressassociation', 1, 'mac', 'admin'],
        6 => ['access.page', 'macaddressassociation', 2, 'south-mac', 'admin'],
        // A MAC with no host.
        7 => ['access.page', 'macaddressassociation', 3, 'mac', 'admin'],
        // A MAC that is gone.
        8 => ['access.page', 'macaddressassociation', 999, 'south-mac-gone', 'admin'],
        9 => ['access.page', 'user', 5, 'southerner', 'admin'],
        10 => ['bootpin.issue', 'multicastsession', 4, 'n-host', 'admin'],
        11 => ['bootpin.issue', 'multicastsession', 2, 'south-empty', 'admin'],
        12 => ['apitoken.create', 'apitoken', 1, 'south', 'admin'],
        13 => ['host.massedit', 'host', 0, 'south-1, south-2', 'southerner'],
        14 => ['host.massedit', 'host', 0, 'mine', 'member'],
        15 => ['access.page', '', 0, 'mine', 'member'],
        16 => ['auth.login', 'user', 3, 'byrole', 'byrole'],
        17 => ['access.page', 'task', 1, 'n', 'admin'],
        18 => ['access.page', 'task', 2, 'south-task', 'admin'],
        19 => ['access.page', 'group', 1, 'g', 'admin'],
        20 => ['access.page', 'group', 2, 'south', 'admin'],
        21 => ['access.page', 'snapintask', 1, 'n', 'admin'],
        22 => ['access.page', 'snapintask', 2, 'south', 'admin'],
        23 => ['access.page', 'image', 1, 'shared', 'member'],
        // A class with no REST route.
        24 => ['access.page', 'agentenrollment', 1, 'n', 'admin'],
        25 => ['access.page', 'agentenrollment', 2, 'south', 'admin'],
        // Subject classes are written in more than one case.
        26 => ['access.page', 'HOST', 2, 'south', 'admin'],
        27 => ['access.page', 'networkVlan', 2, 'vlan', 'admin'],
        // Subjects that the person of the row deleted.
        28 => ['host.delete', 'host', 98, 'gone', 'member'],
        29 => ['access.page', 'macaddressassociation', 998, 'gone', 'member'],
        30 => ['access.page', 'user', 97, 'gone', 'member'],
        31 => ['host.delete', 'HOST', 96, 'gone', 'byrole'],
        // Subjects that exist in the south, and a member who acted on them.
        32 => ['access.page', 'host', 2, 'south-1', 'member'],
        33 => ['access.page', 'snapintask', 2, 'south', 'member'],
        34 => ['access.page', 'multicastsession', 2, 'south-empty', 'member'],
        // A reservation is stored as a setting. 97 and 96 are deleted.
        35 => ['netreservation.added', 'setting', 1, 'reservation', 'admin'],
        36 => ['netreservation.added', 'setting', 2, 'south reservation', 'admin'],
        37 => ['netreservation.deleted', 'setting', 97, 'south reservation', 'admin'],
        38 => ['netreservation.deleted', 'setting', 96, 'mine', 'member'],
        39 => ['netreservation.added', 'setting', 0, 'south reservations', 'admin'],
        40 => ['netreservation.added', 'setting', 0, 'mine', 'member'],
        41 => ['netreservation.changed', 'setting', 2, 'south reservation', 'member'],
        // An agent request with no host and no MAC of the north (#4519).
        42 => ['access.page', 'agentenrollment', 3, 'south, no host', 'admin'],
    ];
}

$page = static function ($class, $method, array $more = []) {
    return ['kind' => 'page', 'class' => $class, 'method' => $method] + $more;
};
$run = static function ($who, array $request) use ($pdo, $people) {
    return siteWalkRun(__FILE__, $pdo, $people[$who], $request);
};
$south = static function (array $got) {
    return false !== stripos($got['body'], 'south');
};
$tail = static function (array $got) {
    return ' ' . $got['status'] . ' ' . substr($got['body'], 0, 160);
};
// The value of a tile, by its label, which can be a link.
$tile = static function (array $got, $label) {
    return preg_match('~<h3 class="mb-0"[^>]*>([^<]*)</h3><p[^>]*>(?:<a [^>]*>)?' . preg_quote($label, '~') . '</~', $got['body'], $m)
        ? $m[1]
        : null;
};
$everyAudit = array_keys(traAudit());

// --- 1. The lists: name => [request, every row, the rows of the north] ------

$lists = [
    'the active tasks' => [$page(TaskManagement::class, 'getActiveTasks'), [1, 2, 3, 14, 15, 16, 17], [1, 14, 15]],
    'the recent tasks' => [$page(TaskManagement::class, 'getRecentTasks'), [11, 12, 13], [11]],
    'the multicast tasks' => [$page(TaskManagement::class, 'getActiveMulticastTasks'), [1, 2, 3, 4, 5, 6], [1, 3, 4, 6]],
    'the snapin tasks' => [$page(TaskManagement::class, 'getActiveSnapinTasks'), [1, 2], [1]],
    'the task log' => [
        $page(TaskManagement::class, 'getTaskLogs'), [1, 2, 3, 4, 5, 6], [1, 3, 6],
    ],
    'the REST session list' => [['kind' => 'route', 'method' => 'listem', 'args' => ['multicastsession']], [1, 2, 3, 4, 5, 6, 7], [1, 3, 4, 6, 7]],
    'the audit log' => [
        $page(AuditManagement::class, 'getList'), $everyAudit, [1, 4, 5, 7, 10, 17, 19, 21, 23, 24, 27, 35],
    ],
    'the history on the Activity page' => [
        $page(ActivityManagement::class, 'getList', ['get' => ['source' => 'history']]), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11], [1, 3, 7],
    ],
    'the history report' => [$page(History_Report::class, 'reportRows'), [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11], [1, 3, 7]],
    'the agent events of a south host' => [
        $page(AgentActivityManagement::class, 'getHostActivity', ['get' => ['id' => 2]]), [2], [],
    ],
    'the agent events of a north host' => [
        $page(AgentActivityManagement::class, 'getHostActivity', ['get' => ['id' => 1]]), [1], [1],
    ],
];
// Rows that one person made, or that are about them.
$own = [
    'member' => [
        'the audit log' => [14, 15, 28, 29, 30, 38, 40], 'the history on the Activity page' => [4, 9, 11],
        'the history report' => [4, 9, 11],
    ],
    'role' => ['the audit log' => [16, 31]],
];

// --- 2. The surfaces with no row ids: name => [request, rows of the north] --

$reports = [
    'fleet' => [Fleet_Report::class, 3], 'imaging' => [Imaging_Report::class, 2], 'snapin' => [Snapin_Report::class, 1],
    'audit' => [Audit_Report::class, 12], 'run history' => [Run_History::class, 12],
    'hardware' => [Hardware_Report::class, 1], 'client authentication' => [Client_Authentication::class, 3],
    'directory membership' => [Directory_Membership::class, 3], 'installed software' => [Installed_Software::class, 1],
    'printer deployment' => [Printer_Deployment::class, 3], 'software' => [Software_Report::class, 1],
    'user sessions' => [User_Sessions::class, 1], 'performance' => [Performance_Report::class, 1],
];
// Tiles: report => [label, everyone, north].
$tiles = [
    'fleet' => ['Hosts', 6, 3], 'imaging' => ['Imaging runs', 5, 2], 'snapin' => ['Snapin runs', 2, 1],
    'audit' => ['Events', count($everyAudit), 12], 'hardware' => ['Inventoried', 2, 1],
    'performance' => ['Computers tested', 2, 1],
];
$badges = ['active' => 'the active tasks', 'multicast' => 'the multicast tasks', 'snapins' => 'the snapin tasks'];
$chartTotal = static function (array $got) {
    foreach ((array)json_decode($got['body'], true) as $series) {
        if ('total' === ($series['key'] ?? '')) {
            return array_sum(array_column($series['data'], 1));
        }
    }
    return null;
};
$getChanges = static function ($id) use ($page) {
    return $page(AuditManagement::class, 'getChanges', ['get' => ['id' => $id]]);
};
$labels = static function (array $got) {
    return array_column((array)(json_decode($got['body'], true)['changes'] ?? []), 'subjectLabel');
};

foreach (['admin' => true, 'nosites' => false, 'member' => true, 'role' => true, 'usergroup' => true] as $who => $sites) {
    $bound = in_array($who, $scoped, true);
    traSeed($pdo, $sites);
    $sql = [];
    $check = static function ($what, array $got, $ok) use ($t, $who, $bound, $south, $tail, &$sql) {
        $sql = array_merge($sql, $got['sql']);
        $t->check("$who: $what" . $tail($got), $ok);
        if ($bound) {
            $t->check("$who: $what names nothing of the south" . $tail($got), $got['status'] >= 0 && !$south($got));
        }
    };
    $totals = [];
    $mine = $own[$who]['the audit log'] ?? [];
    foreach ($lists as $name => list($request, $all, $north)) {
        $want = $bound ? array_merge($north, $own[$who][$name] ?? []) : $all;
        sort($want);
        $got = $run($who, $request);
        if (false !== strpos($name, 'history')) {
            // A request saves hook events, and each save writes a history row.
            $more = array_filter((array)$got['ids'], static function ($id) {
                return $id > 11;
            });
            $got['ids'] = array_values(array_diff((array)$got['ids'], $more));
            $got['total'] -= count($more);
        }
        $check("$name, got " . json_encode($got['ids']), $got, $want === $got['ids']);
        $totals[$name] = $got['whole'];
        $t->check(
            "$who: the totals of $name, got {$got['total']} and {$got['whole']}",
            count($want) === (int)$got['total'] && null !== $got['total']
        );
    }
    $got = $run($who, $page(TaskManagement::class, 'getTaskCounts'));
    $counts = json_decode($got['body'], true);
    foreach ($badges as $badge => $name) {
        $t->check(
            "$who: the $badge badge equals the total of its list, got " . json_encode([$counts[$badge] ?? null, $totals[$name]]),
            isset($counts[$badge]) && (int)$counts[$badge] === (int)$totals[$name]
        );
    }
    foreach ($reports as $name => list($class, $north)) {
        $got = $run($who, $page($class, 'reportRows'));
        $rows = json_decode($got['body'], true)['data'] ?? null;
        $check(
            "the rows of the $name report, got " . (is_array($rows) ? count($rows) : 'none'),
            $got,
            is_array($rows) && ($bound ? $north + count('audit' === $name ? $mine : []) === count($rows) : $south($got))
        );
        $got = $run($who, $page($class, 'file'));
        $check("the page of the $name report", $got, false !== strpos($got['body'], '<table'));
        if (isset($tiles[$name])) {
            list($label, $all, $some) = $tiles[$name];
            $t->check(
                "$who: the tile $label of the $name report, got " . json_encode($tile($got, $label)),
                (string)($bound ? $some + count('audit' === $name ? $mine : []) : $all) === $tile($got, $label)
            );
        }
    }
    $got = $run($who, $page(DashboardPage::class, 'get30day'));
    $check('the imaging chart of the dashboard, got ' . json_encode($chartTotal($got)), $got, ($bound ? 2 : 5) === $chartTotal($got));
    $got = $run($who, $page(ImageManagement::class, 'architectures'));
    $check('the architectures page', $got, 1 === substr_count($got['body'], '<td>north-1</td>') && $bound !== $south($got));
    $t->check(
        "$who: ... and its count of assigned hosts",
        1 === preg_match('~<td>shared</td>.*?<td>(\d+)</td></tr>~s', $got['body'], $m) && ($bound ? 1 : 2) === (int)$m[1]
    );
    $got = $run($who, $page(AgentActivityManagement::class, 'getList'));
    $hosts = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'hostID');
    sort($hosts);
    $check('the agent activity list, got ' . json_encode($hosts), $got, ($bound ? [1] : [1, 2, 99]) === $hosts);
    foreach ([
        1 => [['north-1', 'south-1'], ['north-1']], 2 => [['south-1', 'under a south header'], []],
        4 => [['A_SETTING'], ['A_SETTING']], 15 => [['mine'], 'member' === $who ? ['mine'] : []],
        28 => [['gone', 'south-1'], 'member' === $who ? ['gone'] : []],
        35 => [['reservation', 'south reservation'], ['reservation']], 36 => [['south reservation'], []],
    ] as $id => list($all, $some)) {
        $got = $run($who, $getChanges($id));
        $check("the changes of audit row $id, got " . json_encode($labels($got)), $got, ($bound ? $some : $all) === $labels($got));
    }
    if (!$bound) {
        $t->check(
            "$who: none of this runs SQL on site members",
            count($sql) > 0 && 0 === preg_match('/FROM `site(Host|User|Group|UserGroup)Members` WHERE `\w+SiteID`/', implode("\n", $sql))
        );
    }
    // GET of one row gives the answer of the list.
    foreach ([
        ['multicastsession', 4, true], ['multicastsession', 5, false], ['multicastsession', 2, false], ['multicastsession', 3, true],
        ['history', 1, true], ['history', 2, false], ['history', 3, true], ['history', 6, false],
        ['history', 9, 'member' === $who], ['history', 10, false], ['auditlog', 28, 'member' === $who], ['auditlog', 32, false],
    ] as list($class, $id, $seen)) {
        $got = $run($who, ['kind' => 'get', 'class' => $class, 'id' => $id]);
        $t->check("$who: GET $class/$id" . $tail($got), ($seen || !$bound) !== (404 === $got['status']));
    }
}

// --- 3. Shutdown after deploy on some tasks --------------------------------

$shutdown = static function ($who, array $ids, $sites = true) use ($pdo, $run, $page) {
    traSeed($pdo, $sites);
    $got = $run($who, $page(TaskManagement::class, 'taskshutdownPost', ['lists' => ['tasks' => $ids, 'shutdown' => 1], 'with' => ['task.task', 'tasktype.1']]));
    $got['changed'] = array_map(
        'intval',
        $pdo->query("SELECT `taskID` FROM `tasks` WHERE `taskShutdown` = '1' ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN)
    );
    return $got;
};
foreach ($scoped as $who) {
    $got = $shutdown($who, [1]);
    $t->check("$who: shutdown on a task of the site works" . $tail($got), 202 === $got['status'] && [1] === $got['changed']);
    foreach (['another site' => [2], 'each site' => [1, 2], 'no host' => [3], 'nobody' => [999], 'the site, and a missing one' => [1, 999]] as $what => $ids) {
        $got = $shutdown($who, $ids);
        $t->check("$who: shutdown on a task of $what is not found" . $tail($got), 404 === $got['status'] && [] === $got['changed']);
    }
}
foreach (['admin' => true, 'nosites' => false] as $who => $sites) {
    $got = $shutdown($who, [1, 2, 999], $sites);
    $t->check("$who: shutdown works on both sites" . $tail($got), 202 === $got['status'] && [1, 2] === $got['changed']);
}

// --- 4. The details of one multicast session --------------------------------

foreach (['admin' => true, 'nosites' => false, 'member' => true, 'role' => true, 'usergroup' => true] as $who => $sites) {
    traSeed($pdo, $sites);
    foreach (['multicastSession', 'getMulticastSessionClients'] as $method) {
        $ask = static function ($id) use ($run, $page, $who, $method) {
            return $run($who, $page(TaskManagement::class, $method, ['post' => ['sessionid' => $id]]));
        };
        $missing = $ask(999);
        $t->check("$who: $method of a missing session" . $tail($missing), 404 === $missing['status']);
        foreach ([1 => true, 2 => false, 3 => true, 4 => true, 5 => false, 6 => true] as $id => $seen) {
            $got = $ask($id);
            $t->check(
                "$who: $method of session $id" . $tail($got),
                $seen || !in_array($who, $scoped, true)
                    ? 404 !== $got['status'] && false === strpos($got['body'], 'FATAL') && strlen($got['body']) > 200
                    : 404 === $got['status'] && $missing['body'] === str_replace("ID $id", 'ID 999', $got['body'])
            );
        }
    }
}

// The slots of a storage node: a hidden session keeps its row, so the list has
// as many rows as the tile counts, but the row has no name.
foreach (['admin' => true, 'nosites' => false, 'member' => true, 'role' => true, 'usergroup' => true] as $who => $sites) {
    traSeed($pdo, $sites);
    $pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('FOG_USED_TASKS', '', '1,2,8', '')");
    $pdo->exec(
        'REPLACE INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmMaxClients`, '
        . '`ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`) '
        . "VALUES (1, 1, 'node', 1, 1, 10, '192.0.2.1', '/images', '/images', 'u', 'p')"
    );
    $pdo->exec('UPDATE `tasks` SET `taskNFSMemberID` = 1 WHERE `taskID` IN (1, 2)');
    $got = $run($who, $page(StorageNodeManagement::class, 'getOverviewTasks', ['cgi' => true, 'storagenode' => 1, 'post' => ['state' => 'queued']]));
    $names = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'name');
    sort($names);
    $bound = in_array($who, $scoped, true);
    $t->check(
        "$who: the queued slots of a storage node, got " . json_encode($names) . $tail($got),
        $names === ($bound
            ? ['A host outside your sites', 'A multicast session outside your sites', 'n-host', 'n-siteless', 'north-1 (Deploy)']
            : ['n-host', 'n-siteless', 'north-1 (Deploy)', 'south-1 (Deploy)', 'south-too'])
    );
    $t->check("$who: the hidden slots have no id" . $tail($got), !$bound || 2 === substr_count($got['body'], '"id":0,'));
    $got = $run($who, $page(StorageNodeManagement::class, 'getOverview', ['cgi' => true, 'storagenode' => 1]));
    $t->check("$who: the queued number of the node counts every slot" . $tail($got), 5 === (json_decode($got['body'], true)['queued'] ?? null));
    $got = $run($who, $page(DashboardPage::class, 'clientcount', ['cgi' => true, 'storagegroup' => 1]));
    $t->check("$who: the dashboard counts the slots of every site" . $tail($got), 2 === (json_decode($got['body'], true)['ActivityQueued'] ?? null));
}

// --- 5. A REST write on a multicast session ---------------------------------

$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
// User 1 of the REST rig is a person of the north, in one of three ways.
$ways = [
    'member' => 'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)',
    'role' => 'INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (5, 1)',
    'usergroup' => 'INSERT INTO `userGroupMembers` (`ugmGroupID`, `ugmUserID`) VALUES (7, 1)',
    'admin' => 'DO 0',
];
$sessions = static function () use ($pdo) {
    return $pdo->query('SELECT `msID`, `msName`, `msState`, `msSiteID` FROM `multicastSessions` ORDER BY `msID`')->fetchAll(\PDO::FETCH_ASSOC);
};
// Each write: [method, path, body, headers, it changes a session].
$writes = [
    'edit' => ['PUT', '/%d/edit', '{"name":"changed"}', [], true],
    'edit that changes nothing' => ['PUT', '/%d/edit', '{}', [], false],
    'edit with an old tag' => ['PUT', '/%d/edit', '{"name":"changed"}', ['HTTP_IF_MATCH' => '"x"'], false],
    'delete' => ['DELETE', '/%d', '', [], true],
    'delete with an old tag' => ['DELETE', '/%d', '', ['HTTP_IF_MATCH' => '"x"'], false],
    'cancel' => ['DELETE', '/%d/cancel', '', [], true],
    'bulk edit' => ['PUT', '/join', '{"ids":[%d],"name":"changed"}', [], true],
    'bulk edit that changes nothing' => ['PUT', '/join', '{"ids":[%d]}', [], false],
];
foreach ($ways as $who => $way) {
    $rest = static function ($method, $path, $body = '', array $headers = []) use ($pdo, $database, $who, $way, $sessions) {
        traSeed($pdo);
        foreach ([
            $way,
            "UPDATE `users` SET `uAllowAPI` = 1, `uAPIToken` = 'sha256:" . hash('sha256', 'usertoken') . "' WHERE `uId` = 1",
            'REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES '
                . "('FOG_API_ENABLED', '', '1', ''), ('FOG_API_TOKEN', '', 'sha256:" . hash('sha256', 'servertoken') . "', ''), ('FOG_WEB_ROOT', '', '/fog/', '')",
            // 8 is of the south and has a south host.
            "INSERT INTO `multicastSessions` (`msID`, `msName`, `msState`, `msNFSGroupID`, `msSiteID`) VALUES (8, 'south-host', 1, 1, 11)",
            'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (18, 2, 1, 8)',
            'INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (8, 18)',
        ] as $sql) {
            $pdo->exec($sql);
        }
        $before = $sessions();
        $got = wsafeRequest(__FILE__, $database, $method, '/fog/multicastsession' . $path, $body, $headers + [
            'SNAP_PERMS' => 'admin' === $who
                ? '*'
                : 'host.view,task.view,task.task,task.create,task.edit,task.delete,tasktype.8,image.view',
        ]);
        $got['changed'] = $before !== $sessions();
        return $got;
    };
    foreach ($writes as $what => list($method, $path, $body, $headers, $changes)) {
        $write = static function ($id) use ($rest, $method, $path, $body, $headers) {
            return $rest($method, str_replace('%d', (string)$id, $path), str_replace('%d', (string)$id, $body), $headers);
        };
        $missing = $write(999);
        foreach (['of another site with no host' => 2, 'of another site with a host' => 8, 'with a host of each site' => 5] as $which => $id) {
            $got = $write($id);
            $t->check(
                "$who: REST $what of a session $which" . $tail($got) . ', a missing one: ' . $missing['status'],
                'admin' === $who
                    ? $changes === $got['changed'] && 404 !== $got['status']
                    : !$got['changed'] && $missing['status'] === $got['status'] && $missing['body'] === $got['body']
            );
        }
        foreach (['of the site with no host' => 1, 'of the site with a host' => 4] as $which => $id) {
            $got = $write($id);
            $t->check(
                "$who: REST $what of a session $which" . $tail($got),
                $changes === $got['changed'] && ([] === $headers ? $got['status'] < 300 : 412 === $got['status'])
            );
        }
    }
    // A session that a person makes gets their site, so it is session 1 above.
    $got = $rest('POST', '/create', '{"name":"made","stateID":1,"storagegroupID":1}');
    $made = $pdo->query("SELECT `msSiteID` FROM `multicastSessions` WHERE `msName` = 'made'")->fetchColumn();
    $t->check(
        "$who: a session made over REST has the site " . json_encode($made) . $tail($got),
        $got['status'] < 300 && ('admin' === $who ? null === $made : 10 === (int)$made)
    );
}

// --- 6. Each model that names an owner has a rule for its audit rows --------

traSeed($pdo);
$got = $run('member', ['kind' => 'route', 'method' => 'visibleWhere', 'args' => ['auditlog']]);
$rule = (string)(json_decode($got['body'], true)['data'] ?? '');
$without = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/Items/*.php') as $file) {
    $class = basename($file, '.php');
    $fields = (new \ReflectionClass('FOG\\Items\\' . $class))->getDefaultProperties()['databaseFields'] ?? [];
    $names = array_diff_key(Route::REFERENCE_SCOPE_FIELDS, ['imageID' => 1]);
    if (array_intersect_key($names, (array)$fields) && false === stripos($rule, "'" . $class . "'")) {
        $without[] = $class;
    }
}
$t->check('each model that names an owner has a rule for its audit rows, not so: ' . json_encode($without), [] === $without && '' !== $rule);
// A plugin whose fragment holds a percent sign does not break a total.
$got = $run('member', $page(TaskManagement::class, 'getActiveTasks') + ['where' => ['task', "%s IN (SELECT `taskID` FROM `tasks` WHERE `taskName` LIKE 'n%%')"]]);
$t->check('a plugin fragment with a percent sign narrows the active tasks' . $tail($got), [1, 14, 15] === $got['ids'] && 3 === (int)$got['whole']);

// The tabs find a task by the id of its state and type: a plugin can rename both.
$pdo->exec("UPDATE `taskStates` SET `tsName` = CONCAT('renamed ', `tsID`)");
$pdo->exec("UPDATE `taskTypes` SET `ttName` = CONCAT('renamed ', `ttID`)");
foreach (['the active tasks', 'the multicast tasks'] as $name) {
    list($request, $all) = $lists[$name];
    $got = $run('admin', $request);
    $t->check("$name after a rename, got " . json_encode($got['ids']) . $tail($got), $all === $got['ids']);
}

$t->finish();
