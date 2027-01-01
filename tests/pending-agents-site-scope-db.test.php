<?php
/**
 * The pending agent list and the totals show only the caller's sites.
 *
 * THE RULE. Route::agentEnrollments() lists a request only when its host is
 * in the caller's sites, as agentEnrollmentDecide() judges it. A request with
 * no host is listed when a host of those sites holds one of its MACs and no
 * other host does (#4519). A conflict names only the hosts the caller may see.
 * The totals on the dashboard and the Task Management tabs follow the same
 * rule. tests/pending-list-scope-db.test.php has the decisions.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/pending-agents-site-scope-db.test.php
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

use FOG\Items\User;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;
use FOG\Router\RouteAgent;
use FOG\Util\Attention;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP pending agents site scope: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('pendscope');
$t = new FogChecks();

$pdo->exec("SET sql_mode = ''");
foreach ([
    "INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'north', 'x'), (3, 'nowhere', 'x')",
    "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'north-1'), (2, 'south-1'), (3, 'south-2')",
    "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north'), (11, 'south'), (12, 'empty')",
    'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2), (12, 3)',
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1), (11, 2), (11, 3)',
    'INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES '
        . "(1, 1, '02:00:00:00:00:01', '0', '1'), (2, 2, '02:00:00:00:00:02', '0', '1'), "
        . "(3, 1, '02:00:00:00:00:03', '1', '0'), (4, 2, '02:00:00:00:00:04', '1', '0')",
    "INSERT INTO `snapins` (`sID`, `sName`) VALUES (1, 'sn')",
    'INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (1, 1, 1), (2, 2, 1)',
    'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (1, 1, 1, 1), (2, 2, 1, 1)',
    'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stGroupHostID`, `stActive`, `stIsGroup`) VALUES '
        . "(1, 'n', 1, '1', '0'), (2, 's', 2, '1', '0')",
] as $sql) {
    $pdo->exec($sql);
}
$add = $pdo->prepare(
    'INSERT INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeHostname`, '
    . "`aeReason`, `aeState`, `aeCreated`, `aeUpdated`) VALUES (?, ?, 'csr', ?, ?, ?, 'pending', NOW(), NOW())"
);
$both = json_encode(['macs' => ['02:00:00:00:00:01', '02:00:00:00:00:02']]);
$conflict = \FOG\Agent\Enrollment::REASON_CONFLICT;
$add->execute([1, 'f1', $both, 'north-1', $conflict]);
$add->execute([2, 'f2', '{}', 'south-1', 'new']);
$add->execute([null, 'f3', $both, 'of both', $conflict]);
$add->execute([null, 'f4', json_encode(['macs' => ['02-00-00-00-00-01', '02:00:00:00:00:99']]), 'of north', $conflict]);

/**
 * Signs in a user and forgets what the last one could see.
 */
$as = static function ($id) {
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    $some = ['host.view', 'task.view'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $some, 3 => $some]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$list = static function () {
    $rows = array_merge([], ...iterator_to_array(RouteAgent::pendingEnrollments(), false));
    $conflicts = [];
    foreach ($rows as $row) {
        if ('north-1' === $row['hostname']) {
            $conflicts = array_column($row['conflictHosts'], 'name');
        }
    }

    return [array_column($rows, 'hostname'), $conflicts];
};
$visible = static function () {
    return [
        Route::getVisibleCount('agentenrollment', ['state' => 'pending']),
        Route::getVisibleCount('macaddressassociation', ['pending' => 1]),
        Route::getVisibleCount('snapintask', ['stateID' => 1]),
        Route::getVisibleCount('scheduledtask', ['isActive' => 1]),
    ];
};
$badges = static function () {
    $page = (new \ReflectionClass(TaskManagement::class))->newInstanceWithoutConstructor();
    ob_start();
    @$page->getTaskCounts();
    $counts = json_decode((string)ob_get_clean(), true);

    return [$counts['snapins'], $counts['scheduled']];
};

$as(1);
$t->check('a full administrator sees each request', ['north-1', 'south-1', 'of both', 'of north'] === $list()[0]);
$t->check('and the other host of a conflict', ['south-1'] === $list()[1]);
$t->check('and each total counts all, got ' . json_encode($visible()), [4, 2, 2, 2] === $visible());
$t->check('and the tab badges count all', [2, 2] === $badges());

$as(2);
list($names, $conflicts) = $list();
$t->check('a north user sees no south request, got ' . json_encode($names), ['north-1', 'of north'] === $names);
$t->check('the conflict names no south host, got ' . json_encode($conflicts), [] === $conflicts);
$t->check('no total counts south, got ' . json_encode($visible()), [2, 1, 1, 1] === $visible());
$t->check('no tab badge counts south, got ' . json_encode($badges()), [1, 1] === $badges());
$t->check(
    'an internal count still counts all sites',
    2 === Route::getCount('macaddressassociation', ['pending' => 1])
);

$as(3);
$t->check('a user whose site has no host sees no request', [[], []] === $list());
$t->check('and no total counts another site, got ' . json_encode($visible()), [0, 0, 0, 0] === $visible());

// The lines of the Dashboard card "Needs attention" (#4370).
foreach ([
    1 => ['macs' => 2, 'agents' => 4],
    2 => ['macs' => 1, 'agents' => 2],
    // A line with the count 0 is left out.
    3 => []
] as $id => $want) {
    $as($id);
    $lines = array_intersect_key(
        array_column(Attention::counts()['items'], 'count', 'key'),
        ['macs' => 0, 'agents' => 0]
    );
    $t->check("the dashboard's lines count for user $id as the lists do, got " . json_encode($lines), $want === $lines);
}

$t->finish();
