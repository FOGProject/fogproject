<?php
/**
 * Renders one boot-menu scenario and prints the resulting boot config.
 *
 * Run as a child process by bootmenu-ipxe-output.test.php. It is a separate
 * process because several IpxeBootMenu paths end in exit() -- noMenu() and the
 * tasking path among them -- which a single-process runner could not survive,
 * and because IpxeBootMenu caches the architecture profile in a static
 * (self::$_archProfile) that a second scenario in the same process would
 * inherit.
 *
 * Usage: php bootmenu-render.php <scenario-json> <path-to-menu-class.php>
 */

require_once __DIR__ . '/bootmenu-harness.php';
$scenario = json_decode($argv[1] ?? '{}', true);
if (isset($scenario['taskOrder'])) {
    require_once __DIR__ . '/task-order-boot-fixture.php';
}
// Publishes the harness's flat FOG\ stubs -- FOGBase, Route, StorageNode,
// PXEMenuOptions -- under the bucket names both this file's `use` lines and
// IpxeBootMenu's own imports expect since Move 2. Must run before the first
// use of a bucketed name, not just before the class under test is required.
require_once __DIR__ . '/stub-buckets.php';
// The deploy policy runs for real (#2429), over the stub FOGBase and the
// VerifyDb handle below. Loaded after stub-buckets.php, so its `use` lines
// find FOG\Base\FOGBase and FOG\Items\Image.
require_once dirname(__DIR__, 2) . '/packages/web/src/Exception/DeployRefused.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/ImageIntegrity.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/ImagingEngine.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/WimEdition.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/DeployPolicy.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/ArchiveUnicast.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Base/FOGManagerController.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Managers/ImageVerificationManager.php';
// service/hostinfo.php's merge block calls ContentToken::forTask() (ADR 0046).
// A task here has no node with serveHttps set, so no query or write runs. It
// extends the stub FOGBase, so it loads after stub-buckets.php too.
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/ContentToken.php';
// The manifest ContentToken names, for a scenario with a node that can serve.
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/ContentEndpoint.php';
// And ReportToken::forTask() (#2549). With report=1 its UPDATE goes to the
// harness database, whose query() answers, so the token is minted.
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/ReportToken.php';
// And UploadToken::forTask() (#3028): without contentup=1 it sends three
// empty values and runs no query.
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/UploadToken.php';
// And FirmwareApproval::hostinfoFields() (#2457, phase 3). It reads the
// decision rows through the harness database below.
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/FirmwareApproval.php';
// And FirmwareCache::hostinfoFields() (#2874, slice 5c): the storage node a
// firmware CAB may come from.
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/FirmwareCache.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/TaskHandling/MaintenanceInventory.php';
// The menu background (#4175). It asks the real FOGPage for the identity.
require_once dirname(__DIR__, 2) . '/packages/web/src/Base/FOGPageRender.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Base/FOGPagePost.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Base/FOGPage.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Boot/MenuBackground.php';
require_once __DIR__ . '/firmware-node-fixture.php';

use FOG\Base\FOGBase;
use FOG\Router\Route;
use FOG\StubHookManager;
use FOG\StubHost;
use FOG\StubTask;

// Existing render fixtures carry a task directly. Priority scenarios load
// the same selector as production over a fixture containing the live queue.
if (isset($scenario['taskOrder'])) {
    require_once dirname(__DIR__, 2) . '/packages/web/src/TaskHandling/TaskOrder.php';
} else {
    class_alias(
        get_class(new class {
            public static function next($host)
            {
                return $host->get('task');
            }
        }),
        'FOG\\TaskHandling\\TaskOrder'
    );
}

$classFile = $argv[2] ?? '';

if (!is_array($scenario)) {
    fwrite(STDERR, "render: could not decode scenario json\n");
    exit(2);
}
if (!is_file($classFile)) {
    fwrite(STDERR, "render: no such class file: $classFile\n");
    exit(2);
}
StubTask::$saveResult = empty($scenario['taskSaveFails']);
\FOG\BootToken::$fails = !empty($scenario['bootTokenFails']);
\FOG\StoragePaths::$roots = $scenario['storagePoolRoots'] ?? [];
\FOG\StorageGroup::$groupPicks = $scenario['groupPicks'] ?? [];
\FOG\StoragePaths::$unmounted = $scenario['storagePoolsUnmountedLocally'] ?? [];
\FOG\StoragePaths::$pools = $scenario['capturePools'] ?? [];
// #2959: the stub host is a FOG\Items\Host, so the `?Host` type hints of the
// site node code take it and a host's site scope pin (`siteScopeID` in the
// scenario's host) is read.
if (!class_exists('FOG\\Items\\Host', false)) {
    class_alias('FOG\\StubHost', 'FOG\\Items\\Host');
    // A real Host also opens _recordHostArch(), which asks Architecture for a
    // row. This one finds none, so the record step ends there and writes
    // nothing.
    if (!class_exists('FOG\\Items\\Architecture', false)) {
        class_alias(
            get_class(
                new class {
                    public static function idFromName($name)
                    {
                        return 0;
                    }
                }
            ),
            'FOG\\Items\\Architecture'
        );
    }
}

/*
 * FOG_WEB_DIR decides which Secure Boot branches render: MOK.der gates the
 * attended enroll inside _enrollSecureBootChoice(), and PK/KEK/db.auth gate
 * whether _filterMenus() shows the unattended one at all. Point it at a
 * scenario-owned temp directory so every combination is reachable without
 * touching a real install.
 */
$base = sys_get_temp_dir() . '/bootmenu-test-' . getmypid() . '/';
@mkdir($base . 'service/secureboot', 0777, true);
$sbFiles = [];
if (!empty($scenario['mok'])) {
    $sbFiles[] = 'MOK.der';
}
if (!empty($scenario['authvars'])) {
    $sbFiles = array_merge($sbFiles, ['PK.auth', 'KEK.auth', 'db.auth']);
}
foreach ($sbFiles as $f) {
    file_put_contents($base . 'service/secureboot/' . $f, 'test');
}
if (!defined('FOG_WEB_DIR')) {
    define('FOG_WEB_DIR', rtrim($base, '/'));
}
/*
 * 'fognetwork' is the .fognetwork file as key => value, and 'modelTables' the
 * hardware model rows by table (#4477). The match and the catalog are the
 * real ones.
 */
if (isset($scenario['fognetwork'])) {
    $networkFile = '';
    foreach ((array)$scenario['fognetwork'] as $key => $value) {
        $networkFile .= "$key='$value'\n";
    }
    file_put_contents($base . '.fognetwork', $networkFile);
    define('FOG_BASE_DIR', rtrim($base, '/'));
    foreach ([
        'Net/NetworkServices', 'Util/HardwareModelMatcher', 'Base/FOGController',
        'Items/HardwareModelRule', 'Util/HardwareModelAssignment',
    ] as $file) {
        require_once dirname(__DIR__, 2) . "/packages/web/src/$file.php";
    }
}
\FOG\ModelCatalogLink::$tables = (array)($scenario['modelTables'] ?? []);
\FOG\ModelCatalogLink::$throws = !empty($scenario['modelReadThrows']);

/*
 * Several IpxeBootMenu paths end in exit(), so the only reliable place to clean
 * up the scenario's temp tree is a shutdown handler.
 */
register_shutdown_function(
    function () use ($base) {
        foreach (glob($base . 'service/secureboot/*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($base . '.fognetwork');
        foreach (['service/secureboot', 'service', ''] as $dir) {
            @rmdir($base . $dir);
        }
    }
);

/**
 * Default globalSettings values, mirroring commons/schema.php so the golden
 * file reflects what a stock install actually emits.
 */
FOGBase::$settings = array_merge(
    [
        'FOG_ADVANCED_MENU_LOGIN' => '0',
        'FOG_BOOT_EXIT_TYPE' => 'sanboot',
        'FOG_CAPTUREIGNOREPAGEHIBER' => '0',
        // fos#283: ships on, so the stock kernel line has no captureautorepair=.
        'FOG_CAPTURE_AUTO_REPAIR' => '1',
        'FOG_CAPTURERESIZEPCT' => '5',
        'FOG_CHANGE_HOSTNAME_EARLY' => '0',
        'FOG_DEBUG_SSH_KEYS' => '',
        'FOG_DISABLE_CHKDSK' => '1',
        // #2354: ships off, so the stock kernel line has no diskcheck=.
        'FOG_DISK_HEALTH_CHECK' => 'off',
        // #2640: ships off, so the stock kernel line has no diskselect=.
        'FOG_DISKSELECT_CONSOLE' => '0',
        'FOG_EFI_BOOT_EXIT_TYPE' => 'refind_efi',
        'FOG_IMAGE_LIST_MENU' => '0',
        'FOG_PXE_ARCHIVE_DEPLOY' => '0',
        // The deploy policy (#2429): a scenario that lists `verifiedNodes`
        // is in Require Verified, any other is Off.
        'IMAGEVERIFYDEPLOYPOLICY' => isset($scenario['verifiedNodes'])
            ? 'require'
            : 'off',
        // The validity period (schema 524): off, as a fresh install has it.
        'IMAGEVERIFYVALIDDAYS' => '0',
        'IMAGEVERIFYGLOBALENABLED' => '1',
        'IMAGEVERIFYSLEEPTIME' => '3600',
        'FOG_IPXE_BG_FILE' => 'bg.png',
        'FOG_IPXE_HOST_CPAIRS' => "cpair --foreground 1 1 ||\n"
            . "cpair --foreground 0 3 ||\ncpair --foreground 4 4 ||",
        'FOG_IPXE_INVALID_HOST_COLOURS' => 'colour --rgb 0xff0000 0 ||',
        'FOG_IPXE_MAIN_COLOURS' => "colour --rgb 0x00567a 1 ||\n"
            . "colour --rgb 0x00567a 2 ||\ncolour --rgb 0x00567a 4 ||",
        'FOG_IPXE_MAIN_CPAIRS' => 'cpair --foreground 7 --background 2 2 ||',
        'FOG_IPXE_MAIN_FALLBACK_CPAIRS' => "cpair --background 0 1 ||\n"
            . "cpair --background 1 2 ||",
        'FOG_IPXE_VALID_HOST_COLOURS' => 'colour --rgb 0x00567a 0 ||',
        // #4175: ships off, so the stock menu has the colors above.
        'FOG_IPXE_USE_SERVER_COLOR' => '0',
        'FOG_SERVER_COLOR' => '',
        'FOG_IPXE_SHOW_SERVER' => '0',
        'FOG_SERVER_LABEL' => '',
        'FOG_KERNEL_ARGS' => '',
        'FOG_KERNEL_DEBUG' => '',
        'FOG_KERNEL_LOGLEVEL' => '4',
        'FOG_KERNEL_RAMDISK_SIZE' => '275000',
        'FOG_KEYMAP' => '',
        'FOG_KEY_SEQUENCE' => '',
        'FOG_MEMTEST_KERNEL' => 'mt86plus_x86_64',
        'FOG_MULTICAST_RENDEZVOUS' => '',
        // Read only by falseTasking(), which destructures positionally;
        // stock value from commons/schema.php.
        'FOG_NONREG_DEVICE' => '',
        'FOG_PIGZ_COMP' => '6',
        'FOG_NO_MENU' => '0',
        // #198: ships in log mode; every scenario sends no SMBIOS values,
        // so the decision returns early and the MAC stays the identity.
        'FOG_HOST_IDENTIFY_SMBIOS' => 'log',
        'FOG_FIRMWARE_MAINTENANCE_HOSTS' => '0',
        'FOG_FIRMWARE_MAINTENANCE_INVENTORY' => '0',
        'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY' => '0',
        'FOG_PXE_ADVANCED' => '0',
        'FOG_PXE_BOOT_IMAGE' => 'init.xz',
        'FOG_PXE_BOOT_IMAGE_32' => 'init_32.xz',
        'FOG_PXE_BOOT_IMAGE_ARM' => 'arm_init.cpio.gz',
        'FOG_PXE_HIDDENMENU_TIMEOUT' => '3',
        'FOG_PXE_MENU_HIDDEN' => '0',
        'FOG_PXE_MENU_TIMEOUT' => '3',
        'FOG_REGISTRATION_ENABLED' => '1',
        'FOG_REGISTRATION_SB_CONFIRM_REBOOT' => '0',
        'FOG_TFTP_HOST' => '10.0.0.1',
        'FOG_TFTP_PXE_KERNEL' => 'bzImage',
        'FOG_TFTP_PXE_KERNEL_32' => 'bzImage32',
        'FOG_TFTP_PXE_KERNEL_ARM' => 'arm_Image',
        'FOG_WEB_HOST' => '10.0.0.1',
        'FOG_WIPE_TIMEOUT' => '10',
        'FOG_WEB_ROOT' => '/fog/',
    ],
    (array)($scenario['settings'] ?? [])
);

/**
 * The stock pxeMenu rows, per commons/schema.php. pxeParams is only set on
 * the rows schema.php gives one to, because _menuOpt() branches on whether a
 * row has params at all.
 *
 * @param string $extra the distinguishing param line
 *
 * @return string
 */
$loginParams = function ($extra) {
    return "login\nparams\nparam mac0 \${net0/mac}\nparam arch \${arch}\n"
        . "param username \${username}\nparam password \${password}\n"
        . "param $extra\n"
        . "isset \${net1/mac} && param mac1 \${net1/mac} || goto bootme\n"
        . "isset \${net2/mac} && param mac2 \${net2/mac} || goto bootme";
};
$rows = [
    [1, 'fog.local', 'Boot from hard disk', '1', '2', null, ''],
    [2, 'fog.memtest', 'Run Memtest86+', '0', '2', null, ''],
    [3, 'fog.reginput', 'Perform Full Host Registration and Inventory',
        '0', '0', 'mode=manreg', ''],
    [4, 'fog.keyreg', 'Update Product Key', '0', '1', null,
        $loginParams('keyreg 1')],
    [5, 'fog.reg', 'Quick Registration and Inventory', '0', '0',
        'mode=autoreg', ''],
    [6, 'fog.deployimage', 'Deploy Image', '0', '1', null,
        $loginParams('qihost 1')],
    [7, 'fog.multijoin', 'Join Multicast Session', '0', '1', null,
        $loginParams('sessionJoin 1')],
    [8, 'fog.quickdel', 'Quick Host Deletion', '0', '1', null,
        $loginParams('delhost 1')],
    [9, 'fog.sysinfo', 'Client System Information (Compatibility)',
        '0', '2', 'mode=sysinfo', ''],
    [10, 'fog.debug', 'Debug Mode', '0', '3', 'mode=onlydebug', ''],
    [11, 'fog.advanced', 'Advanced Menu', '0', '4', null, ''],
    [12, 'fog.advancedlogin', 'Advanced Menu', '0', '5', null,
        $loginParams('advLog 1')],
    [13, 'fog.approvehost', 'Approve This Host', '0', '6', null,
        $loginParams('approveHost 1')],
    [14, 'fog.enrollsecureboot', 'Enroll Secure Boot Key', '0', '2', null, ''],
    [15, 'fog.enrollsecurebootunattended',
        'Enroll Secure Boot Key (Unattended - secure boot in setup mode '
        . 'required)', '0', '2', 'mode=enrollsb', ''],
    // Schema step 546 (#2457, phase 5): registered hosts only.
    [16, 'fog.fwinventory', 'Firmware Inventory', '0', '1', null,
        $loginParams("fwTask 1\nparam fwtype inventory")],
    [17, 'fog.fwupdate', 'Firmware Update', '0', '1', null,
        $loginParams("fwTask 1\nparam fwtype update")],
];

Route::$rows = [
    'pxemenuoptions' => array_map(
        function ($r) {
            return (object)[
                'id' => $r[0],
                'name' => $r[1],
                'description' => $r[2],
                'default' => $r[3],
                'regMenu' => $r[4],
                'args' => $r[5],
                'params' => $r[6],
                'hotkey' => '0',
                'keysequence' => '',
            ];
        },
        $rows
    ),
    'storagenode' => [
        (object)[
            'id' => 1,
            'name' => 'DefaultMember',
            'ip' => '10.0.0.1',
            'path' => '/images/',
            'isEnabled' => 1,
            'isMaster' => 1,
            'tlsPin' => $scenario['storageNodePin'] ?? '',
            // The group of the node: the kernel line gives it to FOS as
            // fosscripts=, for the scripts it fetches from the FOG server.
            'storagegroupID' => 1,
        ],
    ],
    'image' => [
        (object)[
            'id' => 1, 'name' => 'Win11', 'path' => 'win11', 'isEnabled' => 1,
        ],
        (object)[
            'id' => 2, 'name' => 'Ubuntu', 'path' => 'ubuntu', 'isEnabled' => 1,
        ],
    ],
    // The firmware task types the menu creates (#2457, phase 5).
    'tasktype' => [
        (object)['id' => 1, 'name' => 'Deploy'],
        (object)['id' => 29, 'name' => 'Firmware Inventory'],
        (object)['id' => 30, 'name' => 'Firmware Update'],
    ],
    'host' => [],
    'inventory' => [],
    'ipxe' => [],
    'multicastsessionassociation' => [],
    // No additional MAC: only the one of the host itself.
    'macaddressassociation' => [],
];

/*
 * The multicast session association rows getTasking() reads for a multicast
 * task. Off unless a scenario names them.
 */
foreach ((array)($scenario['mcastAssoc'] ?? []) as $assoc) {
    Route::$rows['multicastsessionassociation'][] = (object)$assoc;
}
// 'joinSession' makes one joinable session for the sessionJoin lookup
// (#2641): ['id' => msID, 'name' => name, 'image' => image id]. It is the
// session row, and the association row that gives it its image.
// 'moreSessions' adds more sessions of the same shape after it, for a name
// that two storage groups both use.
Route::$rows['multicastsession'] = [];
$sessionFixtures = array_merge(
    empty($scenario['joinSession']) ? [] : [$scenario['joinSession']],
    (array)($scenario['moreSessions'] ?? [])
);
foreach ($sessionFixtures as $js) {
    Route::$rows['multicastsession'][] = (object)[
        'id' => $js['id'], 'name' => $js['name'], 'sessclients' => $js['sessclients'] ?? 2,
        'stateID' => 1,
    ];
    Route::$rows['multicastsessionassociation'][] = (object)[
        'id' => 90 + $js['id'], 'msID' => $js['id'], 'name' => $js['name'],
        'image' => $js['image'],
        'archiveGeneration' => $js['archiveGeneration'] ?? null,
        'imageRow' => ['id' => $js['image'], 'name' => 'img', 'path' => 'img'],
    ];
}
// 'taskTypes' adds task type rows by id, for the Deploy (1) and Join
// Multicast (8) branches (#2641). Off unless a scenario names them.
foreach ((array)($scenario['taskTypes'] ?? []) as $ttID) {
    Route::$rows['tasktype'][] = (object)['id' => (int)$ttID, 'name' => "Type $ttID"];
}
// 'imageRows' is what Route::getList('image') lists in the Deploy Image menu.
if (isset($scenario['imageRows'])) {
    Route::$rows['image'] = array_map(
        static function ($row) {
            return (object)((array)$row + ['isEnabled' => 1]);
        },
        (array)$scenario['imageRows']
    );
}
// Image rows `new Image($id)` finds, for a task whose image the session replaces.
Route::$rows['imagesbyid'] = (array)($scenario['imagesById'] ?? []);

/*
 * The inventory row Route::getList('inventory', ...) returns. Its columns go
 * through the same generateIpxeItems() as the host's, and the two records
 * share names -- the inventory list joins the host name in as `hostname` --
 * so a scenario needs to be able to plant one to exercise that overlap.
 */
if (!empty($scenario['inventoryRow'])) {
    Route::$rows['inventory'][] = (object)array_merge(
        ['id' => 1, 'hostID' => $scenario['host']['id'] ?? 1],
        (array)$scenario['inventoryRow']
    );
}

/*
 * The address of the default storage node, for a scenario that needs a node
 * other than 10.0.0.1 (an IPv6 literal, say).
 */
if (isset($scenario['storageNodeIp']) && !empty(Route::$rows['storagenode'])) {
    Route::$rows['storagenode'][0]->ip = $scenario['storageNodeIp'];
}

/*
 * The storage group of the default storage node, for a scenario that checks
 * the fosscripts= value on the kernel line.
 */
if (isset($scenario['storageNodeGroup']) && !empty(Route::$rows['storagenode'])) {
    Route::$rows['storagenode'][0]->storagegroupID = (int)$scenario['storageNodeGroup'];
}

/*
 * More fields of the default storage node, for a WIM task's transport guard
 * (#3029 U2): serveHttps, acceptUpload, ftppath, tlsPin, webroot.
 */
if (isset($scenario['storageNodeFields']) && !empty(Route::$rows['storagenode'])) {
    foreach ((array)$scenario['storageNodeFields'] as $field => $value) {
        Route::$rows['storagenode'][0]->{$field} = $value;
    }
}

/*
 * An install with no enabled storage node at all. Rare but reachable -- a
 * half-finished install, or every node disabled -- and it used to decide
 * whether the constructor emitted its header, '#!ipxe' included.
 */
if (!empty($scenario['noStorageNode'])) {
    Route::$rows['storagenode'] = [];
}

/*
 * Further nodes in the group, and the one getOverflowNode() moves an
 * over-capacity deploy to. Off unless a scenario names them.
 */
foreach ((array)($scenario['extraStorageNodes'] ?? []) as $node) {
    Route::$rows['storagenode'][] = (object)$node;
}
\FOG\StorageGroup::$overflowTo = $scenario['overflowTo'] ?? null;
// 'storageNodeInstall': a storage node renders the menu (#4193).
\FOG\StorageNode::$onNodeInstall = !empty($scenario['storageNodeInstall']);
// 'groupRefusal' makes the group's deploy pick refuse, as Require Verified
// does with no verified node (#3323); 'groupDeployNodes' are its nodes.
\FOG\StorageGroup::$optimalRefusal = $scenario['groupRefusal'] ?? null;
\FOG\StorageGroup::$deployNodes = (array)($scenario['groupDeployNodes'] ?? [1]);
// The node ids with a verified copy: the one data source of the real deploy
// policy (#2429). The mode is the IMAGEVERIFYDEPLOYPOLICY setting above.
// Reflection: the real FOGBase::$DB is protected, which is all PHPStan knows.
$verifyDbProp = new \ReflectionProperty(FOGBase::class, 'DB');
if (PHP_VERSION_ID < 80100) {
    $verifyDbProp->setAccessible(true);
}
$verifyDbProp->setValue(null, new \FOG\VerifyDb());
\FOG\VerifyDb::$verified = (array)($scenario['verifiedNodes'] ?? []);
// 'verifyReadThrows' makes ContentToken::nodeOffer()'s verified-copy read
// fail (#3029 U2).
\FOG\VerifyDb::$offerThrows = !empty($scenario['verifyReadThrows']);
\FOG\VerifyDb::$openVerifyNodes = (array)($scenario['openVerifyNodes'] ?? []);
// 'modelImages': how many enabled model images there are (#3584). 'onNode'
// renders as a storage node does.
\FOG\VerifyDb::$modelImages = (int)($scenario['modelImages'] ?? 0);
\FOG\NodeWrites::$onNode = !empty($scenario['onNode']);
// The firmwareDecision rows of a scenario (#2457, phase 3).
\FOG\VerifyDb::$firmwareRows = (array)($scenario['firmwareRows'] ?? []);
// The firmware policy of the host's hardware model (#2651, ADR 0057): a
// string, or null for a host with no model. A scenario sets 'firmwarePolicy';
// 'firmwarePolicyThrows' makes the read fail.
\FOG\VerifyDb::$firmwarePolicy = $scenario['firmwarePolicy'] ?? null;
\FOG\VerifyDb::$firmwarePolicyThrows = !empty($scenario['firmwarePolicyThrows']);
// 'manual' 1 is a pinned host; the policy read must not depend on it.
\FOG\VerifyDb::$firmwareManual = (int)($scenario['manual'] ?? 0);
/*
 * The scopes with their explicit site nodes, the storage nodes with their
 * addresses, the load of each node, and the node ids each storage group
 * finds eligible (scope-node-at-pxe-boot.test.php). The scope match and
 * the site set are the real NetworkScopes. Most scenario addresses are IP
 * literals, which nodeAddresses() returns unresolved. A few use the real
 * resolver: `localhost` and a `.invalid` name, which resolve the same on
 * any box.
 */
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/NetworkSettings.php';
require_once dirname(__DIR__, 2) . '/packages/web/src/Net/NetworkScopes.php';
// Both menus ask SiteBootFiles::pick() which site node serves the kernel and
// init (#2892 phase 2). With no scope switch on it answers null. A caller
// that wants a fixed answer (tests/lib/bootmenu-sbf-render.php) declares its
// own class first.
if (!class_exists('FOG\\Net\\SiteBootFiles', false)) {
    require_once dirname(__DIR__, 2) . '/packages/web/src/Net/SiteBootFiles.php';
}
// The WinPE file names of SiteBootFiles::winpeName() and a WinPE entry's
// initrd lines (#2914).
require_once dirname(__DIR__, 2) . '/packages/web/src/Util/WinpeStore.php';
\FOG\NetworkScopeManager::$scopes = (array)($scenario['scopes'] ?? []);
\FOG\NetworkScopeManager::$limits = (array)($scenario['menuLimits'] ?? []);
// 'siteNodeExtra': the extra addresses of a node (#4182), node id => addresses.
\FOG\NetworkScopeManager::$extra = (array)($scenario['siteNodeExtra'] ?? []);
\FOG\NetworkScopeManager::$nodes = [];
foreach ((array)($scenario['siteNodes'] ?? []) as $nodeID => $address) {
    \FOG\NetworkScopeManager::$nodes[(int)$nodeID] = [
        'name' => 'Node' . $nodeID,
        'group' => 'default',
        'address' => (string)$address,
        'extra' => \FOG\NetworkScopeManager::$extra[(int)$nodeID] ?? [],
    ];
}
\FOG\StorageNode::$loads = [];
foreach ((array)($scenario['nodeLoads'] ?? []) as $nodeID => $load) {
    \FOG\StorageNode::$loads[(int)$nodeID] = (float)$load;
}
\FOG\StorageGroup::$eligible = (array)($scenario['scopeEligible'] ?? []);
// The master node of each group (#2961): group id => node id.
\FOG\StorageGroup::$masters = (array)($scenario['groupMasters'] ?? []);
\FOG\StorageGroup::$nodeFamilyAddresses = (array)($scenario['nodeFamilyAddresses'] ?? []);
// The site child of a multicast session (#2892): the nodes that already hold
// one, the child childFor() makes (null refuses), and whether the move fails.
\FOG\SiteChildLedger::$heldNodes = (array)($scenario['mcHeldNodes'] ?? []);
\FOG\SiteChildLedger::$childFixture = isset($scenario['mcChild'])
    ? (array)$scenario['mcChild']
    : null;
\FOG\SiteChildLedger::$moveFails = !empty($scenario['mcMoveFails']);

/*
 * The host row Route::getItem('host', id) returns, which generateIpxeItems()
 * turns into `set ...` lines. Scenario-supplied extra columns land here too,
 * so a scenario can plant a secret field and assert it never reaches iPXE.
 */
$hostData = (array)($scenario['host'] ?? []);
if (isset($scenario['taskOrder'])) {
    Route::$rows['task'] = array_map(static function (array $task): object {
        return (object)$task;
    }, $scenario['taskOrder']);
    $hostData['snapinjob'] = new \FOG\Items\SnapinJob((array)($scenario['snapinJob'] ?? []));
}
if (!empty($hostData['id'])) {
    $row = ['id' => $hostData['id'], 'name' => $hostData['name'] ?? 'testhost'];
    foreach ((array)($scenario['hostRow'] ?? []) as $k => $v) {
        $row[$k] = $v;
    }
    Route::$rows['host'][] = (object)$row;
}

FOGBase::$Host = new StubHost($hostData);
FOGBase::$HookManager = new StubHookManager(
    (array)($scenario['hookMutations'] ?? []),
    (array)($scenario['hookFirstOnly'] ?? [])
);

$_GET = (array)($scenario['request'] ?? []);

/*
 * Login mode and menu visibility, for the qihost / sessionJoin scenarios
 * (forum 18086). 'login' signs the menu account in, so the constructor dispatches
 * the posted qihost or sessionJoin. 'regMenu' moves a pxemenuoptions item
 * to another regMenu value, the way an admin hides or shows it.
 */
if (!empty($scenario['login'])) {
    FOGBase::$login = new \FOG\StubLogin();
}
// A wrong password and a task type the account may not start (#2457,
// phase 5). Both off unless a scenario names them.
\FOG\StubLogin::$valid = empty($scenario['badLogin']);
// 'denyPerms': permissions the signed-in account lacks (#2645).
\FOG\StubLogin::$denyPerms = (array)($scenario['denyPerms'] ?? []);
\FOG\Authorization::$denied = array_map('intval', (array)($scenario['denyTypes'] ?? []));
// 'outOfScopeHosts': host ids outside the account's site scope (#2641).
\FOG\Authorization::$outOfScopeHosts = array_map('intval', (array)($scenario['outOfScopeHosts'] ?? []));
\FOG\Authorization::$zeroIdOutOfScope = !empty($scenario['zeroIdOutOfScope']);
\FOG\Authorization::$outOfScopeImages = array_map('intval', (array)($scenario['outOfScopeImages'] ?? []));
// 'dropItems' removes every row of that name; 'extraItems' adds a second row
// of an existing name as [name => regMenu], for the missing-row and
// duplicate-name cases.
Route::$rows['pxemenuoptions'] = array_values(
    array_filter(
        Route::$rows['pxemenuoptions'],
        function ($menuRow) use ($scenario) {
            return !in_array(
                $menuRow->name,
                (array)($scenario['dropItems'] ?? []),
                true
            );
        }
    )
);
foreach ((array)($scenario['extraItems'] ?? []) as $itemName => $regMenu) {
    Route::$rows['pxemenuoptions'][] = (object)[
        'id' => 900, 'name' => $itemName, 'description' => $itemName,
        'default' => '0', 'regMenu' => (string)$regMenu, 'args' => null,
        'params' => '', 'hotkey' => '0', 'keysequence' => '',
    ];
}
// 'menuRows' adds whole items, for the submenu tests (#2254): each is the
// fields of a row, with `parent` (an id or null) and `submenu` (0 or 1). A
// row it names is what Route::getList() hands back once schema step 486 ran.
foreach ((array)($scenario['menuRows'] ?? []) as $extraRow) {
    Route::$rows['pxemenuoptions'][] = (object)(
        (array)$extraRow + [
            'description' => $extraRow['name'], 'default' => '0',
            'regMenu' => '2', 'args' => null, 'params' => '',
            'hotkey' => '0', 'keysequence' => '', 'parent' => null,
            'submenu' => 0,
        ]
    );
}
// 'winpeMedia' adds rows: [id => [name, complete, wimImaging]]. A
// menu row names one with `winpeID`.
Route::$rows['winpemedia'] = [];
foreach ((array)($scenario['winpeMedia'] ?? []) as $mediaID => $media) {
    Route::$rows['winpemedia'][] = (object)[
        'id' => (int)$mediaID, 'name' => $media[0], 'complete' => (bool)$media[1],
        'wimImaging' => (bool)($media[2] ?? false),
    ];
}
// Menu passwords (#2254). 'menuPasswords' is [item id => the password that
// opens it]; those items are protected. 'menuLocked' locks every key.
// 'httpproto' is how the menu was fetched, http unless a scenario says https.
\FOG\PxeMenuPassword::$passwords = array_map(
    'strval',
    (array)($scenario['menuPasswords'] ?? [])
);
\FOG\PxeMenuPassword::$protected = array_map(
    'intval',
    array_keys(\FOG\PxeMenuPassword::$passwords)
);
\FOG\PxeMenuPassword::$locked = !empty($scenario['menuLocked']);
\FOG\PxeMenuPassword::$readFails = !empty($scenario['menuReadFails']);
FOGBase::$httpproto = (string)($scenario['httpproto'] ?? 'http');
// 'menuOrder' gives an item its Display Order (#2200) as [name => order];
// null is an item with no order. An item it does not name has none either,
// the way a row the fixtures above build does.
foreach ((array)($scenario['menuOrder'] ?? []) as $itemName => $order) {
    foreach (Route::$rows['pxemenuoptions'] as $menuRow) {
        if ($menuRow->name === $itemName) {
            $menuRow->order = $order;
        }
    }
}
foreach ((array)($scenario['regMenu'] ?? []) as $itemName => $regMenu) {
    foreach (Route::$rows['pxemenuoptions'] as $menuRow) {
        if ($menuRow->name === $itemName) {
            $menuRow->regMenu = (string)$regMenu;
        }
    }
}

/*
 * What getHostItem() resolved out of the request's mac0/macboot/mac1..mac7
 * fields. Set here rather than derived from 'request' because that is what
 * the real boot.php does -- it merges those fields itself and never writes a
 * 'mac' one back -- and because filter_input() has no request to read under
 * the CLI SAPI.
 */
FOGBase::$requestMacs = (array)($scenario['requestMacs'] ?? []);
FOGBase::$postedMacs = (array)($scenario['postedMacs'] ?? []);

/*
 * The client's address, for a scenario that needs it to be IPv6. Left null
 * otherwise, which is what the golden scenarios have always rendered with.
 */
FOGBase::$remoteaddr = $scenario['remoteaddr'] ?? null;

/*
 * The node's literal per IP family, for a multicast session sent in one
 * family (#2152): family => literal. Empty unless a scenario names them.
 */
\FOG\StorageGroup::$familyAddresses = (array)($scenario['familyAddresses'] ?? []);

/*
 * There is no autoloader here -- the harness requires the class file by path
 * -- so the abstract half of the menu has to be loaded first. Sourced from
 * the same directory as the class under test rather than hardcoded, so a
 * renderer living anywhere else still finds it.
 */
$baseFile = dirname($classFile) . '/BootMenuBase.php';
if (is_file($baseFile)) {
    require_once $baseFile;
}
/*
 * Same reasoning: UbootBootMenu's image-ignored path throws this rather than
 * calling exit(), so renderForHost() can be used from a process that renders
 * more than one host (UbootTftpSync). Only UbootBootMenu depends on it.
 */
/*
 * Both menus call it for the fogpin= argument. Under the harness's http
 * it returns '' without opening a connection.
 */
$pinFile = dirname($classFile) . '/FosTlsPin.php';
if (is_file($pinFile)) {
    require_once $pinFile;
}
// The WIM task boot strips the pin with WinpeConfig::barePin() (#3029).
$winpeConfigFile = dirname($classFile) . '/WinpeConfig.php';
if (is_file($winpeConfigFile)) {
    require_once $winpeConfigFile;
}
/*
 * IpxeBootMenu writes each item label through IpxeScriptCheck::menuLabel(),
 * the one name-to-label rule. It is pure (check() reads text only).
 */
$labelFile = dirname($classFile) . '/IpxeScriptCheck.php';
if (is_file($labelFile)) {
    require_once $labelFile;
}
/*
 * The audit type names the menu passes to PxeMenuPassword::audit(). Only the
 * constants are read, so the real class is loaded and never run.
 */
$auditFile = dirname($classFile, 2) . '/Audit/Audit.php';
if (is_file($auditFile)) {
    require_once $auditFile;
}
/*
 * The real form reader, not a mirror: a scenario's rawBody goes through it.
 */
$formFile = dirname($classFile) . '/IpxeForm.php';
if (is_file($formFile)) {
    require_once $formFile;
}
$haltFile = dirname($classFile) . '/UbootRenderHalted.php';
if (is_file($haltFile)) {
    require_once $haltFile;
}
/*
 * The real Secure Boot vocabulary, not a stub. It is pure, and the enrollment
 * path compares the fingerprint of the scenario's MOK.der with it.
 */
$sbStateFile = dirname($classFile) . '/SecureBootState.php';
if (is_file($sbStateFile)) {
    require_once $sbStateFile;
}
require_once $classFile;

/*
 * 'rawBody' makes the request an iPXE form POST (#2445): the body goes to a
 * temp file the real IpxeForm reads, and $_POST is what PHP would have decoded
 * from it, where a raw "+" becomes a space. 'request' still fills $_GET.
 */
if (isset($scenario['rawBody']) && class_exists('FOG\Boot\IpxeForm')) {
    $bodyFile = tempnam(sys_get_temp_dir(), 'ipxeform');
    file_put_contents($bodyFile, (string)$scenario['rawBody']);
    register_shutdown_function(function () use ($bodyFile) {
        @unlink($bodyFile);
    });
    \FOG\Boot\IpxeForm::$source = $bodyFile;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    parse_str((string)$scenario['rawBody'], $_POST);
}

/*
 * Print any host write after the script. Only the Secure Boot enrollment
 * path writes, so no other scenario's bytes change. A shutdown handler,
 * because several paths end in exit().
 */
register_shutdown_function(
    function () use ($scenario, $classFile) {
        /*
         * The fields service/hostinfo.php sends for this scenario's task,
         * built from the same fixtures the kernel line was (ADR 0023). The
         * script has no function to call, so this runs its own merge block,
         * cut out by its anchors, with the node the task recorded. Opt-in.
         */
        if (!empty($scenario['printHostinfoFields'])) {
            $source = (string)file_get_contents(
                dirname($classFile, 3) . '/service/hostinfo.php'
            );
            $from = strpos($source, "    \$HookManager->processEvent(\n        'HOST_INFO_EXPOSE'");
            $to = strpos($source, '    foreach ((array)$repFields as $key => $val) {');
            if (false === $from || false === $to || $from >= $to) {
                echo "harness: hostinfo merge block not found\n";
                return;
            }
            // The script's multicast image and storage node choice, from the
            // session lookup to the first image read. FOS adds taskinfo=1 to
            // its request only for a boot from the boot menu's kernel line.
            $nodeFrom = strpos($source, "        if (\$TaskType->isMulticast()) {\n            \$ids = ");
            $nodeTo = strpos($source, "        \$osid = \$Image->get('osID');");
            if (false === $nodeFrom || false === $nodeTo || $nodeFrom >= $nodeTo) {
                echo "harness: hostinfo node block not found\n";
                return;
            }
            // The script's engine admission (#3029): from the image read to
            // the init block. It runs before the node block, as in the script.
            $admitAnchor = "    \$TaskType = \$Task->getTaskType();\n    \$Image = \$Task->getImage();\n";
            $admitFrom = strpos($source, $admitAnchor);
            $admitTo = false === $admitFrom
                ? false
                : strpos($source, "    if (\$TaskType->isInitNeededTasking()) {", $admitFrom);
            if (false === $admitFrom || false === $admitTo) {
                echo "harness: hostinfo admission block not found\n";
                return;
            }
            $admitFrom += strlen($admitAnchor);
            if (!empty($scenario['hostinfoTaskinfo'])) {
                $_GET['taskinfo'] = '1';
            }
            // The POST body of the hostinfo.php request, apart from the
            // menu's own request: the WinPE runner is declared by POST only.
            if (isset($scenario['hostinfoPost'])) {
                $_POST = (array)$scenario['hostinfoPost'];
            }
            $Host = FOGBase::$Host;
            $Task = $Host->get('task');
            // hostinfo.php is a separate request: the task is as the render
            // above saved it, so the node getTasking() recorded is the node
            // the task names. Only the image goes back to the scenario's, so
            // hostinfo.php reconciles it itself.
            if (isset($scenario['host']['task']['imageID'])) {
                $Task->set('imageID', $scenario['host']['task']['imageID']);
            }
            // A task made by registration never went through getTasking(),
            // so it still holds the node and group it was created with.
            if (isset($scenario['hostinfoTaskNode'])) {
                $Task->set('storagenodeID', $scenario['hostinfoTaskNode'][0]);
                $Task->set('storagegroupID', $scenario['hostinfoTaskNode'][1]);
            }
            $TaskType = $Task->getTaskType();
            $Image = $Task->getImage();
            $HookManager = FOGBase::$HookManager;
            $StorageNode = null;
            $MulticastSession = null;
            $repFields = [];
            $initBlock = $TaskType->isInitNeededTasking()
                ? substr($source, $nodeFrom, $nodeTo - $nodeFrom)
                : '';
            // The firmware node offer (#2874, slice 5c). A scenario that names
            // `firmwareCacheNodes` (id => fields) gets those nodes through the
            // nodes seam; the setting and the address stay the real inputs.
            // The seams reach the call by rewriting its text, so the rewrite
            // must find it: a changed call shape stops the render.
            $fwcIo = [];
            $mergeBlock = substr($source, $from, $to - $from);
            if (isset($scenario['firmwareCacheNodes'])) {
                $nodes = [];
                foreach ((array)$scenario['firmwareCacheNodes'] as $id => $fields) {
                    $nodes[(int)$id] = fwNodeStub($fields);
                }
                $fwcIo = [
                    'nodes' => function ($ip) use ($nodes) {
                        return $nodes;
                    },
                    'url' => 'fwNodeUrl',
                    'isLocal' => function ($host) {
                        return false;
                    },
                ];
                $call = "FirmwareCache::hostinfoFields(\n"
                    . "        \$Task,\n"
                    . "        (string)FOGCore::\$remoteaddr,\n"
                    . "        [],\n"
                    . "        FOGCore::\$Host\n"
                    . "    )";
                if (false === strpos($mergeBlock, $call)) {
                    echo "harness: hostinfo FirmwareCache call not found\n";
                    return;
                }
                $mergeBlock = str_replace(
                    $call,
                    "FirmwareCache::hostinfoFields(\n"
                    . "        \$Task,\n"
                    . "        (string)FOGCore::\$remoteaddr,\n"
                    . "        \$fwcIo,\n"
                    . "        FOGCore::\$Host\n"
                    . "    )",
                    $mergeBlock
                );
            }
            // A refusal is the text the script's catch block prints, so it is
            // reported here, with the task's token hashes either way.
            try {
                eval(
                    "namespace FOG\\HostinfoParity;\n"
                    . "use FOG\\Base\\FOGBase as FOGCore;\n"
                    . "use FOG\\Boot\\BootMenuBase;\n"
                    . "use FOG\\Boot\\WinpeConfig;\n"
                    . "use FOG\\Exception\\DeployRefused;\n"
                    . "use FOG\\Items\\MulticastSession;\n"
                    . "use FOG\\Net\\ContentToken;\n"
                    . "use FOG\\Net\\FirmwareCache;\n"
                    . "use FOG\\Net\\ReportToken;\n"
                    . "use FOG\\Net\\TaskBootArm;\n"
                    . "use FOG\\Net\\UploadToken;\n"
                    . "use FOG\\Router\\Route;\n"
                    . "use FOG\\Util\\DebugSshKeys;\n"
                    . "use FOG\\Util\\ArchiveUnicast;\n"
                    . "use FOG\\Util\\DeployPolicy;\n"
                    . "use FOG\\Util\\FirmwareApproval;\n"
                    . "use FOG\\Util\\ImagingEngine;\n"
                    . "use FOG\\Util\\WimEdition;\n"
                    . substr($source, $admitFrom, $admitTo - $admitFrom)
                    . $initBlock
                    . $mergeBlock
                );
            } catch (\Exception $e) {
                echo '#hostinfo-refused ', json_encode($e->getMessage()), "\n";
                $repFields = null;
            }
            // Opt-in, so no other scenario's bytes change.
            if (!empty($scenario['printHostinfoHashes'])) {
                echo '#hostinfo-hashes ', json_encode([
                    'readTokenHash' => $Task->get('readTokenHash'),
                    'reportTokenHash' => $Task->get('reportTokenHash'),
                    'uploadTokenHash' => $Task->get('uploadTokenHash'),
                ]), "\n";
            }
            if (null === $repFields) {
                return;
            }
            echo '#hostinfo-fields ', json_encode($repFields), "\n";
            echo '#task-keys ', json_encode(\FOG\Boot\BootMenuBase::TASK_KEYS), "\n";
        }
        // What the menu and hostinfo.php armed (#2607), opt-in too.
        if (!empty($scenario['printArm'])) {
            echo '#arm ', json_encode(\FOG\TaskBootArm::$calls), "\n";
            echo '#arm-issue ', json_encode(\FOG\BootToken::$bootIps), "\n";
        }
        // Opt-in, so no other scenario's bytes change.
        if (!empty($scenario['reportAuth'])) {
            echo '#auth ', json_encode(FOGBase::$authArgs), "\n";
        }
        // What the menu asked of the menu passwords (#2254), opt-in too.
        if (!empty($scenario['reportMenuPw'])) {
            echo '#menupw ', json_encode(
                [
                    'verify' => \FOG\PxeMenuPassword::$verifyCalls,
                    'failures' => \FOG\PxeMenuPassword::$failures,
                    'audits' => \FOG\PxeMenuPassword::$audits,
                    'pinLookups' => \FOG\BootPin::$resolveCalls,
                    'authRead' => null !== FOGBase::$authArgs
                ]
            ), "\n";
        }
        // The logged faults and the hardware model reads (#4477), opt-in too.
        if (!empty($scenario['printFaults'])) {
            echo '#faults ', json_encode(\FOG\ModelCatalogLink::$faults), "\n";
            echo '#model-reads ', json_encode(\FOG\ModelCatalogLink::$reads), "\n";
        }
        // The tasks the menu asked the host to create (#2457, phase 5),
        // opt-in so no other scenario's bytes change.
        if (!empty($scenario['printTasks'])) {
            echo '#tasks ', json_encode(\FOG\StubHost::$packages), "\n";
        }
        // The scope questions the menu asked for images (#2641): the image id
        // and account each imageInScope() call received. Opt-in.
        if (!empty($scenario['printScopeCalls'])) {
            echo '#scopecalls ', json_encode(
                [
                    'image' => \FOG\BootPin::$imageCalls,
                ]
            ), "\n";
        }
        // Every createImagePackage() argument (#2640), opt-in too.
        if (!empty($scenario['printPackageArgs'])) {
            echo '#package-args ', json_encode(\FOG\StubHost::$packageArgs), "\n";
        }
        if (\FOG\HostManager::$updates) {
            echo '#harness-writes ', json_encode(\FOG\HostManager::$updates), "\n";
        }
        // The node the task records, and the nodes the overflow check was
        // asked about. Only a scenario that asks for them prints them.
        if (!empty($scenario['printTaskNode'])) {
            echo '#harness-task-node ',
                FOGBase::$Host->get('task')->get('storagenodeID'), "\n";
            echo '#harness-task-group ',
                FOGBase::$Host->get('task')->get('storagegroupID'), "\n";
            echo '#harness-overflow-asked ',
                json_encode(\FOG\StorageGroup::$overflowAsked), "\n";
            echo '#harness-node-reads ',
                \FOG\NetworkScopeManager::$nodeReads, "\n";
        }
        // The task saves and boot arms a render made (#2991). Opt-in.
        if (!empty($scenario['printTaskWrites'])) {
            echo '#harness-task-saves ', \FOG\StubTask::$saves, "\n";
            echo '#harness-arms ', count(\FOG\TaskBootArm::$calls), "\n";
        }
        // The site child calls of a multicast session (#2892): each childFor()
        // and moveTask() call. Only a scenario that asks prints them.
        if (!empty($scenario['printSiteChild'])) {
            echo '#harness-child-calls ',
                json_encode(\FOG\SiteChildLedger::$childCalls), "\n";
            echo '#harness-moves ',
                json_encode(\FOG\SiteChildLedger::$childEvents), "\n";
        }
        // The deploy policy wiring (#2429): which getter ran for which
        // image, the nodes handed to the hand-off check, and the image the
        // overflow step was given.
        if (!empty($scenario['printPolicy'])) {
            echo '#harness-picked ', json_encode(\FOG\StorageGroup::$picked), "\n";
            echo '#harness-checked ', json_encode(\FOG\VerifyDb::$queries), "\n";
            echo '#harness-overflow-image ',
                json_encode(\FOG\StorageGroup::$overflowImage), "\n";
        }
    }
);

/*
 * Derived from the filename rather than hardcoded, so the same harness renders
 * either bootloader. PSR-4 already requires the basename to match the declared
 * class exactly (bin/psr4-scan.php --check enforces it), so this cannot drift.
 */
$menuClass = '\\FOG\\Boot\\' . basename($classFile, '.php');

if (!empty($scenario['hooks'])) {
    /*
     * Hook-payload mode: what a plugin receives is not visible in the emitted
     * script, so it cannot be covered by the golden file. Swallow the script
     * and report the payloads instead.
     */
    ob_start();
    new $menuClass();
    ob_end_clean();
    echo json_encode(FOGBase::$HookManager->fired, JSON_PRETTY_PRINT), "\n";
    exit(0);
}

/*
 * The password gate of service/ipxe/advanced.php (#2254). That file runs
 * before any menu object exists, so it calls a static method; a scenario
 * names it, and this prints the answer on one line.
 */
if (!empty($scenario['advancedGate'])) {
    echo '#advgate ', json_encode($menuClass::advancedPasswordGate()), "\n";
    exit(0);
}

// The second argument is UbootBootMenu's TFTP-path mode; IpxeBootMenu
// declares no such parameter and PHP ignores the surplus argument.
/*
 * False-tasking mode. falseTasking() is not reachable from the constructor
 * without a valid login -- the menu item that leads to it posts credentials
 * and authenticateOnly() refuses unless the scenario sets 'login' -- so a
 * scenario names it directly. It is worth reaching: it is the ONLY path that boots FOS with no
 * task row behind it, and the reason it had never been rendered here is the
 * reason GH-1767 survived in it.
 *
 * The constructor's own render stays in the golden ahead of it. In the real
 * request the constructor flushes the '#!ipxe' header and then dispatches,
 * so the leading menu here is scaffolding rather than what the wire carries;
 * the subject of these two scenarios is the `kernel ... mac=` line at the end.
 */
/*
 * A TFTP file render (#2991): UbootBootMenu::buildForHost() in render-only
 * mode, the call UbootTftpSync makes. Opt-in; prints the file and stops, and
 * the shutdown handler prints what the task recorded.
 */
if (!empty($scenario['renderOnly'])) {
    echo $menuClass::buildForHost(FOGBase::$Host, true, true)['content'];
    exit(0);
}
// Only the U-Boot menu takes the output and TFTP arguments. The iPXE menu
// takes a MAC tie, and here is none.
$menu = 'UbootBootMenu' === basename($classFile, '.php')
    ? new $menuClass(true, !empty($scenario['tftp']))
    : new $menuClass();
$falseTasking = (array)($scenario['falseTasking'] ?? []);
if ($falseTasking) {
    // Built through StubTask rather than `new Image` directly: Image is
    // declared in the harness, so only a call site INSIDE the harness
    // resolves to the stub -- from here the name reaches the real model.
    $falseImage = (new \FOG\StubTask(['image' => $falseTasking]))->getImage();
    // The account that signed in. Set here, after the constructor, because a
    // 'username' in the request would send the constructor to verifyCreds().
    if (isset($scenario['falseTaskingUser'])) {
        $signedIn = new \ReflectionProperty($menu, '_signedInName');
        $signedIn->setAccessible(true);
        $signedIn->setValue($menu, $scenario['falseTaskingUser']);
    }
    // A session join of an unregistered host passes the session instead
    // (multijoin()). The session streams the scenario's image.
    if (isset($scenario['falseTaskingSession'])) {
        $menu->falseTasking(
            new \FOG\MulticastSession(
                (array)$scenario['falseTaskingSession']
                + ['imageRow' => $falseTasking]
            ),
            false
        );
    } else {
        // 'falseTaskingNoAsk' is an unattended Boot PIN: $askDisk false
        // (#2640).
        $menu->falseTasking(
            '',
            $falseImage,
            null,
            empty($scenario['falseTaskingNoAsk'])
        );
    }
    // What falseTasking() handed BootToken::issue(). The stub is
    // FOG\BootToken; stub-buckets.php publishes it as
    // FOG\TaskHandling\BootToken.
    echo "\n#boottoken ", json_encode(\FOG\BootToken::$recorded), "\n";
    // Only on request, so no golden changes (#3576).
    if (!empty($scenario['printBootTokenTask'])) {
        echo '#boottoken-task ', json_encode(\FOG\BootToken::$tasks), "\n";
    }
}

/*
 * A Boot PIN deploy of a registered host (#2640). deployImagePin() is public
 * and the PIN dispatch that reaches it needs a PIN fixture, so a scenario
 * names it: 'image' is the image row, 'askDisk' is its third argument.
 */
if (isset($scenario['deployImagePin'])) {
    $pin = (array)$scenario['deployImagePin'];
    $pinImage = (new \FOG\StubTask(['image' => (array)$pin['image']]))->getImage();
    $menu->deployImagePin($pinImage, 'tech.admin', !empty($pin['askDisk']));
}
