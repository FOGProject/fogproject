<?php
/**
 * The FOG Client register call never takes over a host it names (#2928).
 *
 * THE BUG THIS GUARDS. RegisterClient::json() treated a request that named a
 * PENDING host, and shared no confirmed MAC with it, as a re-registration of
 * that host: the upsert on `hostName` rewrote its description, image and
 * enforce setting, made the caller's first MAC a primary MAC of it and the
 * others confirmed MACs. Any machine on the network could do it to any pending
 * host (cloned machines that share a Windows name do it by accident), and once
 * an administrator approved the host the machine held its identity.
 *
 * Now only a name no host holds creates a host. A host found by name, pending
 * or approved, takes the posted MACs only as pending MACs, which an
 * administrator approves, and FOG_QUICKREG_MAX_PENDING_MACS counts the host
 * the MACs go to.
 *
 *  A. a pending host named in a request: the host row is unchanged, the new
 *     MAC is stored pending, and it does not find the host by MAC;
 *  B. the next request is over the limit: refused, the MAC stored nowhere;
 *  C. an approved host holding one pending MAC is at the limit too (the count
 *     is for the host found by name);
 *  D. control: a free name creates a pending host, first MAC primary;
 *  E. control: the same request again is the "no new MACs" answer, nothing
 *     changes.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/client-register-pending-name-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Base {

    /**
     * Stands in for filter_input(), which a CLI run cannot drive.
     *
     * @param int    $type    INPUT_GET, INPUT_POST
     * @param string $name    the field name
     * @param mixed  ...$rest ignored
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return \FogPendingNameRequest::read($type, $name);
    }
}

namespace FOG\Client {

    /**
     * Same stand-in for RegisterClient::json().
     *
     * @param int    $type    INPUT_GET, INPUT_POST
     * @param string $name    the field name
     * @param mixed  ...$rest ignored
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return \FogPendingNameRequest::read($type, $name);
    }
}

namespace {

    require_once __DIR__ . '/lib/api-write-safety-db.php';

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP client register pending name: FOG_TEST_DSN not set\n";
        exit(0);
    }

    /** The fake request the two filter_input() stand-ins read. */
    class FogPendingNameRequest
    {
        /** @var array */
        public static $get = [];

        /**
         * @param int    $type INPUT_GET or INPUT_POST
         * @param string $name the field name
         *
         * @return string|null
         */
        public static function read($type, $name)
        {
            return INPUT_GET === $type ? (self::$get[$name] ?? null) : null;
        }
    }

    $t = new FogChecks();
    $db = wsafeSetup();
    $pdo = wsafePdo($db);
    FogTestHarness::boot('client-register-pending-name-db');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    apiRouteBindRealDb($db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

    // One pending MAC at most, set once: getSetting() caches per process.
    $pdo->exec(
        "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES "
        . "('FOG_QUICKREG_MAX_PENDING_MACS', '1'), ('FOG_ENFORCE_HOST_CHANGES', '0')"
    );
    $addHost = static function ($name, $mac, $pending, $desc) use ($pdo) {
        $pdo->prepare('INSERT INTO `hosts` (`hostName`, `hostDesc`, `hostPending`) VALUES (?, ?, ?)')
            ->execute([$name, $desc, $pending]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (?, ?, 1, 0)'
        )->execute([$id, $mac]);

        return $id;
    };
    $hosts = static function () use ($pdo) {
        return json_encode($pdo->query('SELECT * FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_ASSOC));
    };
    $macs = static function () use ($pdo) {
        $rows = $pdo->query(
            'SELECT `hmHostID`, `hmMAC`, `hmPrimary`, `hmPending` FROM `hostMAC` ORDER BY `hmMAC`'
        )->fetchAll(\PDO::FETCH_ASSOC);

        // PHP 7.4 returns integer columns as text; cast so both versions agree.
        return json_encode(array_map(static function ($r) {
            return [
                (int)$r['hmHostID'], (string)$r['hmMAC'], (int)$r['hmPrimary'], (int)$r['hmPending'],
            ];
        }, $rows));
    };
    $mac = static function ($m) use ($macs) {
        return array_values(array_filter(json_decode($macs(), true), static function ($r) use ($m) {
            return $r[1] === $m;
        }));
    };
    $register = static function ($hostname, array $list) {
        FogPendingNameRequest::$get = [
            'mac' => implode('|', $list),
            'hostname' => $hostname,
            'newService' => '1',
            'json' => '1',
        ];
        try {
            return (new \ReflectionClass(\FOG\Client\RegisterClient::class))
                ->newInstanceWithoutConstructor()
                ->json();
        } catch (\Throwable $e) {
            return ['error' => 'threw: ' . $e->getMessage()];
        }
    };
    // The audit rows written since the last call (#2954).
    $auditSeen = 0;
    $audit = static function () use ($pdo, &$auditSeen) {
        $rows = $pdo->query(
            'SELECT `alID`, `alType`, `alAuthSource`, `alSubjectID`, `alOutcome`, `alAffectedCount`'
            . ' FROM `auditLog` WHERE `alID` > ' . (int)$auditSeen . ' ORDER BY `alID`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $auditSeen = max($auditSeen, (int)$r['alID']);
        }

        return array_map(static function ($r) {
            return [
                (string)$r['alType'], (string)$r['alAuthSource'], (int)$r['alSubjectID'],
                (string)$r['alOutcome'], (int)$r['alAffectedCount'],
            ];
        }, $rows);
    };
    $audit();
    $tooMany = ['error' => 'Too many MACs. Only allowed to have 1 additional macs.'];

    $p0 = '02:00:00:00:49:a0';
    $x1 = '02:00:00:00:49:a1';
    $x2 = '02:00:00:00:49:a2';
    $x3 = '02:00:00:00:49:a3';
    $q0 = '02:00:00:00:49:b0';
    $q1 = '02:00:00:00:49:b1';
    $n1 = '02:00:00:00:49:c1';
    $n2 = '02:00:00:00:49:c2';

    // A. A pending host named by a caller that shares none of its MACs.
    $P = $addHost('pendvic', $p0, 1, 'victim');
    $hostsBefore = $hosts();
    $payload = $register('pendvic', [$x1]);
    $t->check('[A] replies complete (got ' . json_encode($payload) . ')', ['complete' => true] === $payload);
    $t->check('[A] the pending host row is byte-identical', $hostsBefore === $hosts());
    $t->check('[A] the host keeps its own MAC, primary and confirmed', [[$P, $p0, 1, 0]] === $mac($p0));
    $t->check('[A] the caller MAC is stored pending, not primary', [[$P, $x1, 0, 1]] === $mac($x1));
    // The lookup answers through the shared Host, which stays invalid when no
    // confirmed MAC matches.
    (new \FOG\Managers\HostManager())->getHostByMacAddresses([$x1]);
    $sharedHost = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'Host');
    $sharedHost->setAccessible(true);
    $t->check('[A] the caller MAC does not find the host', !$sharedHost->getValue()->isValid());
    $rows = $audit();
    $t->check(
        '[A] one audit row names the host and the MAC count (got ' . json_encode($rows) . ')',
        [['host.pendingmac', 'anonymous', $P, 'allowed', 1]] === $rows
    );

    // B. The next request is over the limit.
    $before = $macs();
    $payload = $register('pendvic', [$x2]);
    $t->check('[B] over the limit is refused (got ' . json_encode($payload) . ')', $tooMany === $payload);
    $t->check('[B] the MAC is stored nowhere', [] === $mac($x2) && $before === $macs());
    $t->check('[B] a refused request writes no audit row', [] === $audit());

    // C. An approved host with one pending MAC is at the limit.
    $Q = $addHost('apprq', $q0, 0, 'approved');
    $pdo->prepare(
        'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (?, ?, 0, 1)'
    )->execute([$Q, $q1]);
    $before = $macs();
    $payload = $register('apprq', [$x3]);
    $t->check('[C] the count is for the host found by name (got ' . json_encode($payload) . ')', $tooMany === $payload);
    $t->check('[C] the MAC is stored nowhere', [] === $mac($x3) && $before === $macs());

    // D. Control: a free name creates a pending host.
    $payload = $register('freepc', [$n1, $n2]);
    $t->check('[D] a free name registers (got ' . json_encode($payload) . ')', ['complete' => true] === $payload);
    $s = $pdo->query("SELECT `hostID`, `hostPending` FROM `hosts` WHERE `hostName` = 'freepc'");
    $new = $s->fetch(\PDO::FETCH_ASSOC);
    $newID = false === $new ? 0 : (int)$new['hostID'];
    $t->check('[D] the new host is pending', false !== $new && 1 === (int)$new['hostPending']);
    // #3089: it registered here, so it belongs to this server.
    $t->check(
        '[D] the new host is marked local',
        'local' === $pdo->query("SELECT `hostExportOrigin` FROM `hosts` WHERE `hostName` = 'freepc'")->fetchColumn()
    );
    $t->check(
        '[D] its first MAC is primary and the other confirmed',
        [[$newID, $n1, 1, 0]] === $mac($n1) && [[$newID, $n2, 0, 0]] === $mac($n2)
    );
    $rows = $audit();
    $t->check(
        '[D] one audit row names the new host (got ' . json_encode($rows) . ')',
        [['host.register', 'anonymous', $newID, 'allowed', 0]] === $rows
    );

    // E. Control: the retry finds the host by its MAC and has nothing new.
    $hostsBefore = $hosts();
    $before = $macs();
    $payload = $register('freepc', [$n1, $n2]);
    $t->check('[E] the retry answers ig (got ' . json_encode($payload) . ')', ['error' => 'ig'] === $payload);
    $t->check('[E] nothing changes', $hostsBefore === $hosts() && $before === $macs());
    $t->check('[E] a request that writes nothing writes no audit row', [] === $audit());

    // F. The pending MAC insert fails: the audit row says so (#2954). A
    // trigger refuses any pending hostMAC row.
    $F = $addHost('trigvic', '02:00:00:00:49:d0', 0, 'approved');
    $pdo->exec(
        'CREATE TRIGGER `fog_test_refuse_pending` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
        . "BEGIN IF NEW.`hmPending` = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
    );
    $payload = $register('trigvic', ['02:00:00:00:49:d1']);
    $pdo->exec('DROP TRIGGER `fog_test_refuse_pending`');
    $rows = $audit();
    $t->check(
        '[F] a failed pending insert is not answered complete (got ' . json_encode($payload) . ')',
        ['complete' => true] !== $payload
    );
    $t->check(
        '[F] its audit row is marked failed (got ' . json_encode($rows) . ')',
        [['host.pendingmac', 'anonymous', $F, 'failed', 1]] === $rows
    );

    // G. The new host's primary MAC fails to store (#2968): not complete,
    // and the audit row says the save failed.
    $pdo->exec(
        'CREATE TRIGGER `fog_test_refuse_primary` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
        . "BEGIN IF NEW.`hmPrimary` = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
    );
    $payload = $register('nomacpc', ['02:00:00:00:49:e1']);
    $pdo->exec('DROP TRIGGER `fog_test_refuse_primary`');
    $rows = $audit();
    $t->check(
        '[G] a host with no primary MAC is not answered complete (got ' . json_encode($payload) . ')',
        ['error' => 'db'] === $payload
    );
    $t->check(
        '[G] its audit row is marked failed (got ' . json_encode($rows) . ')',
        1 === count($rows) && 'host.register' === $rows[0][0] && 'failed' === $rows[0][3]
    );
    $t->check(
        '[G] the host that has no MAC is removed (#4508)',
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'nomacpc'")->fetchColumn()
    );

    $t->finish();
}
