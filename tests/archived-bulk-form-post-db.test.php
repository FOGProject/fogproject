<?php
/**
 * Native host-list and single-host Unicast form admission against a disposable
 * MySQL database.
 * The form enters through php-cgi and the real page dispatcher. No worker,
 * client, Wake-on-LAN, or remote storage service is started by the fixture.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/web-page-form-cgi.php';
require_once __DIR__ . '/lib/node-report-rig.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archived bulk form POST: FOG_TEST_DSN not set\n";
    exit(0);
}

if ('cgi-fcgi' === PHP_SAPI) {
    require_once __DIR__ . '/lib/directory-db-connect.php';
    if (!preg_match('/^fog_nodereport_bulk_form_[0-9]+$/D', directoryTestDatabase())) {
        throw new \RuntimeException('Expected the parent bulk-form fixture database');
    }
    FogTestHarness::boot('bulk-form-child');
    directoryTestBindPdodb(directoryTestPdo());
    // Keep storage reachability inside the fixture. The real placement code
    // still checks the node record, image group, generation and source.
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
        public function isAvailable($ip, $timeout = 1, $port = -1): array
        {
            return [true];
        }
    });
    // Keep best-effort boot-file publication local to the test process.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
        public $username;
        public $password;
        public $host;

        public function connect(): bool
        {
            error_log('bulk-form boot-file connect');
            return false;
        }
    });
    if ('1' === getenv('FOG_BULK_HIDE_IMAGE')) {
        // Core site membership scopes the hosts. Plugins can additionally
        // scope images through this event on the real authorization path.
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function (array $scope): void {
                if ('image' === $scope['node'] && 10 === $scope['id']) {
                    $scope['allowed'] = false;
                }
            }
        );
    }
    $storageFault = (int)getenv('FOG_BULK_STORAGE_FAULT');
    if ($storageFault) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'HOST_NEW_SETTINGS',
            static function (array $context) use ($storageFault): void {
                if (102 === (int)$context['Host']->get('id')) {
                    throw new \RuntimeException('Storage selection fixture fault', $storageFault);
                }
            }
        );
    }
    webPageFormDispatch(new User(2), ['host.view', 'host.task', 'tasktype.1']);
    exit;
}

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('archived bulk form POST');
    echo "SKIP archived bulk form POST: php-cgi not available\n";
    exit(0);
}

$db = nodeReportRigOpen('bulk_form');
$checks = new FogChecks();
$db->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'bulk-operator', 'fixture')");
$db->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'Fixture site')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 2)');
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES
    (101, 'bulk-form-a', 10), (102, 'bulk-form-b', 10),
    (103, 'bulk-current-a', 10), (104, 'bulk-current-b', 11)");
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES
    (101, '02:00:00:00:00:01', '1'), (102, '02:00:00:00:00:02', '1'),
    (103, '02:00:00:00:00:03', '1'), (104, '02:00:00:00:00:04', '1')");
$db->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (10, 101), (10, 102), (10, 103), (10, 104)');
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
nodeReportRigNode($db, 1, 1, true, '192.0.2.1');
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1');
nodeReportRigImage($db, 10, 4);
nodeReportRigImage($db, 11, 6);
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES
    (1, 'Single disk', 'n'), (2, 'Multiple disk', 'mpa')");
$db->exec('UPDATE images SET imageOSID = 1');
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1), (11, 1, 1)');
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'bulk-form')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
$db->exec("INSERT INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', 'queued', 1, 'queued')");
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState) VALUES
    (12, 10, 0, 1, 'archived'), (13, 11, 0, 1, 'archived')");
// Generation 1 was captured as a multiple-disk image, generation 2 was not.
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings) VALUES
    (14, 10, 1, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":2}'),
    (15, 10, 2, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1}')");

$post = static function (array $fields = [], bool $hideImage = false, int $storageFault = 0, array $route = ['sub' => 'deployMulti']): array {
    return webPageFormPost(__FILE__, ['node' => 'host', 'type' => 1] + $route, $fields, [
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
        'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
        'FOG_DIRECTORY_TEST_DB' => (string)getenv('FOG_DIRECTORY_TEST_DB'),
        'FOG_BULK_HIDE_IMAGE' => $hideImage ? '1' : '0',
        'FOG_BULK_STORAGE_FAULT' => (string)$storageFault,
    ]);
};
$archiveForm = ['hosts' => [101, 102], 'archiveGeneration' => 'archive:0', 'archiveImageID' => 10];
$tasks = static function () use ($db): array {
    return $db->query('SELECT taskID, taskHostID, taskImageID, taskTypeID, taskStateID,
        taskArchiveGeneration, taskNFSMemberID FROM tasks ORDER BY taskHostID')->fetchAll(\PDO::FETCH_ASSOC);
};
$sources = static function () use ($db): array {
    return $db->query('SELECT * FROM imageDeploySources ORDER BY idsID')->fetchAll(\PDO::FETCH_ASSOC);
};
$archives = static function () use ($db): array {
    return $db->query('SELECT * FROM imageArchive ORDER BY iaID')->fetchAll(\PDO::FETCH_ASSOC);
};
$originalArchives = $archives();
$holds = static function (): ?array {
    /** @var \FOG\Db\PDODB $link */
    $link = FogTestHarness::getStatic('FOGBase', 'DB');
    return $link->transaction(static function (): ?array {
        return (new \FOG\Managers\ImageArchiveManager())->openDeploymentForDelete([10, 11], false);
    });
};
$denied = static function (string $name, array $result, int $status, string $reason, array $before = []) use (
    $checks, $tasks, $sources, $archives, $originalArchives, $holds
): void {
    $json = json_decode($result['body'], true);
    $checks->check($name . ' returns ' . $status . ' for the intended reason; got '
        . $result['status'] . ' ' . substr($result['body'], 0, 240) . ' ' . substr($result['log'], -400),
        $status === $result['status'] && false !== strpos((string)($json['error'] ?? ''), $reason));
    $checks->check($name . ' leaves the task, source, archive and hold state unchanged',
        $before === $tasks() && [] === $sources() && $originalArchives === $archives() && null === $holds());
};

$db->exec('UPDATE hosts SET hostPending = 1 WHERE hostID = 102');
$denied('T01 pending host in a mixed selection', $post($archiveForm), 400, 'must be registered');
$db->exec('UPDATE hosts SET hostPending = 0 WHERE hostID = 102');
$denied('T02 stale image choice', $post(['archiveImageID' => 11] + $archiveForm), 400, 'share the selected image');
$denied('T03 image denied by scope', $post($archiveForm, true), 403, 'permission');
$denied('unavailable archive generation', $post(['archiveGeneration' => 'archive:999'] + $archiveForm),
    400, 'generation');

$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime)
    VALUES (900, 'pre-existing deployment', 102, 1, 1, NOW())");
$denied('active task on the second host', $post($archiveForm), 400, 'bulk-form-b:', $tasks());
$db->exec('DELETE FROM tasks WHERE taskID = 900');

foreach ([400, 503] as $faultCode) {
    $denied("unexpected storage fault with code $faultCode", $post($archiveForm, false, $faultCode), 500, 'bulk-form-b:');
}

// Only fail when host 101 already has a Preparing source inside this
// transaction. Thus the 500 also proves the batch reached a partial write.
$db->exec("CREATE TRIGGER bulk_form_fault BEFORE INSERT ON tasks FOR EACH ROW
    BEGIN
        IF NEW.taskHostID = 102 AND EXISTS (
            SELECT 1 FROM imageDeploySources WHERE idsArchiveID = 12 AND idsState = 'preparing'
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'bulk form write fixture';
        END IF;
    END");
try {
    $denied('database write failure on the second host', $post($archiveForm), 500, 'bulk-form-b:');
} finally {
    $db->exec('DROP TRIGGER bulk_form_fault');
}

// The single-host form.
$single = static function (array $fields) use ($post): array {
    return $post($fields + ['scheduleType' => 'instant', 'archiveImageID' => 10], false, 0, ['sub' => 'deploy', 'id' => 101]);
};
$denied('single host: the form showed another image', $single(['archiveGeneration' => 'archive:0', 'archiveImageID' => 11]),
    400, 'no longer uses');
$denied('single host: the disk choice with a multiple-disk generation',
    $single(['archiveGeneration' => 'archive:1', 'diskselect' => '1']), 400, 'multiple-disk');
$db->exec('UPDATE images SET imageTypeID = 2 WHERE imageID = 10');
$result = $single(['archiveGeneration' => 'archive:2', 'diskselect' => '1']);
$checks->check('single host: a single-disk generation takes the disk choice when Current is multiple-disk; got '
    . $result['status'] . ' ' . substr($result['body'], 0, 240) . ' ' . substr($result['log'], -400),
    201 === $result['status'] && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks JOIN imageDeploySources ON idsOwnerID = taskID
        WHERE taskHostID = 101 AND taskArchiveGeneration = 2 AND taskDiskSelect = 1 AND idsArchiveID = 15')->fetchColumn());
$db->exec('UPDATE images SET imageTypeID = 1 WHERE imageID = 10');
$db->exec('DELETE FROM imageDeploySources');
$db->exec('DELETE FROM tasks');

$db->exec('UPDATE images SET imageProtect = 1 WHERE imageID = 10');
$result = $post($archiveForm);
$checks->check('an archived batch opens one boot-file connection, not one for each host',
    1 === substr_count($result['log'], 'bulk-form boot-file connect'));
$checks->check('archived deploy of a protected image responds 201; got ' . $result['status'] . ' ' . substr($result['body'], 0, 240),
    201 === $result['status']);
$checks->check('archived selection creates two task-owned Preparing sources for its exact archive',
    2 === (int)$db->query("SELECT COUNT(*) FROM imageDeploySources s JOIN tasks t ON s.idsOwnerID = t.taskID
        WHERE s.idsOwnerType = 'task' AND s.idsArchiveID = 12 AND s.idsState = 'preparing'
          AND t.taskHostID IN (101, 102) AND t.taskImageID = 10 AND t.taskArchiveGeneration = 0 AND t.taskNFSMemberID = 1"
    )->fetchColumn() && 2 === count($tasks()) && 2 === count($sources()) && null !== $holds());

$archiveSources = $sources();
$result = $post(['hosts' => [103, 104], 'archiveGeneration' => 'current']);
$checks->check('Current selection responds 201; got ' . $result['status'] . ' ' . substr($result['body'], 0, 240),
    201 === $result['status']);
$checks->check('Current deploys the separate assigned images with no archive binding or new source',
    2 === (int)$db->query('SELECT COUNT(*) FROM tasks
        WHERE ((taskHostID = 103 AND taskImageID = 10) OR (taskHostID = 104 AND taskImageID = 11))
          AND taskTypeID = 1 AND taskArchiveGeneration IS NULL')->fetchColumn()
    && 4 === count($tasks()) && $archiveSources === $sources() && $originalArchives === $archives());
$checks->finish();
