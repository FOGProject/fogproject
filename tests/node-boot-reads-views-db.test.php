<?php
/**
 * The boot, content and service read paths of a storage node run against the
 * node views (#2998, ADR 0063).
 *
 * A storage node answers the PXE boot menu (service/ipxe/boot.php), content.php
 * and runs the daemons, reading the database as an account that holds SELECT on
 * `<db>_node` only. The views mask every secret, so a node record has no
 * password there. This test drives the real code in a child process whose
 * DATABASE_NAME is `<db>_node` and whose account is that scratch user, with the
 * storage node install switch forced on:
 *  - an unknown MAC gets the default menu (it reads the pxeMenu items);
 *  - a registered host with no task gets its menu;
 *  - a registered host with an active deploy task in the node's group gets its
 *    boot script (the path that loads the storage group and the node record);
 *  - the node record is valid on a node although its password is masked, and
 *    still invalid without a password on the main server;
 *  - ImageVerify, the multicast loop, the scheduler and the replicator read
 *    what they list without a "table does not exist" or "denied" error;
 *  - content.php finds a transfer grant and a read token.
 * A read that fails with 1142, 1143 or 1146, or that logs one, fails the test.
 *
 * Needs FOG_TEST_DSN and an account that may create databases and users. A run
 * without it prints SKIP. FOG_TEST_SERIAL: it creates a user on the server and
 * names a per-run database and user with the process id.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' FOG_TEST_USER=root \
 *        php tests/node-boot-reads-views-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$case = $argv[1] ?? '';
if ('' !== $case) {
    // The child. Its constants name the node database and the node account.
    ini_set('log_errors', '1');
    define('DATABASE_TYPE', 'mysql');
    define('DATABASE_HOST', (string)getenv('NODEBOOT_HOST'));
    define('DATABASE_USERNAME', (string)getenv('NODEBOOT_USER'));
    define('DATABASE_PASSWORD', (string)getenv('NODEBOOT_PASS'));
    define('DATABASE_NAME', (string)getenv('NODEBOOT_DB') . '_node');
    define('FOG_MACHINE_REQUEST', true);
    // The folder of the .fognetwork file.
    define('FOG_BASE_DIR', (string)getenv('NODEBOOT_BASE'));
    require __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('node-boot-' . $case);
    // A storage node install: the node-side branches run. The main server
    // takes every write a boot makes (the report client answers ok).
    $keyFile = sys_get_temp_dir() . '/fog-nodeboot-key-' . getmypid();
    \FOG\Net\NodeIdentity::ensureKey($keyFile);
    register_shutdown_function(static function () use ($keyFile) {
        @unlink($keyFile);
        @unlink($keyFile . '.pub');
    });
    \FOG\Service\NodeWrites::useForTest(
        new \FOG\Service\NodeReportClient(
            [1],
            [
                'keyFile' => static function () use ($keyFile): string {
                    return $keyFile;
                },
                'url' => static function (): string {
                    return 'https://127.0.0.1/fog/service/nodereport.php';
                },
                'pin' => static function (): string {
                    return 'pin';
                },
                'post' => static function (string $url, array $headers, string $body): array {
                    $ops = (array)(json_decode($body, true)['ops'] ?? []);
                    return [200, (string)json_encode(['results' => array_fill(0, count($ops), ['ok' => true])])];
                },
                'log' => static function (string $line): void {
                    echo 'NODE-REPORT-NOTE: ' . $line . "\n";
                },
            ]
        ),
        true
    );
    $db = new \FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    // LoadGlobals makes this in production; the node record's online probe uses it.
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    $linkProp = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
    if (PHP_VERSION_ID < 80100) {
        $linkProp->setAccessible(true);
    }
    // Held: a replaced PDODB closes the shared link in its destructor.
    $GLOBALS['nodeBootDb'] = $db;
    // As in production: a failed read is logged (to stderr here) and the page
    // goes on, so one run lists every table the node cannot read. Several
    // paths end in exit(), so the marker is a shutdown function.
    register_shutdown_function(static function () {
        // Every setting key this run asked for, so the parent can check that the
        // node views hold each real setting the boot path reads.
        $cache = new \ReflectionProperty(\FOG\Base\FOGBase::class, '_settingsCache');
        if (PHP_VERSION_ID < 80100) {
            $cache->setAccessible(true);
        }
        foreach (array_keys((array)$cache->getValue()) as $k) {
            echo 'SETTING-READ: ' . $k . "\n";
        }
        echo "DONE\n";
    });
    $mac = (string)getenv('NODEBOOT_MAC');
    $menu = static function () use ($mac) {
        \FOG\Base\FOGCore::getHostItem(false, false, true, false, false, $mac);
        ob_start();
        try {
            new \FOG\Boot\IpxeBootMenu();
        } finally {
            $out = (string)ob_get_clean();
        }
        echo $out;
    };
    try {
        switch ($case) {
            case 'menu':
                $menu();
                echo "OK\n";
                break;
            case 'driver':
                // The first request of a boot (#4477), and what it logged.
                parse_str((string)getenv('NODEBOOT_POST'), $_POST);
                // IpxeForm reads the body itself.
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
                \FOG\Boot\IpxeForm::$source = 'data:text/plain;base64,' . base64_encode((string)getenv('NODEBOOT_POST'));
                $faultDir = FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR;
                mkdir($faultDir);
                $menu();
                echo 'FAULTS=[' . implode('', array_map('file_get_contents', (array)glob($faultDir . '/*'))) . "]\n";
                break;
            case 'valid':
                // The record through the router, as StorageGroup and ImageVerify read it.
                // Throws "No such route" when the record is not valid.
                $node = \FOG\Router\Route::getItem('storagenode', 1);
                echo $node ? "ITEM-FOUND\n" : "ITEM-MISSING\n";
                $rec = new \FOG\Items\StorageNode(1);
                echo '' === (string)$rec->get('pass') ? "PASS-EMPTY\n" : "PASS-SET\n";
                echo $rec->isValid() ? "NODE-VALID\n" : "NODE-INVALID\n";
                \FOG\Service\NodeWrites::useForTest(null, false);
                echo $rec->isValid() ? "MAIN-VALID\n" : "MAIN-INVALID\n";
                echo "OK\n";
                break;
            case 'services':
                // ImageVerify::_myNodes(), the replicator's group and node lists.
                $ref = new \ReflectionClass(\FOG\Service\ImageVerify::class);
                $iv = $ref->newInstanceWithoutConstructor();
                $m = new \ReflectionMethod($iv, '_myNodes');
                if (PHP_VERSION_ID < 80100) {
                    $m->setAccessible(true);
                }
                $nodes = $m->invoke($iv);
                echo 'IV-NODES=' . count($nodes) . "\n";
                $got = \FOG\Router\Route::getItem('storagenode', 1);
                echo 'ITEM=' . ($got ? 'yes' : 'no') . "\n";
                foreach ((array)\FOG\Router\Route::getIds('storagegroup') as $gid) {
                    $g = new \FOG\Items\StorageGroup((int)$gid);
                    $enabled = $g->get('enablednodes');
                    unset($enabled);
                    $g->getMasterStorageNode();
                }
                \FOG\Router\Route::getList('storagenode', ['isEnabled' => [1], 'isMaster' => [1]]);
                \FOG\Router\Route::getIds('multicastsession', ['stateID' => [0, 1, 2]]);
                \FOG\Router\Route::getList('scheduledtask', ['isActive' => 1]);
                \FOG\Router\Route::getIds('task', ['stateID' => [1, 2, 3]]);
                \FOG\Router\Route::getList('image', ['isEnabled' => 1]);
                \FOG\Router\Route::getList('snapin', ['isEnabled' => 1]);
                \FOG\Router\Route::getList('syncpath', []);
                \FOG\Router\Route::getList('host', ['id' => 1]);
                // The ORM reads of the multicast loop, the scheduler, verify and the
                // replicator, with the joins their record loads make.
                $h = new \FOG\Items\Host(1);
                $h->get('mac');
                $h->get('inventory');
                (new \FOG\Items\Image(10))->get('storagegroups');
                (new \FOG\Items\MulticastSession(1))->get('sendernode');
                (new \FOG\Items\Task(3))->get('hostID');
                (new \FOG\Items\ScheduledTask(1))->get('name');
                (new \FOG\Managers\ImageVerificationManager())->nodeSummaries([1], [10]);
                \FOG\Router\Route::getList('multicastsessionassociation', ['msID' => 1]);
                // The registration profile reads of the boot menu and the scope manager.
                (new \FOG\Managers\NetworkScopeManager())->managedMenus();
                (new \FOG\Managers\NetworkScopeManager())->regProfiles();
                $drop = new \ReflectionMethod(\FOG\Boot\IpxeBootMenu::class, '_dropBoundProfileMenus');
                if (PHP_VERSION_ID < 80100) {
                    $drop->setAccessible(true);
                }
                $drop->invoke(null, [], [['regProfileID' => 1]]);
                // The menu's WIM check. A view that is missing reads as no
                // minimum, so the refusal itself is the proof.
                echo 'WIM-MINIMUM=' . ('' !== \FOG\Util\ImagingEngine::wimFirmwareRefusal(1) ? 'refused' : 'allowed') . "\n";
                echo "OK\n";
                break;
            case 'content':
                // The task read token, then the transfer grant: both lookups.
                // The main server answers the grant check (transferAllowed).
                \FOG\Net\ContentEndpoint::useClientForTest(
                    new \FOG\Service\NodeReportClient(
                        [1],
                        [
                            'keyFile' => static function () use ($keyFile): string {
                                return $keyFile;
                            },
                            'url' => static function (): string {
                                return 'https://127.0.0.1/fog/service/nodereport.php';
                            },
                            'pin' => static function (): string {
                                return 'pin';
                            },
                            'post' => static function (): array {
                                return [200, (string)json_encode(['results' => [['ok' => true, 'allowed' => true]]])];
                            },
                        ]
                    )
                );
                $answer = static function (string $token): int {
                    return \FOG\Net\ContentEndpoint::handle(
                        $token,
                        ['op' => 'manifest', 'imageid' => '10']
                    )['status'];
                };
                // 401 is "no such token". The rig holds no image share, so a
                // found token ends at 503, which is not a database read.
                $s = $answer(getenv('NODEBOOT_TASK_TOKEN'));
                echo 'TASK-TOKEN=' . (401 !== $s && 500 !== $s ? 'found' : 'status ' . $s) . "\n";
                $s = $answer(getenv('NODEBOOT_TRANSFER_TOKEN'));
                echo 'TRANSFER-TOKEN=' . (401 !== $s && 500 !== $s ? 'found' : 'status ' . $s) . "\n";
                echo "OK\n";
                break;
            default:
                echo "UNKNOWN CASE\n";
        }
    } catch (\Throwable $e) {
        echo 'EXCEPTION: ' . get_class($e) . ': ' . $e->getMessage() . "\n"
            . implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 6)) . "\n";
    }
    // This child reports to the parent below, which decides pass or fail.
    FogTestHarness::verdict(0);
}

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node boot reads: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('nodeboot');
// The fixture rows name the columns the test reads; the others take defaults.
$pdo->exec("SET SESSION sql_mode=''");
$mainDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$nodeDb = \FOG\Db\NodeReadSchema::nodeDb($mainDb);
$serverDsn = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$rootUser = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$rootPass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$admin = new \PDO($serverDsn, $rootUser, $rootPass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$nodeUser = 'fognb_' . getmypid();
$nodePass = 'nb' . getmypid();
$creator = getmypid();
$fails = [];
register_shutdown_function(static function () use ($admin, $nodeDb, $nodeUser, $creator) {
    if (getmypid() === $creator) {
        $admin->exec("DROP DATABASE IF EXISTS `$nodeDb`");
        $admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
    }
});

// Rows. Node 1 is the master of group 1 and holds a real password in the main
// database, so a leak shows. Host 1 has no task; host 2 has a queued deploy.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,"
    . " `ngmRootPath`, `ngmFTPPath`, `ngmSnapinPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmKey`) VALUES"
    . " (1, 'n1', 1, '1', '1', '/images', '/images', '/images/snapins', '127.0.0.1', 'u1', 'ngmpass-1', 'ngmkey-1')"
);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)"
    . " VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (5, 'Linux')");
nodeReportRigImage($pdo, 10);
$pdo->exec("UPDATE `images` SET `imageOSID` = 5 WHERE `imageID` = 10");
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)");
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeDefault`) VALUES"
    . " (1, 'fog.local', 'Boot from hard disk', '', 2, NULL, 1),"
    . " (2, 'fog.memtest', 'Run Memtest86+', '', 2, NULL, 0),"
    . " (3, 'fog.reg', 'Quick Registration and Inventory', '', 0, 'mode=autoreg', 0),"
    . " (4, 'fog.deployimage', 'Deploy Image', 'login', 1, NULL, 0),"
    . " (5, 'fog.deploymodel', 'Deploy by Hardware Model', 'params', 2, NULL, 0)"
);
// A model with an enabled image, so the menu offers the entry (#3584).
// It also asks for ipxe.efi, and a rule finds it by an alias (#4477).
$pdo->exec(
    'INSERT INTO `hardwareModels` (`hwmID`, `hwmName`, `hwmDescription`, `hwmCreatedBy`, `hwmIpxeDriver`)'
    . " VALUES (1, 'model', 'why', 'who', 1)"
);
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`, `hwfCreatedBy`) VALUES (1, 'ACME', 'who')");
$pdo->exec("INSERT INTO `hardwareManufacturerAliases` (`hwaManufacturerID`, `hwaAlias`) VALUES (1, 'ACME INC.')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (1, 1, 'sysversion', 'exact', 'V14')"
);
$pdo->exec("INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 10)");
$pdo->exec("INSERT INTO `hardwareModelFirmwareMinimums` VALUES (1, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet')");
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued'), (2, 'In-Progress'), (3, 'Complete')");
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernel`, `ttType`) VALUES"
    . " (1, 'Deploy', 'arrow-down', 'bzImage', 'fog')"
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostADPass`) VALUES (1, 'h1', 10, 'adpass'), (2, 'h2', 10, 'adpass')");
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES"
    . " (1, 'aa:bb:cc:dd:ee:01', 1), (2, 'aa:bb:cc:dd:ee:02', 1)"
);
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskImageID`, `taskStateID`, `taskTypeID`,"
    . " `taskNFSGroupID`, `taskNFSMemberID`) VALUES (1, 'deploy h2', 2, 10, 1, 1, 1, 1)"
);
// A running multicast session of the node, a scheduled task, and the two
// content.php credentials: a live task read token and a transfer grant.
$pdo->exec(
    "INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msState`, `msNFSGroupID`, `msSenderNode`)"
    . " VALUES (1, 'mc', 10, 1, 1, 1)"
);
$pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (1, 1, 1)");
$pdo->exec(
    "INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`, `stActive`)"
    . " VALUES (1, 'nightly', 'C', 1, '0', 1, 1)"
);
$taskToken = hash('sha256', 'node-boot-task');
$transferToken = hash('sha256', 'node-boot-transfer');
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskImageID`, `taskStateID`, `taskTypeID`,"
    . " `taskNFSGroupID`, `taskNFSMemberID`, `taskReadTokenHash`) VALUES"
    . " (3, 'read token', 1, 10, 2, 1, 1, 1, '" . hash('sha256', $taskToken) . "')"
);
$pdo->exec(
    "INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`)"
    . " VALUES ('" . hash('sha256', $transferToken) . "', 10, 1, 1, 1, DATE_ADD(NOW(), INTERVAL 1 DAY))"
);
$settings = [
    // The node install test of FOGService::isStorageNodeInstall() reads it.
    'FOG_STORAGENODE_MYSQLUSER' => $nodeUser,
    'FOG_WEB_HOST' => '127.0.0.1', 'FOG_TFTP_HOST' => '127.0.0.1', 'FOG_WEB_ROOT' => '/fog/',
    'FOG_STORAGENODE_MYSQLPASS' => 'shared-storage-password',
];
foreach ($settings as $k => $v) {
    $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$k, $v]);
}

// The views, and an account that reads `<db>_node` only.
\FOG\Db\NodeReadSchema::rebuild($pdo, $mainDb);
$admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
$admin->exec("CREATE USER '$nodeUser'@'%' IDENTIFIED BY '$nodePass'");
$admin->exec("GRANT SELECT ON `$nodeDb`.* TO '$nodeUser'@'%'");

// PDODB takes the host, then ';port=N' appended to it.
$host = (string)preg_replace('/^host=/', '', (string)preg_replace('/;?port=[0-9]+/', '', (string)preg_replace('/^mysql:/', '', $serverDsn)));
$port = preg_match('/port=([0-9]+)/', $serverDsn, $pm) ? $pm[1] : '3306';
$host .= ';port=' . $port;
$baseDir = sys_get_temp_dir() . '/fog-nodeboot-base-' . getmypid();
mkdir($baseDir);
file_put_contents($baseDir . '/.fognetwork', "NET_boot_uefi64='secureboot/snponly-shimx64.efi'\n");
register_shutdown_function(static function () use ($baseDir, $creator) {
    if (getmypid() === $creator) {
        unlink($baseDir . '/.fognetwork');
        // FOG makes this one at its boot.
        @rmdir($baseDir . '/sessions');
        rmdir($baseDir);
    }
});
$run = static function (string $case, string $mac = '', array $post = []) use ($host, $mainDb, $nodeUser, $nodePass, $taskToken, $transferToken, $baseDir): string {
    $env = [
        'NODEBOOT_BASE' => $baseDir,
        'NODEBOOT_POST' => http_build_query($post, '', '&', PHP_QUERY_RFC3986),
        'NODEBOOT_TASK_TOKEN' => $taskToken,
        'NODEBOOT_TRANSFER_TOKEN' => $transferToken,
        'NODEBOOT_HOST' => $host,
        'NODEBOOT_USER' => $nodeUser,
        'NODEBOOT_PASS' => $nodePass,
        'NODEBOOT_DB' => $mainDb,
        'NODEBOOT_MAC' => $mac,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog_nodeboot_err_');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, $case],
        // stderr goes to a file, not a pipe: a child that logs more than a
        // pipe buffer of errors cannot stall while stdout is read.
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    unlink($errFile);
    return $out . $err;
};
$settingsRead = [];
$expect = static function (string $label, string $out, array $must) use (&$fails, &$settingsRead): void {
    $out = "\n" . $out;
    $bad = [];
    if (preg_match_all('/^SETTING-READ: (\S+)$/m', $out, $sm)) {
        foreach ($sm[1] as $k) {
            $settingsRead[$k] = $label;
        }
        $out = (string)preg_replace('/^SETTING-READ: .*\n/m', '', $out);
    }
    foreach ($must as $needle) {
        if (false === strpos($out, $needle)) {
            $bad[] = 'missing ' . json_encode($needle);
        }
    }
    // A read the node account may not make: the missing table or view, or a refusal.
    if (preg_match_all('/Table \'[^\']*\.([A-Za-z0-9_]+)\' doesn\'t exist|command denied to user[^|]*/i', $out, $mm)) {
        foreach ($mm[0] as $i => $text) {
            $bad[] = 'cannot read ' . ('' !== $mm[1][$i] ? $mm[1][$i] : $text);
        }
    }
    if (false !== strpos($out, 'EXCEPTION:') || false !== strpos($out, 'Fatal error')) {
        $bad[] = 'exception or fatal error';
    }
    if (count($bad) > 0) {
        $fails[] = $label . ' (' . implode('; ', array_unique($bad)) . "):\n" . substr(preg_replace('/^set .*\n/m', '', $out), 0, 1200);
    }
};

$expect(
    'unknown MAC: the default menu, with Deploy by Hardware Model',
    $run('menu', 'aa:bb:cc:dd:ee:99'),
    ["#!ipxe\n", "item fog.deploymodel ", "DONE\n"]
);
$expect('registered host, no task: its menu', $run('menu', 'aa:bb:cc:dd:ee:01'), ["#!ipxe\n", "DONE\n"]);
$expect(
    'registered host with a deploy task in the node group: its boot script',
    $run('menu', 'aa:bb:cc:dd:ee:02'),
    ["\nkernel ", "\nboot\n", "DONE\n"]
);
$expect(
    'an unknown computer whose model asks for ipxe.efi: the short script, and nothing logged',
    $run('driver', 'aa:bb:cc:dd:ee:99', [
        'netchip' => 'SNP', 'platform' => 'efi', 'arch' => 'x86_64', 'buildarch' => 'x86_64',
        'manufacturer' => 'Acme Inc.', 'sysversion' => 'V14',
    ]),
    ["\n#!ipxe\necho A message about a missing image CMDLINE is normal here.\nimgfree <CMDLINE> && goto fognetdriver ||\n", '}/secureboot/ipxe.efi fog-netdriver ||', "\nFAULTS=[]\n"]
);
$masked = $pdo->query(
    "SELECT CONCAT(`hwmDescription`, `hwmCreatedBy`, `hwfCreatedBy`) FROM `$nodeDb`.`hardwareModels`"
    . " JOIN `$nodeDb`.`hardwareManufacturers`"
)->fetchColumn();
if ('' !== $masked) {
    $fails[] = 'the hardware views show who or why: ' . json_encode($masked);
}
$expect(
    'the node record is valid on a node without its password, and not on the main server without it',
    $run('valid'),
    ["\nITEM-FOUND\n", "\nPASS-EMPTY\n", "\nNODE-VALID\n", "\nMAIN-INVALID\n"]
);
$expect('node services read their lists', $run('services'), ["\nOK\n", "\nITEM=yes\n", "\nWIM-MINIMUM=refused\n"]);
$expect('content.php finds a task read token and a transfer grant', $run('content'), ["\nTASK-TOKEN=found\n", "\nTRANSFER-TOKEN=found\n"]);

// Every setting a boot, content or service read asked for that the installer
// creates (commons/schema.php) is in the node view's allowlist, or held back on
// purpose. One that is neither reads as absent on a node and takes its default:
// a boot menu with no kernel arguments or ramdisk size.
$schemaSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
preg_match_all("/\\('([A-Z0-9_]{5,})'/", $schemaSrc, $km);
$shown = array_merge(\FOG\Db\NodeReadSchema::SETTINGS, array_keys(\FOG\Db\NodeReadSchema::HELD));
foreach (array_keys($settingsRead) as $k) {
    if (in_array($k, $km[1], true) && !in_array($k, $shown, true)) {
        $fails[] = "the node reads the setting $k (" . $settingsRead[$k] . ') and the node view does not hold it';
    }
}
if (count($settingsRead) < 5) {
    $fails[] = 'the child runs reported ' . count($settingsRead) . ' settings read; the report is broken';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}
echo "ok: the node boot, content and service reads run against the node views\n";
FogTestHarness::verdict(0);
