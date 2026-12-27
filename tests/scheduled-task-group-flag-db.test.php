<?php
/**
 * A scheduled task's isGroupTask is 0 or 1 for every writer and reader (#3697).
 *
 * THE RISK. The column scheduledTasks.stIsGroup is text and the API stored
 * what a client sent. A stored "y" ran as a group, but the site check read it
 * as a host, so a user who is limited to a site could move the schedule of a
 * group that has hosts outside the site. The lists and the delete clean-up
 * read its group ID as a host ID.
 *
 * WHAT THIS RUNS, on a real per-run database:
 *  1. The real router, as a user of one site: an edit of a mixed group's
 *     schedule that holds "y" is refused by PUT, PATCH and join, as for 1.
 *     A sent value is judged as the value that is stored.
 *  2. Each accepted and each refused value, through POST, PUT, PATCH and
 *     join, on both URL prefixes, and through set() and a file import.
 *  3. The schema step gh3697-scheduled-task-group-flag, the clean-up of a
 *     host and a group delete, and the list of a site user, on rows that
 *     held "y".
 *
 * Usage: FOG_TEST_DSN=... php tests/scheduled-task-group-flag-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP scheduled task group flag: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\ScheduledTask;
use FOG\Items\Schema;
use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the rules read.
$pdo->exec("SET SESSION sql_mode = ''");
// User 1 is on the site. So are hosts 901, 903 and 905, and groups 901, 903
// and 906. Group 901 is mixed. An ID names a host and a group, on purpose.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (901, 'h901'), (902, 'h902'), (903, 'h903'), (905, 'h905'), (906, 'h906')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (901, 'g901'), (903, 'g903'), (905, 'g905'), (906, 'g906')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (901, 901), (902, 901), (901, 903), (903, 903), (902, 905), (903, 906)');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 901), (901, 903), (901, 905)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 901), (901, 903), (901, 906)');
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");

$scoped = ['SNAP_PERMS' => 'task.view,task.create,task.edit,task.delete,task.task,scheduledtask.view,'
    . 'scheduledtask.create,scheduledtask.edit,scheduledtask.delete,host.view,group.view,tasktype.1'];
$put = static function ($id, $flag, $target, $name = 'was') use ($pdo) {
    $pdo->prepare(
        'REPLACE INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`, `stActive`) '
        . "VALUES (?, ?, 'S', 1, ?, ?, '1')"
    )->execute([$id, $name, $flag, $target]);
};
$row = static function ($id) use ($pdo) {
    $found = $pdo->query("SELECT `stName`, `stIsGroup`, `stGroupHostID` FROM `scheduledTasks` WHERE `stID` = $id")
        ->fetch(\PDO::FETCH_NUM);

    return $found ? implode('|', $found) : 'no row';
};
$rows = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `scheduledTasks`')->fetchColumn();
};
$call = static function ($method, $uri, array $body, array $env = []) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($body), $env);
};
// An edit of schedule 1, by each route: [method, uri, more body].
$edits = [
    'PUT' => ['PUT', '/fog/scheduledtask/1', []],
    'v1 PATCH' => ['PATCH', '/fog/api/v1/scheduledtask/1', []],
    'join' => ['PUT', '/fog/scheduledtask/join', ['ids' => [1]]],
];

// 1. The site check, on a stored value and on a sent one.
foreach (['y', '1'] as $stored) {
    foreach ($edits as $door => list($method, $uri, $more)) {
        foreach (
            [
                'to a group of the site' => ['hostID' => 903],
                'to a host of the site' => ['isGroupTask' => 'no', 'hostID' => 903],
                'off' => ['isActive' => 0],
            ] as $what => $body
        ) {
            $put(1, $stored, 901);
            $r = $call($method, $uri, $body + $more, $scoped);
            $t->check(
                "$door by a site user turns a mixed group's stored $stored $what: 403 and unchanged, got "
                . $r['status'] . ' ' . $row(1),
                403 === $r['status'] && "was|$stored|901" === $row(1)
            );
        }
        // A client that sends back what it read, with a new name.
        $put(1, $stored, 901);
        $r = $call($method, $uri, ['name' => 'new', 'isGroupTask' => $stored] + $more, $scoped);
        $t->check(
            "$door by a site user may still rename a mixed group's stored $stored, got " . $r['status'] . ' ' . $row(1),
            $r['status'] < 300 && 1 === preg_match('/^new\|(1|' . $stored . ')\|901$/', $row(1))
        );
    }
}
// v2 takes the flag as a boolean, so the stored text is the risk there.
foreach (['y', '1'] as $stored) {
    foreach ([['hostId' => 903], ['isGroupTask' => false, 'hostId' => 903], ['isActive' => false]] as $body) {
        $put(1, $stored, 901);
        $r = $call('PATCH', '/fog/api/v2/scheduled-tasks/1', $body, $scoped);
        $t->check(
            "v2 PATCH by a site user of a mixed group's stored $stored with " . json_encode($body)
            . ': 403 and unchanged, got ' . $r['status'] . ' ' . $row(1) . ' ' . substr((string)$r['body'], 0, 200),
            403 === $r['status'] && "was|$stored|901" === $row(1)
        );
    }
}
$new = ['name' => 'was', 'type' => 'S', 'taskTypeID' => 1];
foreach (
    [
        ["a mixed group's ID", 'YES', 901, 403],
        ['a group ID of the site that is a host outside the site', 'n', 906, 404],
        ['a host ID of the site that is a group outside the site', true, 905, 404],
    ] as list($what, $sent, $target, $want)
) {
    $before = $rows();
    $r = $call('POST', '/fog/scheduledtask', $new + ['isGroupTask' => $sent, 'hostID' => $target], $scoped);
    $t->check(
        'POST by a site user of ' . json_encode($sent) . " with $what: $want and no row, got " . $r['status'],
        $want === $r['status'] && $before === $rows()
    );
}
$r = $call('POST', '/fog/scheduledtask', $new + ['isGroupTask' => 'No', 'hostID' => 905], $scoped);
$t->check('POST by a site user of "No" with a host of the site is made, got ' . $r['status'], $r['status'] < 300);

// 2. The values.
$accepted = [
    [1, [true, 1, '1', 'true', 'Yes', 'y', 'oN']],
    [0, [false, 0, '0', '', 'FALSE', 'no', 'N', 'off']],
];
$refused = ['maybe', 2, -1, '01', ' 1', 1.5, ['1'], ['a' => 1]];
foreach ($accepted as list($want, $values)) {
    foreach ($values as $sent) {
        $says = json_encode($sent);
        $r = $call('POST', '/fog/scheduledtask', $new + ['isGroupTask' => $sent, 'hostID' => 903]);
        $id = (int)(json_decode((string)$r['body'], true)['id'] ?? 0);
        $t->check("POST $says stores $want, got " . $r['status'] . ' ' . $row($id), 200 === $r['status'] && "was|$want|903" === $row($id));
        foreach ($edits as $door => list($method, $uri, $more)) {
            $put(1, (string)(1 - $want), 903);
            $r = $call($method, $uri, ['isGroupTask' => $sent] + $more);
            $t->check("$door $says stores $want, got " . $r['status'] . ' ' . $row(1), $r['status'] < 300 && "was|$want|903" === $row(1));
        }
        $item = (new ScheduledTask())->set('isGroupTask', $sent);
        $t->check("set() of $says reads as $want", $want === $item->get('isGroupTask') && (bool)$want === $item->isGroupBased());
    }
}
// 902 is a host and no group, so the target is looked up by the stored value.
foreach ($edits as $door => list($method, $uri, $more)) {
    $put(1, '1', 903);
    $r = $call($method, $uri, ['isGroupTask' => 'no', 'hostID' => 902] + $more);
    $t->check("$door of \"no\" finds the target as a host, got " . $r['status'] . ' ' . $row(1), $r['status'] < 300 && 'was|0|902' === $row(1));
}
$put(1, '1', 903);
foreach ($refused as $sent) {
    $says = json_encode($sent);
    foreach (['/fog' => 400, '/fog/api/v1' => 422] as $prefix => $want) {
        $before = $rows();
        $r = $call('POST', "$prefix/scheduledtask", $new + ['isGroupTask' => $sent, 'hostID' => 903]);
        $t->check("$prefix POST $says answers $want and makes no row, got " . $r['status'], $want === $r['status'] && $before === $rows());
    }
    foreach ($edits as $door => list($method, $uri, $more)) {
        $want = 'v1 PATCH' === $door ? 422 : 400;
        $r = $call($method, $uri, ['name' => 'new', 'isGroupTask' => $sent] + $more);
        $t->check("$door $says answers $want and stores nothing, got " . $r['status'] . ' ' . $row(1), $want === $r['status'] && 'was|1|903' === $row(1));
    }
    $thrown = false;
    try {
        (new ScheduledTask())->set('isGroupTask', $sent);
    } catch (\InvalidArgumentException $e) {
        $thrown = true;
    }
    $t->check("set() refuses $says", $thrown);
}
foreach ($edits as $door => list($method, $uri, $more)) {
    foreach ([[], ['isGroupTask' => null]] as $body) {
        $put(1, '1', 903);
        $r = $call($method, $uri, ['name' => 'new'] + $body + $more);
        $t->check("$door " . json_encode($body) . ' keeps the stored value, got ' . $r['status'] . ' ' . $row(1), $r['status'] < 300 && 'new|1|903' === $row(1));
    }
}
$r = $call('POST', '/fog/scheduledtask', $new + ['hostID' => 903]);
$id = (int)(json_decode((string)$r['body'], true)['id'] ?? 0);
$t->check('POST without the field stores 0, got ' . $r['status'] . ' ' . $row($id), 'was|0|903' === $row($id));

// In this process from here: the models, on the same database.
FogTestHarness::boot('scheduled-task-group-flag-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// No page imports a scheduled task today. The importer is one method for
// every class, so a page of another class is pointed at this one.
$page = Route::importExportPage('module', 'import');
$set = static function ($property, $value) use ($page) {
    $at = new \ReflectionProperty(\FOG\Base\FOGPage::class, $property);
    $at->setAccessible(true);
    $at->setValue($page, $value);
};
$fields = new \ReflectionProperty(ScheduledTask::class, 'databaseFields');
$fields->setAccessible(true);
$set('childClass', 'ScheduledTask');
$set('databaseFields', $fields->getValue(new ScheduledTask()));
$csv = "name,type,taskTypeID,hostID,isGroupTask\n";
foreach (['csv1' => 'Yes', 'csv2' => 'no', 'csv3' => '', 'csv4' => 'maybe'] as $name => $cell) {
    $csv .= "$name,S,1,903,$cell\n";
}
list(, $body) = $page->importText($csv, false);
$got = $pdo->query("SELECT CONCAT(`stName`, '=', `stIsGroup`) FROM `scheduledTasks` WHERE `stName` LIKE 'csv%' ORDER BY `stName`")
    ->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'an import stores yes as 1 and no and blank as 0, and refuses maybe, got ' . json_encode([$got, $body]),
    ['csv1=1', 'csv2=0', 'csv3=0'] === $got
);

// 3. The schema step. 'no' and '00' run as a group today, so they stay one.
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3697-scheduled-task-group-flag' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('the schema step is shipped', null !== $step);
$runStep = static function () use ($step, $pdo) {
    $changed = 0;
    foreach ($step ? $step['run']() : [] as $statement) {
        $changed += (int)$pdo->exec($statement);
    }

    return $changed;
};
$pdo->exec('DELETE FROM `scheduledTasks`');
$stored = ['y', '1', '0', '', 'no', '00', 'N', ' ', '0 ', ' 0', "0\t", "\n", ' y', "\0", "\f"];
foreach ($stored as $i => $flag) {
    $put($i + 1, $flag, 903);
}
$type = static function () use ($pdo) {
    return $pdo->query("SHOW COLUMNS FROM `scheduledTasks` LIKE 'stIsGroup'")->fetch(\PDO::FETCH_NUM);
};
$typeBefore = $type();
$ran = [];
foreach ($stored as $i => $flag) {
    $ran[$i] = (new ScheduledTask($i + 1))->isGroupBased();
    // A loaded value is trimmed.
    $t->check('a stored ' . json_encode($flag) . ' runs as PHP reads the text', $ran[$i] === (bool)trim($flag));
}
$runStep();
foreach ($stored as $i => $flag) {
    $now = (string)$pdo->query('SELECT `stIsGroup` FROM `scheduledTasks` WHERE `stID` = ' . ($i + 1))->fetchColumn();
    $t->check(
        'the step turns ' . json_encode($flag) . ' into what it ran as, got ' . json_encode($now),
        ($ran[$i] ? '1' : '0') === $now && $ran[$i] === (new ScheduledTask($i + 1))->isGroupBased()
    );
}
$t->check('a second run of the step changes no row', 0 === $runStep());
$t->check('the step keeps the column', $typeBefore === $type());

// The clean-up and the list, on rows that held "y".
$left = static function () use ($pdo) {
    return implode(',', $pdo->query('SELECT `stName` FROM `scheduledTasks` ORDER BY `stName`')->fetchAll(\PDO::FETCH_COLUMN));
};
$pdo->exec('DELETE FROM `scheduledTasks`');
$put(1, 'y', 905, 'group-905');
$put(2, '', 905, 'host-905');
$put(3, 'y', 903, 'group-903');
$runStep();
$list = static function (array $env) use ($call) {
    $r = $call('GET', '/fog/scheduledtask', [], $env);
    $names = array_column((array)(json_decode((string)$r['body'], true)['data'] ?? []), 'name');
    sort($names);

    return implode(',', $names);
};
$t->check('an administrator lists the three, got ' . $list([]), 'group-903,group-905,host-905' === $list([]));
$t->check("a site user's list has no schedule of a group outside the site, got " . $list($scoped), 'group-903,host-905' === $list($scoped));
(new Host(905))->destroy();
$t->check('a host delete keeps the schedule of the group with its ID, got ' . $left(), 'group-903,group-905' === $left());
(new Group(905))->destroy();
$t->check('a group delete removes its own schedule, got ' . $left(), 'group-903' === $left());

$t->finish();
