<?php
/**
 * An enroll request never moves a MAC that another host holds (#4507).
 *
 * THE BUG THIS GUARDS. Enrollment::_createPendingHost() checked the owner of
 * the first MAC only. It wrote the others with Host::addMAC(), whose upsert
 * moves a row to the new host. So a laptop that sent its own MAC and a dock's
 * MAC took the dock's MAC from its host, and no admin approved it. When a
 * pending host held the first MAC, the request ended with a 500.
 *
 * This drives the real Enrollment::handle() against a real scratch database
 * with the real foreign keys. A PDO subclass fails one read, or runs a rival
 * write just before one statement.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/agent-enroll-keeps-mac-owner-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent enroll keeps the MAC owner: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Agent\Enrollment;

/**
 * The application's connection, with one hook that runs once, just before the
 * first statement that matches.
 */
class EnrollMacPdo extends \PDO
{
    /**
     * [PCRE, callable], or null.
     *
     * @var array|null
     */
    public static $before;

    /**
     * @param string $statement The SQL.
     * @param array  $options   The driver options.
     *
     * @return \PDOStatement|false
     */
    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        if (null !== self::$before && 1 === preg_match(self::$before[0], (string)$statement)) {
            $run = self::$before[1];
            self::$before = null;
            $run();
        }

        return parent::prepare($statement, $options);
    }
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('agent-enroll-keeps-mac-owner-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
putenv('FOG_DIRECTORY_TEST_DB=' . $db);
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
directoryTestBindPdodb(
    new EnrollMacPdo(
        directoryTestDsn($db),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    )
);
// Creating a pending host reaches MACAddress, which logs through FOGCore.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
foreach (['agentEnrollment' => 'aeHostID', 'hostMAC' => 'hmHostID', 'inventory' => 'iHostID'] as $table => $column) {
    $pdo->exec(
        "ALTER TABLE `$table` ADD CONSTRAINT `fk_{$table}_$column` "
        . "FOREIGN KEY (`$column`) REFERENCES `hosts` (`hostID`) ON DELETE CASCADE"
    );
}
$setting = $pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)');
$setting->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);
$setting->execute(['FOG_AGENT_ENROLL_DEPLOY_WINDOW', '24']);
$setting->execute(['FOG_QUICKREG_PENDING_MAC_FILTER', '02:45:07:ff']);
$log = tempnam(sys_get_temp_dir(), 'enroll-mac');
if (false === $log) {
    exit(1);
}
ini_set('error_log', $log);
register_shutdown_function(static function () use ($log) {
    unlink($log);
});

// A valid token. No request here may spend it.
$token = 'tok-4507-' . bin2hex(random_bytes(8));
$pdo->prepare('INSERT INTO `agentEnrollToken` (`atName`, `atHash`, `atUses`) VALUES (?, ?, 5)')
    ->execute(['zz-4507', hash('sha256', $token)]);
$tokenUses = static function () use ($pdo) {
    return (int)$pdo->query("SELECT `atUses` FROM `agentEnrollToken` WHERE `atName` = 'zz-4507'")->fetchColumn();
};

/**
 * Stores a host, deployed just now, with its MACs. The first is its primary.
 *
 * @param \PDO   $pdo     the scratch database
 * @param string $name    the host name
 * @param int    $pending 1 for a host that waits for an admin
 * @param array  $macs    the MACs
 *
 * @return int
 */
function enrollMacHost(\PDO $pdo, $name, $pending, array $macs)
{
    $pdo->prepare('INSERT INTO `hosts` (`hostName`, `hostPending`, `hostLastDeploy`) VALUES (?, ?, NOW())')
        ->execute([$name, $pending]);
    $id = (int)$pdo->lastInsertId();
    foreach ($macs as $i => $mac) {
        $pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (?, ?, ?)')
            ->execute([$id, $mac, 0 === $i ? 1 : 0]);
    }

    return $id;
}
/**
 * One agent with a fresh key.
 *
 * @param string $name    the hostname it sends
 * @param array  $macs    the MACs it sends
 * @param bool   $feature whether it declares directory-join-target-v1
 * @param string $token   the token it sends
 *
 * @return array [closure that polls and answers "<code> <JSON body>", fingerprint]
 */
function enrollMacAgent($name, array $macs, $feature = false, $token = '')
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_csr_export(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), $csr);
    $body = [
        'protocol' => 1,
        'csr_pem' => $csr,
        'identity' => ['system_uuid' => '', 'system_serial' => 'SER-' . $name, 'macs' => $macs],
        'hostname' => $name,
        'os' => 'linux',
        'token' => $token,
    ];
    if ($feature) {
        $body['features'] = ['directory-join-target-v1'];
    }

    return [
        static function () use ($body) {
            try {
                list($code, $payload) = Enrollment::handle($body, '203.0.113.9');

                return $code . ' ' . json_encode($payload);
            } catch (\RuntimeException $e) {
                return $e->getCode() . ' ' . $e->getMessage();
            } catch (\Exception $e) {
                return '500 ' . get_class($e);
            }
        },
        Enrollment::fingerprint($csr),
    ];
}
/** The stored request of a key: [host id or null, reason, state], or null. */
$row = static function ($fingerprint) use ($pdo) {
    $q = $pdo->prepare('SELECT `aeHostID`, `aeReason`, `aeState` FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $q->execute([$fingerprint]);
    $found = $q->fetch(\PDO::FETCH_NUM);

    return $found ? [null === $found[0] ? null : (int)$found[0], $found[1], $found[2]] : null;
};
/** The MACs of a host: MAC => "primary" or "additional". */
$macsOf = static function ($hostID) use ($pdo) {
    $q = $pdo->prepare('SELECT `hmMAC`, `hmPrimary` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
    $q->execute([(int)$hostID]);
    $out = [];
    foreach ($q->fetchAll(\PDO::FETCH_NUM) as $mac) {
        $out[$mac[0]] = $mac[1] ? 'primary' : 'additional';
    }

    return $out;
};
$hostCount = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn();
};
/** The "MACs that stayed" log lines since the last call. */
$kept = static function () use ($log) {
    $lines = preg_grep('/did not get these MACs/', (array)file($log));
    file_put_contents($log, '');

    return array_values($lines);
};
$waiting = static function ($reason) {
    return '202 ' . json_encode(['status' => 'pending', 'reason' => $reason, 'retry_after' => 300]);
};
$conflict = [null, 'identity-conflict', 'pending'];
$n = 0;
/** A MAC no other case uses. */
$mac = static function () use (&$n) {
    return sprintf('02:45:07:00:00:%02x', ++$n);
};

// Both enrollment paths: an agent without directory-join-target-v1, and with it.
foreach (['old' => false, 'dir' => true] as $path => $feature) {
    // All free.
    $free = [$mac(), $mac(), $mac()];
    list($poll, $fp) = enrollMacAgent("free-$path", $free, $feature);
    $answer = $poll();
    $t->check("$path, all free: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
    $t->check(
        "$path, all free: the new host has each MAC, the first as primary",
        [$free[0] => 'primary', $free[1] => 'additional', $free[2] => 'additional'] === $macsOf($row($fp)[0] ?? 0)
    );
    $t->check("$path, all free: no log line", [] === $kept());

    // A MAC that waits for approval on a registered host, later in the list.
    $own = $mac();
    $wait = $mac();
    $owner = enrollMacHost($pdo, "o-wait-$path", 0, [$mac(), $wait]);
    $pdo->exec("UPDATE `hostMAC` SET `hmPending` = 1 WHERE `hmMAC` = '$wait'");
    $before = $macsOf($owner);
    list($poll, $fp) = enrollMacAgent("wait-$path", [$own, $wait], $feature);
    $answer = $poll();
    $t->check("$path, pending MAC: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
    $t->check("$path, pending MAC: its host keeps it", $before === $macsOf($owner));
    $t->check("$path, pending MAC: the new host has its own MAC only", [$own => 'primary'] === $macsOf($row($fp)[0] ?? 0));
    $lines = $kept();
    $t->check(
        "$path, pending MAC: one log line names the MAC, not its host",
        1 === count($lines) && false !== strpos($lines[0], $wait)
        && false === strpos($lines[0], $own) && false === strpos($lines[0], 'o-wait')
    );

    // No free MAC, with a valid token: a conflict with no host, also later.
    $wait = $mac();
    $owner = enrollMacHost($pdo, "o-none-$path", 0, [$mac(), $wait]);
    $pdo->exec("UPDATE `hostMAC` SET `hmPending` = 1 WHERE `hmMAC` = '$wait'");
    $before = $macsOf($owner);
    $hosts = $hostCount();
    list($poll, $fp) = enrollMacAgent("none-$path", [$wait], $feature, $token);
    $answer = $poll();
    $t->check("$path, none free, token: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("$path, none free, token: stored with no host", $conflict === $row($fp));
    $answer = $poll();
    $t->check("$path, none free, token: the later poll is the same (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("$path, none free, token: still no host", $conflict === $row($fp));
    $t->check("$path, none free, token: the owner keeps its MACs", $before === $macsOf($owner));
    $t->check("$path, none free, token: no host was made", $hosts === $hostCount());
    $t->check("$path, none free, token: the token is not spent", 5 === $tokenUses());
    $lines = $kept();
    $t->check("$path, none free, token: one log line for both polls", 1 === count($lines) && false !== strpos($lines[0], $wait));

    // A failed read of the owners on the later poll, with the MAC still held.
    $fail = ['/SELECT `hmMAC` FROM `hostMAC`/', static function () {
        throw new \PDOException('SQLSTATE[HY000]: refused by the test');
    }];
    EnrollMacPdo::$before = $fail;
    $answer = $poll();
    $t->check("$path, later poll, failed read: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
    $t->check("$path, later poll, failed read: nothing moved", $before === $macsOf($owner) && $hosts === $hostCount());
    EnrollMacPdo::$before = null;

    // The admin removes the MAC from its host: the next poll makes the host.
    // Only an admin approves it, so the token stays unspent.
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '$wait'");
    $answer = $poll();
    $t->check("$path, MAC freed: the later poll still waits (got: $answer)", $waiting('identity-conflict') === $answer);
    $new = $row($fp);
    $t->check(
        "$path, MAC freed: a new pending host has the MAC",
        ($new[0] ?? 0) > $owner && 'identity-conflict' === $new[1] && [$wait => 'primary'] === $macsOf($new[0])
    );
    $poll();
    $t->check("$path, MAC freed: the token never approves it", 5 === $tokenUses() && 'pending' === ($row($fp)[2] ?? ''));

    // A failed read of the owners at first contact.
    $own = $mac();
    $owner = enrollMacHost($pdo, "o-fail-$path", 0, [$mac(), $wait = $mac()]);
    $pdo->exec("UPDATE `hostMAC` SET `hmPending` = 1 WHERE `hmMAC` = '$wait'");
    $before = $macsOf($owner);
    $hosts = $hostCount();
    list($poll, $fp) = enrollMacAgent("fail-$path", [$own, $wait], $feature);
    EnrollMacPdo::$before = $fail;
    $answer = $poll();
    $t->check("$path, first contact, failed read: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
    $t->check(
        "$path, first contact, failed read: nothing moved, nothing stored",
        $before === $macsOf($owner) && $hosts === $hostCount() && null === $row($fp)
    );
    EnrollMacPdo::$before = null;
    $answer = $poll();
    $t->check("$path, first contact, failed read: the next poll enrolls (got: $answer)", $waiting('unknown-host') === $answer);
    $kept();
}

// The additional MACs of two registered hosts. The legacy resolver finds no
// host for them.
$own = $mac();
$dockA = $mac();
$dockB = $mac();
$a = enrollMacHost($pdo, 'two-a', 0, [$mac(), $dockA]);
$b = enrollMacHost($pdo, 'two-b', 0, [$mac(), $dockB]);
$beforeA = $macsOf($a);
$beforeB = $macsOf($b);
list($poll, $fp) = enrollMacAgent('two-docks', [$own, $dockA, $dockB]);
$answer = $poll();
$t->check("two hosts: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$t->check('two hosts: each keeps its MAC', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));
$t->check('two hosts: the new host has its own MAC as primary', [$own => 'primary'] === $macsOf($row($fp)[0] ?? 0));
$lines = $kept();
$t->check(
    'two hosts: one log line names both MACs',
    1 === count($lines) && false !== strpos($lines[0], $dockA) && false !== strpos($lines[0], $dockB)
);
$poll();
$t->check('two hosts: the later poll moves nothing', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));

// The same with no MAC of its own. Both hosts were deployed just now, so the
// deploy window is open, and the agent has a valid token.
list($poll, $fp) = enrollMacAgent('two-none', [$dockA, $dockB], false, $token);
$answer = $poll();
$t->check("two hosts, none free: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
$answer = $poll();
$t->check("two hosts, none free: the later poll is the same (got: $answer)", $waiting('identity-conflict') === $answer);
$t->check('two hosts, none free: stored with no host', $conflict === $row($fp));
$t->check('two hosts, none free: each keeps its MAC', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));
$t->check('two hosts, none free: the token is not spent', 5 === $tokenUses());

// A MAC of a pending host, later in the list and first in the list.
$dock = $mac();
$pending = enrollMacHost($pdo, 'pend-owner', 1, [$mac(), $dock]);
$before = $macsOf($pending);
foreach (['later' => false, 'first' => true] as $where => $first) {
    $own = $mac();
    list($poll, $fp) = enrollMacAgent("pend-$where", $first ? [$dock, $own] : [$own, $dock]);
    $answer = $poll();
    $t->check("pending host's MAC $where: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
    $t->check("pending host's MAC $where: its host keeps it", $before === $macsOf($pending));
    $t->check("pending host's MAC $where: the new host has its own MAC only", [$own => 'primary'] === $macsOf($row($fp)[0] ?? 0));
}

// Only a pending host's MAC, deploy window open. When the admin approves that
// host, the next poll names it, and an admin still has to click.
list($poll, $fp) = enrollMacAgent('pend-none', [$dock], false, $token);
$answer = $poll();
$t->check("only a pending host's MAC: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
$t->check("only a pending host's MAC: stored with no host", $conflict === $row($fp));
$pdo->exec("UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = $pending");
$answer = $poll();
$t->check("the host was approved: still a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
$t->check('the host was approved: the request names it', [$pending, 'identity-conflict', 'pending'] === $row($fp));
$poll();
$t->check(
    'the host was approved: neither the token nor the deploy window approves the request',
    5 === $tokenUses() && 'pending' === ($row($fp)[2] ?? '')
);

// Two requests at once: a rival stores a MAC after the read of the owners and
// before this request writes it.
$rival = enrollMacHost($pdo, 'rival', 1, [$mac()]);
foreach (['first' => 0, 'later' => 1] as $where => $index) {
    $macs = [$mac(), $mac()];
    list($poll, $fp) = enrollMacAgent("race-$where", $macs);
    EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', static function () use ($pdo, $rival, $macs, $index) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '{$macs[$index]}')");
    }];
    $answer = $poll();
    EnrollMacPdo::$before = null;
    $t->check("race, $where MAC: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
    $t->check("race, $where MAC: the rival keeps it", isset($macsOf($rival)[$macs[$index]]));
    $t->check("race, $where MAC: the new host has the other as primary", [$macs[1 - $index] => 'primary'] === $macsOf($row($fp)[0] ?? 0));
}
$only = $mac();
$hosts = $hostCount();
list($poll, $fp) = enrollMacAgent('race-only', [$only]);
EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', static function () use ($pdo, $rival, $only) {
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '$only')");
}];
$answer = $poll();
EnrollMacPdo::$before = null;
$t->check("race, only MAC: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
$t->check('race, only MAC: the rival keeps it', isset($macsOf($rival)[$only]));
$t->check('race, only MAC: no host and no request are left behind', $hosts === $hostCount() && null === $row($fp));

// The pending MAC filter still applies, and does not end the request.
$kept();
$own = $mac();
list($poll, $fp) = enrollMacAgent('filtered', ['02:45:07:ff:00:01', $own]);
$answer = $poll();
$t->check("filtered MAC: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$t->check('filtered MAC: the new host does not have it', [$own => 'primary'] === $macsOf($row($fp)[0] ?? 0));

$t->check('filtered MAC: no log line, another host holds nothing here', [] === $kept());

// A log line says only what is true: here another host holds the one named.
$wait = $mac();
$owner = enrollMacHost($pdo, 'o-log', 1, [$mac(), $wait]);
list($poll) = enrollMacAgent('log-both', ['02:45:07:ff:00:02', $wait, $mac()]);
$poll();
$lines = $kept();
$t->check(
    'log: the MAC another host holds, and no word on the filter',
    1 === count($lines) && false !== strpos($lines[0], 'another host holds them: ' . $wait)
    && false === strpos($lines[0], 'filter') && false === strpos($lines[0], '02:45:07:ff')
);

// Two first contacts with one key at the same time. The other one stores its
// host and its row first, before this one reads the owners or just before it
// writes its own row.
$firstRow = static function ($state, $macs, $fp, $name) use ($pdo) {
    $id = enrollMacHost($pdo, $name, 'pending' === $state ? 1 : 0, $macs);
    $pdo->prepare(
        'INSERT INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeHostname`, '
        . "`aeOS`, `aeReason`, `aeState`, `aeDecidedVia`) VALUES (?, ?, 'first', '{}', ?, 'linux', 'unknown-host', ?, ?)"
    )->execute([$id, $fp, $name, $state, 'issued' === $state ? 'token' : '']);

    return $id;
};
$whole = static function ($fp) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $q->execute([$fp]);

    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
foreach (['pending', 'issued'] as $state) {
    foreach (['owners' => '/SELECT `hmMAC` FROM `hostMAC`/', 'row' => '/INSERT INTO `agentEnrollment`/'] as $where => $match) {
        $only = $mac();
        // Before the row write, this request has made a host of its own.
        $other = 'row' === $where ? $mac() : $only;
        list($poll, $fp) = enrollMacAgent("two-$state-$where", [$only], false, $token);
        $first = 0;
        $stored = [];
        EnrollMacPdo::$before = [$match, static function () use ($firstRow, $whole, $state, $other, $fp, &$first, &$stored) {
            $first = $firstRow($state, [$other], $fp, 'first-' . substr($fp, 0, 6));
            $stored = $whole($fp);
        }];
        $hosts = $hostCount();
        $uses = $tokenUses();
        $answer = $poll();
        EnrollMacPdo::$before = null;
        $t->check("one key twice, $state, $where: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
        $t->check("one key twice, $state, $where: the first row is unchanged", 1 === count($stored) && $stored === $whole($fp));
        $t->check("one key twice, $state, $where: only the host of the first is there", $hosts + 1 === $hostCount());
        $t->check("one key twice, $state, $where: the first host keeps its MAC", [$other => 'primary'] === $macsOf($first));
        $t->check("one key twice, $state, $where: the token is not spent", $uses === $tokenUses());
    }
}

// More MACs than MachineIdentity::MAX_MACS: a conflict with no host on both
// paths, also on a later poll. 64 is still a normal request.
$many = static function ($count) {
    $list = [];
    for ($i = 0; $i < $count; $i++) {
        $list[] = sprintf('02:45:08:%02x:%02x:%02x', $count, $i >> 8, $i & 255);
    }

    return $list;
};
foreach (['old' => false, 'dir' => true] as $path => $feature) {
    list($poll, $fp) = enrollMacAgent("long-$path", $many(65), $feature);
    $hosts = $hostCount();
    $answer = $poll();
    $t->check("$path, 65 MACs: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
    $answer = $poll();
    $t->check("$path, 65 MACs: the later poll is the same (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("$path, 65 MACs: no host", $conflict === $row($fp) && $hosts === $hostCount());
}
list($poll, $fp) = enrollMacAgent('long-ok', $many(64));
$answer = $poll();
$t->check("64 MACs: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$t->check('64 MACs: the new host has each', 64 === count($macsOf($row($fp)[0] ?? 0)));

$t->finish();
