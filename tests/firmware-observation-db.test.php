<?php
/**
 * Deployment firmware observations are bound to a prepared live attempt.
 * Requires an isolated server via FOG_TEST_DSN.
 *
 * @category Tests
 * @package FOGProject
 */

use FOG\Db\DatabaseManager;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\TaskManager;
use FOG\Net\ReportToken;
use FOG\Service\NodeWrites;
use FOG\Util\FirmwareCompliance;
use FOG\Util\FirmwareObservation;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware observation: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('firmware-observation-endpoint');
    $database = (string)getenv('FOG_OBSERVATION_TEST_DB');
    efdBind(efdConnect($database), $database);
    $endpoint = getenv('FOG_OBSERVATION_TEST_ENDPOINT') ?: 'firmware.php';
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/' . $endpoint);
    eval('?>' . str_replace("require '../commons/base.inc.php';", '', $source));
    exit;
}

$pdo = efdBoot('firmwareobservation');
$t = new FogChecks();
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'host-one'), (2, 'host-two')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, 'aa:bb:cc:dd:ee:11', 1), (2, 'aa:bb:cc:dd:ee:12', 1)");
$post = $pdo->prepare(
    'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (?, ?, ?, ?)'
);
$progress = TaskState::getProgressState();
$post->execute([11, 1, $progress, TaskType::DEPLOY]);
$post->execute([12, 2, $progress, TaskType::DEPLOY_DEBUG]);
$post->execute([13, 1, $progress, TaskType::FIRMWARE_INVENTORY]);
$post->execute([14, 1, TaskState::getQueuedState(), TaskType::MULTICAST]);

$pdo->exec('ALTER TABLE `tasks` DROP COLUMN `taskFirmwareVerification`');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3148-task-firmware-verification.php';
$migrate = $step['run'];
foreach ($migrate() as $sql) {
    $pdo->exec($sql);
}
DatabaseManager::forgetTableColumns();
$t->check('upgrade preserves deployed tasks and gives them no evidence', 4 === (int)$pdo->query(
    'SELECT COUNT(*) FROM `tasks` WHERE `taskFirmwareVerification` IS NULL'
)->fetchColumn());
$t->check('the named upgrade is repeatable', [] === $migrate());

$token = ReportToken::forTask(new Task(11), true);
$debug = ReportToken::forTask(new Task(12), true);
$other = ReportToken::forTask(new Task(13), true);
$multicast = ReportToken::forTask(new Task(14), true);
$guid = '12345678-1111-2222-aaaa-123456789abc';
$reported = ['DeviceId' => str_repeat('a', 40), 'Name' => 'System firmware', 'Guid' => [$guid], 'Version' => '1.2.3', 'VersionFormat' => 'triplet'];
$scan = static function (array $device): string {
    return (string)json_encode(['Devices' => [$device]]);
};
$unknown = ['pending' => false, 'devices' => null];
$pending = ['pending' => true, 'devices' => null];
$t->check('a host without preparation has no evidence', $unknown === FirmwareObservation::forAttempt(11, 1, $token));
$t->check('a scan before preparation is refused', !FirmwareObservation::record(11, 1, $token, $scan($reported)));
$t->check('preparation checks the host and report credential',
    !FirmwareObservation::prepare(11, 2, $token)
    && !FirmwareObservation::prepare(11, 1, '')
    && !FirmwareObservation::prepare(11, 1, $debug)
);
$t->check('standalone firmware inventory is not deployment verification', !FirmwareObservation::prepare(13, 1, $other));
NodeWrites::useForTest(null, true);
$t->check('a storage node cannot prepare an attempt', !FirmwareObservation::prepare(11, 1, $token));
NodeWrites::useForTest();
$t->check('debug and queued multicast use the native deploy types', FirmwareObservation::prepare(12, 2, $debug)
    && FirmwareObservation::prepare(14, 1, $multicast));
$t->check('a prepared attempt awaits a final scan', FirmwareObservation::prepare(11, 1, $token)
    && $pending === FirmwareObservation::forAttempt(11, 1, $token));
$t->check('a preliminary report leaves verification pending', !FirmwareObservation::record(11, 1, $token, $scan($reported + ['Releases' => []]))
    && $pending === FirmwareObservation::forAttempt(11, 1, $token));
$t->check('a different task token cannot complete this attempt', !FirmwareObservation::record(11, 1, $multicast, $scan($reported)));
if (problemCgiBinary()) {
    $env = [
        'FOG_OBSERVATION_TEST_DB' => (string)$pdo->query('SELECT DATABASE()')->fetchColumn(),
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'FOG_TEST_USER' => getenv('FOG_TEST_USER') ?: 'root',
        'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ];
    $postScan = static function (array $fields) use ($env, $token, $scan, $reported): array {
        return problemCgi(__FILE__, 'final-observation', $env, http_build_query($fields + [
            'mac' => 'aa:bb:cc:dd:ee:11', 'fogreporttoken' => $token, 'type' => 'down',
            'firmware' => base64_encode($scan($reported)),
        ]));
    };
    $legacy = $postScan([]);
    $t->check('legacy ACK leaves verification pending', '##' === $legacy['body']
        && $pending === FirmwareObservation::forAttempt(11, 1, $token));
    $wrongHost = $postScan(['firmware_verification' => 'final', 'mac' => 'aa:bb:cc:dd:ee:12']);
    $t->check('a final report for the wrong host is refused without an acknowledgment',
        403 === $wrongHost['status'] && '##' === $wrongHost['body']);
    $debugFinal = $postScan(['firmware_verification' => 'final', 'mac' => 'aa:bb:cc:dd:ee:12', 'fogreporttoken' => $debug]);
    $t->check('a final report is acknowledged only after storage on its own task', 200 === $debugFinal['status']
        && '##@OBSERVED' === $debugFinal['body'] && $pending === FirmwareObservation::forAttempt(11, 1, $token));
    $final = $postScan(['firmware_verification' => 'final']);
    $t->check('the real firmware endpoint acknowledges the final report', 200 === $final['status'] && '##@OBSERVED' === $final['body']);
}
$t->check('a final scan is accepted for the current host and attempt', FirmwareObservation::record(11, 1, $token, $scan($reported)));
$result = FirmwareObservation::forAttempt(11, 1, $token);
$requirements = [['guid' => $guid, 'version' => '1.2.3', 'versionFormat' => 'triplet']];
$t->check('the evaluator can use the accepted observation', !$result['pending']
    && FirmwareCompliance::COMPLIANT === FirmwareCompliance::evaluate($requirements, $result['devices'])['status']);
$t->check('a subsequent identical post is acknowledged', FirmwareObservation::record(11, 1, $token, $scan($reported)));
$t->check('other or preliminary data cannot replace the final scan',
    !FirmwareObservation::record(11, 1, $token, $scan(array_replace($reported, ['Version' => '1.0.0'])))
    && !FirmwareObservation::record(11, 1, $token, $scan($reported + ['Releases' => []]))
    && $result === FirmwareObservation::forAttempt(11, 1, $token)
);
$stored = (string)$pdo->query('SELECT `taskFirmwareVerification` FROM `tasks` WHERE `taskID` = 11')->fetchColumn();
$observation = json_decode($stored, true);
$t->check('the internal record includes a server timestamp and no clear credential',
    !empty($observation['observedAt']) && false === strpos($stored, $token));

// Model the next PXE boot after a firmware update without replacing the task.
$postUpdate = array_replace($reported, ['Version' => '1.2.4']);
$statusFor = static function (string $credential) use ($requirements): string {
    $evidence = FirmwareObservation::forAttempt(11, 1, $credential);
    return FirmwareCompliance::evaluate($requirements, $evidence['devices'], $evidence['pending'])['status'];
};
$renewed = ReportToken::forTask(new Task(11), true);
$t->check('the same task gets a new report token on the next boot', '' !== $renewed && $renewed !== $token);
$t->check('the previous compliant scan does not give a compliant verdict on the next boot',
    FirmwareCompliance::UNKNOWN === $statusFor($renewed) && FirmwareCompliance::UNKNOWN === $statusFor($token));
if (isset($postScan)) {
    $newReport = ['firmware_verification' => 'final', 'fogreporttoken' => $renewed,
        'firmware' => base64_encode($scan($postUpdate))];
    $unprepared = $postScan($newReport);
    $t->check('the real endpoint refuses a valid credential before preparation',
        409 === $unprepared['status'] && '##' === $unprepared['body']);
}
$t->check('a delayed final scan cannot overwrite evidence after rotation', !FirmwareObservation::record(11, 1, $token, $scan($reported))
    && !FirmwareObservation::record(11, 1, $renewed, $scan($postUpdate)));
$t->check('running preparation again leaves the new boot awaiting its own scan', FirmwareObservation::prepare(11, 1, $renewed)
    && FirmwareCompliance::PENDING === $statusFor($renewed));
if (isset($postScan, $newReport)) {
    $outdated = $postScan(array_replace($newReport, ['fogreporttoken' => $token]));
    $t->check('even after new preparation the endpoint rejects the earlier credential',
        403 === $outdated['status'] && '##' === $outdated['body'] && FirmwareCompliance::PENDING === $statusFor($renewed));
    $updated = $postScan($newReport);
    $t->check('the real endpoint acknowledges the post-update scan on the current boot',
        200 === $updated['status'] && '##@OBSERVED' === $updated['body']);
}
$t->check('only the new final scan provides a compliant verdict for the renewed boot',
    FirmwareObservation::record(11, 1, $renewed, $scan($postUpdate))
    && '1.2.4' === (FirmwareObservation::forAttempt(11, 1, $renewed)['devices'][0]['version'] ?? null)
    && FirmwareCompliance::COMPLIANT === $statusFor($renewed) && FirmwareCompliance::UNKNOWN === $statusFor($token));
// A second deploy in the same boot keeps the token.
$logged = 0;
$again = static function () use ($renewed, &$logged): bool {
    return FirmwareObservation::prepare(11, 1, $renewed, static function () use (&$logged): void {
        $logged++;
    });
};
$admitted = static function () use ($renewed): bool {
    return true === FirmwareObservation::withAdmission(11, 1, $renewed, static function (): bool {
        return true;
    });
};
$t->check('a repeated prepare keeps the stored scan and is not logged again',
    $again() && 0 === $logged && FirmwareCompliance::COMPLIANT === $statusFor($renewed));
$t->check('the attempt is admitted', FirmwareCompliance::COMPLIANT === FirmwareObservation::admit(11, 1, $renewed, $requirements)['status'] && $admitted());
$offer = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT `taskReadTokenHash` FROM `tasks` WHERE `taskID` = 11')->fetchColumn();
};
$pdo->exec("UPDATE `tasks` SET `taskReadTokenHash` = 'offered' WHERE `taskID` = 11");
$t->check('a prepare after the admission starts a new attempt without it',
    $again() && 1 === $logged && !$admitted() && FirmwareCompliance::PENDING === $statusFor($renewed));
$t->check('and ends the image offer of the first deploy', '' === $offer());
$t->check('a repeat of that prepare after a lost answer changes nothing',
    $again() && 1 === $logged && !$admitted() && FirmwareCompliance::PENDING === $statusFor($renewed));
$t->check('its scan alone admits nothing',
    FirmwareObservation::record(11, 1, $renewed, $scan($postUpdate)) && $again() && 1 === $logged && !$admitted());
$t->check('and the new attempt is admitted on its own scan',
    FirmwareCompliance::COMPLIANT === FirmwareObservation::admit(11, 1, $renewed, $requirements)['status'] && $admitted());
$fileHosts = [];
$t->check('the native task manager cancels the deployment', (new TaskManager())->cancelTaskRows([11], $fileHosts));
$t->check('a canceled task cannot be prepared, recorded or read as evidence',
    !FirmwareObservation::prepare(11, 1, $renewed)
    && !FirmwareObservation::record(11, 1, $renewed, $scan($reported))
    && $unknown === FirmwareObservation::forAttempt(11, 1, $renewed)
);
$dock = array_replace($reported, ['DeviceId' => str_repeat('b', 40), 'Name' => 'Dock', 'Guid' => [
    '12345678-1111-2222-bbbb-123456789abc', '12345678-1111-2222-cccc-123456789abc'
]]);
$dockTurned = array_replace($dock, ['Guid' => array_reverse($dock['Guid'])]);
$list = static function (array $devices): string {
    return (string)json_encode(['Devices' => $devices]);
};
$t->check('the same devices in another order are the same final scan', FirmwareObservation::record(14, 1, $multicast, $list([$reported, $dock]))
    && FirmwareObservation::record(14, 1, $multicast, $list([$dockTurned, $reported]))
    && !FirmwareObservation::record(14, 1, $multicast, $list([$reported])));
ReportToken::forTask(new Task(12), false);
$t->check('a tokenless boot invalidates the earlier preparation', $unknown === FirmwareObservation::forAttempt(12, 2, $debug)
    && !FirmwareObservation::record(12, 2, $debug, $scan($reported)));

// A lost answer to a refusal: the task has ended when FOS asks again.
$pdo->exec('UPDATE `tasks` SET `taskStateID` = ' . (int)TaskState::getFailedState());
$post->execute([20, 2, $progress, TaskType::DEPLOY]);
$refusedToken = ReportToken::forTask(new Task(20), true);
FirmwareObservation::prepare(20, 2, $refusedToken);
FirmwareObservation::refuse(20, hash('sha256', $refusedToken), 'Firmware for BIOS is 1.');
$t->check('a task that has not failed has no refusal to repeat', '' === FirmwareObservation::refusedReason(2, $refusedToken));
$pdo->exec('UPDATE `tasks` SET `taskStateID` = ' . (int)TaskState::getFailedState() . ' WHERE `taskID` = 20');
if (isset($env)) {
    foreach (['Pre_Stage1.php', 'mc_checkin.php'] as $endpoint) {
        $ask = static function (array $fields) use ($env, $endpoint): string {
            return problemCgi(__FILE__, 'refusal', ['FOG_OBSERVATION_TEST_ENDPOINT' => $endpoint] + $env, http_build_query(
                $fields + ['mac' => 'aa:bb:cc:dd:ee:12', 'type' => 'down', 'firmware_verification' => 'admit']
            ))['body'];
        };
        $none = $ask([]);
        $t->check("$endpoint: the token of the refused boot gets the reason again",
            '##@FAIL Firmware for BIOS is 1.' === $ask(['fogreporttoken' => $refusedToken]));
        $t->check("$endpoint: a missing or wrong token, or another phase, gets the answer it always got",
            false !== stripos($none, 'No active task') && $none === $ask(['fogreporttoken' => str_repeat('a', 64)])
            && $none === $ask(['fogreporttoken' => $refusedToken, 'firmware_verification' => 'prepare']));
    }
}
$t->finish();
