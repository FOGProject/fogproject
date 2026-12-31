<?php

declare(strict_types=1);

use FOG\Items\Host;
use FOG\Base\FOGBase;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\User;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\Router\RouteBiosProfiles;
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
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', '127.0.0.1');
    $path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $file = ['/service/bios-profile.php' => 'bios-profile.php', '/service/Pre_Stage1.php' => 'Pre_Stage1.php'][$path] ?? null;
    if ($file === null) {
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
    } catch (Exception $exception) {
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
$address = '192.0.2.2';
$start = static function (int $id) use ($address): string {
    $task = new Task($id);
    TaskBootArm::arm($id, $address, true, 'fixture-one');
    $task->saveLive(['stateID' => TaskState::getProgressState()]);
    return ReportToken::forTask(new Task($id), true);
};
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['host.view', 'hardwaremodel.view']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$checks->check('view cannot queue this native task', 403 === $status(static function () {
    BiosProfileTask::queue(1, null);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$task = BiosProfileTask::queue(1, null);
$host = new Host(1);
$token = $start($task);
$first = BiosProfileTask::exchange($host, $task, $token, $address, null, null);
$r2 = BiosProfileCatalog::save(
    1,
    'Quiet',
    $r1,
    true,
    $target,
    ['Beep' => ['mode' => 'optional', 'value' => 'Disable']],
    $read('Enable')
);
$checks->check('start resolves its immutable queued revision', $first['revision'] === $r1 && $r2 !== $r1);
$json = (string)json_encode($read('Disable'));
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
BiosProfileTask::exchange($host, $task, $replacement, $address, null, null);
$result = BiosProfileTask::exchange($host, $task, $replacement, $address, $r1, $json);
$checks->check('fresh read uses R1 and reports the changed required value', $result['revision'] === $r1
    && $result['settings']->Beep === ['mode' => 'required', 'status' => 'different']);
$checks->check('the result ends the native task', (int)(new Task($task))->get('stateID') === (int)TaskState::getCompleteState());
$checks->check('the result also wrote capability provenance', count(BiosProfileCatalog::editor(1)['observations']) === 1);
$catalog = RouteBiosProfiles::read(1)[1];
$payload = (object)[
    'observation' => $catalog['observations'][0]['id'],
    'provider' => 'thinklmi',
    'name' => 'API fixture profile',
    'expectedRevision' => 0,
    'default' => false,
    'desired' => (object)['Beep' => (object)['mode' => 'optional', 'value' => 'Disable']],
];
$checks->check('the v2 profile writer resolves capabilities on the server', RouteBiosProfiles::saveBody(1, $payload) > $r2);
$checks->check('a capability observation cannot cross a model boundary', 404 === $status(static function () use ($payload) {
    RouteBiosProfiles::saveBody(2, $payload);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$checks->check('the v2 profile writer requires the model edit permission', 403 === $status(static function () use ($payload) {
    RouteBiosProfiles::saveBody(1, $payload);
}));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$checks->check('the result also uses the native history', 1 === (int)$pdo->query(
    'SELECT COUNT(*) FROM `taskLog` WHERE `logText` LIKE \'BIOS profile evidence %\''
)->fetchColumn());
$checks->check('a repeat cannot record another observation', 409 === $status(static function () use ($host, $task, $replacement, $address, $r1, $json) {
    BiosProfileTask::exchange($host, $task, $replacement, $address, $r1, $json);
}));
$second = BiosProfileTask::queue(2, $r2);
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

$runtime = getenv('FOG_A1_RUNTIME_SCRIPT');
if ($runtime !== false && is_file($runtime)) {
    $runtimeTask = BiosProfileTask::queue(1, $r2);
    TaskBootArm::arm($runtimeTask, '127.0.0.1', true, 'fixture-one');
    $runtimeToken = ReportToken::forTask(new Task($runtimeTask), true);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not reserve a fixture HTTP port.');
    }
    $listen = (string)stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr($listen, strrpos($listen, ':') + 1);
    $database = $pdo->query('SELECT DATABASE()');
    putenv('FOG_A1_FIXTURE_DB=' . ($database ? $database->fetchColumn() : ''));
    $log = tempnam(sys_get_temp_dir(), 'bios-profile-http-');
    if ($log === false) {
        throw new RuntimeException('Could not allocate the fixture HTTP log.');
    }
    $server = proc_open([PHP_BINARY, '-S', $listen, __FILE__], [STDIN, ['file', $log, 'a'], ['file', $log, 'a']], $pipes);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start the fixture HTTP server.');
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
        $runner = proc_open(['bash', $runtime, (string)$port, (string)$runtimeTask, $runtimeToken], [STDIN, STDOUT, STDERR], $pipes);
        $code = is_resource($runner) ? proc_close($runner) : -1;
        $checks->check('the FOS shell runner completes through the real Core HTTP entry points', $code === 0);
        $outcome = BiosProfileTask::result($runtimeTask);
        $checks->check('the FOS active value differs from the pinned optional value',
            $outcome !== null && $outcome['settings']->Beep->status === 'different'
            && $outcome['settings']->Beep->mode === 'optional'
        );
        if ($code !== 0) {
            fwrite(STDERR, (string)file_get_contents($log));
        }
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}
$checks->finish();
