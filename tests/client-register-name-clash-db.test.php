<?php
/**
 * The FOG Client register call never merges into an approved host (#2928,
 * scorecard row 76).
 *
 * THE BUG THIS GUARDS. RegisterClient::json() created the pending host with
 * the upsert (INSERT ... ON DUPLICATE KEY UPDATE) on `hostName`. When it found
 * no host by that name, the save could still land on one that took the name a
 * moment later: the upsert set that approved host back to pending, cleared its
 * image and bound the caller's MAC to it as the primary MAC. Now the "no row
 * found" arm is a plain INSERT, and a clash answers {"error":"db"}, the
 * answer the client already gets for a failed save.
 *
 * A host found by name, pending or approved, never reaches this insert: its
 * MACs go in as pending MACs (tests/client-register-pending-name-db.test.php).
 *
 * This drives the real json() against a real scratch database
 * (tests/lib/api-write-safety-db.php), in process. The control runs first:
 * the race seam in tests/lib/api-route-cgi.php fires once per process.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/client-register-name-clash-db.test.php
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
        return \FogNameClashRequest::read($type, $name);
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
        return \FogNameClashRequest::read($type, $name);
    }
}

namespace {

    require_once __DIR__ . '/lib/api-write-safety-db.php';

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP client register name clash: FOG_TEST_DSN not set\n";
        exit(0);
    }

    /** The fake request the two filter_input() stand-ins read. */
    class FogNameClashRequest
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
    FogTestHarness::boot('client-register-name-clash-db');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    apiRouteBindRealDb($db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

    $pdo->exec(
        "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES "
        . "('FOG_QUICKREG_MAX_PENDING_MACS', '5'), ('FOG_ENFORCE_HOST_CHANGES', '0')"
    );
    $macRows = static function ($mac) use ($pdo) {
        $s = $pdo->prepare('SELECT `hmHostID`, `hmPrimary` FROM `hostMAC` WHERE `hmMAC` = ?');
        $s->execute([$mac]);

        // PHP 7.4 returns integer columns as text; cast so both versions agree.
        return json_encode(array_map(static function ($r) {
            return ['hmHostID' => (int)$r['hmHostID'], 'hmPrimary' => (int)$r['hmPrimary']];
        }, $s->fetchAll(\PDO::FETCH_ASSOC)));
    };
    $register = static function ($hostname, $mac) {
        FogNameClashRequest::$get = [
            'mac' => $mac,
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

    // Control: a free name creates a pending host.
    $f1 = '02:00:00:00:47:f1';
    $payload = $register('free-host', $f1);
    $t->check(
        'control: a free name registers (got ' . json_encode($payload) . ')',
        ['complete' => true] === $payload
    );
    $t->check(
        'control: the new host is pending',
        1 === (int)$pdo->query("SELECT `hostPending` FROM `hosts` WHERE `hostName` = 'free-host'")->fetchColumn()
    );

    // The race, last: no host has the name when json() looks, an approved host
    // has it when json() inserts.
    $r1 = '02:00:00:00:47:c1';
    putenv('SNAP_RACE_MATCH=/^\s*INSERT INTO `hosts`/');
    putenv(
        'SNAP_RACE_SQL=INSERT INTO `hosts` (`hostName`, `hostDesc`, `hostPending`) '
        . "VALUES ('race-reg', 'rival approved', 0)"
    );
    putenv('SNAP_RACE_OWN_CONN=1');
    $payload = $register('race-reg', $r1);
    putenv('SNAP_RACE_MATCH');
    putenv('SNAP_RACE_SQL');
    putenv('SNAP_RACE_OWN_CONN');
    $t->check(
        'race: answers the db error (got ' . json_encode($payload) . ')',
        ['error' => 'db'] === $payload
    );
    $s = $pdo->query("SELECT `hostDesc`, `hostPending` FROM `hosts` WHERE `hostName` = 'race-reg'");
    $row = $s->fetch(\PDO::FETCH_ASSOC);
    $t->check(
        'race: the approved rival keeps its description and stays approved',
        false !== $row && 'rival approved' === $row['hostDesc'] && 0 === (int)$row['hostPending']
    );
    $t->check('race: the caller MAC is not bound to the rival', '[]' === $macRows($r1));
    // The refused create leaves its audit row marked failed (#2954).
    $last = $pdo->query(
        'SELECT `alType`, `alOutcome`, `alText` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1'
    )->fetch(\PDO::FETCH_ASSOC);
    $t->check(
        'race: the audit row says the name or MAC was taken (got ' . json_encode($last) . ')',
        is_array($last) && 'host.register' === $last['alType'] && 'failed' === $last['alOutcome']
        && 'host name or MAC taken' === $last['alText']
    );

    $t->finish();
}
