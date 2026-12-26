<?php
/**
 * Native check-in and checkout preserve the source each client received.
 */

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\FirmwareCompliance;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP deployment history: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$db = nodeReportRigOpen('deployment_history');
$t = new FogChecks();
$columns = $db->query("SHOW COLUMNS FROM taskLog LIKE 'logDeployGeneration'")->fetchAll();
$t->check('the history schema stores a nullable generation', 1 === count($columns) && 'YES' === $columns[0]['Null']);
if (!$columns) {
    $t->finish();
    exit;
}

nodeReportRigNode($db, 1, 1, true);
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
$db->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'All partitions', 'all')");
$db->exec("INSERT INTO os (osID, osName) VALUES (1, 'Fixture OS')");
nodeReportRigImage($db, 10, 4);
$db->exec('UPDATE images SET imageOSID = 1 WHERE imageID = 10');
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1");
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES (10, 1)');
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'history-test')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down'), (8, 'Multi-Cast', 'share-alt')");
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (20, 'current', 10), (21, 'multicast-a', 10), (22, 'multicast-b', 10)");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskStateID, taskTypeID, taskNFSGroupID, taskNFSMemberID, taskArchiveGeneration, taskMAC, taskTokenHash, taskMulticastSessionID) VALUES
    (30, 'Current', 20, 10, 1, 1, 1, 1, NULL, '', '', NULL),
    (31, 'Archive PXE', NULL, 10, 1, 1, 1, 1, 0, '02:00:00:00:00:31', 'fixture', NULL),
    (32, 'Multicast A', 21, 10, 1, 8, 1, 1, NULL, '', '', 40),
    (33, 'Multicast B', 22, 10, 1, 8, 1, 1, NULL, '', '', 40),
    (34, 'Older task', NULL, 10, 3, 1, 1, 1, NULL, '02:00:00:00:00:34', 'older', NULL),
    (35, 'Canceled Current', NULL, 10, 1, 1, 1, 1, NULL, '02:00:00:00:00:35', 'cancel', NULL)");
$db->exec("INSERT INTO multicastSessions (msID, msName, msImage, msState, msNFSGroupID, msNodeID, msArchiveGeneration)
    VALUES (40, 'Archive session', '10', 1, 1, 1, 0)");
$db->exec('INSERT INTO multicastSessionsAssoc (tID, msID) VALUES (32, 40), (33, 40)');
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState) VALUES (12, 10, 0, 1, 'archived')");
$db->exec("INSERT INTO imageDeploySources (idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)
    VALUES (12, 'task', 31, '/images', '{\"engine\":\"partclone\"}', 'preparing'),
    (12, 'session', 40, '/images', '{\"engine\":\"partclone\"}', 'ready')");
$db->exec("INSERT INTO taskLog (taskID, taskStateID) VALUES (99, 4)");
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        return [true];
    }
});

$request = static function (int $taskID, string $method): string {
    $task = new Task($taskID);
    FOGBase::$Host = new Host($task->get('hostID'));
    $queue = new class($task) extends TaskQueue {
        public function __construct(Task $task)
        {
            $this->Task = $task;
            $this->Image = new Image(10);
            $this->StorageGroup = new StorageGroup(1);
            $this->StorageNode = new StorageNode(1);
            $this->imagingTask = true;
        }
    };
    ob_start();
    try {
        $queue->$method();
        return (string)ob_get_contents();
    } finally {
        ob_end_clean();
    }
};

$reply = $request(31, 'checkIn');
$t->check('Preparing is refused and has no admitted source',
    false !== strpos($reply, 'Preparing') && 0 === (int)$db->query('SELECT COUNT(*) FROM taskLog WHERE taskID = 31')->fetchColumn());
$db->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsOwnerType = 'task'");
foreach ([30, 31, 32, 33, 35] as $taskID) {
    $reply = $request($taskID, 'checkIn');
    $t->check("task $taskID checks in using the native path", '##@GO' === $reply);
}
$t->check('the native handoff of a deploy without a firmware minimum has no text',
    '' === (TaskLog::deploymentSource(30)['message'] ?? 'no source'));
// The line the activity viewer shows for a state row.
$db->exec("INSERT INTO taskStates (tsID, tsName) VALUES (3, 'In-Progress')");
$summary = static function (string $text) use ($db): string {
    $db->exec("INSERT INTO taskLog (taskID, taskStateID, logType, logHostID, logHostName, logTaskTypeName, logImageName, logText)
        VALUES (30, 3, 'state', 20, 'current', 'Deploy', 'image10', " . $db->quote($text) . ')');
    $id = (int)$db->lastInsertId();
    $row = \FOG\Router\Route::getList('tasklog', ['id' => $id])[0] ?? null;
    $db->exec("DELETE FROM taskLog WHERE id = $id");
    return (string)($row->summary ?? '');
};
$line = $summary('');
$t->check("a state row without a text names host, image and state (got $line)",
    'Deploy of image10 on current: In-Progress' === $line);
foreach ([FirmwareCompliance::COMPLIANT, FirmwareCompliance::PENDING, FirmwareCompliance::BELOW, FirmwareCompliance::UNKNOWN] as $status) {
    $text = FirmwareCompliance::reportMessage($status, 'the reason');
    $shown = $summary($text);
    $t->check("$status: the same line, then the firmware text without its marker (got $shown)",
        "$line. " . FirmwareCompliance::reportText($text) === $shown && false === strpos($shown, '[firmware]')
        && false !== strpos($shown, 'the reason'));
}
// The row of a server that ran in another language.
$t->check('the firmware text is known by its marker, not by its words',
    "$line. Firmwareprüfung: Konform" === $summary('[firmware] Firmwareprüfung: Konform'));
$t->check('another text of a state row stands alone', 'Image x on node y is not verified' === $summary('Image x on node y is not verified'));
$db->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (9, 'New minimum')");
$db->exec('UPDATE hosts SET hostHardwareModelID = 9 WHERE hostID = 20');
$db->exec("INSERT INTO hardwareModelFirmwareMinimums VALUES (9, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet')");
$db->exec('UPDATE images SET imageGeneration = 9 WHERE imageID = 10');
$db->exec('UPDATE multicastSessions SET msState = 4 WHERE msID = 40');
$db->exec("CREATE TRIGGER reject_test_history BEFORE INSERT ON taskLog FOR EACH ROW
    BEGIN IF NEW.taskID = 30 AND NEW.taskStateID = 4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejects the completed row';
    END IF; END");
$reply = $request(30, 'checkout');
$t->check('a history write failure rolls checkout back for a retry',
    '##' !== $reply && 3 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 30')->fetchColumn()
    && 0 === (int)$db->query("SELECT COUNT(*) FROM auditLog WHERE alType = 'task.deploy.source' AND alSubjectID = 30")->fetchColumn());
$db->exec('DROP TRIGGER reject_test_history');
$db->exec("UPDATE taskLog SET logText = '[firmware] Firmware verification: Compliant' WHERE taskID = 32 AND logDeploySource IS NOT NULL");
foreach ([30, 31, 32, 33, 34] as $taskID) {
    $t->check("task $taskID completes", '##' === $request($taskID, 'checkout'));
}
$t->check('the completed row carries the firmware text without its marker',
    'Archived generation 0. Firmware verification: Compliant' === $db->query(
        'SELECT logText FROM taskLog WHERE taskID = 32 AND taskStateID = 4'
    )->fetchColumn());
$t->check('retry is acknowledged', '##' === $request(31, 'checkout'));
(new Task(35))->cancel();
$request(35, 'checkout');
$t->check('a late checkout of a canceled task preserves cancellation',
    5 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 35')->fetchColumn()
    && 0 === (int)$db->query('SELECT COUNT(*) FROM taskLog WHERE taskID = 35 AND taskStateID = 4')->fetchColumn());
$db->exec('DELETE FROM imageDeploySources');
$db->exec('DELETE FROM imageArchive');
$db->exec('DELETE FROM tasks WHERE taskID BETWEEN 30 AND 34');
$completed = $db->query(
    'SELECT taskID, logDeploySource, logDeployGeneration FROM taskLog WHERE taskStateID = 4 ORDER BY taskID'
)->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
foreach ([30 => ['current', 4], 31 => ['archive', 0], 32 => ['archive', 0], 33 => ['archive', 0], 34 => [null, null], 99 => [null, null]]
    as $taskID => [$source, $generation]
) {
    $row = $completed[$taskID] ?? [];
    $t->check("task $taskID retains the expected completed source",
        ($row['logDeploySource'] ?? null) === $source
        && (null === $generation ? isset($completed[$taskID]) && null === $row['logDeployGeneration']
            : isset($row['logDeployGeneration']) && (int)$row['logDeployGeneration'] === $generation));
}
$t->check('checkout records one completed transition per task',
    6 === (int)$db->query('SELECT COUNT(*) FROM taskLog WHERE taskStateID = 4')->fetchColumn());
$t->check('completed history of a deploy without a minimum has only its source, also after a policy change',
    'Current generation 4' === $db->query(
        'SELECT logText FROM taskLog WHERE taskID = 30 AND taskStateID = 4'
    )->fetchColumn());
$audit = $db->query(
    "SELECT alSubjectID, alText FROM auditLog WHERE alType = 'task.deploy.source' AND alOutcome = 'allowed' ORDER BY alSubjectID"
)->fetchAll(\PDO::FETCH_ASSOC);
$t->check('audit records the completed Current, hostless archive and both participant sources',
    array_column($audit, 'alText') === ['Image 10: Current generation 4', 'Image 10: Archived generation 0',
        'Image 10: Archived generation 0', 'Image 10: Archived generation 0']);
$t->finish();
