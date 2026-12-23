<?php
/**
 * A FOS error report for a multicast task removes the host from its session
 * (#2354).
 *
 * THE FAILURE. A multicast session starts when every host it was sized for has
 * arrived. FOS reports an error before the transfer starts (the SMART disk
 * check with diskcheck=block is one cause, a mount failure is another).
 * TaskError marked the task Failed and nothing more. The Failed task kept its
 * multicastSessionsAssoc row, so MulticastTask::startIfAllConnected() counted
 * the host as "not arrived", and the whole session waited until --max-wait for
 * a host that would never connect.
 *
 * WHAT THIS PINS, by the real service/taskerror.php code path (the
 * FOG\TaskHandling\TaskError constructor), run in a php-cgi child with a real
 * POST body, as tests/hostless-checkin-checkout.test.php does:
 *
 *   an error report for a multicast task in a session sized for 3
 *                      deletes its association row and lowers sessclients to
 *                      2. Only that task's row goes.
 *   an error report for a task that another request ended after it was read
 *                      changes nothing (#3436).
 *   a warning report   changes neither: FOS carried on.
 *   an error report for a task that is not multicast
 *                      leaves the session rows alone.
 *   MulticastManager::droppedTaskIDs()
 *                      DRIVEN against task rows in every state: only the
 *                      Canceled and the Failed member are dropped, and an
 *                      empty list sends no query.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/task-error-multicast-session.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';
require __DIR__ . '/lib/multicast-session-tables.php';

const RAW = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';
const MAC = 'aa:bb:cc:dd:ee:ff';

FogTestHarness::boot('task-error-multicast-session');
$db = FogTestHarness::fakeDb();
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;

/**
 * Takes the notification TaskError sends, and records nothing.
 */
class QuietNotifier
{
    public function notify($event, $data = [])
    {
        return true;
    }
}

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    // Task 7 is the reporting task. Tasks 8 and 9 are the other hosts of
    // session 10, which was sized for three.
    $typeID = in_array($_GET['case'] ?? '', ['plain', 'queued'], true) ? 1 : 8;
    $tasks = [
        7 => hostlessRow([
            'taskTypeID' => $typeID,
            'taskTokenHash' => hash('sha256', RAW),
            'taskStateID' => 'queued' === ($_GET['case'] ?? '')
                ? TaskState::getQueuedState()
                : TaskState::getProgressState(),
        ]),
    ];
    $tables = new MulticastSessionTables();
    $tables->rows['multicastSessionsAssoc'] = [
        ['msaID' => 1, 'msID' => 10, 'tID' => 7],
        ['msaID' => 2, 'msID' => 10, 'tID' => 8],
        ['msaID' => 3, 'msID' => 10, 'tID' => 9],
    ];
    $tables->rows['multicastSessions'] = [
        [
            'msID' => 10, 'msName' => 'lab', 'msBasePort' => 9000,
            'msLogPath' => 'img', 'msImage' => 1, 'msClients' => 0,
            'msState' => 1, 'msMaxwait' => 600, 'msNFSGroupID' => 1,
            'msSessClients' => 3,
        ],
    ];
    $seen = [];
    $fixture = hostlessResponder($tasks, $seen);
    $ended = 'ended' === ($_GET['case'] ?? '');
    $db->responder = function ($sql, $params) use ($tables, $fixture, $ended) {
        // Another request ended the task after TaskError read it, so the
        // locked read of the live task finds none (#3436).
        if ($ended && ' FOR UPDATE' === substr($sql, -11)) {
            return [];
        }
        $answer = $tables->answer($sql, $params);
        if (null !== $answer) {
            return $answer;
        }
        // TaskError::_markFailed() writes the Failed state only when that
        // taskStates row exists.
        if (false !== strpos($sql, 'FROM `taskStates`')
            && false !== strpos($sql, ':id')
        ) {
            return ['tsID' => (int)$params[':id'], 'tsName' => 'state'];
        }
        return $fixture($sql, $params);
    };
    FogTestHarness::setStatic('FOGBase', 'EventManager', new QuietNotifier());
    register_shutdown_function(function () use ($tables, &$seen) {
        // The ack has no newline of its own.
        echo "\n";
        echo 'ASSOC ' . json_encode($tables->assocTasks(10)) . "\n";
        echo 'SESS ' . $tables->sessClients(10) . "\n";
        // The report was handled: its taskLog row was written, and the task
        // row was written with the Failed state or not.
        $logged = false;
        $failed = false;
        foreach ($seen as $one) {
            if (0 === strpos($one[0], 'INSERT INTO `taskLog`')) {
                $logged = true;
            }
            // A loaded task is saved as UPDATE ... SET <changed columns>.
            if ((0 === strpos($one[0], 'INSERT INTO `tasks`')
                    || (0 === strpos($one[0], 'UPDATE `tasks` SET')
                        && false !== strpos($one[0], ':fog_pk_id')))
                && in_array(TaskState::getFailedState(), $one[1], false)
            ) {
                $failed = true;
            }
        }
        echo 'LOGGED ' . ($logged ? 'yes' : 'no') . "\n";
        echo 'FAILED ' . ($failed ? 'yes' : 'no') . "\n";
        // Any write to the task row at all, whatever the state.
        $wrote = preg_grep('/^(INSERT INTO|UPDATE|DELETE FROM) `tasks`/', array_column($seen, 0));
        echo 'WROTE ' . (count($wrote) > 0 ? 'yes' : 'no') . "\n";
    });
    ini_set('display_errors', '1');
    error_reporting(E_ERROR | E_PARSE);
    new FOG\TaskHandling\TaskError();
    exit;
}

/**
 * Runs one report in a php-cgi child.
 *
 * @param string $case the case name
 * @param string $type the report type
 *
 * @return array marker => value
 */
function reportChild($case, $type)
{
    $body = http_build_query([
        'fogtoken' => RAW,
        'mac' => MAC,
        'text' => 'SMART reports the target disk is failing',
        'type' => $type,
    ]);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['CRASH' => 'spawn failed'];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $found = [];
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (preg_match('/^(ASSOC|SESS|LOGGED|FAILED|WROTE) (.*)$/', trim($line), $m)) {
            $found[$m[1]] = $m[2];
        } elseif (false !== strpos($line, 'Fatal error')) {
            $found['CRASH'] = trim($line);
        }
    }
    if (!isset($found['ASSOC'])) {
        $found['CRASH'] = $found['CRASH'] ?? 'no marker: ' . trim(str_replace("\n", ' | ', $out));
    }
    return $found;
}

$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the taskerror cases did not run');
    echo "SKIP: no php-cgi binary, so the taskerror cases were not run\n";
    $t->finish();
}

// --- an error report for a multicast task -----------------------------------
$found = reportChild('multicast', 'error');
$crash = $found['CRASH'] ?? '';
$t->check("the error report ran to its end (got: $crash)", '' === $crash);
$t->check(
    'the error report marks the task Failed, as before',
    'yes' === ($found['FAILED'] ?? '') && 'yes' === ($found['LOGGED'] ?? '')
);
$t->check(
    'an error report for a multicast task deletes only its own association row',
    '[8,9]' === ($found['ASSOC'] ?? '')
);
$t->check(
    'an error report for a multicast task lowers sessclients from 3 to 2',
    '2' === ($found['SESS'] ?? '')
);

// --- an error report for a task that ended in the meantime ------------------
$found = reportChild('ended', 'error');
$crash = $found['CRASH'] ?? '';
$t->check("the late error report ran to its end (got: $crash)", '' === $crash);
$t->check(
    'an error report for a task that has ended writes no state and no log row',
    'no' === ($found['FAILED'] ?? '') && 'no' === ($found['LOGGED'] ?? '')
);
$t->check(
    'and leaves the session rows alone',
    '[7,8,9]' === ($found['ASSOC'] ?? '') && '3' === ($found['SESS'] ?? '')
);

// --- a warning report -------------------------------------------------------
$found = reportChild('multicast', 'warning');
$crash = $found['CRASH'] ?? '';
$t->check("the warning report ran to its end (got: $crash)", '' === $crash);
$t->check(
    'the warning report was recorded and did not fail the task',
    'yes' === ($found['LOGGED'] ?? '') && 'no' === ($found['FAILED'] ?? '')
);
$t->check(
    'a warning report leaves the association rows alone',
    '[7,8,9]' === ($found['ASSOC'] ?? '')
);
$t->check(
    'a warning report leaves sessclients at 3',
    '3' === ($found['SESS'] ?? '')
);

// --- an error report for a task that is not multicast ----------------------
$found = reportChild('plain', 'error');
$crash = $found['CRASH'] ?? '';
$t->check("the plain error report ran to its end (got: $crash)", '' === $crash);
$t->check(
    'an error report for a task that is not multicast leaves the session rows alone',
    'yes' === ($found['FAILED'] ?? '')
    && '[7,8,9]' === ($found['ASSOC'] ?? '')
    && '3' === ($found['SESS'] ?? '')
);

// --- a warning for a task that is still queued ------------------------------
// The FOG WinPE script warns, and does not report an error, when it restarts
// before its check-in: the task must stay for the PXE attempt (#3388).
$found = reportChild('queued', 'warning');
$crash = $found['CRASH'] ?? '';
$t->check("the queued warning report ran to its end (got: $crash)", '' === $crash);
$t->check(
    'a warning leaves a queued task queued: logged, and the task row not written',
    'yes' === ($found['LOGGED'] ?? '') && 'no' === ($found['WROTE'] ?? '')
);
$found = reportChild('queued', 'error');
$t->check(
    'control: an error fails the same queued task',
    'yes' === ($found['FAILED'] ?? '') && 'yes' === ($found['WROTE'] ?? '')
);

// --- the running session drops a Failed member ------------------------------
// MulticastManager::droppedTaskIDs() is what the running session's loop calls
// to find the members to drop. Driven against task rows in every state.
$tables = new MulticastSessionTables();
$tables->rows['tasks'] = [
    ['taskID' => 1, 'taskStateID' => TaskState::getQueuedState()],
    ['taskID' => 2, 'taskStateID' => TaskState::getProgressState()],
    ['taskID' => 3, 'taskStateID' => TaskState::getCancelledState()],
    ['taskID' => 4, 'taskStateID' => TaskState::getFailedState()],
    ['taskID' => 5, 'taskStateID' => TaskState::getCompleteState()],
];
$queries = new \ArrayObject();
$db->responder = function ($sql, $params) use ($tables, $queries) {
    $queries[] = $sql;
    return $tables->answer($sql, $params);
};
$dropped = FogTestHarness::callStatic(
    'FOG\\Service\\MulticastManager',
    'droppedTaskIDs',
    [[1, 2, 3, 4, 5]]
);
sort($dropped);
$t->check(
    'the manager drops a Canceled and a Failed member, and no other',
    [3, 4] == $dropped
);
$queries->exchangeArray([]);
$none = FogTestHarness::callStatic(
    'FOG\\Service\\MulticastManager',
    'droppedTaskIDs',
    [[]]
);
$t->check(
    'an empty id list drops nothing and sends no query',
    [] === $none && 0 === count($queries)
);
$db->responder = null;

$t->finish();
