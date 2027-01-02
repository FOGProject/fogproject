<?php
/**
 * An archived generation chosen in each multicast form: the host's, the
 * group's and the named session's, against a disposable MySQL database.
 * The form enters through php-cgi and the real page dispatcher. No sender,
 * worker, client, Wake-on-LAN or remote storage service is started.
 */

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\IpxeBootMenu;
use FOG\Boot\IpxeForm;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Router\Route;
use FOG\Router\RouteTasking;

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
        public function process(): array
        {
            return [];
        }
    });
};

// The port lock is server-wide, so holding it would stop the tests that run
// beside this one. This connection never gets it instead.
$busyLock = static function (): \PDO {
    return new class (
        directoryTestDsn(),
        false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
        (string)getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]
    ) extends \PDO {
        #[\ReturnTypeWillChange]
        public function prepare($query, $options = [])
        {
            return parent::prepare(str_replace('GET_LOCK(:name, :wait)', ':name = :wait', $query), $options);
        }
    };
};

if ('cgi-fcgi' === PHP_SAPI) {
    require_once __DIR__ . '/lib/directory-db-connect.php';
    if (!preg_match('/^fog_nodereport_mc_form_[0-9]+$/D', directoryTestDatabase())) {
        throw new \RuntimeException('Expected the parent multicast-form fixture database');
    }
    FogTestHarness::boot('mc-form-child');
    if ('1' === (string)getenv('MC_FORM_LOCK_BUSY')) {
        directoryTestBindPdodb($busyLock());
    } else {
        $link = directoryTestPdo();
        if ('1' === (string)getenv('MC_FORM_SHORT_WAIT')) {
            $link->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }
        directoryTestBindPdodb($link);
    }
    $hidden = (int)getenv('MC_FORM_HIDE_IMAGE');
    if ($hidden > 0) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function (array $args) use ($hidden): void {
                if ('image' === $args['node'] && $hidden === (int)$args['id']) {
                    $args['allowed'] = false;
                }
            }
        );
    }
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
    webPageFormDispatch(new User(2), '1' === (string)getenv('MC_FORM_FULL_ACCESS') ? ['*'] : [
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

// What the child's fixture adds: a busy lock, or an image out of scope.
$fixture = [];
$post = static function (array $route, array $fields) use (&$fixture): array {
    return webPageFormPost(__FILE__, $route, $fields, $fixture + [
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

// With the conflict report (#4015) the same writes run under one guard.
foreach (['host form' => ['node' => 'host', 'id' => 101], 'group form' => ['node' => 'group', 'id' => 5]] as $name => $route) {
    $report = static fn () => $post($route + ['sub' => 'deploy', 'type' => 8], [
        'scheduleType' => 'instant', 'archiveImageID' => 10, 'image' => 10, 'archiveGeneration' => 'archive:0',
        'reportTaskConflicts' => '1',
    ]);
    $result = $report();
    $checks->check("$name with the conflict report: one session, its tasks and one source" . $told($result) . ' ' . $written(),
        201 === $result['status'] && '1,' . $taskCount[$name] . ',1' === $written());
    $result = $report();
    $checks->check("$name with the conflict report: a busy host refuses it, and nothing more is written" . $told($result) . ' ' . $written(),
        409 === $result['status'] && false !== strpos($result['body'], 'task.active_conflict')
        && '1,' . $taskCount[$name] . ',1' === $written());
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
    $checks->check("$name: that generation runs in FOS, so there is no WIM readiness warning" . $told($result),
        !isset(((array)json_decode($result['body'], true))['warning']));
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
$join = static function (int $generation, bool $byName, int $currentArch, int $laterArch = 0) use ($db, $clear): string {
    $clear();
    $db->exec("UPDATE images SET imageArchID = $currentArch");
    $db->exec('UPDATE snapinJobs SET sjStateID = 1');
    $db->exec('UPDATE snapinTasks SET stState = 1');
    $session = (new MulticastSession())->set('name', 'joined')->set('stateID', 1)->set('nodeID', 1)
        ->set('image', 10)->set('storagegroupID', 1)->set('port', 63100)->set('sessclients', 2)
        ->set('maxwait', 600)->set('starttime', date('Y-m-d H:i:s'));
    $session->saveArchived(new StorageNode(1), $generation);
    if ($laterArch > 0) {
        $db->exec("UPDATE images SET imageArchID = $laterArch");
    }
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
    // Generation 5 recorded no architecture: the one of the image when the
    // session was created is pinned, and a later change does not count.
    $got = $join(5, (bool)$byName, 1, 2);
    $checks->check("a join $how is accepted when Current became arm64 after the start; got $got, " . $written(),
        'joined' === $got && '1,1,1' === $written());
    $got = $join(5, (bool)$byName, 2, 1);
    $checks->check("a join $how is refused when Current was arm64 at the start; got $got, " . $written(),
        false !== strpos($got, 'image is arm64, host is x86_64') && '1,0,1' === $written());
    // The Current image would refuse a multicast. The session does not send it.
    $db->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = 10");
    $got = $join(3, (bool)$byName, 1);
    $checks->check("a join $how is accepted when Current is WIM; got $got, " . $written(),
        'joined' === $got && '1,1,1' === $written());
    $db->exec("UPDATE images SET imageEngine = 'partclone' WHERE imageID = 10");
    $db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('IMAGEVERIFYDEPLOYPOLICY', 'require')");
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    $got = $join(3, (bool)$byName, 1);
    $checks->check("a join $how is accepted under Require Verified with no verified Current; got $got, " . $written(),
        'joined' === $got && '1,1,1' === $written());
    $clear();
    $got = '';
    try {
        (new Host(101))->createImagePackage(Route::getItem('tasktype', 8), 'nobody', false, false, -1, false, 'fixture', '', true);
    } catch (\Exception $error) {
        $got = $error->getMessage();
    }
    $checks->check("Require Verified still refuses a Current session; got '$got'", '' !== $got && '0,0,0' === $written());
    $db->exec("DELETE FROM globalSettings WHERE settingKey = 'IMAGEVERIFYDEPLOYPOLICY'");
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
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
$db->exec('UPDATE images SET imageArchID = NULL');

// A busy port lock is a 503 the browser can retry, for Current too.
$fixture = ['MC_FORM_LOCK_BUSY' => '1', 'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER')];
foreach ($forms as $name => $form) {
    foreach (['archive:0', 'current'] as $generation) {
        $result = $form($generation);
        $checks->check("$name: a busy port lock answers 503 with Retry-After for $generation" . $told($result),
            503 === $result['status'] && false !== stripos(json_encode($result['headers']), 'retry-after')
            && false !== strpos($result['body'], 'Another multicast session') && '0,0,0' === $written());
        $clear();
    }
}
$result = $post(['node' => 'host', 'sub' => 'deployMulti', 'type' => 8], ['hosts' => [101, 102], 'image' => 10]);
$checks->check('bulk host form: a busy port lock answers 503 with Retry-After' . $told($result),
    503 === $result['status'] && false !== stripos(json_encode($result['headers']), 'retry-after') && '0,0,0' === $written());
$clear();
$fixture = ['MC_FORM_HIDE_IMAGE' => '10'];
$archived = $forms['named session form']('archive:0');
$checks->check('named session form: an archived generation of an image out of scope is refused' . $told($archived),
    403 === $archived['status'] && '0,0,0' === $written());
$result = $forms['named session form']('current');
$checks->check('named session form: Current of that image is refused with the same status and text' . $told($result) . ' ' . $written(),
    403 === $result['status'] && $archived['body'] === $result['body'] && '0,0,0' === $written());
$clear();
$fixture['MC_FORM_FULL_ACCESS'] = '1';
$result = $forms['named session form']('current');
$checks->check('named session form: a user with full access still starts Current' . $told($result) . ' ' . $written(),
    201 === $result['status'] && '1,0,0' === $written());
$clear();
$fixture = ['MC_FORM_SHORT_WAIT' => '1'];
// A checkout locks the host before the task (#3436), so an archived deploy
// must do the same. Another process holds the host here. The log table is
// MyISAM: a row in it survives the rollback.
$db->exec('CREATE TABLE task_touch (id INT) ENGINE=MyISAM');
$db->exec('CREATE TRIGGER task_touch_insert BEFORE INSERT ON tasks FOR EACH ROW INSERT INTO task_touch VALUES (1)');
$rival = directoryTestPdo();
try {
    foreach ([
        'host form, host lock' => static fn (): array => $forms['host form']('archive:0'),
        'group form, host lock' => static fn (): array => $forms['group form']('archive:0'),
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
        $clear();
    }
} finally {
    $db->exec('DROP TRIGGER task_touch_insert');
    $db->exec('DROP TABLE task_touch');
}
$fixture = [];

// The server writes fewer task rows than it was given.
$db->exec('CREATE TRIGGER mc_form_short BEFORE INSERT ON tasks FOR EACH ROW SET NEW.taskID = 900');
try {
    foreach (['archive:0', 'current'] as $generation) {
        $result = $forms['group form']($generation);
        $checks->check("group form: a short batch insert answers 500 for $generation" . $told($result),
            500 === $result['status'] && false !== strpos($result['body'], 'Failed to create multicast task')
            && ('current' === $generation || '0,0,0' === $written()));
        $clear();
    }
} finally {
    $db->exec('DROP TRIGGER mc_form_short');
}
// The server refuses the session row itself.
$db->exec("CREATE TRIGGER mc_form_refuse BEFORE INSERT ON multicastSessions FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'multicast form write fixture'");
try {
    foreach (['archive:0', 'current'] as $generation) {
        $result = $forms['group form']($generation);
        $checks->check("group form: a session that cannot be saved answers 500 for $generation" . $told($result),
            500 === $result['status'] && '0,0,0' === $written());
        $clear();
    }
} finally {
    $db->exec('DROP TRIGGER mc_form_refuse');
}

// Which node sends the generation. The hosts are in a network scope with site
// nodes 2 and 3. Generations 0, 30 and 31 are on nodes 1, 2 and 5.
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'other')");
foreach ([2 => 1, 3 => 1, 4 => 2, 5 => 2] as $nodeID => $groupID) {
    nodeReportRigNode($db, $nodeID, $groupID, 4 === $nodeID, '192.0.2.' . $nodeID);
}
$db->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10');
$db->exec("UPDATE hosts SET hostIP = '198.51.100.20'");
$db->exec("INSERT INTO networkScopes (nsID, nsName, nsKind, nsNetwork, nsPrefix, nsRangeStart, nsRangeEnd, nsEnabled)
    VALUES (1, 'site', 'relay', '198.51.100.0', 24, '198.51.100.10', '198.51.100.200', 1)");
foreach ([30 => 2, 31 => 5] as $generation => $nodeID) {
    $db->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaCaptureSettings)
        VALUES (10, $generation, $nodeID, 'archived', '{\"engine\":\"partclone\",\"imageTypeID\":1}')");
    $db->exec("INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)
        VALUES (10, $generation, 'd1.partitions', 1, REPEAT('a', 64), NOW())");
}
$sender = static function () use ($db): string {
    return implode(',', (array)$db->query('SELECT msNodeID, msNFSGroupID, COUNT(*) FROM multicastSessions
        GROUP BY msNodeID, msNFSGroupID')->fetch(\PDO::FETCH_NUM));
};
$sends = static function (string $what, int $generation, string $expected) use ($forms, $checks, $told, $sender, $written, $taskCount, $clear): void {
    foreach (array_keys($forms) as $name) {
        $result = $forms[$name]('archive:' . $generation);
        $got = $sender();
        $checks->check("$name: $what; sender $got" . $told($result),
            '' === $expected
                ? 400 === $result['status'] && '0,0,0' === $written()
                : 201 === $result['status'] && $expected === $got && '1,' . $taskCount[$name] . ',1' === $written());
        $clear();
    }
};
$db->exec('INSERT INTO networkScopeNodes (nsnScopeID, nsnNodeID) VALUES (1, 3)');
$sends('one site node without the generation leaves it to the holder, the master', 0, '1,1,1');
$sends('one site node without the generation leaves it to the holder, not the master', 30, '2,1,1');
$db->exec('INSERT INTO networkScopeNodes (nsnScopeID, nsnNodeID) VALUES (1, 2)');
$sends('two site nodes without the generation leave it to the master that holds it', 0, '1,1,1');
$sends('the site node that holds the generation sends it', 30, '2,1,1');
$sends('a holder in a group the image is not in is refused', 31, '');
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 2, 0)');
$sends('a holder in another group of the image sends it, in that group', 31, '5,2,1');

// A join by name of a session that the holder sends from another group. The
// host resolves to group 1; the session is on node 5, in group 2.
$db->exec('INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageGeneration, imageEnabled, imageOSID)
    SELECT 11, \'other\', \'other\', imageTypeID, imagePartitionTypeID, 1, 1, imageOSID FROM images WHERE imageID = 10');
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (11, 1, 1)');
$sessionRow = static function (string $name, ?int $generation): int {
    $session = (new MulticastSession())->set('name', $name)->set('stateID', 1)
        ->set('image', 10)->set('storagegroupID', null === $generation ? 1 : 2)->set('port', 63100 + 2 * random_int(1, 50))
        ->set('maxwait', 600)->set('starttime', date('Y-m-d H:i:s'));
    if (null === $generation) {
        $session->save();
    } else {
        $session->set('nodeID', 5)->saveArchived(new StorageNode(5), $generation);
    }
    return (int)$session->get('id');
};
$joinedRow = static function () use ($db): string {
    $row = $db->query('SELECT taskMulticastSessionID, taskNFSMemberID, taskNFSGroupID, taskImageID
        FROM tasks WHERE taskHostID = 102')->fetch(\PDO::FETCH_NUM);
    return $row ? vsprintf('joined %d node %d group %d image %d', $row) : 'no task';
};
$joinNamed = static function (string $name) use ($joinedRow): string {
    try {
        (new Host(102))->createImagePackage(Route::getItem('tasktype', 8), $name, false, false, -1, false, 'fixture', '', true);
    } catch (\Exception $error) {
        return $error->getMessage();
    }
    return $joinedRow();
};
$sessions = static function () use ($db): int {
    return (int)$db->query('SELECT COUNT(*) FROM multicastSessions')->fetchColumn();
};
$id = $sessionRow('far', 31);
$got = $joinNamed('far');
$checks->check("a join by name finds the archived session in the holder's group; got '$got', " . $written(),
    "joined $id node 5 group 2 image 10" === $got && 1 === $sessions());
$clear();
// The host's own group first: another site can use the same name.
$sessionRow('far', 31);
$id = $sessionRow('far', null);
$got = $joinNamed('far');
$checks->check("a Current session in the host's group wins over an archived one in another; got '$got'",
    "joined $id node 1 group 1 image 10" === $got && 2 === $sessions());
$clear();
$nearArchive = static function (string $name, int $size = 0): int {
    $session = (new MulticastSession())->set('name', $name)->set('stateID', 1)->set('nodeID', 1)
        ->set('image', 10)->set('storagegroupID', 1)->set('port', 63120)->set('sessclients', $size)
        ->set('maxwait', 600)->set('starttime', date('Y-m-d H:i:s'));
    $session->saveArchived(new StorageNode(1), 0);
    return (int)$session->get('id');
};
$sessionRow('far', 31);
$sessionRow('far', null);
$id = $nearArchive('far');
$got = $joinNamed('far');
$checks->check("an archived session in the host's group wins over both; got '$got'",
    "joined $id node 1 group 1 image 10" === $got && 3 === $sessions());
$clear();
$id = $nearArchive('lab one');
$got = $joinNamed('%');
$checks->check("a % in the name is no wildcard for an archived session; got '$got'",
    0 === strpos($got, 'joined ') && 0 !== strpos($got, "joined $id "));
$clear();

// The boot menu itself: a typed name (sesscheck, or sesscreate when the size
// is posted), or the session a boot PIN names (multijoin).
$menuForm = tempnam(sys_get_temp_dir(), 'mc-menu-');
$menu = static function (array $post, int $pinned = 0, ?Host $host = null) use ($menuForm): string {
    // A space as %20: iPXE sends a plus sign as itself (IpxeForm).
    file_put_contents($menuForm, http_build_query($post, '', '&', PHP_QUERY_RFC3986));
    $server = $_SERVER;
    $source = IpxeForm::$source;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    $_POST = $post;
    IpxeForm::$source = $menuForm;
    // One file for every request: drop the body the last one parsed.
    $body = new \ReflectionProperty(IpxeForm::class, '_body');
    $body->setAccessible(true);
    $body->setValue(null, null);
    FOGBase::$Host = $host ?: new Host(102);
    $menu = new class extends IpxeBootMenu {
        public function __construct()
        {
            $this->_kernel = $this->_storage = '';
        }
    };
    ob_start();
    try {
        if ($pinned > 0) {
            echo $menu->multijoin($pinned, 'fixture') ? '[joined]' : '[not joined]';
        } else {
            $menu->sesscheck();
        }
    } catch (\Throwable $error) {
        echo '[thrown] ' . $error->getMessage();
    }
    $said = (string)ob_get_clean();
    $_SERVER = $server;
    $_POST = [];
    IpxeForm::$source = $source;
    FOGBase::$Host = new Host();
    return $said;
};
$chosen = static function (string $image) use ($db): void {
    $db->exec("UPDATE hosts SET hostImage = $image WHERE hostID = 102");
};
$otherImage = static function (int $id) use ($db): void {
    $db->exec("UPDATE multicastSessions SET msImage = 11 WHERE msID = $id");
};
$otherGroup = static function (int $id) use ($db): void {
    $db->exec("UPDATE multicastSessions SET msNFSGroupID = 2 WHERE msID = $id");
};
$notItsImage = 'echo That multicast session does not send the image of this host';

// The host has image 11. The archived session of image 10 has a size, so the
// menu's list of Current sessions would show it first.
$chosen('11');
$nearArchive('lab', 5);
$id = $sessionRow('lab', null);
$otherImage($id);
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a typed name joins the session of the one rule, not an archived one of another image; got '" . $joinedRow() . "' $said",
    "joined $id node 1 group 1 image 11" === $joinedRow());
$clear();
$id = $nearArchive('lab', 5);
foreach (['a typed name' => [['sessname' => 'lab'], 0], 'a boot PIN' => [[], $id]] as $what => list($fields, $pinned)) {
    $said = $menu($fields, $pinned);
    $checks->check("menu: $what for an archived session of another image shows why and starts nothing; got '" . $joinedRow() . "' $said",
        'no task' === $joinedRow() && 1 === $sessions() && false === strpos($said, '[thrown]')
        && false === strpos($said, '[joined]')
        && false !== strpos($said, $notItsImage) && false !== strpos($said, 'param menuAccess 1'));
}
$chosen('10');
// The operator asked for a new session. The name was free at the check.
$said = $menu(['sessname' => 'lab', 'sessclients' => '2', 'sessminutes' => '5']);
$checks->check("menu: a create does not join an archived session that took the name; got '" . $joinedRow() . "' $said",
    'no task' === $joinedRow() && 1 === $sessions() && false !== strpos($said, 'echo An archived multicast session has taken that name.'));
$said = $menu([], $id);
$checks->check("menu: a boot PIN join says that the host joined; got '" . $joinedRow() . "' $said",
    "joined $id node 1 group 1 image 10" === $joinedRow() && false !== strpos($said, '[joined]'));
$db->exec('DELETE FROM multicastSessionsAssoc');
$db->exec('DELETE FROM tasks');
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a host of the image joins it; got '" . $joinedRow() . "' $said",
    "joined $id node 1 group 1 image 10" === $joinedRow());
$clear();
$nearArchive('lab one', 5);
$said = $menu(['sessname' => '%']);
$checks->check("menu: a typed % is no wildcard for an archived session; got '" . $joinedRow() . "' $said",
    'no task' === $joinedRow() && false !== strpos($said, 'No session found with that name'));
$clear();
$id = $sessionRow('lab', 31);
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 5");
foreach (['a typed name' => 0, 'a boot PIN' => $id] as $what => $pinned) {
    $said = $menu(['sessname' => 'lab'], $pinned);
    $checks->check("menu: a refusal of the task itself is shown for $what; got '" . $joinedRow() . "' $said",
        'no task' === $joinedRow() && false === strpos($said, '[thrown]')
        && false !== strpos($said, 'echo The multicast sender is unavailable') && false !== strpos($said, 'param menuAccess 1'));
}
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 5");
$clear();
$sized = static function (int $id) use ($db): int {
    $db->exec("UPDATE multicastSessions SET msSessClients = 2 WHERE msID = $id");
    return $id;
};
// The host has an image and the choice fails, so nothing else is picked: the
// Current session of the name sends another image.
$nearArchive('lab', 5);
$otherImage($sized($sessionRow('lab', null)));
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (3, 'no nodes')");
$db->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 3 WHERE igaImageID = 10 AND igaStorageGroupID = 1');
$failed = '';
try {
    (new Host(102))->sessionsByName(Route::getItem('tasktype', 8), 'lab');
} catch (\Exception $error) {
    $failed = $error->getMessage();
}
$said = $menu(['sessname' => 'lab']);
$db->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 1 WHERE igaImageID = 10 AND igaStorageGroupID = 3');
$db->exec('DELETE FROM nfsGroups WHERE ngID = 3');
$checks->check("menu: a choice that fails is shown and picks no Current session; got '" . $joinedRow() . "', '$failed' $said",
    'no task' === $joinedRow() && 2 === $sessions() && false === strpos($said, '[thrown]')
    && '' !== $failed && false !== strpos($said, 'echo ' . $failed) && false !== strpos($said, 'param menuAccess 1'));
$clear();
$sized($sessionRow('lab one', null));
foreach (['%', 'lab_one', 'lab%'] as $name) {
    $said = $menu(['sessname' => $name]);
    $checks->check("menu: a typed $name is no wildcard for a Current session; got '" . $joinedRow() . "' $said",
        'no task' === $joinedRow() && false !== strpos($said, 'No session found with that name'));
}
$clear();
// The database compares the names, as it does for a name with no %.
foreach ([['lab 100%', 'LAB 100%'], ["\u{c9}t\u{e9} 100%", "\u{e9}t\u{e9} 100%"], ["Caf\u{e9} 100%", 'Cafe 100%'], ['lab 100% ', 'lab 100%']] as list($stored, $typed)) {
    $id = $sized($sessionRow($stored, null));
    $said = $menu(['sessname' => $typed]);
    $checks->check("menu: '$typed' finds the session '$stored'; got '" . $joinedRow() . "' $said",
        "joined $id node 1 group 1 image 10" === $joinedRow());
    $clear();
}
// The archived session ends between the two reads of the name. The Current
// session of the name sends another image.
$nearArchive('lab', 5);
$otherImage($sized($sessionRow('lab', null)));
$said = $menu(['sessname' => 'lab'], 0, new class (102) extends Host {
    public function sessionsByName($TaskType, string $name): array
    {
        return [];
    }
});
$checks->check("menu: an archived session that has just ended leaves no Current one of another image; got '" . $joinedRow() . "' $said",
    'no task' === $joinedRow() && 2 === $sessions()
    && false !== strpos($said, "echo The archived multicast session is unavailable for this host\nsleep 15\n"));
$clear();

// A machine with no record has no image to choose by. The screen names what
// it gets, and it is refused when the name does not decide that.
$unknown = static function (string $name) use ($menu): string {
    FogTestHarness::setStatic('FOGBase', 'requestMacs', ['02:00:00:00:09:09']);
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
    return $menu(['sessname' => $name], 0, new Host());
};
$ambiguous = 'echo More than one multicast session has that name';
$tasks = static function () use ($db): int {
    return (int)$db->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
};
$mixes = [
    'a Current session of its image' => static function () use ($sessionRow): void {
        $sessionRow('lab', null);
    },
    'a Current session of another image' => static function () use ($sessionRow, $otherImage): void {
        $otherImage($sessionRow('lab', null));
    },
    'another generation' => static function () use ($sessionRow): void {
        $sessionRow('lab', 31);
    },
];
foreach ($mixes as $what => $add) {
    $nearArchive('lab', 5);
    $add();
    $said = $unknown('lab');
    $checks->check("menu: a machine with no record is refused for an archived session beside $what; got $said",
        0 === $tasks() && false !== strpos($said, $ambiguous) && false === strpos($said, 'echo Joining'));
    $clear();
}
foreach ([["\u{c9}t\u{e9} 100%", "\u{e9}t\u{e9} 100%"], ['a\\b 100%', 'a\\b 100%'], ['lab 100% ', 'lab 100%'], ['lab%', 'LAB%']] as list($stored, $typed)) {
    $nearArchive($stored, 5);
    $otherImage($sessionRow($stored, null));
    $said = $unknown($typed);
    $checks->check("menu: '$typed' is refused for it when '$stored' is ambiguous; got $said",
        0 === $tasks() && false !== strpos($said, $ambiguous) && false === strpos($said, 'echo Joining'));
    $clear();
}
$nearArchive('lab%', 5);
$otherImage($sessionRow('lab one', null));
$said = $unknown('lab%');
$checks->check("menu: only sessions of that very name count for it; got $said",
    false === strpos($said, $ambiguous) && false !== strpos($said, 'echo Joining multicast session: lab'));
$clear();
$imageName = (string)$db->query('SELECT imageName FROM images WHERE imageID = 10')->fetchColumn();
$nearArchive('lab', 5);
$said = $unknown('lab');
$checks->check("menu: a machine with no record reads the image and the generation; got $said",
    false !== strpos($said, "echo Image: $imageName, archived generation 0\n"));
$clear();
$sized($sessionRow('lab', null));
$otherImage($sized($sessionRow('lab', null)));
$said = $unknown('lab');
$checks->check("menu: two Current sessions do not refuse it, and the text names no generation; got $said",
    false === strpos($said, $ambiguous) && false !== strpos($said, "echo Image: $imageName\n"));
$clear();

// The screen can be read by anybody, so it shows no database error.
$broken = static function (string $message): Host {
    $host = new class (102) extends Host {
        /** @var string */
        public $fault = '';
        public function createImagePackage(
            $TaskType,
            $taskName = '',
            $shutdown = false,
            $debug = false,
            $deploySnapins = false,
            $isGroupTask = false,
            $username = '',
            $passreset = '',
            $sessionjoin = false,
            $wol = false,
            $bypassbitlocker = false,
            $snapinAbortOnFailure = false,
            $sessExpected = 0,
            $sessMaxwait = 0,
            $cancelSnapins = false,
            $family = 0,
            $imageID = 0,
            $taskImageID = 0,
            $diskSelect = false,
            $firmwareFirst = false,
            ?int $archiveGeneration = null,
            ?callable $guard = null,
            ?int $biosProfileRevisionID = null
        )
        {
            throw new \Exception($this->fault);
        }
        public function sessionsByName($TaskType, string $name): array
        {
            throw new \Exception($this->fault);
        }
    };
    $host->fault = $message;
    return $host;
};
$deployImage = static function (Host $host, bool $pinned = false) use ($db): string {
    $db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES (1, 'Deploy', 'download', 'type=down')");
    FOGBase::$Host = $host;
    $menu = new class extends IpxeBootMenu {
        public function __construct()
        {
        }
    };
    ob_start();
    try {
        $pinned ? $menu->deployImagePin(new Image(10), 'fixture', false) : $menu->setTasking(10);
    } catch (\Throwable $error) {
        echo '[thrown] ' . $error->getMessage();
    }
    $db->exec('DELETE FROM taskTypes WHERE ttID = 1');
    FOGBase::$Host = new Host();
    return (string)ob_get_clean();
};
$firmware = static function (Host $host): string {
    FOGBase::$Host = $host;
    $menu = new class extends IpxeBootMenu {
        public function __construct()
        {
        }
    };
    $run = new \ReflectionMethod(IpxeBootMenu::class, '_firmwareTasking');
    $run->setAccessible(true);
    ob_start();
    $run->invoke($menu, 8, 'fixture');
    FOGBase::$Host = new Host();
    return (string)ob_get_clean();
};
$create = ['sessname' => 'new', 'sessclients' => '2', 'sessminutes' => '5'];
$id = $nearArchive('lab', 5);
foreach (["SQLSTATE[42S22]: Unknown column 'fixture'" => false, 'The fixture refuses' => true] as $message => $shown) {
    $host = $broken($message);
    $answers = [
        'a typed name' => $menu(['sessname' => 'lab'], 0, $host),
        'a create' => $menu($create, 0, $host),
        'a boot PIN' => $menu([], $id, $host),
        'a firmware task' => $firmware($host),
        'Deploy Image' => $deployImage($host),
    ];
    foreach ($answers as $what => $said) {
        $checks->check("menu: $what " . ($shown ? 'shows a refusal' : 'shows no database error') . "; got $said",
            $shown === (false !== strpos($said, "echo $message"))
            && $shown === (false === strpos($said, 'echo The server could not create the task.'))
            && false === strpos($said, 'SQLSTATE') && false === strpos($said, '[joined]'));
    }
}
$clear();

// A read of a typed name fails where nothing expects it: before the choice of
// the session, and in the join itself.
foreach (['the choice' => $nearArchive, 'the join' => $sessionRow] as $where => $make) {
    $sized($make('lab', 'the choice' === $where ? 5 : null));
    $said = $menu(['sessname' => 'lab'], 0, new class (102) extends Host {
        public function getImage()
        {
            throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'fixture'");
        }
    });
    $checks->check("menu: an error in $where of a typed name is shown without the database text; got $said",
        0 === $tasks() && false === strpos($said, '[thrown]') && false === strpos($said, 'SQLSTATE')
        && false !== strpos($said, 'echo The server could not create the task. The reason is in the server log.')
        && false !== strpos($said, "\nsleep 15\n") && false !== strpos($said, 'param menuAccess 1'));
    $clear();
}
// Deploy Image and an image PIN, on a machine with no record.
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (3, 'no nodes')");
$db->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 3 WHERE igaImageID = 10 AND igaStorageGroupID = 1');
foreach (['Deploy Image' => false, 'an image PIN' => true] as $what => $pinned) {
    $said = $deployImage(new Host(), $pinned);
    $checks->check("menu: $what for an image with no storage node shows the reason and returns; got $said",
        0 === $tasks() && false === strpos($said, '[thrown]') && false !== strpos($said, "echo No nodes available\nsleep 15\n")
        && false !== strpos($said, 'param menuAccess 1'));
}
$db->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 1 WHERE igaImageID = 10 AND igaStorageGroupID = 3');
$db->exec('DELETE FROM nfsGroups WHERE ngID = 3');
$clear();
$id = $sized($sessionRow('lab', null));
$db->exec("UPDATE multicastSessions SET msSenderPID = 4242, msTransferStart = NOW() WHERE msID = $id");
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a session that has started says so for 15 seconds; got $said",
    0 === $tasks() && false !== strpos($said, "echo That session has already started and can no longer be joined.\nsleep 15\n"));
$clear();

// A session boot PIN, from the post to the audit log. The row of the PIN is
// the one that the change log rows of the join attach to.
$db->exec('DELETE FROM pxeMenu WHERE pxeName = \'fog.multijoinpin\'');
$db->exec("INSERT INTO pxeMenu (pxeName, pxeDesc, pxeParams, pxeRegOnly) VALUES ('fog.multijoinpin', 'pin', '', 2)");
$permCache = FogTestHarness::getStatic('Authorization', '_permCache');
$pinRow = static function () use ($db): string {
    return '[row ' . implode(' ', (array)$db->query("SELECT alOutcome, alText FROM auditLog WHERE alType = 'bootpin.used'")
        ->fetch(\PDO::FETCH_NUM)) . ']';
};
$pinJoin = static function (int $sessionID, ?Host $host, array $permissions = ['*']) use ($db, $pinRow): array {
    foreach (['auditChange', 'auditLog', 'bootPins'] as $table) {
        $db->exec("DELETE FROM $table");
    }
    $db->prepare("INSERT INTO bootPins (bpHash, bpScope, bpTargetID, bpCreatedBy, bpExpires, bpRevoked)
        VALUES (?, 'session', ?, 1, '2037-01-01 00:00:00', 0)")->execute([BootPin::hashPin('424242'), $sessionID]);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
    FogTestHarness::setStatic('FOGBase', 'requestMacs', ['02:00:00:00:09:09']);
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
    Audit::restoreCurrent(null);
    $server = $_SERVER;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['bootpin' => '424242', 'sessionPinConfirm' => '1', 'macboot' => '02:00:00:00:09:09'];
    FOGBase::$Host = $host ?: new Host();
    $menu = new class extends IpxeBootMenu {
        public function __construct()
        {
            $this->_kernel = $this->_storage = '';
        }
        /** @var \Closure */
        public $pinRow;
        // The real one ends the request: only what is saved by now stays.
        public function noMenu()
        {
            echo '[ends] ' . ($this->pinRow)();
            throw new \LogicException('the request has ended');
        }
        protected function _pinParties(array $row)
        {
            return [new class (1) extends User {
                public function isValid()
                {
                    return true;
                }
                public function isDisabled()
                {
                    return false;
                }
                public function isAPIOnly()
                {
                    return false;
                }
                public function can($permission)
                {
                    return true;
                }
            }, new MulticastSession($row['targetID'])];
        }
    };
    $menu->pinRow = $pinRow;
    ob_start();
    try {
        $menu->bootPin();
    } catch (\Throwable $error) {
        echo '[thrown] ' . $error->getMessage();
    }
    $said = (string)ob_get_clean();
    $_POST = [];
    $_SERVER = $server;
    FOGBase::$Host = new Host();
    Audit::restoreCurrent(null);
    $rows = $db->query('SELECT alType, alOutcome, alText, (SELECT COUNT(*) FROM auditChange WHERE acAuditID = alID)
        FROM auditLog ORDER BY alID')->fetchAll(\PDO::FETCH_NUM);
    return [$said, $rows, json_encode($rows)];
};
foreach (['a host' => 102, 'a machine with no record' => 0] as $what => $hostID) {
    list($said, $rows, $told) = $pinJoin($sized($sessionRow('pin', null)), $hostID > 0 ? new Host($hostID) : null);
    $checks->check("boot PIN: the join of $what has one row, and its changes are in the log; got $told $said",
        1 === $tasks() && 1 === count($rows) && ['bootpin.used', 'allowed'] === array_slice($rows[0], 0, 2)
        && false !== strpos($rows[0][2], 'joined by host') && (int)$rows[0][3] > 10);
    $clear();
}
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (3, 'no nodes')");
$id = $sized($sessionRow('pin', null));
$db->exec("UPDATE multicastSessions SET msNFSGroupID = 3 WHERE msID = $id");
list($said, $rows, $told) = $pinJoin($id, null);
$checks->check("boot PIN: a storage group with no node is shown and audited; got $told $said",
    0 === $tasks() && false === strpos($said, '[thrown]') && false !== strpos($said, "echo No master nodes available\nsleep 15\n")
    && false !== strpos($said, 'param menuAccess 1')
    && 1 === count($rows) && ['bootpin.used', 'denied'] === array_slice($rows[0], 0, 2)
    && false !== strpos($rows[0][2], 'the join was refused: No master nodes available;') && false === strpos($rows[0][2], 'joined by'));
$clear();
$db->exec('DELETE FROM nfsGroups WHERE ngID = 3');
$chosen('11');
list($said, $rows, $told) = $pinJoin($nearArchive('pin', 5), new Host(102));
$checks->check("boot PIN: an archived session of another image is audited as refused; got $told $said",
    1 === count($rows) && ['bootpin.used', 'denied'] === array_slice($rows[0], 0, 2)
    && false !== strpos($rows[0][2], 'the join was refused'));
$chosen('10');
$clear();
list($said, $rows, $told) = $pinJoin($nearArchive('pin', 5), null);
$checks->check("boot PIN: a generation that is being prepared is not a refusal; got $told $said",
    false !== strpos($said, 'echo Preparing archived generation 0')
    && 1 === count($rows) && ['bootpin.used', 'allowed'] === array_slice($rows[0], 0, 2)
    && false !== strpos($rows[0][2], 'is being prepared') && false === strpos($rows[0][2], 'refused'));
$clear();
// Any other error of the join: the host object itself fails.
list($said, $rows, $told) = $pinJoin($sized($sessionRow('pin', null)), new class (102) extends Host {
    public function getImage()
    {
        throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'fixture'");
    }
});
$checks->check("boot PIN: an error of the join is audited as failed, and the menu returns; got $told $said",
    false === strpos($said, '[thrown]') && false === strpos($said, 'SQLSTATE') && false !== strpos($said, 'param menuAccess 1')
    && 1 === count($rows) && ['bootpin.used', 'failed'] === array_slice($rows[0], 0, 2)
    && false !== strpos($rows[0][2], 'the join failed') && false === strpos($rows[0][2], 'SQLSTATE'));
$clear();
// The rest uses a real host and faults that the database itself raises. A
// refusal and a fault of the server are two outcomes, and no text says
// "joined" before the join. The hook runs while the join looks for its node.
$spy = '';
$throwOn = new class {
    /** @var string */
    public $key = '';
};
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('HOST_NEW_SETTINGS', static function () use (&$spy, $pinRow): void {
    $spy = $pinRow();
});
$hooks->register('IPXE_EDIT', static function ($arguments) use ($throwOn): void {
    if ('' !== $throwOn->key && isset($arguments['ipxe'][$throwOn->key])) {
        $throwOn->key = '';
        throw new \Exception('A plugin fails');
    }
});
$faultOn = static function (string $table, callable $run) use ($db) {
    $db->exec("CREATE TRIGGER mc_pin_fault BEFORE INSERT ON $table FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boot PIN fixture'");
    try {
        return $run();
    } finally {
        $db->exec('DROP TRIGGER mc_pin_fault');
    }
};
$notJoined = 'echo Failed to join the multicast session';
$faults = [
    'the association of a host' => ['multicastSessionsAssoc', 102, false, 'echo Unable to create association'],
    'the task of a host' => ['tasks', 102, false, 'echo Failed to create task'],
    'the association of a machine with no record' => ['multicastSessionsAssoc', 0, false, $notJoined],
    'the task of a machine with no record' => ['tasks', 0, false, $notJoined],
    'the archived task of a machine with no record' => ['tasks', 0, true, $notJoined],
];
foreach ($faults as $what => list($table, $hostID, $archived, $screen)) {
    $id = $archived ? $nearArchive('pin', 5) : $sized($sessionRow('pin', null));
    $db->exec("UPDATE imageDeploySources SET idsState = 'ready'");
    list($said, $rows, $told) = $faultOn($table, static function () use ($pinJoin, $id, $hostID): array {
        return $pinJoin($id, $hostID > 0 ? new Host($hostID) : null);
    });
    // The join cancels the task it made, and that has a row of its own.
    $rows = array_values(array_filter($rows, static function (array $row): bool {
        return 'task.cancel' !== $row[0];
    }));
    $checks->check("boot PIN: a database fault on $what is audited as failed; got $told $said",
        1 === count($rows) && ['bootpin.used', 'failed'] === array_slice($rows[0], 0, 2)
        && false !== strpos($rows[0][2], 'the join failed;'));
    $checks->check("boot PIN: a database fault on $what shows it and boots nothing; got $said",
        false !== strpos($said, "$screen\nsleep 15\n") && false !== strpos($said, 'param menuAccess 1')
        && false === strpos($said, 'mac=') && false === strpos($said, '[thrown]'));
    $clear();
}
$checks->check("boot PIN: the row does not say joined while the join runs; got $spy",
    0 === strpos($spy, '[row allowed pin=') && false !== strpos($spy, 'matched, join requested by host mac='));
// The host is served from another group, so the join makes a new session.
$id = $sized($sessionRow('pin', null));
$otherGroup($id);
list($said, $rows, $told) = $faultOn('multicastSessions', static function () use ($pinJoin, $id): array {
    return $pinJoin($id, new Host(102));
});
$checks->check("boot PIN: a database fault on a new session is audited as failed; got $told $said",
    1 === count($rows) && 'failed' === $rows[0][1] && false !== strpos($said, "echo Failed to create multicast task\nsleep 15\n"));
$clear();
$link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
$link->setAccessible(true);
$ownLink = $link->getValue();
$id = $sized($sessionRow('pin', null));
$otherGroup($id);
$link->setValue(null, $busyLock());
list($said, $rows, $told) = $pinJoin($id, new Host(102));
$link->setValue(null, $ownLink);
$checks->check("boot PIN: a busy port lock is audited as failed, and the screen says to try again; got $told $said",
    1 === count($rows) && 'failed' === $rows[0][1] && 0 === $tasks()
    && false !== strpos($said, 'echo Another multicast session is being created. Try again.'));
$clear();
// Two refusals: one of the refusal class, and one that is a plain exception.
$id = $sized($sessionRow('pin', null));
$pinJoin($id, new Host(102));
list($said, $rows, $told) = $pinJoin($id, new Host(102));
$checks->check("boot PIN: a host with a task is audited as refused; got $told $said",
    1 === count($rows) && 'denied' === $rows[0][1]
    && false !== strpos($rows[0][2], 'the join was refused: This host already has an active task'));
$clear();
// The PIN session is sent from another group. In the host's own group the
// name finds one that has started.
$id = $sized($sessionRow('pin', null));
$db->exec("UPDATE multicastSessions SET msSenderPID = 4242, msTransferStart = NOW() WHERE msID = $id");
$id = $sized($sessionRow('pin', null));
$otherGroup($id);
list($said, $rows, $told) = $pinJoin($id, new Host(102));
$checks->check("boot PIN: a session that has started is audited as refused; got $told $said",
    1 === count($rows) && 'denied' === $rows[0][1]
    && false !== strpos($rows[0][2], 'the join was refused: That session has already started. It can no longer be joined;'));
$clear();
// A later error does not change the result: the screen comes after it.
$later = [
    'the join of a host' => ['chainnohide', 102, false, 'joined by host'],
    'the join of a machine with no record' => ['task', 0, false, 'joined by host'],
    'a generation that is being prepared' => ['archivepreparing', 0, true, 'is being prepared'],
];
foreach ($later as $what => list($key, $hostID, $archived, $text)) {
    $id = $archived ? $nearArchive('pin', 5) : $sized($sessionRow('pin', null));
    $throwOn->key = $key;
    list($said, $rows, $told) = $pinJoin($id, new Host($hostID));
    $checks->check("boot PIN: a plugin that fails after $what does not change the row; got $told $said",
        false !== strpos($said, 'echo A plugin fails') && 1 === count($rows) && 'allowed' === $rows[0][1]
        && false !== strpos($rows[0][2], $text) && ($archived ? 0 : 1) === $tasks() && false === strpos($said, '[thrown]'));
    $clear();
}
$sized($sessionRow('lab', null));
$throwOn->key = 'chainnohide';
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a plugin that fails after the join of a typed name is shown, and the host stays joined; got '" . $joinedRow() . "' $said",
    0 === strpos($joinedRow(), 'joined ') && false === strpos($said, '[thrown]')
    && false !== strpos($said, 'echo A plugin fails') && false !== strpos($said, 'param menuAccess 1'));
$clear();
// The host is awake at the menu, so a wake that fails is only logged there.
// A join by name from anywhere else still gets the error.
$noWake = static function (): Host {
    return new class (102) extends Host {
        public function wakeOnLAN()
        {
            throw new \Exception('The wake fails');
        }
    };
};
list($said, $rows, $told) = $pinJoin($sized($sessionRow('pin', null)), $noWake());
$checks->check("boot PIN: a wake that fails after the join leaves it joined; got $told $said",
    1 === $tasks() && 1 === count($rows) && 'allowed' === $rows[0][1] && false !== strpos($rows[0][2], 'joined by host')
    && false === strpos($said, 'The wake fails') && false === strpos($said, 'sleep 15'));
$clear();
$sized($sessionRow('lab', null));
$said = $menu(['sessname' => 'lab'], 0, $noWake());
$checks->check("menu: a wake that fails after the join of a typed name is not shown; got '" . $joinedRow() . "' $said",
    0 === strpos($joinedRow(), 'joined ') && false === strpos($said, 'The wake fails') && false === strpos($said, 'sleep 15'));
$clear();
// A session created at the menu: the boot script is what tells it apart.
$script = FOGBase::$scriptname;
FOGBase::$scriptname = '/fog/service/ipxe/boot.php';
$said = $menu(['sessname' => 'new lab', 'sessclients' => '2', 'sessminutes' => '5'], 0, $noWake());
FOGBase::$scriptname = $script;
$checks->check("menu: a wake that fails after a session is created is not shown, and the host boots its task; got '" . $joinedRow() . "' $said",
    0 === strpos($joinedRow(), 'joined ') && 1 === $sessions() && 1 === $tasks()
    && '1' === (string)$db->query('SELECT taskWOL FROM tasks')->fetchColumn()
    && false === strpos($said, 'The wake fails') && false === strpos($said, 'sleep 15')
    && false === strpos($said, '[thrown]') && false !== strpos($said, 'chain -ar '));
$clear();
foreach (['a Current' => null, 'an archived' => 0] as $what => $generation) {
    null === $generation ? $sessionRow('lab', null) : $nearArchive('lab');
    $got = '';
    FogTestHarness::setStatic('FOGBase', '_wakeIncomplete', false);
    try {
        $noWake()->createImagePackage(Route::getItem('tasktype', 8), 'lab', false, false, -1, false, 'fixture', '', true, true);
    } catch (\Exception $error) {
        $got = $error->getMessage();
    }
    $checks->check("a join by name of $what session outside the menu: a wake that fails is a warning, not a failed task (#4571); got '$got'",
        '' === $got && 1 === $tasks() && [] !== FogTestHarness::callStatic('FOGBase', 'wakeWarning', []));
    $clear();
}
// The task type row is missing: a fault of the server.
$db->exec('UPDATE taskTypes SET ttID = 208 WHERE ttID = 8');
list($said, $rows, $told) = $pinJoin($sized($sessionRow('pin', null)), new Host(102));
$db->exec('UPDATE taskTypes SET ttID = 8 WHERE ttID = 208');
$checks->check("boot PIN: a missing task type is audited as failed; got $told $said",
    false !== strpos($said, 'echo Task type 8 is missing') && 1 === count($rows) && 'failed' === $rows[0][1]);
$clear();
// A session in an address family that the storage node does not have. No
// machine gets this screen without a technician.
$noAddress = 'The storage node has no IPv6 address for this multicast session';
$id = $sized($sessionRow('pin', null));
$db->exec("UPDATE multicastSessions SET msFamily = 6 WHERE msID = $id");
list($said, $rows, $told) = $pinJoin($id, null);
$checks->check("boot PIN: a node with no address of the family is a refusal; got $told $said",
    false !== strpos($said, "echo $noAddress\nsleep 15\n") && 1 === count($rows) && 'denied' === $rows[0][1]
    && false !== strpos($rows[0][2], "the join was refused: $noAddress;"));
$clear();
// The image of the session is not in the scope of the account of the PIN.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments): void {
        if (1 === $arguments['userID'] && 'image' === $arguments['node']) {
            $arguments['allowed'] = false;
        }
    }
);
list($said, $rows, $told) = $pinJoin($sized($sessionRow('pin', null)), null, ['task.task', 'tasktype.8']);
$checks->check("boot PIN: a session image out of scope is audited with that reason; got $told $said",
    0 === $tasks() && false !== strpos($said, "is not in a site this account manages.\nsleep 15\n")
    && 1 === count($rows) && 'denied' === $rows[0][1] && false !== strpos($rows[0][2], 'refused: the image is outside the requester site scope;'));
$clear();
// With the menu off, a refused archived join ends the request inside the join.
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_NO_MENU', '1')");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$id = $sessionRow('pin', 31);
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 5");
$pending = new Host(102);
$pending->set('pending', 1);
list($said, $rows, $told) = $pinJoin($id, $pending);
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 5");
$db->exec("DELETE FROM globalSettings WHERE settingKey = 'FOG_NO_MENU'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$checks->check("boot PIN: a refused join is in the log before the request ends; got $told $said",
    false !== strpos($said, '[ends] [row denied pin=') && false === strpos($said, 'joined by')
    && 1 === count($rows) && 'denied' === $rows[0][1]);
$clear();
FogTestHarness::setStatic('Authorization', '_permCache', $permCache);

// The scope check of a join by name over the API. A read that fails must not
// skip it: only a host with no storage target may.
$scopeCheck = new \ReflectionMethod(RouteTasking::class, '_assertNamedSessionInScope');
$scopeCheck->setAccessible(true);
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['host.task', 'tasktype.8']]);
$checks->check('the fixture user has a scope', null !== Authorization::scopedObjectIDs('host'));
$checkScope = static function (Host $host) use ($scopeCheck): string {
    try {
        $scopeCheck->invoke(null, $host, Route::getItem('tasktype', 8), (object)['sessionjoin' => true, 'taskName' => 'lab']);
    } catch (\Exception $error) {
        return get_class($error) . ' ' . $error->getMessage();
    }
    return 'passed';
};
$readFails = static function (\Exception $fault): Host {
    $host = new class (102) extends Host {
        /** @var \Exception */
        public $fault;
        public function sessionsByName($TaskType, string $name): array
        {
            throw $this->fault;
        }
    };
    $host->fault = $fault;
    return $host;
};
foreach ([new \PDOException('SQLSTATE[HY000]: gone'), new \Exception('The session cannot be read')] as $fault) {
    $got = $checkScope($readFails($fault));
    $checks->check("the scope check fails closed when a session read fails; got $got", get_class($fault) . ' ' . $fault->getMessage() === $got);
}
$noTarget = static function (string $message): Host {
    $host = new class (102) extends Host {
        /** @var string */
        public $message = '';
        public function resolveStorageTarget($Image, &$TaskType, $masterNode = false, ?int $archiveGeneration = null, bool $archivedMulticast = false)
        {
            throw new \Exception($this->message);
        }
    };
    $host->message = $message;
    return $host;
};
$got = $checkScope($noTarget('No master nodes available'));
$checks->check("a host with no storage target is left to the task; got $got", 'passed' === $got);
$got = $checkScope($noTarget('SQLSTATE[HY000]: gone'));
$checks->check("a target that cannot be read is an error; got $got", 'passed' !== $got);
FogTestHarness::setStatic('Authorization', '_permCache', $permCache);
// A host with no image has no choice to make by it, so only Current is left.
$chosen('NULL');
$nearArchive('lab', 5);
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a host with no image is not given the archived one; got '" . $joinedRow() . "' $said",
    'no task' === $joinedRow() && 1 === $sessions() && false === strpos($said, '[thrown]') && false === strpos($said, 'read sessclients'));
$id = $sessionRow('lab', null);
$db->exec("UPDATE multicastSessions SET msSessClients = 2 WHERE msID = $id");
$said = $menu(['sessname' => 'lab']);
$checks->check("menu: a host with no image still joins a Current session; got '" . $joinedRow() . "' $said",
    "joined $id node 1 group 1 image 10" === $joinedRow());
$chosen('10');
$clear();

// A session named by a boot PIN, sent from another group than the host's.
// The name finds the Current session of the same image in the host's group,
// and nothing else: PXE boot writes the image of the session it joins.
foreach (['10' => 'the same', '11' => 'another'] as $image => $what) {
    $archived = $nearArchive('lab', 5);
    $id = $sessionRow('lab', null);
    $otherGroup($id);
    if ('11' === (string)$image) {
        $otherImage($id);
    }
    $said = $menu([], $id);
    $checks->check("a Current session of $what image in another group never becomes the archived one of its name; got '" . $joinedRow() . "' $said",
        0 === strpos($joinedRow(), 'joined ') && 0 !== strpos($joinedRow(), "joined $archived ")
        && false !== strpos($joinedRow(), " image $image")
        && 0 === (int)$db->query('SELECT COUNT(*) FROM tasks JOIN multicastSessions ON msID = taskMulticastSessionID
            WHERE msArchiveGeneration IS NOT NULL OR msImage <> taskImageID')->fetchColumn());
    $clear();
    $chosen('10');
}
$near = $sessionRow('lab', null);
$id = $sessionRow('lab', null);
$otherGroup($id);
$menu([], $id);
$checks->check("a Current session in another group still finds its own group's one of the image; got '" . $joinedRow() . "'",
    "joined $near node 1 group 1 image 10" === $joinedRow());
$clear();
$near = $sessionRow('lab', null);
$id = $sessionRow('lab', null);
$otherGroup($id);
$otherImage($near);
$menu([], $id);
$checks->check("but not one of another image; got '" . $joinedRow() . "'",
    0 === strpos($joinedRow(), 'joined ') && 0 !== strpos($joinedRow(), "joined $near ") && 3 === $sessions());
$clear();
unlink($menuForm);
$refusedJoins = [
    'has already started' => ["UPDATE multicastSessions SET msSenderPID = 99, msTransferStart = NOW()", 'UPDATE hosts SET hostImage = 10 WHERE hostID = 102'],
    'does not send the image of this host' => ['UPDATE hosts SET hostImage = 11 WHERE hostID = 102', 'UPDATE hosts SET hostImage = 10 WHERE hostID = 102'],
    'sender is unavailable' => ["UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 5", "UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 5"],
];
foreach ($refusedJoins as $reason => list($break, $mend)) {
    $sessionRow('far', 31);
    $db->exec($break);
    $got = $joinNamed('far');
    $db->exec($mend);
    $checks->check("a named archived session the host cannot join is refused, and no new one starts; got '$got', " . $written(),
        false !== strpos($got, $reason) && '1,0,1' === $written());
    $clear();
}
$db->exec('UPDATE images SET imageArchID = 2');
$sessionRow('far', 31);
$db->exec('UPDATE images SET imageArchID = NULL');
$got = $joinNamed('far');
$checks->check("an archived session of another architecture is refused, and no new one starts; got '$got', " . $written(),
    false !== strpos($got, 'image is arm64, host is x86_64') && '1,0,1' === $written());
$clear();
// The archived session is of another image: the hosts of the Current one keep it.
$db->exec('UPDATE hosts SET hostImage = 11 WHERE hostID = 102');
$sessionRow('far', 31);
$id = $sessionRow('far', null);
$db->exec("UPDATE multicastSessions SET msImage = 11 WHERE msID = $id");
$got = $joinNamed('far');
$checks->check("an archived session of another image takes no Current session away; got '$got'",
    0 === strpos($got, "joined $id ") && 2 === $sessions());
$clear();
// That Current session is in another group, so the host cannot join it either.
$sessionRow('far', 31);
$id = $sessionRow('far', null);
$db->exec("UPDATE multicastSessions SET msImage = 11, msNFSGroupID = 2 WHERE msID = $id");
$got = $joinNamed('far');
$checks->check("a Current session in another group does not hide the refusal; got '$got'",
    false !== strpos($got, 'does not send the image of this host') && 2 === $sessions());
$db->exec('UPDATE hosts SET hostImage = 10 WHERE hostID = 102');
$clear();
// Nor does it hide the archived session of the host's image.
$id = $sessionRow('far', 31);
$otherImage($sessionRow('far', null));
$got = $joinNamed('far');
$checks->check("a Current session of another image does not hide the archived one; got '$got'",
    "joined $id node 5 group 2 image 10" === $got && 2 === $sessions());
$clear();
$id = $sessionRow('near', null);
$otherImage($id);
$got = $joinNamed('near');
$checks->check("a Current session of another image is not joined, with no archived one too; got '$got'",
    0 === strpos($got, 'joined ') && 0 !== strpos($got, "joined $id ") && false !== strpos($got, ' image 10') && 2 === $sessions());
$clear();
foreach (['%', 'near_one'] as $name) {
    $id = $sessionRow('near one', null);
    $got = $joinNamed($name);
    $checks->check("a join by the name $name is no wildcard for a Current session; got '$got'",
        0 === strpos($got, 'joined ') && 0 !== strpos($got, "joined $id ") && 2 === $sessions());
    $found = (new Host(102))->sessionsByName(Route::getItem('tasktype', 8), 'near on%');
    $checks->check('and the scope check finds no session by it', [] === $found);
    $clear();
}
// Current keeps its group: a session in another group is not joined.
$id = $sessionRow('near', null);
$db->exec('UPDATE multicastSessions SET msNFSGroupID = 2');
$got = $joinNamed('near');
$checks->check("a Current session in another group is not joined; got '$got'",
    0 === strpos($got, 'joined ') && 0 !== strpos($got, "joined $id ") && 2 === $sessions());
$clear();
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 5");
$sends('a disabled holder is refused', 31, '');

// A group that a listener chose, such as a location's, need not hold the image.
$db->exec('DELETE FROM imageGroupAssoc WHERE igaStorageGroupID = 2');
$listener = new \stdClass();
$listener->group = 2;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'HOST_NEW_SETTINGS',
    static function (array $args) use ($listener): void {
        $args['StorageGroup'] = new \FOG\Items\StorageGroup($listener->group);
    }
);
$type = Route::getItem('tasktype', 8);
foreach ([1 => 'accepted', 0 => 'refused'] as $archived => $expected) {
    try {
        (new Host(101))->resolveStorageTarget(new \FOG\Items\Image(10), $type, true, null, (bool)$archived);
        $got = 'accepted';
    } catch (\Exception $error) {
        $got = 'refused';
    }
    $checks->check(($archived ? 'an archived' : 'a Current') . " multicast from a chosen group without the image is $expected; got $got",
        $expected === $got);
}
$listener->group = 0;

// The route itself: the target is out of the caller's sites, the image is not.
$db->exec("INSERT INTO sites (siteID, siteName) VALUES (11, 'Other site')");
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (110, 'mc-other-site', 10)");
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (110, '02:00:00:00:01:10', '1')");
$db->exec("INSERT INTO `groups` (groupID, groupName) VALUES (6, 'mc-other-site')");
$db->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (110, 6)');
$db->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (11, 110)');
$db->exec('INSERT INTO siteGroupMembers (sgmSiteID, sgmGroupID) VALUES (11, 6)');
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['host.task', 'group.task', 'image.task', 'task.create', 'tasktype.8']]);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
    public $username;
    public $password;
    public $host;

    public function connect(): bool
    {
        return false;
    }
});
foreach (['host' => 110, 'group' => 6] as $class => $id) {
    \FOG\Router\RouteRequest::useBody((object)['taskTypeID' => 8, 'generation' => 0, 'imageID' => 10, 'wol' => false]);
    $got = '';
    try {
        \FOG\Router\RouteTasking::task(new \FOG\Router\ReadScope(), $class, $id);
    } catch (\FOG\Router\RouteProblem $error) {
        $got = $error->getCode() . ' ' . $error->getMessage();
    }
    $checks->check("the task route refuses a $class outside the caller's sites itself; got '$got', " . $written(),
        0 === strpos($got, '403') && '0,0,0' === $written());
    $clear();
}
$checks->finish();
