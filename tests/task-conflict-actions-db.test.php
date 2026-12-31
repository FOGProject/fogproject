<?php
/**
 * Exercises conflict reporting and confirmed native cancellation through
 * the v2 host, group and task operations with synthetic records (#4015).
 */

use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Router\ApiVersion;
use FOG\Router\Problem;
use FOG\Router\ReadScope;
use FOG\Router\RouteProblem;
use FOG\Router\RouteRequest;
use FOG\Router\V2Handler;
use FOG\Router\V2Routes;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task conflict actions DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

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
    . " VALUES (21, 'firmware fixture', 3, 3, 30, 1)");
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

$t->finish();
