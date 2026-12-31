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
 *   - the release page: refused with no CSRF token, done with one;
 *   - the MAC tab of a regular host: no MAC moves to a temporary host;
 *   - every caller that gives a host its reported MACs, while a reservation
 *     takes one of them between the check and the write: the FOS registrations
 *     and their firmware identity attach, the agent enrollment, the client
 *     registration, the CSV import and POST /host.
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
    if ($file === 'service/firmware-cache.php') {
        define('FOG_BASE_DIR', (string)getenv('MAINTENANCE_CACHE_BASE'));
    }
    FogTestHarness::boot('maintenance-boot-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    if ('1' === getenv('MAINTENANCE_TLS')) {
        FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    }
    if ('1' === getenv('MAINTENANCE_NODE')) {
        \FOG\Service\NodeWrites::useForTest(null, true);
    }
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    if ('maintenance-reap' === $file) {
        FogTestHarness::markVerdict();
        try {
            Host::reapEndedMaintenance();
            echo 'swept';
        } catch (\RuntimeException $e) {
            echo 'sweep deferred a reservation';
        }
        FogTestHarness::verdict(0);
    }
    if ('page' === $file) {
        // The management page sets this global.
        $GLOBALS['tab'] = (string)filter_input(INPUT_GET, 'tab');
        if ('firmwareMaintenance' === filter_input(INPUT_GET, 'sub')) {
            // The live release form runs with a fully applied schema.
            FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
        }
        webPageFormDispatch(new User(12), ['*']);
        exit;
    }
    if ('view' === $file) {
        FogTestHarness::markVerdict();
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(12));
        FogTestHarness::setStatic('Authorization', '_permCache', [12 => ['*']]);
        (new \FOG\Pages\HostManagement())->firmwareMaintenance();
        FogTestHarness::verdict(0);
    }
    if ('register' === $file) {
        FogTestHarness::markVerdict();
        $hooks->register('HOST_REGISTER', static function (array $args): void {
            echo ' HOST_REGISTER ' . $args['Host']->get('name');
        });
        $reg = (new \ReflectionClass(\FOG\Boot\Registration::class))->newInstanceWithoutConstructor();
        $macs = explode(',', (string)getenv('REGISTER_MACS'));
        $values = [
            'macsimple' => str_replace(':', '', $macs[0]),
            'PriMAC' => array_shift($macs),
            'MACs' => $macs,
            'description' => 'test',
        ];
        foreach ($values as $name => $value) {
            $property = new \ReflectionProperty($reg, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($reg, $value);
        }
        $run = new \ReflectionMethod($reg, (string)getenv('REGISTER_METHOD'));
        if (PHP_VERSION_ID < 80100) {
            $run->setAccessible(true);
        }
        $run->invoke($reg);
        FogTestHarness::verdict(0);
    }
    if ('client' === $file) {
        FogTestHarness::markVerdict();
        $client = (new \ReflectionClass(\FOG\Client\RegisterClient::class))->newInstanceWithoutConstructor();
        echo json_encode($client->json());
        FogTestHarness::verdict(0);
    }
    if ('enroll' === $file) {
        FogTestHarness::markVerdict();
        try {
            echo json_encode(\FOG\Agent\Enrollment::handle(json_decode((string)getenv('ENROLL_BODY'), true), '192.0.2.10'));
        } catch (\RuntimeException $e) {
            echo $e->getCode() . ' ' . $e->getMessage();
        }
        FogTestHarness::verdict(0);
    }
    if ('import' === $file) {
        FogTestHarness::markVerdict();
        foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
            FogTestHarness::setStatic($class, 'FOGUser', new User(12));
        }
        FogTestHarness::setStatic('Authorization', '_permCache', [12 => ['*']]);
        echo json_encode(\FOG\Router\Route::importExportPage('host', 'import')->importText((string)getenv('IMPORT_CSV'), false));
        FogTestHarness::verdict(0);
    }
    if ('' !== (string)getenv('MENU_HOOK_FAULT')) {
        // A plugin that fails on the boot script of the task, after the commit.
        $hooks->register('IPXE_EDIT', static function (array $args): void {
            if (isset($args['ipxe']['task'])) {
                throw new \RuntimeException('fixture');
            }
        });
    }
    // Some endpoints read the database through the global, as LoadGlobals sets it.
    $GLOBALS['DB'] = FogTestHarness::getStatic('FOGBase', 'DB');
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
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

$send = static function (string $file, array $fields, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'MAINTENANCE_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
};
$menu = static function (string $mac, string $mode, string $user = 'tech', array $env = []) use ($send, $word): array {
    return $send('service/ipxe/boot.php', [
        'mac0' => $mac, 'arch' => 'x86_64', 'platform' => 'efi',
        'username' => $user, 'password' => $word,
        'fwTask' => '1', 'fwtype' => 'maintenance-' . $mode,
    ], $env);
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
// A plugin hook runs after the commit, so its fault must end what was queued.
$r = $menu('02:00:00:00:02:09', 'inventory', 'tech', ['MENU_HOOK_FAULT' => '1']);
$t->check('a hook fault after the commit answers the menu' . $show($r), 200 === $r['status']
    && false !== strpos($r['body'], 'Could not start temporary firmware maintenance.')
    && false === strpos($r['body'], 'fogtoken=') && false === strpos($r['body'], 'fixture'));
$left = [
    $count('hosts', 'hostMaintenanceOnly = 1'),
    $count('hostMAC', "hmMAC = '02:00:00:00:02:09'"),
    $count('tasks', 'taskStateID <> 5'),
    $count('auditLog', "alType = 'firmware.maintenance.expired'"),
];
$t->check('and cancels the task, frees the MAC and records it: ' . json_encode($left), [0, 0, 0, 1] === $left);
// The canceled task goes with its host by foreign key, which this database lacks.
$pdo->exec('DELETE FROM tasks');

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
$r = $send('service/Post_Wipe.php', ['mac' => $mac, 'taskid' => (string)$boot['inventory']['task']]);
$t->check('Post_Wipe tells nothing about a complete task without the proof' . $show($r), false === strpos($r['body'], '##')
    && false !== strpos($r['body'], 'boot proof is missing or invalid'));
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
$setting->execute(['FOG_LOG_ERROR', '0']);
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
// The page's script shows the answer with $.notifyFromAPI(), which reads JSON.
$says = static function (array $r, string $key): bool {
    $body = json_decode($r['body'], true);
    return is_array($body) && '' !== (string)($body[$key] ?? '') && '' !== (string)($body['title'] ?? '');
};
$view = static function () use ($send): string {
    return $send('view', [], ['REQUEST_METHOD' => 'GET'])['body'];
};
$page = $view();
$t->check('the row of the host has its ID and MAC, and the page has one release button and a dialog: ' . $page,
    1 === preg_match_all('/<tr data-id="' . $host . '" data-mac="[0-9a-f:]{17}">/', $page)
    && 1 === substr_count($page, '<button id="maintenanceRelease" class="btn btn-danger float-start"')
    && false !== strpos($page, 'id="maintenanceHosts"') && false !== strpos($page, 'id="maintenanceReleaseModal"')
    && false !== strpos($page, 'id="confirmMaintenanceRelease"'));
// disableFormDefaults() stops the submit of every form, so a form sends nothing.
$t->check('the page has no form and no submit button', '' !== $page
    && false === stripos($page, '<form') && false === stripos($page, 'type="submit"'));
$pdo->exec('UPDATE tasks SET taskStateID = 3 WHERE taskHostID = ' . $host);
$r = $release([]);
$t->check('the release of a host with a running task is refused, as JSON' . $show($r), 409 === $r['status']
    && $says($r, 'error') && 1 === $count('hosts', "hostID = $host"));
$r = $release(['maintenanceHostID' => 1]);
$t->check('the release of a regular host is not found, as JSON' . $show($r), 404 === $r['status']
    && $says($r, 'error') && 1 === $count('hosts', 'hostID = 1'));
$pdo->exec('UPDATE tasks SET taskStateID = 4 WHERE taskHostID = ' . $host);

// The MAC tab of a regular host. No task is live, so only the target decides.
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (900, 'second')");
$pdo->exec("INSERT INTO hostMAC (hmID, hmHostID, hmMAC, hmPrimary, hmDesc) VALUES (900, 1, '02:00:00:00:01:02', 0, 'kept')");
$move = static function (int $target) use ($db): array {
    return webPageFormPost(
        __FILE__,
        ['node' => 'host', 'sub' => 'edit', 'id' => 1, 'tab' => 'host-macaddress'],
        ['updatedesc' => 1, 'macid' => 900, 'description' => 'changed', 'newHost' => $target],
        wsafeEnv($db, ['MAINTENANCE_CHILD' => 'page'])
    );
};
$moved = static function () use ($pdo): array {
    return $pdo->query('SELECT hmHostID, hmDesc FROM hostMAC WHERE hmID = 900')->fetch(\PDO::FETCH_NUM);
};
$unknown = $move(99999);
$r = $move($host);
$t->check('a MAC does not move to a temporary host, and keeps its description: ' . json_encode($moved()) . $show($r),
    ['1', 'kept'] === array_map('strval', $moved()) && false !== strpos($r['body'], 'Target host not found'));
$t->check('the answer does not tell a temporary host from an unknown one' . $show($unknown),
    [$unknown['status'], $unknown['body']] === [$r['status'], $r['body']]);
$r = $move(900);
$t->check('a MAC still moves to a regular host: ' . json_encode($moved()) . $show($r),
    ['900', 'changed'] === array_map('strval', $moved()));

$r = $release([]);
// The report goes with the host by foreign key, which this database lacks.
$t->check('with logging configured, release removes the completed host and MAC and retains audit' . $show($r),
    200 === $r['status'] && $says($r, 'msg')
    && 0 === $count('hosts', "hostID = $host") && 0 === $count('hostMAC', "hmHostID = $host")
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.released' AND alSubjectLabel = '$host'"));
$page = $view();
$t->check('the released host leaves the list: ' . $page,
    false !== strpos($page, 'id="maintenanceHosts"') && false === strpos($page, 'data-id="' . $host . '"'));
// The other temporary hosts of this fixture are out of the list for one view.
$others = implode(',', $pdo->query('SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1')->fetchAll(\PDO::FETCH_COLUMN)) ?: '0';
$pdo->exec("UPDATE hosts SET hostMaintenanceOnly = 0 WHERE hostID IN ($others)");
$page = $view();
$pdo->exec("UPDATE hosts SET hostMaintenanceOnly = 1 WHERE hostID IN ($others)");
$t->check('an empty list keeps the element that the script replaces: ' . $page,
    false !== strpos($page, 'id="maintenanceHosts"') && false === strpos($page, 'id="maintenanceRelease"'));

/*
 * 7. A reservation that lands after the owner check of a new host and before
 * the write of its additional MACs. The seam of ApiRouteSlowPdo adds it on its
 * own connection, before the third reservation check: the first two are for the
 * primary MAC, in save() of the host and of its MAC row.
 */
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostMaintenanceOnly) VALUES (901, 'fw-race', 1)");
$race = static function (string $mac, int $skip = 2): array {
    return [
        'SNAP_RACE_MATCH' => '/hostMaintenanceOnly = 1 AND m\.hmMAC IN/',
        'SNAP_RACE_SKIP' => (string)$skip,
        'SNAP_RACE_OWN_CONN' => '1',
        'SNAP_RACE_SQL' => "INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (901, '$mac', 1)",
    ];
};
$macsOf = static function (string $name) use ($pdo): array {
    return $pdo->query("SELECT hmMAC FROM hostMAC JOIN hosts ON hostID = hmHostID WHERE hostName = '$name' ORDER BY hmMAC")
        ->fetchAll(\PDO::FETCH_COLUMN);
};
foreach (
    [
        'FOG_QUICKREG_AUTOPOP' => '1',
        'FOG_QUICKREG_SYS_NAME' => 'PC-{SYSSERIAL}',
        'FOG_QUICKREG_IMG_WHEN_REG' => '0',
        'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
        'FOG_QUICKREG_GROUP_ASSOC' => '',
        'FOG_QUICKREG_IMG_ID' => '0',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
$paths = [
    '_quickReg' => ['020000000401', []],
    '_quickRegAuto' => ['PC-RACE', ['sysserial' => 'race']],
    '_fullReg' => ['full-race', ['host' => 'full-race']],
];
$at = 4;
foreach ($paths as $method => [$name, $fields]) {
    $macs = ["02:00:00:00:0$at:01", "02:00:00:00:0$at:02", "02:00:00:00:0$at:03"];
    ++$at;
    $r = $send('register', array_map('base64_encode', $fields), [
        'REGISTER_METHOD' => $method,
        'REGISTER_MACS' => implode(',', $macs),
    ] + $race($macs[1]));
    $t->check("$method: the host keeps its free MACs: " . json_encode($macsOf($name)), [$macs[0], $macs[2]] === $macsOf($name));
    $t->check("$method: the reserved MAC stays with its temporary host", 1 === $count('hostMAC', "hmMAC = '$macs[1]' AND hmHostID = 901"));
    $t->check("$method: the registration completes and its hook runs" . $show($r), 0 === strncasecmp(
        ltrim($r['body']),
        'HOST_REGISTER ' . $name,
        14 + strlen($name)
    ) && false !== strpos($r['body'], 'Done, without imaging!'));
}

// The primary MAC, through the endpoint, so the audit header is the real one.
$macs = ['02:00:00:00:07:01', '02:00:00:00:07:02'];
$r = $send(
    'service/auto.register.php',
    ['mac' => implode('|', $macs), 'sysserial' => base64_encode('primary')],
    $race($macs[0], 0)
);
$t->check('a registration whose primary MAC is reserved is refused with a neutral text' . $show($r),
    false !== strpos($r['body'], 'A MAC address is already in use.') && false === strpos($r['body'], 'maintenance'));
$t->check('it leaves no host and no MAC', 0 === $count('hosts', "hostName = 'PC-PRIMARY'")
    && 0 === $count('hostMAC', "hmMAC = '$macs[1]'") && 1 === $count('hostMAC', "hmMAC = '$macs[0]' AND hmHostID = 901"));
$header = $pdo->query("SELECT alOutcome, alText FROM auditLog WHERE alType = 'host.register' ORDER BY alID DESC LIMIT 1")
    ->fetch(\PDO::FETCH_NUM);
$t->check('its audit header is failed: ' . json_encode($header), ['failed', 'primary MAC in use'] === $header);

// The REST create runs in one transaction: 409 and no host, as for a taken MAC.
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (1, 'api')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (1, '*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (1, 1)');
$create = static function (string $name, array $macs, array $env = []) use ($db): array {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/host', (string)json_encode(['name' => $name, 'macs' => $macs]), $env);
};
$taken = $create('rest-taken', ['02:00:00:00:00:11', '02:00:00:00:01:01']);
$t->check('REST: a create with a taken MAC answers 409 and makes no host' . $show($taken), 409 === $taken['status']
    && 0 === $count('hosts', "hostName = 'rest-taken'"));
$r = $create('rest-race', ['02:00:00:00:00:12', '02:00:00:00:09:09'], $race('02:00:00:00:09:09'));
$t->check('REST: a create that meets a new reservation answers 409 and makes no host' . $show($r), 409 === $r['status']
    && 0 === $count('hosts', "hostName = 'rest-race'") && 0 === $count('hostMAC', "hmMAC = '02:00:00:00:00:12'")
    && 1 === $count('hostMAC', "hmMAC = '02:00:00:00:09:09' AND hmHostID = 901"));

/*
 * 8. The other callers, each with three MACs. First the second MAC is reserved
 * in between: the host keeps the others. Then the primary MAC is, before the
 * check of its write: the caller refuses and leaves no host.
 */
$reserved = static function (string $mac) use ($count): bool {
    return 1 === $count('hostMAC', "hmMAC = '$mac' AND hmHostID = 901");
};
$callers = [
    'the agent enrollment' => [
        // handle() checks the reservation twice, before and under the lock
        // of the key (#4507), and once more after the read of the owners.
        // Then each MAC has one check, the primary too.
        [3, 4],
        static function (string $name, array $macs, array $env) use ($send): array {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            openssl_csr_export(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), $csr);
            return $send('enroll', [], ['ENROLL_BODY' => (string)json_encode([
                'protocol' => 1, 'csr_pem' => $csr, 'hostname' => $name, 'token' => '',
                'identity' => ['system_uuid' => '', 'system_serial' => '', 'macs' => $macs],
            ])] + $env);
        },
        '"status":"pending"',
        '409 enrollment_host_save_failed',
    ],
    'the client registration' => [
        [0, 2],
        static function (string $name, array $macs, array $env) use ($send): array {
            return $send('client', [], ['QUERY_STRING' => http_build_query([
                'mac' => implode('|', $macs), 'hostname' => $name, 'newService' => 1, 'json' => 1,
            ])] + $env);
        },
        '{"complete":true}',
        '{"error":"db"}',
    ],
    'the CSV import' => [
        [0, 2],
        static function (string $name, array $macs, array $env) use ($send): array {
            return $send('import', [], ['IMPORT_CSV' => "primac,name\n" . implode('|', $macs) . ",$name\n"] + $env);
        },
        'A MAC address is already in use and was not added',
        'A MAC address is already in use.',
    ],
];
$at = 11;
foreach ($callers as $label => [[$first, $second], $call, $done, $refusal]) {
    $macs = ["02:00:00:00:$at:01", "02:00:00:00:$at:02", "02:00:00:00:$at:03"];
    $r = $call("race-$at", $macs, $race($macs[1], $second));
    $t->check("$label: the host keeps its free MACs: " . json_encode($macsOf("race-$at")),
        [$macs[0], $macs[2]] === $macsOf("race-$at") && $reserved($macs[1]));
    $t->check("$label: it completes" . $show($r), false !== strpos($r['body'], $done));
    ++$at;
    $macs = ["02:00:00:00:$at:01", "02:00:00:00:$at:02"];
    $r = $call("race-$at", $macs, $race($macs[0], $first));
    $t->check("$label: a reserved primary MAC is refused" . $show($r), false !== strpos($r['body'], $refusal)
        && $reserved($macs[0]));
    $t->check("$label: and leaves no host and no MAC", 0 === $count('hosts', "hostName = 'race-$at'")
        && 0 === $count('hostMAC', "hmMAC = '$macs[1]'"));
    ++$at;
}
$t->check('only the enrollment that completed is stored', 1 === $count('agentEnrollment')
    && 1 === $count('agentEnrollment', "aeHostID = (SELECT hostID FROM hosts WHERE hostName = 'race-11')"));

// New MACs of a known host: they go in as pending MACs.
$setting->execute(['FOG_QUICKREG_MAX_PENDING_MACS', '4']);
$client = $callers['the client registration'][1];
$own = '02:00:00:00:01:01';
$r = $client('registered', [$own, '02:00:00:00:21:01', '02:00:00:00:21:02'], $race('02:00:00:00:21:01', 0));
$t->check('a check-in stores the new MACs that are free' . $show($r), '{"complete":true}' === trim($r['body'])
    && 1 === $count('hostMAC', "hmMAC = '02:00:00:00:21:02' AND hmHostID = 1 AND hmPending = 1") && $reserved('02:00:00:00:21:01'));
$t->check('its audit row counts the stored MAC only',
    1 === $count('auditLog', "alType = 'host.pendingmac' AND alOutcome = 'allowed' AND alAffectedCount = 1"));
$r = $client('registered', [$own, '02:00:00:00:21:03'], $race('02:00:00:00:21:03', 0));
$t->check('a check-in whose only new MAC is reserved answers as for an owned MAC' . $show($r),
    '{"error":"ig"}' === trim($r['body']) && $reserved('02:00:00:00:21:03')
    && 1 === $count('auditLog', "alType = 'host.pendingmac' AND alOutcome = 'failed' AND alAffectedCount = 0"
        . " AND alText = 'every new MAC is in use'"));

// The firmware identity names host 1, so the reported MACs go to it.
$uuid = 'b7ff3377-ca7f-4d04-86de-969c3a97b6ff';
$pdo->exec("UPDATE inventory SET iSystemUUID = '$uuid' WHERE iHostID = 1");
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'enforce']);
$macs = ['02:00:00:00:22:01', '02:00:00:00:22:02'];
$r = $send('register', ['sysuuid' => base64_encode($uuid)], [
    'REGISTER_METHOD' => 'regExists',
    'REGISTER_MACS' => implode(',', $macs),
] + $race($macs[1], 0));
$t->check('the attach stores the free MAC and answers the known host' . $show($r),
    1 === $count('hostMAC', "hmMAC = '$macs[0]' AND hmHostID = 1") && $reserved($macs[1])
    && false !== strpos($r['body'], 'already registered as registered'));
$text = $pdo->query("SELECT alText FROM auditLog WHERE alText LIKE 'firmware identity:%'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('its audit row names the stored MAC only: ' . json_encode($text), ["firmware identity: attached $macs[0]"] === $text);
// Any other fault of the write is recorded too.
$pdo->exec("CREATE TRIGGER noMac BEFORE INSERT ON hostMAC FOR EACH ROW"
    . " IF NEW.hmMAC = '02:00:00:00:23:01' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF");
$r = $send('register', ['sysuuid' => base64_encode($uuid)], [
    'REGISTER_METHOD' => 'regExists',
    'REGISTER_MACS' => '02:00:00:00:23:01',
]);
$pdo->exec('DROP TRIGGER noMac');
$header = $pdo->query("SELECT alOutcome, alSubjectID, alText FROM auditLog WHERE alText LIKE 'firmware identity:%' ORDER BY alID DESC LIMIT 1")
    ->fetch(\PDO::FETCH_NUM);
$t->check('an attach that cannot write is recorded as failed: ' . json_encode($header) . $show($r),
    ['failed', '1', 'firmware identity: attach failed'] === array_map('strval', $header)
    && false === strpos($r['body'], 'already registered'));

// The update action and cache use the real CGI entry points and local DB.
$updateMac = '02:00:00:00:24:01';
$account->execute([13, 'updater', password_hash($word, PASSWORD_BCRYPT, ['cost' => 4])]);
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (13, 'update')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (13, 'tasktype.30')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (13, 13)');
$tls = ['MAINTENANCE_TLS' => '1'];
$pdo->exec(
    "INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES "
    . "(30, 'Firmware Update', 'microchip', 'fog', 'mode=fwupdate')"
);
$pdo->exec(
    "INSERT INTO pxeMenu (pxeName, pxeDesc, pxeParams, pxeRegOnly, pxeArgs, pxeDefault) "
    . "VALUES ('fog.fwmaintenance.update', 'Update Approved Firmware', '', 0, '', 0)"
);
$r = $menu($updateMac, 'update', 'updater', $tls);
$t->check('the temporary update is disabled by default', false === strpos($r['body'], 'fogtoken='));
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '1']);
$setting->execute(['FOG_FIRMWARE_APPROVAL', 'off']);
$setting->execute(['FOG_FIRMWARECACHE_OFFLINE', '1']);
$r = $menu($updateMac, 'update', 'tech', $tls);
$t->check('inventory permission does not allow an update', false === strpos($r['body'], 'fogtoken='));
$r = $menu($updateMac, 'update', 'updater');
$t->check('an HTTP-only server cannot start temporary updates', false === strpos($r['body'], 'fogtoken='));
$r = $menu($updateMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $match);
$task = $pdo->query("SELECT taskID, taskHostID, taskTypeID FROM tasks WHERE taskMaintenanceMode = 'update'")
    ->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check('a capable FOS gets its own boot mode and type 30' . $show($r),
    (int)($task['taskTypeID'] ?? 0) === 30 && isset($match[1])
    && false !== strpos($r['body'], 'mode=fwmaintenanceupdate')
    && false === strpos($r['body'], 'mode=fwupdate '));

$base = sys_get_temp_dir() . '/fog-maintenance-cache-' . bin2hex(random_bytes(6));
mkdir($base . '/firmware', 0700, true);
$cab = 'bios-2.0.cab';
$bytes = "fixture\nCAB\n";
$digest = hash('sha256', $bytes);
file_put_contents($base . '/firmware/' . $cab, $bytes);
register_shutdown_function(static function () use ($base, $cab): void {
    unlink($base . '/firmware/' . $cab);
    if (is_file($base . '/firmware/.publication.lock')) {
        unlink($base . '/firmware/.publication.lock');
    }
    @rmdir($base . '/firmware');
    @rmdir($base);
});
$identity = ['mac' => $updateMac, 'fogtoken' => $match[1] ?? ''];
$file = ['file' => $cab, 'sha256' => $digest, 'version' => '2.0'];
$cache = static function (array $form) use ($send, $base, $tls): array {
    return $send('service/firmware-cache.php', $form, ['MAINTENANCE_CACHE_BASE' => $base] + $tls);
};
$r = $cache($identity + ['action' => 'policy']);
$t->check('a queued update gets no policy before check-in', $r['status'] === 404);
$r = $send('service/Pre_Stage1.php', $identity, $tls);
$t->check('the native check-in accepts the update proof' . $show($r), false !== strpos($r['body'], '##@GO'));
$r = $cache($identity + ['action' => 'policy']);
$t->check('the task always receives required approval policy', $r['status'] === 200
    && (json_decode($r['body'], true)['fwapproval'] ?? '') === 'required'
    && (json_decode($r['body'], true)['nvramTask'] ?? 0) === (int)$task['taskID']
    && (json_decode($r['body'], true)['nvramScope'] ?? 0) === 1);
$guid = '1c842681-4a14-42bf-9b74-4babda850a12';
$report = json_encode(['Devices' => [[
    'DeviceId' => str_repeat('a', 40), 'Name' => 'Fixture BIOS', 'Plugin' => 'uefi_capsule',
    'Version' => '1.0', 'Guid' => [$guid],
    'Releases' => [['Version' => '2.0', 'FogCab' => $cab, 'FogSha256' => $digest]]
]]]);
$r = $send('service/firmware.php', $identity + [
    'firmware' => base64_encode((string)$report), 'maintenance_status' => 'metadata-verified'
], $tls);
$t->check('the live update can report its candidates' . $show($r), $r['status'] === 200);
$t->check('global off and a warm offline cache do not authorize a CAB', $cache($identity + $file)['status'] === 404);
$pdo->prepare(
    "INSERT INTO firmwareDecision (fdGuid, fdVersion, fdCab, fdSha256, fdState) VALUES (?, '2.0', ?, ?, 'approved')"
)->execute([$guid, $cab, $digest]);
$t->check('CAB authorization refuses mismatched proof, MAC and version',
    $cache(['fogtoken' => str_repeat('f', 64)] + $identity + $file)['status'] === 404
    && $cache(['mac' => '02:00:00:00:24:02'] + $identity + $file)['status'] === 404
    && $cache(['version' => '2.1'] + $identity + $file)['status'] === 404);
$r = $cache($identity + $file);
$t->check('an approved CAB is served byte-for-byte from the offline cache' . $show($r),
    $r['status'] === 200 && $r['body'] === $bytes);
$r = $send('service/firmware-cache.php', [], [
    'REQUEST_METHOD' => 'GET', 'MAINTENANCE_CACHE_BASE' => $base,
    'QUERY_STRING' => http_build_query(['mac' => $updateMac] + $file)
]);
$t->check('temporary update cannot use the registered MAC-only CAB path', $r['status'] === 404);
$pdo->exec("UPDATE firmwareDecision SET fdState = 'excluded' WHERE fdGuid = '$guid'");
$scopeHash = hash('sha256', 'https://192.0.2.1/fog/|' . $updateMac . '|' . $task['taskID']);
$grant = $identity + $file + [
    'action' => 'grant', 'device' => str_repeat('a', 40), 'delivery' => 'nvram', 'nvramScopeHash' => $scopeHash,
];
$t->check('revocation after download refuses the write grant', $cache($grant)['status'] === 404);
$pdo->exec("UPDATE firmwareDecision SET fdState = 'approved' WHERE fdGuid = '$guid'");
$setting->execute(['FOG_FIRMWARE_MAX_CONCURRENT', '1']);
$pdo->exec(
    "INSERT INTO tasks (taskName, taskHostID, taskTypeID, taskStateID, taskCheckIn) "
    . "VALUES ('cap fixture', 1, 30, 3, CURRENT_TIMESTAMP)"
);
$t->check('an existing registered firmware task consumes the shared cap', $cache($grant)['status'] === 404);
$pdo->exec("DELETE FROM tasks WHERE taskName = 'cap fixture'");
$t->check('an empty or malformed EFI directory hash and a hash on a disk grant are refused',
    $cache(['nvramScopeHash' => ''] + $grant)['status'] === 404
    && $cache(['nvramScopeHash' => [$scopeHash]] + $grant)['status'] === 404
    && $cache(['nvramScopeHash' => '../' . $scopeHash] + $grant)['status'] === 404
    && $cache(['delivery' => ''] + $grant)['status'] === 404);
$r = $cache($grant);
$t->check('an approved active attempt receives one grant' . $show($r),
    $r['status'] === 204 && $cache($grant)['status'] === 404
    && $cache(['nvramScopeHash' => str_repeat('c', 64)] + $grant)['status'] === 404);
$stored = $pdo->query('SELECT taskMaintenanceGrants FROM tasks WHERE taskID = ' . (int)$task['taskID'])->fetchColumn();
$t->check('the original directory hash is stored with the grant after replay attempts',
    json_decode((string)$stored, true) === [$digest => [$cab, '2.0', str_repeat('a', 40), 'nvram', $scopeHash]]);

// The lock of the shared limit covers the start of a task only. A host that
// the limit holds is answered while another host has the lock.
$secondMac = '02:00:00:00:24:03';
$r = $menu($secondMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $match);
$second = ['mac' => $secondMac, 'fogtoken' => $match[1] ?? ''];
$lockName = "CONCAT('fog_fw_admission.', LEFT(SHA2(DATABASE(), 256), 40))";
$lock = $pdo->query("SELECT GET_LOCK($lockName, 0)")->fetchColumn();
$r = $send('service/Pre_Stage1.php', $second, $tls);
$t->check('the limit answers without the admission lock' . $show($r),
    1 === (int)$lock && false !== strpos($r['body'], 'the limit is 1'));
$setting->execute(['FOG_FIRMWARE_MAX_CONCURRENT', '2']);
$r = $send('service/Pre_Stage1.php', $second, $tls);
$t->check('a start waits while another host has the admission lock' . $show($r),
    false !== strpos($r['body'], '##@WAIT Firmware admission is busy'));
$pdo->query("SELECT RELEASE_LOCK($lockName)")->fetchColumn();
$r = $send('service/Pre_Stage1.php', $second, $tls);
$t->check('the start goes on when the lock is free' . $show($r), false !== strpos($r['body'], '##@GO'));

$r = $send('service/Post_Wipe.php', $identity, $tls);
$t->check('an unresolved grant cannot check out as completed', $r['status'] === 409);
$bootReadback = static function (string $address) use ($send, $tls): array {
    return $send('service/ipxe/boot.php', ['mac0' => $address, 'arch' => 'x86_64', 'platform' => 'efi'], $tls);
};
$r = $bootReadback('02:00:00:00:24:09');
$t->check('an unrelated MAC cannot resume the write or obtain the hash',
    false === strpos($r['body'], 'mode=fwmaintenanceverify') && false === strpos($r['body'], $scopeHash));
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '0']);
$setting->execute(['FOG_WEB_HOST', '192.0.2.7']);
$r = $bootReadback($updateMac);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $resume);
$t->check('PXE boots verification on the same host and task with a fresh proof' . $show($r),
    isset($resume[1]) && $resume[1] !== $identity['fogtoken']
    && false !== strpos($r['body'], 'mode=fwmaintenanceverify')
    && false !== strpos($r['body'], 'mac=' . $updateMac . ' ')
    && preg_match('/ fwnvramtask=' . (int)$task['taskID'] . '(\s|$)/', $r['body']) === 1
    && preg_match('/ fwnvramhash=' . $scopeHash . '(\s|$)/', $r['body']) === 1
    && 1 === $count('tasks', 'taskID = ' . (int)$task['taskID'] . " AND taskMaintenanceMode = 'verify'"));
$verifier = ['mac' => $updateMac, 'fogtoken' => $resume[1] ?? ''];
$r = $bootReadback($updateMac);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $resume);
$latest = ['mac' => $updateMac, 'fogtoken' => $resume[1] ?? ''];
$t->check('repeated PXE boots rotate the proof and retain the original directory hash',
    $latest['fogtoken'] !== $verifier['fogtoken'] && false !== strpos($r['body'], 'fwnvramhash=' . $scopeHash));
$setting->execute(['FOG_WEB_HOST', '192.0.2.1']);
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '1']);
$t->check('neither proof can download or grant firmware in verification',
    $cache($identity + $file)['status'] === 404 && $cache($latest + $file)['status'] === 404
    && $cache($latest + $file + ['action' => 'grant', 'device' => str_repeat('a', 40)])['status'] === 404);
$deviceReport = static function (string $version, array $otherDevices = [], array $systemFields = []): string {
    return base64_encode((string)json_encode(['Devices' => array_merge([[
        'DeviceId' => str_repeat('a', 40), 'Name' => 'Fixture BIOS', 'Version' => $version
    ] + $systemFields], $otherDevices)]));
};
$readback = static function (array $who, string $report) use ($send, $tls): array {
    return $send('service/firmware.php', $who + ['firmware' => $report, 'maintenance_status' => 'readback'], $tls);
};
$t->check('the old write proof and replaced verification proof cannot report',
    $readback($identity, $deviceReport('2.0'))['status'] === 403
    && $readback($verifier, $deviceReport('2.0'))['status'] === 403);
$t->check('missing readback evidence leaves the attempt recoverable',
    $readback($latest, base64_encode('{"Devices":[]}'))['status'] === 422);
$t->check('an empty or pending granted firmware version leaves the attempt recoverable',
    $readback($latest, $deviceReport(''))['status'] === 422
    && $readback($latest, $deviceReport('2.0', [], ['UpdateState' => 4]))['status'] === 422);
$t->check('a duplicate granted device leaves the attempt recoverable', $readback($latest, $deviceReport('2.0', [[
    'DeviceId' => str_repeat('a', 40), 'Name' => 'Duplicate BIOS', 'Version' => '2.0',
]]))['status'] === 422);
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '0']);
$r = $readback($latest, $deviceReport('2.0', [
    ['DeviceId' => str_repeat('b', 40), 'Name' => 'Processor'],
    ['DeviceId' => str_repeat('c', 40), 'Name' => 'UEFI Platform Key', 'Version' => ''],
]));
$t->check('readback completes once and rejects contradictory evidence' . $show($r),
    $r['status'] === 200 && $readback($latest, $deviceReport('2.0'))['status'] === 200
    && $readback($latest, $deviceReport('2.1'))['status'] === 409
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.verified'"));
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '1']);

// A powered-off device and an ended task with no devices in its last
// report must both keep the original grant until readback or its deadline.
$secondTask = $pdo->query("SELECT taskID, taskHostID, taskStateID FROM tasks WHERE taskMAC = '$secondMac'")->fetch(\PDO::FETCH_ASSOC);
$send('service/firmware.php', $second + [
    'firmware' => base64_encode((string)$report), 'maintenance_status' => 'metadata-verified'
], $tls);
$r = $cache($second + $file + ['action' => 'grant', 'device' => str_repeat('a', 40)]);
$t->check('the interrupted fixture owns a genuine grant' . $show($r), $r['status'] === 204);
$recoveryID = (int)($secondTask['taskID'] ?? 0);
$recoveryHost = (int)($secondTask['taskHostID'] ?? 0);
$activeState = (int)($secondTask['taskStateID'] ?? 0);
$t->check('the grant starts its seven-day recovery deadline',
    1 === $count('tasks', "taskID = $recoveryID AND taskMaintenanceDeadline IS NOT NULL"
        . ' AND TIMESTAMPDIFF(HOUR, taskCheckIn, taskMaintenanceDeadline) BETWEEN 167 AND 169'));
$pdo->exec("UPDATE tasks SET taskCheckIn = '2000-01-01' WHERE taskID = $recoveryID");
$send('maintenance-reap', []);
$t->check('a powered-off device keeps its active task and MAC past the idle cutoff',
    1 === $count('hostMAC', "hmMAC = '$secondMac'") && 1 === $count('tasks', "taskID = $recoveryID"
        . " AND taskStateID = $activeState AND taskMaintenanceResult IS NULL"));
$empty = $send('service/firmware.php', $second + [
    'firmware' => base64_encode('{"Devices":[]}'), 'maintenance_status' => 'metadata-verified'
], $tls);
$t->check('the ended fixture has an accepted but empty last device report',
    $empty['status'] === 200 && 0 === $count('hostFirmware', "hfHostID = $recoveryHost"));
// The shared limit counts this silent write until somebody cancels it.
$thirdMac = '02:00:00:00:24:05';
$setting->execute(['FOG_FIRMWARE_MAX_CONCURRENT', '1']);
$r = $menu($thirdMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $match);
$third = ['mac' => $thirdMac, 'fogtoken' => $match[1] ?? ''];
$r = $send('service/Pre_Stage1.php', $third, $tls);
$t->check('an unresolved write that is not canceled takes a slot of the limit' . $show($r),
    false !== strpos($r['body'], 'the limit is 1'));
$pdo->exec("UPDATE tasks SET taskStateID = 5, taskStateChangedTime = taskMaintenanceDeadline - INTERVAL 7 DAY"
    . " WHERE taskID = $recoveryID");
$r = $send('service/Pre_Stage1.php', $third, $tls);
$t->check('Cancel gives the slot back while the write is unresolved' . $show($r), false !== strpos($r['body'], '##@GO'));
$pdo->exec("DELETE FROM hosts WHERE hostID = (SELECT taskHostID FROM tasks WHERE taskMAC = '$thirdMac')");
$pdo->exec("DELETE FROM hostMAC WHERE hmMAC = '$thirdMac'");
$pdo->exec("DELETE FROM tasks WHERE taskMAC = '$thirdMac'");
$setting->execute(['FOG_FIRMWARE_MAX_CONCURRENT', '2']);
$r = $release(['maintenanceHostID' => $recoveryHost]);
$t->check('administrative release refuses an ended, unresolved write and keeps its MAC' . $show($r),
    409 === $r['status'] && false !== strpos($r['body'], 'needs readback or recovery timeout')
    && 1 === $count('hostMAC', "hmMAC = '$secondMac'"));
$send('maintenance-reap', []);
$t->check('an empty last device report does not release a just-ended granted task',
    1 === $count('hostMAC', "hmMAC = '$secondMac'") && 1 === $count('tasks', "taskID = $recoveryID"));
$pdo->exec("UPDATE tasks SET taskStateChangedTime = '2000-01-01' WHERE taskID = $recoveryID");
$send('maintenance-reap', []);
$t->check('an ended task with no devices keeps its original grant past the ordinary cutoff',
    1 === $count('hostMAC', "hmMAC = '$secondMac'") && 1 === $count('tasks', "taskID = $recoveryID"
        . ' AND taskMaintenanceGrants IS NOT NULL AND taskMaintenanceResult IS NULL'));
$r = $bootReadback($secondMac);
$t->check('a canceled, unresolved write does not boot into verification' . $show($r),
    $r['status'] === 200 && false === strpos($r['body'], 'fwmaintenance')
    && false !== strpos($r['body'], 'choose '));
$pdo->exec('UPDATE tasks SET taskStateChangedTime = \'2000-01-01\' WHERE taskID = ' . (int)$task['taskID']);
$r = $send('maintenance-reap', []);
$t->check('sweep removes the verified host without deleting native audit',
    0 === $count('hosts', 'hostID = ' . (int)$task['taskHostID'])
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.verified'"));
$t->check('an ended, silent granted write retains its MAC and task for recovery',
    1 === $count('hostMAC', "hmMAC = '$secondMac'") && 1 === $count('tasks', "taskID = $recoveryID"));
$pdo->exec("UPDATE tasks SET taskMaintenanceDeadline = '2000-01-07' WHERE taskID = $recoveryID");
$pdo->exec("CREATE TRIGGER noRecoveryAudit BEFORE INSERT ON auditLog FOR EACH ROW BEGIN"
    . " IF NEW.alType = 'firmware.maintenance.outcome-unknown' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF; END");
$r = $send('maintenance-reap', []);
$t->check('a failed terminal audit keeps the reservation for scheduler retry',
    false !== strpos($r['body'], 'sweep deferred') && 1 === $count('hosts', "hostID = $recoveryHost")
    && 1 === $count('hostMAC', "hmMAC = '$secondMac'"));
$pdo->exec('DROP TRIGGER noRecoveryAudit');
$pdo->exec("UPDATE tasks SET taskStateID = $activeState WHERE taskID = $recoveryID");
$send('maintenance-reap', []);
$send('maintenance-reap', []);
$t->check('after seven days the scheduler records unknown once and releases the MAC without operator cancellation',
    0 === $count('hosts', "hostID = $recoveryHost") && 0 === $count('hostMAC', "hmMAC = '$secondMac'")
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.outcome-unknown'"));

$idleMac = '02:00:00:00:24:04';
$r = $menu($idleMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $idle);
$r = $send('service/Pre_Stage1.php', ['mac' => $idleMac, 'fogtoken' => $idle[1] ?? ''], $tls);
$t->check('the idle fixture really checked in before going offline', false !== strpos($r['body'], '##@GO'));
$pdo->exec("UPDATE tasks SET taskCreateTime = '2000-01-01', taskCheckIn = '2000-01-01' WHERE taskMAC = '$idleMac'");
$send('maintenance-reap', []);
$t->check('an idle checked-in task without a grant ends after 24 hours',
    0 === $count('hostMAC', "hmMAC = '$idleMac'")
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.abandoned-before-write'"));

$failedMac = '02:00:00:00:24:0a';
$r = $menu($failedMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $failedProof);
$failed = ['mac' => $failedMac, 'fogtoken' => $failedProof[1] ?? ''];
$send('service/Pre_Stage1.php', $failed, $tls);
$send('service/firmware.php', $failed + [
    'firmware' => base64_encode((string)$report), 'maintenance_status' => 'metadata-verified'
], $tls);
$failedGrant = $failed + $file + ['action' => 'grant', 'device' => str_repeat('a', 40), 'delivery' => 'nvram'];
$t->check('an unsupported delivery cannot consume the native write grant',
    $cache(['delivery' => 'unknown'] + $failedGrant)['status'] === 404
    && $cache($failedGrant)['status'] === 204);
$r = $bootReadback($failedMac);
$t->check('a legacy NVRAM grant still resumes with the task argument alone',
    false !== strpos($r['body'], 'fwnvramtask=') && false === strpos($r['body'], 'fwnvramhash='));
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $failedProof);
$failedVerifier = ['mac' => $failedMac, 'fogtoken' => $failedProof[1] ?? ''];
$t->check('a rejected NVRAM capsule records the observed old version without authorizing another write',
    $readback($failedVerifier, $deviceReport('1.0'))['status'] === 200
    && $cache($failedVerifier + $failedGrant)['status'] === 404
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.verification-failed'"));

/*
 * A dock whose MAC a temporary host reserves, on a registered computer. The
 * dock MAC is the only one it sends, and its firmware names host 1. The Secure
 * Boot state that a boot records says which host the boot was for.
 */
$dock = '02:00:00:00:25:01';
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostMaintenanceOnly) VALUES (9500, 'fw-dock', 1)");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (9500, '$dock', 1)");
$dockBoot = static function (string $mode, array $task, array $fields) use ($pdo, $setting, $send, $tls, $dock): array {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    $pdo->exec('UPDATE hosts SET hostSbState = NULL, hostArchID = NULL');
    $pdo->exec('DELETE FROM tasks WHERE taskHostID = 9500');
    if ($task) {
        $pdo->prepare("INSERT INTO tasks (taskName, taskHostID, taskTypeID, taskMAC, taskMaintenanceMode, taskStateID, "
            . "taskMaintenanceGrants, taskMaintenanceDeadline, taskMaintenanceResult) "
            . "VALUES ('dock', 9500, 30, '$dock', 'update', ?, ?, ?, ?)")->execute($task);
    }
    $r = $send('service/ipxe/boot.php', $fields + [
        'mac0' => $dock, 'arch' => 'x86_64', 'platform' => 'efi', 'secureboot' => '01', 'setupmode' => '00',
    ], $tls);
    $r['won'] = $pdo->query('SELECT hostID FROM hosts WHERE hostSbState IS NOT NULL OR hostArchID IS NOT NULL ORDER BY hostID')
        ->fetchAll(\PDO::FETCH_COLUMN);
    return $r;
};
$soon = date('Y-m-d H:i:s', time() + 5 * 86400);
$known = ['sysuuid' => $uuid];
$unresolved = '{"a":["x.cab","2.0","d"]}';
foreach (
    [
        'an idle temporary host gives way' => [['enforce', [], $known], ['1']],
        'so does one whose write is resolved' => [['enforce', [4, $unresolved, $soon, '{}'], $known], ['1']],
        'register mode does the same' => [['register', [], $known], ['1']],
        'a queued task keeps the MAC' => [['enforce', [1, null, null, null], $known], []],
        'a running task keeps the MAC' => [['enforce', [3, null, null, null], $known], []],
        'a canceled, unresolved write keeps the MAC' => [['enforce', [5, $unresolved, $soon, null], $known], []],
        'firmware that names no host changes nothing' => [['enforce', [], ['sysuuid' => '11111111-2222-4333-8444-555555555555']], []],
        'no firmware identity changes nothing' => [['enforce', [], []], []],
        'log mode changes nothing' => [['log', [], $known], []],
    ] as $label => [$case, $won]
) {
    $r = $dockBoot(...$case);
    $t->check("dock: $label: " . json_encode($r['won']) . ([] === $won || $won !== $r['won'] ? $show($r) : ''),
        200 === $r['status'] && $won === array_map('strval', $r['won']));
}
$t->check('dock: no boot stored a firmware identity on the temporary host', 0 === $count('inventory', 'iHostID = 9500'));
$r = $dockBoot('enforce', [], $known);
$t->check('dock: after boots that kept the MAC, an idle temporary host still gives way' . $show($r),
    ['1'] === array_map('strval', $r['won']));
// A serial on the temporary host cannot make the machine an unregistered one.
$pdo->exec("REPLACE INTO inventory (iHostID, iSysserial) VALUES (9500, 'DOCK-A')");
$r = $dockBoot('register', [], ['sysserial' => 'DOCK-B']);
$t->check('dock: the serial clash of register mode does not run on a temporary host' . $show($r), 200 === $r['status']
    && [] === $r['won'] && false === strpos($r['log'], 'booting as an unregistered machine'));

// A registered computer that sends the reserved dock MAC first.
$r = $send('register', [], ['REGISTER_METHOD' => 'regExists', 'REGISTER_MACS' => "$dock,02:00:00:00:01:01"]);
$t->check('dock: a repeated registration names the registered host' . $show($r),
    false !== strpos($r['body'], 'already registered as registered') && false === strpos($r['body'], 'fw-'));

// Create Host answers a reserved MAC as the PXE registration does.
$create = static function (string $address) use ($db): array {
    return webPageFormPost(
        __FILE__,
        ['node' => 'host', 'sub' => 'add'],
        ['host' => 'new-pc', 'mac' => $address],
        wsafeEnv($db, ['MAINTENANCE_CHILD' => 'page'])
    );
};
$r = $create($dock);
$t->check('Create Host says that the MAC is reserved and names no host' . $show($r),
    false !== strpos($r['body'], 'This computer is reserved for firmware maintenance.')
    && false === strpos($r['body'], 'fw-') && 0 === $count('hosts', "hostName = 'new-pc'"));
$r = $create('02:00:00:00:01:01');
$t->check('Create Host still names a regular host' . $show($r),
    false !== strpos($r['body'], 'A host with this mac already exists with name: registered'));

// MP518's retained readback used the raw number 65588 for the approved
// triplet 0.1.52. Recreate that format transition through the real endpoint.
$setting->execute(['FOG_FIRMWARE_MAX_CONCURRENT', '99']);
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '1']);
$numericMac = '02:00:00:00:24:0b';
$numericTarget = '0.1.52';
$pdo->prepare(
    'INSERT INTO firmwareDecision (fdGuid, fdVersion, fdCab, fdSha256, fdState) '
    . "VALUES (?, '0.1.52', ?, ?, 'approved')"
)->execute([$guid, $cab, $digest]);
$r = $menu($numericMac, 'update', 'updater', $tls);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $numericProof);
$numericIdentity = ['mac' => $numericMac, 'fogtoken' => $numericProof[1] ?? ''];
$numericTask = (int)$pdo->query("SELECT taskID FROM tasks WHERE taskMAC = '$numericMac'")->fetchColumn();
$t->check('numeric readback fixture starts a native firmware task',
    $numericTask > 0 && $numericIdentity['fogtoken'] !== '');
$r = $send('service/Pre_Stage1.php', $numericIdentity, $tls);
$t->check('numeric readback fixture checks in', false !== strpos($r['body'], '##@GO'));
$numericReport = json_encode(['Devices' => [[
    'DeviceId' => str_repeat('a', 40), 'Name' => 'Fixture BIOS', 'Plugin' => 'uefi_capsule',
    'Version' => '0.1.51', 'VersionFormat' => 'triplet', 'Guid' => [$guid],
    'Releases' => [['Version' => $numericTarget, 'FogCab' => $cab, 'FogSha256' => $digest]]
]]]);
$r = $send('service/firmware.php', $numericIdentity + [
    'firmware' => base64_encode((string)$numericReport), 'maintenance_status' => 'metadata-verified'
], $tls);
$t->check('numeric readback fixture posts the original triplet', $r['status'] === 200);
$numericGrant = $numericIdentity + [
    'action' => 'grant', 'file' => $cab, 'sha256' => $digest, 'version' => $numericTarget,
    'device' => str_repeat('a', 40), 'delivery' => 'nvram',
];
$t->check('numeric readback fixture gets one native grant', $cache($numericGrant)['status'] === 204);
$r = $bootReadback($numericMac);
preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $numericProof);
$numericVerifier = ['mac' => $numericMac, 'fogtoken' => $numericProof[1] ?? ''];
$t->check('numeric readback fixture resumes the same task',
    false !== strpos($r['body'], 'fwnvramtask=' . $numericTask)
    && $numericVerifier['fogtoken'] !== $numericIdentity['fogtoken']);
$rawReadback = $deviceReport('65588', [], ['VersionFormat' => 'number', 'Plugin' => 'uefi_capsule']);
$r = $readback($numericVerifier, $rawReadback);
$numericState = $pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $numericTask")->fetchColumn();
$t->check('recorded raw version completes the authenticated task without a second write' . $show($r),
    $r['status'] === 200 && (int)$numericState === 4);

// A Dell BIOS reports its raw number too. The dell-bios format of the scan
// before the write tells the installed 1.15.2 (69378) from the old 1.15.1.
$pdo->prepare(
    'INSERT INTO firmwareDecision (fdGuid, fdVersion, fdCab, fdSha256, fdState) '
    . "VALUES (?, '1.15.2', ?, ?, 'approved')"
)->execute([$guid, $cab, $digest]);
$dellReport = base64_encode((string)json_encode(['Devices' => [[
    'DeviceId' => str_repeat('a', 40), 'Name' => 'Fixture BIOS', 'Plugin' => 'uefi_capsule',
    'Version' => '1.15.1', 'VersionFormat' => 'dell-bios', 'Guid' => [$guid],
    'Releases' => [['Version' => '1.15.2', 'FogCab' => $cab, 'FogSha256' => $digest]]
]]]));
foreach (['02:00:00:00:24:0c' => ['69378', 4], '02:00:00:00:24:0d' => ['69377', 6]] as $dellMac => [$raw, $state]) {
    $r = $menu($dellMac, 'update', 'updater', $tls);
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $dellProof);
    $dell = ['mac' => $dellMac, 'fogtoken' => $dellProof[1] ?? ''];
    $send('service/Pre_Stage1.php', $dell, $tls);
    $send('service/firmware.php', $dell + ['firmware' => $dellReport, 'maintenance_status' => 'metadata-verified'], $tls);
    $granted = $cache($dell + [
        'action' => 'grant', 'file' => $cab, 'sha256' => $digest, 'version' => '1.15.2',
        'device' => str_repeat('a', 40), 'delivery' => 'nvram',
    ])['status'];
    $r = $bootReadback($dellMac);
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $dellProof);
    $r = $readback(
        ['mac' => $dellMac, 'fogtoken' => $dellProof[1] ?? ''],
        $deviceReport($raw, [], ['VersionFormat' => 'number', 'Plugin' => 'uefi_capsule'])
    );
    $ended = (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskMAC = '$dellMac'")->fetchColumn();
    $t->check("a dell-bios update to 1.15.2 that reports $raw ends {$states[$state]}, got $ended" . $show($r),
        $granted === 204 && $r['status'] === 200 && $ended === $state);
}

/*
 * The check boot of an update sends its warnings to taskerror.php. Its proof
 * may add a warning to the log of its own task, and nothing else.
 */
$warned = [];
foreach (['a' => '02:00:00:00:24:0e', 'b' => '02:00:00:00:24:0f'] as $name => $address) {
    $r = $menu($address, 'update', 'updater', $tls);
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $m);
    $who = ['mac' => $address, 'fogtoken' => $m[1] ?? ''];
    $send('service/Pre_Stage1.php', $who, $tls);
    $send('service/firmware.php', $who + ['firmware' => $dellReport, 'maintenance_status' => 'metadata-verified'], $tls);
    $granted = $cache($who + [
        'action' => 'grant', 'file' => $cab, 'sha256' => $digest, 'version' => '1.15.2',
        'device' => str_repeat('a', 40), 'delivery' => 'nvram',
    ])['status'];
    $t->check("warning fixture $name owns a write grant", $granted === 204);
    $warned[$name] = ['update' => $who,
        'task' => (int)$pdo->query("SELECT taskID FROM tasks WHERE taskMAC = '$address'")->fetchColumn()];
}
$warnTask = $warned['a']['task'];
// All the report rows, and the state of both tasks.
$reports = static function () use ($pdo, $warned): string {
    $ids = $warned['a']['task'] . ', ' . $warned['b']['task'];
    return (string)json_encode([
        $pdo->query("SELECT taskID, logType, logText FROM taskLog WHERE logType IN ('error', 'warning') ORDER BY id")
            ->fetchAll(\PDO::FETCH_NUM),
        $pdo->query("SELECT taskID, taskStateID, taskMaintenanceMode, taskTokenHash FROM tasks WHERE taskID IN ($ids) ORDER BY taskID")
            ->fetchAll(\PDO::FETCH_NUM),
    ]);
};
$say = static function (array $who, array $fields = [], array $env = []) use ($send, $tls): array {
    return $send('service/taskerror.php', $who + $fields + ['type' => 'warning', 'text' => 'check boot line'], $env + $tls);
};
$refused = static function (
    string $name,
    array $who,
    array $fields = [],
    array $env = [],
    string $answer = 'No Active Task found for Host'
) use (
    $t,
    $say,
    $reports,
    $show
): void {
    $before = $reports();
    $r = $say($who, $fields, $env);
    $t->check("$name writes nothing" . $show($r), $before === $reports());
    $t->check("$name is refused" . $show($r), '##' === trim($r['body']) && false !== strpos($r['log'], $answer));
};
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '0']);
$refused('a warning with an update proof while updates are off', $warned['a']['update']);
$setting->execute(['FOG_FIRMWARE_MAINTENANCE_UPDATE', '1']);
foreach (array_keys($warned) as $name) {
    $r = $bootReadback($warned[$name]['update']['mac']);
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $m);
    $warned[$name]['verify'] = ['mac' => $warned[$name]['update']['mac'], 'fogtoken' => $m[1] ?? ''];
}
$checkBoot = $warned['a']['verify'];
$refused('a check boot warning on a storage node', $checkBoot, [], ['MAINTENANCE_NODE' => '1']);
$refused('an error with the check boot proof', $checkBoot, ['type' => 'error']);
$refused('a report with no type and the check boot proof', $checkBoot, ['type' => '']);
$refused('a report with an unknown type and the check boot proof', $checkBoot, ['type' => 'state']);
$refused('a warning with a wrong proof', ['fogtoken' => str_repeat('0', 64)] + $checkBoot);
$refused('a warning with no proof', ['mac' => $checkBoot['mac']], [], [], 'boot proof is missing or invalid');
// The lookup of the check boot fails: the machine gets the first refusal.
$pdo->exec('ALTER TABLE tasks RENAME COLUMN taskStateChangedTime TO hiddenTime');
$refused('a warning while its lookup fails', $checkBoot);
$pdo->exec('ALTER TABLE tasks RENAME COLUMN hiddenTime TO taskStateChangedTime');
$refused('a warning with the replaced update proof', $warned['a']['update']);
$refused('a warning with the proof of another task', ['fogtoken' => $warned['b']['verify']['fogtoken']] + $checkBoot);
$refused('a warning over HTTP', $checkBoot, [], ['MAINTENANCE_TLS' => '0']);
$deadline = $pdo->query("SELECT taskMaintenanceDeadline FROM tasks WHERE taskID = $warnTask")->fetchColumn();
$pdo->exec("UPDATE tasks SET taskMaintenanceDeadline = '2000-01-07' WHERE taskID = $warnTask");
$refused('a warning with an expired proof', $checkBoot);
$pdo->exec("UPDATE tasks SET taskMaintenanceDeadline = '$deadline' WHERE taskID = $warnTask");
$warnState = (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $warnTask")->fetchColumn();
$pdo->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $warnTask");
$refused('a warning for a canceled task', $checkBoot);
$pdo->exec("UPDATE tasks SET taskStateID = $warnState WHERE taskID = $warnTask");

$before = json_decode($reports(), true);
$r = $say($checkBoot);
$after = json_decode($reports(), true);
$t->check('a check boot warning lands in the log of its own task and changes no task' . $show($r),
    '##' === trim($r['body']) && $after[1] === $before[1]
    && array_slice($after[0], count($before[0])) == [[$warnTask, 'warning', 'check boot line']]);
$r = $readback($checkBoot, $deviceReport('1.15.2'));
$t->check('the readback still completes the task after its warning' . $show($r), $r['status'] === 200
    && 1 === $count('tasks', "taskID = $warnTask AND taskStateID = 4 AND taskMaintenanceResult IS NOT NULL"));
$refused('a warning after the result is recorded', $checkBoot);

/*
 * FOS had an update, or could not find out, and wrote nothing: it sends
 * unwritten=refused, and the task fails. Anything else completes, as before.
 */
$checkout = static function (array $who, array $fields = []) use ($send, $tls): array {
    return $send('service/Post_Wipe.php', $who + $fields, $tls);
};
$start = static function (string $address, string $mode = 'update') use ($menu, $send, $tls): array {
    $r = $menu($address, $mode, 'update' === $mode ? 'updater' : 'tech', $tls);
    preg_match('/ fogtoken=([0-9a-f]{64})(\s|$)/', $r['body'], $m);
    $who = ['mac' => $address, 'fogtoken' => $m[1] ?? ''];
    $send('service/Pre_Stage1.php', $who, $tls);
    return $who;
};
// The task, its state rows, its webhook events and its audit rows.
$ending = static function (string $address) use ($pdo): array {
    $task = (int)$pdo->query("SELECT taskID FROM tasks WHERE taskMAC = '$address' ORDER BY taskID DESC LIMIT 1")->fetchColumn();
    $all = static function (string $sql) use ($pdo): array {
        return $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    };
    return [
        'state' => array_map('intval', $all("SELECT taskStateID FROM tasks WHERE taskID = $task")),
        'log' => array_map('intval', $all(
            "SELECT taskStateID FROM taskLog WHERE taskID = $task AND logType = 'state' AND taskStateID IN (4, 6)"
        )),
        'events' => $all("SELECT wevWireName FROM webhookEvents WHERE wevTaskID = $task ORDER BY wevID"),
        'audit' => $all("SELECT alType FROM auditLog WHERE alText = '$address $task' ORDER BY alID"),
        'row' => $all("SELECT CONCAT_WS('|', taskMaintenanceMode, taskTokenHash, taskStateChangedTime) FROM tasks WHERE taskID = $task"),
    ];
};
$is = static function (array $end, int $state, string $event, string $audit): bool {
    return [$state] === $end['state'] && [$state] === $end['log'] && [$event] === $end['events']
        && ["firmware.maintenance.$audit"] === $end['audit'];
};
$noWrite = '02:00:00:00:24:10';
$who = $start($noWrite);
$say($who, ['text' => 'this model is not tested']);
$r = $checkout($who, ['unwritten' => 'refused']);
$first = $ending($noWrite);
$t->check('a refused update ends as Failed, with one failed event and its audit row' . $show($r),
    '##' === trim($r['body']) && $is($first, 6, 'task.failed', 'refused-before-write'));
$t->check('the reason of the refusal is a warning in the log of the failed task',
    1 === $count('taskLog', "logType = 'warning' AND logText = 'this model is not tested' "
        . "AND taskID = (SELECT taskID FROM tasks WHERE taskMAC = '$noWrite')"));
$r = $checkout($who, ['unwritten' => 'refused']);
$t->check('a repeated refusal is acknowledged and changes nothing' . $show($r),
    200 === $r['status'] && '##' === trim($r['body']) && $first === $ending($noWrite));
$r = $checkout($who);
$t->check('a repeat without the field does not complete the failed task' . $show($r), $first === $ending($noWrite));
$r = $checkout(['fogtoken' => str_repeat('0', 64)] + $who, ['unwritten' => 'refused']);
$t->check('a refusal with a wrong proof is not acknowledged' . $show($r),
    '##' !== trim($r['body']) && $first === $ending($noWrite));

foreach ([
    '02:00:00:00:24:11' => [],
    '02:00:00:00:24:12' => ['unwritten' => 'Refused'],
    '02:00:00:00:24:13' => ['unwritten' => ''],
    '02:00:00:00:24:14' => ['unwritten' => ['refused']],
] as $address => $fields) {
    $who = $start($address);
    $r = $checkout($who, $fields);
    $done = $ending($address);
    $t->check('an update with ' . json_encode($fields) . ' completes' . $show($r),
        '##' === trim($r['body']) && $is($done, 4, 'task.completed', 'no-write-granted'));
    $r = $checkout($who, ['unwritten' => 'refused']);
    $t->check('a later refusal does not change the completed task' . $show($r),
        '##' === trim($r['body']) && $done === $ending($address));
}
$who = $start('02:00:00:00:24:15', 'inventory');
$r = $checkout($who, ['unwritten' => 'refused']);
$t->check('the field does not count for an inventory task' . $show($r),
    '##' === trim($r['body']) && [4] === $ending('02:00:00:00:24:15')['state']);

$grantMac = '02:00:00:00:24:16';
$who = $start($grantMac);
$send('service/firmware.php', $who + ['firmware' => $dellReport, 'maintenance_status' => 'metadata-verified'], $tls);
$granted = $cache($who + [
    'action' => 'grant', 'file' => $cab, 'sha256' => $digest, 'version' => '1.15.2',
    'device' => str_repeat('a', 40), 'delivery' => 'nvram',
])['status'];
$before = $ending($grantMac);
$r = $checkout($who, ['unwritten' => 'refused']);
$t->check('a refusal after a write grant is a conflict' . $show($r),
    204 === $granted && 409 === $r['status'] && $before === $ending($grantMac));
$pdo->exec("UPDATE tasks SET taskStateID = 6 WHERE taskMAC = '$grantMac'");
$before = $ending($grantMac);
$r = $checkout($who, ['unwritten' => 'refused']);
$t->check('so is a refusal of a failed task with a write grant' . $show($r),
    409 === $r['status'] && $before === $ending($grantMac));

// The reservation of a refused update stays as long as that of a completed one.
$kept = static function (string $address) use ($count): bool {
    return 1 === $count('hostMAC', "hmMAC = '$address'");
};
$errorMac = '02:00:00:00:24:17';
$send('service/taskerror.php', $start($errorMac) + ['text' => 'fixture'], $tls);
$send('maintenance-reap', []);
$t->check('a refused and a completed update keep their reservation, a task with an error does not',
    $kept($noWrite) && $kept('02:00:00:00:24:11') && !$kept($errorMac));
$pdo->exec("UPDATE tasks SET taskStateChangedTime = '2000-01-01' WHERE taskMAC IN ('$noWrite', '02:00:00:00:24:11')");
$send('maintenance-reap', []);
$t->check('both reservations are released after 24 hours, and the audit row stays',
    !$kept($noWrite) && !$kept('02:00:00:00:24:11')
    && 1 === $count('auditLog', "alType = 'firmware.maintenance.refused-before-write'"));

$t->finish();
