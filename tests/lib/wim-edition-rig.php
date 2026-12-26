<?php
/**
 * The world of the tests of several images from one WIM file (#3571).
 *
 *  - image 1, `Win11 Home`: the owner. An imported file with five indexes, at
 *    generation 4, index 1 in use;
 *  - image 2, `Win11 Pro`: an edition of image 1, index 2, current;
 *  - image 3, `Linux`: a Partclone image;
 *  - image 4, `Captured`: a WIM image with no imported file.
 *
 * The SSH session is the double of the WIM import tests, on the local disk.
 * A listener refuses the images that wedDeny() or WED_DENY names, as a plugin
 * that scopes images does. WED_LISTS also takes them out of each list.
 *
 * A test that includes this file names FOG_TEST_DSN in its own source, and
 * skips without it. Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 */

require_once __DIR__ . '/wim-file.php';
require_once __DIR__ . '/winpe-media-row.php';

/** The path of image 2. */
const WED_PATH = 'wim-edition-00000000000000a2';

/**
 * Puts the SSH double and the scope listener in place, after the boot.
 *
 * @return void
 */
function wedRig()
{
    require_once __DIR__ . '/wim-import-ssh.php';
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new WidSsh());
    // The node is this host, so no probe asks if it is up.
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
    wedDeny(array_filter(explode(',', (string)getenv('WED_DENY'))), (bool)getenv('WED_LISTS'));
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $hooks->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if ('image' === $arguments['node'] && in_array((int)$arguments['id'], $GLOBALS['wed_deny'], true)) {
                $arguments['allowed'] = false;
            }
        }
    );
    // The same limit for a list, when a test asks for it.
    $hooks->register(
        'API_SCOPE_WHERE',
        static function ($arguments) {
            if ('image' === $arguments['classname'] && $GLOBALS['wed_deny'] && $GLOBALS['wed_lists']) {
                $arguments['where'] = $arguments['idExpr'] . ' NOT IN (' . implode(',', $GLOBALS['wed_deny']) . ')';
            }
        }
    );
}

/**
 * The images that no user may see from now on.
 *
 * @param array $imageIDs the images
 * @param bool  $lists    also in a list, as a plugin that scopes lists does.
 *                        Such a plugin hides a deleted image from everybody.
 *
 * @return void
 */
function wedDeny(array $imageIDs, $lists = false)
{
    $GLOBALS['wed_lists'] = $lists;
    $GLOBALS['wed_deny'] = array_map('intval', array_values($imageIDs));
}

/**
 * Acts as user 1 with these permissions.
 *
 * @param string ...$permissions the permissions
 *
 * @return void
 */
function wedCan(...$permissions)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
    \FOG\Auth\SiteScope::forgetCaches();
}

/**
 * A folder for the store of node 1. It goes when the test ends.
 *
 * @return string
 */
function wedRoot()
{
    $root = tempnam(sys_get_temp_dir(), 'wed');
    unlink($root);
    mkdir($root);
    register_shutdown_function(static function () use ($root) {
        widRemove($root);
        widRemove("$root.log");
    });
    // The errors that a test causes go to a file, not between the results.
    ini_set('error_log', "$root.log");
    return $root;
}

/**
 * The rows that no case changes. Call it once.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function wedLookups(\PDO $pdo)
{
    foreach ([
        'INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, \'Windows\')',
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')",
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n'), (2, 'Raw', 'dd')",
        'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
            . " VALUES (1, 'Everything', 'all'), (2, 'MBR only', 'mbr')",
        "INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64'), (2, 'i386'), (3, 'arm64')",
        "INSERT INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3),"
            . " (4, 'Complete', 4), (5, 'Canceled', 5)",
        'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttInitrd`, `ttKernelArgs`, `ttKernel`, `ttIsAdvanced`) VALUES'
            . " (1, 'Deploy', 'i', 'fog', 'both', '', 'type=down', '', '0'),"
            . " (2, 'Capture', 'i', 'fog', 'host', '', 'type=up', '', '0'),"
            . " (8, 'Multi-Cast', 'i', 'fog', 'group', '', 'type=down mc=yes', '', '0'),"
            . " (10, 'Hardware Inventory', 'i', 'fog', 'both', '', 'mode=autoreg', '', '1'),"
            . " (17, 'Deploy - No Snapins', 'i', 'fog', 'both', '', 'type=down', '', '1')",
        'ALTER TABLE `images` ADD CONSTRAINT `fk_images_imageWimSourceID` FOREIGN KEY (`imageWimSourceID`)'
            . ' REFERENCES `images` (`imageID`) ON DELETE RESTRICT',
    ] as $sql) {
        $pdo->exec($sql);
    }
}

/**
 * The indexes of the file of image 1.
 *
 * @return string[]
 */
function wedFile()
{
    return [
        wimImage(1, 'Windows 11 Home', 'Core'),
        wimImage(2, 'Windows 11 Pro', 'Professional', ['bytes' => 20000000000]),
        wimImage(3, 'Microsoft Windows PE', 'WindowsPE'),
        wimImage(4, 'Windows 11 ARM', 'Professional', ['arch' => 12]),
        wimImage(5, 'Windows 11 Education', 'Education', ['bytes' => 5000])
    ];
}

/**
 * Puts the world back, so each case starts the same.
 *
 * @param \PDO   $pdo  the connection
 * @param string $root the store of node 1
 *
 * @return void
 */
function wedSeed(\PDO $pdo, $root)
{
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        widRemove("$root/$name");
    }
    foreach (['win11', 'linux', 'cap'] as $folder) {
        mkdir("$root/$folder");
        chmod("$root/$folder", 0755);
    }
    $file = "$root/win11/image.wim";
    file_put_contents($file, wimFile(wedFile()));
    chmod($file, 0644);
    $size = filesize($file);
    $pdo->exec('DELETE FROM `images` WHERE `imageWimSourceID` IS NOT NULL');
    foreach ([
        'nfsGroupMembers', 'images', 'imageGroupAssoc', 'tasks', 'scheduledTasks', 'bootPins', 'multicastSessions',
        'multicastSessionsAssoc', 'imageManifestFiles', 'imageVerifications', 'imageArchive', 'auditLog', 'deletedObjects',
        'fileDeleteQueue', 'hosts', 'hostMAC', 'groups', 'groupMembers', 'winpeMedia',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmInterface`)'
        . " VALUES (1, 'node1', 1, '1', ?, ?, '1', '127.0.0.1', 'u', 'p', 10, 'lo')"
    )->execute([$root, $root]);
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEngine`, `imageGeneration`, `imageServerSize`, `imageArchID`, `imageWimIndex`, `imageWimAppliedBytes`,'
        . ' `imageWimSourceID`, `imageReplicate`, `imageFormat`, `imageCompress`, `imageDateTime`) VALUES'
        . " (1, 'Win11 Home', 'win11', 1, 1, 1, 'wim', 4, 7, 1, 1, 1000, NULL, 1, '5', 6, '2026-12-01 10:00:00'),"
        . " (2, 'Win11 Pro', '" . WED_PATH . "', 1, 1, 1, 'wim', 4, 0, 1, 2, 20000000000, 1, 0, '5', 6, '2026-12-01 10:00:00'),"
        . " (3, 'Linux', 'linux', 1, 1, 1, 'partclone', 3, 9, 1, 1, 0, NULL, 1, '5', 6, '2026-12-01 10:00:00'),"
        . " (4, 'Captured', 'cap', 1, 1, 1, 'wim', 3, 8, 1, 1, 0, NULL, 1, '5', 6, '2026-12-01 10:00:00')"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (3, 1, 1), (4, 1, 1)');
    $pdo->exec(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . " VALUES (1, 4, 'image.wim', $size, 'x', NOW())"
    );
    $pdo->exec(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivLastSuccessGeneration`)'
        . " VALUES (1, 1, 4, 'verified', 4), (3, 1, 3, 'verified', 3), (4, 1, 3, 'verified', 3)"
    );
    // A WIM task needs a WinPE media that is complete and flagged (#3973).
    winpeMediaInsert($pdo);
    WidSsh::$fail = '';
    WidSsh::$onRead = null;
    WidSsh::$dropped = false;
    WidSsh::$connects = WidSsh::$reads = WidSsh::$open = 0;
    wedDeny([]);
    wedCan('*');
}

/**
 * What a call answers, or 'code text' of what it throws.
 *
 * @param callable $call the call
 *
 * @return mixed
 */
function wedAsk(callable $call)
{
    try {
        return $call();
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
}

/**
 * The storage group rows of the editions. There is never one.
 *
 * @param \PDO $pdo the connection
 *
 * @return int
 */
function wedGroupRows(\PDO $pdo)
{
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM `imageGroupAssoc` INNER JOIN `images` ON `imageID` = `igaImageID` WHERE `imageWimSourceID` IS NOT NULL'
    )->fetchColumn();
}

/**
 * The lookups of a test that makes tasks. Call it once, after wedLookups().
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function wedTaskLookups(\PDO $pdo)
{
    $pdo->exec(
        'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttInitrd`, `ttKernelArgs`, `ttKernel`, `ttIsAdvanced`)'
        . " VALUES (12, 'All Snapins', 'i', 'fog', 'both', '', '', '', '1'),"
        . " (15, 'Deploy - Debug', 'i', 'fog', 'host', '', 'type=down mode=debug', '', '1'),"
        . " (16, 'Capture - Debug', 'i', 'fog', 'host', '', 'type=up mode=debug', '', '1')"
    );
    $pdo->exec(
        'ALTER TABLE `tasks` ADD CONSTRAINT `fk_tasks_taskWimEditionID` FOREIGN KEY (`taskWimEditionID`)'
        . ' REFERENCES `images` (`imageID`) ON DELETE SET NULL'
    );
}

/**
 * The world of wedSeed(), with computers, for a test that makes tasks.
 *
 *  - image 2, `Win11 Pro`, has index 3 of the file, and image 5, `Win11 Edu`,
 *    has index 6. The owner has index 1;
 *  - hosts 1 to 4 have the images 3, 2, 5 and 1;
 *  - group 1 has hosts 1 and 2, group 2 has host 1, group 3 has no hosts, and
 *    group 4 has hosts 2, 3 and 4;
 *  - host 2 has a queued snapin task (8), and host 1 a queued deploy (9).
 *
 * @param \PDO   $pdo  the connection
 * @param string $root the store of node 1
 *
 * @return void
 */
function wedTaskSeed(\PDO $pdo, $root)
{
    foreach (['taskLog', 'sites', 'siteUserMembers', 'siteHostMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    wedSeed($pdo, $root);
    $pdo->exec('UPDATE `images` SET `imageWimIndex` = 3 WHERE `imageID` = 2');
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEngine`, `imageGeneration`, `imageServerSize`, `imageArchID`, `imageWimIndex`, `imageWimAppliedBytes`,'
        . ' `imageWimSourceID`, `imageReplicate`, `imageFormat`, `imageCompress`, `imageDateTime`) VALUES'
        . " (5, 'Win11 Edu', 'wim-edition-00000000000000a5', 1, 1, 1, 'wim', 4, 0, 1, 6, 30000000000, 1, 0, '5', 6, '2026-12-01 10:00:00')"
    );
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostInfoKey`) VALUES"
        . " (1, 'h1', 3, 'k1'), (2, 'h2', 2, 'k2'), (3, 'h3', 5, 'k3'), (4, 'h4', 1, 'k4')");
    $pdo->exec(
        'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES'
        . " (1, '02:00:00:00:92:01', 1, 0), (2, '02:00:00:00:92:02', 1, 0), (3, '02:00:00:00:92:03', 1, 0), (4, '02:00:00:00:92:04', 1, 0)"
    );
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'mixed'), (2, 'plain'), (3, 'empty'), (4, 'one file')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1), (1, 2), (2, 4), (3, 4), (4, 4)');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`, `taskNFSMemberID`)'
        . " VALUES (8, 'snapins', 2, 1, 12, NULL, 1, 1), (9, 'deploy', 1, 1, 1, 3, 1, 1)"
    );
}

/**
 * The rows that a refusal must not write, change or cancel.
 *
 * @param \PDO $pdo the connection
 *
 * @return array[]
 */
function wedTaskRows(\PDO $pdo)
{
    $all = [];
    foreach (['tasks', 'scheduledTasks', 'bootPins', 'snapinJobs', 'snapinTasks', 'imageGroupAssoc', 'hosts', 'taskLog'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
}

/**
 * The tasks that the seed did not write, as
 * host:type:image:index:size:generation:edition.
 *
 * @param \PDO $pdo the connection
 *
 * @return string
 */
function wedTasks(\PDO $pdo)
{
    return implode(',', $pdo->query(
        "SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskImageID`, `taskWimIndex`, `taskWimAppliedBytes`,"
        . " `taskWimGeneration`, COALESCE(`taskWimEditionID`, '-')) FROM `tasks` WHERE `taskID` > 9 ORDER BY `taskID`"
    )->fetchAll(\PDO::FETCH_COLUMN));
}

/**
 * A storage node that always answers the online probe.
 *
 * @return void
 */
function wedOnline()
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
        public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
        {
            return [true];
        }
    });
}
