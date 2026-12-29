<?php
/**
 * A list, a total and a bulk action reach only the rows of the caller's
 * sites (#3414).
 *
 * THE RULE. The shared list code limits what a signed-in person reads to the
 * rows of their sites. A row with no owner stays visible. When a row stores a
 * host, the host decides. A row of the acting person is theirs. Internal code
 * opts out by name. A bulk action that names a hidden or a missing row
 * answers 404 and changes nothing.
 *
 * Each request runs as five people: a full administrator, a member of a site,
 * a person who reaches it through a role, one who reaches it through a user
 * group, and any person on an install with no sites. tests/lib/site-walk.php
 * holds the two sites and their rows.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. It makes its own database,
 * fog_editfield_sitewalk_<pid>.
 *
 * tests/fixtures/pending-list-scope-sql.json holds the SQL text of each list
 * and bulk action for the two people with no boundary. A change to a query or
 * to a column of a listed class needs a new capture: run the test with
 * --capture, and read the diff of the file.
 *
 * Usage: php tests/pending-list-scope-db.test.php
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
use FOG\Pages\HostManagement;
use FOG\Pages\TaskManagement;
use FOG\Reports\Hardware_Report;
use FOG\Reports\Hosts_And_Users;
use FOG\Reports\Pending_MAC_List;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP pending list scope: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/site-walk.php';
siteWalkChild();

$pdo = efdBoot('sitewalk');
$t = new FogChecks();
$people = siteWalkPeople();
$scoped = ['member', 'role', 'usergroup'];

$page = static function ($class, $method, array $more = []) {
    return ['kind' => 'page', 'class' => $class, 'method' => $method] + $more;
};
$route = static function ($method, ...$args) {
    return ['kind' => 'route', 'method' => $method, 'args' => $args];
};

// --- 1. What a person reads ------------------------------------------------

// name => [request, every row, the rows of the north]
$lists = [
    'the Pending MACs page' => [$page(HostManagement::class, 'getPendingMacList'), [1, 2, 3], [1, 3]],
    'the Pending MACs report' => [$page(Pending_MAC_List::class, 'reportRows'), [1, 2, 3], [1, 3]],
    'the REST pendingmacs list' => [$route('pendingmacs'), [1, 2, 3], [1, 3]],
    'the Pending Hosts page' => [$page(HostManagement::class, 'getPendingList'), [4, 5], [4]],
    'the Pending Agents page' => [$page(HostManagement::class, 'getPendingAgentList'), [1, 2, 3], [1, 3]],
    'the user tracking list' => [
        $page(ActivityManagement::class, 'getList', ['get' => ['source' => 'usertracking']]), [1, 2], [1],
    ],
    'the task log list on the Activity page' => [
        $page(ActivityManagement::class, 'getList', ['get' => ['source' => 'tasklog']]), [1, 2, 3, 4, 5, 6], [1, 3, 6],
    ],
    'the task log list on the Task page' => [
        $page(TaskManagement::class, 'getTaskLogs'), [1, 2, 3, 4, 5, 6], [1, 3, 6],
    ],
    'the scheduled task list' => [$page(TaskManagement::class, 'getScheduledTasks'), [1, 2, 3, 4], [1, 3]],
    'the hardware report' => [$page(Hardware_Report::class, 'reportRows'), [1, 2], [1]],
    'the hosts and users report' => [$page(Hosts_And_Users::class, 'reportRows'), [1, 2], [1]],
    'the software status list' => [$route('listem', 'softwarestatus', ['softwareID' => 1]), [1, 2], [1]],
    'a direct ids() read' => [$route('ids', 'macaddressassociation'), [1, 2, 3, 4], [1, 3, 4]],
    'a direct names() read' => [$route('names', 'scheduledtask'), [1, 2, 3, 4], [1, 3]],
];
$fixture = __DIR__ . '/fixtures/pending-list-scope-sql.json';
$golden = (array)json_decode((string)@file_get_contents($fixture), true);
$captured = [];
// Compares the SQL of a request with the stored list. Left out: the hook
// catalog, the history rows and the schema reads, which depend on the
// requests that ran before and on the server.
$sameSql = static function ($who, $name, array $sql) use ($t, $golden, &$captured) {
    $sql = array_values(preg_grep('/`hookEvents`|`history`|`information_schema`|VERSION\(\)/', $sql, PREG_GREP_INVERT));
    $sql = preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'TIME', $sql);
    $captured["$who: $name"] = $sql;
    $was = $golden["$who: $name"] ?? [];
    $t->check(
        "$who: $name runs the stored SQL, new: " . substr(json_encode(array_values(array_diff($sql, $was))), 0, 300),
        count($sql) > 0 && $was === $sql
    );
};
foreach (['admin' => true, 'nosites' => false] as $who => $sites) {
    siteWalkSeed($pdo, $sites);
    $rules = json_decode(siteWalkRun(__FILE__, $pdo, $people[$who], ['kind' => 'owners'])['body'], true)['rules'] ?? null;
    // The rows of a temporary maintenance host are hidden from everyone
    // (#3146). That rule reads no site.
    $regular = '(%1$s IS NULL OR %1$s NOT IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1))';
    $everyone = [
        'host' => '`hosts`.`hostID` NOT IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1)',
        'inventory' => sprintf($regular, '`inventory`.`iHostID`'),
        'macaddressassociation' => sprintf($regular, '`hostMAC`.`hmHostID`'),
    ];
    ksort($rules);
    $t->check("$who: only the maintenance visibility rules apply, got " . json_encode($rules), $everyone === $rules);
    foreach ($lists as $name => list($request, $all)) {
        $got = siteWalkRun(__FILE__, $pdo, $people[$who], $request);
        $sameSql($who, $name, $got['sql']);
        $t->check("$who: $name shows every row, got " . json_encode($got['ids']) . substr($got['body'], 0, 90), $all === $got['ids']);
        $t->check(
            "$who: $name runs no SQL on site members",
            count($got['sql']) > 0 && 0 === preg_match('/FROM `site(Host|User|Group|UserGroup)Members` WHERE `\w+SiteID`/', implode("\n", $got['sql']))
        );
    }
}
siteWalkSeed($pdo);
foreach ($scoped as $who) {
    $rules = json_decode(siteWalkRun(__FILE__, $pdo, $people[$who], ['kind' => 'owners'])['body'], true)['rules'] ?? [];
    $without = array_values(array_diff(
        ['host', 'macaddressassociation', 'agentenrollment', 'powermanagement', 'inventory', 'tasklog', 'scheduledtask', 'usertracking', 'softwarestatus'],
        array_keys($rules)
    ));
    $t->check("$who: each class that names an owner has a site rule, not so: " . json_encode($without), [] === $without);
    foreach ($lists as $name => list($request, , $north)) {
        $got = siteWalkRun(__FILE__, $pdo, $people[$who], $request);
        $t->check("$who: $name shows the rows of the site, got " . json_encode($got['ids']) . substr($got['body'], 0, 90), $north === $got['ids']);
        if (null !== $got['total']) {
            $t->check("$who: and its total agrees, got {$got['total']}", count($north) === (int)$got['total']);
        }
        if (null !== $got['whole'] && 0 === strpos($name, 'the Pending ')) {
            $t->check("$who: ... and so does the number under the list, got {$got['whole']}", count($north) === (int)$got['whole']);
        }
    }
}

// --- 2. A row of the acting person -----------------------------------------

$got = siteWalkRun(__FILE__, $pdo, 3, $route('listem', 'roleuserassociation'));
$t->check('a person who reaches the site through a role sees their own role, got ' . json_encode($got['ids']), [1] === $got['ids']);
$got = siteWalkRun(__FILE__, $pdo, 4, $route('listem', 'usergroupmember'));
$t->check('a person who reaches it through a user group sees their own membership, got ' . json_encode($got['ids']), [1] === $got['ids']);
// GET of one row gives the answer of the list.
foreach ([
    ['usergroupmember', 1, 4, true], ['usergroupmember', 2, 4, false], ['roleuserassociation', 1, 3, true],
    ['roleuserassociation', 2, 3, false], ['tasklog', 3, 2, true], ['tasklog', 4, 2, false], ['tasklog', 5, 2, false],
] as list($class, $id, $userID, $seen)) {
    $got = siteWalkRun(__FILE__, $pdo, $userID, ['kind' => 'get', 'class' => $class, 'id' => $id]);
    $answer = 404 === $got['status'] ? 'not found' : (string)(json_decode($got['body'], true)['id'] ?? $got['body']);
    $want = $seen ? (string)$id : 'not found';
    $t->check("GET $class/$id as user $userID answers $want, got $answer", $want === $answer);
}

// --- 3. Who the rule leaves alone ------------------------------------------

$macs = $route('listem', 'macaddressassociation');
foreach (['a machine request with a user' => [2, true], 'a machine request' => [0, true], 'a script with no user' => [0, false]] as $who => list($userID, $machine)) {
    $got = siteWalkRun(__FILE__, $pdo, $userID, $macs, $machine);
    $t->check("$who reads every row, got " . json_encode($got['ids']), [1, 2, 3, 4] === $got['ids']);
}
foreach (['getList', 'getIds', 'everyList', 'everyIds'] as $method) {
    $got = siteWalkRun(__FILE__, $pdo, 2, $route($method, 'macaddressassociation'));
    $t->check("$method() reads the rows of every owner, got " . json_encode($got['ids']), [1, 2, 3, 4] === $got['ids']);
}
foreach (['getNames', 'everyNames'] as $method) {
    $got = siteWalkRun(__FILE__, $pdo, 2, $route($method, 'scheduledtask'));
    $t->check("$method() reads the rows of every owner, got " . json_encode($got['ids']), [1, 2, 3, 4] === $got['ids']);
}
foreach (['getCount' => 4, 'everyCount' => 4, 'getVisibleCount' => 3] as $method => $want) {
    $got = siteWalkRun(__FILE__, $pdo, 2, $route($method, 'macaddressassociation'));
    $t->check("$method() counts $want, got {$got['body']}", $want === json_decode($got['body'], true)['data']);
}

// --- 4. The bulk actions ---------------------------------------------------

$bulk = static function ($method, $field, array $post, array $more = []) use ($page) {
    return static function (array $ids) use ($page, $method, $field, $post, $more) {
        return $page(HostManagement::class, $method, ['post' => $post, 'lists' => [$field => $ids]] + $more);
    };
};
// name => [request for some ids, a row of the north, a row of the south, table]
$actions = [
    'approve MACs' => [$bulk('pendingMacsAjax', 'pending', ['approvepending' => 1]), 1, 2, 'hostMAC'],
    'delete MACs' => [$bulk('pendingMacsAjax', 'remitems', ['confirmdel' => 1]), 1, 2, 'hostMAC'],
    'approve hosts' => [$bulk('pendingAjax', 'pending', ['approvepending' => 1]), 4, 5, 'hosts'],
    'delete hosts' => [$bulk('pendingAjax', 'remitems', ['confirmdel' => 1]), 4, 5, 'hosts'],
    'deny agents' => [$bulk('pendingAgentsAjax', 'pending', ['deny' => 1]), 1, 2, 'agentEnrollment'],
    'delete power schedules' => [
        $bulk('hostPowermanagementPost', 'rempowermanagements', ['pmdelete' => 1], ['host' => 1]), 1, 2, 'powerManagement',
    ],
];
// Runs one action on a fresh world: the answer, and the rows it changed.
$act = static function ($userID, array $request, $sites = true, array $sql = []) use ($pdo) {
    siteWalkSeed($pdo, $sites);
    foreach ($sql as $one) {
        $pdo->exec($one);
    }
    $before = siteWalkState($pdo);
    $got = siteWalkRun(__FILE__, $pdo, $userID, $request);
    $after = siteWalkState($pdo);
    $got['changed'] = array_keys(array_merge(array_diff_assoc($before, $after), array_diff_assoc($after, $before)));
    return $got;
};
foreach ($scoped as $who) {
    foreach ($actions as $name => list($request, $north, $south, $table)) {
        $got = $act($people[$who], $request([$north]));
        $t->check(
            "$who: $name works on a row of the site, got {$got['status']} " . json_encode($got['changed']) . substr($got['body'], 0, 90),
            $got['status'] < 400 && ["$table:$north"] === $got['changed']
        );
        $missing = $act($people[$who], $request([999]));
        foreach ([
            'a row of another site' => [$south], 'one row of each site' => [$north, $south], 'a missing row' => [999],
            'a row of the site and a missing row' => [$north, 999],
        ] as $what => $ids) {
            $got = $act($people[$who], $request($ids));
            $t->check("$who: $name on $what is not found, got {$got['status']}", 404 === $got['status']);
            $t->check("$who: $name on $what changes nothing, got " . json_encode($got['changed']), [] === $got['changed']);
            $t->check("$who: $name on $what answers as for a missing row", siteWalkSaid($missing) === siteWalkSaid($got));
        }
    }
    $got = $act($people[$who], $actions['approve MACs'][0]([3]));
    $t->check("$who: a MAC with no host can be approved, got " . json_encode($got['changed']), ['hostMAC:3'] === $got['changed']);
    foreach (['%', '1x', [1]] as $odd) {
        $got = $act($people[$who], $actions['approve MACs'][0]([$odd]));
        $t->check(
            "$who: the id " . json_encode($odd) . " is not found, got {$got['status']}",
            404 === $got['status'] && [] === $got['changed']
        );
    }
    $all = $page(HostManagement::class, 'pendingMacsAjax', ['post' => ['approveall' => 1]]);
    $got = $act($people[$who], $all);
    $t->check("$who: approve all approves the list, got " . json_encode($got['changed']), ['hostMAC:1', 'hostMAC:3'] === $got['changed']);
    $got = $act($people[$who], $all, true, ['DELETE FROM `hostMAC` WHERE `hmID` IN (1, 3)']);
    $t->check("$who: approve all on an empty list changes nothing, got " . json_encode($got['changed']), [] === $got['changed']);
}
foreach (['admin' => true, 'nosites' => false] as $who => $sites) {
    foreach ($actions as $name => list($request, $north, $south, $table)) {
        // The power schedule page is the page of host 1.
        $want = 'powerManagement' === $table ? ["$table:$north"] : ["$table:$north", "$table:$south"];
        $got = $act($people[$who], $request([$north, $south]), $sites);
        $t->check(
            "$who: $name works on both sites, got {$got['status']} " . json_encode($got['changed']) . substr($got['body'], 0, 90),
            $got['status'] < 400 && $want === $got['changed']
        );
        $sameSql($who, $name, $got['sql']);
    }
    $got = $act($people[$who], $actions['approve MACs'][0]([999]), $sites);
    $t->check("$who: approving a missing MAC keeps its answer, got {$got['status']}", 202 === $got['status']);
    $sameSql($who, 'approve a missing MAC', $got['sql']);
    $got =$act($people[$who], $page(HostManagement::class, 'pendingMacsAjax', ['post' => ['approveall' => 1]]), $sites);
    $t->check(
        "$who: approve all approves every pending MAC, got " . json_encode($got['changed']),
        ['hostMAC:1', 'hostMAC:2', 'hostMAC:3'] === $got['changed']
    );
    $sameSql($who, 'approve all', $got['sql']);
}
$got = $act(2, $actions['delete power schedules'][0]([3]));
$t->check(
    "the page of host 1 deletes no schedule of host 3 and says so, got " . json_encode($got['changed']) . substr($got['body'], 0, 90),
    false !== strpos($got['body'], 'This host has none of the selected schedules.') && [] === $got['changed']
);
// The enrollment row records the removed key.
foreach ([1 => [200, ['hostAgents:1', 'agentEnrollment:4']], 2 => [404, []]] as $hostID => list($status, $changed)) {
    $got = $act(2, $page(HostManagement::class, 'removeAgentSeatAjax', ['get' => ['id' => $hostID], 'post' => ['os' => 'linux']]));
    $t->check(
        "removing the agent seat of host $hostID answers $status, got {$got['status']} " . json_encode($got['changed']),
        $status === $got['status'] && $changed === $got['changed']
    );
}
// A delete of a pending host needs host.delete, an approve does not.
$last = (int)$pdo->query('SELECT MAX(`alID`) FROM `auditLog`')->fetchColumn();
$got = $act(2, $actions['delete hosts'][0]([4]) + ['without' => ['host.delete']]);
$denied = $pdo->query("SELECT `alType`, `alPermission` FROM `auditLog` WHERE `alID` > $last AND `alOutcome` = 'denied'")->fetchAll(\PDO::FETCH_NUM);
$t->check('... and the audit log holds that refusal once, got ' . json_encode($denied), [['access.inline', 'host.delete']] === $denied);
$t->check(
    "deleting a pending host without host.delete is refused, got {$got['status']} " . json_encode($got['changed']),
    403 === $got['status'] && [] === $got['changed']
);
$got = $act(2, $actions['approve hosts'][0]([4]) + ['without' => ['host.delete']]);
$t->check('approving a pending host needs no host.delete, got ' . json_encode($got['changed']), ['hosts:4'] === $got['changed']);
// A plugin that refuses a host of the site, and a row read that fails.
foreach ([
    'a MAC of a host a plugin refuses' => ['approve MACs', 1, ['refuse' => 1]],
    'a pending host a plugin refuses' => ['approve hosts', 4, ['refuse' => 4]],
    'a MAC whose row read fails' => ['approve MACs', 1, ['fail' => 'SELECT COUNT(*) AS `cnt` FROM `hostMAC`']],
    'a pending host whose row read fails' => ['approve hosts', 4, ['fail' => 'SELECT COUNT(*) AS `cnt` FROM `hosts`']],
] as $what => list($name, $id, $more)) {
    $got = $act(2, $actions[$name][0]([$id]) + $more);
    $t->check(
        "$what is not found and does not change, got {$got['status']} " . json_encode($got['changed']),
        404 === $got['status'] && [] === $got['changed']
    );
    if (isset($more['fail'])) {
        $t->check("... and that read ran", false !== strpos(implode("\n", $got['sql']), $more['fail']));
    }
}

$got = $act(2, $page(HostManagement::class, 'pendingMacsAjax', ['post' => ['approveall' => 1]]) + ['refuse' => 1]);
$t->check('approve all leaves out the MAC of a host a plugin refuses, got ' . json_encode($got['changed']), ['hostMAC:3'] === $got['changed']);
// A bulk write of the person's own row is judged by its group, not by the
// read rule for a person's own rows. User group 9 is of no site.
$own = [
    "INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (9, 'no site')",
    'INSERT INTO `userGroupMembers` (`ugmID`, `ugmGroupID`, `ugmUserID`) VALUES (9, 9, 2)',
];
$got = $act(2, $route('ids', 'usergroupmember', ['id' => 9]), true, $own);
$t->check('a person reads their own membership, got ' . json_encode($got['ids']), [9] === $got['ids']);
$got = $act(2, $route('assertRowsVisible', 'usergroupmember', [9]), true, $own);
$t->check("... and a bulk write of it is not found, got {$got['status']}", 404 === $got['status']);

if ('--capture' === ($argv[1] ?? '')) {
    file_put_contents($fixture, json_encode($captured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo 'captured ' . count($captured) . " requests; run the test again\n";
}

/**
 * The part of an answer that a person reads.
 *
 * @param array $got the answer
 *
 * @return array
 */
function siteWalkSaid(array $got)
{
    return array_diff_key((array)json_decode($got['body'], true), ['requestId' => 1, 'instance' => 1]);
}

$t->finish();
