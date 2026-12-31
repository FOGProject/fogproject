<?php
/**
 * Waiting Room admission, presence, and atomic deployment handoff.
 *
 * PHP version 7.4+
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP Waiting Room: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/named-schema-db.php';

use FOG\Items\Host;
use FOG\Base\FOGBase;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\Schema;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\TaskHandling\WaitingRoom;

$pdo = efdBoot('waitingroom');
$t = new FogChecks();
$step = array_column(Schema::namedSteps(), null, 'id')['gh4635-waiting-room'];
$run = $step['run']->bindTo(null, Schema::class);
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
for ($pass = 0; $pass < 2; $pass++) {
    $statements = $run();
    foreach ($statements as $statement) {
        $t->check('migration step applies: ' . $sink->first(), $execute($statement, $step['id'], $statements));
    }
}

$pdo->exec("UPDATE globalSettings SET settingValue='1' WHERE settingKey='FOG_WAITING_ROOM_ENABLED'");
FOGBase::clearSettingsCache('FOG_WAITING_ROOM_ENABLED');
$pdo->exec("INSERT INTO taskTypes (ttID,ttName,ttIcon,ttKernelArgs) VALUES (1,'Deploy','x','type=down')");
$pdo->exec("INSERT INTO users (uId,uName,uPass) VALUES (2,'deployment-user','x')");
FogTestHarness::setStatic(Authorization::class, '_permCache', [1 => ['*'], 2 => ['host.task', 'tasktype.1']]);
$pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES (10,'wait-a'),(11,'wait-b'),(12,'wait-c')");
$uuid = '6b3bed29-5af5-4afe-a57c-664f6bf741dc';
$ids = ['sysuuid' => $uuid, 'sysserial' => 'sample-serial'];
$pdo->exec("INSERT INTO inventory (iHostID,iSystemUUID,iSysserial,iSysman,iSysproduct) "
    . "VALUES (10,'$uuid','sample-serial','test','virtual'),"
    . "(11,'a7f64a50-f148-4428-9d30-9db252b6a671','other-serial','test','virtual')");
$mac = '02:46:35:00:00:01';
$address = '192.0.2.10';
$refused = static function (callable $work): bool {
    try {
        $work();
        return false;
    } catch (\RuntimeException $error) {
        return true;
    }
};

$room = WaitingRoom::open(0, 120, true, 1);
$t->check('default room has two hours and sign-in',
    (int)WaitingRoom::room($room)['signIn'] === 1 && (int)WaitingRoom::room($room)['endsAt'] >= time() + 7195);
$t->check('deployment user cannot disable sign-in', $refused(static function () {
    WaitingRoom::open(0, 120, false, 2);
}));
$audit = $pdo->query("SELECT alText FROM auditLog WHERE alType='waitingroom.open'")->fetchColumn();
$t->check('opening is recorded in native audit', strpos((string)$audit, 'User 1 opened Waiting Room') !== false
    && strpos((string)$audit, 'site 0 until') !== false && strpos((string)$audit, 'Sign-in required') !== false);
$t->check('a duplicate room cannot open', $refused(static function () {
    WaitingRoom::open(0, 120, true, 1);
}));
$t->check('a signed-in room refuses an anonymous host', $refused(static function () use ($ids, $mac, $address) {
    WaitingRoom::join(new Host(10), $ids, $mac, $address, null);
}));
$signed = WaitingRoom::join(new Host(10), $ids, $mac, $address, 1);
$t->check('signed host joined', isset($signed['token']) && strlen($signed['token']) === 64);
$t->check('token stored as hash', hash('sha256', $signed['token']) === $pdo->query('SELECT tokenHash FROM waitingRoomSessions')->fetchColumn());
$t->check('first heartbeat succeeds', strpos(WaitingRoom::poll($signed['token'], $mac, 1), 'wait 15 ') === 0);
$t->check('replay fails', WaitingRoom::poll($signed['token'], $mac, 1) === 'invalid');
$t->check('wrong MAC fails', WaitingRoom::poll($signed['token'], '02:46:35:00:00:02', 2) === 'invalid');
WaitingRoom::close($room, 1);
$t->check('early close ends polling', WaitingRoom::poll($signed['token'], $mac, 2) === 'closed');
$anonymousRoom = WaitingRoom::open(0, 120, false, 1);
$t->check('inventory mismatch refuses anonymous admission', $refused(static function () use ($ids, $mac, $address) {
    WaitingRoom::join(new Host(11), $ids, $mac, $address, null);
}));
$t->check('missing inventory refuses anonymous admission', $refused(static function () use ($ids, $mac, $address) {
    WaitingRoom::join(new Host(12), $ids, $mac, $address, null);
}));
$anonymous = WaitingRoom::join(new Host(10), $ids, $mac, $address, null);
$t->check('anonymous host with matching inventory joins', isset($anonymous['token']));
$t->check('no task is created at admission', (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0);
$t->check('cannot select before first FOS contact', !WaitingRoom::selectable(WaitingRoom::sessions($anonymousRoom)[0], time()));
$t->check('anonymous heartbeat succeeds', strpos(WaitingRoom::poll($anonymous['token'], $mac, 1), 'wait ') === 0);
$presence = WaitingRoom::sessions($anonymousRoom)[0];
$t->check('third missed interval ends selection', (int)$presence['staleAt'] - (int)$presence['lastSeen'] === 45
    && !WaitingRoom::selectable($presence, (int)$presence['lastSeen'] + 45));

$t->check('failed queue rolls back the native task', $refused(static function () use ($anonymousRoom, $pdo) {
    WaitingRoom::assign($anonymousRoom, [10], TaskType::DEPLOY, 1, static function () use ($pdo): void {
        $pdo->exec("INSERT INTO tasks (taskHostID,taskTypeID,taskStateID,taskName) VALUES (10,1,1,'test')");
        throw new \RuntimeException('simulated queue failure');
    });
}));
$t->check('rollback was atomic', (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0);
WaitingRoom::assign($anonymousRoom, [10], TaskType::DEPLOY, 1, static function () use ($pdo): void {
    $pdo->exec("INSERT INTO tasks (taskHostID,taskTypeID,taskStateID,taskName) VALUES (10,1,1,'test')");
});
$task = new Task((int)$pdo->query('SELECT taskID FROM tasks')->fetchColumn());
$t->check('task has the native handoff identity', $task->get('waitingUuid') === $uuid);
$t->check('only committed queue tells FOS to reboot', WaitingRoom::poll($anonymous['token'], $mac, 2) === 'reboot');
$t->check('matching hardware can start', WaitingRoom::taskRefusal($task, $ids) === '');
$t->check('missing hardware fails closed', WaitingRoom::taskRefusal($task, []) !== '');
$t->check('matching UUID with conflicting serial fails', WaitingRoom::taskRefusal($task, ['sysserial' => 'other'] + $ids) !== '');
$report = str_repeat('a', 64);
$t->check('a bound task rejects a report before server admission', WaitingRoom::reportRefusal($task, $report) !== '');
$task->set('reportTokenHash', hash('sha256', $report));
$t->check('a bound task accepts only its issued report token', WaitingRoom::reportRefusal($task, $report) === ''
    && WaitingRoom::reportRefusal($task, '') !== ''
    && WaitingRoom::reportRefusal($task, str_repeat('b', 64)) !== '');
$t->check('competing claim is refused', $refused(static function () use ($ids, $mac, $address) {
    WaitingRoom::join(new Host(10), $ids, $mac, $address, null);
}));
$t->check('conflict recorded without replacing the session',
    (int)WaitingRoom::sessions($anonymousRoom)[0]['conflicted'] === 1
    && WaitingRoom::poll($anonymous['token'], $mac, 3) === 'reboot');
$pdo->exec("UPDATE waitingRooms SET endsAt=1 WHERE id=$anonymousRoom");
WaitingRoom::prune();
$t->check('expiry leaves the task queued', (int)$pdo->query('SELECT taskStateID FROM tasks')->fetchColumn() === 1);
$t->check('expiry prunes expired presence', count(WaitingRoom::sessions($anonymousRoom)) === 0);

$loadRoom = WaitingRoom::open(0, 120, true, 2);
$clients = [];
for ($i = 1; $i <= 100; $i++) {
    $host = 100 + $i;
    $pdo->exec("INSERT INTO hosts (hostID,hostName) VALUES ($host,'synthetic-$host')");
    $clientMac = sprintf('02:46:35:00:01:%02x', $i);
    $clients[$clientMac] = WaitingRoom::join(new Host($host), $ids, $clientMac, $address, 1)['token'];
}
foreach ([15, 30] as $round => $interval) {
    $pdo->exec("UPDATE globalSettings SET settingValue='$interval' WHERE settingKey='FOG_WAITING_ROOM_INTERVAL'");
    FOGBase::clearSettingsCache('FOG_WAITING_ROOM_INTERVAL');
    $start = hrtime(true);
    $successes = 0;
    for ($sequence = 3 * $round + 1; $sequence <= 3 * $round + 3; $sequence++) {
        foreach ($clients as $clientMac => $token) {
            $successes += strpos(WaitingRoom::poll($token, $clientMac, $sequence), "wait $interval ") === 0 ? 1 : 0;
        }
    }
    $milliseconds = (hrtime(true) - $start) / 1000000;
    $t->check("100 synthetic clients sustain three polling rounds at {$interval}s", $successes === 300);
    printf("Synthetic load at %ds: %d heartbeat calls in %.1f ms within one local PHP process\n",
        $interval, $successes, $milliseconds);
}
$pdo->exec("UPDATE waitingRoomJoinRate SET attempts=120 WHERE roomID=$loadRoom AND sourceAddress='$address'");
$t->check('source limit refuses further admission', $refused(static function () use ($ids, $mac, $address) {
    WaitingRoom::join(new Host(11), $ids, $mac, $address, 1);
}));
$pdo->exec("UPDATE waitingRoomJoinRate SET attempts=300 WHERE roomID=$loadRoom AND sourceAddress=''");
$t->check('room limit refuses admission from another address', $refused(static function () use ($ids, $mac) {
    WaitingRoom::join(new Host(11), $ids, $mac, '192.0.2.11', 1);
}));
WaitingRoom::close($loadRoom, 2);

$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(11,'Site B')");
FogTestHarness::setStatic(SiteScope::class, '_sitesInUse', null);
FogTestHarness::setStatic(SiteScope::class, '_userSites', [2 => [10]]);
$t->check('deployment user can open in its own Site', WaitingRoom::open(10, 120, true, 2) > 0);
$t->check('deployment user cannot open in a foreign Site', $refused(static function () {
    WaitingRoom::open(11, 120, true, 2);
}));
$t->finish();
