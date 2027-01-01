<?php
/**
 * The inventory that FOS posts after a registration goes to the host that the
 * registration made or found, or to no host (#4522).
 *
 * THE BUG THIS GUARDS. In register mode, a new computer that uses only shared
 * adapters registers with a generated MAC. FOS then posts the inventory with
 * the MACs of its adapters. They belong to other hosts and tie, so
 * service/inventory.php answered "Invalid Host" and stored nothing.
 *
 * Each case is a real post to service/auto.register.php or
 * service/inventory.php, in a php-cgi child on a scratch database. The body is
 * the one that FOS builds in fog.auto.reg and fog.inventory: each value is
 * `echo ... | base64`, with its line ends, and the body is not URL encoded.
 *
 * THE RISK. The post has no login. So each refusal is a case too: outside the
 * registration window, a wrong token, a temporary maintenance host, a serial
 * that contradicts the host, and each database read that can fail.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/register-inventory-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('REG_INV_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('register-inventory-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    // As LoadGlobals does it.
    \FOG\Base\SmbiosIdentity::ignoreFrom(static function () {
        return (string)\FOG\Base\FOGBase::getSetting('FOG_HOST_IDENTIFY_SMBIOS_IGNORE');
    });
    if ('' !== (string)getenv('REG_INV_FAIL')) {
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
                if (preg_match((string)getenv('REG_INV_FAIL'), (string)$statement) && ++$this->_seen === (int)getenv('REG_INV_FAIL_NTH')) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP register inventory: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the inventory after a registration did not run');
    echo "SKIP register inventory: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$setting = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
$setting->execute(['FOG_REGISTRATION_ENABLED', '1']);
$setting->execute(['FOG_QUICKREG_MAX_PENDING_MACS', '4']);
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (1, 'Deploy', 'x', 'fog', 'type=down')");

// NIC and DOCK are shared adapters: additional MACs of the hosts 1 and 2.
// OTHER is the primary MAC of host 3. No host has FREE.
const NIC = '02:45:22:00:00:01';
const DOCK = '02:45:22:00:00:02';
const OTHER = '02:45:22:00:00:03';
const FREE = '02:45:22:00:00:0a';
const REPORT_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
$nic = ['45220000-0000-4000-8000-0000000000a1', 'NIC-SERIAL-1'];
$other = ['45220000-0000-4000-8000-0000000000c3', 'OTHER-SERIAL-3'];
$new = ['45220000-0000-4000-8000-0000000000f9', 'NEW-SERIAL-9'];
$copied = [$other[0], 'COPY-SERIAL-7'];

// $fresh: the hosts that were created a moment ago. The others are old.
$reset = static function (string $mode, array $fresh = [], int $primary = 0) use ($pdo, $setting, $nic, $other): void {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    foreach (['auditLog', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $host = $pdo->prepare('INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (?, ?, ?)');
    foreach ([1 => 'zz-nic', 2 => 'zz-dock', 3 => 'zz-other'] as $id => $name) {
        $host->execute([$id, $name, gmdate('Y-m-d H:i:s', time() - (in_array($id, $fresh, true) ? 5 : 86400))]);
    }
    $mac = $pdo->prepare('INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (?, ?, ?, 0)');
    $mac->execute([1, NIC, $primary]);
    $mac->execute([2, DOCK, $primary]);
    $mac->execute([3, OTHER, 1]);
    if (!$primary) {
        $mac->execute([1, '02:45:22:00:01:01', 1]);
        $mac->execute([2, '02:45:22:00:01:02', 1]);
    }
    $row = $pdo->prepare('INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (?, ?, ?)');
    $row->execute([1, $nic[0], $nic[1]]);
    $row->execute([2, '', 'DOCK-SERIAL-2']);
    $row->execute([3, $other[0], $other[1]]);
};
// What a post can write: the inventory, and the audit row of the post.
$dump = static function () use ($pdo): string {
    $out = [];
    foreach (['SELECT * FROM inventory ORDER BY iID', "SELECT alSubjectID FROM auditLog WHERE alType = 'host.inventory'", 'SELECT * FROM hosts ORDER BY hostID', 'SELECT * FROM hostMAC ORDER BY hmID'] as $sql) {
        $out[] = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
    }
    return (string)json_encode($out);
};
// The hosts whose inventory holds the product that only fog.inventory posts.
$stored = static function () use ($pdo): array {
    return array_map('intval', $pdo->query("SELECT iHostID FROM inventory WHERE iSysproduct = 'FOS-POSTED' ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN));
};
$send = static function (string $file, string $body, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'REG_INV_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), $body);
};
$show = static function (array $r): string {
    return ' [' . $r['status'] . ' ' . substr($r['body'], 0, 300) . ' | ' . substr($r['log'], -500) . ']';
};
// $(echo "$1" | base64): the line end of echo, and a line break after each 76
// characters. The shell drops the last line end only.
$b64 = static function (string $value): string {
    return rtrim(chunk_split(base64_encode($value . "\n"), 76, "\n"), "\n");
};
// getMemSerials64() has no line end and no line break.
$memory = base64_encode("MEM-A-1\nMEM-B-2");
$join = static function (array $fields): string {
    $body = [];
    foreach ($fields as $name => $value) {
        $body[] = "$name=$value";
    }
    return implode('&', $body);
};
// fog.auto.reg: the serials are in lower case.
$register = static function (array $macs, array $hw) use ($send, $join, $b64, $memory): array {
    return $send('service/auto.register.php', $join([
        'sysserial' => $b64(strtolower($hw[1])), 'sysuuid' => $b64($hw[0]), 'mbserial' => $b64('none'),
        'caseasset' => $b64('no asset tag'), 'memserials' => $memory, 'mac' => $b64(implode('|', $macs)),
        'regsb' => '0', 'regsbnonce' => '1', 'productKey' => '', 'regprofile' => '',
    ]));
};
// fog.inventory: $mac is still the value that fog.auto.reg put in base64.
$inventory = static function (array $macs, array $hw, string $token = '', array $env = [], bool $withMemory = true) use ($send, $join, $b64, $memory): array {
    $fields = ['mac' => $b64(implode('|', $macs))];
    foreach (
        [
            'sysman' => 'ACME', 'sysproduct' => 'FOS-POSTED', 'sysversion' => '1.0', 'sysserial' => $hw[1], 'sysuuid' => $hw[0],
            'systype' => 'Type: Notebook', 'biosversion' => '1.2', 'biosvendor' => 'ACME', 'biosdate' => '01/01/2026',
            'mbman' => 'ACME', 'mbproductname' => 'BOARD', 'mbversion' => 'A00', 'mbserial' => 'None', 'mbasset' => 'None',
            'cpuman' => 'Intel', 'cpuversion' => 'Core', 'cpucurrent' => 'Current Speed: 2400 MHz', 'cpumax' => 'Max Speed: 4000 MHz',
            'mem' => 'MemTotal: 16000000 kB', 'hdinfo' => 'Model=DISK, FwRev=1, SerialNo=D1',
            'caseman' => 'ACME', 'casever' => 'None', 'caseserial' => 'None', 'caseasset' => 'No Asset Tag',
        ] as $name => $value
    ) {
        $fields[$name] = $b64($value);
    }
    $fields += ($withMemory ? ['memserials' => $memory] : []) + ['gpuvendors' => $b64('Intel'), 'gpuproducts' => $b64('UHD'), 'sbstate' => 'user'];
    if ('' !== $token) {
        $fields['fogreporttoken'] = $token;
    }
    return $send('service/inventory.php', $join($fields), $env);
};
$isStored = static function (string $label, array $r, int $id) use ($t, $show, $stored, $pdo): void {
    $t->check("$label: stored on host $id only, got " . json_encode($stored()) . $show($r), 'Done' === trim($r['body']) && [$id] === $stored());
    $t->check("$label: host $id has one inventory row, and the audit row names it", 1 === (int)$pdo->query("SELECT COUNT(*) FROM inventory WHERE iHostID = $id")->fetchColumn()
        && [(string)$id] === array_map('strval', $pdo->query("SELECT alSubjectID FROM auditLog WHERE alType = 'host.inventory'")->fetchAll(\PDO::FETCH_COLUMN)));
};
$isRefused = static function (string $label, array $r, string $before) use ($t, $show, $dump): void {
    $t->check("$label: refused, and nothing is written" . $show($r), 'Done' !== trim($r['body']) && $before === $dump());
};
$task = static function (int $id, string $token = '', int $ago = 0) use ($pdo): void {
    $pdo->prepare('INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskCreateTime, taskReportTokenHash) VALUES (?, ?, 1, 1, ?, ?)')
        ->execute(['zz-task', $id, gmdate('Y-m-d H:i:s', time() - $ago), '' === $token ? '' : hash('sha256', $token)]);
};

// 1. The issue: the registration, then the inventory of the same computer.
$many = [NIC, DOCK];
for ($i = 3; $i < 6; $i++) {
    $many[] = sprintf('02:45:22:00:00:1%d', $i);
}
foreach (['two shared adapters' => [NIC, DOCK], 'five shared adapters, a MAC list of two base64 lines' => $many] as $what => $macs) {
    $reset('register');
    foreach (array_slice($macs, 2) as $mac) {
        $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '$mac', 0, 0)");
    }
    $r = $register($macs, $new);
    $id = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
    $own = $pdo->query("SELECT hmMAC FROM hostMAC WHERE hmHostID = $id")->fetchAll(\PDO::FETCH_COLUMN);
    $t->check("register, $what: a new host with a generated MAC" . $show($r), $id > 3 && 1 === count($own) && [] === array_intersect($own, $macs));
    $isStored("register, $what, the inventory after the registration", $inventory($macs, $new), $id);
}

// 2. Every check runs on the host that is found, not on a tied host.
$found = static function (string $created) use ($pdo, $reset, $new): void {
    // Host 4 is what the registration makes. The tied hosts are fresh, so a
    // check that looks at one of them passes.
    $reset('register', [1, 2]);
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostCreateDate) VALUES (4, 'zz-new', '$created')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (4, '02:99:99:99:99:99', 1, 0)");
    $pdo->prepare('INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (4, ?, ?)')->execute($new);
};
$now = static function (int $ago = 5): string {
    return gmdate('Y-m-d H:i:s', time() - $ago);
};
$found($now(600));
$before = $dump();
$isRefused('register, the new host is older than the window, no token', $inventory([NIC, DOCK], $new), $before);
$isRefused('register, the new host is older than the window, a token but no task', $inventory([NIC, DOCK], $new, REPORT_TOKEN), $before);
$task(1, REPORT_TOKEN);
$isRefused('register, the token of a tied host', $inventory([NIC, DOCK], $new, REPORT_TOKEN), $before);
$task(4, strrev(REPORT_TOKEN));
$isRefused('register, the new host has a task with another token', $inventory([NIC, DOCK], $new, REPORT_TOKEN), $before);
$isStored('register, the token of the task of the new host', $inventory([NIC, DOCK], $new, strrev(REPORT_TOKEN)), 4);
$found($now());
$task(4, '', 60);
$isRefused('register, a task older than the new host, no token', $inventory([NIC, DOCK], $new), $dump());
$found($now());
$task(4, '', 1);
$isStored('register, a deploy task from the registration, no token', $inventory([NIC, DOCK], $new), 4);
$found($now());
$isRefused('register, a wrong token inside the window', $inventory([NIC, DOCK], $new, REPORT_TOKEN), $dump());
foreach (['hostMaintenanceOnly' => 'a temporary maintenance host', 'hostPending' => 'a pending host'] as $column => $what) {
    $found($now());
    $pdo->exec("UPDATE hosts SET $column = 1 WHERE hostID = 4");
    $isRefused("register, the hardware names $what", $inventory([NIC, DOCK], $new), $dump());
}
$found($now());
$pdo->exec("UPDATE inventory SET iSystemUUID = '{$new[0]}', iSysserial = '{$new[1]}' WHERE iHostID = 3");
$isRefused('register, the hardware names two hosts', $inventory([NIC, DOCK], $new), $dump());

// 3. A tie in each mode: the host that boot and registration name, else none.
// Each case: the ID of the host that is named (0: none), and whether the
// registration makes a new host from a tie of additional MACs.
$ties = [
    'log' => ['a tied host' => [1, false], 'a host outside the tie' => [0, false], 'no host' => [0, false], 'a host with another serial' => [0, false]],
    'enforce' => ['a tied host' => [1, false], 'a host outside the tie' => [3, false], 'no host' => [0, false], 'a host with another serial' => [0, false]],
    'register' => ['a tied host' => [1, false], 'a host outside the tie' => [3, false], 'no host' => [0, true], 'a host with another serial' => [0, false]],
    'off' => ['a tied host' => [0, false], 'a host outside the tie' => [0, false], 'no host' => [0, false], 'a host with another serial' => [0, false]],
];
$hardware = ['a tied host' => $nic, 'a host outside the tie' => $other, 'no host' => $new, 'a host with another serial' => $copied];
foreach ([0 => 'additional MACs', 1 => 'primary MACs'] as $primary => $kind) {
    foreach ($ties as $mode => $cases) {
        foreach ($cases as $match => [$id, $isNew]) {
            $label = "a tie of $kind, $mode, the hardware names $match";
            $reset($mode, [1, 2, 3], $primary);
            $r = $register([NIC, DOCK], $hardware[$match]);
            $known = 0 === strpos($r['body'], 'This machine already registered as ' . ([1 => 'zz-nic', 3 => 'zz-other'][$id] ?? 'zz-'));
            $made = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
            // Register mode makes a new host when the hardware names no host
            // and every serial differs. A tie of primary MACs never does.
            $isNew = $isNew && !$primary;
            $t->check("$label: a new host is made only when expected" . $show($r), $isNew === ($made > 3));
            $id = $isNew ? $made : $id;
            $t->check("$label: the registration names the same host" . $show($r), $isNew || $known === ($id > 0));
            $before = $dump();
            $r = $inventory([NIC, DOCK], $hardware[$match]);
            if ($id < 1) {
                $isRefused($label, $r, $before);
                $t->check("$label: the answer of before" . $show($r), 0 === strpos($r['body'], $primary ? 'FOG cannot tell which host this computer is.' : 'Invalid Host'));
                continue;
            }
            $isStored($label, $r, $id);
            if ($id < 4) {
                $reset($mode, [], $primary);
                $isRefused("$label, an old host and no token", $inventory([NIC, DOCK], $hardware[$match]), $dump());
            }
        }
    }
}

// 4. No host has the MAC. Registration uses the hardware in enforce and
//    register mode only, so the inventory does too.
foreach (['log' => 0, 'enforce' => 3, 'register' => 3, 'off' => 0] as $mode => $id) {
    $label = "a MAC of no host, $mode";
    $reset($mode, [1, 2, 3]);
    $r = $inventory([FREE], $other);
    if ($id) {
        $isStored("$label, the hardware names a host", $r, $id);
        $t->check("$label: one line in the log names the host" . $show($r), 1 === preg_match_all('/FOG host identity \(inventory, .*zz-other/', $r['log']));
    } else {
        $isRefused("$label, the hardware names a host", $r, $dump());
        $t->check("$label: the answer of before" . $show($r), 'Invalid Host' === trim($r['body']));
    }
    $reset($mode);
    $isRefused("$label, an old host and no token", $inventory([FREE], $other), $dump());
    $reset($mode, [1, 2, 3]);
    $isRefused("$label, the hardware names no host", $inventory([FREE], $new), $dump());
    $isRefused("$label, the serial contradicts the host of the UUID", $inventory([FREE], $copied), $dump());
    $isRefused("$label, no valid MAC in the post", $inventory(['zz'], $other), $dump());
    $isRefused("$label, no MAC in the post", $inventory([''], $other), $dump());
    $pdo->exec("INSERT INTO hosts (hostID, hostName, hostPending) VALUES (5, 'zz-pending', 1)");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (5, '" . FREE . "', 1, 0)");
    $isRefused("$label but a pending one", $inventory([FREE], $other), $dump());
}

// 5. A MAC that names one host decides as before.
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    $reset($mode, [3]);
    $isStored("$mode, the MAC of one host", $inventory([OTHER], $other), 3);
}

// 6. A failed read never picks a host. Each read fails in turn. The post is
//    then refused, or is stored on the host that it belongs to.
$fail = static function (int $n, string $pattern = '/^\s*SELECT/i'): array {
    return ['REG_INV_FAIL' => $pattern, 'REG_INV_FAIL_NTH' => (string)$n];
};
foreach (['a tie' => [NIC, DOCK], 'a MAC of no host' => [FREE]] as $what => $macs) {
    $refused = 0;
    for ($n = 1; $n < 80; $n++) {
        $found($now());
        $before = $dump();
        $r = $inventory($macs, $new, '', $fail($n));
        if (false === strpos($r['log'], 'zz_failed_read')) {
            break;
        }
        $done = 'Done' === trim($r['body']);
        $refused += $done ? 0 : 1;
        $t->check("$what, failed read $n: the right host or no host, got " . json_encode($stored()) . $show($r), $done ? [4] === $stored() : [] === array_diff($stored(), [4]));
    }
    $t->check("$what: reads failed and were refused, $refused of " . ($n - 1), $refused > 3 && $n < 80);
    // The two reads that look like "allowed" when they fail.
    $found($now());
    $task(4, '', 60);
    $r = $inventory($macs, $new, '', $fail(1, '/^SELECT `taskID` FROM `tasks`/'));
    $isRefused("$what, the read of the tasks fails", $r, $dump());
    $t->check("$what, the read of the tasks: it did fail" . $show($r), false !== strpos($r['log'], 'zz_failed_read'));
    $found($now());
    $pdo->exec('UPDATE hosts SET hostMaintenanceOnly = 1 WHERE hostID = 4');
    $r = $inventory($macs, $new, '', $fail(1, '/^SELECT hostMaintenanceOnly/'));
    $isRefused("$what, the read of the maintenance flag fails", $r, $dump());
    $t->check("$what, the read of the maintenance flag: it did fail" . $show($r), false !== strpos($r['log'], 'zz_failed_read'));
}

// 7. One shared adapter, register mode: NIC is the primary MAC of host 1, and
//    the serial contradicts host 1. The hardware decides, and every check runs
//    on the host of the hardware.
$reset('register', [], 1);
$r = $register([NIC], $new);
$id = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
$t->check('one shared adapter of an old host: a new host' . $show($r), $id > 3);
$isStored('one shared adapter of an old host, the inventory after the registration', $inventory([NIC], $new), $id);
$t->check('one shared adapter: one line in the log names both hosts' . $show($r = $inventory([NIC], $new)), 1 === preg_match_all('/FOG host identity \(inventory, register\).*zz-nic.*SMBIOS decides/', $r['log']));
$reset('register', [1], 1);
$isRefused('one shared adapter of a fresh host, the hardware names an old host, no token', $inventory([NIC], $other), $dump());
$reset('register', [3], 1);
$isStored('one shared adapter of an old host, the hardware names a fresh host, no token', $inventory([NIC], $other), 3);
$reset('register', [1, 3], 1);
$task(1, '', 60);
$isStored('one shared adapter, an old task of the owner does not count', $inventory([NIC], $other), 3);
$reset('register', [1, 3], 1);
$task(3, '', 60);
$isRefused('one shared adapter, a task older than the host of the hardware', $inventory([NIC], $other), $dump());
$reset('register', [1, 2, 3], 1);
$isRefused('one shared adapter, the hardware names no host', $inventory([NIC], $new), $dump());
$isRefused('one shared adapter, the serial contradicts the host of the UUID', $inventory([NIC], $copied), $dump());
foreach (['hostMaintenanceOnly', 'hostPending'] as $column) {
    $reset('register', [1, 2, 3], 1);
    $pdo->exec("UPDATE hosts SET $column = 1 WHERE hostID = 3");
    $isRefused("one shared adapter, $column on the host of the hardware", $inventory([NIC], $other), $dump());
}
$reset('register', [], 1);
$task(1, REPORT_TOKEN);
$isRefused('one shared adapter, the token of its owner', $inventory([NIC], $other, REPORT_TOKEN), $dump());
$task(3, strrev(REPORT_TOKEN));
$isRefused('one shared adapter, the token of its owner, and both hosts have a task', $inventory([NIC], $other, REPORT_TOKEN), $dump());
$isStored('one shared adapter, the token of the host of the hardware', $inventory([NIC], $other, strrev(REPORT_TOKEN)), 3);
// The window of a replaced host is the one of the host of the hardware.
$replaced = $pdo->prepare('UPDATE hosts SET hostReplacedTime = ? WHERE hostID = ?');
$reset('register', [], 1);
$replaced->execute([$now(), 1]);
$isRefused('one shared adapter, its owner was just replaced, the hardware names an old host', $inventory([NIC], $other), $dump());
$reset('register', [], 1);
$replaced->execute([$now(), 3]);
$isStored('one shared adapter, the host of the hardware was just replaced', $inventory([NIC], $other), 3);
// The MAC decides the host, and a post with no token must be from its computer
// (#4585).
foreach (['off', 'log', 'enforce'] as $mode) {
    $reset($mode, [1], 1);
    $r = $inventory([NIC], $other);
    $isRefused("$mode, one shared adapter of a fresh host: another computer, no token", $r, $dump());
    $t->check("$mode, one shared adapter: one line in the log names the host" . $show($r), 1 === preg_match_all('/FOG host identity \(inventory, .*zz-nic.*nothing stored/', $r['log']));
    $reset($mode, [1], 1);
    $isStored("$mode, one shared adapter of a fresh host: its own computer, no token", $inventory([NIC], $nic), 1);
    $reset($mode, [], 1);
    $task(1, REPORT_TOKEN);
    $isStored("$mode, one shared adapter: with the token of the task, the MAC decides as before", $inventory([NIC], $other, REPORT_TOKEN), 1);
}
// settleMacTie() names a host only when a UUID or a serial agrees and no serial
// differs, so this check never refuses its answer. Here only one of them
// agrees.
foreach (['log', 'enforce', 'register'] as $mode) {
    foreach (['the serial agrees, the UUID differs' => [$new[0], $nic[1]], 'the UUID agrees, no serial' => [$nic[0], 'None']] as $what => $hw) {
        $reset($mode, [1]);
        $isStored("$mode, a tie, $what, no token", $inventory([NIC, DOCK], $hw), 1);
    }
}
// The window of a replaced host (#3049): the replace stored the identity of
// the new computer, or left it empty when the firmware gave none.
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    foreach (['the new computer' => [$other, true], 'an empty identity' => [['', ''], true], 'the old computer' => [$nic, false]] as $what => [$row, $ok]) {
        $reset($mode);
        $replaced->execute([$now(), 3]);
        $pdo->prepare('UPDATE inventory SET iSystemUUID = ?, iSysserial = ? WHERE iHostID = 3')->execute($row);
        $r = $inventory([OTHER], $other);
        $ok ? $isStored("$mode, a replaced host with $what", $r, 3)
            : $isRefused("$mode, a replaced host with the identity of another computer", $r, $dump());
    }
}

// 8. A failed read refuses also when a MAC finds the host.
foreach (['the MAC of one host' => OTHER, 'one shared adapter' => NIC] as $what => $mac) {
    $refused = 0;
    for ($n = 1; $n < 80; $n++) {
        $reset('register', [3], 1);
        $r = $inventory([$mac], $other, '', $fail($n));
        if (false === strpos($r['log'], 'zz_failed_read')) {
            break;
        }
        $done = 'Done' === trim($r['body']);
        $refused += $done ? 0 : 1;
        $t->check("$what, failed read $n: the right host or no host, got " . json_encode($stored()) . $show($r), $done ? [3] === $stored() : [] === array_diff($stored(), [3]));
    }
    $t->check("$what: reads failed and were refused, $refused of " . ($n - 1), $refused > 3 && $n < 80);
    foreach (['register', 'off'] as $mode) {
        if ('off' === $mode && NIC === $mac) {
            continue;
        }
        $reset($mode, [3], 1);
        $task(3, '', 60);
        $r = $inventory([$mac], $other, '', $fail(1, '/^SELECT `taskID` FROM `tasks`/'));
        $isRefused("$what, $mode, the read of the tasks fails", $r, $dump());
        $t->check("$what, $mode, the read of the tasks: it did fail" . $show($r), false !== strpos($r['log'], 'zz_failed_read'));
    }
}
// The placeholder list of the site is a read too. Without it, two computers
// with the same placeholder serial look like one.
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS_IGNORE', 'SITE-PLACEHOLDER']);
foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    foreach ([
        'is read' => [[], true],
        'cannot be read' => [$fail(1, '/settingValue/'), true],
        'cannot be read, no memory serials' => [$fail(1, '/settingValue/'), false],
    ] as $what => [$env, $withMemory]) {
        $reset($mode, [1], 1);
        $pdo->exec("UPDATE inventory SET iSysserial = 'SITE-PLACEHOLDER' WHERE iHostID = 1");
        $seen = 0;
        for ($n = 1; $n < ([] === $env ? 2 : 40); $n++) {
            if ([] !== $env) {
                $env['REG_INV_FAIL_NTH'] = (string)$n;
            }
            $r = $inventory([NIC], [$other[0], 'SITE-PLACEHOLDER'], '', $env, $withMemory);
            if ([] !== $env && false === strpos($r['log'], 'zz_failed_read')) {
                break;
            }
            $seen++;
            $isRefused("$mode, the same site placeholder on two computers, the list $what ($n)", $r, $dump());
        }
        $t->check("$mode, the list $what: checked", $seen > 0);
    }
}
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS_IGNORE', '']);

// 9. Whose task and token it is, through the real boot, key and hostinfo
//    requests. Boot takes the task of the host of the hardware, and puts the
//    MAC of that host on the kernel line. FOS then asks for the key and the
//    token with the MACs of its adapters, so it gets those of their owner.
foreach (['FOG_WEB_HOST' => '192.0.2.1', 'FOG_TFTP_HOST' => '192.0.2.1', 'FOG_TFTP_PXE_KERNEL' => 'bzImage', 'FOG_PXE_BOOT_IMAGE' => 'init.xz', 'FOG_KERNEL_LOGLEVEL' => '4'] as $key => $value) {
    $setting->execute([$key, $value]);
}
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass) VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '/images', '/images', 10, 'x', 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (10, 'Hardware Inventory', 'x', 'fog', 'mode=inventory')");
$hostinfo = static function (array $macs) use ($send, $b64): array {
    $key = trim($send('status/hostgetkey.php', 'mac=' . $b64(implode('|', $macs)))['body']);
    $r = $send('service/hostinfo.php', 'sysuuid=x&mac=' . implode('|', $macs) . "&hosttoken=$key&taskinfo=1&content=1&report=1");
    preg_match("/export fogreporttoken='([0-9a-f]{64})'/", $r['body'], $m);
    return [$m[1] ?? '', $r];
};
$reset('register', [], 1);
$pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID) VALUES (81, 'zz-task', 1, 1, 10), (83, 'zz-task', 3, 1, 10)");
$r = $send('service/ipxe/boot.php', $join(['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => NIC, 'sysuuid' => $other[0], 'sysserial' => $other[1]]));
$t->check('boot, one shared adapter: the kernel line has the MAC of the host of the hardware' . $show($r), false !== strpos($r['body'], 'mac=' . OTHER) && false === strpos($r['body'], 'mac=' . NIC));
$hash = static function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT taskReportTokenHash FROM tasks WHERE taskID = $id")->fetchColumn();
};
list($token, $r) = $hostinfo([NIC]);
$t->check('hostinfo by the adapter: the token is the one of its owner' . $show($r), '' !== $token && hash('sha256', $token) === $hash(81) && '' === $hash(83)
    && false !== strpos($r['body'], "export mac='" . NIC . "'"));
$isRefused('the inventory with that token', $inventory([NIC], $other, $token), $dump());
list($token, $r) = $hostinfo([OTHER]);
$t->check('hostinfo by the MAC of the kernel line: the token of the host of the hardware' . $show($r), '' !== $token && hash('sha256', $token) === $hash(83));
$isStored('the inventory with that token, by the adapter', $inventory([NIC], $other, $token), 3);

$t->finish();
