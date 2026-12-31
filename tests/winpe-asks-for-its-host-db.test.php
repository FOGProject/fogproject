<?php
/**
 * WinPE runs the task of the host that the boot menu selected (#4563).
 *
 * THE BUG THIS GUARDS. WinPE asked for its task with the MACs of its network
 * cards. A shared adapter belongs to another host. So WinPE got the WIM task
 * of that host, or it was refused the Partclone task of that host and then
 * reported an error, which ended that task.
 *
 * Each step is a real request in a php-cgi child on a scratch database, and
 * passes on only what the one before it answered:
 *
 *   service/ipxe/boot.php -> its `param` lines -> service/winpe/config.php ->
 *   fog.ini -> hostgetkey.php -> hostinfo.php -> taskerror.php or
 *   Pre_Stage1.php
 *
 * The part of fogwinpe.ps1 is in $winpe below: it posts the MAC of fog.ini,
 * or the MACs of the cards when there is none, as an older server gives it.
 * tests/winpe/fogwinpe.Tests.ps1 runs the script itself.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/winpe-asks-for-its-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('WINPE_HOST_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('winpe-host-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    $GLOBALS['DB'] = FogTestHarness::getStatic('FOGBase', 'DB');
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '198.51.100.40');
    // Every storage node answers the online probe.
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
        public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
        {
            return [true];
        }
    });
    if ('' !== (string)getenv('WINPE_HOST_FAIL')) {
        // Each statement that matches fails as a real query error.
        $args = new \ReflectionProperty(ApiRouteSlowPdo::class, '_connArgs');
        $args->setAccessible(true);
        $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
        $link->setAccessible(true);
        $link->setValue(null, new class(...$args->getValue($link->getValue())) extends ApiRouteSlowPdo {
            #[\ReturnTypeWillChange]
            public function prepare($statement, $options = [])
            {
                if (preg_match((string)getenv('WINPE_HOST_FAIL'), (string)$statement)) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE asks for its host: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the host of a WinPE boot did not run');
    echo "SKIP WinPE asks for its host: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$setting = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
foreach (
    [
        'FOG_WEB_HOST' => '192.0.2.1', 'FOG_WEB_ROOT' => '/fog/', 'FOG_TFTP_HOST' => '192.0.2.1',
        'FOG_USED_TASKS' => '1,15,17', 'FOG_HOSTKEY_ALLOWED_SOURCES' => '',
        'FOG_TFTP_PXE_KERNEL' => 'bzImage', 'FOG_PXE_BOOT_IMAGE' => 'init.xz', 'FOG_KERNEL_LOGLEVEL' => '4',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
$sha = str_repeat('b', 64);
$pin = str_repeat('A', 43) . '=';
foreach (
    [
        "INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x'), (3, 'In-Progress', '', 3, 'x'), (6, 'Failed', '', 6, 'x')",
        "INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (1, 'Deploy', 'x', 'fog', 'type=down')",
        "INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')",
        'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmTlsPin, ngmServeHttps, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass)'
            . " VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '$pin', 1, '/images', '/images', 10, 'x', 'x')",
        "INSERT IGNORE INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')",
        // 1 and 3 are WIM images, 2 is a Partclone image.
        'INSERT INTO images (imageID, imageName, imageDesc, imagePath, imageDateTime, imageCreateBy, imageBuilding, imageSize, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled, imageEngine, imageGeneration, imageWimIndex, imageWimAppliedBytes)'
            . " VALUES (1, 'owner-image', '', 'ownerimage', NOW(), 'x', 0, '', 1, 1, 9, '1', 'wim', 4, 1, 1000),"
            . " (2, 'owner-linux', '', 'ownerlinux', NOW(), 'x', 0, '', 1, 1, 9, '1', 'partclone', 2, 0, 0),"
            . " (3, 'right-image', '', 'rightimage', NOW(), 'x', 0, '', 1, 1, 9, '1', 'wim', 4, 1, 1000)",
        "INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, '1'), (2, 1, '1'), (3, 1, '1')",
        "INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSHA256) VALUES (1, 4, 'image.wim', 10, '$sha'), (3, 4, 'image.wim', 10, '$sha')",
        "INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState, ivLastSuccessGeneration) VALUES (1, 1, 4, 'verified', 4), (2, 1, 2, 'verified', 2), (3, 1, 4, 'verified', 4)",
        'INSERT INTO winpeMedia (wpmID, wpmName, wpmWimImaging, wpmBcdSHA256, wpmBcdSize, wpmSdiSHA256, wpmSdiSize, wpmWimSHA256, wpmWimSize)'
            . " VALUES (5, 'pe', 1, '$sha', 1, '$sha', 1, '$sha', 1)",
    ] as $sql
) {
    $pdo->exec($sql);
}

// NIC is the MAC of host 1, the owner of the shared adapter. OTHER and MORE
// are MACs of host 3, whose hardware boots here.
const NIC = '02:45:63:00:00:01';
const OTHER = '02:45:63:00:00:03';
const MORE = '02:45:63:00:00:0e';
$hardware = ['45630000-0000-4000-8000-0000000000c3', 'OTHER-SERIAL-3'];

// The rows one case starts from: task 81 of host 1, task 83 of host 3.
$reset = static function (int $ownerImage = 1, string $sql = '') use ($pdo, $setting, $hardware): void {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
    foreach (['auditLog', 'taskLog', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostCreateDate) VALUES (1, 'zz-owner', $ownerImage, '2026-01-01'), (3, 'zz-other', 3, '2026-01-01')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . NIC . "', '1', '0'), (3, '" . OTHER . "', '1', '0')");
    $pdo->prepare('INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (3, ?, ?)')->execute($hardware);
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSGroupID, taskNFSMemberID) VALUES (81, 'zz-task', 1, 1, 1, $ownerImage, 1, 1), (83, 'zz-task', 3, 1, 1, 3, 1, 1)");
    if ('' !== $sql) {
        $pdo->exec($sql);
    }
};
$send = static function (string $file, array $post, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'WINPE_HOST_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
        'HTTP_HOST' => '192.0.2.1',
        'SERVER_ADDR' => '192.0.2.1',
        'REMOTE_ADDR' => '198.51.100.40',
    ]), http_build_query($post, '', '&', PHP_QUERY_RFC3986));
};
// The boot menu, for the hardware of host 3 on one network card.
$boot = static function (string $card, array $env = []) use ($send, $hardware): array {
    return $send('service/ipxe/boot.php', [
        'arch' => 'x86_64', 'platform' => 'efi', 'mac0' => $card, 'sysuuid' => $hardware[0], 'sysserial' => $hardware[1],
    ], $env);
};
$startsWinpe = static function (array $r): bool {
    return false !== strpos($r['body'], '/service/ipxe/wimboot || goto winpetaskfailed');
};
$show = static function (array $r): string {
    preg_match_all('/^echo (?!Booting).*$/m', $r['body'], $m);
    return ' [' . $r['status'] . ' ' . implode(' | ', array_slice($m[0], 0, 3)) . ' ... ' . substr($r['body'], -300) . ' | ' . substr($r['log'], -300) . ']';
};
// The fog.ini of a boot, as [field => value].
$ini = static function (array $r) use ($send): array {
    preg_match_all('/^param (fog\w+) (\S+) \|\| goto winpetaskfailed$/m', $r['body'], $m);
    $body = $send('service/winpe/config.php', $m[1] ? array_combine($m[1], $m[2]) : [])['body'];
    preg_match_all('/^(\w+)=(.*)$/m', $body, $m);
    return $m[1] ? array_combine($m[1], $m[2]) : [];
};
/*
 * What fogwinpe.ps1 does with that file on a computer with one network card:
 * 'host image task', and the check-in answer. After a refusal it reports an
 * error with the same MAC.
 */
$winpe = static function (array $ini, string $card) use ($send): string {
    $mac = $ini['fogmac'] ?? $card;
    $key = trim($send('status/hostgetkey.php', ['mac' => $mac])['body']);
    $body = $send('service/hostinfo.php', [
        'mac' => $mac, 'hosttoken' => $key, 'taskinfo' => '1', 'report' => '1', 'content' => '1', 'contentup' => '1',
        'engine' => 'wim', 'winpever' => '1',
    ])['body'];
    preg_match_all("/export (\w+)='([^']*)'/", $body, $m);
    $info = $m[1] ? array_combine($m[1], $m[2]) : [];
    if (!isset($info['type'])) {
        $send('service/taskerror.php', ['mac' => $mac, 'type' => 'error', 'script' => 'fogwinpe', 'text' => 'refused']);
        return 'refused: ' . $body;
    }
    $in = $send('service/Pre_Stage1.php', [
        'mac' => $mac, 'type' => 'down', 'engine' => 'wim', 'winpever' => '1', 'taskid' => $info['fogtaskid'] ?? '',
    ]);
    return "{$info['hostname']} {$info['img']} " . ($info['fogtaskid'] ?? 'no task ID') . ' ' . trim($in['body']);
};
$state = static function (int $task) use ($pdo): int {
    return (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $task")->fetchColumn();
};

foreach (['WIM' => 1, 'Partclone' => 2] as $engine => $image) {
    $reset($image);
    $r = $boot(NIC);
    $t->check("shared adapter, a $engine task waits for its owner: WinPE starts" . $show($r), $startsWinpe($r));
    $file = $ini($r);
    $t->check(
        "shared adapter, $engine: fog.ini names the selected host and its task " . json_encode($file),
        OTHER === ($file['fogmac'] ?? null) && '83' === ($file['fogtaskid'] ?? null)
    );
    $got = $winpe($file, NIC);
    $t->check("shared adapter, $engine: WinPE runs the task of the selected host [$got]", 'zz-other rightimage 83 ##@GO' === $got);
    $t->check(
        "shared adapter, $engine: the task of the owner still waits, with no report " . $state(81),
        1 === $state(81) && 3 === $state(83)
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM taskLog WHERE taskID = 81')->fetchColumn()
    );
}

$reset();
$got = $winpe($ini($boot(OTHER)), OTHER);
$t->check("its own adapter: WinPE runs its task [$got]", 'zz-other rightimage 83 ##@GO' === $got && 1 === $state(81));

$reset(1, "UPDATE hostMAC SET hmPrimary = '0' WHERE hmHostID = 3");
$got = $winpe($ini($boot(NIC)), NIC);
$t->check("no primary MAC: WinPE asks by the additional one [$got]", 'zz-other rightimage 83 ##@GO' === $got && 1 === $state(81));

foreach (
    [
        'no MAC' => ['DELETE FROM hostMAC WHERE hmHostID = 3', 'this host has no MAC address that FOG can use.'],
        'only a MAC that waits for approval' => ["UPDATE hostMAC SET hmPrimary = '0', hmPending = '1' WHERE hmHostID = 3", 'waits for approval.'],
        'only an additional MAC that is ignored for imaging' => ["UPDATE hostMAC SET hmPrimary = '0', hmIgnoreImaging = '1' WHERE hmHostID = 3", 'is ignored for imaging.'],
    ] as $label => list($sql, $text)
) {
    $reset(1, $sql);
    $r = $boot(NIC);
    $t->check("$label: WinPE does not start, and the screen says why" . $show($r), !$startsWinpe($r) && false !== strpos($r['body'], $text));
    $t->check("$label: both tasks still wait", 1 === $state(81) && 1 === $state(83));
}

// A failed read names no host, and never another one.
$reset(1, "UPDATE hostMAC SET hmPrimary = '0' WHERE hmHostID = 3");
$r = $boot(NIC, ['WINPE_HOST_FAIL' => '/SELECT.+FROM\s+`hostMAC`/is']);
$t->check('a failed read of the MACs: no WinPE' . $show($r), !$startsWinpe($r) && false === strpos($r['body'], 'fogmac'));
$t->check('a failed read of the MACs: both tasks still wait', 1 === $state(81) && 1 === $state(83));

// The task is canceled and another one made between the menu and WinPE.
$reset();
$file = $ini($boot(NIC));
$pdo->exec('UPDATE tasks SET taskID = 84 WHERE taskID = 83');
$in = $send('service/Pre_Stage1.php', ['mac' => $file['fogmac'] ?? NIC, 'type' => 'down', 'engine' => 'wim', 'winpever' => '1', 'taskid' => $file['fogtaskid'] ?? '']);
$t->check(
    'another task of the same host: the check-in refuses the first one' . $show($in),
    'none' === ($in['headers']['x-fog-task'] ?? null) && 1 === $state(84)
);

$t->finish();
