<?php
/**
 * Temporary firmware maintenance through the real entry points (#3146).
 *
 * THE RISK. The host and the task are committed while the boot script is made.
 * A fault after that leaves a machine at a dead menu and a MAC that stays
 * reserved. A temporary host is also found by its MAC, which anybody on the
 * network can send, so no endpoint may write to it or answer it for the MAC
 * alone.
 *
 * WHAT THIS DRIVES, each in a php-cgi child on a real scratch database:
 *   - service/ipxe/boot.php: both modes start and print their kernel line,
 *     and each refusal and each fault leaves no host and no task;
 *   - service/inventory.php, status/hostgetkey.php, service/hostinfo.php,
 *     service/Pre_Stage1.php, service/Post_Wipe.php, service/taskerror.php:
 *     a MAC with no proof is refused, the proof is accepted;
 *   - the REST lists and single rows: no temporary host and none of its rows;
 *   - the release page: refused with no CSRF token, done with one.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: php tests/maintenance-boot-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\TaskType;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/web-page-form-cgi.php';

// ---------------------------------------------------------------- child mode
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
$file = (string)getenv('MAINTENANCE_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('maintenance-boot-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    if ('page' === $file) {
        webPageFormDispatch(new User(12), ['*']);
        exit;
    }
    // Some endpoints read the database through the global, as LoadGlobals sets it.
    $GLOBALS['DB'] = FogTestHarness::getStatic('FOGBase', 'DB');
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP maintenance boot: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the maintenance boot cases did not run');
    echo "SKIP maintenance boot: no php-cgi binary\n";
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
        'FOG_WEB_HOST' => '192.0.2.1',
        'FOG_TFTP_HOST' => '192.0.2.1',
        'FOG_TFTP_PXE_KERNEL' => 'bzImage',
        'FOG_PXE_BOOT_IMAGE' => 'init.xz',
        'FOG_KERNEL_LOGLEVEL' => '4',
        // The ship default: an unregistered machine sees its menu entries.
        'FOG_REGISTRATION_ENABLED' => '1',
        Host::MAINTENANCE_ENABLED => '1',
        'FOG_FIRMWARE_MAINTENANCE_INVENTORY' => '1',
        'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY' => '1',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
// The ids and names of commons/schema.php. The children read them by name.
$states = [
    1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete', 5 => 'Canceled',
    6 => 'Failed', 7 => 'No Report',
];
foreach ($states as $id => $name) {
    $pdo->prepare("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (?, ?, '', ?, 'x')")
        ->execute([$id, $name, $id]);
}
$pdo->exec(
    'INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES ('
    . TaskType::FIRMWARE_INVENTORY . ", 'Firmware Inventory', 'microchip', 'fog', 'mode=firmware')"
);
// The word the menu user signs in with, made for this run.
$word = bin2hex(random_bytes(8));
$account = $pdo->prepare('INSERT INTO users (uId, uName, uPass) VALUES (?, ?, ?)');
$account->execute([10, 'tech', password_hash($word, PASSWORD_BCRYPT, ['cost' => 4])]);
$account->execute([11, 'other', password_hash($word, PASSWORD_BCRYPT, ['cost' => 4])]);
$account->execute([12, 'administrator', 'x']);
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (10, 'inventory'), (12, 'admin')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (10, 'tasktype.29'), (12, '*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (10, 10), (12, 12)');
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'registered')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '02:00:00:00:01:01', 1)");
$pdo->exec("INSERT INTO inventory (iHostID, iSysserial) VALUES (1, 'REGULAR')");
$pdo->exec(
    'INSERT INTO pxeMenu (pxeName, pxeDesc, pxeParams, pxeRegOnly, pxeArgs, pxeDefault) VALUES '
    . "('fog.fwmaintenance.inventory', 'Inventory', '', 0, '', 0), "
    . "('fog.fwmaintenance.availability', 'Availability', '', 0, '', 0)"
);

$send = static function (string $file, array $fields) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, [
        'MAINTENANCE_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
};
$menu = static function (string $mac, string $mode, string $user = 'tech', array $more = []) use ($send, $word): array {
    return $send('service/ipxe/boot.php', $more + [
        'mac0' => $mac, 'arch' => 'x86_64', 'platform' => 'efi',
        'username' => $user, 'password' => $word,
        'fwTask' => '1', 'fwtype' => 'maintenance-' . $mode,
    ]);
};
$count = static function (string $table, string $where = '1=1') use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
};
$clean = static function () use ($count): bool {
    return 0 === $count('hosts', 'hostMaintenanceOnly = 1') && 0 === $count('tasks') && 1 === $count('hostMAC');
};
$show = static function (array $r): string {
    $log = preg_replace('/^.*session directory.*\n/m', '', $r['log']);
    return ' [' . $r['status'] . ' ' . substr($r['body'], 0, 600) . ' | ' . substr($log, -600) . ']';
};

// 1. What is refused leaves nothing behind.
$r = $menu('02:00:00:00:02:09', 'inventory', 'other');
$t->check('an account that may not start the task type is refused' . $show($r), $clean()
    && false !== strpos($r['body'], 'may not start'));
$r = $menu('02:00:00:00:01:01', 'inventory');
$t->check('a registered host cannot take the temporary path' . $show($r), $clean());
$pdo->exec("UPDATE pxeMenu SET pxeRegOnly = 1 WHERE pxeName = 'fog.fwmaintenance.inventory'");
$r = $menu('02:00:00:00:02:09', 'inventory');
$t->check('an entry this machine does not see is refused' . $show($r), $clean()
    && false === strpos($r['body'], 'fwmaintenance=inventory'));
$pdo->exec("UPDATE pxeMenu SET pxeRegOnly = 0 WHERE pxeName = 'fog.fwmaintenance.inventory'");
// The audit row is written inside the transaction, so its fault undoes all.
$pdo->exec("CREATE TRIGGER noAudit BEFORE INSERT ON auditLog FOR EACH ROW BEGIN"
    . " IF NEW.alType LIKE 'firmware.maintenance.%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF; END");
$r = $menu('02:00:00:00:02:09', 'inventory');
$pdo->exec('DROP TRIGGER noAudit');
$t->check('a fault answers the menu and leaves no host and no task' . $show($r), $clean()
    && false !== strpos($r['body'], 'Could not start temporary firmware maintenance.')
    && false === strpos($r['body'], 'fixture'));

// 2. Both modes start.
$boot = [];
foreach (['inventory' => '02:00:00:00:02:01', 'availability' => '02:00:00:00:02:02'] as $mode => $mac) {
    $r = $menu($mac, $mode);
    $row = $pdo->query("SELECT * FROM tasks WHERE taskMaintenanceMode = '$mode'")->fetch(\PDO::FETCH_ASSOC) ?: [];
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $m);
    $boot[$mode] = ['mac' => $mac, 'proof' => $m[1] ?? '', 'task' => (int)($row['taskID'] ?? 0),
        'host' => (int)($row['taskHostID'] ?? 0)];
    $t->check("$mode: the menu starts FOS with the task" . $show($r), 200 === $r['status']
        && 1 === preg_match('/^kernel .* mode=firmware /m', $r['body'])
        && false !== strpos($r['body'], " fwmaintenance=$mode")
        && false !== strpos($r['body'], "\nboot")
        && false === strpos($r['body'], 'Could not start'));
    $t->check("$mode: the line carries the proof of the stored task", '' !== $boot[$mode]['proof']
        && hash('sha256', $boot[$mode]['proof']) === ($row['taskTokenHash'] ?? null));
    $kernel = 1 === preg_match('/^kernel .*$/m', $r['body'], $line) ? $line[0] : '';
    $t->check(
        "$mode: the line names the FOG server, no image and no taskinfo: "
            . str_replace($boot[$mode]['proof'], 'PROOF', $kernel),
        0 === preg_match('/ (img|imgType|taskinfo)=\S/', $kernel)
        && false !== strpos($kernel, ' storageip=192.0.2.1 ')
        && false !== strpos($kernel, ' fosscripts=0 ')
    );
}
$t->check('one temporary host and one task for each mode', 2 === $count('hosts', 'hostMaintenanceOnly = 1')
    && 2 === $count('tasks'));

// 3. The MAC alone gets nothing and writes nothing.
$mac = $boot['inventory']['mac'];
$host = $boot['inventory']['host'];
$row = static function () use ($pdo, $host): string {
    return json_encode([
        $pdo->query("SELECT hostInfoKey, hostInfoLock FROM hosts WHERE hostID = $host")->fetch(\PDO::FETCH_NUM),
        $pdo->query("SELECT taskStateID, taskCheckIn FROM tasks WHERE taskHostID = $host")->fetch(\PDO::FETCH_NUM),
        $pdo->query("SELECT COUNT(*) FROM inventory WHERE iHostID = $host")->fetch(\PDO::FETCH_NUM),
    ]);
};
$before = $row();
$alone = [
    'service/inventory.php' => [['sysserial' => base64_encode('TAKEN')], 'Invalid Host'],
    'status/hostgetkey.php' => [[], 'Invalid Tasking'],
    'service/hostinfo.php' => [['hosttoken' => 'x'], 'Invalid tasking!'],
    'service/Pre_Stage1.php' => [['type' => 'down'], 'boot proof is missing or invalid'],
    'service/Post_Wipe.php' => [[], 'boot proof is missing or invalid'],
    'service/taskerror.php' => [['text' => 'x'],'boot proof is missing or invalid'],
];
foreach ($alone as $file => [$fields, $answer]) {
    $r = $send($file, ['mac' => $mac] + $fields);
    $t->check("$file refuses the MAC alone and writes nothing" . $show($r), $before === $row()
        // taskerror.php answers ## always and writes its reason to the log.
        && false !== strpos($r['body'] . $r['log'], $answer));
}
$r = $send('service/Pre_Stage1.php', ['mac' => $mac, 'type' => 'down', 'fogtoken' => str_repeat('0', 64)]);
$t->check('Pre_Stage1 refuses a wrong proof' . $show($r), $before === $row() && false === strpos($r['body'], '##'));

// 4. The proof checks in, completes, and acknowledges a lost checkout.
$proof = ['mac' => $mac, 'fogtoken' => $boot['inventory']['proof']];
$state = static function (string $mode) use ($pdo, $boot): int {
    return (int)$pdo->query('SELECT taskStateID FROM tasks WHERE taskID = ' . $boot[$mode]['task'])->fetchColumn();
};
$r = $send('service/Pre_Stage1.php', ['type' => 'down'] + $proof);
$t->check('Pre_Stage1 checks the task in with its proof' . $show($r), false !== strpos($r['body'], '##')
    && 3 === $state('inventory'));
$r = $send('service/Post_Wipe.php', $proof);
$t->check('Post_Wipe completes the task with its proof' . $show($r), false !== strpos($r['body'], '##')
    && 4 === $state('inventory'));
$r = $send('service/Post_Wipe.php', $proof);
$t->check('Post_Wipe answers a repeated checkout' . $show($r), '##' === trim($r['body']));
$proof = ['mac' => $boot['availability']['mac'], 'fogtoken' => $boot['availability']['proof']];
$r = $send('service/taskerror.php', ['text' => 'no metadata'] + $proof);
$t->check('taskerror ends the task with its proof' . $show($r), !in_array(
    $state('availability'),
    [1, 2, 3],
    true
));

// 5. REST: no temporary host, and none of its rows.
$pdo->exec("REPLACE INTO inventory (iHostID, iSysserial) VALUES ($host, 'TEMPORARY')");
foreach ([1, $host] as $id) {
    $device = str_repeat((string)($id % 10), 40);
    $pdo->exec("INSERT INTO hostFirmware (hfHostID, hfDeviceID, hfName, hfVersion) VALUES ($id, '$device', 'Device', '1')");
    $pdo->exec("INSERT INTO firmwareOffer (foHostID, foDeviceID, foName, foVersion) VALUES ($id, '$device', 'Device', '2')");
}
$get = static function (string $path) use ($db): array {
    return wsafeRequest(__FILE__, $db, 'GET', '/fog/' . $path);
};
$r = $get('host');
$t->check('REST: the host list names no temporary host' . $show($r), 200 === $r['status']
    && false !== strpos($r['body'], 'registered') && false === strpos($r['body'], '"fw-'));
$child = [
    'macaddressassociation' => ['hostMAC', 'hmID', 'hmHostID'],
    'inventory' => ['inventory', 'iID', 'iHostID'],
];
// The firmware rows have no REST route at all.
foreach (['hostfirmware', 'firmwareoffer'] as $class) {
    $t->check("REST: $class has no route", 404 === $get($class)['status']);
}
foreach ($child as $class => [$table, $key, $owner]) {
    $regular = (int)$pdo->query("SELECT $key FROM $table WHERE $owner = 1")->fetchColumn();
    $hidden = (int)$pdo->query("SELECT $key FROM $table WHERE $owner = $host")->fetchColumn();
    $r = $get($class);
    $list = json_decode($r['body'], true);
    $ids = array_map('intval', array_column((array)($list['data'] ?? []), 'id'));
    $t->check("REST: the $class list holds the regular row only" . $show($r), [$regular] === $ids);
    $one = $get("$class/$hidden");
    $t->check("REST: a $class row of a temporary host is not found" . $show($one), 404 === $one['status']);
    $one = $get("$class/$regular");
    $t->check("REST: a $class row of a regular host is found" . $show($one), 200 === $one['status']);
}
$r = $get('task');
$t->check('REST: the tasks stay in the list, so an administrator can cancel one' . $show($r), 200 === $r['status']
    && 2 === count((array)(json_decode($r['body'], true)['data'] ?? [])));

// 6. The release page.
$release = static function (array $fields) use ($db, $host): array {
    return webPageFormPost(
        __FILE__,
        ['node' => 'host', 'sub' => 'firmwareMaintenance'],
        $fields + ['maintenanceHostID' => $host],
        wsafeEnv($db, ['MAINTENANCE_CHILD' => 'page'])
    );
};
foreach (['no' => '', 'a wrong' => 'wrong'] as $label => $token) {
    $r = $release(['_csrf' => $token]);
    $t->check("the release with $label CSRF token is refused" . $show($r), 403 === $r['status']
        && 1 === $count('hosts', "hostID = $host"));
}
$pdo->exec('UPDATE tasks SET taskStateID = 3 WHERE taskHostID = ' . $host);
$r = $release([]);
$t->check('the release of a host with a running task is refused' . $show($r), 409 === $r['status']
    && 1 === $count('hosts', "hostID = $host"));
$pdo->exec('UPDATE tasks SET taskStateID = 4 WHERE taskHostID = ' . $host);
$r = $release([]);
// The report goes with the host by foreign key, which this database lacks.
$t->check('the release removes the host and its MAC' . $show($r), 0 === $count('hosts', "hostID = $host")
    && 0 === $count('hostMAC', "hmHostID = $host"));

$t->finish();
