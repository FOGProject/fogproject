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
    $link = directoryTestPdo();
    if ('1' === getenv('FOG_BULK_SHORT_WAIT')) {
        $link->exec('SET SESSION innodb_lock_wait_timeout = 1');
    }
    directoryTestBindPdodb($link);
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
            // A reachable server only where a case reads the file removals.
            return '1' === getenv('FOG_BULK_SSH');
        }

        public function exists($path): bool
        {
            return true;
        }

        public function unlinkFile($path): void
        {
            error_log('bulk-form boot-file unlink ' . basename($path));
        }

        public function __call($name, $arguments)
        {
            return false;
        }
    });
    // A plugin's view of a cancel: the event, with no core listener.
    FogTestHarness::getStatic('FOGBase', 'EventManager')->register(
        'TASK_CANCELED',
        new class extends \FOG\Base\Event {
            public $active = true;

            public function onEvent($event, $data)
            {
                error_log('bulk-form TASK_CANCELED ' . (int)$data['Task']->get('id'));
            }
        }
    );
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

$post = static function (array $fields = [], bool $hideImage = false, int $storageFault = 0, array $route = ['sub' => 'deployMulti'], bool $ssh = false, bool $shortWait = false): array {
    return webPageFormPost(__FILE__, ['node' => 'host', 'type' => 1] + $route, $fields, [
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
        'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
        'FOG_DIRECTORY_TEST_DB' => (string)getenv('FOG_DIRECTORY_TEST_DB'),
        'FOG_BULK_HIDE_IMAGE' => $hideImage ? '1' : '0',
        'FOG_BULK_STORAGE_FAULT' => (string)$storageFault,
        'FOG_BULK_SSH' => $ssh ? '1' : '0',
        'FOG_BULK_SHORT_WAIT' => $shortWait ? '1' : '0',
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
    $checks, $tasks, $sources, $archives, &$originalArchives, $holds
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

$reset = static function () use ($db): void {
    $db->exec('DELETE FROM imageDeploySources');
    $db->exec('DELETE FROM tasks');
};
$detail = static function (array $result): string {
    return $result['status'] . ' ' . substr($result['body'], 0, 240) . ' ' . substr($result['log'], -600);
};
$reset();
// An archived deploy takes the same path, so it updates firmware first too (#3147).
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_FIRMWARE_WITH_DEPLOY', 'before')");
$result = $post($archiveForm);
$checks->check('FOG_FIRMWARE_WITH_DEPLOY before flags each archived deploy; got ' . $detail($result),
    201 === $result['status'] && 2 === (int)$db->query("SELECT COUNT(*) FROM tasks
        WHERE taskArchiveGeneration = 0 AND taskFirmwareFirst = '1' AND taskFirmwareBySetting = 1")->fetchColumn());
$db->exec("DELETE FROM globalSettings WHERE settingKey = 'FOG_FIRMWARE_WITH_DEPLOY'");
$reset();

// A checkout locks the host before the task (#3436), so an archived deploy
// must do the same. Another process holds the host here. The log table is
// MyISAM: a row in it survives the rollback.
$db->exec('CREATE TABLE task_touch (id INT) ENGINE=MyISAM');
$db->exec('CREATE TRIGGER task_touch_insert BEFORE INSERT ON tasks FOR EACH ROW INSERT INTO task_touch VALUES (1)');
$rival = directoryTestPdo();
try {
    foreach ([
        'bulk form, host lock' => static fn (): array => $post($archiveForm, false, 0, ['sub' => 'deployMulti'], false, true),
        'single form, host lock' => static fn (): array => $post(
            ['scheduleType' => 'instant', 'archiveImageID' => 10, 'archiveGeneration' => 'archive:0'],
            false,
            0,
            ['sub' => 'deploy', 'id' => 101],
            false,
            true
        ),
    ] as $name => $deploy) {
        $rival->beginTransaction();
        $rival->query('SELECT hostID FROM hosts WHERE hostID IN (101, 102, 103) FOR UPDATE')->fetchAll();
        $result = $deploy();
        $rival->rollBack();
        $touched = (int)$db->query('SELECT COUNT(*) FROM task_touch')->fetchColumn();
        $checks->check("$name: it waits for the host before it writes a task; touched $touched, got " . $result['status'],
            500 === $result['status'] && 0 === $touched);
        $checks->check("$name: the lock timeout does not show its SQL; got " . substr($result['body'], 0, 200),
            false === strpos($result['body'], 'SQLSTATE'));
        $result = $deploy();
        $checks->check("$name: it deploys when the host is free; got " . $result['status'] . ' ' . substr($result['body'], 0, 200),
            201 === $result['status'] && 0 < (int)$db->query('SELECT COUNT(*) FROM task_touch')->fetchColumn());
        $db->exec('DELETE FROM task_touch');
        $reset();
    }
} finally {
    $db->exec('DROP TRIGGER task_touch_insert');
    $db->exec('DROP TABLE task_touch');
}

// A queued inventory task is canceled by the deploy. Its event and its boot
// file removal wait for the commit of the whole batch (#3402).
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (10, 'Inventory', 'search')");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime)
    VALUES (899, 'queued inventory', 101, 1, 10, NOW()), (900, 'pre-existing deployment', 102, 1, 1, NOW())");
$before = $tasks();
$result = $post($archiveForm, false, 0, ['sub' => 'deployMulti'], true);
$denied('refused batch with a queued inventory task on the first host', $result, 400, 'bulk-form-b:', $before);
$checks->check('a refused batch sends no TASK_CANCELED; got ' . $detail($result),
    false === strpos($result['log'], 'bulk-form TASK_CANCELED'));
$checks->check('a refused batch removes no boot file; got ' . $detail($result),
    false === strpos($result['log'], 'bulk-form boot-file unlink'));
$db->exec('DELETE FROM tasks WHERE taskID = 900');
$result = $post($archiveForm, false, 0, ['sub' => 'deployMulti'], true);
$checks->check('an accepted batch cancels the inventory task; got ' . $detail($result),
    201 === $result['status'] && 5 === (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = 899')->fetchColumn());
$checks->check('an accepted batch sends TASK_CANCELED once; got ' . $detail($result),
    1 === substr_count($result['log'], 'bulk-form TASK_CANCELED 899'));
// The removal comes before the connection that writes the new files, so it
// cannot delete one of them.
$removed = strpos($result['log'], 'bulk-form boot-file unlink 01-02-00-00-00-00-01');
$written = strrpos($result['log'], 'bulk-form boot-file connect');
$checks->check('an accepted batch removes the boot file, before the new files are written; got ' . $detail($result),
    false !== $removed && 2 === substr_count($result['log'], 'bulk-form boot-file connect') && $removed < $written);

// The single-host form.
$reset();
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime)
    VALUES (899, 'queued inventory', 101, 1, 10, NOW())");
$result = $post(['scheduleType' => 'instant', 'archiveImageID' => 10, 'archiveGeneration' => 'archive:0'], false, 0,
    ['sub' => 'deploy', 'id' => 101], true);
$removed = strpos($result['log'], 'bulk-form boot-file unlink 01-02-00-00-00-00-01');
$written = strrpos($result['log'], 'bulk-form boot-file connect');
$checks->check('single host: the event is sent and the boot file is removed before the new one is written; got '
    . $detail($result),
    201 === $result['status'] && 1 === substr_count($result['log'], 'bulk-form TASK_CANCELED 899')
    && false !== $removed && 2 === substr_count($result['log'], 'bulk-form boot-file connect') && $removed < $written);
$reset();

// The architecture of the generation, not of the current image (#3402).
// Generation 3 is arm64, 4 is x86_64, 5 recorded no architecture, and 2 has a
// snapshot from before the architecture was recorded.
$db->exec("INSERT INTO architectures (archID, archName) VALUES (1, 'x86_64'), (2, 'arm64')");
$db->exec('UPDATE hosts SET hostArchID = 1 WHERE hostID IN (101, 102)');
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings) VALUES
    (16, 10, 3, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1,\"archID\":2}'),
    (17, 10, 4, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1,\"archID\":1}'),
    (18, 10, 5, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1,\"archID\":null}'),
    (19, 10, 6, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1,\"archID\":99}'),
    (20, 10, 7, 1, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1,\"archID\":0}'),
    (21, 10, 8, 1, 'archived', '{\"engine\":\"wim\",\"imageTypeID\":1}'),
    (22, 10, 9, 1, 'archived', '{\"engine\":')");
$originalArchives = $archives();
// No form offers these two (#3718). A posted value is still refused.
$denied('single host: a WIM generation', $single(['archiveGeneration' => 'archive:8']),
    400, 'does not support native unicast deployment');
$denied('single host: a generation whose settings cannot be read', $single(['archiveGeneration' => 'archive:9']),
    500, 'Syntax error');
$currentArch = static function (int $arch) use ($db): void {
    $db->exec('UPDATE images SET imageArchID = ' . $arch . ' WHERE imageID = 10');
};
$accepted = static function (string $name, array $result) use ($checks, $detail, $reset): void {
    $checks->check($name . '; got ' . $detail($result), 201 === $result['status']);
    $reset();
};

$currentArch(1);
$denied('single host: an arm64 generation while the current image is x86_64',
    $single(['archiveGeneration' => 'archive:3']), 400, 'not compatible');
// A wrong acceptance above must not decide the next case.
$reset();
$denied('bulk: an arm64 generation while the current image is x86_64',
    $post(['archiveGeneration' => 'archive:3'] + $archiveForm), 400, 'not compatible');
$reset();
$accepted('a snapshot without an architecture follows a compatible current image',
    $single(['archiveGeneration' => 'archive:2']));
// The image is WIM now, and there is no WinPE media. FOS deploys the archived
// Partclone generation, so no media is needed (#3973).
$db->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 10");
$accepted('single host: a Partclone generation of an image that is WIM now',
    $single(['archiveGeneration' => 'archive:2']));
$accepted('bulk: a Partclone generation of an image that is WIM now',
    $post(['archiveGeneration' => 'archive:2'] + $archiveForm));
$db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
$currentArch(2);
$accepted('single host: an x86_64 generation while the current image is arm64',
    $single(['archiveGeneration' => 'archive:4']));
$accepted('bulk: an x86_64 generation while the current image is arm64',
    $post(['archiveGeneration' => 'archive:4'] + $archiveForm));
$accepted('a recorded unknown architecture is allowed', $single(['archiveGeneration' => 'archive:5']));
$accepted('a recorded architecture of 0 is allowed', $single(['archiveGeneration' => 'archive:7']));
$denied('single host: a recorded architecture whose row is gone',
    $single(['archiveGeneration' => 'archive:6']), 400, '(ID 99) cannot be read');
$reset();
$denied('bulk: a recorded architecture whose row is gone',
    $post(['archiveGeneration' => 'archive:6'] + $archiveForm), 400, '(ID 99) cannot be read');
$reset();
$denied('a snapshot without an architecture follows an incompatible current image',
    $single(['archiveGeneration' => 'archive:2']), 400, 'not compatible');
$reset();
$currentArch(0);

// An unavailable historical store refuses the deploy. A change to Current
// does not change the root of a legacy archived generation. The user of this
// test may not see the storage node, so the text has no path (#4423).
$db->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)
    VALUES (7, 1, '/pool', '/pool', 0, 'abcd-7551')");
$db->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (10, 1, 7, 0)');
$db->exec('UPDATE imageArchive SET iaPathID = 7 WHERE iaID = 12');
$originalArchives = $archives();
$denied('single host: a disabled archive pool', $single(['archiveGeneration' => 'archive:0']),
    400, 'The storage pool of the archived image is unavailable');
$reset();
$denied('bulk: a disabled archive pool', $post($archiveForm), 400, 'The storage pool of the archived image is unavailable');
$reset();
$db->exec('UPDATE imageArchive SET iaPathID = NULL WHERE iaID = 12');
$originalArchives = $archives();
$legacyRoot = (string)$db->query('SELECT ngmRootPath FROM nfsGroupMembers WHERE ngmID = 1')->fetchColumn();
$result = $single(['archiveGeneration' => 'archive:0']);
$checks->check('single host: a disabled Current pool leaves the archive on its legacy root; got ' . $detail($result),
    201 === $result['status'] && [$legacyRoot] === array_column($sources(), 'idsRoot'));
$reset();
$db->exec('UPDATE storageNodePaths SET snpEnabled = 1');
$db->exec('UPDATE imageOnNode SET ionMoving = 1');
$result = $post($archiveForm);
$checks->check('bulk: a moving Current pool leaves both deployments on the archive root; got ' . $detail($result),
    201 === $result['status'] && [$legacyRoot, $legacyRoot] === array_column($sources(), 'idsRoot'));
$reset();
$db->exec('DELETE FROM imageOnNode');
$db->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
try {
    $denied('single host: a database fault while the storage path is read',
        $single(['archiveGeneration' => 'archive:0']), 500, 'Failed to create task');
} finally {
    $db->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
}
$reset();

// The bulk cancel an image delete makes inside its transaction, and a cancel
// whose plugin listener fails (#3402). In this process, with no web request.
$bootFiles = new class {
    public $username;
    public $password;
    public $host;
    /** @var string[] */
    private $removed = [];

    /**
     * The boot files removed since the last call.
     *
     * @phpstan-impure
     *
     * @return string[]
     */
    public function take(): array
    {
        $removed = $this->removed;
        $this->removed = [];
        return $removed;
    }

    public function connect(): bool
    {
        return true;
    }

    public function exists($path): bool
    {
        return true;
    }

    public function unlinkFile($path): void
    {
        $this->removed[] = basename($path);
    }

    public function disconnect(): void
    {
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $bootFiles);
/** @var \FOG\Db\PDODB $link */
$link = FogTestHarness::getStatic('FOGBase', 'DB');
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime)
    VALUES (950, 'bulk cancel', 101, 1, 10, NOW()), (951, 'listener cancel', 102, 1, 10, NOW())");
$state = static function (int $taskID) use ($db): int {
    return (int)$db->query('SELECT taskStateID FROM tasks WHERE taskID = ' . $taskID)->fetchColumn();
};
try {
    $link->transaction(static function (): void {
        (new \FOG\Managers\TaskManager())->cancel([950]);
        throw new \RuntimeException('refused later');
    });
} catch (\RuntimeException $e) {
}
$removed = $bootFiles->take();
$checks->check('a bulk cancel that rolls back removes no boot file; got ' . json_encode($removed),
    1 === $state(950) && [] === $removed);
$early = $link->transaction(static function () use ($bootFiles): array {
    (new \FOG\Managers\TaskManager())->cancel([950]);
    return $bootFiles->take();
});
$removed = $bootFiles->take();
$checks->check('a bulk cancel that commits removes the boot file after the commit; got ' . json_encode([$early, $removed]),
    5 === $state(950) && [] === $early && ['01-02-00-00-00-00-01'] === $removed);
FogTestHarness::getStatic('FOGBase', 'EventManager')->register(
    'TASK_CANCELED',
    new class extends \FOG\Base\Event {
        public $active = true;

        public function onEvent($event, $data)
        {
            throw new \TypeError('a listener that fails');
        }
    }
);
$failure = '';
try {
    (new \FOG\Items\Task(951))->cancel();
} catch (\TypeError $e) {
    $failure = $e->getMessage();
}
$removed = $bootFiles->take();
$checks->check('a failing cancel listener does not keep the boot file; got ' . json_encode($removed),
    'a listener that fails' === $failure && 5 === $state(951) && ['01-02-00-00-00-00-02'] === $removed);
$checks->finish();
