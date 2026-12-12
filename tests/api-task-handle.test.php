<?php
/**
 * The answer of a task create, and the task a client polls (ADR 0050
 * section 9, phase 4).
 *
 * THE GAP. POST /{class}/{id}/task made tasks and told the client nothing: the
 * answer was 200 and a placeholder, so a client had to list the tasks to learn
 * which one it had made. On v1 the answer now names them.
 *
 * WHAT IS PINNED, through the REAL router in a php-cgi child on a real
 * scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - Unversioned task create is unchanged: 200 and the placeholder body, no
 *    Location, for a host and for a group.
 *  - v1 host task create is 201 with `{"tasks": [{"id", "url"}]}` and a
 *    Location that names the one task. The id is the row the database holds.
 *  - v1 group task create lists every task it made, and sends no Location
 *    when it made more than one. A group of one host sends it.
 *  - v1 create that makes no task (a group Wake-up writes none) is 200 with
 *    an empty `tasks`, and no Location.
 *  - A replay of a v1 create with the same Idempotency-Key answers the stored
 *    body, and rebuilds Location when it holds exactly one task.
 *  - An unversioned replay still has no Location.
 *  - A snapin task on a host that holds a task converts it and makes none:
 *    200 with that task's id and url, no Location, and its replay sends none.
 *  - The ids are exact: with auto_increment_increment at 2, and over 501
 *    rows (two insert chunks), the reported ids are the rows' ids, and each
 *    group snapin task holds its own host's job id.
 *  - GET /task/{id} answers the fields a client polls, on both prefixes.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-task-handle.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api task handle: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// Memory Test (4) needs no image and sends no wake-up packet. Wake-Up (14)
// writes no task row for a group.
$type = $pdo->prepare(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`, `ttKernel`, `ttKernelArgs`, `ttType`, `ttIsAdvanced`, `ttIsAccess`) '
    . "VALUES (?, ?, 'd', 'icon', 'k', 'a', 'fog', 0, 'both')"
);
$type->execute([4, 'Memory Test']);
$type->execute([14, 'Wake-Up']);
// The state a new task holds, so GET /task/{id} can name it.
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`, `tsOrder`, `tsIcon`) VALUES (1, 'Queued', 'd', 1, 'queued')");
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$post = static function ($uri, $body, $key = null) use ($db) {
    $headers = [];
    if (null !== $key) {
        $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
    }

    return wsafeRequest(__FILE__, $db, 'POST', $uri, $body, $headers);
};
$host = static function ($name) use ($post) {
    return (int)(json_decode($post('/fog/host', json_encode(['name' => $name]))['body'], true)['id'] ?? 0);
};
$group = static function ($name, array $hostIds) use ($post, $pdo) {
    $id = (int)(json_decode($post('/fog/group', json_encode(['name' => $name]))['body'], true)['id'] ?? 0);
    foreach ($hostIds as $h) {
        $pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES ($h, $id)");
    }

    return $id;
};
$ids = static function ($r) {
    $b = json_decode($r['body'], true);

    return is_array($b) && is_array($b['tasks'] ?? null) ? array_column($b['tasks'], 'id') : null;
};
$task = '{"taskTypeID":4}';

$h1 = $host('th1');
$h2 = $host('th2');
$h3 = $host('th3');
$h4 = $host('th4');
$h5 = $host('th5');
$t->check('the hosts exist', $h1 > 0 && $h2 > 0 && $h3 > 0 && $h4 > 0 && $h5 > 0);

// ---- unversioned: unchanged.
$r = $post("/fog/host/$h1/task", $task);
$t->check("unversioned host task create is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('unversioned host task create has no Location', !isset($r['headers']['location']));
$t->check('unversioned host task create body is the placeholder, not ids (got ' . $r['body'] . ')', in_array($r['body'], ['""', '[]', ''], true));
$hostTaskId = $count("SELECT `taskID` FROM `tasks` WHERE `taskHostID` = $h1");
$t->check('the unversioned create made one task row', $hostTaskId > 0 && 1 === $count('SELECT COUNT(*) FROM `tasks`'));
$unversionedBody = $r['body'];

$g2 = $group('thg2', [$h2, $h3]);
$r = $post("/fog/group/$g2/task", $task);
$t->check("unversioned group task create is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('unversioned group task create has no Location and the same placeholder', !isset($r['headers']['location']) && $unversionedBody === $r['body']);
$t->check('the unversioned group create made two task rows', 2 === $count("SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` IN ($h2, $h3)"));
$pdo->exec('DELETE FROM `tasks`');

// ---- v1 host: 201, the task, a Location.
$r = $post("/fog/api/v1/host/$h1/task", $task);
$b = json_decode($r['body'], true);
$made = $count("SELECT `taskID` FROM `tasks` WHERE `taskHostID` = $h1");
$t->check("v1 host task create is 201 (got {$r['status']} {$r['body']})", 201 === $r['status']);
$t->check('v1 host task create body is {"tasks": [one entry]}', is_array($b) && ['tasks'] === array_keys($b) && 1 === count($b['tasks']));
$t->check('the id is the task row the database holds', $made > 0 && [$made] === $ids($r));
$t->check('the url is the v1 task URL', "/fog/api/v1/task/$made" === ($b['tasks'][0]['url'] ?? ''));
$t->check('the entry holds only id and url', ['id', 'url'] === array_keys($b['tasks'][0] ?? []) && is_int($b['tasks'][0]['id'] ?? null));
$t->check('Location names that task', "/fog/api/v1/task/$made" === ($r['headers']['location'] ?? ''));
$t->check('the v1 create made one task row', 1 === $count('SELECT COUNT(*) FROM `tasks`'));
$pdo->exec('DELETE FROM `tasks`');

// ---- v1 group: every task, a Location only for one.
$r = $post("/fog/api/v1/group/$g2/task", $task);
$rows = array_map('intval', $pdo->query("SELECT `taskID` FROM `tasks` WHERE `taskHostID` IN ($h2, $h3) ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
$got = $ids($r);
sort($rows);
$gotSorted = $got;
is_array($gotSorted) && sort($gotSorted);
$t->check("v1 group task create is 201 (got {$r['status']} {$r['body']})", 201 === $r['status']);
$t->check('it lists every task it made, and only those', 2 === count($rows) && $rows === $gotSorted);
$t->check('the urls name each task', array_map(static function ($i) {
    return "/fog/api/v1/task/$i";
}, (array)$got) === array_column((array)(json_decode($r['body'], true)['tasks'] ?? []), 'url'));
$t->check('two tasks send no Location', !isset($r['headers']['location']));
$pdo->exec('DELETE FROM `tasks`');

$g1 = $group('thg1', [$h4]);
$r = $post("/fog/api/v1/group/$g1/task", $task);
$one = $count("SELECT `taskID` FROM `tasks` WHERE `taskHostID` = $h4");
$t->check("v1 group of one host is 201 (got {$r['status']})", 201 === $r['status']);
$t->check('a group of one host lists its task and sends the Location', $one > 0 && [$one] === $ids($r) && "/fog/api/v1/task/$one" === ($r['headers']['location'] ?? ''));
$pdo->exec('DELETE FROM `tasks`');

// ---- v1 that makes no task: 200 and an empty list.
$g5 = $group('thg5', [$h5]);
$r = $post("/fog/api/v1/group/$g5/task", '{"taskTypeID":14,"wol":0}');
$t->check("v1 group Wake-up makes no task row (got {$count('SELECT COUNT(*) FROM `tasks`')})", 0 === $count('SELECT COUNT(*) FROM `tasks`'));
$t->check("v1 create that makes no task is 200 (got {$r['status']} {$r['body']})", 200 === $r['status']);
$t->check('its body is {"tasks": []}', '{"tasks":[]}' === $r['body']);
$t->check('it sends no Location', !isset($r['headers']['location']));
$r = $post("/fog/group/$g5/task", '{"taskTypeID":14,"wol":0}');
$t->check('the unversioned create that makes no task is 200 and the placeholder', 200 === $r['status'] && $unversionedBody === $r['body']);

// ---- idempotent replay.
$first = $post("/fog/api/v1/host/$h1/task", $task, 'k-v1-task');
$again = $post("/fog/api/v1/host/$h1/task", $task, 'k-v1-task');
$taskId = (int)($ids($first)[0] ?? 0);
$t->check('the first v1 create with a key is 201 with a Location', 201 === $first['status'] && $taskId > 0 && "/fog/api/v1/task/$taskId" === ($first['headers']['location'] ?? ''));
$t->check('its repeat is replayed: same status and body', 201 === $again['status'] && 'true' === ($again['headers']['idempotent-replayed'] ?? '') && $first['body'] === $again['body']);
$t->check('the replay rebuilds Location for the one task', "/fog/api/v1/task/$taskId" === ($again['headers']['location'] ?? ''));
$t->check('only one task was made', 1 === $count("SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` = $h1"));
$pdo->exec('DELETE FROM `tasks`');
$first = $post("/fog/api/v1/group/$g2/task", $task, 'k-v1-group');
$again = $post("/fog/api/v1/group/$g2/task", $task, 'k-v1-group');
$t->check('a replayed v1 create of two tasks answers the stored body', 201 === $again['status'] && $first['body'] === $again['body'] && 2 === count((array)$ids($again)));
$t->check('a replay of two tasks sends no Location', !isset($again['headers']['location']));
$pdo->exec('DELETE FROM `tasks`');
$first = $post("/fog/host/$h1/task", $task, 'k-plain-task');
$again = $post("/fog/host/$h1/task", $task, 'k-plain-task');
$t->check('an unversioned replay is the stored placeholder with no Location', 200 === $again['status'] && $first['body'] === $again['body'] && !isset($again['headers']['location']));
$pdo->exec('DELETE FROM `tasks`');

// ---- a reused task: a snapin task converts the task a host holds.
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'sn1', 'f')");
$type->execute([13, 'Single Snapin']);
$hs = $host('thsnap');
$first = $post("/fog/api/v1/host/$hs/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}');
$heldID = (int)($ids($first)[0] ?? 0);
$t->check("a snapin task on a host with no task is created: 201 and a Location (got {$first['status']} {$first['body']})", 201 === $first['status'] && $heldID > 0 && "/fog/api/v1/task/$heldID" === ($first['headers']['location'] ?? ''));
$again = $post("/fog/api/v1/host/$hs/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}');
$t->check("a second snapin task on that host reuses its task: 200 (got {$again['status']} {$again['body']})", 200 === $again['status']);
$t->check('the reused answer holds that one task, with its url', [$heldID] === $ids($again) && "/fog/api/v1/task/$heldID" === (json_decode($again['body'], true)['tasks'][0]['url'] ?? ''));
$t->check('the reused answer sends no Location', !isset($again['headers']['location']));
$t->check('no second task row was made', 1 === $count("SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` = $hs"));
$r = $post("/fog/host/$hs/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}');
$t->check('unversioned, the same request is 200 and the placeholder', 200 === $r['status'] && $unversionedBody === $r['body'] && !isset($r['headers']['location']));
// A replay of the reused 200 sends no Location (only a 201 rebuilds one).
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');
$k1 = $post("/fog/api/v1/host/$hs/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}', 'k-reuse');
$k2 = $post("/fog/api/v1/host/$hs/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}', 'k-reuse');
$t->check('a replay of the reused 200 is the stored body with no Location', 200 === $k2['status'] && 'true' === ($k2['headers']['idempotent-replayed'] ?? '') && $k1['body'] === $k2['body'] && !isset($k2['headers']['location']));
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec('DELETE FROM `snapinTasks`');
$pdo->exec('DELETE FROM `snapinJobs`');

// ---- exact ids: a step above 1 and more than one insert chunk (500 rows).
// The router's own connections read the server's global step, so set it for
// the cases below and put it back after.
$pdo->exec('SET GLOBAL auto_increment_increment = 2');
register_shutdown_function(static function () {
    try {
        wsafePdo('mysql')->exec('SET GLOBAL auto_increment_increment = 1');
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot restore auto_increment_increment: ' . $e->getMessage() . "\n");
    }
});
$r = $post("/fog/api/v1/group/$g2/task", '{"taskTypeID":4,"wol":0}');
$rows = array_map('intval', $pdo->query("SELECT `taskID` FROM `tasks` WHERE `taskHostID` IN ($h2, $h3) ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
$got = (array)$ids($r);
sort($got);
$t->check('with a step of 2 the group task rows are not consecutive (the case is real)', 2 === count($rows) && 2 === $rows[1] - $rows[0]);
$t->check("with a step of 2 the reported ids are the rows' ids (rows " . implode(',', $rows) . ' got ' . implode(',', $got) . ')', $rows === $got);

// A group task with snapins: every snapin task points at its own host's job.
$pdo->exec('DELETE FROM `tasks`');
$post("/fog/api/v1/group/$g2/task", '{"taskTypeID":13,"deploySnapins":1,"wol":0}');
$jobs = $pdo->query("SELECT `sjHostID`, `sjID` FROM `snapinJobs` WHERE `sjHostID` IN ($h2, $h3) ORDER BY `sjHostID`")->fetchAll(\PDO::FETCH_KEY_PAIR);
$linked = $pdo->query('SELECT `sjHostID`, `stJobID` FROM `snapinTasks` JOIN `snapinJobs` ON `sjID` = `stJobID` ORDER BY `sjHostID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check('with a step of 2 each host has its snapin job (' . count($jobs) . ' jobs)', 2 === count($jobs) && 2 === array_values($jobs)[1] - array_values($jobs)[0]);
$t->check('with a step of 2 every snapin task holds the id of its own host\'s job', $jobs === $linked && 2 === (int)$count('SELECT COUNT(*) FROM `snapinTasks`'));
$pdo->exec('DELETE FROM `tasks`');

// More than 500 rows: two insert chunks.
$big = [];
$ins = $pdo->prepare('INSERT INTO `hosts` (`hostName`) VALUES (?)');
for ($i = 1; $i <= 501; ++$i) {
    $ins->execute(["thbig$i"]);
    $big[] = (int)$pdo->lastInsertId();
}
$gb = (int)(json_decode($post('/fog/group', '{"name":"thgbig"}')['body'], true)['id'] ?? 0);
$pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) SELECT `hostID`, $gb FROM `hosts` WHERE `hostName` LIKE 'thbig%'");
$r = $post("/fog/api/v1/group/$gb/task", '{"taskTypeID":4,"wol":0}');
$rows = array_map('intval', $pdo->query("SELECT `taskID` FROM `tasks` WHERE `taskHostID` IN (SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = $gb) ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
$got = (array)$ids($r);
sort($got);
$t->check("501 hosts: the group task is 201 (got {$r['status']})", 201 === $r['status']);
$t->check('501 hosts: 501 task rows were made, over two chunks', 501 === count($rows));
$t->check('501 hosts, step 2: every chunk\'s ids are reported, and they are the rows\' ids', $rows === $got);
$t->check('501 hosts: no Location for many tasks', !isset($r['headers']['location']));
$pdo->exec('SET GLOBAL auto_increment_increment = 1');
$pdo->exec('DELETE FROM `tasks`');

// ---- the polling fields.
$r = $post("/fog/api/v1/host/$h1/task", $task);
$id = (int)($ids($r)[0] ?? 0);
$pdo->exec("UPDATE `tasks` SET `taskPCT` = 42, `taskPercentText` = '42', `taskBPM` = '1.2 GiB/min', `taskTimeElapsed` = '00:01:00', `taskTimeRemaining` = '00:02:00', `taskDataCopied` = '1 GiB', `taskDataTotal` = '3 GiB' WHERE `taskID` = $id");
foreach (['/fog/' => false, '/fog/api/v1/' => true] as $prefix => $v1) {
    $r = wsafeRequest(__FILE__, $db, 'GET', $prefix . "task/$id");
    $b = json_decode($r['body'], true);
    $t->check("GET {$prefix}task/$id is 200 (got {$r['status']})", 200 === $r['status'] && is_array($b));
    foreach (['stateID', 'pct', 'percent', 'bpm', 'timeElapsed', 'timeRemaining', 'dataCopied', 'dataTotal'] as $field) {
        $t->check("GET {$prefix}task/$id carries $field", is_array($b) && array_key_exists($field, $b));
    }
    $t->check("GET {$prefix}task/$id carries the state, with its name", is_array($b) && 1 === ($b['stateID'] ?? null) && 'Queued' === ($b['state']['name'] ?? null));
    $t->check("GET {$prefix}task/$id carries the progress values written", is_array($b) && 'GiB/min' === substr((string)($b['bpm'] ?? ''), -7) && '1 GiB' === ($b['dataCopied'] ?? '') && '3 GiB' === ($b['dataTotal'] ?? '') && '00:01:00' === ($b['timeElapsed'] ?? '') && '00:02:00' === ($b['timeRemaining'] ?? ''));
}

$t->finish();
