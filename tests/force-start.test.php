<?php
/**
 * Force start for a queued unicast deploy or capture (1.5's "Force task to
 * start", restored).
 *
 * THE FEATURE. Nothing in 1.6 set a task's isForced flag, so the forced arm
 * of TaskQueue::checkIn(), which skips the wait for a free slot on the
 * storage node, could not be reached. Active Tasks now has a Force start
 * button that POSTs sub=forcestart. The handler sets the flag and fires the
 * 1.5 TASK_FORCE event.
 *
 * WHAT THIS PINS:
 *
 *   The handler  TaskManagement::forcestartPost() is driven for real, one
 *                child process per case, with only the database, the request
 *                and the user stubbed: out of scope or invalid is 404, a
 *                wrong type 422, a user without the type's tasktype.N grant
 *                403, an in-progress or already forced task 409 (each with
 *                no save and no TASK_FORCE), and a waiting task is saved
 *                with isForced 1 after TASK_FORCE fires (202).
 *   The wiring   The route permission on both verbs, and the handler opens
 *                with checkAuthAndCSRF().
 *   The types    Force start applies to deploy, deploy without snapins and
 *                capture, to a custom type of one of these kinds (#3759),
 *                and to no other type.
 *   The page     The column and its marker exist for task.task only, and
 *                the JS posts "taskid" after a confirm.
 *
 * The check-in effect (a forced task skips "No open slots", an unforced one
 * does not) is driven through the real TaskQueue::checkIn() in
 * tests/forced-checkin-keeps-boot-node.test.php.
 *
 * Usage: php tests/force-start.test.php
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

use FOG\Auth\Authorization;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Pages\TaskManagement;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('force-start');
$db = FogTestHarness::fakeDb();

// --- child mode: TaskManagement::forcestartPost() ---------------------------

// forcestartPost() answers through jsonSend(), which exits, so each case runs
// the real handler in a child process (as group-schedule-grant-refusal.test.php
// does for deployPost()). Only the outside world is stubbed: the fake database
// answers the router's scope query and the task load, the request comes from
// the filter_input fixture, and the user holds every permission. argv[2] is
// the case as JSON: id, typeID, stateID, forced (taskForce), inScope.
// The child prints CODE=, UPDATES= (writes to `tasks`), and EVENTS= (the
// TASK_FORCE listener and each task write, in the order they ran).
if ('drive' === ($argv[1] ?? '')) {
    $case = (array)json_decode((string)$argv[2], true);
    $row = [];
    $obj = new Task();
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    $row = array_merge(
        $row,
        [
            'taskID' => $case['id'], 'taskTypeID' => $case['typeID'],
            'taskStateID' => $case['stateID'], 'taskForce' => $case['forced'],
            'taskName' => 'task', 'taskHostID' => 4
        ]
    );
    $events = [];
    $updates = 0;
    $forcedValue = null;
    $db->responder = function ($sql, $params) use (
        $case,
        $row,
        &$events,
        &$updates,
        &$forcedValue
    ) {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        // Route::getIds('task'): the site scope.
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return $case['inScope'] ? [['taskID' => $case['id']]] : [];
        }
        // The types that an administrator made (#3759).
        if (0 === strpos($sql, 'SELECT `ttID`, `ttKernelArgs` FROM `taskTypes`')) {
            return [
                ['ttID' => 101, 'ttKernelArgs' => 'type=up my=arg'],
                ['ttID' => 102, 'ttKernelArgs' => 'type=down my=arg'],
                ['ttID' => 103, 'ttKernelArgs' => 'mode=tool'],
                ['ttID' => 104, 'ttKernelArgs' => 'type=down mc=yes'],
                ['ttID' => TaskType::DEPLOY_DEBUG, 'ttKernelArgs' => 'type=down mode=debug']
            ];
        }
        // new Task($id): the load.
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $case['exists'] ? $row : [];
        }
        // save() of a loaded task is UPDATE ... SET <changed columns>; of a
        // new one, INSERT ... ON DUPLICATE KEY UPDATE.
        if (0 === strpos($sql, 'INSERT INTO `tasks`')
            || 0 === strpos($sql, 'UPDATE `tasks` SET')
        ) {
            ++$updates;
            $events[] = 'save';
            foreach ($params as $name => $value) {
                if (false !== strpos((string)$name, 'taskForce')) {
                    $forcedValue = $value;
                }
            }
        }
        return null;
    };
    $user = (new User())->set('id', 3)->set('name', 'forcer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $GLOBALS['currentUser'] = $user;
    FogTestHarness::setStatic(
        'Authorization',
        '_taskTypes',
        [TaskType::DEPLOY => 'Deploy', TaskType::CAPTURE => 'Capture',
            TaskType::DEPLOY_NO_SNAPINS => 'Deploy', TaskType::MULTICAST => 'Multicast',
            101 => 'My capture', 102 => 'My deploy']
    );
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => $case['perms'] ?? ['task.task', 'tasktype.1', 'tasktype.2',
            'tasktype.8', 'tasktype.17', 'tasktype.101', 'tasktype.102']]
    );
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'TASK_FORCE',
        function (&$args) use (&$events) {
            $events[] = 'hook';
        }
    );
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $GLOBALS['filter_input_fixture'] = [
        INPUT_POST => ['taskid' => (string)$case['id']]
    ];
    register_shutdown_function(
        function () use (&$events, &$updates, &$forcedValue) {
            echo "\nCODE=" . http_response_code()
                . "\nUPDATES=" . $updates
                . "\nFORCED=" . var_export($forcedValue, true)
                . "\nEVENTS=" . implode(',', $events) . "\n";
        }
    );
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page = new TaskManagement();
    if (!empty($case['get'])) {
        $page->forcestart();
    } else {
        $page->forcestartPost();
    }
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$taskSrc = (string)file_get_contents($web . '/src/Pages/TaskManagement.php');
$jsSrc = (string)file_get_contents($web . '/management/js/fog/task/fog.task.list.js');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function forceMethodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

/**
 * Runs the real forcestart() or forcestartPost() in a child process.
 *
 * @param array $case id, typeID, stateID, forced, inScope, exists, get
 *
 * @return array [HTTP status, decoded body, task writes, forced value, events]
 */
function driveForce(array $case)
{
    $case += [
        'id' => 7, 'typeID' => TaskType::DEPLOY, 'stateID' => 1,
        'forced' => 0, 'inScope' => true, 'exists' => true, 'get' => false
    ];
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' drive ' . escapeshellarg((string)json_encode($case)) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/UPDATES=(\d+)/', $out, $ups);
    preg_match('/FORCED=(\S*)/', $out, $forced);
    preg_match('/EVENTS=(\S*)/', $out, $ev);
    preg_match('/(\{[^\n]*\})\n/', $out, $json);
    if (!isset($code[1])) {
        fwrite(STDERR, 'child output: ' . substr($out, 0, 600) . "\n");
    }
    return [
        isset($code[1]) ? (int)$code[1] : -1,
        isset($json[1]) ? json_decode($json[1], true) : null,
        isset($ups[1]) ? (int)$ups[1] : -1,
        $forced[1] ?? null,
        isset($ev[1]) ? $ev[1] : null
    ];
}

// --- Permission -----------------------------------------------------------
$t->check(
    'the forcestart sub needs task.task on POST',
    'task.task' === Authorization::resolvePagePermission('task', 'forcestart', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'task.task' === Authorization::resolvePagePermission('task', 'forcestart', false)
);

// --- The handler ----------------------------------------------------------
// Each case runs the real handler. A refusal must write nothing and fire no
// TASK_FORCE listener.
list($code, $body, $writes, , $events) = driveForce(['get' => true]);
$t->check(
    'a GET answers 405 and writes nothing',
    405 === $code && 0 === $writes && '' === (string)$events
);

list($code, $body, $writes, , $events) = driveForce(['inScope' => false]);
$t->check(
    'a task outside the site scope answers 404, no save (got ' . $code . ')',
    404 === $code && 'No such task.' === ($body['error'] ?? null)
    && 0 === $writes && '' === (string)$events
);

list($code, $body, $writes, , $events) = driveForce(['exists' => false]);
$t->check(
    'a task that does not load answers 404, no save (got ' . $code . ')',
    404 === $code && 0 === $writes && '' === (string)$events
);

list($code, $body, $writes, , $events) = driveForce(
    ['typeID' => TaskType::MULTICAST]
);
$t->check(
    'a multicast task is refused with 422, no save (got ' . $code . ')',
    422 === $code && 0 === $writes && '' === (string)$events
);

foreach ([3 => 'in progress', 4 => 'complete'] as $state => $label) {
    list($code, $body, $writes, , $events) = driveForce(['stateID' => $state]);
    $t->check(
        "a task that is $label is refused with 409, no save (got $code)",
        409 === $code && 'This task is not waiting to start.' === ($body['error'] ?? null)
        && 0 === $writes && '' === (string)$events
    );
}

list($code, $body, $writes, , $events) = driveForce(['forced' => 1]);
$t->check(
    'a task already forced is refused with 409, no save (got ' . $code . ')',
    409 === $code && 'This task is already forced to start.' === ($body['error'] ?? null)
    && 0 === $writes && '' === (string)$events
);

// The per-type grant: a user who may not run deploys cannot force one.
list($code, $body, $writes, , $events) = driveForce(
    ['perms' => ['task.task', 'tasktype.2', 'tasktype.8', 'tasktype.17']]
);
$t->check(
    'a deploy forced by a user without tasktype.1 answers 403, no save (got '
    . $code . ')',
    403 === $code && 0 === $writes && '' === (string)$events
);

// A custom type waits for a slot like the shipped type of its kind (#3759).
foreach ([101 => 'type=up', 102 => 'type=down'] as $typeID => $args) {
    list($code, $body, $writes, $forced, $events) = driveForce(['typeID' => $typeID]);
    $t->check(
        "a custom $args is forced: 202, isForced 1 (got $code, $events)",
        202 === $code && 1 === $writes && '1' === $forced && 'hook,save' === $events
    );
    list($code, $body, $writes, , $events) = driveForce(
        ['typeID' => $typeID, 'perms' => ['task.task', 'tasktype.1', 'tasktype.2']]
    );
    $t->check(
        "a custom $args forced by a user without tasktype.$typeID answers 403, no save (got $code)",
        403 === $code && 0 === $writes && '' === (string)$events
    );
}
foreach ([
    103 => 'custom type with neither text',
    104 => 'custom mc=yes',
    TaskType::DEPLOY_DEBUG => 'deploy debug'
] as $typeID => $label) {
    list($code, $body, $writes, , $events) = driveForce(['typeID' => $typeID]);
    $t->check(
        "a $label is refused with 422, no save (got $code)",
        422 === $code && 0 === $writes && '' === (string)$events
    );
}

// The handler checks the session and the CSRF token before it reads input.
// (The dispatcher also checks CSRF on every *Post sub; this pins the
// handler's own call, as boot-pin-wiring does for requestpinPost.)
$t->check(
    'forcestartPost() begins with the auth and CSRF check',
    1 === preg_match(
        '/^\s*self::checkAuthAndCSRF\(\);/',
        forceMethodBody($taskSrc, 'forcestartPost')
    )
);

// State 0 is not tested: a task with stateID 0 fails Task::isValid() and is a
// 404 before the state check.
foreach ([1, 2] as $state) {
    foreach (TaskManagement::FORCEABLE_TYPES as $typeID) {
        list($code, $body, $writes, $forced, $events) = driveForce(
            ['stateID' => $state, 'typeID' => $typeID]
        );
        $t->check(
            "type $typeID in state $state is forced: 202, isForced 1 "
            . '(got ' . $code . ', ' . $events . ')',
            202 === $code && 1 === $writes && '1' === $forced
        );
        $t->check(
            "type $typeID in state $state: the listener ran before the save",
            'hook,save' === $events
        );
    }
}

// --- The types ------------------------------------------------------------
$types = TaskManagement::FORCEABLE_TYPES;
sort($types);
$t->check(
    'Force start applies to deploy, deploy without snapins and capture',
    [TaskType::DEPLOY, TaskType::CAPTURE, TaskType::DEPLOY_NO_SNAPINS] === $types
);
foreach ([
    'multicast' => TaskType::MULTICAST,
    'deploy debug' => TaskType::DEPLOY_DEBUG,
    'capture debug' => TaskType::CAPTURE_DEBUG,
    'debug' => TaskType::DEBUG,
    'a snapin task' => TaskType::ALL_SNAPINS,
    'a wipe' => TaskType::FAST_WIPE,
    'inventory' => TaskType::INVENTORY,
] as $label => $typeID) {
    $t->check(
        "$label is not offered Force start",
        [] === array_intersect([$typeID], $types)
    );
}

// --- The page and the JS --------------------------------------------------
$pane = forceMethodBody($taskSrc, '_activePane');
$tabbed = forceMethodBody($taskSrc, '_tabbed');
$t->check(
    'the Force start selected button is added only for task.task with a type it takes, and the pane has no Force Start column',
    1 === preg_match(
        "/'active' === \\\$sub && self::_mayTaskAny\(self::FORCEABLE_TYPES\)\) \{\s*\\\$buttons \.= self::makeButton\(\s*'force-start-selected-'/",
        forceMethodBody($taskSrc, '_paneButtons')
    )
    && false === strpos($pane, 'Force Start')
);
$t->check(
    'the config marker is emitted only for task.task',
    1 === preg_match(
        "/Authorization::can\('task\.task'\)\)\s*\{.*?id=\"force-start-config\"/s",
        $tabbed
    )
);
$t->check(
    'the confirm sentence is one whole translated phrase',
    false !== strpos(
        $tabbed,
        "_('Start this task now, even if its storage node has no free slot?')"
    )
);
$t->check(
    'the JS posts taskid to sub=forcestart after a confirm',
    1 === preg_match(
        "/\\.force-start-selected'.*?window\\.confirm\\(.*?sub=forcestart'.*?\\{taskid:/s",
        $jsSrc
    )
);
$t->check(
    'the JS holds no row button and reads its ids from the marker',
    false === strpos($jsSrc, 'btn btn-sm btn-warning')
    && false === strpos($jsSrc, "'.force-start'")
    && false !== strpos($jsSrc, "forceCfg.data('types')")
    && false !== strpos($jsSrc, "forceCfg.data('states')")
);
$t->check(
    'the JS shows "Forced" in the Status cell once set',
    1 === preg_match(
        "/isForced, 10\\) > 0\\s*\\?.*?forceCfg\\.data\\('forced'\\)/s",
        $jsSrc
    )
);

$t->finish();
