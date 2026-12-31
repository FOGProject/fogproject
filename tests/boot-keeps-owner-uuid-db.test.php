<?php
/**
 * Another computer on a shared adapter does not take over the host (#4585).
 *
 * THE BUG THIS GUARDS. The boot menu stores the firmware identity that iPXE
 * reports on the host of the MAC. It stopped only at a serial that differs. So
 * with placeholder serials, a second laptop on the adapter replaced the UUID
 * of the adapter's owner, and FOG then took the second laptop for the owner on
 * every adapter. A placeholder UUID replaced a good one too.
 *
 * What has to hold:
 *
 *   - a usable stored UUID or memory fingerprint is replaced only when a
 *     serial that both sides know is equal;
 *   - an empty value is filled only when the UUID or a serial agrees, or when
 *     the row names no computer yet;
 *   - else nothing of the request is stored, and one log line says so;
 *   - the same through a storage node, where the main server checks again;
 *   - the inventory of a task brings a new mainboard with no usable serial.
 *     One with no token, right after a registration, replaces no other
 *     computer.
 *
 * Each case is a real request in a php-cgi child on a scratch database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/boot-keeps-owner-uuid-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('BOOT_UUID_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('boot-keeps-owner-uuid-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    if ('1' === (string)getenv('BOOT_UUID_NODE')) {
        // A storage node, with the operations of the main server behind it.
        \FOG\Service\NodeWrites::useForTest(new class([1]) extends \FOG\Service\NodeReportClient {
            public function send(array $ops, array $ok = []): array
            {
                \FOG\Service\NodeWrites::useForTest(null, false);
                $results = [];
                foreach ($ops as $op) {
                    $results[] = \FOG\Net\NodeReportOps::run($op, [1]) ?? ['ok' => false];
                }
                \FOG\Service\NodeWrites::useForTest($this, true);
                return $results;
            }
        }, true);
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP boot keeps owner uuid: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the boot identity cases did not run');
    echo "SKIP boot keeps owner uuid: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$setting = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
foreach (['FOG_WEB_HOST' => '192.0.2.1', 'FOG_TFTP_HOST' => '192.0.2.1', 'FOG_HOST_IDENTIFY_SMBIOS' => 'off'] as $key => $value) {
    $setting->execute([$key, $value]);
}
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (10, 'Inventory', 'x', 'fog', '')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass) VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '/images', '/images', 10, 'x', 'x')");

const ADAPTER = '02:45:85:00:00:01';
const OWN = '4c4c4544-0031-4a10-8052-b4c04f4a3101';
// OWN with its first three fields in the other byte order.
const OWN_SWAPPED = '44454c4c-3100-104a-8052-b4c04f4a3101';
const OTHER = '4c4c4544-0031-4a10-8052-b4c04f4a3202';
const ZERO = '00000000-0000-0000-0000-000000000000';
const OEM = 'To be filled by O.E.M.';
const COLUMNS = [
    'sysuuid' => 'iSystemUUID', 'sysserial' => 'iSysserial', 'mbserial' => 'iMbserial',
    'caseasset' => 'iCaseasset', 'memserials' => 'iMemSerials',
];
$memory = ['OWNRAM01' => sha1('OWNRAM01'), 'NEWRAM02' => sha1('NEWRAM02')];

/** Makes the host of the adapter, with an inventory row of these values. */
$reset = static function (array $row, string $created = '2026-01-01 00:00:00') use ($pdo): void {
    foreach (['auditLog', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->prepare("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (1, 'zz-owner', ?)")->execute([$created]);
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . ADAPTER . "', '1', '0')");
    $names = $values = '';
    foreach ($row as $field => $value) {
        $names .= ', ' . COLUMNS[$field];
        $values .= ', ' . $pdo->quote($value);
    }
    $pdo->exec("INSERT INTO inventory (iHostID$names) VALUES (1$values)");
};
$stored = static function () use ($pdo): array {
    $row = $pdo->query('SELECT * FROM inventory WHERE iHostID = 1')->fetch(\PDO::FETCH_ASSOC);
    return array_map(static function ($column) use ($row) {
        return (string)$row[$column];
    }, COLUMNS);
};
$send = static function (string $file, array $post, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'BOOT_UUID_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), http_build_query($post));
};
$empty = array_fill_keys(array_keys(COLUMNS), '');

// 1. The boot menu: [label, stored, reported, what changes, a line is logged].
// `memserials` is stored as the fingerprint and reported as one serial.
$oem = ['sysserial' => OEM, 'mbserial' => OEM];
$cases = [
    ['another UUID, placeholder serials: nothing, also no empty field', ['sysuuid' => OWN, 'sysserial' => OEM], ['sysuuid' => OTHER, 'mbserial' => 'MB-2', 'caseasset' => 'TAG-2', 'memserials' => 'NEWRAM02'] + $oem, [], true],
    ['another UUID, the serials are empty: nothing', ['sysuuid' => OWN], ['sysuuid' => OTHER, 'sysserial' => 'SER-2'], [], true],
    ['another UUID, no serial reported: nothing', ['sysuuid' => OWN, 'sysserial' => 'SER-1'], ['sysuuid' => OTHER], [], true],
    ['another UUID, the serial differs: nothing, as before', ['sysuuid' => OWN, 'sysserial' => 'SER-1'], ['sysuuid' => OTHER, 'sysserial' => 'SER-2', 'caseasset' => 'TAG-2'], [], true],
    ['a new mainboard, equal system serial: the new UUID', ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'mbserial' => 'MB-1'], ['sysuuid' => OTHER, 'sysserial' => 'ser-1', 'mbserial' => 'MB-2', 'caseasset' => 'TAG-1'], ['sysuuid' => OTHER, 'caseasset' => 'TAG-1'], false],
    ['equal board serial, the system serial is a placeholder: the new UUID', ['sysuuid' => OWN, 'sysserial' => OEM, 'mbserial' => 'MB-1'], ['sysuuid' => OTHER, 'sysserial' => OEM, 'mbserial' => 'MB-1'], ['sysuuid' => OTHER], false],
    ['a placeholder UUID, equal serial: the good one stays', ['sysuuid' => OWN, 'sysserial' => 'SER-1'], ['sysuuid' => '03000200-0400-0500-0006-000700080009', 'sysserial' => 'SER-1'], [], false],
    ['a UUID of zeros, no serial: the good one stays', ['sysuuid' => OWN], ['sysuuid' => ZERO], [], true],
    ['a UUID of F, no serial: the good one stays', ['sysuuid' => OWN], ['sysuuid' => 'ffffffff-ffff-ffff-ffff-ffffffffffff'], [], true],
    ['a UUID of zeros and a serial, the stored serial is empty: nothing', ['sysuuid' => OWN], ['sysuuid' => ZERO, 'sysserial' => 'SER-2'], [], true],
    ['no UUID and a serial, the stored serial is empty: nothing', ['sysuuid' => OWN], ['sysserial' => 'SER-2'], [], true],
    ['only a stored serial, another one is a placeholder: nothing', ['sysserial' => 'SER-1'], ['sysuuid' => OTHER] + $oem, [], true],
    ['only a stored board serial and no serial reported: nothing', ['mbserial' => 'MB-1'], ['sysuuid' => OTHER], [], true],
    ['only a stored serial that agrees: the rest is filled', ['sysserial' => 'SER-1'], ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'mbserial' => 'MB-1'], ['sysuuid' => OWN, 'mbserial' => 'MB-1'], false],
    ['an empty row is filled', [], ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'memserials' => 'NEWRAM02'], ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'memserials' => $memory['NEWRAM02']], false],
    ['a row with a fingerprint only is filled', ['memserials' => $memory['OWNRAM01']], ['sysuuid' => OWN, 'memserials' => 'NEWRAM02'], ['sysuuid' => OWN], false],
    ['a row of placeholders gets the good UUID', ['sysuuid' => ZERO] + $oem, ['sysuuid' => OWN] + $oem, ['sysuuid' => OWN], false],
    ['an empty row and placeholder serials: only the UUID', [], ['sysuuid' => OWN] + $oem, ['sysuuid' => OWN], false],
    ['an empty row and a UUID of zeros: only the serial', [], ['sysuuid' => ZERO, 'sysserial' => 'SER-1'], ['sysserial' => 'SER-1'], false],
    ['the same UUID and a placeholder system serial: only the board serial', ['sysuuid' => OWN], ['sysuuid' => OWN, 'sysserial' => OEM, 'mbserial' => 'MB-1'], ['mbserial' => 'MB-1'], false],
    ['the second boot changes nothing', ['sysuuid' => OWN] + $oem, ['sysuuid' => OWN] + $oem, [], false],
    ['the same UUID in upper case: the empty fields are filled', ['sysuuid' => OWN], ['sysuuid' => strtoupper(OWN), 'sysserial' => 'SER-1', 'caseasset' => 'TAG-1'], ['sysserial' => 'SER-1', 'caseasset' => 'TAG-1'], false],
    ['the same UUID in the other byte order: the empty fields are filled', ['sysuuid' => OWN], ['sysuuid' => OWN_SWAPPED, 'sysserial' => 'SER-1'], ['sysserial' => 'SER-1'], false],
    ['new memory, equal serial: the new fingerprint', ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'memserials' => $memory['OWNRAM01']], ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'memserials' => 'NEWRAM02'], ['memserials' => $memory['NEWRAM02']], false],
    ['new memory, no usable serial: the old fingerprint stays', ['sysuuid' => OWN, 'memserials' => $memory['OWNRAM01']], ['sysuuid' => OWN, 'memserials' => 'NEWRAM02'], [], false],
    ['no stored fingerprint: it is filled', ['sysuuid' => OWN], ['sysuuid' => OWN, 'memserials' => 'NEWRAM02'], ['memserials' => $memory['NEWRAM02']], false],
];
foreach (['main server' => [], 'storage node' => ['BOOT_UUID_NODE' => '1']] as $where => $env) {
    foreach ($cases as list($label, $row, $reported, $change, $logged)) {
        $reset($row);
        if (isset($reported['memserials'])) {
            $reported['memserial0'] = $reported['memserials'];
            unset($reported['memserials']);
        }
        $r = $send('service/ipxe/boot.php', ['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => ADAPTER] + $reported, $env);
        $t->check(
            "$where, $label" . ' [' . json_encode($stored()) . ' ' . substr($r['log'], -300) . ']',
            0 === strpos($r['body'], '#!ipxe') && $change + $row + $empty == $stored()
        );
        $t->check("$where, $label: the log", $logged === (false !== strpos($r['log'], 'nothing recorded')));
    }
}

// 2. The inventory post of FOS. The task token proves the task of the host.
$post = ['mac' => ADAPTER, 'sysuuid' => OTHER, 'sysserial' => OEM, 'mbserial' => OEM, 'sysproduct' => 'Other'];
$inventory = static function (array $more = []) use ($send, $post): array {
    return $send('service/inventory.php', array_map('base64_encode', $more + $post));
};
$token = str_repeat('a1', 32);
$reset(['sysuuid' => OWN, 'sysserial' => OEM]);
$pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskReportTokenHash) VALUES (81, 'zz-task', 1, 1, 10, '" . hash('sha256', $token) . "')");
$r = $send('service/inventory.php', array_map('base64_encode', $post) + ['fogreporttoken' => $token]);
$t->check('the inventory of a task brings the new UUID with no usable serial [' . $r['body'] . ']', 'Done' === trim($r['body']) && OTHER === $stored()['sysuuid']);
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    $now = gmdate('Y-m-d H:i:s');
    $reset(['sysuuid' => OWN, 'sysserial' => OEM], $now);
    $r = $inventory();
    $t->check("$mode: with no token, another computer does not replace the inventory [" . $r['body'] . ']', 'Done' !== trim($r['body']) && OWN === $stored()['sysuuid']);
    foreach ([
        'a UUID of zeros' => [['sysserial' => OEM], ['sysuuid' => ZERO]],
        'a UUID of zeros and a serial' => [['sysserial' => OEM], ['sysuuid' => ZERO, 'sysserial' => 'SER-2']],
        'an empty UUID' => [['sysserial' => OEM], ['sysuuid' => '']],
        'a UUID of zeros, a stored serial' => [['sysserial' => 'SER-1'], ['sysuuid' => ZERO]],
    ] as $label => list($row, $more)) {
        $row = ['sysuuid' => OWN] + $row;
        $reset($row, $now);
        $r = $inventory($more);
        $t->check("$mode: with no token, $label does not replace the inventory [" . $r['body'] . ']', 'Done' !== trim($r['body']) && $row + $empty == $stored());
    }
    $reset([], $now);
    $r = $inventory();
    $t->check("$mode: the first inventory after a registration needs no token [" . $r['body'] . ']', 'Done' === trim($r['body']) && OTHER === $stored()['sysuuid']);
    foreach ([OWN, strtoupper(OWN), OWN_SWAPPED] as $uuid) {
        $reset(['sysuuid' => OWN, 'sysserial' => OEM], $now);
        $r = $inventory(['sysuuid' => $uuid, 'mbserial' => 'MB-1']);
        $t->check("$mode: with no token, the same computer ($uuid) stores its inventory [" . $r['body'] . ']', 'Done' === trim($r['body']) && 'MB-1' === $stored()['mbserial']);
    }
}
// Register mode: the second computer has a host. Only a serial that differs
// moves the inventory there. A UUID can be a copied one, so it only refuses.
// The window is the one of the second computer's own host (#4522).
foreach ([
    'only the UUID differs: refused' => [[], '', gmdate('Y-m-d H:i:s')],
    'the serial differs, its own host is old: refused' => [['sysserial' => 'SER-2'], '', '2026-01-01 00:00:00'],
    'the serial differs: stored on its own host' => [['sysserial' => 'SER-2'], 'Other', gmdate('Y-m-d H:i:s')],
] as $label => list($more, $product, $created)) {
    $reset(['sysuuid' => OWN, 'sysserial' => $more ? 'SER-1' : OEM], gmdate('Y-m-d H:i:s'));
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (2, 'zz-second', '$created')");
    $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '" . OTHER . "')");
    $r = $inventory($more);
    $t->check(
        "register, $label [" . $r['body'] . ']',
        ('' !== $product) === ('Done' === trim($r['body'])) && OWN === $stored()['sysuuid']
        && $product === (string)$pdo->query('SELECT iSysproduct FROM inventory WHERE iHostID = 2')->fetchColumn()
    );
}

$t->finish();
