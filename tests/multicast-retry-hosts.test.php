<?php
/**
 * Retry incomplete hosts for a multicast session (#2259).
 *
 * THE FEATURE. Start Now (#2258) and a per-host cancel delete the
 * multicastSessionsAssoc row of each canceled task, so a canceled host
 * vanished from its session. tasks.taskMulticastSessionID (schema 491) is the
 * lasting link. MulticastSession::retryCandidates() lists the hosts whose
 * latest task in the session is Failed or Canceled, and retryHosts() tasks
 * the selected ones again: two or more as one new multicast session, one as a
 * unicast Deploy of the session's image.
 *
 * WHAT THIS PINS:
 *
 *   retryCandidates()  DRIVEN against an in-memory model of the tables (the
 *                      same query shapes tests/multicast-start-now.test.php
 *                      answers). Failed and Canceled hosts are in; Complete,
 *                      active, hostless and deleted hosts are out; the latest
 *                      task of a host wins; a canceled host found ONLY by the
 *                      lasting link, with no association row, is in.
 *   retryPlan()        DRIVEN. It is the seam for the branch decision: unknown
 *                      ids are ignored, none valid is 409, a host that holds
 *                      an active task is left out and named, all busy is 409,
 *                      two hosts is multicast and one is unicast.
 *   retryHosts()       DRIVEN for its refusals (a changed mode, an invalid
 *                      image), which write nothing. The two arms that create
 *                      tasks need a storage group, a node and a batch insert
 *                      the fake cannot give, so their arguments are pinned in
 *                      the SOURCE: this session's image, shutdown and family,
 *                      the retry name, and Deploy with the session's image.
 *   The insert sites   Every code path that writes a multicastSessionsAssoc
 *                      row also writes taskMulticastSessionID.
 *   The wiring         The route permission, the POST guard, the session id,
 *                      the site scope of the session and of every host, and
 *                      the task type gate.
 *
 * Usage: php tests/multicast-retry-hosts.test.php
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
use FOG\Items\MulticastSession;
use FOG\Items\TaskState;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-retry-hosts');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// The in-memory model of the session tables, shared with the Start Now test.
require __DIR__ . '/lib/multicast-session-tables.php';

$queued = (int)TaskState::getQueuedState();
$progress = (int)TaskState::getProgressState();
$complete = (int)TaskState::getCompleteState();
$canceled = (int)TaskState::getCancelledState();
$failed = (int)TaskState::getFailedState();

/**
 * Builds the tables for session 10 (image 7, shutdown 1, family 4).
 *
 * @param array $tasks   Task rows: id, host, state, link (session or null),
 *                       assoc (true when it has an association row).
 * @param array $hostIDs The hosts that exist.
 *
 * @return MulticastSessionTables
 */
function retryTables(array $tasks, array $hostIDs)
{
    $m = new MulticastSessionTables();
    $m->rows['multicastSessionsAssoc'] = [];
    $m->rows['tasks'] = [];
    $n = 0;
    foreach ($tasks as $task) {
        if (!empty($task['assoc'])) {
            $m->rows['multicastSessionsAssoc'][] = [
                'msaID' => ++$n,
                'msID' => 10,
                'tID' => $task['id']
            ];
        }
        $m->rows['tasks'][] = [
            'taskID' => $task['id'],
            'taskStateID' => $task['state'],
            'taskHostID' => $task['host'],
            'taskTypeID' => $task['type'] ?? 8,
            'taskMulticastSessionID' => $task['link'] ?? null
        ];
    }
    $m->rows['hosts'] = [];
    foreach ($hostIDs as $hostID) {
        $m->rows['hosts'][] = [
            'hostID' => $hostID,
            'hostName' => 'pc-' . $hostID
        ];
    }
    global $queued, $progress, $complete, $canceled, $failed;
    $m->rows['taskStates'] = [
        ['tsID' => $failed, 'tsName' => 'Failed'],
        ['tsID' => $canceled, 'tsName' => 'Canceled'],
        ['tsID' => $complete, 'tsName' => 'Complete'],
        ['tsID' => $progress, 'tsName' => 'In-Progress'],
        ['tsID' => $queued, 'tsName' => 'Queued']
    ];
    $m->rows['multicastSessions'] = [
        [
            'msID' => 10,
            'msName' => 'lab',
            'msImage' => 7,
            'msShutdown' => 1,
            'msFamily' => 4,
            'msState' => $complete,
            'msNFSGroupID' => 1
        ]
    ];
    // Image 7 is missing from this table on purpose: retryHosts() refuses it.
    $m->rows['images'] = [];
    return $m;
}

/**
 * Runs a callable against the tables, quietly.
 *
 * @param MulticastSessionTables $m  The tables.
 * @param callable    $fn Receives the session.
 *
 * @return array [result or null, exception code or null, message]
 */
function runRetry($m, $fn)
{
    global $db;
    $db->responder = [$m, 'answer'];
    $result = null;
    $code = null;
    $message = '';
    // UbootTftpSync and the loaders reach for things the fake cannot give;
    // their complaints are about the harness, not about the behavior.
    ob_start();
    try {
        $result = @$fn(new MulticastSession(10));
    } catch (\Exception $e) {
        $code = $e->getCode();
        $message = $e->getMessage();
    }
    ob_end_clean();
    $db->responder = null;
    return [$result, $code, $message];
}

// The tasks of a mixed session:
//   1  host 101 Failed, association row
//   2  host 102 Canceled, lasting link ONLY (the row was deleted)
//   3  host 103 Complete
//   4  host 104 In-Progress
//   5  hostless Canceled, link only
//   6  host 106 Failed, then 7 Complete (later): not a candidate
//   8  host 108 Complete, then 9 Canceled (later): a candidate, task 9
//   10 host 110 Canceled, but the host no longer exists
//   11 host 111 Failed, then 12 Queued (later): not a candidate
//   13 host 101 Failed in ANOTHER session (11): not this session's
//   14 host 114 Failed, association row only (made before schema 491)
$tasks = [
    ['id' => 1, 'host' => 101, 'state' => $failed, 'link' => 10, 'assoc' => true],
    ['id' => 2, 'host' => 102, 'state' => $canceled, 'link' => 10],
    ['id' => 3, 'host' => 103, 'state' => $complete, 'link' => 10, 'assoc' => true],
    ['id' => 4, 'host' => 104, 'state' => $progress, 'link' => 10, 'assoc' => true],
    ['id' => 5, 'host' => null, 'state' => $canceled, 'link' => 10],
    ['id' => 6, 'host' => 106, 'state' => $failed, 'link' => 10],
    ['id' => 7, 'host' => 106, 'state' => $complete, 'link' => 10, 'assoc' => true],
    ['id' => 8, 'host' => 108, 'state' => $complete, 'link' => 10],
    ['id' => 9, 'host' => 108, 'state' => $canceled, 'link' => 10],
    ['id' => 10, 'host' => 110, 'state' => $canceled, 'link' => 10],
    ['id' => 11, 'host' => 111, 'state' => $failed, 'link' => 10],
    ['id' => 12, 'host' => 111, 'state' => $queued, 'link' => 10, 'assoc' => true],
    ['id' => 13, 'host' => 101, 'state' => $failed, 'link' => 11],
    ['id' => 14, 'host' => 114, 'state' => $failed, 'link' => null, 'assoc' => true]
];
$hosts = [101, 102, 103, 104, 106, 108, 111, 114];

// --- retryCandidates() ----------------------------------------------------
$m = retryTables($tasks, $hosts);
list($rows, $code) = runRetry(
    $m,
    function ($s) {
        return $s->retryCandidates();
    }
);
$byHost = [];
foreach ((array)$rows as $row) {
    $byHost[$row['hostID']] = $row;
}
$t->check(
    'the candidates are the Failed and Canceled hosts, and only those',
    [101, 102, 108, 114] === array_keys($byHost)
);
$t->check(
    'a Failed host with an association row is in, with its state name',
    isset($byHost[101]) && 1 === $byHost[101]['taskID']
    && 'Failed' === $byHost[101]['stateName']
    && 'pc-101' === $byHost[101]['hostName']
);
$t->check(
    'a Canceled host found ONLY by the lasting link, with no association row, is in',
    isset($byHost[102]) && 2 === $byHost[102]['taskID']
    && 'Canceled' === $byHost[102]['stateName']
);
$t->check(
    'a task made before schema 491 (association row, no link) is still found',
    isset($byHost[114]) && 14 === $byHost[114]['taskID']
);
$t->check(
    'the latest task wins: Canceled after Complete is in, as task 9',
    isset($byHost[108]) && 9 === $byHost[108]['taskID']
);
$t->check(
    'the latest task wins: Complete after Failed is out',
    !isset($byHost[106])
);
$t->check(
    'a host whose latest task is queued again is out',
    !isset($byHost[111])
);
$t->check(
    'a Complete host and an In-Progress host are out',
    !isset($byHost[103]) && !isset($byHost[104])
);
$t->check(
    'a hostless task and a deleted host are out',
    !isset($byHost[0]) && !isset($byHost[110])
);
$t->check(
    'a task linked to another session does not count for this one',
    1 === $byHost[101]['taskID']
);
$t->check(
    'each host appears once',
    count($rows) === count($byHost)
);

// --- A host a retry already completed is not offered again (S1) -----------
//   21  host 102 Complete Multi-Cast, in another session, NEWER than task 2
//   22  host 101 Failed Multi-Cast, in another session, newer than task 1
//   23  host 108 Complete Memtest, newer than task 9: not a deploy
//   24  host 114 Queued Multi-Cast, newer: busy, stays a candidate here
//   Task 8 (host 108, Complete) is OLDER than its candidate task 9.
$later = array_merge(
    $tasks,
    [
        ['id' => 21, 'host' => 102, 'state' => $complete, 'type' => 8, 'link' => 11],
        ['id' => 22, 'host' => 101, 'state' => $failed, 'type' => 8, 'link' => 11],
        ['id' => 23, 'host' => 108, 'state' => $complete, 'type' => 4, 'link' => null],
        ['id' => 24, 'host' => 114, 'state' => $queued, 'type' => 8, 'link' => null]
    ]
);
$m = retryTables($later, $hosts);
list($rows) = runRetry(
    $m,
    function ($s) {
        return $s->retryCandidates();
    }
);
$ids = array_column((array)$rows, 'hostID');
$t->check(
    'a host with a newer Complete Multi-Cast task elsewhere is not a candidate',
    !in_array(102, $ids)
);
$t->check(
    'a newer Failed task does not drop the host',
    in_array(101, $ids)
);
$t->check(
    'a newer Complete task that is not a deploy does not drop the host',
    in_array(108, $ids)
);
$t->check(
    'an older Complete task does not drop the host (task 8 before task 9)',
    in_array(108, $ids)
);
$t->check(
    'a newer ACTIVE task stays a candidate: retryPlan() leaves it out as busy',
    in_array(114, $ids)
);

// --- The shutdown flag of an old group session (S2b) ----------------------
$flagged = array_merge(
    $tasks,
    [['id' => 30, 'host' => 101, 'state' => $failed, 'link' => 10, 'shutdown' => '1']]
);
foreach ([[$tasks, false], [$flagged, true]] as $case) {
    $m = retryTables($case[0], $hosts);
    // The tasks table of the fake has no shutdown column unless given one.
    foreach ($m->rows['tasks'] as $i => $row) {
        $m->rows['tasks'][$i]['taskShutdown'] = $row['taskShutdown'] ?? '';
    }
    foreach ($case[0] as $i => $task) {
        if (isset($task['shutdown'])) {
            foreach ($m->rows['tasks'] as $j => $row) {
                if ($row['taskID'] == $task['id']) {
                    $m->rows['tasks'][$j]['taskShutdown'] = $task['shutdown'];
                }
            }
        }
    }
    // The session's own flag is off: only a task can carry it.
    $m->rows['multicastSessions'][0]['msShutdown'] = 0;
    list($res) = runRetry(
        $m,
        function ($s) {
            $method = new \ReflectionMethod($s, '_anyTaskShutdown');
            $method->setAccessible(true);
            return $method->invoke($s);
        }
    );
    $t->check(
        'a session whose own flag is off ' . ($case[1] ? 'but a task has it set keeps' : 'and no task has it set loses')
        . ' the shutdown flag on retry',
        $case[1] === $res
    );
}

// --- retryPlan() ----------------------------------------------------------
$plan = function (array $ids) {
    return function ($s) use ($ids) {
        return $s->retryPlan($ids);
    };
};

$m = retryTables($tasks, $hosts);
list($res, $code, $msg) = runRetry($m, $plan([999, 103, 104]));
$t->check(
    'ids that are not candidates are ignored, and none valid is 409',
    null === $res && 409 === $code
    && 'None of the selected hosts can be retried.' === $msg
);

list($res, $code) = runRetry($m, $plan([101, 102, 999, 103]));
$t->check(
    'an unknown id among valid ones is ignored, not an error',
    null === $code && [101, 102] === $res['hostIDs']
);
$t->check(
    'two hosts left is one new multicast session',
    'multicast' === $res['mode'] && [] === $res['leftOut']
);

list($res) = runRetry($m, $plan([102]));
$t->check(
    'one host left is a unicast deploy',
    'unicast' === $res['mode'] && [102] === $res['hostIDs']
);

// Host 101 already holds a new queued task, of an imaging type.
$busy = $tasks;
$busy[] = ['id' => 20, 'host' => 101, 'state' => $queued, 'type' => 1, 'link' => null];
$m = retryTables($busy, $hosts);
list($res, $code) = runRetry($m, $plan([101, 102, 108]));
$t->check(
    'a host that already has an imaging task is left out and named',
    null === $code && ['pc-101'] === $res['leftOut']
    && [102, 108] === $res['hostIDs']
);
$t->check(
    'and the hosts that remain are still two, so still multicast',
    'multicast' === $res['mode']
);

list($res) = runRetry($m, $plan([101, 102]));
$t->check(
    'a left-out host can turn two hosts into one unicast deploy',
    'unicast' === $res['mode'] && [102] === $res['hostIDs']
    && ['pc-101'] === $res['leftOut']
);

list($res, $code, $msg) = runRetry($m, $plan([101]));
$t->check(
    'every selected host busy is 409',
    null === $res && 409 === $code
    && 'Every selected host already has a task.' === $msg
);

// --- retryHosts() refusals ------------------------------------------------
$m = retryTables($tasks, $hosts);
list($res, $code, $msg) = runRetry(
    $m,
    function ($s) {
        return $s->retryHosts([101, 102], 'tester', 'unicast');
    }
);
$t->check(
    'a mode other than the one checked is 409 and writes nothing',
    null === $res && 409 === $code
    && 'The hosts changed. Reload the page and try again.' === $msg
    && 0 === $m->writes
);

list($res, $code, $msg) = runRetry(
    $m,
    function ($s) {
        return $s->retryHosts([101, 102], 'tester', 'multicast');
    }
);
$t->check(
    'a session whose image is gone is 409 "Image is not valid", writing nothing',
    null === $res && 409 === $code && 'Image is not valid' === $msg
    && 0 === $m->writes
);

list($res, $code, $msg) = runRetry(
    $m,
    function ($s) {
        return $s->retryHosts([999], 'tester');
    }
);
$t->check(
    'retryHosts() with no valid host is 409 before it looks at the image',
    null === $res && 409 === $code
    && 'None of the selected hosts can be retried.' === $msg
);

// --- retryHosts() arms, pinned in the source ------------------------------
$web = dirname(__DIR__) . '/packages/web';
$sessionSrc = (string)file_get_contents($web . '/src/Items/MulticastSession.php');
$taskSrc = (string)file_get_contents($web . '/src/Pages/TaskManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function retryMethodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\((?:[^)]|\n)*?\)(?::\s*\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

$retry = retryMethodBody($sessionSrc, 'retryHosts');
$t->check('retryHosts() exists', '' !== $retry);
$t->check(
    'two or more hosts call the shared helper with this session\'s shutdown and family',
    false !== strpos($retry, 'self::createForHosts(')
    && 1 === preg_match('/\$shutdown\s*=\s*\(bool\)\$this->get\(\'shutdown\'\)/', $retry)
    && 1 === preg_match('/\$family\s*=\s*\(int\)\$this->get\(\'family\'\)/', $retry)
    && false !== strpos($retry, "Route::getItem('tasktype', TaskType::MULTICAST)")
);
$t->check(
    'the helper gets this session\'s image, not the host\'s',
    false !== strpos($retry, "new Image(\$this->get('image'))")
);
$t->check(
    'the new session is named with a whole-phrase "%s retry"',
    false !== strpos($retry, "sprintf(_('%s retry'), \$name)")
);
$t->check(
    'one host is a unicast Deploy of this session\'s image through Host::createImagePackage()',
    false !== strpos($retry, "Route::getItem('tasktype', TaskType::DEPLOY)")
    && false !== strpos($retry, '(int)$Image->get(\'id\')')
    && false !== strpos($retry, '$Host->createImagePackage(')
);
$t->check(
    'the host\'s own assigned image is never set',
    false === strpos($retry, "->set('imageID'")
);
$t->check(
    'the busy-host test is the group\'s one definition',
    false !== strpos(retryMethodBody($sessionSrc, 'retryPlan'), 'Group::activeTaskFilter(')
);
$t->check(
    'retryHosts() checks no permission itself',
    false === strpos($retry, 'Authorization::')
);

// S3: capacity and the port are refused BEFORE anything is canceled, in the
// retry and in the group, and the helper takes the port it is given.
$order = function ($body, array $needles) {
    $last = -1;
    foreach ($needles as $needle) {
        $at = strpos($body, $needle);
        if (false === $at || $at <= $last) {
            return false;
        }
        $last = $at;
    }
    return true;
};
$t->check(
    'retryHosts(): capacity, then the port, then the snapin cancel, then the helper',
    $order(
        $retry,
        [
            'self::assertCapacity();',
            'self::allocatePort();',
            'Host::cancelQueuedSnapins(',
            'self::createForHosts('
        ]
    )
);
$groupSrc = (string)file_get_contents($web . '/src/Items/Group.php');
$groupBody = retryMethodBody($groupSrc, '_createImagePackage');
$t->check(
    'Group: capacity, then the port, then the replace cancel, then the helper',
    $order(
        $groupBody,
        [
            // One entry per session, the slow ones included (#2391).
            'MulticastSession::assertCapacity(count($planned));',
            'MulticastSession::allocatePort(',
            '$this->_cancelReplaced(',
            'MulticastSession::createForHosts('
        ]
    )
);
$helper = retryMethodBody($sessionSrc, 'createForHosts');
$t->check(
    'the helper allocates no port and checks no capacity: it is given the port',
    '' !== $helper
    && false === strpos($helper, 'allocatePort(')
    && false === strpos($helper, 'assertCapacity(')
    && false !== strpos($helper, "->set('port', (int)\$port)")
);
// S2a, T1, T4: the session records its shutdown flag; no spare options.
$t->check(
    'the helper writes the session\'s shutdown flag',
    false !== strpos($helper, "->set('shutdown', (int)(bool)\$shutdown)")
);
$t->check(
    'the helper takes no $sessionExtra and returns no unused stat',
    false === strpos($sessionSrc, 'sessionExtra')
    && false === strpos($helper, "'stat'")
);

// --- Every association insert also writes the lasting link ----------------
$sites = 0;
$saveSites = 0;
$missing = [];
$iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($web . '/src', \FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if ('php' !== $file->getExtension()) {
        continue;
    }
    $src = (string)file_get_contents($file->getPathname());
    // The two ways a row is written: one by one, and in a batch.
    if (!preg_match_all(
        '/\(new MulticastSessionAssociation\(\)\)\s*->set\(\s*\'msID\'|\(new MulticastSessionAssociationManager\(\)\)\s*->insertBatch/',
        $src,
        $hits,
        PREG_OFFSET_CAPTURE
    )) {
        continue;
    }
    foreach ($hits[0] as $hit) {
        // A row written by save() is covered by the model, checked below. Only
        // the batch insert bypasses save() and has to write the field itself.
        if (false === strpos($hit[0], 'insertBatch')) {
            $saveSites++;
            continue;
        }
        $sites++;
        // The enclosing method: from the last method signature before the
        // hit to the next one.
        $before = substr($src, 0, $hit[1]);
        $start = 0;
        if (preg_match_all('/\n    (?:public|private|protected)[^\n]*function /', $before, $sigs, PREG_OFFSET_CAPTURE)) {
            $start = end($sigs[0])[1];
        }
        $after = preg_match('/\n    (?:public|private|protected)[^\n]*function /', $src, $n, PREG_OFFSET_CAPTURE, $hit[1])
            ? $n[0][1] : strlen($src);
        if (false === strpos(substr($src, $start, $after - $start), 'multicastSessionID')) {
            $missing[] = $file->getFilename();
        }
    }
}
$t->check(
    'the scan finds the one batch insert (createForHosts) and the two save() sites (Host, BootToken)',
    1 === $sites && 2 === $saveSites
);
$t->check(
    'the batch insert writes taskMulticastSessionID' . ($missing ? ' (missing in ' . implode(', ', $missing) . ')' : ''),
    [] === $missing
);
$modelSrc = (string)file_get_contents($web . '/src/Items/MulticastSessionAssociation.php');
$modelSave = retryMethodBody($modelSrc, 'save');
$t->check(
    'the association model\'s save() writes the task\'s link, through a manager update and only while it is empty',
    '' !== $modelSave
    && false !== strpos($modelSave, 'parent::save()')
    && false !== strpos($modelSave, "(new TaskManager())->update(")
    && false !== strpos($modelSave, "'multicastSessionID' => \$msID")
    && false !== strpos($modelSave, "get('multicastSessionID')")
    && false === strpos($modelSave, 'Task($taskID))->save')
);
// The model driven: a row saved for a task with no link writes the link; a task
// that already has one keeps it.
foreach ([[null, 10], [11, 11]] as $case) {
    $m = retryTables([
        ['id' => 40, 'host' => 101, 'state' => $queued, 'link' => $case[0]]
    ], $hosts);
    $db->responder = [$m, 'answer'];
    ob_start();
    try {
        @(new \FOG\Items\MulticastSessionAssociation())
            ->set('msID', 10)
            ->set('taskID', 40)
            ->save();
    } catch (\Throwable $e) {
        $modelError = $e->getMessage();
    }
    ob_end_clean();
    $db->responder = null;
    $linkNow = $m->rows['tasks'][0]['taskMulticastSessionID'];
    $t->check(
        $case[0] ? 'a task that already has a link keeps it' : 'saving an association row links an unlinked task',
        $case[1] === $linkNow
    );
}
// An archived session is set on the task once, before its first save, so that
// save can judge the recorded engine.
$hostSource = (string)file_get_contents($web . '/src/Items/Host.php');
$linked = (int)strpos($hostSource, "'multicastSessionID'");
$t->check(
    'and Host no longer saves the Task a second time for it',
    1 === substr_count($hostSource, "'multicastSessionID'")
    && 1 === preg_match(
        '/null !== \$MulticastSession->archiveGeneration\(\)\) \{\s+\$Task->set\(\'multicastSessionID\'/',
        $hostSource
    )
    // The archive, cancel-with-deploy and ordinary unicast arms follow it.
    && 3 === substr_count(substr($hostSource, $linked), '$Task->save()')
);
$t->check(
    'and nothing clears the column on cancel or complete',
    false === strpos(
        (string)file_get_contents($web . '/src/Managers/TaskManager.php'),
        'multicastSessionID'
    )
    && false === strpos(
        (string)file_get_contents($web . '/src/Items/Task.php'),
        "'multicastSessionID', null"
    )
);

// --- The wiring no behavior test reaches ----------------------------------
$post = retryMethodBody($taskSrc, 'retryhostsPost');
$get = retryMethodBody($taskSrc, 'retryhosts');
$t->check(
    'the retryhosts sub needs task.task on POST',
    'task.task' === Authorization::resolvePagePermission('task', 'retryhosts', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'task.task' === Authorization::resolvePagePermission('task', 'retryhosts', false)
);
$t->check('retryhostsPost() exists', '' !== $post);
$t->check(
    'retryhostsPost() begins with the auth and CSRF check',
    0 === strpos(ltrim($post), 'self::checkAuthAndCSRF();')
);
$t->check(
    'it reads "sessionid", not "id"',
    false !== strpos($post, "INPUT_POST, 'sessionid'")
);
$t->check(
    'it reads the hosts as an int array from POST',
    1 === preg_match("/INPUT_POST,\s*'hostids',\s*FILTER_VALIDATE_INT,\s*FILTER_REQUIRE_ARRAY/", $post)
);
$t->check(
    'it applies the site scope to the session',
    false !== strpos($post, 'BootPin::requireSession(')
);
$t->check(
    'and to every selected host',
    false !== strpos($post, "Route::getIds('host'")
);
$t->check(
    'and the task type gate, Multi-Cast for many and Deploy for one',
    false !== strpos($post, 'assertTaskType(')
    && false !== strpos($post, 'TaskType::MULTICAST')
    && false !== strpos($post, 'TaskType::DEPLOY')
);
$t->check(
    'the gate runs before the retry does',
    strpos($post, 'assertTaskType(') < strpos($post, '->retryHosts(')
);
$t->check(
    'a GET answers 405',
    '' !== $get && false !== strpos($get, 'HTTP_METHOD_NOT_ALLOWED')
);

$t->finish();
