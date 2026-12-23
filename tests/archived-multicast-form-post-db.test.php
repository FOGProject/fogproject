<?php
/**
 * An archived generation chosen in each multicast form: the host's, the
 * group's and the named session's, against a disposable MySQL database.
 * The form enters through php-cgi and the real page dispatcher. No sender,
 * worker, client, Wake-on-LAN or remote storage service is started.
 */

use FOG\Items\User;
use FOG\Pages\ImageManagement;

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
        === preg_replace('/ \(settings not recorded\)/', '', $labels['archive:0'] ?? ''));
$checks->check('a generation with no manifest shows no size and says so',
    'Archived generation 1 · 2026-02-03 04:05:06 · Checked against: no capture manifest'
        === preg_replace('/ \(settings not recorded\)/', '', $labels['archive:1'] ?? ''));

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
$checks->finish();
