<?php
/**
 * A task runs on the host that the server registered or selected (#4550).
 *
 * THE BUG THIS GUARDS. After a registration, FOS can go on into the deploy in
 * the same boot. It asked for its task with the MACs of its network cards. A
 * shared adapter belongs to another host, so FOS wrote the image of that host.
 * The same happened on the task boot of a host with no primary MAC: the kernel
 * line had an empty mac=.
 *
 * What has to hold:
 *
 *   - service/auto.register.php names the host in X-FOG-Host-MAC, and the key
 *     and the settings for that MAC are the ones of this host;
 *   - it names a MAC that the caller did not send only for a host that this
 *     request made. Else the answer is `none`, and FOS restarts;
 *   - the kernel line of a task has the primary MAC, or an additional MAC that
 *     FOS can use. With none, no task starts, and the screen says what to do.
 *     A primary MAC that is ignored for imaging starts no task in any case.
 *
 * Each case is a real request in a php-cgi child on a scratch database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/registration-names-its-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('REG_NAME_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('registration-names-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    if ('' !== (string)getenv('REG_NAME_FAIL')) {
        // Each statement that matches fails, or only the n-th one, as a real
        // query error.
        $args = new \ReflectionProperty(ApiRouteSlowPdo::class, '_connArgs');
        $args->setAccessible(true);
        $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
        $link->setAccessible(true);
        $link->setValue(null, new class(...$args->getValue($link->getValue())) extends ApiRouteSlowPdo {
            private $_seen = 0;

            #[\ReturnTypeWillChange]
            public function prepare($statement, $options = [])
            {
                $nth = (int)getenv('REG_NAME_FAIL_NTH');
                if (preg_match((string)getenv('REG_NAME_FAIL'), (string)$statement) && (++$this->_seen === $nth || !$nth)) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // A boot arms its task only with a client address.
    if ('' !== (string)getenv('REG_NAME_IP')) {
        FogTestHarness::setStatic('FOGBase', 'remoteaddr', (string)getenv('REG_NAME_IP'));
    }
    if ('uboot-file' === $file) {
        // The file that UbootTftpSync writes: no board asks for it by a MAC.
        echo \FOG\Boot\UbootBootMenu::renderForHost(new \FOG\Items\Host(3));
        exit;
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registration names its host: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the MAC after a registration did not run');
    echo "SKIP registration names its host: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$setting = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
foreach (
    [
        'FOG_REGISTRATION_ENABLED' => '1', 'FOG_QUICKREG_AUTOPOP' => '1', 'FOG_QUICKREG_SYS_NAME' => 'MAC',
        'FOG_QUICKREG_IMG_WHEN_REG' => '1', 'FOG_QUICKREG_IMG_ID' => '3', 'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
        'FOG_QUICKREG_GROUP_ASSOC' => '', 'FOG_WEB_HOST' => '192.0.2.1', 'FOG_TFTP_HOST' => '192.0.2.1',
        'FOG_TFTP_PXE_KERNEL' => 'bzImage', 'FOG_PXE_BOOT_IMAGE' => 'init.xz', 'FOG_KERNEL_LOGLEVEL' => '4',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (1, 'Deploy', 'x', 'fog', 'type=down'), (4, 'Memtest86+', 'x', 'fog', '')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass) VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '/images', '/images', 10, 'x', 'x')");
$pdo->exec("INSERT INTO images (imageID, imageName, imageDesc, imagePath, imageDateTime, imageCreateBy, imageBuilding, imageSize, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled) VALUES (1, 'owner-image', '', 'ownerimage', NOW(), 'x', 0, '', 1, 1, 9, '1'), (3, 'right-image', '', 'rightimage', NOW(), 'x', 0, '', 1, 1, 9, '1')");
// An image without the row of its type is not valid.
$pdo->exec("INSERT IGNORE INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imageGroupAssoc(igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, '1'), (3, 1, '1')");

// NIC is the primary MAC of host 1, the owner of the shared adapter, which has
// a deploy of its own image. OTHER is the MAC of host 3. No host has FREE.
const NIC = '02:45:50:00:00:01';
const OTHER = '02:45:50:00:00:03';
const FREE = '02:45:50:00:00:0a';
$nic = ['45500000-0000-4000-8000-0000000000a1', 'NIC-SERIAL-1'];
$other = ['45500000-0000-4000-8000-0000000000c3', 'OTHER-SERIAL-3'];
$new = ['45500000-0000-4000-8000-0000000000f9', 'NEW-SERIAL-9'];

$reset = static function (string $mode, string $sql = '') use ($pdo, $setting, $nic, $other): void {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    foreach (['auditLog', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostCreateDate) VALUES (1, 'zz-nic', 1, '2026-01-01'), (3, 'zz-other', 3, '2026-01-01')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . NIC . "', '1', '0'), (3, '" . OTHER . "', '1', '0')");
    $row = $pdo->prepare('INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (?, ?, ?)');
    $row->execute([1, $nic[0], $nic[1]]);
    $row->execute([3, $other[0], $other[1]]);
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSGroupID, taskNFSMemberID) VALUES (81, 'zz-task', 1, 1, 1, 1, 1, 1), (83, 'zz-task', 3, 1, 1, 3, 1, 1)");
    if ('' !== $sql) {
        $pdo->exec($sql);
    }
};
$send = static function (string $file, string $body, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'REG_NAME_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), $body);
};
// $(echo "$1" | base64), as FOS builds each value.
$b64 = static function (string $value): string {
    return rtrim(chunk_split(base64_encode($value . "\n"), 76, "\n"), "\n");
};
$join = static function (array $fields): string {
    $body = [];
    foreach ($fields as $name => $value) {
        $body[] = "$name=$value";
    }
    return implode('&', $body);
};
$register = static function (array $macs, array $hw, array $more = [], array $env = [], string $file = 'service/auto.register.php') use ($send, $join, $b64): array {
    return $send($file, $join([
        'sysserial' => $b64(strtolower($hw[1])), 'sysuuid' => $b64($hw[0]), 'mbserial' => $b64('none'),
        'caseasset' => $b64('no asset tag'), 'mac' => $b64(implode('|', $macs)),
    ] + $more), $env);
};
// What FOS gets for one MAC: the host name and the image of its task.
$ask = static function (string $mac) use ($send, $b64): string {
    $key = trim($send('status/hostgetkey.php', 'mac=' . $b64($mac))['body']);
    $body = $send('service/hostinfo.php', "sysuuid=x&mac=$mac&hosttoken=$key&content=1&report=1")['body'];
    preg_match("/export hostname='([^']*)'/", $body, $m);
    preg_match("/export img='([^']*)'/", $body, $i);
    return ($m[1] ?? 'none') . ' ' . ($i[1] ?? 'none');
};
$named = static function (array $r): string {
    return $r['headers']['x-fog-host-mac'] ?? 'absent';
};
$show = static function (array $r): string {
    return ' [' . $r['status'] . ' ' . json_encode($r['headers']['x-fog-host-mac'] ?? null) . ' ' . substr($r['body'], 0, 300) . ' | ' . substr($r['log'], -400) . ']';
};
$newest = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT hostName FROM hosts WHERE hostID > 3 ORDER BY hostID DESC LIMIT 1')->fetchColumn();
};

// 1. A registration makes a host.
foreach (['off', 'register'] as $mode) {
    $reset($mode);
    $r = $register([FREE], $new);
    $t->check("1. $mode: a normal registration names its own MAC" . $show($r), FREE === $named($r) && 'Done, with imaging' === trim($r['body']));
    $t->check("1. $mode: and FOS gets the task of the new host", $newest() . ' rightimage' === $ask(FREE) && '' !== $newest());
}
$reset('off');
$r = $register([FREE, '02:45:50:00:00:0b'], $new);
$t->check('1. two cards: the first one names the host' . $show($r), FREE === $named($r));
$reset('register');
$r = $register([NIC], $new);
$mac = $named($r);
$t->check('1. a shared adapter in register mode: the generated MAC is named' . $show($r), 1 === preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/', $mac) && NIC !== $mac);
$t->check('1. a shared adapter: FOS gets the task of the new host', '' !== $newest() && $newest() . ' rightimage' === $ask($mac));
$t->check('1. a shared adapter: its own MAC gives the task of the owner, so FOS must not ask with it', 'zz-nic ownerimage' === $ask(NIC));
$reset('off');
$r = $register([FREE], $new, ['advanced' => $b64('1'), 'host' => $b64('zz-full')]);
$t->check('1. a full registration names its own MAC' . $show($r), FREE === $named($r) && 'zz-full' === $newest());

// 2. The host was there before.
$reset('register');
$r = $register([NIC], $nic);
$t->check('2. a host found by the MAC that the caller sent is named by it' . $show($r), NIC === $named($r));
$reset('off');
$r = $register(['02:45:50:00:00:0c', NIC], $nic);
$t->check('2. also when it is not the first card' . $show($r), NIC === $named($r));
foreach (['register', 'enforce'] as $mode) {
    $reset($mode);
    $r = $register([NIC], $other);
    $t->check("2. $mode: the hardware is of another host than the adapter: no host is named" . $show($r), 'none' === $named($r));
    $t->check("2. $mode: and the answer has no MAC of that host", false === stripos($r['raw'], OTHER));
}
$reset('enforce');
$r = $register([FREE], $other);
$t->check('2. enforce: a free MAC goes to the host of the hardware and names it' . $show($r), FREE === $named($r) && 'zz-other rightimage' === $ask(FREE));
// log mode writes what the hardware says and changes nothing: the MAC decides.
$reset('log');
$r = $register([FREE], $new);
$t->check('2. log: a new host is named by its MAC' . $show($r), FREE === $named($r) && $newest() . ' rightimage' === $ask(FREE));
$reset('log');
$r = $register([NIC], $other);
$t->check('2. log: the adapter names its own host, also with other hardware' . $show($r), NIC === $named($r) && false === stripos($r['raw'], OTHER));
$reset('off', "UPDATE hostMAC SET hmPending = '1' WHERE hmHostID = 1");
$r = $register([NIC], $nic);
$t->check('2. a MAC that waits for approval names no host' . $show($r), 'none' === $named($r));
$reset('enforce');
$r = $register([NIC], $other, [], ['REG_NAME_FAIL' => '/iSysserial|iSystemUUID/']);
$t->check('2. a failed read of the hardware names no host' . $show($r), 'none' === $named($r));
// The stored serial of the owner: without it, the clash with this computer is
// not seen, and the answer is the owner.
$answered = 0;
foreach (range(1, 6) as $nth) {
    $reset('register');
    $r = $register([NIC], $new, [], ['REG_NAME_FAIL' => '/^\s*SELECT\s+`hosts`\.\*/', 'REG_NAME_FAIL_NTH' => (string)$nth]);
    $t->check("2. failed host read $nth never names the owner" . $show($r), NIC !== $named($r));
    $answered += (int)(false !== strpos($r['body'], 'registered as zz-nic'));
}
$t->check('2. one of them hides the clash, so the case above is real', $answered > 0);
$reset('off');
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '02:45:50:00:00:0d', '0', '1')");
$r = $register(['02:45:50:00:00:0d', NIC], $nic);
$t->check('2. of two cards, the one that waits for approval is not named' . $show($r), NIC === $named($r));

// 2b. The MACs tie between hosts, and the hardware decides (#4506).
$reset('register');
$r = $register([NIC, OTHER], $other);
$t->check('2b. a tie that the hardware settles names that host, by its own MAC' . $show($r), OTHER === $named($r) && false !== strpos($r['body'], 'registered as zz-other') && 'zz-other rightimage' === $ask(OTHER));
$r = $register([NIC, OTHER], $other, [], [], 'service/man.hostexists.php');
$t->check('2b. the check of the same computer sends no header' . $show($r), 'absent' === $named($r));
$reset('register');
$r = $register([NIC, OTHER], $new);
$t->check('2b. a tie that nothing settles names no host' . $show($r), 'none' === $named($r) && '' === $newest());
// Both hosts have the MACs of the computer as additional ones only.
$shared = "UPDATE hostMAC SET hmPrimary = '0'";
$reset('enforce', $shared);
$r = $register([FREE, NIC, OTHER], $other);
$t->check('2b. the host of the hardware gets the free MAC and is named by it' . $show($r), FREE === $named($r) && 'zz-other rightimage' === $ask(FREE));
$reset('register', $shared);
$r = $register([NIC, OTHER], $new);
$mac = $named($r);
$t->check('2b. a new computer on shared adapters is named by its generated MAC' . $show($r), 1 === preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/', $mac) && !in_array($mac, [NIC, OTHER], true));
$t->check('2b. and FOS gets the task of the new host', '' !== $newest() && $newest() . ' rightimage' === $ask($mac));

// 3. No host.
$reset('off', "UPDATE hosts SET hostName = '" . str_replace(':', '', FREE) . "' WHERE hostID = 3");
$r = $register([FREE], $new);
$t->check('3. a refused registration names no host' . $show($r), 'none' === $named($r) && '' === $newest());
$reset('off');
$r = $register([NIC], $nic, [], [], 'service/man.hostexists.php');
$t->check('3. the check before a registration sends no header' . $show($r), 'absent' === $named($r));
$setting->execute(['FOG_REGISTRATION_ENABLED', '0']);
$r = $register([FREE], $new);
$t->check('3. registration off: no header' . $show($r), 'absent' === $named($r));
$setting->execute(['FOG_REGISTRATION_ENABLED', '1']);

// 4. The boot of a task. The hardware finds host 3; the adapter is of host 1.
$boot = static function (string $card = NIC, array $env = []) use ($send, $join, $other): array {
    return $send('service/ipxe/boot.php', $join(['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => $card, 'sysuuid' => $other[0], 'sysserial' => $other[1]]), $env);
};
$uboot = static function (string $card) use ($send): array {
    return $send('service/uboot/boot.php', '', ['REQUEST_METHOD' => 'GET', 'QUERY_STRING' => 'mac=' . $card]);
};
$ubootFile = static function (array $env = []) use ($send): array {
    return $send('uboot-file', '', $env);
};
// The mac= of the first kernel line of a task, or null when no task starts.
$line = static function (array $r): ?string {
    return preg_match('/^\s*(?:kernel \S+|append) .*?\smac=(\S*) .*taskinfo=1/m', $r['body'], $m) ? $m[1] : null;
};
$says = static function (array $r, string $text = 'The task does not start'): bool {
    return false !== strpos($r['body'], $text);
};
$addOne = 'this host has no MAC address that FOG can use. Add one to the host in FOG.';
$approve = 'waits for approval. Approve it in FOG.';
$unignore = 'is ignored for imaging. Turn off Ignore Imaging for it in FOG, or add another one.';
$noRead = 'the FOG server could not read its database. This computer tries again at its next network boot.';
$additional = "UPDATE hostMAC SET hmPrimary = '0' WHERE hmHostID = 3";
$reset('register');
$r = $boot();
$t->check('4. a host with a primary MAC boots with it' . $show($r), OTHER === $line($r) && !$says($r));
$reset('register', $additional);
$r = $boot();
$t->check('4. only an additional MAC: the kernel line has it' . $show($r), OTHER === $line($r) && !$says($r));
$t->check('4. only an additional MAC: FOS gets the task of the host', 'zz-other rightimage' === $ask(OTHER));
$reset('off', $additional);
$r = $uboot(OTHER);
$t->check('4. U-Boot: only an additional MAC: the kernel line has it' . $show($r), OTHER === $line($r));
$reset('log');
$r = $boot(OTHER);
$t->check('4. log mode: the kernel line has the MAC of the host' . $show($r), OTHER === $line($r) && !$says($r));
$reset('log');
$r = $boot();
$t->check('4. log mode: the adapter selects its own host, and the line names that one' . $show($r), NIC === $line($r) && false !== strpos($r['body'], 'hostname=zz-nic'));

foreach (
    [
        'no MAC' => ['DELETE FROM hostMAC WHERE hmHostID = 3', $addOne],
        'only a MAC that waits for approval' => ["UPDATE hostMAC SET hmPrimary = '0', hmPending = '1' WHERE hmHostID = 3", $approve],
        'only a MAC that is ignored for imaging' => ["UPDATE hostMAC SET hmPrimary = '0', hmIgnoreImaging = '1' WHERE hmHostID = 3", $unignore],
        'a primary MAC that waits for approval' => ["UPDATE hostMAC SET hmPending = '1' WHERE hmHostID = 3", $approve],
    ] as $label => list($sql, $text)
) {
    $reset('register', $sql);
    $r = $boot();
    $t->check("5. $label: no task starts, and the screen names the step" . $show($r), null === $line($r) && $says($r, $text));
    $t->check("5. $label: the task still waits", 1 === (int)$pdo->query('SELECT taskStateID FROM tasks WHERE taskID = 83')->fetchColumn());
    $r = $ubootFile();
    $t->check("5. U-Boot, $label: the same, and the board boots its disk" . $show($r), null === $line($r) && $says($r, $text) && false !== strpos($r['body'], 'localboot 0'));
}
// A primary MAC that is ignored for imaging keeps the notice that it had.
$ignored = "UPDATE hostMAC SET hmIgnoreImaging = '1' WHERE hmHostID = 3";
$reset('register', $ignored);
$r = $boot();
$t->check('5. an ignored primary MAC: the notice, and no task' . $show($r), null === $line($r) && $says($r, 'set to be ignored for imaging tasks') && !$says($r));
$r = $ubootFile();
$t->check('5. U-Boot, an ignored primary MAC: the notice, and no task' . $show($r), null === $line($r) && $says($r, 'set to be ignored for imaging.') && !$says($r));
// Also with a usable additional MAC: the ignored primary MAC stops the boot,
// so the task is not changed.
$task = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM tasks WHERE taskID = 83')->fetch(\PDO::FETCH_ASSOC);
};
$additionalMac = "INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (3, '02:45:50:00:00:0e', '0', '0')";
// No node recorded and a client address, so a boot has something to write.
$noNode = 'UPDATE tasks SET taskNFSGroupID = 0, taskNFSMemberID = 0 WHERE taskID = 83';
$ip = ['REG_NAME_IP' => '192.0.2.10'];
$reset('register', $ignored);
$pdo->exec($additionalMac);
$pdo->exec($noNode);
$before = $task();
$r = $boot(NIC, $ip);
$t->check('5. an ignored primary MAC and an additional one: the notice, and no task' . $show($r), null === $line($r) && $says($r, 'set to be ignored for imaging tasks') && !$says($r));
$t->check('5. an ignored primary MAC and an additional one: the task row is not changed', $before === $task());
$reset('register', "UPDATE hostMAC SET hmPending = '1' WHERE hmHostID = 3");
$pdo->exec($additionalMac);
$pdo->exec($noNode);
$r = $boot(NIC, $ip);
$t->check('5. hmPending on the primary MAC: the kernel line has the additional one' . $show($r), '02:45:50:00:00:0e' === $line($r) && !$says($r));
$after = $task();
$t->check('5. a boot that starts records the node and arms the task', 1 === (int)$after['taskNFSMemberID'] && '192.0.2.10' === $after['taskBootIP']);
// A primary MAC that matches the pending MAC filter is not one to use.
$setting->execute(['FOG_QUICKREG_PENDING_MAC_FILTER', OTHER]);
$reset('register');
$r = $boot();
$t->check('5. a filtered primary MAC: no task starts, and the screen says to add one' . $show($r), null === $line($r) && $says($r, $addOne));
$r = $ubootFile();
$t->check('5. U-Boot, a filtered primary MAC: the same' . $show($r), null === $line($r) && $says($r, $addOne));
$reset('register');
$pdo->exec($additionalMac);
$r = $boot();
$t->check('5. a filtered primary MAC and an additional one: the kernel line has the additional one' . $show($r), '02:45:50:00:00:0e' === $line($r) && !$says($r));
$setting->execute(['FOG_QUICKREG_PENDING_MAC_FILTER', '']);
// A failed read of the MACs is not a host with no MAC.
$failMacs = ['REG_NAME_FAIL' => '/^\s*SELECT.*FROM\s+`hostMAC`.*hmHostID/is'];
$reset('register', 'DELETE FROM hostMAC WHERE hmHostID = 3');
$r = $boot(NIC, $failMacs);
$t->check('5. a failed read: no task starts, and the screen says to boot again' . $show($r), null === $line($r) && $says($r, $noRead) && !$says($r, $addOne));
$r = $ubootFile($failMacs);
$t->check('5. U-Boot, a failed read: the same' . $show($r), null === $line($r) && $says($r, $noRead));
$reset('register', 'DELETE FROM hostMAC WHERE hmHostID = 3');
$pdo->exec('UPDATE tasks SET taskTypeID = 4 WHERE taskID = 83');
$r = $boot();
$t->check('5. a memory test needs no MAC and still starts' . $show($r), !$says($r) && false !== stripos($r['body'], 'memtest'));


// 6. The whole way of a computer with no usable serial on the adapter, with the
// owner's deploy queued all the time (#4642).
$laptop = ['45500000-0000-4000-8000-0000000000e7', 'To be filled by O.E.M.'];
$menu = static function (string $card, array $hw) use ($send, $join): array {
    return $send('service/ipxe/boot.php', $join(['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => $card, 'sysuuid' => $hw[0], 'sysserial' => $hw[1]]));
};
$ownerRow = static function () use ($pdo): array {
    return [
        $pdo->query('SELECT * FROM tasks WHERE taskID = 81')->fetch(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM inventory WHERE iHostID = 1')->fetch(\PDO::FETCH_ASSOC),
    ];
};
$reset('register');
$before = $ownerRow();
$r = $menu(NIC, $laptop);
$t->check('6. first boot: the menu runs no task of the owner' . $show($r), null === $line($r) && false === strpos($r['body'], 'zz-nic'));
$r = $register([NIC], $laptop);
$mac = $named($r);
$t->check('6. registration with a deploy in the same boot names the new host' . $show($r), 'Done, with imaging' === trim($r['body']) && NIC !== $mac && 'none' !== $mac);
$t->check('6. FOS gets the task of the new host', $newest() . ' rightimage' === $ask($mac));
$id = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
$r = $send('service/inventory.php', $join(['mac' => $b64($mac), 'sysuuid' => $b64($laptop[0]), 'sysserial' => $b64($laptop[1]), 'sysproduct' => $b64('Laptop')]));
$t->check(
    '6. the inventory lands on the new host' . $show($r),
    'Done' === trim($r['body']) && 'Laptop' === $pdo->query("SELECT iSysproduct FROM inventory WHERE iHostID = $id")->fetchColumn()
);
$r = $menu(NIC, $laptop);
$t->check('6. second boot: the menu finds the new host and starts its task' . $show($r), $mac === $line($r) && false === strpos($r['body'], 'zz-nic'));
$t->check('6. the task of the owner is still queued, and its row and inventory are unchanged', $before === $ownerRow() && 1 === (int)$before[0]['taskStateID']);

$t->finish();
