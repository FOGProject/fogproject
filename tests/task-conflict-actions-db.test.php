<?php
/**
 * Exercises conflict reporting and confirmed native cancellation through
 * the v2 host, group and task operations with synthetic records (#4015).
 *
 * FOG_TEST_SERIAL: it takes the server-wide multicast port lock and forces a
 * deadlock between two connections.
 */

use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Exception\ServerFault;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\User;
use FOG\Router\ApiVersion;
use FOG\Router\Problem;
use FOG\Router\ReadScope;
use FOG\Router\Route;
use FOG\Router\RouteProblem;
use FOG\Router\RouteRequest;
use FOG\Router\V2Handler;
use FOG\Router\V2Routes;
use FOG\TaskHandling\TaskConflicts;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task conflict actions DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

// A second connection of the deadlock case: it locks task 90, waits for a line
// and then wants the host row that the cancel holds.
if ('deadlock' === ($argv[2] ?? '')) {
    $db = efdConnect($argv[1]);
    $db->beginTransaction();
    // More changed rows than the cancel has, so the cancel is the victim.
    $db->exec("UPDATE globalSettings SET settingValue = CONCAT(settingValue, 'x')");
    $db->exec('UPDATE tasks SET taskForce = 1 WHERE taskID = 90');
    echo "ready\n";
    fgets(STDIN);
    $db->exec("UPDATE hosts SET hostDesc = 'rival' WHERE hostID = 3");
    $db->commit();
    exit(0);
}
$isMeeting = 'meet' === ($argv[2] ?? '');
$rivalDatabase = $argv[1] ?? '';
$db = '' === $rivalDatabase ? efdBoot('taskconflicts') : efdConnect($rivalDatabase);
if ('' !== $rivalDatabase) {
    FogTestHarness::boot('taskconflicts-rival');
    efdBind($db, $rivalDatabase);
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        return [true];
    }
});
FogTestHarness::setStatic('FOGBase', 'ips', ['::1']);
ApiVersion::setV2(true);

$post = static function (string $path, array $body = [], ?string $confirmation = null): array {
    [$route, $id] = V2Routes::match('POST', $path);
    if (null === $route) {
        throw new \RuntimeException('The expected v2 task route is missing.');
    }
    RouteRequest::useBody((object)$body);
    if (null === $confirmation) {
        unset($_SERVER['HTTP_FOG_TASK_CONFIRMATION']);
    } else {
        $_SERVER['HTTP_FOG_TASK_CONFIRMATION'] = $confirmation;
    }
    try {
        return V2Handler::handle(ReadScope::forRoute($route['route'], $route['class']), $route, $id);
    } catch (RouteProblem $problem) {
        return [$problem->getCode(), Problem::build($problem->getCode(), $problem->body())];
    }
};
$start = ['taskTypeId' => 1, 'wol' => false];
$optIn = $start + ['reportTaskConflicts' => true];
// Creates a task as the option does. $meet runs between its check and its
// writes, with the locks held. Returns '' or the failure.
$meetIn = static function (int $hostId, int $type, callable $meet, bool $named = false): string {
    $taskType = Route::getItem('tasktype', $type);
    try {
        TaskConflicts::admit([$hostId], $taskType, false, static function (?callable $guard) use ($hostId, $taskType, $meet, $named): void {
            (new Host($hostId))->createImagePackage($taskType, 'meeting', false, false, false, false, '', '', $named, false, false,
                false, 0, 0, false, NodeAddress::FAMILY_AUTO, 0, 0, false, false, null, static fn (callable $write) => $guard(static function () use ($write, $meet): void {
                    $meet();
                    $write();
                }));
        });
    } catch (\Exception $e) {
        return get_class($e) . ' ' . $e->getMessage();
    }
    return '';
};
if ($isMeeting) {
    echo json_encode($meetIn(3, 1, static function (): void {
        echo "ready\n";
        fgets(STDIN);
    }));
    FogTestHarness::verdict();
}
if ('' !== $rivalDatabase) {
    $db->exec('SET SESSION innodb_lock_wait_timeout = 15');
    echo "ready\n";
    echo json_encode($post('/hosts/3/tasks', $optIn));
    FogTestHarness::verdict();
}

$t = new FogChecks();
foreach ([
    "hosts (hostID, hostName, hostImage) VALUES (1, 'fixture-a', 1), (2, 'fixture-b', 1), (3, 'fixture-c', 1)",
    "hostMAC (hmHostID, hmMAC, hmPrimary) VALUES "
        . "(1, '02:00:00:00:00:01', '1'), (2, '02:00:00:00:00:02', '1'), (3, '02:00:00:00:00:03', '1')",
    "`groups` (groupID, groupName) VALUES (1, 'fixture-group')",
    'groupMembers (gmHostID, gmGroupID) VALUES (1, 1), (2, 1)',
    "taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced) VALUES "
        . "(1, 'Deploy', 'i', 'fog', 'both', '', 'type=down', '', '0'), "
        . "(2, 'Capture', 'i', 'fog', 'host', '', 'type=up', '', '0'), "
        . "(8, 'Multicast', 'i', 'fog', 'both', '', 'type=down mc=yes', '', '0'), "
        . "(30, 'Firmware Update', 'i', 'fog', 'host', '', 'type=fwupdate', '', '0')",
    "taskStates (tsID, tsName) VALUES (1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (5, 'Canceled')",
    "imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')",
    "imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')",
    "images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)"
        . " VALUES (1, 'fixture-image', 'fixture-img', 1, 1, 9, '1')",
    "nfsGroups (ngID, ngName) VALUES (1, 'fixture-storage')",
    "imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, '1')",
    "nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled,"
        . " ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)"
        . " VALUES (1, 'fixture-storage', 1, '1', '1', '::1', '/images', '/images', 'fixture', 'x', 10)",
    "tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID)"
        . " VALUES (10, 'first task', 1, 3, 1, 1)",
] as $insert) {
    $db->exec('INSERT INTO ' . $insert);
}
$state = static fn ($id) => (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = ' . (int)$id)->fetchColumn();
$taskCount = static fn () => (int)$db->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
$sessionCount = static fn () => (int)$db->query('SELECT COUNT(*) FROM multicastSessions')->fetchColumn();

[$status, $problem] = $post('/groups/1/tasks', $optIn);
$t->check('one busy member refuses the entire opt-in group', 409 === $status && 1 === $taskCount());
$t->check('stable problem code and visible running task', 'task.active_conflict' === ($problem['code'] ?? '')
    && 10 === ($problem['conflicts'][0]['existingTask']['id'] ?? null)
    && 3 === ($problem['conflicts'][0]['existingTask']['stateId'] ?? null));
$t->check('the requested type, affected host and exact target set are visible',
    1 === ($problem['requestedTask']['typeId'] ?? null)
    && 'fixture-a' === ($problem['conflicts'][0]['host']['name'] ?? null)
    && [1, 2] === ($problem['targetHostIds'] ?? []));
$t->check('running imaging warning is actionable', true === ($problem['conflicts'][0]['actions']['cancel'] ?? null)
    && false !== strpos($problem['conflicts'][0]['actions']['cancelWarning'] ?? '', 'disk'));
$old = $problem['conflicts'][0]['actions']['cancelConfirmation'] ?? '';

FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.task', 'group.task', 'tasktype.1']]);
[$status, $hidden] = $post('/groups/1/tasks', $optIn);
$t->check('a tasking-only role sees the generic conflict', 409 === $status
    && 'task.active_conflict' === ($hidden['code'] ?? '')
    && !isset($hidden['conflicts']) && !isset($hidden['targetHostIds'])
    && 1 === $taskCount());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.task', 'host.view', 'task.view', 'tasktype.1']]);
[$status, $readOnly] = $post('/hosts/1/tasks', $optIn);
$t->check('view does not grant cancel', 409 === $status
    && false === ($readOnly['conflicts'][0]['actions']['cancel'] ?? null)
    && !isset($readOnly['conflicts'][0]['actions']['cancelConfirmation']));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$db->exec('UPDATE tasks SET taskStateID = 2 WHERE taskID = 10');
[$status, $stale] = $post('/tasks/10/actions/cancel', [], $old);
$t->check('check-in change invalidates confirmation', 409 === $status
    && 'task.confirmation_changed' === ($stale['code'] ?? '') && 2 === $state(10));
$db->exec('UPDATE tasks SET taskStateID = 3, taskStateChangedTime = NOW() WHERE taskID = 10');
[, $current] = $post('/hosts/1/tasks', $optIn);
$confirmed = $current['conflicts'][0]['actions']['cancelConfirmation'] ?? '';
[$status] = $post('/tasks/10/actions/cancel', [], $confirmed);
$t->check('confirmed running deploy follows native cancel without starting a replacement',
    204 === $status && 5 === $state(10) && 1 === $taskCount());
$t->check('native cancellation writes the state log', 1 === (int)$db
    ->query('SELECT COUNT(*) FROM taskLog')->fetchColumn());

$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID) VALUES (11, 'other request', 1, 1, 1, 1)");
[$status, $fresh] = $post('/hosts/1/tasks', $optIn);
$t->check('a competing task is reported on the separate retry', 409 === $status
    && 11 === ($fresh['conflicts'][0]['existingTask']['id'] ?? null));
[$status] = $post('/tasks/11/actions/cancel', [], $confirmed);
$t->check('old confirmation cannot cancel a different task', 409 === $status && 1 === $state(11));
[$status] = $post('/groups/1/tasks', $optIn + ['targetHostIds' => [3]]);
$t->check('a subset cannot include a host outside the group', 400 === $status && 2 === $taskCount());
[$status] = $post('/groups/1/tasks', $optIn + ['targetHostIds' => [2]]);
$t->check('an explicit free subset can be submitted separately', 201 === $status
    && 1 === $state(11) && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 2')->fetchColumn());

$db->exec('DELETE FROM tasks WHERE taskHostID = 2');
[$status] = $post('/groups/1/tasks', $start);
$t->check('without opt-in the existing group exclusion behavior remains', 201 === $status
    && 1 === $state(11) && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 2')->fetchColumn());
$db->exec('DELETE FROM tasks WHERE taskHostID = 2');
[$status] = $post('/groups/1/tasks', ['taskTypeId' => 8, 'wol' => false, 'reportTaskConflicts' => true]);
$t->check('mixed multicast target creates neither sessions nor participants', 409 === $status
    && 0 === $sessionCount() && 2 === $taskCount());

$db->exec("INSERT INTO multicastSessions (msID, msName, msState, msImage, msNFSGroupID, msClients, msSessClients) VALUES (7, 'fixture-session', 3, 1, 1, 2, 2)");
$db->exec('UPDATE tasks SET taskTypeID = 8, taskStateID = 3, taskMulticastSessionID = 7, taskFirmwareFirst = 1 WHERE taskID = 11');
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskMulticastSessionID)"
    . " VALUES (12, 'other member', 2, 3, 8, 1, 7)");
$db->exec('INSERT INTO multicastSessionsAssoc (msID, tID) VALUES (7, 11), (7, 12)');
[, $multicast] = $post('/hosts/1/tasks', $optIn);
$mcActions = $multicast['conflicts'][0]['actions'] ?? [];
$t->check('running multicast includes a participant-specific warning', true === ($mcActions['cancel'] ?? null)
    && false !== strpos($mcActions['cancelWarning'] ?? '', 'multicast')
    && false !== strpos($mcActions['cancelWarning'] ?? '', 'firmware writes'));
$db->exec('UPDATE multicastSessions SET msSessClients = 3 WHERE msID = 7');
[$status] = $post('/tasks/11/actions/cancel', [], $mcActions['cancelConfirmation'] ?? '');
$t->check('changed multicast membership expectations require confirmation again', 409 === $status && 3 === $state(11));
[, $multicast] = $post('/hosts/1/tasks', $optIn);
$mcActions = $multicast['conflicts'][0]['actions'] ?? [];
[$status] = $post('/tasks/11/actions/cancel', [], $mcActions['cancelConfirmation'] ?? '');
$t->check('native multicast cancel removes only the confirmed participant', 204 === $status
    && 5 === $state(11) && 3 === $state(12)
    && 1 === (int)$db->query('SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = 7')->fetchColumn());

$db->beginTransaction();
$db->query('SELECT hostID FROM hosts WHERE hostID = 3 FOR UPDATE')->fetchColumn();
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID)"
    . " VALUES (20, 'winning creation', 3, 1, 1, 1)");
$process = proc_open(
    [PHP_BINARY, __FILE__, (string)$db->query('SELECT DATABASE()')->fetchColumn()],
    [1 => ['pipe', 'w'], 2 => STDERR],
    $pipes
);
if (!is_resource($process)) {
    throw new \RuntimeException('Could not start the competing request.');
}
stream_set_timeout($pipes[1], 15);
$ready = fgets($pipes[1]);
$db->commit();
$response = json_decode((string)stream_get_contents($pipes[1]), true);
fclose($pipes[1]);
$t->check('a competing HTTP operation reads the committed blocker under the admission lock',
    0 === proc_close($process) && "ready\n" === $ready && 409 === ($response[0] ?? null)
    && 20 === ($response[1]['conflicts'][0]['existingTask']['id'] ?? null)
    && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 3')->fetchColumn());

$db->exec('UPDATE tasks SET taskTypeID = 2, taskStateID = 3 WHERE taskID = 20');
[, $capture] = $post('/hosts/3/tasks', $optIn);
$captureActions = $capture['conflicts'][0]['actions'] ?? [];
[$status] = $post('/tasks/20/actions/cancel', [], $captureActions['cancelConfirmation'] ?? '');
$t->check('running capture warns about an incomplete capture and can be canceled natively',
    204 === $status && 5 === $state(20)
    && false !== strpos($captureActions['cancelWarning'] ?? '', 'capture incomplete'));

$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskFirmwareStage)"
    . " VALUES (21, 'deploy that writes firmware first', 3, 3, 1, 1)");
[, $firmware] = $post('/hosts/3/tasks', $optIn);
$firmwareActions = $firmware['conflicts'][0]['actions'] ?? [];
[$status] = $post('/tasks/21/actions/cancel', [], $firmwareActions['cancelConfirmation'] ?? '');
$t->check('running firmware warns about the limits of cancellation and uses the native action',
    204 === $status && 5 === $state(21)
    && false !== strpos($firmwareActions['cancelWarning'] ?? '', 'firmware writes'));

[$status] = $post('/hosts/3/tasks', $optIn);
$t->check('explicit host retry goes through ordinary task creation', 201 === $status
    && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 3 AND taskStateID = 1')->fetchColumn());

[, $foreign] = $post('/hosts/3/tasks', $optIn);
$foreignId = $foreign['conflicts'][0]['existingTask']['id'] ?? 0;
$foreignConfirmation = $foreign['conflicts'][0]['actions']['cancelConfirmation'] ?? '';
$db->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'site-role-fixture', 'x')");
$db->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'fixture-site-a'), (11, 'fixture-site-b')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 2)');
$db->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (10, 1), (10, 2), (11, 3)');
SiteScope::forgetCaches();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['host.task', 'host.view', 'task.task', 'task.view', 'tasktype.1']]);
[$status] = $post('/tasks/' . $foreignId . '/actions/cancel', [], $foreignConfirmation);
$t->check('confirmation grants no authority outside the caller’s site',
    404 === $status && 1 === $state($foreignId));

FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$db->exec('UPDATE tasks SET taskForce = 1 WHERE taskID = ' . (int)$foreignId);
[$status, $forced] = $post('/tasks/' . $foreignId . '/actions/cancel', [], $foreignConfirmation);
$t->check('forcing a queued task invalidates its cancellation confirmation',
    409 === $status && 'task.confirmation_changed' === ($forced['code'] ?? '') && 1 === $state($foreignId));

// Restore the queued fixture so the boot case can fail independently.
$db->exec('UPDATE tasks SET taskStateID = 1 WHERE taskID = ' . (int)$foreignId);
[, $queued] = $post('/hosts/3/tasks', $optIn);
$beforeBoot = $queued['conflicts'][0]['actions']['cancelConfirmation'] ?? '';
$db->exec('UPDATE tasks SET taskBootTime = UNIX_TIMESTAMP() WHERE taskID = ' . (int)$foreignId);
[, $booted] = $post('/hosts/3/tasks', $optIn);
$t->check('a recorded boot before check-in gets the imaging warning',
    1 === ($booted['conflicts'][0]['existingTask']['stateId'] ?? null)
    && false !== strpos($booted['conflicts'][0]['actions']['cancelWarning'] ?? '', 'disk'));
[$status, $staleBoot] = $post('/tasks/' . $foreignId . '/actions/cancel', [], $beforeBoot);
$t->check('boot handoff invalidates the queued confirmation before check-in',
    409 === $status && 'task.confirmation_changed' === ($staleBoot['code'] ?? '') && 1 === $state($foreignId));

// What the native create does today, for a host and for a group.
$db->exec('DELETE FROM tasks');
$db->exec('DELETE FROM siteHostMembers');
$db->exec('DELETE FROM siteUserMembers');
$db->exec('DELETE FROM sites');
SiteScope::forgetCaches();
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttKernelArgs, ttIsAdvanced) VALUES "
    . "(10, 'Inventory', 'i', 'fog', 'both', 'mode=autoreg', '1'), (12, 'All Snapins', 'i', 'fog', 'both', '', '0')");
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_taskTypes', null);
$db->exec("INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES (1, 'fixture', 'fixture.sh', '1')");
$db->exec('INSERT INTO snapinAssoc (saHostID, saSnapinID) VALUES (1, 1), (2, 1), (3, 1)');
$task = static function (int $id, int $host, int $type, int $state = 1) use ($db): void {
    $db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID)"
        . " VALUES ($id, 'native rule', $host, $state, $type, 1)");
};
$of = static fn (int $type) => ['taskTypeId' => $type, 'wol' => false, 'reportTaskConflicts' => true];
// Keep generated task IDs apart from the explicit IDs used for the conflicts below.
$db->exec('ALTER TABLE tasks AUTO_INCREMENT = 1000');
$task(30, 1, 1, 3);
[$status, $answer] = $post('/hosts/1/tasks', $of(12));
$t->check("a snapin task joins a host that is being imaged ($status) " . json_encode($answer), $status < 300 && 3 === $state(30)
    && 1 === (int)$db->query('SELECT COUNT(*) FROM snapinJobs WHERE sjHostID = 1')->fetchColumn());
$t->check(
    'the new snapin job waits in its own task, separate from the live deploy',
    1 === (int)$db->query(
        'SELECT COUNT(*) FROM snapinJobs JOIN tasks ON taskID = sjTaskID AND taskHostID = sjHostID'
        . ' WHERE sjHostID = 1 AND taskTypeID = 12 AND taskStateID = 1'
    )->fetchColumn()
);
$task(31, 2, 10, 3);
[$status] = $post('/groups/1/tasks', $of(10));
$t->check("an inventory task of a group runs beside other tasks ($status)", 201 === $status && 3 === $state(31) && 3 === $state(30));
$db->exec('DELETE FROM tasks');
$task(32, 2, 10);
[$status, $answer] = $post('/groups/1/tasks', $of(1));
$t->check("a deploy of a group is refused over a task that the group would skip ($status)", 409 === $status
    && 32 === ($answer['conflicts'][0]['existingTask']['id'] ?? null) && 1 === $taskCount());
[$status] = $post('/hosts/2/tasks', $of(1));
$t->check("a deploy of one host takes the place of that task, as today ($status)", 201 === $status && 5 === $state(32));
$db->exec('DELETE FROM tasks');
$task(35, 2, 10, 3);
[$status, $answer] = $post('/hosts/2/tasks', $of(1));
$t->check("but not the place of a task that runs in FOS, and the answer names it ($status) " . json_encode($answer), 409 === $status
    && 35 === ($answer['conflicts'][0]['existingTask']['id'] ?? null) && 3 === $state(35) && 1 === $taskCount());
$db->exec('DELETE FROM tasks');
$task(36, 2, 12, 3);
[$status] = $post('/hosts/2/tasks', $of(1));
$t->check("deploy may queue beside a running snapin without canceling it ($status)", 201 === $status && 3 === $state(36));
$db->exec('DELETE FROM tasks');
$task(33, 2, 12);
[$status] = $post('/hosts/2/tasks', $of(1));
$t->check("a deploy cancels a queued snapin task of its host, as today ($status)", 201 === $status && 5 === $state(33));
$db->exec('DELETE FROM tasks');
$task(34, 2, 12);
[$status] = $post('/groups/1/tasks', $of(1));
$t->check("and so does a deploy of a group ($status)", 201 === $status && 5 === $state(34));

// Two hosts that never had a task: neither create waits for the other.
$db->exec('DELETE FROM tasks');
$rival = proc_open(
    [PHP_BINARY, __FILE__, (string)$db->query('SELECT DATABASE()')->fetchColumn(), 'meet'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
    $pipes
);
$ready = fgets($pipes[1]);
$mine = $meetIn(1, 1, static function () use ($pipes): void {
    fwrite($pipes[0], "go\n");
    usleep(500000);
});
$theirs = json_decode((string)stream_get_contents($pipes[1]), true);
proc_close($rival);
$t->check("two creates for two free hosts do not deadlock: $mine / $theirs", "ready\n" === $ready && '' === $mine && '' === $theirs
    && 2 === $taskCount());

// No probe, no plugin, no boot file and no wake-up while the locks are held.
$lockView = efdConnect((string)$db->query('SELECT DATABASE()')->fetchColumn());
// The lock is one for the whole server, and another test can hold it.
$ownId = (string)$db->query('SELECT CONNECTION_ID()')->fetchColumn();
$locks = static function () use ($lockView, $ownId): string {
    return (FogTestHarness::getStatic(PDODB::class, '_txOpen') ? 'rows ' : '')
        . ($ownId === (string)$lockView->query("SELECT IS_USED_LOCK('fog_mc_port')")->fetchColumn() ? 'port' : '');
};
$calls = new \ArrayObject();
// A node that is not this server, so that FOG asks whether it answers.
FogTestHarness::setStatic('FOGBase', 'ips', ['192.0.2.9']);
$oldRequests = FogTestHarness::getStatic('FOGBase', 'FOGURLRequests');
$oldHooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class ($calls, $locks) {
    private $_calls;
    private $_locks;
    public function __construct($calls, $locks)
    {
        $this->_calls = $calls;
        $this->_locks = $locks;
    }
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        $this->_calls[] = ['probe', ($this->_locks)()];
        return [true];
    }
    public function process(...$args): array
    {
        $this->_calls[] = ['wake', ($this->_locks)()];
        return [];
    }
});
FogTestHarness::setStatic('FOGBase', 'HookManager', new class ($calls, $locks) {
    private $_calls;
    private $_locks;
    public function __construct($calls, $locks)
    {
        $this->_calls = $calls;
        $this->_locks = $locks;
    }
    public function processEvent($event, $arguments = []): void
    {
        if (in_array($event, ['HOST_NEW_SETTINGS', 'MASTER_STORAGE_NODE', 'OPTIMAL_STORAGE_NODE'], true)) {
            $this->_calls[] = ['plugin', ($this->_locks)()];
        }
    }
    public function hasListeners($event): bool
    {
        return 'HOST_NEW_SETTINGS' === $event;
    }
    public function listenerCount($event): int
    {
        return (int)$this->hasListeners($event);
    }
});
// The boot files go over SSH. There is no answer, as for a server that is down.
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class ($calls, $locks) {
    public $username;
    public $password;
    public $host;
    private $_calls;
    private $_locks;
    public function __construct($calls, $locks)
    {
        $this->_calls = $calls;
        $this->_locks = $locks;
    }
    public function connect(): bool
    {
        $this->_calls[] = ['ssh', ($this->_locks)()];
        return false;
    }
    public function failureText($text): string
    {
        return $text;
    }
});
foreach ([['/hosts/1/tasks', 1], ['/hosts/1/tasks', 8], ['/groups/1/tasks', 1], ['/groups/1/tasks', 8]] as [$path, $type]) {
    $db->exec('DELETE FROM tasks');
    $db->exec('DELETE FROM multicastSessions');
    $db->exec('DELETE FROM multicastSessionsAssoc');
    // The create cancels it and removes its boot file.
    $task(60, 1, 12);
    $calls->exchangeArray([]);
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    [$status] = $post($path, ['wol' => true] + $of($type));
    /** @var list<array{string, string}> $made */
    $made = $calls->getArrayCopy();
    $seen = array_unique(array_column($made, 0));
    $held = array_filter(array_column($made, 1));
    $t->check("$path type $type: created ($status), and probes, plugins, boot files and the wake-up ran: " . implode(' ', $seen),
        201 === $status && 5 === $state(60) && !array_diff(['probe', 'plugin', 'ssh', 'wake'], $seen));
    $t->check("$path type $type: none of them under a lock: " . implode(', ', $held), [] === $held);
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $oldRequests);
FogTestHarness::setStatic('FOGBase', 'HookManager', $oldHooks);

// What the locks were waited for can have changed the multicast.
$mcast = static function (bool $named, callable $meet) use ($db, $meetIn): string {
    $db->exec('DELETE FROM tasks');
    $db->exec('DELETE FROM multicastSessionsAssoc');
    $db->exec('DELETE FROM multicastSessions');
    $db->exec("INSERT INTO multicastSessions (msID, msName, msState, msImage, msNFSGroupID, msClients, msSessClients, msSenderPID)"
        . " VALUES (70, 'meeting', 1, 1, 1, 0, 0, 0)");
    return $meetIn(1, 8, $meet, $named);
};
$started = static function () use ($db): void {
    $db->exec("UPDATE multicastSessions SET msSenderPID = 5, msTransferStart = NOW() WHERE msID = 70");
};
$t->check('a host joins the open session of that name', '' === ($why = $mcast(true, static function (): void {
})) && 1 === $sessionCount() && 1 === (int)$db->query('SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = 70')->fetchColumn());
$why = $mcast(true, $started);
$t->check("but not when it started meanwhile: $why", false !== strpos($why, 'already started') && 0 === $taskCount());
$why = $mcast(false, $started);
$t->check("a host that named no session gets a new one then: $why", '' === $why && 2 === $sessionCount()
    && 0 === (int)$db->query('SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = 70')->fetchColumn());
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_MULTICAST_MAX_SESSIONS', '64')"
    . " ON DUPLICATE KEY UPDATE settingValue = '64'");
FOGBase::setSetting('FOG_MULTICAST_MAX_SESSIONS', '1');
$why = $mcast(false, $started);
$t->check("and none when the last place went meanwhile: $why", false !== strpos($why, 'only configured to run 1') && 0 === $taskCount()
    && 1 === $sessionCount());
FOGBase::setSetting('FOG_MULTICAST_MAX_SESSIONS', '64');

// The two ways to answer a conflict do not go together.
$task(61, 2, 1);
[$status, $answer] = $post('/groups/1/tasks', $of(1) + ['conflicts' => 'exclude']);
$t->check("conflicts beside reportTaskConflicts is a 400 that says so ($status) " . json_encode($answer), 400 === $status
    && false !== strpos((string)json_encode($answer), 'not both'));

// A target that was resolved early answers its own question only.
$other = new Host(2);
$early = ['group' => 'early', 'node' => 'early', 'limit' => [null, null]];
$deployType = Route::getItem('tasktype', 1);
$key = new \ReflectionMethod(Host::class, '_targetKey');
$key->setAccessible(true);
$targets = new \ReflectionProperty(Host::class, '_storageTargets');
$targets->setAccessible(true);
$targets->setValue($other, [$key->invoke(null, new Image(1), $deployType, false, 3, false) => $early]);
$t->check('the early target answers for its generation', $early === $other->resolveStorageTarget(new Image(1), $deployType, false, 3));
$t->check('and not for the Current image', $early !== $other->resolveStorageTarget(new Image(1), $deployType));

// Blockers of another site beside one the caller sees.
$db->exec('DELETE FROM tasks');
$db->exec('DELETE FROM groupMembers');
$db->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (1, 1), (2, 1), (3, 1)');
$task(40, 1, 1);
$task(41, 2, 1);
[, $all] = $post('/groups/1/tasks', $of(1));
$t->check('no word of other tasks when the caller sees them all', 2 === count($all['conflicts'] ?? [])
    && !array_key_exists('otherConflicts', $all));
// A plugin refuses one task. A user with every permission passes it.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => [
    'host.view', 'host.task', 'group.view', 'group.task', 'task.view', 'task.task', 'tasktype.1'
]]);
FogTestHarness::setStatic('FOGBase', 'HookManager', new class {
    public function processEvent($event, $arguments = []): void
    {
        if ('OBJECT_SCOPE_CHECK' === $event && 'task' === $arguments['node'] && 41 === (int)$arguments['id']) {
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
[$status, $part] = $post('/groups/1/tasks', $of(1));
$t->check('a hidden task beside a visible one is said, with no count, ID or name', 409 === $status
    && true === ($part['otherConflicts'] ?? null) && [40] === array_map(
        static fn ($row) => $row['existingTask']['id'],
        $part['conflicts'] ?? []
    ) && !preg_match('/"id":41\b|fixture-b/', (string)json_encode($part)));
FogTestHarness::setStatic('FOGBase', 'HookManager', $oldHooks);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// The confirmed cancel after a deadlock.
$db->exec('DELETE FROM tasks');
$task(90, 1, 1);
$task(91, 3, 1);
$confirm = static function () use ($post, $of): string {
    return (string)($post('/hosts/3/tasks', $of(1))[1]['conflicts'][0]['actions']['cancelConfirmation'] ?? '');
};
$deadlock = static function (): \PDOException {
    $e = new \PDOException('SQLSTATE[40001]: Deadlock found');
    $e->errorInfo = ['40001', 1213, 'Deadlock found'];
    return $e;
};
$runs = 0;
TaskConflicts::cancel(91, $confirm(), static function () use (&$runs, $deadlock): void {
    if (++$runs < 3) {
        throw $deadlock();
    }
});
$t->check("a deadlock starts the cancel again ($runs runs)", 3 === $runs);
$answer = [0, null];
try {
    TaskConflicts::cancel(91, $confirm(), static function () use ($deadlock): void {
        throw $deadlock();
    });
} catch (RouteProblem $e) {
    $answer = [$e->getCode(), ((array)$e->payload())['code'] ?? null];
}
$t->check('a cancel that loses each time asks for the confirmation again', [409, 'task.confirmation_changed'] === $answer);

// A real one, where the native cancel only says that it failed.
for ($i = 0; $i < 50; $i++) {
    $db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FIXTURE_$i', 'x')");
}
$rival = proc_open(
    [PHP_BINARY, __FILE__, (string)$db->query('SELECT DATABASE()')->fetchColumn(), 'deadlock'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
    $pipes
);
$ready = fgets($pipes[1]);
$runs = 0;
$why = '';
try {
    TaskConflicts::cancel(91, $confirm(), static function () use (&$runs, $pipes): void {
        if (1 === ++$runs) {
            fwrite($pipes[0], "go\n");
            usleep(500000);
        }
        try {
            FogTestHarness::getStatic('FOGBase', 'DB')->query('UPDATE tasks SET taskForce = 0 WHERE taskID = 90');
        } catch (\Exception $e) {
            throw new ServerFault('The cancel did not finish.');
        }
    });
} catch (\Exception $e) {
    $why = get_class($e) . ' ' . $e->getMessage();
}
$t->check("a deadlock that the native cancel hides starts it again too ($runs runs) $why",
    "ready\n" === $ready && 2 === $runs && '' === $why && 0 === proc_close($rival));

$t->finish();
