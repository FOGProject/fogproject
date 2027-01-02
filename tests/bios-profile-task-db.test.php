<?php

declare(strict_types=1);

use FOG\Items\Host;
use FOG\Base\FOGBase;
use FOG\Boot\IpxeBootMenu;
use FOG\Items\MACAddress;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\User;
use FOG\Net\FosSecretsEndpoint;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\Router\RouteBiosProfiles;
use FOG\Router\ApiVersion;
use FOG\Router\ReadScope;
use FOG\Router\RouteRequest;
use FOG\Router\V2Handler;
use FOG\Router\V2Routes;
use FOG\Util\BiosProfileCatalog;
use FOG\Util\BiosProfileTask;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP BIOS profile tasks: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/edit-field-db.php';
if (PHP_SAPI === 'cli-server') {
    $database = (string)getenv('FOG_A1_FIXTURE_DB');
    FogTestHarness::boot('bios-profile-runtime');
    efdBind(efdConnect($database), $database);
    $GLOBALS['DB'] = FogTestHarness::getStatic(FOGBase::class, 'DB');
    $GLOBALS['HookManager'] = FogTestHarness::getStatic(FOGBase::class, 'HookManager');
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', '127.0.0.1');
    $path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $files = ['bios-profile.php', 'hostinfo.php', 'Pre_Stage1.php', 'Post_Stage3.php'];
    $file = basename($path);
    if ($path !== '/service/' . $file || !in_array($file, $files, true)) {
        http_response_code(404);
        exit;
    }
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/' . $file);
    eval('?>' . str_replace("require '../commons/base.inc.php';", '', $source));
    exit;
}
$pdo = efdBoot('biosprofilestask');
$checks = new FogChecks();
$step = require __DIR__ . '/../packages/web/commons/schema-named/gh4069-bios-profile-revisions.php';
foreach ($step['run']() as $statement) {
    if (is_string($statement)) {
        $pdo->exec($statement);
    } else {
        $statement();
    }
}
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1,'Fixture model'),(2,'Other model')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`) VALUES (1,'fixture-one',1),(2,'fixture-two',1)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1,'02:00:00:00:00:01',1),(2,'02:00:00:00:00:02',1)");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2,'fixture-reader','x')");

$status = static function (callable $work): int {
    try {
        $work();
        return 200;
    } catch (\Exception $exception) {
        return (int)$exception->getCode();
    }
};
$target = [
    'vendor' => 'Fixture', 'model' => 'Fixture model', 'variant' => 'A',
    'firmware' => 'V1', 'provider' => 'thinklmi',
];
$read = static function (string $current) use ($target): array {
    return ['schema' => 1, 'settings' => [[
        'provider' => 'thinklmi',
        'id' => 'Beep',
        'type' => 'enumeration',
        'choices' => ['Enable', 'Disable'],
        'current' => $current,
    ]]] + $target;
};
$desired = ['Beep' => ['mode' => 'required', 'value' => 'Enable']];
$r1 = BiosProfileCatalog::save(1, 'Quiet', 0, true, $target, $desired, $read('Enable'));
$queue = static function (string $class, int $id, ?int $revision = null): array {
    [$route] = V2Routes::match('POST', '/' . $class . 's/' . $id . '/tasks');
    ApiVersion::setV2(true);
    $body = (object)['taskTypeId' => 33, 'wol' => false];
    if ($revision !== null) {
        $body->biosProfileRevisionId = $revision;
    }
    $previousBody = FogTestHarness::getStatic(RouteRequest::class, '_body');
    RouteRequest::useBody($body);
    try {
        return V2Handler::handle(ReadScope::forRoute('task', $class), $route, $id)[1]['tasks'];
    } finally {
        FogTestHarness::setStatic(RouteRequest::class, '_body', $previousBody);
        ApiVersion::setV2(false);
    }
};
$address = '192.0.2.2';
$start = static function (int $id) use ($address): string {
    $task = new Task($id);
    TaskBootArm::arm($id, $address, true, 'fixture-one');
    $task->saveLive(['stateID' => TaskState::getProgressState()]);
    return ReportToken::forTask(new Task($id), true);
};
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['host.view', 'hardwaremodel.view']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$checks->check('view cannot queue this native task', 403 === $status(static function () use ($queue) {
    $queue('host', 1);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$task = $queue('host', 1)[0]['id'];
$host = new Host(1);
$bootMenu = new class extends IpxeBootMenu {
    public $args = [];

    public function __construct()
    {
        $this->_kernel = '';
        $this->_storage = '';
    }

    protected function _printTasking($kernelArgsArray, array $messages = [])
    {
        $this->args = $kernelArgsArray;
    }
};
$previousHost = FogTestHarness::getStatic(FOGBase::class, 'Host');
$previousAddress = FogTestHarness::getStatic(FOGBase::class, 'remoteaddr');
try {
    FogTestHarness::setStatic(FOGBase::class, 'Host', $host->set('mac', new MACAddress('02:00:00:00:00:01')));
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', $address);
    $bootMenu->getTasking();
    $checks->check('the PXE menu offers and arms A1 without choosing a storage node',
        strpos(\FOG\Boot\BootMenuBase::flattenKernelArgs($bootMenu->args), 'mode=biosprofile') !== false
        && (new Task($task))->get('bootIP') === $address && (int)(new Task($task))->get('storagenodeID') === 0);
} finally {
    FogTestHarness::setStatic(FOGBase::class, 'Host', $previousHost);
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', $previousAddress);
}
$token = $start($task);
$allowedSources = FOGBase::getSetting('FOG_HOSTKEY_ALLOWED_SOURCES');
FOGBase::setSetting('FOG_HOSTKEY_ALLOWED_SOURCES', '192.0.2.0/24');
try {
    $secretReads = 0;
    $legacy = FosSecretsEndpoint::handle(
        ['mac' => '02:00:00:00:00:01', 'reporttoken' => $token, 'remote' => $address],
        [
            'resolve' => static function ($mac) {
                return [new Host(1), [$mac]];
            },
            'secrets' => static function () use (&$secretReads): array {
                ++$secretReads;
                return ['TEST_SECRET' => 'fixture'];
            },
        ]
    );
    $checks->check('a current BIOS profile token cannot release post-init secrets', $legacy['body'] === ''
        && $legacy['why'] === 'release: read-only BIOS profile task' && $secretReads === 0);
} finally {
    FOGBase::setSetting('FOG_HOSTKEY_ALLOWED_SOURCES', $allowedSources);
}
$first = BiosProfileTask::exchange($host, $task, $token, $address, null, null);
$r2 = BiosProfileCatalog::save(
    1,
    'Quiet',
    $r1,
    true,
    $target,
    ['Beep' => ['mode' => 'optional', 'value' => 'Disable']],
    $read('Enable'),
    BiosProfileCatalog::profileOfRevision($r1)
);
$checks->check('start resolves its immutable queued revision', $first['revision'] === $r1 && $r2 !== $r1);
$json = (string)json_encode(['firmware' => 'V2'] + $read('Disable'));
$checks->check('wrong host is refused', 403 === $status(static function () use ($task, $token, $address, $r1, $json) {
    BiosProfileTask::exchange(new Host(2), $task, $token, $address, $r1, $json);
}));
$checks->check('the later revision cannot substitute for the pinned one', 409 === $status(static function () use ($host, $task, $token, $address, $r2, $json) {
    BiosProfileTask::exchange($host, $task, $token, $address, $r2, $json);
}));
TaskBootArm::arm($task, $address, true, 'fixture-one');
$checks->check('a new PXE boot revokes the previous report token before hostinfo', 403 === $status(static function () use ($host, $task, $token, $address, $r1, $json) {
    BiosProfileTask::exchange($host, $task, $token, $address, $r1, $json);
}));
$replacement = ReportToken::forTask(new Task($task), true);
$checks->check('a renewed native token ends the old attempt', 403 === $status(static function () use ($host, $task, $token, $address, $r1, $json) {
    BiosProfileTask::exchange($host, $task, $token, $address, $r1, $json);
}));
$checks->check('the new token needs its own start', 409 === $status(static function () use ($host, $task, $replacement, $address, $r1, $json) {
    BiosProfileTask::exchange($host, $task, $replacement, $address, $r1, $json);
}));
$changedIP = '192.0.2.3';
$checks->check('the default policy refuses a new report address', 403 === $status(static function () use ($host, $task, $replacement, $changedIP) {
    BiosProfileTask::exchange($host, $task, $replacement, $changedIP, null, null);
}));
FOGBase::setSetting('FOG_FOS_SECRETS_REQUIRE_BOOT_IP', '0');
$checks->check('disabling IP matching still refuses the former boot token', 403 === $status(static function () use ($host, $task, $token, $changedIP) {
    BiosProfileTask::exchange($host, $task, $token, $changedIP, null, null);
}));
BiosProfileTask::assertCheckIn(new Task($task), $host, $task, $replacement, $changedIP);
BiosProfileTask::exchange($host, $task, $replacement, $changedIP, null, null);
$result = BiosProfileTask::exchange($host, $task, $replacement, $changedIP, $r1, $json);
FOGBase::setSetting('FOG_FOS_SECRETS_REQUIRE_BOOT_IP', '1');
$checks->check('fresh read uses R1 and reports the changed required value', $result['revision'] === $r1
    && $result['settings']->Beep === ['mode' => 'required', 'status' => 'different']
    && $result['observedTargets'][0]['firmware'] === 'V2');
$checks->check('the result ends the native task', (int)(new Task($task))->get('stateID') === (int)TaskState::getCompleteState());
$checks->check('the result also wrote capability provenance', count(BiosProfileCatalog::editor(1)['observations']) === 1);
$catalog = RouteBiosProfiles::observations(1, 24, '')[1];
$payload = (object)[
    'observation' => $catalog['data'][0]['id'],
    'provider' => 'thinklmi',
    'name' => 'API fixture profile',
    'expectedRevision' => 0,
    'default' => false,
    'desired' => [(object)['id' => 'Beep', 'mode' => 'optional', 'textValue' => 'Disable']],
];
$checks->check('the v2 profile writer resolves capabilities on the server', RouteBiosProfiles::saveBody(1, $payload) > $r2);
$checks->check('a capability observation cannot cross a model boundary', 404 === $status(static function () use ($payload) {
    RouteBiosProfiles::saveBody(2, $payload);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$checks->check('the v2 profile writer requires the dedicated permission', 403 === $status(static function () use ($payload) {
    RouteBiosProfiles::saveBody(1, $payload);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$checks->check('the result also uses the native history', 1 === (int)$pdo->query(
    'SELECT COUNT(*) FROM `taskLog` WHERE `logText` LIKE \'BIOS profile evidence %\''
)->fetchColumn());
$checks->check('a repeat cannot record another observation', 409 === $status(static function () use ($host, $task, $replacement, $address, $r1, $json) {
    BiosProfileTask::exchange($host, $task, $replacement, $address, $r1, $json);
}));
$second = $queue('host', 2, $r2)[0]['id'];
$other = new Host(2);
$token = $start($second);
BiosProfileTask::exchange($other, $second, $token, $address, null, null);
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 2 WHERE `hostID` = 2');
$checks->check('a host model changed after check-in cannot submit', 409 === $status(static function () use (
    $other, $second, $token, $address, $r2, $json
) {
    BiosProfileTask::exchange($other, $second, $token, $address, $r2, $json);
}));
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 1 WHERE `hostID` = 2');
$pdo->exec('UPDATE `biosProfileTasks` SET `bptStarted` = 1 WHERE `bptTaskID` = ' . $second);
$checks->check('an expired attempt cannot upload evidence', 409 === $status(static function () use (
    $other, $second, $token, $address, $r2, $json
) {
    BiosProfileTask::exchange($other, $second, $token, $address, $r2, $json);
}));
$checks->check('the task with no accepted report has no result', BiosProfileTask::result($second) === null);
$pdo->exec('UPDATE `tasks` SET `taskStateID` = ' . (int)TaskState::getCancelledState() . ' WHERE `taskID` = ' . $second);
$checks->check('a canceled task cannot restart', 409 === $status(static function () use ($other, $second, $token, $address) {
    BiosProfileTask::exchange($other, $second, $token, $address, null, null);
}));

$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'fixture group')");
$pdo->exec('INSERT INTO `groupMembers` (`gmGroupID`, `gmHostID`) VALUES (1, 1), (1, 2)');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL WHERE `hostID` = 2');
$count = (int)$pdo->query('SELECT COUNT(*) FROM `biosProfileTasks`')->fetchColumn();
try {
    $queue('group', 1, $r2);
    $checks->check('a member without a model refuses the batch', false);
} catch (\Exception $refusal) {
    $checks->check('a member without a model refuses the batch by name',
        strpos($refusal->getMessage(), 'fixture-two') !== false
        && (int)$pdo->query('SELECT COUNT(*) FROM `biosProfileTasks`')->fetchColumn() === $count);
}
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 1 WHERE `hostID` = 2');
$members = $queue('group', 1, $r2);
$checks->check('the native group route starts both participants', count($members) === 2);
foreach ($members as $member) {
    $memberTask = new Task($member['id']);
    $memberHost = (int)$memberTask->get('hostID');
    $binding = $pdo->query('SELECT `bptRevisionID` FROM `biosProfileTasks` WHERE `bptTaskID` = ' . $member['id']);
    $checks->check('group participant pins the revision', (int)$binding->fetchColumn() === $r2);
    $binding->closeCursor();
    $groupToken = $start($member['id']);
    BiosProfileTask::assertCheckIn(new Task($member['id']), new Host($memberHost), $member['id'], $groupToken, $address);
    $pdo->exec('UPDATE `tasks` SET `taskStateID` = ' . (int)TaskState::getCancelledState() . ' WHERE `taskID` = ' . $member['id']);
}

$runtime = getenv('FOG_A1_RUNTIME_SCRIPT');
if ($runtime !== false && is_file($runtime)) {
    $runtimeTask = $queue('host', 1, $r2)[0]['id'];
    $hostToken = 'fixture-host-info-token';
    $pdo->prepare('UPDATE `hosts` SET `hostInfoKey` = ?, `hostInfoLock` = 1, `hostInfoLockTime` = ?, '
        . "`hostUseAD` = '1', `hostADUser` = 'fixture-join-user', `hostADPass` = 'fixture-join-password', "
        . "`hostProductKey` = 'fixture-product-key' WHERE `hostID` = 1")
        ->execute([hash('sha256', $hostToken), time()]);
    FOGBase::setSetting('FOG_HOSTKEY_ALLOWED_SOURCES', '127.0.0.1/32');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new \RuntimeException('Could not reserve a fixture HTTP port.');
    }
    $listen = (string)stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr($listen, strrpos($listen, ':') + 1);
    $database = $pdo->query('SELECT DATABASE()');
    putenv('FOG_A1_FIXTURE_DB=' . ($database ? $database->fetchColumn() : ''));
    if ($database !== false) {
        $database->closeCursor();
    }
    $log = tempnam(sys_get_temp_dir(), 'bios-profile-http-');
    if ($log === false) {
        throw new \RuntimeException('Could not allocate the fixture HTTP log.');
    }
    $server = proc_open([PHP_BINARY, '-S', $listen, __FILE__], [STDIN, ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
    if (!is_resource($server)) {
        throw new \RuntimeException('Could not start the fixture HTTP server.');
    }
    try {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($connection !== false) {
                fclose($connection);
                break;
            }
            usleep(100000);
        }
        $post = static function (string $service, array $fields) use ($listen): array {
            $context = stream_context_create(['http' => [
                'method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => http_build_query(['mac' => '02:00:00:00:00:01'] + $fields),
                'ignore_errors' => true, 'timeout' => 5,
            ]]);
            $body = file_get_contents('http://' . $listen . '/service/' . $service, false, $context);
            return [(string)($http_response_header[0] ?? ''), (string)$body];
        };
        [$infoStatus, $info] = $post('hostinfo.php', ['hosttoken' => $hostToken, 'report' => '1']);
        preg_match("/export fogreporttoken='([0-9a-f]{64})'/", $info, $report);
        $runtimeToken = $report[1] ?? '';
        $hostInfoOk = strpos($infoStatus, ' 200 ') !== false && strpos($info, "export mode='biosprofile'") !== false
            && strpos($info, "export hostaduser=''") !== false
            && strpos($info, "export hostadpass=''") !== false
            && strpos($info, "export hostproductkey=''") !== false && $runtimeToken !== ''
            && (new Task($runtimeTask))->get('bootIP') === '127.0.0.1';
        $checks->check('BIOS profile hostinfo arms a USB boot without releasing credentials or choosing a node', $hostInfoOk);
        if (!$hostInfoOk && strpos($info, 'export ') === false) {
            fwrite(STDERR, $infoStatus . "\n" . $info . "\n");
        }
        [$checkoutStatus] = $post('Post_Stage3.php', ['fogreporttoken' => $runtimeToken]);
        $checks->check('a legacy checkout without a BIOS observation cannot complete the task',
            strpos($checkoutStatus, ' 409 ') !== false && BiosProfileTask::result($runtimeTask) === null
            && (int)(new Task($runtimeTask))->get('stateID') !== (int)TaskState::getCompleteState());
        $runner = proc_open(['bash', $runtime, (string)$port, (string)$runtimeTask, $runtimeToken], [STDIN, STDOUT, STDERR], $pipes);
        $code = is_resource($runner) ? proc_close($runner) : -1;
        $checks->check('the FOS shell runner completes through the real Core HTTP entry points', $code === 0);
        $outcome = BiosProfileTask::result($runtimeTask);
        $checks->check('the FOS active value differs from the pinned optional value',
            $outcome !== null && $outcome['settings']->Beep->status === 'different'
            && $outcome['settings']->Beep->mode === 'optional'
        );
        if ($code !== 0 || !$hostInfoOk) {
            fwrite(STDERR, (string)file_get_contents($log));
        }
    } finally {
        proc_terminate($server);
        proc_close($server);
        FOGBase::setSetting('FOG_HOSTKEY_ALLOWED_SOURCES', $allowedSources);
    }
}

$put = $pdo->prepare(
    'INSERT INTO `biosProfileObservations` (`bpoTaskID`, `bpoHostID`, `bpoModelID`, `bpoObserved`, `bpoBody`) '
    . 'SELECT ?, ?, 1, `bpoObserved`, `bpoBody` FROM `biosProfileObservations` WHERE `bpoTaskID` = ?'
);
for ($i = 100; $i < 130; ++$i) {
    $put->execute([$i, 1, $task]);
    $put->execute([$i + 100, 2, $task]);
}
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10,'fixture-a'),(11,'fixture-b')");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10,1),(11,2)');
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10,2)');
foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
    FogTestHarness::setStatic('SiteScope', $prop, $value);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['host.view', 'hardwaremodel.view', 'biosprofile.edit']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$page1 = RouteBiosProfiles::observations(1, 24, '')[1];
$page2 = RouteBiosProfiles::observations(1, 24, $page1['page']['nextCursor'])[1];
$previous = RouteBiosProfiles::observations(1, 24, $page2['page']['prevCursor'])[1];
$checks->check('scope filters the total before paginating',
    $page1['page']['total'] === (int)$pdo->query('SELECT COUNT(*) FROM `biosProfileObservations` WHERE `bpoHostID`=1')->fetchColumn()
    && $page1['page']['returned'] === 24 && $page1['page']['prevCursor'] === null);
$checks->check('the next page is stable and has a path back to the first',
    $page2['page']['nextCursor'] === null && count($page2['data']) > 0
    && !array_intersect(array_column($page1['data'], 'id'), array_column($page2['data'], 'id'))
    && $previous['data'] === $page1['data']);
$checks->check('an empty model has an empty page with no continuation',
    RouteBiosProfiles::observations(2, 24, '')[1]['page']['nextCursor'] === null
    && RouteBiosProfiles::observations(2, 24, '')[1]['data'] === []);
$checks->check('a scoped holder of biosprofile.edit cannot change a shared profile', 403 === $status(static function () use ($r2) {
    BiosProfileCatalog::change(1, BiosProfileCatalog::profileOfRevision($r2), 'Refused name');
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$last = $queue('host', 1, $r2)[0]['id'];
$lastToken = $start($last);
$checks->check('the native model delete detaches active profiles', (new \FOG\Items\HardwareModel(1))->destroy()
    && BiosProfileCatalog::revision(1) === null);
$detachedHost = new Host(1);
BiosProfileTask::exchange($detachedHost, $last, $lastToken, $address, null, null);
$lastReport = BiosProfileTask::exchange($detachedHost, $last, $lastToken, $address, $r2, $json);
$checks->check('the scheduled revision still finishes after the model is deleted', $lastReport['revision'] === $r2
    && $lastReport['status'] === 'compared');
$checks->finish();
