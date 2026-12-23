<?php
/**
 * An archived generation chosen in each multicast form: the host's, the
 * group's and the named session's, against a disposable MySQL database.
 * The form enters through php-cgi and the real page dispatcher. No sender,
 * worker, client, Wake-on-LAN or remote storage service is started.
 */

use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/web-page-form-cgi.php';
require_once __DIR__ . '/lib/node-report-rig.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archived multicast form POST: FOG_TEST_DSN not set\n";
    exit(0);
}

$offline = static function (): void {
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
        public function isAvailable($ip, $timeout = 1, $port = -1): array
        {
            return [true];
        }
    });
};

if ('cgi-fcgi' === PHP_SAPI) {
    require_once __DIR__ . '/lib/directory-db-connect.php';
    if (!preg_match('/^fog_nodereport_mc_form_[0-9]+$/D', directoryTestDatabase())) {
        throw new \RuntimeException('Expected the parent multicast-form fixture database');
    }
    FogTestHarness::boot('mc-form-child');
    directoryTestBindPdodb(directoryTestPdo());
    $offline();
    // Keep best-effort boot-file publication local to the test process.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
        public $username;
        public $password;
        public $host;

        public function connect(): bool
        {
            return false;
        }
    });
    $GLOBALS['tab'] = filter_input(INPUT_GET, 'tab');
    webPageFormDispatch(new User(2), [
        'host.view', 'host.task', 'group.view', 'group.task', 'image.view', 'image.edit', 'image.task', 'tasktype.8',
    ]);
    exit;
}

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('archived multicast form POST');
    echo "SKIP archived multicast form POST: php-cgi not available\n";
    exit(0);
}

$db = nodeReportRigOpen('mc_form');
$checks = new FogChecks();
$db->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'multicast-operator', 'fixture')");
$db->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'Fixture site')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 2)');
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES
    (101, 'mc-form-a', 10), (102, 'mc-form-b', 10), (103, 'mc-form-c', 10)");
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES
    (101, '02:00:00:00:01:01', '1'), (102, '02:00:00:00:01:02', '1'), (103, '02:00:00:00:01:03', '1')");
$db->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (10, 101), (10, 102), (10, 103)');
$db->exec("INSERT INTO `groups` (groupID, groupName) VALUES (5, 'mc-form-group')");
$db->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (102, 5), (103, 5)');
$db->exec('INSERT INTO siteGroupMembers (sgmSiteID, sgmGroupID) VALUES (10, 5)');
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
nodeReportRigNode($db, 1, 1, true, '192.0.2.1');
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1');
nodeReportRigImage($db, 10, 4);
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
$db->exec('UPDATE images SET imageOSID = 1, imageTypeID = 1');
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1)');
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'mc-form'),
    ('FOG_MULTICAST_MAX_SESSIONS', '64'), ('FOG_UDPCAST_STARTINGPORT', '63100'), ('FOG_UDPCAST_MAXWAIT', '10')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES (8, 'Multi-Cast', 'share-alt', 'type=down mc=yes')");
$db->exec("INSERT INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', 'queued', 1, 'queued')");
// iaBytes is what the archive added to the chunk store, not the image size.
$db->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState, iaBytes, iaCreated, iaLabel, iaCaptureSettings) VALUES
    (12, 10, 0, 1, 'archived', 77, '2026-01-02 03:04:05', 'spring build', '{\"engine\":\"partclone\",\"imageTypeID\":1}'),
    (13, 10, 1, 1, 'archived', 88, '2026-02-03 04:05:06', '', '{\"engine\":\"partclone\",\"imageTypeID\":1}')");
$file = $db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
    VALUES (10, 0, ?, ?, ?, NOW())');
$file->execute(['d1.partitions', 1048576, hash('sha256', 'a')]);
$file->execute(['d1p1.img', 2097152, hash('sha256', 'b')]);

// The option text.
$offline();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['*']]);
preg_match('/data-multicast-generations="([^"]*)"/', ImageManagement::multicastGenerationSelect(), $found);
$labels = json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true)[10] ?? [];
$checks->check('the option names the date, the size of the files, the label and the status; got ' . json_encode($labels),
    'Archived generation 0 · 2026-01-02 03:04:05 · 3.00 MiB · spring build · Checked against: capture manifest'
        === preg_replace('/ \(settings not recorded\)/', '', $labels['archive:0']['label'] ?? '')
    && false === ($labels['archive:0']['disabled'] ?? null));
$checks->check('a generation with no manifest is disabled and says why',
    'Archived generation 1 · 2026-02-03 04:05:06 · Unavailable: multicast needs a capture manifest'
        === preg_replace('/ \(settings not recorded\)/', '', $labels['archive:1']['label'] ?? '')
    && true === ($labels['archive:1']['disabled'] ?? null));
$select = new \ReflectionMethod(HostManagement::class, 'multicastArchiveSelect');
$select->setAccessible(true);
$html = (string)$select->invoke(null, 10);
$checks->check("the host's Multi-Cast form disables the same option, and no other; got $html",
    1 === substr_count($html, ' disabled')
    && 1 === preg_match('#<option value="archive:1" disabled [^>]*>Archived generation 1 · Unavailable: multicast needs a capture manifest</option>#', $html)
    && 1 === preg_match('#<option value="archive:0" data-label#', $html));
$checks->check("the host's form uses it for a Multi-Cast only", 1 === preg_match(
    '/\$TaskType->isMulticast\s+\? self::multicastArchiveSelect\(\(int\)\$image->get\(\'id\'\)\)\s+: self::selectForm\(/',
    (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/HostManagement.php')
));

$post = static function (array $route, array $fields): array {
    return webPageFormPost(__FILE__, $route, $fields, [
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
        'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
        'FOG_DIRECTORY_TEST_DB' => (string)getenv('FOG_DIRECTORY_TEST_DB'),
    ]);
};
$forms = [
    'host form' => static function (string $generation) use ($post): array {
        return $post(['node' => 'host', 'sub' => 'deploy', 'id' => 101, 'type' => 8], [
            'scheduleType' => 'instant', 'archiveImageID' => 10, 'archiveGeneration' => $generation,
        ]);
    },
    'group form' => static function (string $generation) use ($post): array {
        return $post(['node' => 'group', 'sub' => 'deploy', 'id' => 5, 'type' => 8], [
            'scheduleType' => 'instant', 'image' => 10, 'archiveGeneration' => $generation,
        ]);
    },
    'named session form' => static function (string $generation) use ($post): array {
        return $post(['node' => 'image', 'sub' => 'multicast', 'tab' => 'session-create'], [
            'sessionname' => 'spring lab', 'image' => 10, 'sessioncount' => 2, 'sessiontimeout' => 5,
            'archiveGeneration' => $generation,
        ]);
    },
];
$told = static function (array $result): string {
    return '; got ' . $result['status'] . ' ' . substr($result['body'], 0, 240) . ' ' . substr($result['log'], -400);
};
$written = static function () use ($db): string {
    return implode(',', $db->query('SELECT (SELECT COUNT(*) FROM multicastSessions), (SELECT COUNT(*) FROM tasks),
        (SELECT COUNT(*) FROM imageDeploySources)')->fetch(\PDO::FETCH_NUM));
};
$clear = static function () use ($db): void {
    foreach (['imageDeploySources', 'multicastSessionsAssoc', 'tasks', 'multicastSessions'] as $table) {
        $db->exec("DELETE FROM $table");
    }
};
$taskCount = ['host form' => 1, 'group form' => 2, 'named session form' => 0];
foreach ($forms as $name => $form) {
    $result = $form('archive:9');
    $checks->check("$name: a generation that is not archived is refused with 400" . $told($result),
        400 === $result['status'] && '0,0,0' === $written());
    $result = $form('archive:1');
    $checks->check("$name: a generation with no manifest is refused with 400" . $told($result),
        400 === $result['status'] && '0,0,0' === $written());
    $result = $form('current');
    $checks->check("$name: Current is accepted and holds no source" . $told($result) . ' ' . $written(),
        201 === $result['status'] && '1,' . $taskCount[$name] . ',0' === $written());
    $clear();

    // The path read fails in the database: a server fault, and no write.
    $db->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
    try {
        $result = $form('archive:0');
    } finally {
        $db->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
    }
    $checks->check("$name: a database fault answers 500 and writes nothing" . $told($result) . ' ' . $written(),
        500 === $result['status'] && '0,0,0' === $written());
    $clear();

    $result = $form('archive:0');
    $checks->check("$name: a generation is accepted" . $told($result), 201 === $result['status']);
    $checks->check("$name: one session holds one source for the generation, on the group master",
        1 === (int)$db->query("SELECT COUNT(*) FROM multicastSessions JOIN imageDeploySources
            ON idsOwnerType = 'session' AND idsOwnerID = msID
            WHERE msArchiveGeneration = 0 AND msNodeID = 1 AND msState = 1 AND idsArchiveID = 12 AND idsState = 'preparing'")->fetchColumn()
        && $written() === '1,' . $taskCount[$name] . ',1');
    $checks->check("$name: every task is linked to the session",
        $taskCount[$name] === (int)$db->query('SELECT COUNT(*) FROM tasks JOIN multicastSessions ON msID = taskMulticastSessionID
            WHERE taskTypeID = 8 AND taskImageID = 10')->fetchColumn());
    $clear();
}

// The engine recorded with the generation decides, not the Current one.
$db->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings) VALUES
    (10, 20, 1, 'archived', '{\"engine\":\"wim\",\"imageTypeID\":1}')");
$db->exec("INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
    VALUES (10, 20, 'a.wim', 1, REPEAT('a', 64), NOW())");
foreach ($forms as $name => $form) {
    $result = $form('archive:20');
    $checks->check("$name: a WIM generation is refused with 400 when Current is Partclone" . $told($result),
        400 === $result['status'] && false !== strpos($result['body'], 'unavailable for native multicast') && '0,0,0' === $written());
    $db->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 10");
    $result = $form('archive:0');
    $checks->check("$name: a Partclone generation is accepted when Current is WIM" . $told($result) . ' ' . $written(),
        201 === $result['status'] && '1,' . $taskCount[$name] . ',1' === $written());
    $clear();
    $result = $form('current');
    $checks->check("$name: Current is refused with 400 when it is WIM" . $told($result),
        400 === $result['status'] && false !== strpos($result['body'], 'WIM images do not support multicast') && '0,0,0' === $written());
    $db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
}
// Refusals a user can cause that are not about the archive.
$result = $post(['node' => 'host', 'sub' => 'deploy', 'id' => 101, 'type' => 8], [
    'scheduleType' => 'instant', 'archiveImageID' => 10, 'archiveGeneration' => 'archive:0', 'diskselect' => '1',
]);
$checks->check('host form: a choice that Multi-Cast does not have is refused with 400' . $told($result),
    400 === $result['status'] && false !== strpos($result['body'], 'single-host unicast Deploy') && '0,0,0' === $written());
$db->exec("UPDATE globalSettings SET settingValue = '1' WHERE settingKey = 'FOG_MULTICAST_MAX_SESSIONS'");
$db->exec("INSERT INTO multicastSessions (msName, msState, msImage, msNFSGroupID, msBasePort) VALUES ('busy', 1, 10, 1, 63100)");
foreach ($forms as $name => $form) {
    $result = $form('archive:0');
    $checks->check("$name: a server at its session limit answers 400" . $told($result),
        400 === $result['status'] && false !== strpos($result['body'], 'only configured to run') && '1,0,0' === $written());
}
$db->exec("UPDATE globalSettings SET settingValue = '64' WHERE settingKey = 'FOG_MULTICAST_MAX_SESSIONS'");
$clear();

// The architecture recorded with the generation decides, not the current
// image's. Generation 2 is arm64, 3 is x86_64, 4 is a recorded unknown and 5
// was recorded before the key existed. 6 names a row that is gone, 7 is 0.
$db->exec("INSERT INTO architectures (archID, archName) VALUES (1, 'x86_64'), (2, 'arm64')");
$db->exec('UPDATE hosts SET hostArchID = 1');
foreach ([2 => ',"archID":2', 3 => ',"archID":1', 4 => ',"archID":null', 5 => '', 6 => ',"archID":99', 7 => ',"archID":0'] as $generation => $arch) {
    $db->prepare("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings) VALUES (10, ?, 1, 'archived', ?)")
        ->execute([$generation, '{"engine":"partclone","imageTypeID":1' . $arch . '}']);
    $db->prepare('INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
        VALUES (10, ?, ?, 1, ?, NOW())')->execute([$generation, 'd1.partitions', hash('sha256', 'a')]);
}
// A queued snapin of an earlier task: a refused deploy must not cancel it.
$db->exec("INSERT INTO snapins (sID, sName, sFilePath) VALUES (1, 'left over', 'left.sh')");
$db->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (1, 101, 1), (2, 102, 1)');
$db->exec('INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES (1, 1, 1, 1), (2, 2, 1, 1)');
$queuedSnapins = static function () use ($db): int {
    return (int)$db->query('SELECT COUNT(*) FROM snapinTasks WHERE stState = 1')->fetchColumn();
};
foreach (['host form', 'group form'] as $name) {
    $db->exec('UPDATE images SET imageArchID = 1');
    $result = $forms[$name]('archive:2');
    $checks->check("$name: an arm64 generation is refused when Current is x86_64, and nothing is canceled or written" . $told($result),
        400 === $result['status'] && false !== strpos($result['body'], 'image is arm64, host is x86_64')
        && '0,0,0' === $written() && 2 === $queuedSnapins());
    $db->exec('UPDATE images SET imageArchID = 2');
    $result = $forms[$name]('archive:5');
    $checks->check("$name: a generation with no recorded key uses the arm64 Current" . $told($result),
        400 === $result['status'] && '0,0,0' === $written() && 2 === $queuedSnapins());
    $result = $forms[$name]('archive:6');
    $checks->check("$name: a generation whose architecture cannot be read is refused" . $told($result),
        400 === $result['status'] && false !== strpos($result['body'], '(ID 99) cannot be read')
        && '0,0,0' === $written() && 2 === $queuedSnapins());
    foreach ([3 => 'an x86_64', 4 => 'a recorded unknown', 7 => 'a recorded 0'] as $generation => $what) {
        $result = $forms[$name]('archive:' . $generation);
        $checks->check("$name: $what generation is accepted when Current is arm64" . $told($result),
            201 === $result['status']);
        $clear();
        $db->exec('UPDATE snapinJobs SET sjStateID = 1');
        $db->exec('UPDATE snapinTasks SET stState = 1');
    }
}
$result = $forms['group form']('current');
$checks->check('group form: Current still has no architecture check' . $told($result), 201 === $result['status']);
$clear();

// Joins of an existing archived session, by the session and by its name.
$join = static function (int $generation, bool $byName, int $currentArch) use ($db, $clear): string {
    $clear();
    $db->exec("UPDATE images SET imageArchID = $currentArch");
    $db->exec('UPDATE snapinJobs SET sjStateID = 1');
    $db->exec('UPDATE snapinTasks SET stState = 1');
    $session = (new MulticastSession())->set('name', 'joined')->set('stateID', 1)->set('nodeID', 1)
        ->set('image', 10)->set('storagegroupID', 1)->set('port', 63100)->set('sessclients', 2)
        ->set('maxwait', 600)->set('starttime', date('Y-m-d H:i:s'));
    $session->saveArchived(new StorageNode(1), $generation);
    try {
        (new Host(101))->createImagePackage(
            Route::getItem('tasktype', 8), 'joined', false, false, -1, false, 'fixture', '',
            $byName ? true : new MulticastSession($session->get('id'))
        );
        return 'joined';
    } catch (\Exception $error) {
        return $error->getMessage();
    }
};
foreach ([false => 'by session', true => 'by name'] as $byName => $how) {
    $got = $join(2, (bool)$byName, 1);
    $checks->check("a join $how of an arm64 generation is refused before any write; got $got, " . $written(),
        false !== strpos($got, 'image is arm64, host is x86_64') && '1,0,1' === $written() && 2 === $queuedSnapins());
    $got = $join(3, (bool)$byName, 2);
    $checks->check("a join $how of an x86_64 generation is accepted when Current is arm64; got $got, " . $written(),
        'joined' === $got && '1,1,1' === $written());
}
$clear();
$db->exec('UPDATE images SET imageArchID = 2');
$got = '';
try {
    (new Host(101))->createImagePackage(Route::getItem('tasktype', 8), 'nobody', false, false, -1, false, 'fixture', '', true);
} catch (\Exception $error) {
    $got = $error->getMessage();
}
$checks->check("a join by name with no archived session still checks Current; got $got",
    false !== strpos($got, 'image is arm64, host is x86_64') && '0,0,0' === $written());
$checks->finish();
