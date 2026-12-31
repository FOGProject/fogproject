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
 * An agent request with no host is of the caller's sites when a host there
 * holds one of its MACs and no host outside does (#4519). The list, the total,
 * Approve and Deny agree about it, on the page and in the REST route.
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
// The parent decodes the large answers of section 5.
ini_set('memory_limit', '1G');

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
    // Request 3 has no host and no MAC. Section 5 has more of its kind.
    'the Pending Agents page' => [$page(HostManagement::class, 'getPendingAgentList'), [1, 2, 3], [1]],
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

// --- 5. The agent requests with no host (#4519) ----------------------------

// Host 6 waits for approval and is in no site, as the host of a new machine.
// MAC 3 has no host. MAC 1 waits for approval on host 1.
$unbound = [
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (6, 'new', 1)",
    "INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPrimary`) VALUES (5, 4, '02:00:00:00:00:05', 1), (6, 6, '02:00:00:00:00:06', 1)",
];
// id => [the MACs, of the north]
$requests = [
    11 => [['02:00:00:00:00:04'], true],
    12 => [['02:00:00:00:00:02'], false],
    13 => [['02:00:00:00:00:04', '02:00:00:00:00:02'], false],
    14 => [['02:00:00:00:00:0a'], false],
    15 => [[], false],
    16 => [['02:00:00:00:00:06'], false],
    17 => [['02:00:00:00:00:01'], true],
    18 => [['02:00:00:00:00:03'], false],
    19 => [['02:00:00:00:00:04', '02:00:00:00:00:06'], false],
    20 => [['02:00:00:00:00:0A', '02-00-00-00-00-04'], true],
    21 => [['02:00:00:00:00:05'], true],
    22 => ['02:00:00:00:00:04 is not a list', false],
];
foreach ($requests as $id => list($macs)) {
    // The serial is not a MAC, whatever it looks like.
    $unbound[] = "INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`) VALUES "
        . "($id, 'u$id', 'csr', '" . json_encode(['system_serial' => '02:00:00:00:00:04', 'macs' => $macs]) . "', 'pending')";
}
$ofNorth = array_keys(array_filter($requests, static function ($request) {
    return $request[1];
}));
$agentPage = $page(HostManagement::class, 'getPendingAgentList');
$agentRoute = $route('agentEnrollments');
$agentCount = $route('getVisibleCount', 'agentenrollment', ['state' => 'pending']);
$decide = static function ($id, $what) use ($bulk, $route) {
    return [
        'the page' => $bulk('pendingAgentsAjax', 'pending', ['approve' === $what ? 'approvepending' : 'deny' => 1])([$id]),
        'the REST route' => $route('agentEnrollmentDecide', $id, $what),
    ];
};
$seed = static function ($sites = true, array $more = []) use ($pdo, $unbound) {
    siteWalkSeed($pdo, $sites);
    foreach (array_merge($unbound, $more) as $sql) {
        $pdo->exec($sql);
    }
};
foreach (['admin' => true, 'nosites' => false, 'member' => true, 'role' => true, 'usergroup' => true] as $who => $sites) {
    $seed($sites);
    $limited = in_array($who, $scoped, true);
    $want = $limited ? array_merge([1], $ofNorth) : array_merge([1, 2, 3], array_keys($requests));
    foreach (['the page' => $agentPage, 'the REST route' => $agentRoute] as $where => $request) {
        $got = siteWalkRun(__FILE__, $pdo, $people[$who], $request);
        $t->check("$who: no host: the list of $where, got " . json_encode($got['ids']) . substr($got['body'], 0, 90), $want === $got['ids']);
    }
    $got = siteWalkRun(__FILE__, $pdo, $people[$who], $agentCount);
    $t->check("$who: no host: the total agrees, got {$got['body']}", count($want) === json_decode($got['body'], true)['data']);
}
// The read of one row, which has no route for this class here.
$seed();
foreach ([1 => true, 2 => false] + array_combine(array_keys($requests), array_column($requests, 1)) as $id => $north) {
    $got = siteWalkRun(__FILE__, $pdo, 2, ['kind' => 'get', 'class' => 'agentenrollment', 'id' => $id]);
    $t->check(
        "no host: a read of request $id alone " . ($north ? 'works' : 'is not found') . ", got {$got['status']}",
        $north ? $id === (int)(json_decode($got['body'], true)['id'] ?? 0) : 404 === $got['status']
    );
}
foreach (['admin', 'member'] as $who) {
    foreach ($requests as $id => list(, $north)) {
        foreach (['deny', 'approve'] as $what) {
            foreach ($decide($id, $what) as $where => $request) {
                $got = $act($people[$who], $request, true, $unbound);
                $seen = 'admin' === $who || $north;
                // A request with no host has nothing to approve.
                $answer = $seen ? ('deny' === $what ? 200 : ('the page' === $where ? 400 : 409)) : 404;
                $t->check(
                    "$who: no host: $what request $id on $where answers $answer, got {$got['status']} " . substr($got['body'], 0, 90),
                    $answer === $got['status'] || (200 === $answer && in_array($got['status'], [0, 202], true))
                );
                $t->check(
                    "$who: no host: $what request $id on $where changes what it says, got " . json_encode($got['changed']),
                    ('deny' === $what && $seen ? ["agentEnrollment:$id"] : []) === $got['changed']
                );
            }
        }
    }
}
foreach ($decide(12, 'deny') as $where => $request) {
    $hidden = $act(2, $request, true, $unbound);
    $missing = $act(2, $decide(999, 'deny')[$where], true, $unbound);
    $t->check("no host: a hidden request answers as a missing one on $where", siteWalkSaid($missing) === siteWalkSaid($hidden));
}
$got = $act(2, $bulk('pendingAgentsAjax', 'pending', ['deny' => 1])([11, 12]), true, $unbound);
$t->check('no host: a hidden request refuses the whole batch, got ' . json_encode($got['changed']), 404 === $got['status'] && [] === $got['changed']);
// A read that fails shows nothing and decides nothing.
foreach (['the requests' => 'AS `identity` FROM', 'the owners' => 'AS `mac`, ('] as $what => $text) {
    $seed();
    $got = siteWalkRun(__FILE__, $pdo, 2, $agentPage + ['fail' => $text]);
    $t->check(
        "no host: the read of $what fails: the list has the rows with a host only, got " . json_encode($got['ids']),
        [1] === $got['ids'] && false !== strpos(implode("\n", $got['sql']), $text)
    );
    foreach ($decide(11, 'deny') as $where => $request) {
        $got = $act(2, $request + ['fail' => $text], true, $unbound);
        $t->check(
            "no host: the read of $what fails: Deny on $where is not found, got {$got['status']} " . json_encode($got['changed']),
            404 === $got['status'] && [] === $got['changed']
        );
    }
}
// A read that fails after the first blocks is a 500, not half a list. Only the
// last request has a conflict, so only the last block reads the MAC owners.
$late = [];
for ($i = 100; $i < 300; $i++) {
    $late[] = "($i, 'l$i', 'csr', '{}', 'pending', '')";
}
$late[] = "(999, 'l999', 'csr', '{\"macs\":[\"02:00:00:00:00:04\"]}', 'pending', 'identity-conflict')";
$late = ['INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`, `aeReason`) VALUES '
    . implode(', ', $late)];
$text = '`hmHostID` AS `id`, `hostName`';
foreach (['the page' => $agentPage, 'the REST route' => $agentRoute] as $where => $request) {
    $seed(true, $late);
    $got = siteWalkRun(__FILE__, $pdo, 1, $request);
    $t->check(
        "a late block of $where: the whole list is three blocks, got " . count((array)$got['ids']),
        216 === count((array)$got['ids']) && 1 === substr_count(implode("\n", $got['sql']), $text)
    );
    $got = siteWalkRun(__FILE__, $pdo, 1, $request + ['fail' => $text, 'web' => true]);
    $sql = implode("\n", $got['sql']);
    $t->check(
        "a late block of $where: its read ran after the first blocks and failed",
        1 === substr_count($sql, $text) && false !== strpos($got['body'], 'the hosts of the MAC addresses could not be read')
    );
    $t->check("a late block of $where: the answer is a 500, got {$got['status']}", 500 === $got['status']);
    $t->check(
        "a late block of $where: no byte of the list is sent, got " . substr($got['body'], 0, 90),
        false === strpos($got['body'], '"data"') && false === strpos($got['body'], '"fingerprint"')
    );
}
// Hundreds of requests cost a few block reads, not a query each.
$seed();
$few = count(siteWalkRun(__FILE__, $pdo, 2, $agentRoute)['sql']);
$rows = [];
for ($i = 100; $i < 700; $i++) {
    $rows[] = "($i, 'm$i', 'csr', '{\"macs\":[\"02:00:00:00:00:04\",\"02:00:00:01:" . sprintf('%02x:%02x', $i >> 8, $i & 255) . "\"]}', 'pending')";
}
$seed(true, ['INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`) VALUES ' . implode(', ', $rows)]);
$got = siteWalkRun(__FILE__, $pdo, 2, $agentRoute);
$t->check(
    'no host: 600 more requests are listed, got ' . count((array)$got['ids']),
    count($ofNorth) + 601 === count((array)$got['ids'])
);
$t->check("no host: ... with a few more queries, got $few and then " . count($got['sql']), count($got['sql']) <= $few + 24);
// Anyone can send requests, as large as the columns take. They are of no site
// and cost little memory. Each has a MAC of the north.
$big = static function ($count, $macs) use ($pdo) {
    $add = $pdo->prepare(
        'INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`, `aeReason`) '
        . "VALUES (?, ?, REPEAT('c', 60000), ?, 'pending', 'identity-conflict')"
    );
    $pdo->beginTransaction();
    for ($i = 1000; $i < 1000 + $count; $i++) {
        $sent = ['02:00:00:00:00:04'];
        for ($n = 1; $n < $macs; $n++) {
            $sent[] = sprintf('06:%02x:%02x:00:%02x:%02x', $i >> 8, $i & 255, $n >> 8, $n & 255);
        }
        $add->execute([$i, "b$i", json_encode(['system_serial' => "S$i", 'macs' => $sent])]);
    }
    $pdo->commit();
};
// The default limit of PHP and of FOG_MEMORY_LIMIT.
$limit = ['memory' => '128M'];
$audit = $route('getVisibleCount', 'auditlog');
$requestsOf = ['the page' => $agentPage, 'the REST route' => $agentRoute, 'the total' => $agentCount, 'the audit total' => $audit];
$seed();
$was = [];
foreach ($requestsOf as $where => $request) {
    $was[$where] = siteWalkRun(__FILE__, $pdo, 2, $request + $limit);
}
$big(1000, 3000);
foreach ($requestsOf as $where => $request) {
    $got = siteWalkRun(__FILE__, $pdo, 2, $request + $limit);
    $t->check(
        "no host: 1000 large requests change nothing on $where, got " . count($got['sql']) . ' queries, ' . substr($got['body'], -150),
        $was[$where]['body'] === $got['body'] && '' !== $got['body'] && count($got['sql']) <= count($was[$where]['sql']) + 4
    );
}
$got = siteWalkRun(__FILE__, $pdo, 1, $agentPage + $limit);
$rows = (array)(json_decode($got['body'], true)['data'] ?? []);
$last = end($rows);
$t->check(
    'admin: 1000 large requests are listed, got ' . count($rows) . ' with ' . count($got['sql']) . ' queries, ' . substr($got['body'], -150),
    count($requests) + 1003 === count($rows) && count($got['sql']) < 150
);
$t->check(
    'admin: ... each with its serial and the first MACs',
    'S1999' === ($last['identity']['system_serial'] ?? '') && 64 === count($last['identity']['macs'] ?? [])
);
// One MAC over the limit hides a short request too.
$seed();
$big(1, 64);
$got = siteWalkRun(__FILE__, $pdo, 2, $agentRoute);
$t->check('no host: a request with 64 MACs is listed, got ' . json_encode($got['ids']), in_array(1000, (array)$got['ids'], true));
$seed();
$big(1, 65);
$got = siteWalkRun(__FILE__, $pdo, 2, $agentRoute);
$t->check('no host: one with 65 is not, got ' . json_encode($got['ids']), array_merge([1], $ofNorth) === $got['ids']);
// The hosts of many conflicts cost one query for each block of rows. MAC 1
// waits for approval on host 1, so it names no host. Host 6 is in no site.
$add = $pdo->prepare(
    'INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`, `aeReason`) '
    . "VALUES (?, ?, ?, 'csr', ?, 'pending', ?)"
);
$seed();
$hosts = $pdo->query("SELECT `hmMAC`, `hmHostID` FROM `hostMAC` WHERE `hmPending` = 0 AND `hmHostID` > 0")->fetchAll(\PDO::FETCH_KEY_PAIR);
$name = $pdo->query('SELECT `hostID`, `hostName` FROM `hosts`')->fetchAll(\PDO::FETCH_KEY_PAIR);
$shown = static function (array $ids) use ($name) {
    return array_map(static function ($id) use ($name) {
        return ['id' => $id, 'name' => $name[$id]];
    }, $ids);
};
$other = (int)$hosts['02:00:00:00:00:06'];
$north = (int)$hosts['02:00:00:00:00:04'];
$conflicts = [
    // id => [bound host, MACs, reason, the admin sees, the member sees]
    2001 => [1, ['02-00-00-00-00-05', '02:00:00:00:00:06', '02:00:00:00:00:01'], 'identity-conflict', [4, $other], [4]],
    2002 => [1, ['02:00:00:00:00:06', '02:00:00:00:00:05'], 'identity-conflict', [$other, 4], [4]],
    2003 => [4, ['02:00:00:00:00:05', '02:00:00:00:00:06'], 'identity-conflict', [$other], []],
    2004 => [1, ['02:00:00:00:00:05'], 'rebind', [], []],
    2005 => [1, ['02:00:00:00:00:05', 'not a MAC'], 'identity-conflict', [], []],
];
foreach ($conflicts as $id => list($bound, $macs, $reason)) {
    $add->execute([$id, $bound, "c$id", json_encode(['macs' => $macs]), $reason]);
}
foreach ([1 => 3, 2 => 4] as $userID => $column) {
    $got = array_column(json_decode(siteWalkRun(__FILE__, $pdo, $userID, $agentRoute)['body'], true)['data'], 'conflictHosts', 'id');
    foreach ($conflicts as $id => $row) {
        $t->check(
            "user $userID: request $id names its other hosts, got " . json_encode($got[$id] ?? null),
            $shown($row[$column]) === ($got[$id] ?? null)
        );
    }
}
$seed();
$few = [];
foreach ([1, 2] as $userID) {
    $few[$userID] = count(siteWalkRun(__FILE__, $pdo, $userID, $agentPage)['sql']);
}
$big(1000, 64);
foreach ([1, 2] as $userID) {
    $got = siteWalkRun(__FILE__, $pdo, $userID, $agentPage + $limit);
    $rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'conflictHosts', 'id');
    $t->check(
        "user $userID: 1000 conflicts with 64 MACs name their host, got " . json_encode($rows[1999] ?? null) . ' with ' . count($got['sql']) . ' queries',
        $shown([$north]) === ($rows[1999] ?? null) && count($got['sql']) <= $few[$userID] + 80
    );
}

// An identity costs little memory, whatever it holds.
$own = '"macs":["02:00:00:00:00:04"]';
$fill = static function ($item) use ($own) {
    return '{"system_serial":"S",' . $own . ',"x":[' . implode(',', array_fill(0, intdiv(16000, strlen($item) + 1), $item)) . ']}';
};
$long = str_repeat('k', 15000);
$shapes = [
    'small objects' => [500, $fill('{"a":0}')],
    'small lists' => [500, $fill('[0]')],
    'deep lists' => [5, '{"system_serial":"S",' . $own . ',"x":' . str_repeat('[', 500) . str_repeat(']', 500) . '}'],
    'objects up to the limit' => [1000, '{"system_serial":"S",' . $own . ',"x":[' . implode(',', array_fill(0, 250, '{"a":0}')) . ']}'],
];
foreach ($shapes as $what => list($count, $text)) {
    $seed();
    $pdo->beginTransaction();
    for ($i = 3000; $i < 3000 + $count; $i++) {
        $add->execute([$i, null, "s$i", $text, 'identity-conflict']);
    }
    $pdo->commit();
    foreach ([1, 2] as $userID) {
        foreach (['the page' => $agentPage, 'the REST route' => $agentRoute] as $where => $request) {
            $got = siteWalkRun(__FILE__, $pdo, $userID, $request + $limit);
            $rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'identity', 'id');
            $end = $rows[2999 + $count] ?? null;
            $t->check(
                "user $userID: $count identities of $what are listed on $where, got " . count($rows) . ' ' . substr($got['body'], -120),
                'S' === ($end['system_serial'] ?? '') && ['02:00:00:00:00:04'] === ($end['macs'] ?? []) && !isset($end['x'])
            );
        }
    }
}
// Keys of any length in a list go too.
$seed();
$add->execute([3000, 1, 'k', json_encode(['macs' => [$long => '02:00:00:00:00:04', 'b' => str_repeat('m', 5000)]]), 'rebind']);
$add->execute([3001, 1, 'l', json_encode(['system_uuid' => [$long => 'u'], 'macs' => [], 'x' => $long]), 'rebind']);
// What an agent sends stays as it is, also a field this server does not know.
$agent = json_encode([
    'system_uuid' => '4c4c4544-0031-4a10-8052-b4c04f4a3101', 'system_serial' => 'SER é', 'board_serial' => '', 'chassis_asset' => 'a, "b"',
    'memory_serials' => ['80AD', ''], 'smbios_version' => '3.2.0', 'macs' => array_map(static function ($i) {
        return sprintf('06:00:00:00:%02x:%02x', $i >> 8, $i & 255);
    }, range(1, 300)),
    'warnings' => ['DMI: no such file'], 'disks' => [['name' => 'sda', 'size' => 1.5, 'parts' => [1, null, true]], ['name' => 'sdb']],
    '_directoryIdentity' => ['required' => true],
]);
$add->execute([3002, 1, 'a', $agent, 'rebind']);
$got = siteWalkRun(__FILE__, $pdo, 1, $agentRoute);
$rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'identity', 'id');
$t->check(
    'a list with long keys is cut, got ' . strlen((string)json_encode($rows[3000] ?? null)) . ' bytes',
    ['macs' => ['02:00:00:00:00:04', str_repeat('m', 17)]] === ($rows[3000] ?? null)
);
$t->check('so is a text field sent as a list', ['system_uuid' => ['u'], 'macs' => []] === ($rows[3001] ?? null));
$t->check(
    'the identity of an agent is as it was, byte for byte',
    false !== strpos($got['body'], '"identity":' . json_encode(json_decode($agent, true), JSON_UNESCAPED_UNICODE) . ',')
);
// Adds requests with one identity, from id 4000 on.
$copies = static function ($count, array $identity, $reason) use ($pdo, $add) {
    $add->execute([4000, null, 'e4000', json_encode($identity), $reason]);
    for ($have = 1; $have < $count; $have *= 2) {
        $pdo->exec(
            'INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`, `aeReason`) '
            . "SELECT `aeID` + $have, CONCAT('e', `aeID` + $have), 'csr', `aeIdentity`, 'pending', `aeReason` "
            . 'FROM `agentEnrollment` WHERE `aeID` BETWEEN 4000 AND ' . (3999 + min($have, $count - $have))
        );
    }
};
// One character can use four bytes, and twelve in the answer.
$seed();
$copies(6000, ['system_serial' => str_repeat('😀', 40), 'macs' => array_fill(0, 42, str_repeat('😀', 128))], 'unknown-host');
foreach (['the page' => $agentPage, 'the REST route' => $agentRoute] as $where => $request) {
    $got = siteWalkRun(__FILE__, $pdo, 1, $request + $limit);
    $rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'identity', 'id');
    $t->check(
        "6000 requests with 42 long texts as MACs are listed on $where, got " . count($rows) . ' ' . substr($got['body'], -120),
        ['system_serial' => str_repeat('😀', 16), 'macs' => array_fill(0, 42, '😀😀😀😀')] === ($rows[9999] ?? null)
    );
}
// A control character can use six bytes in the answer. The last of many cut
// identities have no MACs.
$long = str_repeat("\x01", 128);
$seed();
$copies(9900, ['system_serial' => "S$long", 'memory_serials' => array_fill(0, 8, $long), 'macs' => array_fill(0, 64, substr($long, 0, 17)), 'x' => str_repeat('k', 3000)], 'unknown-host');
$got = siteWalkRun(__FILE__, $pdo, 1, $agentPage + $limit);
$rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'identity', 'id');
$t->check(
    '9900 requests of control characters are listed, got ' . count($rows) . ' ' . substr($got['body'], -120),
    ['system_serial' => 'S', 'memory_serials' => array_fill(0, 8, '')] === ($rows[13899] ?? null)
);
// Large identities in full, and then the largest cut ones: a quote uses two
// bytes in the answer.
$long = str_repeat('"', 128);
$text = json_encode(['x' => str_repeat('k', 16300)]);
$seed();
$pdo->beginTransaction();
for ($i = 1000; $i < 3000; $i++) {
    $add->execute([$i, null, "f$i", $text, 'unknown-host']);
}
$pdo->commit();
$copies(7900, array_fill_keys(['system_uuid', 'system_serial', 'board_serial', 'chassis_asset'], $long)
    + ['memory_serials' => array_fill(0, 8, $long), 'macs' => array_fill(0, 64, substr($long, 0, 17)), 'x' => str_repeat('k', 13000)], 'unknown-host');
$short = substr($long, 0, 64);
$short = array_fill_keys(['system_uuid', 'system_serial', 'board_serial', 'chassis_asset'], $short) + ['memory_serials' => array_fill(0, 8, $short)];
foreach (['the page' => $agentPage, 'the REST route' => $agentRoute] as $where => $request) {
    $got = siteWalkRun(__FILE__, $pdo, 1, $request + ['memory' => '98M']);
    $rows = array_column((array)(json_decode($got['body'], true)['data'] ?? []), 'identity', 'id');
    // The blocks are joined as one json_encode() writes the whole list.
    $t->check(
        "the answer of $where is the JSON of the whole list",
        $got['body'] === json_encode(json_decode($got['body']), JSON_UNESCAPED_UNICODE)
    );
    $t->check(
        "2000 large identities and 7900 cut ones leave 30 MB on $where, got " . count($rows) . ' ' . substr($got['body'], -120),
        json_decode($text, true) === ($rows[2999] ?? null)
        && $short + ['macs' => array_fill(0, 64, substr($long, 0, 17))] === ($rows[4100] ?? null)
        && $short === ($rows[11899] ?? null)
    );
}
// An object cannot have a key that starts with a null byte.
$seed();
$add->execute([3000, 1, 'n', '{"system_serial":"S","\u0000x":1}', 'rebind']);
$got = siteWalkRun(__FILE__, $pdo, 1, $agentPage);
$t->check('a null byte in a key hides no request on the page, got ' . substr($got['body'], 0, 120), in_array(3000, (array)$got['ids'], true));
// The page says when more requests wait than the list shows (#4534). A
// limited person learns nothing about the requests of other sites.
$waiting = $page(HostManagement::class, 'pendingAgents');
$line = 'Only the oldest 10,000 requests are shown. Deny the ones that you do not know to see the rest.';
$most = \FOG\Base\FOGManagerController::MAX_ROWS;
$seed();
$base = (int)$pdo->query("SELECT COUNT(*) FROM `agentEnrollment` WHERE `aeState` = 'pending'")->fetchColumn();
foreach ([
    'at the limit' => [$most - $base, '02:00:00:00:00:02', 1, 0],
    'over it' => [$most - $base + 1, '02:00:00:00:00:02', 1, 1],
    'over it, all of another site' => [$most + 1, '02:00:00:00:00:02', 2, 0],
    'over it, of the own site' => [$most + 1, '02:00:00:00:00:04', 2, 1],
] as $what => list($count, $mac, $userID, $times)) {
    $seed();
    $copies($count, ['macs' => [$mac]], 'unknown-host');
    $got = siteWalkRun(__FILE__, $pdo, $userID, $waiting + $limit);
    $t->check(
        "user $userID, $what: the page prints the line $times times, got " . substr_count($got['body'], $line) . ' in ' . substr($got['body'], 0, 200),
        $times === substr_count($got['body'], $line) && false !== strpos($got['body'], 'id="dataTable"')
    );
}
$got = siteWalkRun(__FILE__, $pdo, 2, $agentRoute + $limit);
$t->check('the list stops at the limit, got ' . count((array)$got['ids']), $most === count((array)$got['ids']));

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
