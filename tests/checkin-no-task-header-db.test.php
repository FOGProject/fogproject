<?php
/**
 * Pre_Stage1.php, mc_checkin.php, Post_Stage2.php and Post_Stage3.php name a
 * missing task in a header (#3388, #4083).
 *
 * THE RISK. The FOG WinPE script waits at check-in on every answer that is
 * not ##@GO. A task canceled before that would keep a locally staged WinPE
 * there for good, and the body text is translated. The script waits at the
 * checkout in the same way, on every answer that is not ##. So the reply carries
 * X-FOG-Task: none when, and only when, the host has no active task. FOS
 * reads the body and the status, so both stay as they were. FOS stops its
 * check-in on that header, in Pre_Stage1.php and in mc_checkin.php.
 *
 * WHAT THIS DRIVES. The real service/Pre_Stage1.php and mc_checkin.php, and at
 * the end the real Post_Stage2.php and Post_Stage3.php, against real tables, in
 * a php-cgi child so that the headers are real:
 *   - no task, and a canceled task, answer the header, status 200 and the
 *     same text as before;
 *   - a waiting task answers no header, and an unknown MAC does;
 *   - a lookup with a failed database read answers no header;
 *   - a boot token (#3576) with no active task answers the header, also when
 *     a host with that MAC has a task. One with a waiting task does not;
 *   - at the checkout, a canceled task answers the header, and a task that is
 *     complete answers ## without it.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_named_<pid>, made by
 * tests/lib/named-schema-db.php.
 *
 * Usage: php tests/checkin-no-task-header-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP check-in no-task header: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:46:00:00:33:88';

FogTestHarness::boot('checkin-no-task-header-db');

use FOG\Items\TaskState;
use FOG\Items\TaskType;

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $name = preg_replace('/\W/', '', (string)($_GET['case'] ?? ''));
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $pdo = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ";dbname=$name",
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    foreach (['_link' => $pdo, '_dbName' => $name] as $property => $value) {
        $ref = new \ReflectionProperty(\FOG\Db\PDODB::class, $property);
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $ref->setValue(null, $value);
    }
    define('DATABASE_NAME', $name);
    $db = new \FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    error_reporting(E_ERROR | E_PARSE);
    // Each endpoint requires ../commons/base.inc.php from the current
    // directory. The harness has booted already, so that file is empty here.
    $root = sys_get_temp_dir() . '/fog-checkin-' . getmypid();
    mkdir("$root/service", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    chdir("$root/service");
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    ob_start();
    $page = (string)($_GET['page'] ?? '');
    if (!in_array($page, ['Pre_Stage1.php', 'mc_checkin.php', 'Post_Stage2.php', 'Post_Stage3.php'], true)) {
        exit;
    }
    require dirname(__DIR__) . "/packages/web/service/$page";
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the check-in header cases did not run');
    echo "SKIP: no php-cgi binary, so the check-in header cases were not run\n";
    $t->finish();
}

$pdo = namedDbOpen();
$name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'seat')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '" . MAC . "', 1)");
$pdo->exec(
    'INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (' . TaskType::DEPLOY . ", 'deploy', 'download'), ("
    . TaskType::CAPTURE . ", 'capture', 'upload'), (" . TaskType::MULTICAST . ", 'multicast', 'share')"
);

// The child does not inherit the environment.
$db = [];
foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
    if (false !== getenv($key)) {
        $db[$key] = getenv($key);
    }
}
$send = static function (string $mac, array $more = [], string $page = 'Pre_Stage1.php') use ($name, $db): array {
    return problemCgi(
        __FILE__,
        $name,
        $db + [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'QUERY_STRING' => http_build_query(['case' => $name, 'page' => $page]),
        ],
        http_build_query($more + ['mac' => $mac, 'type' => 'down'])
    );
};
$task = static function (int $state, int $type = TaskType::DEPLOY, ?string $checkIn = null) use ($pdo): void {
    $pdo->exec('DELETE FROM tasks');
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskTypeID, taskStateID, taskCheckIn) '
        . "VALUES (9, 't', 1, 0, $type, $state, " . (null === $checkIn ? 'NULL' : $pdo->quote($checkIn)) . ')'
    );
};
$gone = 'No Active Task found for Host: seat (' . MAC . ')';

$reply = $send(MAC);
$t->check(
    'no task: X-FOG-Task: none ' . $reply['log'],
    'none' === ($reply['headers']['x-fog-task'] ?? null)
);
$t->check(
    'no task: status 200 and the same text: ' . $reply['body'],
    200 === $reply['status'] && $gone === $reply['body']
);

$task((int)TaskState::getCancelledState());
$reply = $send(MAC);
$t->check(
    'a canceled task: the header and the same text',
    'none' === ($reply['headers']['x-fog-task'] ?? null) && $gone === $reply['body']
);

$task((int)TaskState::getQueuedState());
$reply = $send(MAC);
$t->check(
    'a waiting task: no header: ' . $reply['body'],
    !isset($reply['headers']['x-fog-task'])
    && false === strpos($reply['body'], 'No Active Task')
    && false === strpos($reply['raw'], 'Fatal error')
);

$reply = $send('02:46:00:00:00:01');
$t->check(
    'an unknown MAC: the header: ' . $reply['body'],
    'none' === ($reply['headers']['x-fog-task'] ?? null) && '' !== $reply['body']
);

// The queued task is 9. A locally staged WinPE posts the task it started with.
// This database has no storage node, so a task that gets past the test stops
// at the node lookup: the texts tell the two apart.
$task((int)TaskState::getQueuedState());
foreach (['another task took its place' => '8', 'a value that is not an id' => '9x'] as $label => $id) {
    $reply = $send(MAC, ['taskid' => $id]);
    $t->check(
        "$label: the header, and the waiting task is refused: " . $reply['body'],
        'none' === ($reply['headers']['x-fog-task'] ?? null)
        && 'The task this machine started is no longer active.' === $reply['body']
    );
}
$reply = $send(MAC, ['taskid' => '9']);
$t->check(
    'its own task: no header, and it goes on to the node: ' . $reply['body'],
    !isset($reply['headers']['x-fog-task']) && 'No nodes available' === $reply['body']
);

// A computer with no host posts its boot token. Host 1 has the same MAC and
// the waiting task 9, which the token must never reach.
$token = str_repeat('0123456789abcdef', 4);
$none = 'No Active Task found for Host:  (' . MAC . ')';
foreach ([
    'a boot token whose task is canceled' => [TaskState::getCancelledState(), $token, '10', 'none', $none],
    'a boot token whose task is complete' => [TaskState::getCompleteState(), $token, '10', 'none', $none],
    'a boot token that no task has' => [TaskState::getQueuedState(), str_repeat('f', 64), '10', 'none', $none],
    'a boot token with the ID of another task' => [
        TaskState::getQueuedState(), $token, '9', 'none', 'The task this machine started is no longer active.'
    ],
    'a boot token whose task waits' => [TaskState::getQueuedState(), $token, '10', null, 'No nodes available'],
    'a boot token whose task waits, from FOS, which posts no ID' => [TaskState::getQueuedState(), $token, null, null, 'No nodes available'],
] as $label => [$state, $posted, $id, $header, $text]) {
    $task((int)TaskState::getQueuedState());
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskMAC, taskTokenHash, taskImageID, taskTypeID, taskStateID) '
        . "VALUES (10, 't', '" . MAC . "', '" . hash('sha256', $token) . "', 0, " . TaskType::DEPLOY . ', ' . (int)$state . ')'
    );
    $before = $pdo->query('SELECT * FROM tasks WHERE taskID = 9')->fetch(\PDO::FETCH_ASSOC);
    $reply = $send(MAC, ['fogtoken' => $posted] + (null === $id ? [] : ['taskid' => $id]));
    $t->check(
        "$label: " . (null === $header ? 'no header' : 'the header') . ': ' . $reply['body'],
        200 === $reply['status'] && $header === ($reply['headers']['x-fog-task'] ?? null)
        && $text === $reply['body']
    );
    $t->check(
        "$label: the task of the host stays as it was",
        $before === $pdo->query('SELECT * FROM tasks WHERE taskID = 9')->fetch(\PDO::FETCH_ASSOC)
    );
}

// A multicast task checks in at mc_checkin.php.
$task((int)TaskState::getCancelledState(), TaskType::MULTICAST);
$reply = $send(MAC, [], 'mc_checkin.php');
$t->check(
    'mc_checkin.php, a canceled task: the header, status 200 and the same text: ' . $reply['body'],
    'none' === ($reply['headers']['x-fog-task'] ?? null)
    && 200 === $reply['status'] && $gone === $reply['body']
);
$task((int)TaskState::getQueuedState(), TaskType::MULTICAST);
$reply = $send(MAC, [], 'mc_checkin.php');
$t->check(
    'mc_checkin.php, a waiting task: no header, and it goes on to the node: ' . $reply['body'],
    !isset($reply['headers']['x-fog-task']) && 'No master nodes available' === $reply['body']
);

// A failed read looks like "no rows" to the lookup. The task can still be
// there, so the reply must not say that it is gone. A failed read of hostMAC
// ends the request with an error status, and it has no header either (#4563).
foreach (['Pre_Stage1.php', 'mc_checkin.php'] as $page) {
    $pdo->exec('RENAME TABLE `hostMAC` TO `hostMAC_away`');
    $reply = $send(MAC, [], $page);
    $pdo->exec('RENAME TABLE `hostMAC_away` TO `hostMAC`');
    $t->check(
        "$page, hostMAC cannot be read: an error status and no header: " . $reply['status'],
        !isset($reply['headers']['x-fog-task']) && 400 <= $reply['status']
    );
}
$table = 'tasks';
foreach ([[], ['fogtoken' => str_repeat('f', 64)]] as $more) {
    $pdo->exec("RENAME TABLE `$table` TO `{$table}_away`");
    $reply = $send(MAC, $more, 'mc_checkin.php');
    $pdo->exec("RENAME TABLE `{$table}_away` TO `$table`");
    $t->check(
        "$table cannot be read" . ($more ? ', with a boot token' : '') . ': no header: ' . $reply['body'],
        !isset($reply['headers']['x-fog-task']) && 200 === $reply['status'] && '' !== $reply['body']
    );
}

// The checkout. The script repeats it until ##, which a canceled task never
// answers (#4083).
foreach ([
    'Post_Stage2.php' => ['up', TaskType::CAPTURE, 'No master nodes available'],
    'Post_Stage3.php' => ['down', TaskType::DEPLOY, 'No nodes available'],
] as $page => [$type, $typeID, $noNode]) {
    $checkout = static function (array $more = []) use ($send, $page, $type): array {
        return $send(MAC, ['type' => $type] + $more, $page);
    };
    $task((int)TaskState::getCancelledState(), $typeID);
    foreach (['from FOS, which posts no ID' => [], 'from the script' => ['taskid' => '9']] as $label => $more) {
        $reply = $checkout($more);
        $t->check(
            "$page, a canceled task, $label: the header, status 200 and the same text: " . $reply['body'],
            'none' === ($reply['headers']['x-fog-task'] ?? null)
            && 200 === $reply['status'] && $gone === $reply['body']
        );
    }
    $task((int)TaskState::getQueuedState(), $typeID);
    $reply = $checkout(['taskid' => '8']);
    $t->check(
        "$page, another task took its place: the header, and that task is refused: " . $reply['body'],
        'none' === ($reply['headers']['x-fog-task'] ?? null)
        && 'The task this machine started is no longer active.' === $reply['body']
    );
    $reply = $checkout(['taskid' => '9']);
    $t->check(
        "$page, its own active task: no header, and it goes on to the node: " . $reply['body'],
        !isset($reply['headers']['x-fog-task']) && $noNode === $reply['body']
    );
    $task((int)TaskState::getCompleteState(), $typeID, gmdate('Y-m-d H:i:s', time() - 600));
    $reply = $checkout(['taskid' => '9']);
    $t->check(
        "$page, a complete task: ## and no header: " . $reply['body'],
        '##' === $reply['body'] && !isset($reply['headers']['x-fog-task'])
    );
    if ('up' === $type) {
        foreach (['8', 'invalid', ''] as $otherID) {
            $reply = $checkout(['taskid' => $otherID]);
            $t->check(
                'a completed capture cannot acknowledge a different or malformed task ID: ' . $reply['body'],
                '##' !== $reply['body'] && 'none' === ($reply['headers']['x-fog-task'] ?? null)
            );
        }
        $reply = $checkout();
        $t->check(
            'an older FOS can still repeat the completed capture checkout without an ID',
            '##' === $reply['body'] && !isset($reply['headers']['x-fog-task'])
        );
    }
}

$t->finish();
