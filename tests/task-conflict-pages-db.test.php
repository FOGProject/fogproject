<?php
/**
 * The pages behind the conflict dialog of a new task (#4015), on the real
 * GroupManagement::deployPost(), HostManagement::deployPost() and
 * TaskManagement::activePost() against a real database:
 *
 * - a confirmed cancel does what Active Tasks does, the host token included,
 *   and the plain v2 cancel still leaves the token alone;
 * - a cancel that did not finish is a failure, and a database error never
 *   shows its text;
 * - the group form can leave out or replace all busy hosts, and both keep to
 *   the hosts chosen in the dialog;
 * - a scheduled task refuses a choice of hosts;
 * - without the option, a page answers as before.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-conflict-pages-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\RouteProblem;
use FOG\Router\RouteTasking;
use FOG\TaskHandling\TaskConflicts;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task conflict pages DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

$pdo = efdBoot('conflictpages');
$pdo->exec("SET SESSION sql_mode = ''");

/** Keeps the first answer: a page can answer again from its own catch. */
trait TcpPageStub
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $GLOBALS['tcp_sent'] = $GLOBALS['tcp_sent'] ?? [(int)$code, (array)json_decode($body, true)];
        throw new EfdSent('sent');
    }
}
class TcpGroupPage extends GroupManagement
{
    use TcpPageStub;
}
class TcpHostPage extends HostManagement
{
    use TcpPageStub;
}
class TcpTaskPage extends TaskManagement
{
    use TcpPageStub;
}

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        return [true];
    }
    public function process(...$args): array
    {
        return [];
    }
});
FogTestHarness::setStatic('FOGBase', 'ajax', true);
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);

foreach ([
    "hosts (hostID, hostName, hostImage, hostPending) VALUES (1, 'tcp-1', 1, '0'), (2, 'tcp-2', 1, '0'), (3, 'tcp-3', 1, '0')",
    "`groups` (groupID, groupName) VALUES (1, 'tcp')",
    'groupMembers (gmHostID, gmGroupID) VALUES (1, 1), (2, 1), (3, 1)',
    "imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')",
    'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)'
        . " VALUES (1, 'tcp-img', 'tcp', 1, 1, 9, '1')",
    "nfsGroups (ngID, ngName) VALUES (1, 'tcp')",
    "imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, '1')",
    'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
        . " VALUES (1, 'tcp', 1, '1', '1', '192.0.2.1', '/images', '/images', 'fog', 'x', 10)",
    'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced)'
        . " VALUES (1, 'Deploy', 'i', 'down', 'both', '', 'type=down', '', '0')",
    "taskStates (tsID, tsName) VALUES (1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (5, 'Canceled')",
] as $insert) {
    $pdo->exec('INSERT INTO ' . $insert);
}

$send = static function (string $node, string $class, string $method, ?int $id, array $fields): array {
    efdRequest($node, '', $fields);
    $GLOBALS['filter_input_array_fixture'] = ['tasks' => $fields['tasks'] ?? null];
    $GLOBALS['sub'] = null === $id ? 'active' : 'deploy';
    $GLOBALS['type'] = 1;
    $GLOBALS['id'] = $id;
    if (null === $id) {
        unset($GLOBALS['id']);
    }
    $GLOBALS['tcp_sent'] = null;
    try {
        (new $class())->{$method}();
    } catch (EfdSent $sent) {
        // Read below.
    }
    return $GLOBALS['tcp_sent'] ?? [0, []];
};
$group = static fn (array $more) => $send('group', TcpGroupPage::class, 'deployPost', 1, $more + [
    'scheduleType' => 'instant', 'reportTaskConflicts' => '1', 'image' => '1'
]);
$host = static fn (int $id, array $more = []) => $send('host', TcpHostPage::class, 'deployPost', $id, $more + [
    'scheduleType' => 'instant'
]);
$cancel = static fn (int $id, string $confirmation) => $send('task', TcpTaskPage::class, 'activePost', null, [
    'tasks' => [$id], 'cancelconfirm' => '1', 'cancelConfirmation' => $confirmation
]);
$task = static function (int $id, int $host, int $state = 1) use ($pdo): void {
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID)"
        . " VALUES ($id, 'tcp', $host, $state, 1, 1)");
};
$state = static fn (int $id) => (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $id")->fetchColumn();
$new = static fn () => array_map('intval', $pdo->query(
    'SELECT taskHostID FROM tasks WHERE taskID >= 100 ORDER BY taskHostID'
)->fetchAll(\PDO::FETCH_COLUMN));
$reset = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM tasks');
    $pdo->exec('DELETE FROM scheduledTasks');
    $pdo->exec('ALTER TABLE tasks AUTO_INCREMENT = 100');
    $pdo->exec("UPDATE hosts SET hostInfoKey = 'old-token', hostInfoLock = '1'");
};
$token = static fn (int $id) => (string)$pdo->query("SELECT hostInfoKey FROM hosts WHERE hostID = $id")->fetchColumn();
$confirmation = static fn (array $answer) => (string)($answer[1]['conflicts'][0]['actions']['cancelConfirmation'] ?? '');
$t = new FogChecks();

// The cancel of the dialog and the plain one.
$reset();
$task(10, 1, 3);
$answer = $host(1, ['reportTaskConflicts' => '1']);
$t->check('a busy host is refused, with its task', 409 === $answer[0]
    && 10 === ($answer[1]['conflicts'][0]['existingTask']['id'] ?? null));
$done = $cancel(10, $confirmation($answer));
$t->check("the page cancels a running task ({$done[0]} " . json_encode($done[1]) . ')', 202 === $done[0] && 5 === $state(10));
$t->check('and the host gets a new token, as from Active Tasks', !in_array($token(1), ['', 'old-token'], true));
$t->check('nothing takes its place by itself', [] === $new());
$reset();
$task(10, 1, 3);
RouteTasking::cancel('Task', 10);
$plain = $token(1);
$reset();
$task(10, 1, 3);
RouteTasking::cancelConfirmed(10, $confirmation($host(1, ['reportTaskConflicts' => '1'])));
// Each cancel makes a token of its own, so the two are never the same (#4701).
$isNew = static fn (string $value): bool => !in_array($value, ['', 'old-token'], true);
$t->check('the plain v2 cancel gives the host a new token', $isNew($plain));
$t->check('and so does the confirmed one', 5 === $state(10) && $isNew($token(1)));

$reset();
$task(10, 1, 1);
$answer = $host(1, ['reportTaskConflicts' => '1']);
$pdo->exec('UPDATE tasks SET taskStateID = 2 WHERE taskID = 10');
$done = $cancel(10, $confirmation($answer));
$t->check('a task that checked in meanwhile asks again', 409 === $done[0] && 2 === $state(10));

// A cancel that does not finish.
$answer = $host(1, ['reportTaskConflicts' => '1']);
$pdo->exec('CREATE TRIGGER `refuse` BEFORE UPDATE ON tasks FOR EACH ROW'
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
$done = $cancel(10, $confirmation($answer));
$pdo->exec('DROP TRIGGER `refuse`');
$t->check("a cancel that did not finish is a 500 with a plain text ({$done[0]} " . json_encode($done[1]) . ')',
    500 === $done[0] && 'The cancel did not finish. Try again.' === ($done[1]['error'] ?? '') && 2 === $state(10));
$rival = efdConnect((string)$pdo->query('SELECT DATABASE()')->fetchColumn());
$rival->beginTransaction();
$rival->exec("UPDATE hosts SET hostDesc = 'held' WHERE hostID = 1");
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$done = $cancel(10, $confirmation($answer));
$rival->rollBack();
$t->check("a database error is a 500 with no SQL in it ({$done[0]} " . json_encode($done[1]) . ')',
    500 === $done[0] && 'The cancel did not finish. Try again.' === ($done[1]['error'] ?? '') && 2 === $state(10));

// The choices of the group form.
$reset();
$task(10, 1, 1);
$task(11, 2, 3);
$answer = $group([]);
$t->check('the group form gets both choices for all busy hosts', 409 === $answer[0]
    && 'task.active_conflict' === ($answer[1]['code'] ?? '')
    && true === ($answer[1]['canExcludeAll'] ?? null) && true === ($answer[1]['canReplaceAll'] ?? null) && [] === $new());
$answer = $group(['conflicts' => 'exclude']);
$t->check("leave them out tasks the free host only ({$answer[0]})", $answer[0] < 300 && [3] === $new() && 1 === $state(10));
$reset();
$task(10, 1, 1);
$task(11, 2, 3);
$answer = $group(['conflicts' => 'replace']);
$t->check("cancel and include replaces the queued task only ({$answer[0]})", $answer[0] < 300 && [1, 3] === $new()
    && 5 === $state(10) && 3 === $state(11));
$reset();
$task(10, 1, 1);
$answer = $group(['conflicts' => 'exclude', 'targetHostIds' => '[1,2]']);
$t->check("a choice for all keeps to the chosen hosts ({$answer[0]})", $answer[0] < 300 && [2] === $new());
$reset();
$task(10, 3, 1);
$answer = $group(['conflicts' => 'replace', 'targetHostIds' => '[1,2]']);
$t->check("and cancels no task of a host that was left out ({$answer[0]})", $answer[0] < 300 && [1, 2] === $new() && 1 === $state(10));
$reset();
$task(11, 2, 3);
$answer = $group([]);
$t->check('no offer to cancel queued tasks when there is none', 409 === $answer[0]
    && true === ($answer[1]['canExcludeAll'] ?? null) && false === ($answer[1]['canReplaceAll'] ?? null));
$answer = $group(['targetHostIds' => '{"a":1}']);
$t->check('a broken choice of hosts is a 400', 400 === $answer[0] && [] === $new());

// A schedule.
$reset();
$later = ['scheduleType' => 'single', 'scheduleSingleTime' => date('Y-m-d H:i:s', time() + 86400)];
$answer = $group($later + ['targetHostIds' => '[1,2]']);
$t->check("a scheduled task refuses a choice of hosts ({$answer[0]})", 400 === $answer[0]
    && false !== strpos($answer[1]['error'] ?? '', 'every host of the group')
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM scheduledTasks')->fetchColumn());
$answer = $group($later);
$t->check("and is made without one ({$answer[0]} " . json_encode($answer[1]) . ')', $answer[0] < 300
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM scheduledTasks')->fetchColumn());

// The host list. Its dialog leaves out the hosts that it shows, so the page
// offers to leave out all busy hosts only when a task is hidden.
$list = static fn (array $hosts, array $more = []) => $send('host', TcpHostPage::class, 'deployMultiPost', 1, $more + [
    'hosts' => $hosts, 'reportTaskConflicts' => '1'
]);
$reset();
$task(10, 1, 1);
$answer = $list([1, 2, 3]);
$t->check('the host list leaves the choice to its dialog when nothing is hidden', 409 === $answer[0]
    && false === ($answer[1]['canExcludeAll'] ?? null) && [1, 2, 3] === ($answer[1]['targetHostIds'] ?? null));
$oldHooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$oldRights = FogTestHarness::getStatic('Authorization', '_permCache');
FogTestHarness::setStatic('Authorization', '_permCache', [1 => [
    'host.view', 'host.task', 'image.view', 'task.view', 'task.task', 'tasktype.1'
]]);
FogTestHarness::setStatic('FOGBase', 'HookManager', new class {
    public function processEvent($event, $arguments = []): void
    {
        if ('OBJECT_SCOPE_CHECK' === $event && 'task' === $arguments['node']) {
            $arguments['allowed'] = false;
        }
    }
    public function hasListeners($event): bool
    {
        return 'OBJECT_SCOPE_CHECK' === $event;
    }
    public function listenerCount($event): int
    {
        return (int)$this->hasListeners($event);
    }
});
$answer = $list([1, 2, 3]);
$t->check("a hidden task gives the host list a way on, with no host or count ({$answer[0]} " . json_encode($answer[1]) . ')',
    409 === $answer[0] && true === ($answer[1]['canExcludeAll'] ?? null) && false === ($answer[1]['canReplaceAll'] ?? null)
    && [] === array_intersect(['conflicts', 'otherConflicts', 'targetHostIds', 'requestedTask'], array_keys($answer[1]))
    && !preg_match('/tcp-|[0-9]/', $answer[1]['error'] ?? '0') && [] === $new());
$answer = $list([1]);
$t->check('but not for one host: nothing would be left', 409 === $answer[0] && false === ($answer[1]['canExcludeAll'] ?? null));
$answer = $list([1, 2, 3], ['conflicts' => 'exclude']);
$t->check("leave them out tasks the free hosts, and tells no number ({$answer[0]} " . json_encode($answer[1]) . ')',
    201 === $answer[0] && [2, 3] === $new() && 1 === $state(10) && !preg_match('/[0-9]/', $answer[1]['msg'] ?? '0'));
$answer = $list([1, 2], ['conflicts' => 'exclude']);
$t->check("with no free host it is a refusal ({$answer[0]})", 400 === $answer[0] && [2, 3] === $new());
// An archived generation: one task for each host, and no skip of its own.
$reset();
$task(10, 1, 1);
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (1, 0, 1, 'archived')");
$archive = ['archiveGeneration' => 'archive:0', 'archiveImageID' => '1'];
$answer = $list([1, 2, 3], $archive);
$t->check("an archived deploy offers it too ({$answer[0]})", 409 === $answer[0] && true === ($answer[1]['canExcludeAll'] ?? null) && [] === $new());
$answer = $list([1, 2, 3], $archive + ['conflicts' => 'exclude']);
$t->check("and leaves them out ({$answer[0]} " . json_encode($answer[1]) . ')', 201 === $answer[0] && [2, 3] === $new() && 1 === $state(10));
FogTestHarness::setStatic('FOGBase', 'HookManager', $oldHooks);
FogTestHarness::setStatic('Authorization', '_permCache', $oldRights);

// Without the option.
$reset();
$task(10, 1, 1);
$answer = $send('group', TcpGroupPage::class, 'deployPost', 1, ['scheduleType' => 'instant', 'image' => '1']);
$t->check('without the option the group page sends its own list', 409 === $answer[0]
    && !isset($answer[1]['code']) && 1 === ($answer[1]['conflicts'][0]['hostID'] ?? null) && [] === $new());
$answer = $host(1);
$t->check("and the host page its own text ({$answer[0]})", $answer[0] >= 400 && !isset($answer[1]['code'])
    && '' !== ($answer[1]['error'] ?? '') && [] === $new());

// A refusal of another kind is not called a conflict.
$reply = json_decode(TaskConflicts::webReply(RouteProblem::message('No', 400)), true);
$t->check('only a conflict gets the conflict title', 'Create Task Fail' === $reply['title'] && 'No' === $reply['error']);

$t->finish();
