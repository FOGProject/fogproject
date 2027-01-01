<?php
/**
 * MAC addresses that tie between hosts, through the real entry points (#4506).
 *
 * THE BUG THIS GUARDS. The network card of a laptop is the primary MAC of one
 * host, and the network card of its dock is the primary MAC of another. Each
 * host then has one of the two MACs, so the MACs name no host. The boot menu
 * and the registration stopped there and never asked the hardware identity.
 * The agent enrollment took the tie for an unknown computer.
 *
 * Each case is one request in a php-cgi child on a real scratch database:
 *   - service/ipxe/boot.php;
 *   - service/auto.register.php and service/man.hostexists.php;
 *   - Enrollment::handle(), as an agent with and without the directory feature.
 * Each runs twice: the two hosts have the MACs as primary MACs, and as
 * additional MACs. The FOG Client and the host import, which do not settle a
 * tie, run once for the additional MACs: their answers must not change.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/mac-tie-identity-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/web-page-form-cgi.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('MAC_TIE_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('mac-tie-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    if ('' !== (string)getenv('MAC_TIE_FAIL')) {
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
                if (preg_match((string)getenv('MAC_TIE_FAIL'), (string)$statement) && ++$this->_seen === (int)getenv('MAC_TIE_FAIL_NTH')) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    if ('enroll' === $file) {
        FogTestHarness::markVerdict();
        try {
            echo json_encode(\FOG\Agent\Enrollment::handle(json_decode((string)getenv('MAC_TIE_BODY'), true), '192.0.2.10'));
        } catch (\RuntimeException $e) {
            echo $e->getCode() . ' ' . $e->getMessage();
        }
        FogTestHarness::verdict(0);
    }
    if ('peer' === $file) {
        // Whether a paired server may approve the one stored request.
        FogTestHarness::markVerdict();
        $id = \FOG\Router\Route::getIds('agentenrollment', [], 'id');
        $request = new \FOG\Items\AgentEnrollment((int)reset($id));
        $eligible = new \ReflectionMethod(\FOG\Agent\Enrollment::class, '_peerEligible');
        $eligible->setAccessible(true);
        echo json_encode($eligible->invoke(null, $request, (string)$request->get('fingerprint')));
        FogTestHarness::verdict(0);
    }
    if ('check' === $file) {
        // The live check of an enrolled agent, and the check at issue time.
        FogTestHarness::markVerdict();
        $answer = \FOG\Agent\MachineIdentity::check(
            new \FOG\Items\Host((int)getenv('MAC_TIE_HOST')),
            json_decode((string)getenv('MAC_TIE_BODY'), true)
        );
        $id = \FOG\Router\Route::getIds('agentenrollment', [], 'id');
        try {
            \FOG\Agent\Enrollment::guardDirectoryIdentity(new \FOG\Items\AgentEnrollment((int)reset($id)));
            $guard = 'may issue';
        } catch (\RuntimeException $e) {
            $guard = $e->getMessage();
        }
        echo $answer['identity']['status'] . ', ' . $guard;
        FogTestHarness::verdict(0);
    }
    if ('import' === $file) {
        FogTestHarness::markVerdict();
        foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
            FogTestHarness::setStatic($class, 'FOGUser', new \FOG\Items\User(12));
        }
        FogTestHarness::setStatic('Authorization', '_permCache', [12 => ['*']]);
        echo json_encode(\FOG\Router\Route::importExportPage('host', 'import')->importText((string)getenv('MAC_TIE_BODY'), false));
        FogTestHarness::verdict(0);
    }
    if ('client' === $file) {
        FogTestHarness::markVerdict();
        $client = (new \ReflectionClass(\FOG\Client\RegisterClient::class))->newInstanceWithoutConstructor();
        echo json_encode($client->json());
        FogTestHarness::verdict(0);
    }
    if ('module' === $file) {
        // The lookup of each FOG Client module request.
        FogTestHarness::markVerdict();
        try {
            \FOG\Base\FOGBase::getHostItem();
        } catch (\Exception $e) {
            echo $e->getMessage();
        }
        FogTestHarness::verdict(0);
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP MAC tie: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the MAC tie cases did not run');
    echo "SKIP MAC tie: no php-cgi binary\n";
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
        'FOG_REGISTRATION_ENABLED' => '1',
        'FOG_AGENT_ENROLL_DEPLOY_WINDOW' => '24',
        'FOG_QUICKREG_MAX_PENDING_MACS' => '4',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (12, 'administrator', 'x')");
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (12, 'admin')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (12, '*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (12, 12)');
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (4, 'Memory Test', 'x', 'fog', 'mode=fixture')");
$pdo->exec("INSERT INTO pxeMenu (pxeName, pxeDesc, pxeParams, pxeRegOnly, pxeArgs, pxeDefault) VALUES ('fog.local', 'Boot from hard disk', '', 2, '', 1)");
$token = 'tok-4506-' . bin2hex(random_bytes(8));

// The laptop has two MACs. NIC is the host zz-nic, DOCK is the host zz-dock.
// zz-other is a third host. zz-dock has no inventory.
const NIC = '02:45:06:00:00:01';
const DOCK = '02:45:06:00:00:02';
const OTHER = '02:45:06:00:00:03';
$hardware = [
    'a tied host' => ['uuid' => '45060000-0000-4000-8000-0000000000a1', 'serial' => 'NIC-SERIAL-1'],
    'a host outside the tie' => ['uuid' => '45060000-0000-4000-8000-0000000000c3', 'serial' => 'OTHER-SERIAL-3'],
    // A copied UUID: the serial says that the computer is not that host.
    'a tied host, with another serial' => ['uuid' => '45060000-0000-4000-8000-0000000000a1', 'serial' => 'COPY-SERIAL-7'],
    'a host outside the tie, with another serial' => ['uuid' => '45060000-0000-4000-8000-0000000000c3', 'serial' => 'COPY-SERIAL-7'],
    'no host' => ['uuid' => '45060000-0000-4000-8000-0000000000f9', 'serial' => 'NEW-SERIAL-9'],
    'nothing: no values sent' => ['uuid' => '', 'serial' => ''],
];
// $primary: whether NIC and DOCK are the primary MACs of their hosts (1) or
// additional MACs, beside another primary MAC (0).
$reset = static function (string $mode, int $primary = 1) use ($pdo, $setting, $hardware, $token): void {
    $setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', $mode]);
    foreach (['agentEnrollment', 'agentEnrollToken', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'zz-nic'), (2, 'zz-dock'), (3, 'zz-other')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . NIC . "', $primary, 0), (2, '" . DOCK . "', $primary, 0), (3, '" . OTHER . "', 1, 0)");
    if (!$primary) {
        $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '02:45:06:00:01:01', 1, 0), (2, '02:45:06:00:01:02', 1, 0)");
    }
    $row = $pdo->prepare('INSERT INTO inventory (iHostID, iSystemUUID, iSysserial) VALUES (?, ?, ?)');
    $row->execute([1, $hardware['a tied host']['uuid'], $hardware['a tied host']['serial']]);
    $row->execute([3, $hardware['a host outside the tie']['uuid'], $hardware['a host outside the tie']['serial']]);
    $pdo->prepare('INSERT INTO agentEnrollToken (atName, atHash, atUses) VALUES (?, ?, 5)')->execute(['zz', hash('sha256', $token)]);
};
$dump = static function () use ($pdo): string {
    $out = [];
    foreach (['SELECT hostID, hostName FROM hosts', 'SELECT hmHostID, hmMAC, hmPrimary, hmPending FROM hostMAC'] as $sql) {
        $out[] = $pdo->query($sql . ' ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM);
    }
    return (string)json_encode($out);
};
$send = static function (string $file, array $fields, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'MAC_TIE_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
};
$show = static function (array $r): string {
    return ' [' . $r['status'] . ' ' . substr($r['body'], 0, 500) . ' | ' . substr($r['log'], -500) . ']';
};
$tieLines = static function (array $r): array {
    return array_values(preg_grep('/FOG host identity .* tied between /', explode("\n", $r['log'])) ?: []);
};
$boot = static function (array $macs, array $hw, array $env = []) use ($send): array {
    $fields = ['arch' => 'x86_64', 'platform' => 'efi', 'sysuuid' => $hw['uuid'], 'sysserial' => $hw['serial']];
    foreach ($macs as $i => $mac) {
        $fields["mac$i"] = $mac;
    }
    return $send('service/ipxe/boot.php', $fields, $env);
};
// FOS sends every registration field in base64.
$register = static function (array $macs, array $hw, string $file = 'service/auto.register.php', array $more = [], array $env = []) use ($send): array {
    return $send($file, $more + array_map('base64_encode', [
        'mac' => implode('|', $macs), 'sysuuid' => $hw['uuid'], 'sysserial' => $hw['serial'],
    ]), $env);
};
$sorry = 'FOG cannot tell which host this computer is';
// The host that answers, or '' for a refusal. [mode][what the hardware names].
$answers = [
    'log' => ['a tied host' => 'zz-nic', 'a host outside the tie' => '', 'a tied host, with another serial' => '', 'a host outside the tie, with another serial' => '', 'no host' => '', 'nothing: no values sent' => ''],
    'enforce' => ['a tied host' => 'zz-nic', 'a host outside the tie' => 'zz-other', 'a tied host, with another serial' => '', 'a host outside the tie, with another serial' => '', 'no host' => '', 'nothing: no values sent' => ''],
    'register' => ['a tied host' => 'zz-nic', 'a host outside the tie' => 'zz-other', 'a tied host, with another serial' => '', 'a host outside the tie, with another serial' => '', 'no host' => '', 'nothing: no values sent' => ''],
    'off' => ['a tied host' => '', 'a host outside the tie' => '', 'no host' => ''],
];
foreach ([1, 0] as $primary) {
    foreach ($answers as $mode => $cases) {
        foreach ($cases as $match => $host) {
            $label = ($primary ? '' : 'additional MACs, ') . "$mode, the hardware names $match";
            // 1. The network boot.
            $reset($mode, $primary);
            $before = $dump();
            if ('' === $host) {
                // A refusal must not start the task of one of them.
                $pdo->exec("INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID) VALUES ('zz-task', 1, 1, 4), ('zz-task', 2, 1, 4)");
            }
            $r = $boot([NIC, DOCK], $hardware[$match]);
            $body = trim($r['body']);
            if ('' !== $host) {
                $t->check("boot, $label: it boots as $host" . $show($r), 200 === $r['status']
                    && 0 === strpos($body, '#!ipxe') && false !== strpos($body, "set hostname $host")
                    && false === strpos($body, $sorry));
            } else {
                $t->check("boot, $label: a script says so and then boots the disk" . $show($r), 200 === $r['status']
                    && 0 === strpos($body, '#!ipxe') && false !== strpos($body, "echo $sorry")
                    && 1 === preg_match('/sleep \d+\n.*sanboot[^\n]*$/', $body));
                $t->check("boot, $label: no menu, no task and no host name" . $show($r), 200 === $r['status']
                    && false === strpos($body, 'zz-') && 0 === preg_match('/^(menu|item|kernel|choose|chain|imgfetch|params)\b/m', $body));
            }
            $lines = $tieLines($r);
            $t->check("boot, $label: one log line names the tied hosts" . $show($r), 1 === count($lines)
                && false !== strpos($lines[0], 'zz-nic') && false !== strpos($lines[0], 'zz-dock'));
            $t->check("boot, $label: no host and no MAC changes", $before === $dump());

            // 2. The registration, and the question that FOS asks before it.
            $reset($mode, $primary);
            $want = '' !== $host ? "This machine already registered as $host" : $sorry;
            foreach (['service/auto.register.php', 'service/man.hostexists.php'] as $file) {
                $r = $register([NIC, DOCK], $hardware[$match], $file);
                $t->check("$file, $label: \"$want\"" . $show($r), 0 === strpos($r['body'], $want)
                    && ('' !== $host || false === strpos($r['body'], 'zz-')));
                $t->check("$file, $label: one log line names the tied hosts", 1 === count($tieLines($r)));
            }
            $t->check("registration, $label: no new host, and no MAC moves", $before === $dump());
        }
    }
}
$reset('log');
$r = $register([NIC, DOCK], $hardware['a tied host'], 'service/auto.register.php', ['regcomplete' => 'sb-v1']);
$t->check('registration: a Secure Boot completion on a tie stays refused' . $show($r), 0 === strpos($r['body'], '##refused'));

// 3. The agent. Each client has a key of its own and can poll again.
$client = static function (array $macs, array $hw, string $token = '', array $features = []) use ($send): \Closure {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_csr_export(openssl_csr_new(['commonName' => 'zz'], $key, ['digest_alg' => 'sha256']), $csr);
    $body = (string)json_encode([
        'protocol' => 1, 'csr_pem' => $csr, 'hostname' => 'zz-laptop', 'os' => 'linux', 'token' => $token, 'features' => $features,
        'identity' => ['system_uuid' => $hw['uuid'], 'system_serial' => $hw['serial'], 'macs' => $macs],
    ]);
    return static function (array $env = []) use ($send, $body): array {
        return $send('enroll', [], $env + ['MAC_TIE_BODY' => $body]);
    };
};
$row = static function () use ($pdo): array {
    return $pdo->query('SELECT aeHostID, aeReason, aeState FROM agentEnrollment')->fetchAll(\PDO::FETCH_NUM);
};
$is = static function (array $rows, $hostID, string $reason): bool {
    return 1 === count($rows) && 'pending' === $rows[0][2] && $reason === $rows[0][1]
        && (null === $hostID ? null === $rows[0][0] : $hostID === (int)$rows[0][0]);
};
$uses = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT atUses FROM agentEnrollToken')->fetchColumn();
};
$pending = '[202,{"status":"pending","reason":"%s"';
foreach ([1, 0] as $primary) {
    foreach (array_keys($answers) as $mode) {
        foreach (array_keys($answers[$mode]) as $match) {
            $label = ($primary ? '' : 'additional MACs, ') . "agent, $mode, the hardware names $match";
            $reset($mode, $primary);
            $before = $dump();
            if ('a tied host' === $match && 'off' !== $mode) {
                $poll = $client([NIC, DOCK], $hardware[$match]);
                $r = $poll();
                $t->check("$label: an ordinary request of that host" . $show($r), $is($row(), 1, 'known-host-no-agent'));
                $t->check("$label: one log line names the tied hosts" . $show($r), 1 === count($tieLines($r)));
                $r = $send('peer', []);
                $t->check("$label: a peer may approve it" . $show($r), 'true' === substr($r['body'], 0, 4));
                continue;
            }
            // Every host had a deploy a moment ago, and the token is good.
            $pdo->exec('UPDATE hosts SET hostLastDeploy = NOW()');
            $poll = $client([NIC, DOCK], $hardware[$match], $token);
            foreach (['first request', 'next poll'] as $when) {
                $r = $poll();
                $t->check("$label, $when: a pending conflict" . $show($r), $is($row(), null, 'identity-conflict')
                    && 0 === strpos($r['body'], sprintf($pending, 'identity-conflict')));
            }
            $t->check("$label: the token is not spent, and no host is made", 5 === $uses() && $before === $dump());
            $r = $send('peer', []);
            $t->check("$label: no peer may approve it" . $show($r), 'false' === substr($r['body'], 0, 5));
        }
    }
}

// 4. The administrator corrects the MACs. The next poll binds the request, and
//    it still waits for a click.
$reset('log');
$poll = $client([NIC, DOCK], $hardware['no host'], $token);
$poll();
$pdo->exec("DELETE FROM hostMAC WHERE hmMAC = '" . DOCK . "'");
$pdo->exec("DELETE FROM inventory WHERE iHostID = 1");
$pdo->exec('UPDATE hosts SET hostLastDeploy = NOW()');
$r = $poll();
$t->check('agent: after the MACs are corrected, the request names the host' . $show($r), $is($row(), 1, 'identity-conflict'));
$poll();
$t->check('agent: and only an administrator approves it', $is($row(), 1, 'identity-conflict') && 5 === $uses());

// 5. The shared adapter rule (forum 18319) holds for a tie: the serials prove
//    that both tied hosts are other machines, so the third host is the answer.
foreach (['log', 'register'] as $mode) {
    $reset($mode);
    $pdo->exec("INSERT INTO inventory (iHostID, iSysserial) VALUES (2, 'DOCK-SERIAL-2')");
    $poll = $client([NIC, DOCK], $hardware['a host outside the tie']);
    $r = $poll();
    $t->check("agent, $mode, two shared adapters: the host of the hardware" . $show($r), $is($row(), 3, 'known-host-no-agent'));
}

//    A UUID can be a copied one. For an agent it is no such proof (#4642).
$reset('register');
$pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '45060000-0000-4000-8000-0000000000d2')");
$poll = $client([NIC, DOCK], $hardware['a host outside the tie']);
$r = $poll();
$t->check('agent, register, only a UUID differs from a tied host: no host' . $show($r), $is($row(), 0, 'identity-conflict'));

//    With no match, register mode proves that the computer is new, also when
//    its first MAC belongs to a tied host. Boot and registration agree. The
//    new host gets the free MACs or a generated one, and no MAC moves.
const FREE = '02:45:06:00:00:0a';
$proof = "INSERT INTO inventory (iHostID, iSysserial) VALUES (2, 'DOCK-SERIAL-2')";
$owners = static function () use ($pdo): array {
    return $pdo->query('SELECT hmMAC, hmHostID, hmPrimary, hmPending FROM hostMAC WHERE hmHostID < 4 ORDER BY 1')->fetchAll(\PDO::FETCH_NUM);
};
$made = static function () use ($pdo): array {
    return $pdo->query('SELECT hmMAC FROM hostMAC WHERE hmHostID > 3 ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);
};
foreach (['none' => [NIC, DOCK], 'second' => [NIC, FREE, DOCK], 'first' => [FREE, NIC, DOCK]] as $place => $macs) {
    foreach (
        [
            'register' => ['register', $proof],
            // No serial to compare, and another UUID (#4642).
            'register, only another UUID' => ['register', "INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '45060000-0000-4000-8000-0000000000d2')"],
            'log' => ['log', $proof],
            'enforce' => ['enforce', $proof],
            'enforce, only another UUID' => ['enforce', "INSERT INTO inventory (iHostID, iSystemUUID) VALUES (2, '45060000-0000-4000-8000-0000000000d2')"],
            'off' => ['off', $proof],
            'register, a tied host with no inventory' => ['register', ''],
            'register, a tied host with an empty serial' => ['register', "INSERT INTO inventory (iHostID, iSysserial) VALUES (2, '')"],
            'register, a tied host with a placeholder serial' => ['register', "INSERT INTO inventory (iHostID, iSysserial) VALUES (2, 'To Be Filled By O.E.M.')"],
        ] as $what => list($mode, $sql)
    ) {
        // No host has the first MAC: a new computer in every mode.
        $new = in_array($what, ['register', 'register, only another UUID'], true) || 'first' === $place;
        $label = "$what, a new computer on two shared adapters, free MAC: $place";
        $reset($mode, 0);
        if ('' !== $sql) {
            $pdo->exec($sql);
        }
        $had = $owners();
        $r = $boot($macs, $hardware['no host']);
        $asked = $new ? '#!ok' : $sorry;
        $result = $new ? 'a new host' : 'refused';
        $follow = $new && 'none' === $place;
        $count = $new ? 1 : 0;
        $menu = $new || 'none' !== $place;
        $t->check("boot, $label: " . ($menu ? 'the menu' : 'the message') . $show($r), 200 === $r['status']
            && $menu === (false === strpos($r['body'], $sorry)) && $menu === (false !== strpos($r['body'], ':MENU'))
            && false === strpos($r['body'], 'zz-') && 1 === count($tieLines($r)));
        $r = $register($macs, $hardware['no host'], 'service/man.hostexists.php');
        $t->check("service/man.hostexists.php, $label" . $show($r), 0 === strpos($r['body'], $asked)
            && 3 === (int)$pdo->query('SELECT COUNT(*) FROM hosts')->fetchColumn());
        $r = $register($macs, $hardware['no host']);
        $mine = $made();
        $t->check("service/auto.register.php, $label: $result" . $show($r), $count === count($mine)
            && [] === array_intersect($mine, [NIC, DOCK]) && ('none' === $place || [] === array_diff($mine, [FREE]))
            && (0 === $count) === (0 === strpos($r['body'], $sorry)));
        $t->check("service/auto.register.php, $label: no MAC moves", $had === $owners());
        if ('register' === $what) {
            $t->check("service/auto.register.php, $label: the new host has its hardware identity", [[$hardware['no host']['uuid'], $hardware['no host']['serial']]]
                === $pdo->query('SELECT iSystemUUID, iSysserial FROM inventory WHERE iHostID > 3')->fetchAll(\PDO::FETCH_NUM));
        }
        if ($follow) {
            $id = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
            $name = (string)$pdo->query("SELECT hostName FROM hosts WHERE hostID = $id")->fetchColumn();
            $r = $boot($macs, $hardware['no host']);
            $t->check("boot, $label: the next boot finds the new host" . $show($r), false !== strpos($r['body'], "set hostname $name"));
            $r = $register($macs, $hardware['no host']);
            $t->check("service/auto.register.php, $label: it registers once" . $show($r), 0 === strpos($r['body'], "This machine already registered as $name")
                && $mine === $made());
            // FOS then reports the Secure Boot setup of that host.
            $setting->execute(['FOG_REGISTRATION_SB_SETUP', '1']);
            $nonce = str_repeat('ab', 32);
            $done = ['regcomplete' => 'sb-v1', 'result' => 'none', 'nonce' => $nonce];
            $pdo->exec("UPDATE hosts SET hostSbRegistrationPending = CONCAT(UNIX_TIMESTAMP() + 600, ':', '" . hash('sha256', $nonce) . "') WHERE hostID IN (1, $id)");
            $r = $register($macs, $hardware['no host'], 'service/auto.register.php', $done + ['registeredid' => '1']);
            $t->check("completion, $label: refused for a tied host" . $show($r), 0 === strpos($r['body'], '##refused'));
            $r = $register($macs, $hardware['no host'], 'service/auto.register.php', $done + ['registeredid' => (string)$id]);
            $t->check("completion, $label: accepted for the new host" . $show($r), 0 === strpos($r['body'], '##ok'));
            $setting->execute(['FOG_REGISTRATION_SB_SETUP', '0']);
        }
    }
}

// 6. A failed read is no answer: nothing is stored, and the agent asks again.
//    Route answers the failed list read of the inventory itself, with a 406.
$breaks = [
    'hostMAC' => ['CHANGE hmPrimary gone tinyint(1) NOT NULL DEFAULT 0', 'CHANGE gone hmPrimary tinyint(1) NOT NULL DEFAULT 0'],
    'inventory' => ['CHANGE iSysserial gone varchar(255) NULL', 'CHANGE gone iSysserial varchar(255) NULL'],
];
foreach ($breaks as $table => list($break, $repair)) {
    $reset('log');
    $before = $dump();
    $pdo->exec("ALTER TABLE $table $break");
    $poll = $client([NIC, DOCK], $hardware['a tied host']);
    $r = $poll();
    $pdo->exec("ALTER TABLE $table $repair");
    $t->check("agent: a failed read of $table is refused, with no row" . $show($r), [] === $row() && $before === $dump()
        && 1 === preg_match('/^(409 enrollment_identity_unread|406 .*server\.database)/', $r['body']));
    $r = $poll();
    $t->check("agent: after a failed read of $table, the next request gets the answer" . $show($r), $is($row(), 1, 'known-host-no-agent'));
}

// 7. MACs that name one host decide as before, whatever the hardware says.
foreach (['log' => 'zz-nic', 'enforce' => 'zz-other'] as $mode => $host) {
    $reset($mode);
    $r = $boot([NIC], $hardware['a host outside the tie']);
    $t->check("boot, $mode, the MACs name one host: $host" . $show($r), false !== strpos($r['body'], "set hostname $host") && [] === $tieLines($r));
    $r = $register([NIC], $hardware['a host outside the tie']);
    $t->check("registration, $mode, the MACs name one host: that host" . $show($r), 0 === strpos($r['body'], 'This machine already registered as zz-nic'));
    $poll = $client([NIC], $hardware['a tied host']);
    $r = $poll();
    $t->check("agent, $mode, the MACs name one host: that host" . $show($r), $is($row(), 1, 'known-host-no-agent'));
    $pdo->exec('DELETE FROM agentEnrollment');
    // zz-dock has no stored serial, so nothing proves a shared adapter.
    $poll = $client([DOCK], $hardware['a host outside the tie'], $token);
    $r = $poll();
    $t->check("agent, $mode, the MACs and the hardware name two hosts: a conflict" . $show($r), $is($row(), 3, 'identity-conflict') && 5 === $uses());
    $pdo->exec('DELETE FROM agentEnrollment');
    $poll = $client([NIC], $hardware['no host']);
    $r = $poll();
    $t->check("agent, $mode, one host whose serial differs: a conflict on it" . $show($r), $is($row(), 1, 'identity-conflict'));
}

// 8. Who does not settle a tie: two hosts match by an additional MAC only, and
//    the answer stays the one of an unknown MAC.
$reset('log', 0);
$before = $dump();
$r = $send('module', ['mac' => NIC . '|' . DOCK]);
$t->check('FOG Client, a module request: invalid host' . $show($r), '#!ih' === substr($r['body'], 0, 4));
$new = '02:45:06:00:00:09';
$r = $send('client', ['hostname' => 'zz-nic', 'mac' => NIC . '|' . DOCK . '|' . $new]);
$rows = $pdo->query("SELECT hmHostID, hmPending FROM hostMAC WHERE hmMAC = '$new'")->fetchAll(\PDO::FETCH_NUM);
$t->check('FOG Client, registration: the new MAC waits on the host of that name' . $show($r), 1 === count($rows) && 1 === (int)$rows[0][0] && 1 === (int)$rows[0][1]);
$pdo->exec("DELETE FROM hostMAC WHERE hmMAC = '$new'");
$r = $send('import', [], ['MAC_TIE_BODY' => "primac,name\n$new|" . NIC . '|' . DOCK . ",zz-new\n"]);
$t->check('host import: the row fails, with no new host and no MAC moved' . $show($r), $before === $dump()
    && false !== strpos($r['body'], 'Import Failed'));

// 9. An agent with the directory feature has its own resolver. A tie gets the
//    same answers, at first contact, at the live check and at issue time.
$feature = ['directory-join-target-v1'];
foreach ([1, 0] as $primary) {
    foreach (array_keys($answers) as $mode) {
        foreach (array_keys($answers[$mode]) as $match) {
            $label = ($primary ? '' : 'additional MACs, ') . "directory agent, $mode, the hardware names $match";
            $reset($mode, $primary);
            $before = $dump();
            $settled = 'a tied host' === $match && 'off' !== $mode;
            $poll = $client([NIC, DOCK], $hardware[$match], '', $feature);
            $r = $poll();
            $t->check("$label: " . ($settled ? 'an ordinary request of that host' : 'a conflict with no host') . $show($r),
                $is($row(), $settled ? 1 : null, $settled ? 'known-host-no-agent' : 'identity-conflict') && $before === $dump());
            $r = $send('check', [], ['MAC_TIE_HOST' => '1', 'MAC_TIE_BODY' => (string)json_encode(['features' => $feature, 'identity' => [
                'system_uuid' => $hardware[$match]['uuid'], 'system_serial' => $hardware[$match]['serial'], 'macs' => [NIC, DOCK],
            ]])]);
            $t->check("$label: the live check and the issue check agree" . $show($r),
                0 === strpos($r['body'], $settled ? 'matched, may issue' : 'conflict, enrollment_identity_unresolved'));
        }
    }
}
// Not a tie: a second MAC of one host outvotes the other host. Both kinds of
// agent accept the hardware only when it names the host that the MACs name.
foreach (['agent' => [], 'directory agent' => $feature] as $what => $features) {
    foreach ([1 => 'known-host-no-agent', 2 => 'identity-conflict'] as $winner => $reason) {
        foreach (['log', 'enforce', 'register'] as $mode) {
            $reset($mode);
            $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES ($winner, '02:45:06:00:00:0b', 0, 0)");
            $poll = $client([NIC, DOCK, '02:45:06:00:00:0b'], $hardware['a tied host'], '', $features);
            $r = $poll();
            $rows = $row();
            $t->check("$what, $mode, the MACs name host $winner and the hardware names host 1: $reason" . $show($r),
                1 === count($rows) && $reason === $rows[0][1] && (2 === $winner || 1 === (int)$rows[0][0]));
        }
    }
}
$reset('log');
$r = $send('check', [], ['MAC_TIE_HOST' => '1', 'MAC_TIE_BODY' => (string)json_encode(['features' => $feature, 'identity' => [
    'system_uuid' => $hardware['a tied host']['uuid'], 'system_serial' => $hardware['a tied host']['serial'],
    'macs' => [str_replace(':', '-', NIC), DOCK, DOCK],
]])]);
$t->check('directory agent: a MAC with dashes and a MAC sent twice do not change a tie' . $show($r), 0 === strpos($r['body'], 'matched'));
$reset('off');
$poll = $client([NIC, DOCK], $hardware['a tied host'], '', $feature);
$poll();
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'log']);
$r = $poll();
$t->check('directory agent: a later poll binds a stored conflict, for an administrator to approve' . $show($r), $is($row(), 1, 'identity-conflict'));

// 10. A computer with a MAC of its own, on the adapters of two hosts, where no
//     hardware answer counts. Boot shows the unregistered menu. Registration
//     makes a new host only when that MAC is the first one: else it can be a
//     tied host with a new network card. The agent waits for a person.
$owner = static function () use ($pdo): array {
    return $pdo->query("SELECT hmHostID > 3, hmPrimary, (SELECT COUNT(*) FROM hosts) FROM hostMAC WHERE hmMAC = '" . FREE . "'")->fetchAll(\PDO::FETCH_NUM);
};
foreach ($answers as $mode => $cases) {
    foreach ($cases as $match => $host) {
        $label = "a free MAC, $mode, the hardware names $match";
        $reset($mode, 0);
        $had = $owners();
        $r = $boot([NIC, FREE, DOCK], $hardware[$match]);
        $lines = $tieLines($r);
        $t->check("boot, $label: " . ('' === $host ? 'the menu, with no host' : $host) . $show($r), 200 === $r['status']
            && false === strpos($r['body'], $sorry) && false !== strpos($r['body'], '#!ipxe') && false !== strpos($r['body'], ':MENU')
            && ('' === $host ? false === strpos($r['body'], 'zz-') : false !== strpos($r['body'], "set hostname $host")));
        $t->check("boot, $label: one log line" . $show($r), 1 === count($lines)
            && ('a host outside the tie' !== $match || 'off' === $mode || false !== strpos($lines[0], 'zz-other')));
        foreach (['first' => [FREE, NIC, DOCK], 'second' => [NIC, FREE, DOCK]] as $place => $macs) {
            // The host of the hardware gets the free MAC, as an additional one.
            $attach = '' !== $host && 'log' !== $mode && 'first' === $place;
            $new = '' === $host && 'first' === $place;
            $text = '' !== $host ? "This machine already registered as $host" : $sorry;
            $r = $register($macs, $hardware[$match], 'service/man.hostexists.php');
            $t->check("service/man.hostexists.php, $label, the free MAC is $place" . $show($r), 0 === strpos($r['body'], $new ? '#!ok' : $text));
            $r = $register($macs, $hardware[$match]);
            $t->check("service/auto.register.php, $label, the free MAC is $place: " . ($new ? 'a new host with that MAC only' : $text) . $show($r),
                ($new ? [[1, 1, 4]] : ($attach ? [[0, 0, 3]] : [])) === array_map(static function ($one) {
                    return array_map('intval', $one);
                }, $owner()) && ($new || 0 === strpos($r['body'], $text)));
            $with = $pdo->query("SELECT hostName FROM hosts JOIN hostMAC ON hmHostID = hostID WHERE hostID < 4 AND hmMAC = '" . FREE . "'")->fetchAll(\PDO::FETCH_COLUMN);
            $t->check("service/auto.register.php, $label, the free MAC is $place: " . ($attach ? "$host gets it" : 'no host gets it'), ($attach ? [$host] : []) === $with);
            $pdo->exec("DELETE FROM hostMAC WHERE hmHostID < 4 AND hmMAC = '" . FREE . "'");
            $t->check("service/auto.register.php, $label, the free MAC is $place: no MAC moves", $had === $owners());
            $reset($mode, 0);
        }
        if ('' !== $host) {
            continue;
        }
        $reset($mode, 0);
        $poll = $client([NIC, FREE, DOCK], $hardware[$match], $token);
        $r = $poll();
        $t->check("agent, $label: a conflict with no host" . $show($r), $is($row(), null, 'identity-conflict') && 5 === $uses());
    }
    // Refused: the third MAC is a pending MAC of a host, or the tie is of
    // primary MACs.
    foreach (['a pending MAC' => 0, 'primary MACs and a free MAC' => 1] as $what => $primary) {
        $reset($mode, $primary);
        if (!$primary) {
            $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (3, '" . FREE . "', 0, 1)");
        }
        $before = $dump();
        $r = $boot([NIC, FREE, DOCK], $hardware['no host']);
        $t->check("boot, $mode, $what: the message" . $show($r), false !== strpos($r['body'], "echo $sorry"));
        $r = $register([FREE, NIC, DOCK], $hardware['no host']);
        $t->check("registration, $mode, $what: refused" . $show($r), 0 === strpos($r['body'], $sorry) && $before === $dump());
    }
}

// 11. A failed read at boot and at registration proves nothing: no new host,
//     and the log does not say that the hardware names no host.
foreach (['log', 'enforce', 'register'] as $mode) {
    foreach ($breaks as $table => list($break, $repair)) {
        $label = "$mode, a failed read of $table";
        foreach (['boot' => $boot, 'registration' => $register] as $what => $ask) {
            $reset($mode, 0);
            $pdo->exec("INSERT INTO inventory (iHostID, iSysserial) VALUES (2, 'DOCK-SERIAL-2')");
            $before = $dump();
            $pdo->exec("ALTER TABLE $table $break");
            $r = $ask([FREE, NIC, DOCK], $hardware['no host']);
            $pdo->exec("ALTER TABLE $table $repair");
            $lines = $tieLines($r);
            $t->check("$what, $label: the message, and no new host" . $show($r), false !== strpos($r['body'], $sorry) && $before === $dump());
            $t->check("$what, $label: the log" . $show($r), 1 === count($lines)
                && ('inventory' !== $table || (false !== strpos($lines[0], 'SMBIOS could not be read') && false === strpos($lines[0], 'resolved no host'))));
        }
    }
}

//     The same for the proof of register mode: each read in turn, and the tied
//     hosts have the first MAC. The first two host reads are the tied hosts.
foreach (['the setting' => '/`settingKey` IN \\(\'FOG_HOST_IDENTIFY_SMBIOS/', 'the serials' => '/^\s*SELECT.*FROM\s+`inventory`/s', 'the MACs' => '/^SELECT `hmMAC` FROM `hostMAC` WHERE `hmMAC` IN \\([^)]*\\) ORDER/s', 'a tied host' => '/^\s*SELECT.*FROM\s+`hosts`/s'] as $read => $pattern) {
    foreach ('a tied host' === $read ? [1, 2] : [1] as $n) {
        $reset('register', 0);
        $pdo->exec($proof);
        $before = $dump();
        $env = ['MAC_TIE_FAIL' => $pattern, 'MAC_TIE_FAIL_NTH' => $n];
        foreach (['boot' => $boot([NIC, DOCK], $hardware['no host'], $env), 'registration' => $register([NIC, DOCK], $hardware['no host'], 'service/auto.register.php', [], $env)] as $what => $r) {
            $t->check("$what, register, the proof of a new computer, failed read $n of $read: the message, and no new host" . $show($r),
                false !== strpos($r['log'], 'zz_failed_read') && false !== strpos($r['body'], $sorry) && $before === $dump());
        }
    }
}

// 12. An empty or unknown value of the setting means off, for the agent too.
foreach (['', 'junk'] as $mode) {
    foreach (['agent' => [], 'directory agent' => $feature] as $what => $features) {
        $reset($mode);
        $poll = $client([NIC, DOCK], $hardware['a tied host'], '', $features);
        $r = $poll();
        $t->check("$what, the setting is '$mode': a tie is a conflict with no host" . $show($r), $is($row(), null, 'identity-conflict'));
        $reset($mode);
        $poll = $client([FREE], $hardware['a tied host'], '', $features);
        $r = $poll();
        $rows = $row();
        $t->check("$what, the setting is '$mode': the hardware alone names no host" . $show($r), 1 === count($rows)
            && 3 < (int)$rows[0][0] && 'unknown-host' === $rows[0][1]);
    }
}

// 13. One failed read in the resolver of a directory agent is no answer: a
//     409, nothing stored and no pending host. Each read fails in turn. The
//     number is how many reads of that kind the resolver makes.
$reads = [
    'the setting' => ['/`settingKey` IN \\(\'FOG_HOST_IDENTIFY_SMBIOS/', 1, 1],
    'the serials' => ['/^\s*SELECT.*FROM\s+`inventory`/s', 3, 3],
    'a host' => ['/^\s*SELECT.*FROM\s+`hosts`/s', 2, 7],
];
foreach (['one unknown MAC' => [FREE], 'a tie' => [NIC, DOCK]] as $what => $macs) {
    foreach ($reads as $read => list($pattern, $one, $tie)) {
        for ($n = 1; $n <= ('a tie' === $what ? $tie : $one); $n++) {
            $reset('log');
            $before = $dump();
            $poll = $client($macs, $hardware['a tied host'], '', $feature);
            $r = $poll(['MAC_TIE_FAIL' => $pattern, 'MAC_TIE_FAIL_NTH' => $n]);
            $t->check("directory agent, $what, failed read $n of $read: a 409, and nothing is stored" . $show($r),
                false !== strpos($r['log'], 'zz_failed_read')
                && 0 === strpos($r['body'], '409 identity_unread') && [] === $row() && $before === $dump());
        }
    }
}

// 14. A failed read while the MACs are counted makes no winner. Else the task
//     of one of the tied hosts runs.
foreach (['boot' => $boot, 'registration' => $register] as $what => $ask) {
    $failed = 0;
    for ($n = 1; $n < 12; $n++) {
        $reset('log');
        $before = $dump();
        $env = ['MAC_TIE_FAIL' => '/^SELECT `hmHostID`.*FROM `hostMAC`/s', 'MAC_TIE_FAIL_NTH' => $n];
        $r = 'boot' === $what ? $boot([NIC, DOCK], $hardware['a tied host'], $env)
            : $register([NIC, DOCK], $hardware['a tied host'], 'service/auto.register.php', [], $env);
        if (false === strpos($r['log'], 'zz_failed_read')) {
            break;
        }
        // The first read finds the hosts. Without it no host is known at all.
        if ($n > 1) {
            $failed++;
            $t->check("$what, failed read $n of the MACs: the message, and no host" . $show($r),
                false !== strpos($r['body'], $sorry) && false === strpos($r['body'], 'zz-') && $before === $dump());
        }
    }
    $t->check("$what: a read of the MACs failed", $failed > 0);
}

$t->finish();
