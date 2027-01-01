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
 *     computer;
 *   - an inventory post stores nothing after a failed read that decides the
 *     host or the refusal (#4606), or that the memory fingerprint needs. A post
 *     with a token is not refused for a read that it does not need;
 *   - register mode: with no serial to compare, another UUID is another
 *     machine (#4642). The boot menu, the registration check and the
 *     inventory post give that one answer, so the computer registers as its
 *     own host and never writes the owner's inventory. off, log and enforce
 *     keep their answers.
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
    // As LoadGlobals does it.
    \FOG\Base\SmbiosIdentity::ignoreFrom(static function () {
        return (string)\FOG\Base\FOGBase::getSetting('FOG_HOST_IDENTIFY_SMBIOS_IGNORE');
    });
    if ('' !== (string)getenv('BOOT_UUID_FAIL')) {
        // Only the n-th statement that matches fails, as a real query error.
        // Without the cache, each setting is a read of its own.
        FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
        FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
        $args = new \ReflectionProperty(ApiRouteSlowPdo::class, '_connArgs');
        $args->setAccessible(true);
        $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
        $link->setAccessible(true);
        $link->setValue(null, new class(...$args->getValue($link->getValue())) extends ApiRouteSlowPdo {
            private $_seen = 0;

            #[\ReturnTypeWillChange]
            public function prepare($statement, $options = [])
            {
                if (preg_match((string)getenv('BOOT_UUID_FAIL'), (string)$statement) && ++$this->_seen === (int)getenv('BOOT_UUID_FAIL_NTH')) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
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
const UNKNOWN_MAC = '02:45:85:00:00:09';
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

// 3. A failed read decides nothing (#4606). Most of them do not throw. They
// look like no stored identity or no placeholder list. The new computer sends
// its inventory with the adapter of host 1, and the product shows where it went.
$add = ['sysserial' => 'SER-2', 'sysproduct' => 'New'];
// In register mode the serial names host 2, so that host takes the post: its own
// window without a token, its own task with one (#4522).
$arrange = static function (string $mode, bool $withToken, array $row, int $taskHost = 1) use ($pdo, $setting, $reset, $token): void {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    $reset($row, $withToken ? '2026-01-01 00:00:00' : gmdate('Y-m-d H:i:s'));
    $created = $withToken ? '2026-01-01 00:00:00' : gmdate('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (2, 'zz-second', '$created')");
    $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '" . OTHER . "')");
    if ($withToken) {
        $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskReportTokenHash) VALUES (81, 'zz-task', $taskHost, 1, 10, '" . hash('sha256', $token) . "')");
    }
};
$failing = static function (array $more, bool $withToken, string $pattern, int $n) use ($send, $post, $token): array {
    return $send(
        'service/inventory.php',
        array_map('base64_encode', $more + $post) + ($withToken ? ['fogreporttoken' => $token] : []),
        ['BOOT_UUID_FAIL' => $pattern, 'BOOT_UUID_FAIL_NTH' => (string)$n]
    );
};
$hostsOfPost = static function () use ($pdo): array {
    return array_map('intval', $pdo->query("SELECT iHostID FROM inventory WHERE iSysproduct = 'New'")->fetchAll(\PDO::FETCH_COLUMN));
};
$audits = static function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType = 'host.inventory'")->fetchColumn();
};
// [label, mode, with a token, the posted values, the host it belongs to].
foreach ([
    ['no token, another serial', 'off', false, $add, 0],
    ['no token, only another UUID', 'off', false, ['sysserial' => OEM] + $add, 0],
    ['no token, register, another serial', 'register', false, $add, 2],
    ['token, a new mainboard', 'off', true, $add, 1],
    ['token, register, another serial', 'register', true, $add, 2],
] as list($label, $mode, $withToken, $more, $owner)) {
    $refused = 0;
    for ($n = 1; $n < 80; $n++) {
        $arrange($mode, $withToken, ['sysuuid' => OWN, 'sysserial' => 'SER-1'], max(1, $owner));
        $r = $failing($more, $withToken, '/^\s*SELECT/i', $n);
        if (false === strpos($r['log'], 'zz_failed_read')) {
            break;
        }
        $done = 'Done' === trim($r['body']);
        $refused += $done ? 0 : 1;
        $t->check(
            "$label, failed read $n: the right host or no host, got " . json_encode($hostsOfPost()) . ' [' . $r['body'] . ']',
            $done ? $owner > 0 && [$owner] === $hostsOfPost() : [] === $hostsOfPost() && 0 === $audits()
        );
    }
    $t->check("$label: reads failed and were refused, $refused of " . ($n - 1), $refused > 3 && $n < 80);
    $t->check("$label, no failed read: host $owner [" . $r['body'] . ']', ($owner ? [$owner] : []) === $hostsOfPost());
}
// The placeholder list of the site is a read too. Without it, two computers
// with the same placeholder serial look like one.
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS_IGNORE', 'SITE-PLACEHOLDER']);
$same = ['sysserial' => 'SITE-PLACEHOLDER'] + $add;
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    foreach (['with memory serials' => ['memserials' => 'NEWRAM02'], 'no memory serials' => []] as $what => $mem) {
        // With a token, only register mode uses the list to choose the host. A
        // fingerprint of memory serials needs it too, whatever the mode.
        foreach (['no token' => false, 'token' => true] as $who => $withToken) {
            $needed = !$withToken || 'register' === $mode || [] !== $mem;
            $label = "$mode, $who, $what, the placeholder list";
            for ($n = 1; $n < 40; $n++) {
                $arrange($mode, $withToken, ['sysuuid' => OWN, 'sysserial' => 'SITE-PLACEHOLDER']);
                $pdo->exec("UPDATE inventory SET iMemSerials = 'STORED-PRINT' WHERE iHostID = 1");
                $r = $failing($mem + $same, $withToken, '/FOG_HOST_IDENTIFY_SMBIOS_IGNORE/', $n);
                if (false === strpos($r['log'], 'zz_failed_read')) {
                    break;
                }
                $t->check(
                    "$label cannot be read ($n): " . ($needed ? 'refused' : 'stored') . ' [' . $r['body'] . ']',
                    $needed
                        ? 'Invalid Host' === trim($r['body']) && [] === $hostsOfPost() && 0 === $audits()
                        : 'Done' === trim($r['body']) && [1] === $hostsOfPost()
                );
                // Without the list, a placeholder looks like a real serial.
                $t->check(
                    "$label cannot be read ($n): the stored memory fingerprint stays",
                    'STORED-PRINT' === $pdo->query('SELECT iMemSerials FROM inventory WHERE iHostID = 1')->fetchColumn()
                );
            }
            // A token with no memory serials in another mode reads no list.
            $t->check("$label: read or not needed", $n < 40 && ($n > 1 || !$needed));
            $t->check("$label, no failed read [" . $r['body'] . ']', ($withToken && 'register' !== $mode ? [1] : []) === $hostsOfPost());
        }
    }
}

// 4. Register mode (#4642): the laptop reports placeholder serials and its
// own UUID. [label, stored, reported, another machine]
$setting->execute(['FOG_REGISTRATION_ENABLED', '1']);
$owner = ['sysuuid' => OWN, 'sysserial' => 'SER-1', 'mbserial' => 'MB-1'];
$laptop = ['sysuuid' => OTHER] + $oem;
$asked = [
    ['placeholder serials and another UUID', $owner, $laptop, true],
    ['no serial reported and another UUID', $owner, ['sysuuid' => OTHER], true],
    ['only a stored UUID, another one', ['sysuuid' => OWN], ['sysuuid' => OTHER, 'sysserial' => 'SER-2'], true],
    ['only a stored serial, placeholders and a UUID', ['sysserial' => 'SER-1'], $laptop, true],
    ['an empty stored row', [], $laptop, false],
    ['the same UUID', $owner, ['sysuuid' => OWN] + $oem, false],
    ['the same UUID in the other byte order', $owner, ['sysuuid' => OWN_SWAPPED] + $oem, false],
    ['an equal serial and another UUID', $owner, ['sysuuid' => OTHER, 'sysserial' => 'SER-1'], false],
    ['a UUID of zeros', $owner, ['sysuuid' => ZERO] + $oem, false],
    ['a malformed UUID', $owner, ['sysuuid' => 'not-a-uuid'] + $oem, false],
    ['no UUID', $owner, $oem, false],
    ['nothing usable', $owner, ['sysuuid' => ZERO, 'caseasset' => 'None'] + $oem, false],
];
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    foreach ($asked as list($label, $row, $reported, $foreign)) {
        $refused = $foreign && 'register' === $mode;
        $reset($row);
        $r = $send('service/ipxe/boot.php', ['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => ADAPTER] + $reported);
        $t->check(
            "$mode, boot menu, $label [" . substr($r['log'], -300) . ']',
            0 === strpos($r['body'], '#!ipxe') && $refused === (false !== strpos($r['log'], 'booting as an unregistered machine'))
        );
        $reset($row);
        $r = $send('service/man.hostexists.php', array_map('base64_encode', ['mac' => ADAPTER] + $reported));
        $t->check(
            "$mode, registration check, $label [" . $r['body'] . ']',
            $refused ? '#!ok' === trim($r['body']) : false !== strpos($r['body'], 'zz-owner')
        );
    }
}

// The whole way of the laptop, with a task queued for the owner.
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
foreach (['FOG_QUICKREG_AUTOPOP' => '0', 'FOG_QUICKREG_SYS_NAME' => 'MAC', 'FOG_QUICKREG_IMG_WHEN_REG' => '0'] as $key => $value) {
    $setting->execute([$key, $value]);
}
$queue = static function () use ($pdo, $token): void {
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskReportTokenHash) VALUES (81, 'zz-task', 1, 1, 10, '" . hash('sha256', $token) . "')");
};
$reset($owner);
$queue();
$r = $send('service/auto.register.php', array_map('base64_encode', ['mac' => ADAPTER] + $laptop));
$new = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
$t->check('the laptop registers as its own host [' . $r['body'] . ']', $new > 1 && $owner + $empty == $stored());
$mac = (string)$pdo->query("SELECT hmMAC FROM hostMAC WHERE hmHostID = $new")->fetchColumn();
$t->check("its MAC is generated, not the adapter's ($mac)", 0 === strpos($mac, '02:') && ADAPTER !== $mac);
// FOS of today posts that inventory with the MAC of the adapter and no token.
// The registration window of the laptop's own host accepts it.
$r = $send('service/inventory.php', array_map('base64_encode', ['mac' => ADAPTER, 'sysproduct' => 'Laptop'] + $laptop));
$t->check(
    'its inventory lands on its own host [' . $r['body'] . ']',
    'Done' === trim($r['body']) && $owner + $empty == $stored()
    && 'Laptop' === $pdo->query("SELECT iSysproduct FROM inventory WHERE iHostID = $new")->fetchColumn()
);
$r = $send('service/man.hostexists.php', array_map('base64_encode', ['mac' => ADAPTER] + $laptop));
$t->check('and it is registered one step later [' . $r['body'] . ']', false === strpos($r['body'], 'zz-owner') && false !== strpos($r['body'], 'registered'));

// The inventory post of another computer, even with the owner's token.
$posted = static function (array $more) use ($send, $token): array {
    return $send('service/inventory.php', array_map('base64_encode', $more + ['mac' => ADAPTER, 'sysproduct' => 'New']) + ['fogreporttoken' => $token]);
};
$product = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT iSysproduct FROM inventory WHERE iHostID = 1')->fetchColumn();
};
$reset($owner);
$queue();
$r = $posted($laptop);
$t->check('register: another computer does not replace the owner [' . $r['body'] . ']', 'Done' !== trim($r['body']) && $owner + $empty == $stored() && '' === $product());
$reset($owner);
$queue();
$r = $posted(['sysuuid' => ZERO] + $oem);
$t->check(
    'register: a computer with nothing usable keeps the stored identity [' . $r['body'] . ']',
    'Done' === trim($r['body']) && $owner + $empty == $stored() && 'New' === $product()
);
// The repaired computer: `enforce` for one inventory task brings the new UUID.
$reset($owner);
$queue();
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'enforce']);
$r = $posted($laptop);
$t->check('enforce: the inventory task brings the new mainboard [' . $r['body'] . ']', 'Done' === trim($r['body']) && OTHER === $stored()['sysuuid']);
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
$r = $send('service/man.hostexists.php', array_map('base64_encode', ['mac' => ADAPTER] + $laptop));
$t->check('and register mode knows it again [' . $r['body'] . ']', false !== strpos($r['body'], 'zz-owner'));

// A failed read of the inventory keeps the answer: the known host stays.
$reset($owner);
$r = $send(
    'service/ipxe/boot.php',
    ['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => ADAPTER] + $laptop,
    ['BOOT_UUID_FAIL' => '/FROM `inventory`[\s\S]*`iHostID`/', 'BOOT_UUID_FAIL_NTH' => '1']
);
$t->check(
    'a failed inventory read does not unregister a host [' . substr($r['log'], -300) . ']',
    false !== strpos($r['log'], 'zz_failed_read') && false === strpos($r['log'], 'booting as an unregistered machine')
);


// 5. The review findings of #4644.
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
// A computer that can be another one fills no identity field of the owner.
foreach ([
    'no stored board serial' => ['sysuuid' => OWN, 'sysserial' => 'SER-1'],
    'no stored serial' => ['sysuuid' => OWN],
] as $label => $row) {
    $reset($row);
    $queue();
    $r = $posted(['sysuuid' => ZERO, 'sysserial' => OEM, 'mbserial' => 'MB-9', 'caseasset' => 'TAG-9', 'memserials' => 'NEWRAM02']);
    $t->check(
        "register, $label: nothing of another computer lands in an empty field [" . json_encode($stored()) . ' ' . $r['body'] . ']',
        $row + $empty == $stored()
    );
}
// A failed firmware lookup makes no second host.
$second = static function () use ($pdo): void {
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (2, 'zz-second', '2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '" . OTHER . "')");
};
$maxHost = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
};
$register = static function (array $env = []) use ($send, $laptop): array {
    return $send('service/auto.register.php', array_map('base64_encode', ['mac' => ADAPTER] + $laptop), $env);
};
// Each read of the request fails once. Some answer an error, and some answer
// nothing, which looks like "no host".
$seconds = [];
for ($n = 1; $n < 80; $n++) {
    $reset($owner);
    $second();
    $r = $register(['BOOT_UUID_FAIL' => '/^\s*SELECT/i', 'BOOT_UUID_FAIL_NTH' => (string)$n]);
    if (false === strpos($r['log'], 'zz_failed_read')) {
        break;
    }
    if (2 !== $maxHost()) {
        $seconds[] = $n;
    }
}
$t->check('register: no failed read makes a second host, ' . ($n - 1) . ' reads, got ' . json_encode($seconds), [] === $seconds && $n > 3 && $n < 80);

// A pending host with the same UUID (an agent over Wi-Fi) makes no tie.
$pending = static function (string $serial = '') use ($pdo): void {
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate, hostPending) VALUES (3, 'zz-pending', '2026-01-01 00:00:00', 1)");
    $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (3, '" . OTHER . "', '$serial')");
};
$exists = static function (array $hw, string $mac = ADAPTER) use ($send): string {
    return trim($send('service/man.hostexists.php', array_map('base64_encode', ['mac' => $mac] + $hw))['body']);
};
// A pending row ties with an approved host, or outscores it, and then the
// firmware names no host. In register mode, the host that register mode made
// for this hardware is the one exception.
const PENDING_MAC = '02:45:85:00:00:33';
$madeFor = '02:' . implode(':', str_split(substr(md5(OTHER), 0, 10), 2));
$approvedSecond = static function (string $mac) use ($pdo, $second): void {
    $second();
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (2, '$mac', '1', '0')");
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID) VALUES (82, 'zz-second', 2, 1, 10)");
};
$menu = static function (string $mac, array $hw) use ($send): array {
    return $send('service/ipxe/boot.php', ['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => $mac] + $hw);
};
foreach (['register', 'enforce', 'log'] as $mode) {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    $reset($owner);
    $approvedSecond('02:45:85:00:00:22');
    $pending();
    $body = $exists($laptop, UNKNOWN_MAC);
    $t->check("$mode: a pending row ties with an approved host, so no host [$body]", '#!ok' === $body);
    $reset($owner);
    $approvedSecond('02:45:85:00:00:22');
    $pending('SER-7');
    $body = $exists(['sysuuid' => OTHER, 'sysserial' => 'SER-7'], UNKNOWN_MAC);
    $t->check("$mode: a pending row outscores an approved one, so no host [$body]", '#!ok' === $body);
    $reset($owner);
    $approvedSecond($madeFor);
    $pending();
    $r = $menu(ADAPTER, $laptop);
    $t->check(
        "$mode: the host made for this hardware " . ('register' === $mode ? 'is found' : 'is not found') . ' beside a pending row',
        ('register' === $mode) === (false !== strpos($r['body'], $madeFor))
    );
    // A copied UUID: the pending computer boots on its own MAC.
    foreach (['no serial' => ['', $laptop], 'another serial' => ['SER-7', ['sysuuid' => OTHER, 'sysserial' => 'SER-7']]] as $label => list($serial, $hw)) {
        $reset($owner);
        $approvedSecond($madeFor);
        $pending($serial);
        $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (3, '" . PENDING_MAC . "', '1', '0')");
        $r = $menu(PENDING_MAC, $hw);
        $t->check(
            "$mode, $label: the pending computer on its own MAC does not get the task of the other [" . substr($r['log'], -200) . ']',
            0 === strpos($r['body'], '#!ipxe') && false === strpos($r['body'], $madeFor) && false === strpos($r['body'], 'zz-second')
        );
        $body = $exists($hw, PENDING_MAC);
        $t->check(
            "$mode, $label: nor its record or a MAC on it [$body]",
            false === strpos($body, 'zz-second')
            && 1 === (int)$pdo->query('SELECT COUNT(*) FROM hostMAC WHERE hmHostID = 2')->fetchColumn()
        );
    }
}
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
$reset($owner);
$pending();
$register();
$new = $maxHost();
$body = $exists($laptop);
$t->check(
    "register: with a pending host, the laptop registers once and is known at the next boot [$new $body]",
    $new > 3 && false === strpos($body, 'zz-owner') && false !== strpos($body, 'registered')
);

$t->finish();
