<?php
/**
 * An error report ends the task it is about, and no newer one (#4563).
 *
 * THE RISK. taskerror.php took the current task of the host for the one that
 * failed. When an admin canceled task 83 and made task 84, the machine that
 * still ran task 83 reported its error, and FOG failed task 84. So a caller
 * can post the taskid that it started with, and a report for another task
 * changes nothing.
 *
 * WHAT THIS DRIVES. The real service/taskerror.php in a php-cgi child against
 * real tables, for a task of a host and for one that a boot token finds:
 *   - a report with the ID of the current task, and one with no ID, are as
 *     before;
 *   - a report with another ID leaves the task and its log as they were;
 *   - every report gets the same answer, so the caller does not repeat it and
 *     cannot ask which task is active.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>, made by
 * tests/lib/api-write-safety-db.php.
 *
 * Usage: php tests/taskerror-names-its-task-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
if ('1' === (string)getenv('TASKERROR_CHILD')) {
    FogTestHarness::boot('taskerror-names-its-task-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    $GLOBALS['DB'] = FogTestHarness::getStatic('FOGBase', 'DB');
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/taskerror.php');
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP an error report names its task: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the task of an error report did not run');
    echo "SKIP an error report names its task: no php-cgi binary\n";
    exit(0);
}

const MAC = '02:45:63:00:00:01';
const QUEUED = 1;
const FAILED = 6;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName) VALUES (1, 'Queued'), (3, 'In-Progress'), (6, 'Failed')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'x')");
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'zz-host')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . MAC . "', '1', '0')");
$token = str_repeat('0123456789abcdef', 4);

// Task 84 waits. Task 83, which the machine started with, was canceled.
$reset = static function (bool $hostless) use ($pdo, $token): void {
    $pdo->exec('DELETE FROM taskLog');
    $pdo->exec('DELETE FROM tasks');
    $pdo->prepare(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskMAC, taskTokenHash, taskImageID, taskTypeID, taskStateID)'
        . " VALUES (83, 'old', ?, ?, '', 0, 1, 5), (84, 'new', ?, ?, ?, 0, 1, " . QUEUED . ')'
    )->execute($hostless
        ? [null, MAC, null, MAC, hash('sha256', $token)]
        : [1, '', 1, '', '']);
};
$send = static function (array $post) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, [
        'TASKERROR_CHILD' => '1',
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
        'REMOTE_ADDR' => '198.51.100.40',
    ]), http_build_query($post));
};
$rows = static function () use ($pdo): array {
    return [
        $pdo->query('SELECT * FROM tasks ORDER BY taskID')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM taskLog')->fetchAll(\PDO::FETCH_ASSOC),
    ];
};

foreach (['a host' => false, 'a boot token' => true] as $who => $hostless) {
    foreach (['error' => FAILED, 'warning' => QUEUED] as $type => $after) {
        $base = ['mac' => MAC, 'type' => $type, 'script' => 'x', 'text' => 'It broke.']
            + ($hostless ? ['fogtoken' => $token] : []);
        foreach (['no task ID' => [], 'an empty task ID' => ['taskid' => ''], 'its own task ID' => ['taskid' => '84']] as $label => $more) {
            $reset($hostless);
            $reply = $send($base + $more);
            $state = (int)$pdo->query('SELECT taskStateID FROM tasks WHERE taskID = 84')->fetchColumn();
            $logged = $pdo->query("SELECT COUNT(*) FROM taskLog WHERE taskID = 84 AND logType = '$type'")->fetchColumn();
            $t->check(
                "$who, $type, $label: as before [" . json_encode([$reply['status'], $reply['body'], $state, $logged]) . ' ' . substr($reply['log'], -300) . ']',
                200 === $reply['status'] && '##' === $reply['body'] && $after === $state && 1 === (int)$logged
            );
        }
        foreach (['the canceled task' => '83', 'a value that is no ID' => '84x'] as $label => $id) {
            $reset($hostless);
            $before = $rows();
            $reply = $send($base + ['taskid' => $id]);
            $t->check(
                "$who, $type, $label: the newer task and its log stay as they were",
                $before === $rows()
            );
            $t->check(
                "$who, $type, $label: the same answer [" . $reply['status'] . ' ' . $reply['body'] . ']',
                200 === $reply['status'] && '##' === $reply['body']
            );
            $t->check(
                "$who, $type, $label: the log of FOG has the reason, the task and the text [" . substr($reply['log'], -200) . ']',
                1 === preg_match('/no longer active\. \(task ' . (int)$id . '\): It broke\. \(x\)$/m', $reply['log'])
            );
        }
    }
}

// A host can have two active tasks. The lookup gives the first one, 84 (#4576).
$add = static function (int $host, int $state) use ($pdo): void {
    $pdo->exec("INSERT IGNORE INTO hosts (hostID, hostName) VALUES (2, 'zz-other')");
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskMAC, taskTokenHash, taskImageID, taskTypeID, taskStateID)'
        . " VALUES (85, 'second', $host, '', '', 0, 1, $state)"
    );
};
$post = ['mac' => MAC, 'type' => 'error', 'script' => 'x', 'text' => 'It broke.', 'taskid' => '85'];
$states = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT taskStateID FROM tasks WHERE taskID > 83 ORDER BY taskID')->fetchAll(\PDO::FETCH_COLUMN));
};
// The lookup sorts by name, and 84 has the name "new".
foreach (['after' => 'second', 'before' => 'a'] as $place => $name) {
    $reset(false);
    $add(1, 3);
    $pdo->exec("UPDATE tasks SET taskName = '$name' WHERE taskID = 85");
    $reply = $send($post);
    $logged = $pdo->query("SELECT DISTINCT taskID FROM taskLog")->fetchAll(\PDO::FETCH_COLUMN);
    $t->check(
        "two active tasks, the named one sorts $place the other: it fails, and the other one stays " . json_encode([$states(), $logged]) . substr($reply['log'], -200),
        '##' === $reply['body'] && [QUEUED, FAILED] === $states() && ['85'] === array_map('strval', $logged)
    );
}
foreach (['a running task of another host' => [2, 3], 'an ended task of this host' => [1, 4]] as $label => [$host, $state]) {
    $reset(false);
    $add($host, $state);
    $before = $rows();
    $reply = $send($post);
    $t->check("$label is named: nothing changes", '##' === $reply['body'] && $before === $rows());
}
// The token has one task, 84. The computer can be a host by now, with task 85.
$reset(true);
$add(1, 3);
$before = $rows();
$reply = $send($post + ['fogtoken' => $token]);
$t->check('a boot token that names a task of the host: nothing changes', '##' === $reply['body'] && $before === $rows());

$t->finish();
