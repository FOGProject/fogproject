<?php
/**
 * A task the database refuses is a server fault on the task forms (#3459).
 *
 * The group task form, the host list's bulk task form and Retry incomplete
 * hosts answer 500 with a plain message, and the fault log gets the reason. A
 * refusal of what was asked keeps its text and its status.
 *
 * Each case reseeds, may put a trigger on one table that refuses the write,
 * and posts to the real page method.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_taskfault_<pid>.
 * FOG_TEST_SERIAL: the multicast cases take the server-wide port lock.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-form-server-fault-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\TaskManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task form server fault DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

// Before the page stubs: their parents load through the booted autoloader.
$pdo = efdBoot('taskfault');

/** The real pages, with the auth gate off and the answer captured. */
class TffGroupPage extends GroupManagement
{
    use EfdPageStub;
}
/** @see TffGroupPage */
class TffHostPage extends HostManagement
{
    use EfdPageStub;
}
/** @see TffGroupPage */
class TffTaskPage extends TaskManagement
{
    use EfdPageStub;
}

/** The master node lookup asks whether the node answers: yes. */
class TffAlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new TffAlwaysOnline());
FogTestHarness::setStatic('FOGBase', 'ajax', true);
$t = new FogChecks();
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");

/**
 * Puts the world back: group 1 holds hosts 1 and 2, image 1 is enabled, and
 * session 1 is a canceled multicast of both hosts that Retry can task again.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function tffSeed(\PDO $pdo)
{
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs',
        'snapinTasks', 'hosts', 'groups', 'groupMembers', 'images', 'taskLog',
        'webhookEvents', 'taskTypes', 'imageGroupAssoc', 'nfsGroups',
        'nfsGroupMembers', 'snapins', 'snapinAssoc', 'imageTypes'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $rows = [
        'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
        'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)'
            => "(1, 'tff-img', 'tff', 1, 1, 9, '1')",
        'nfsGroups (ngID, ngName)' => "(1, 'tff')",
        'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => "(1, 1, '1')",
        'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
            => "(1, 'tff', 1, '1', '1', '192.0.2.1', '/images', '/images', 'fog', 'x', 10)",
        'snapins (sID, sName, sFilePath, sEnabled)' => "(1, 'tff', 'tff.sh', '1')",
        'snapinAssoc (saHostID, saSnapinID)' => '(1, 1), (2, 1)',
        'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced)'
            => "(1, 'Deploy', 'i', 'down', 'both', '', 'type=down', '', '0'),"
            . " (8, 'Multicast', 'i', 'down', 'both', '', 'type=down mc=yes', '', '0'),"
            . " (12, 'All Snapins', 'i', 'fog', 'both', '', '', '', '0')",
        'hosts (hostID, hostName, hostImage, hostPending)' => "(1, 'tff-1', 1, '0'), (2, 'tff-2', 1, '0')",
        '`groups` (groupID, groupName)' => "(1, 'tff')",
        'groupMembers (gmHostID, gmGroupID)' => '(1, 1), (2, 1)',
        'multicastSessions (msID, msName, msState, msImage, msNFSGroupID, msSessClients)' => "(1, 'tff', 5, 1, 1, 2)",
        'tasks (taskID, taskHostID, taskStateID, taskTypeID, taskImageID, taskMulticastSessionID)'
            => '(1, 1, 5, 8, 1, 1), (2, 2, 5, 8, 1, 1)',
    ];
    foreach ($rows as $into => $values) {
        $pdo->exec("INSERT INTO $into VALUES $values");
    }
}

// The installer makes this directory; logFault() never does.
@mkdir(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);

/** What the fault log holds now. */
function tffLog()
{
    $text = '';
    foreach (glob(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
}

/**
 * Seeds, breaks and posts one form.
 *
 * @param \PDO   $pdo    the connection
 * @param string $form   group, bulk or retry
 * @param int    $type   the task type
 * @param array  $post   the POST fields
 * @param array  $before statements to run after the seed
 *
 * @return array [status, decoded body, what the fault log gained]
 */
function tffPost(\PDO $pdo, $form, $type, array $post, array $before = [])
{
    tffSeed($pdo);
    foreach ($before as $sql) {
        $pdo->exec($sql);
    }
    $had = strlen(tffLog());
    $node = 'retry' === $form ? 'task' : ('bulk' === $form ? 'host' : 'group');
    efdRequest($node, '', $post);
    $GLOBALS['sub'] = 'retry' === $form ? 'retryhosts' : 'deploy';
    $GLOBALS['type'] = $type;
    if ('group' !== $form) {
        unset($GLOBALS['id']);
    }
    try {
        if ('group' === $form) {
            (new TffGroupPage())->deployPost();
        } elseif ('bulk' === $form) {
            (new TffHostPage())->deployMultiPost();
        } else {
            (new TffTaskPage())->retryhostsPost();
        }
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body, (string)substr(tffLog(), $had)];
    }
    return [0, [], (string)substr(tffLog(), $had)];
}

/** A trigger that refuses every write of one kind on a table. */
function tffRefuse($event, $table)
{
    return "CREATE TRIGGER `refuse` BEFORE $event ON `$table` FOR EACH ROW "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tff-refused-$table'";
}

$group = ['scheduleType' => 'instant', 'image' => '1'];
$bulk = ['hosts' => ['1', '2'], 'image' => '1'];
$retry = ['sessionid' => '1', 'hostids' => ['1', '2']];
$plain = 'Failed to create task';

// name => [form, task type, post, statements, message, what the log names]
$faults = [
    'group deploy, tasks refused' => ['group', 1, $group, [tffRefuse('INSERT', 'tasks')], $plain, 'tff-refused-tasks'],
    'bulk deploy, tasks refused' => ['bulk', 1, $bulk, [tffRefuse('INSERT', 'tasks')], $plain, 'tff-refused-tasks'],
    'group multicast, tasks refused' => ['group', 8, $group, [tffRefuse('INSERT', 'tasks')], $plain, 'tff-refused-tasks'],
    'bulk multicast, the session refused' => [
        'bulk', 8, $bulk, [tffRefuse('INSERT', 'multicastSessions')],
        'Failed to create multicast task', 'Failed to create multicast task'
    ],
    'group snapins, the job refused' => ['group', 12, $group, [tffRefuse('INSERT', 'snapinJobs')], $plain, 'tff-refused-snapinJobs'],
    'group deploy, the queued snapin cannot be canceled' => [
        'group', 1, $group,
        [
            'INSERT INTO tasks (taskID, taskHostID, taskStateID, taskTypeID) VALUES (3, 1, 1, 12)',
            tffRefuse('UPDATE', 'tasks')
        ],
        'Unable to update task', 'Unable to update task'
    ],
    'retry, tasks refused' => ['retry', 8, $retry, [tffRefuse('INSERT', 'tasks')], $plain, 'tff-refused-tasks'],
];
foreach ($faults as $name => list($form, $type, $post, $before, $message, $logged)) {
    list($status, $body, $log) = tffPost($pdo, $form, $type, $post, $before);
    $answer = (string)json_encode($body);
    $t->check("$name: 500 (got $status $answer)", 500 === $status);
    $t->check("$name: the plain message (got $answer)", ($body['error'] ?? null) === $message);
    $t->check(
        "$name: no SQL in the answer",
        false === strpos($answer, 'SQLSTATE') && false === stripos($answer, 'INSERT INTO')
    );
    // The page's own line: PDODB logs the failed statement by itself too.
    $t->check(
        "$name: the fault log names the reason",
        1 === preg_match('/Task not created: .*' . preg_quote($logged, '/') . '/', $log)
    );
}

// Every shape a failure has when it reaches a caller.
$sql = "Assignment resolution failed: SQLSTATE[42S02]: INSERT INTO `x`";
foreach ([
    'a plain exception with the driver text' => [new \Exception($sql), true, $plain],
    'the assignment read' => [new \RuntimeException($sql), true, $plain],
    'a failed list read' => [new \RuntimeException('{"error":"An internal error","code":"server.database"}', 406), true, $plain],
    'a PDOException' => [new \PDOException('server has gone away'), true, $plain],
    'a coded server fault' => [new \RuntimeException('No free port', 500), true, 'No free port'],
    'a refusal' => [new \Exception('No snapins associated'), false, 'No snapins associated'],
    'a busy lock' => [new \Exception('Try again', 503), false, 'Try again'],
] as $name => list($thrown, $fault, $text)) {
    $serverFault = false;
    $got = \FOG\Base\FOGBase::taskFailureText($thrown, $serverFault);
    $t->check("$name: fault " . json_encode($fault) . ", '$text' (got $got)", $fault === $serverFault && $text === $got);
}

$disabled = ["UPDATE images SET imageEnabled = '0'"];
$refusals = [
    'group, disabled image' => ['group', 1, $group, $disabled, 'Image is not enabled', 400],
    // The web answer of a refusal the API answers with 400 too (#4704).
    'group, every host has a task' => [
        'group', 1, ['scheduleType' => 'instant', 'image' => '1', 'conflicts' => 'exclude'],
        ['INSERT INTO tasks (taskID, taskHostID, taskStateID, taskTypeID) VALUES (3, 1, 1, 1), (4, 2, 1, 1)'],
        'No hosts available to task', 400
    ],
    'bulk, disabled image' => ['bulk', 1, $bulk, $disabled, 'Image is not enabled', 400],
    'group, no image picked' => ['group', 1, ['scheduleType' => 'instant'], [], 'Select an image to deploy', 400],
    'retry, nothing selected' => ['retry', 8, ['sessionid' => '1'], [], 'None of the selected hosts can be retried.', 409],
];
foreach ($refusals as $name => list($form, $type, $post, $before, $message, $code)) {
    list($status, $body) = tffPost($pdo, $form, $type, $post, $before);
    $answer = (string)json_encode($body);
    $t->check("$name: $code (got $status $answer)", $code === $status);
    $t->check("$name: the refusal keeps its text (got $answer)", ($body['error'] ?? null) === $message);
}

// The same posts succeed with nothing in the way.
foreach ([['group', 1, $group], ['bulk', 1, $bulk], ['group', 8, $group], ['retry', 8, $retry]] as list($form, $type, $post)) {
    list($status, $body) = tffPost($pdo, $form, $type, $post);
    $t->check("$form type $type works: 201 (got $status " . json_encode($body) . ')', 201 === $status);
}

// Loading the host form distinguishes a missing type from a failed ID query.
tffSeed($pdo);
efdRequest('host', '', []);
$GLOBALS['sub'] = 'deploy';
$GLOBALS['type'] = 999;
$missing = null;
try {
    (new TffHostPage())->deploy();
} catch (EfdSent $sent) {
    $missing = $sent;
}
$t->check(
    'missing task type preserves HTTP 400 and its existing reference-free refusal',
    $missing !== null && 400 === $missing->status
        && 'Task type 999 is missing from this server.' === ($missing->body['error'] ?? null)
        && !isset($missing->body['instance'])
);

$GLOBALS['type'] = 1;
$throwing = \FOG\Db\PDODB::$throwOnQueryError;
$refusedRead = $refusedPost = null;
$pdo->exec('RENAME TABLE `taskTypes` TO `tffTaskTypes`');
try {
    try {
        (new TffHostPage())->deploy();
    } catch (EfdSent $sent) {
        $refusedRead = $sent;
    }
    efdRequest('host', '', ['scheduleType' => 'instant']);
    $GLOBALS['sub'] = 'deploy';
    try {
        (new TffHostPage())->deployPost();
    } catch (EfdSent $sent) {
        $refusedPost = $sent;
    }
} finally {
    $pdo->exec('RENAME TABLE `tffTaskTypes` TO `taskTypes`');
}
$readBody = $refusedRead->body ?? [];
$hasId = 1 === preg_match('/^urn:fog:request:[0-9a-f]{32}$/D', (string)($readBody['instance'] ?? ''));
$t->check(
    'host form read returns HTTP 400 and a database reference (got ' . json_encode($readBody) . ')',
    400 === ($refusedRead->status ?? null) && 'server.database' === ($readBody['code'] ?? null) && $hasId
);
$t->check(
    'failed host form read has generic text and restores the query error mode',
    \FOG\Router\Problem::genericText() === ($readBody['error'] ?? null)
        && $throwing === \FOG\Db\PDODB::$throwOnQueryError
);

$t->check(
    'failed host task type lookup at submission is a referenced 500 without a new task',
    500 === ($refusedPost->status ?? null) && $plain === ($refusedPost->body['error'] ?? null)
        && 1 === preg_match('/^urn:fog:request:[0-9a-f]{32}$/D', (string)($refusedPost->body['instance'] ?? ''))
        && 2 === (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn()
);

$t->finish();
