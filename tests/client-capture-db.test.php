<?php
/** Capture confirmation, native image/task persistence, and scope. */

use FOG\Boot\ClientCapture;
use FOG\Boot\IpxeBootMenu;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\TaskHandling\TaskError;
use FOG\Util\ImagingEngine;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';

FogTestHarness::boot('client-capture-db');
$online = new class {
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $online);
if (($argv[1] ?? '') === 'confirm') {
    $database = (string)($argv[2] ?? '');
    if (!preg_match('/\Afog_named_[0-9]+\z/', $database)) {
        FogTestHarness::verdict(2);
    }
    // The parent owns and drops this database. Every worker has its own
    // PDO session so the receipt lock actually arbitrates the requests.
    $server = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
    $pdo = new \PDO(
        $server . ';dbname=' . $database,
        getenv('FOG_TEST_USER') ?: 'root',
        (string)getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET SESSION sql_mode = ''");
    define('DATABASE_NAME', $database);
    $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
    if (PHP_VERSION_ID < 80100) {
        $link->setAccessible(true);
    }
    $link->setValue(null, $pdo);
    $db = new \FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    namedUseDatabase($pdo, $database);
    $user = new User(1);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    echo json_encode(ClientCapture::confirm(new Host(1), $user, (string)($argv[3] ?? ''), 'confirm'));
    FogTestHarness::verdict();
}
$pdo = namedDbOpen();
$checks = new FogChecks();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $entry) {
    $pdo->exec(portableCreate($pdo, $entry['create']));
}
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT INTO users (uId,uName,uPass) VALUES (1,'technician','x'),(2,'other','x'),(3,'editor','x')",
    "INSERT INTO roles (rID,rName) VALUES (1,'capture administrator'),(2,'capture technician'),(3,'capture editor')",
    "INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*'),(2,'host.task'),(2,'tasktype.2'),"
        . "(3,'host.task'),(3,'tasktype.2'),(3,'host.edit')",
    "INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1),(2,2),(3,3)",
    "INSERT INTO hosts (hostID,hostName,hostImage) VALUES (1,'capture-seat',1),(2,'second-seat',1)",
    "INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (1,'02:00:00:00:44:95',1),(2,'02:00:00:00:44:96',1)",
    "INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'fixture')",
    "INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmIsMasterNode,ngmIsEnabled,"
        . " ngmHostname,ngmRootPath,ngmFTPPath,ngmUser,ngmPass,ngmMaxClients)"
        . " VALUES (1,'fixture',1,1,1,'127.0.0.1','/images','/images','fixture','fixture',10)",
    "INSERT INTO os (osID,osName) VALUES (50,'Linux')",
    "INSERT INTO imageTypes (imageTypeID,imageTypeName,imageTypeValue) VALUES (1,'Single Disk','n'),(3,'All Disks','mpa')",
    "INSERT INTO imagePartitionTypes (imagePartitionTypeID,imagePartitionTypeName,imagePartitionTypeValue)"
        . " VALUES (1,'Everything','all')",
    "INSERT INTO taskTypes (ttID,ttName,ttIcon,ttType,ttIsAccess) VALUES (2,'Capture','capture','up','host')",
    "INSERT INTO taskStates (tsID,tsName) VALUES (6,'Failed')",
    "INSERT INTO globalSettings (settingKey,settingValue) VALUES ('FOG_IMAGE_LIST_MENU','1')",
    "INSERT INTO images (imageID,imageName,imageDesc,imagePath,imageTypeID,imagePartitionTypeID,imageOSID)"
        . " VALUES (1,'Assigned','Original','assigned',1,1,50),(2,'Selected','Keep this','selected',1,1,50)",
    "INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES (1,1,1),(2,1,1)",
    "INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(11,'Site B')",
    "INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1),(11,2),(11,3)",
    "INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (10,1),(11,2)",
] as $sql) {
    $pdo->exec($sql);
}
$user = new User(1);
$host = new Host(1);
$other = new User(2);
$editor = new User(3);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);

$refused = static function (callable $call): bool {
    try {
        $call();
        return false;
    } catch (\Exception $error) {
        return true;
    }
};
$count = static function (string $table) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM " . $table)->fetchColumn();
};
$hostID = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT hostImage FROM hosts WHERE hostID = 1')->fetchColumn();
};

$selection = ClientCapture::selection(new Image(2));
$checks->check('capture permission follows the site of the registered host',
    ClientCapture::mayCapture($host, $user) && !ClientCapture::mayCapture($host, $other)
    && ClientCapture::mayCapture(new Host(2), $other));
$checks->check('capture permission alone does not grant image creation',
    $refused(static fn () => ClientCapture::draftImage('Forbidden image', '', 50, 1, $other)));
$pdo->exec('UPDATE images SET imageProtect = 1 WHERE imageID = 2');
$checks->check('a protected image is unavailable to the menu', !ClientCapture::mayUseImage(new Image(2), $user, $host));
$pdo->exec('UPDATE images SET imageProtect = 0, imageTypeID = 3 WHERE imageID = 2');
$checks->check('an image of all disks is unavailable to the menu', !ClientCapture::mayUseImage(new Image(2), $user, $host));
$pdo->exec('UPDATE images SET imageTypeID = 1 WHERE imageID = 2');
$checks->check('without host.edit, only the image of the host can be replaced, as on the web page',
    ClientCapture::mayUseImage(new Image(1), $other, new Host(2))
    && !ClientCapture::mayUseImage(new Image(2), $other, new Host(2))
    && ClientCapture::mayUseImage(new Image(2), $editor, new Host(2)));
$pdo->exec('UPDATE images SET imageDataState = ' . ImagingEngine::DATA_AWAITING . ' WHERE imageID = 2');
$checks->check('an image that waits for its first data needs no host.edit',
    ClientCapture::mayUseImage(new Image(2), $other, new Host(2)));
$pdo->exec('UPDATE images SET imageDataState = 0 WHERE imageID = 2');
$before = ClientCapture::fingerprint(new Image(2));
$pdo->exec("UPDATE images SET imageDesc = 'Edited', imageDetectOS = 1 WHERE imageID = 2");
$checks->check('an edit of the description or the detection does not stop a capture that waits',
    $before === ClientCapture::fingerprint(new Image(2)));
$pdo->exec("UPDATE images SET imageDesc = 'Keep this', imageDetectOS = 0, imagePath = 'elsewhere' WHERE imageID = 2");
$checks->check('a new folder does', $before !== ClientCapture::fingerprint(new Image(2)));
$pdo->exec("UPDATE images SET imagePath = 'selected' WHERE imageID = 2");
$token = ClientCapture::prepare($host, $user, $selection);
$checks->check('another user cannot consume the confirmation',
    $refused(static fn () => ClientCapture::confirm($host, $other, $token, 'confirm')));
$checks->check('another host cannot consume the confirmation',
    $refused(static fn () => ClientCapture::confirm(new Host(2), $user, $token, 'confirm')));
$checks->check('a direct overwrite is refused',
    $refused(static fn () => ClientCapture::confirm($host, $user, $token, 'overwrite')));
$checks->check('the summary confirmation still makes no task',
    ClientCapture::confirm($host, $user, $token, 'confirm') === ['overwrite' => 'Selected']
    && $count('tasks') === 0);
$checks->check('cancel removes an unconsumed confirmation',
    ClientCapture::confirm($host, $user, $token, 'cancel') === ['canceled' => true]
    && $refused(static fn () => ClientCapture::confirm($host, $user, $token, 'overwrite')));

$token = ClientCapture::prepare($host, $user, $selection);
ClientCapture::confirm($host, $user, $token, 'confirm');
$pdo->exec('UPDATE images SET imageGeneration = 1 WHERE imageID = 2');
$checks->check('the confirmation refuses an account without host.edit',
    $refused(static fn () => ClientCapture::confirm(new Host(2), $other,
        ClientCapture::prepare(new Host(2), $other, ClientCapture::selection(new Image(2))), 'confirm')));
$checks->check('a changed generation requires confirmation again',
    $refused(static fn () => ClientCapture::confirm($host, $user, $token, 'overwrite'))
    && $count('tasks') === 0);
$token = ClientCapture::prepare($host, $user, ClientCapture::selection(new Image(2)));
ClientCapture::confirm($host, $user, $token, 'confirm');
$result = ClientCapture::confirm($host, $user, $token, 'overwrite');
$taskID = (int)($result['task'] ?? 0);
$checks->check('recapture makes one native task and preserves the assignment and description',
    $taskID > 0 && $count('tasks') === 1 && $hostID() === 1
    && (int)$pdo->query('SELECT taskImageID FROM tasks')->fetchColumn() === 2
    && $pdo->query('SELECT imageDesc FROM images WHERE imageID = 2')->fetchColumn() === 'Keep this');
$secondHost = new Host(2);
$conflicting = ClientCapture::prepare($secondHost, $editor, ClientCapture::selection(new Image(2)));
ClientCapture::confirm($secondHost, $editor, $conflicting, 'confirm');
$checks->check('a different host cannot recapture the image while a capture is active',
    $refused(static fn () => ClientCapture::confirm($secondHost, $editor, $conflicting, 'overwrite'))
    && $count('tasks') === 1);
$checks->check('the receipt is retained after completion',
    $pdo->exec('UPDATE tasks SET taskStateID = ' . (int)TaskState::getCompleteState()) !== false
    && ClientCapture::confirm(new Host(1), $user, $token, 'overwrite') === $result
    && $count('tasks') === 1 && ClientCapture::taskReceipt($taskID) === [
        'user' => 1,
        'fingerprint' => ClientCapture::fingerprint(new Image(2)),
    ]);

$newImage = ClientCapture::draftImage('Fresh image', 'R&D + "test"', 0, 1, $user);
$token = ClientCapture::prepare(new Host(1), $user, ClientCapture::selection($newImage, 1));
$checks->check('a new-image summary has no side effects', $count('images') === 2);
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$start = static function () use ($database, $token): array {
    $worker = proc_open([PHP_BINARY, __FILE__, 'confirm', $database, $token], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => STDERR,
    ], $pipes);
    if (!is_resource($worker)) {
        throw new \RuntimeException('Could not start a parallel test worker');
    }
    return [$worker, $pipes[1]];
};
$finish = static function (array $worker): array {
    [$process, $out] = $worker;
    $response = (string)stream_get_contents($out);
    fclose($out);
    return [proc_close($process), json_decode($response, true)];
};
$first = $start();
$second = $start();
[$firstStatus, $result] = $finish($first);
[$secondStatus, $reply] = $finish($second);
$checks->check('new image, description and capture task commit together exactly once',
    $firstStatus === 0 && $secondStatus === 0 && $result === $reply
    && (int)($result['task'] ?? 0) > 0 && $count('images') === 3 && $count('tasks') === 2
    && ClientCapture::confirm(new Host(1), $user, $token, 'confirm') === $result
    && $pdo->query("SELECT imageDesc FROM images WHERE imageName = 'Fresh image'")->fetchColumn() === 'R&D + "test"'
    && (int)$pdo->query("SELECT imageDetectOS FROM images WHERE imageName = 'Fresh image'")->fetchColumn() === 1
    && $pdo->query("SELECT imageOSID FROM images WHERE imageName = 'Fresh image'")->fetchColumn() === null
    && $hostID() === 1);
$freshTaskID = (int)($result['task'] ?? 0);
$freshImageID = (int)$pdo->query("SELECT imageID FROM images WHERE imageName = 'Fresh image'")->fetchColumn();
$freshImage = new Image($freshImageID);
$checks->check('an unpopulated definition is awaiting data and cannot be deployed',
    (int)$freshImage->get('dataState') === ImagingEngine::DATA_AWAITING
    && (int)$freshImage->get('generation') === 0
    && ImagingEngine::dataRefusal($freshImage, false) !== ''
    && ImagingEngine::dataRefusal($freshImage, true) === ''
    && $refused(static fn () => BootPin::issueForImage($freshImageID, 1)));

$menu = (new \ReflectionClass(IpxeBootMenu::class))->newInstanceWithoutConstructor();
FogTestHarness::setStatic('FOGBase', 'Host', new Host(1));
ob_start();
try {
    $menu->printImageList(1);
    $deployMenu = (string)ob_get_contents();
} finally {
    ob_end_clean();
}
$checks->check('the PXE deploy menu lists a configured image but hides the empty definition',
    strpos($deployMenu, 'item image1 Assigned (1)') !== false
    && strpos($deployMenu, 'item image' . $freshImageID . ' ') === false);

// This is the transition the native error endpoint uses when FOS reports cancel.
$markFailed = new \ReflectionMethod(TaskError::class, '_markFailed');
if (PHP_VERSION_ID < 80100) {
    $markFailed->setAccessible(true);
}
$checks->check('the FOS failure releases the host while retaining the empty definition and receipt',
    true === $markFailed->invoke(null, new Task($freshTaskID))
    && (int)(new Task($freshTaskID))->get('stateID') === TaskState::getFailedState()
    && !(new Host(1))->get('task')->isValid()
    && ClientCapture::confirm(new Host(1), $user, $token, 'confirm') === $result
    && (int)(new Image($freshImageID))->get('dataState') === ImagingEngine::DATA_AWAITING
    && $pdo->query("SELECT imageOSID FROM images WHERE imageName = 'Fresh image'")->fetchColumn() === null
    && $hostID() === 1
    && (int)(new Image(2))->get('generation') === 1);
foreach (['Fresh image', 'Fresh + image'] as $name) {
    $duplicate = ClientCapture::draftImage($name, '', 50, 1, $user);
    $token = ClientCapture::prepare(new Host(1), $user, ClientCapture::selection($duplicate, 1));
    $checks->check("name or generated path conflict for $name creates neither image nor task",
        $refused(static fn () => ClientCapture::confirm(new Host(1), $user, $token, 'confirm'))
        && $count('images') === 3 && $count('tasks') === 2);
}
$blank = ClientCapture::draftImage('Rollback image', '', 50, 1, $user);
$token = ClientCapture::prepare(new Host(1), $user, ClientCapture::selection($blank, 1));
$pdo->exec('DELETE FROM taskTypes WHERE ttID = ' . TaskType::CAPTURE);
$checks->check('a failed task rolls back the newly inserted image',
    $refused(static fn () => ClientCapture::confirm(new Host(1), $user, $token, 'confirm'))
    && $count('images') === 3 && $count('tasks') === 2);

$pdo->exec("INSERT INTO taskTypes (ttID,ttName,ttIcon,ttType,ttIsAccess) VALUES (2,'Capture','capture','up','host')");
$retry = ClientCapture::prepare(new Host(1), $user, ClientCapture::selection(new Image($freshImageID)));
ClientCapture::confirm(new Host(1), $user, $retry, 'confirm');
$retried = ClientCapture::confirm(new Host(1), $user, $retry, 'overwrite');
$retryTaskID = (int)($retried['task'] ?? 0);
$checks->check('a new confirmation retries the same definition without assigning it to the host',
    $retryTaskID > 0 && $retryTaskID !== $freshTaskID
    && (int)(new Task($retryTaskID))->get('imageID') === $freshImageID
    && $count('images') === 3 && $count('tasks') === 3 && $hostID() === 1);
$checks->check('repeating the old failure cannot end the new capture',
    false === $markFailed->invoke(null, new Task($freshTaskID))
    && (int)(new Host(1))->get('task')->get('id') === $retryTaskID);

$checks->finish();
