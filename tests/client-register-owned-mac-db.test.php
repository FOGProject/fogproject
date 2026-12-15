<?php
/**
 * A FOG Client check-in does not take an additional MAC another host owns.
 *
 * THE BUG THIS GUARDS. RegisterClient::json() passed every reported MAC that
 * the host did not know to Host::addPendMAC(). That call upserts on the unique
 * hmMAC, so a MAC another host owned moved to the reporting host as a pending
 * MAC, and the pending limit counted it. json() now drops the MACs another
 * host owns before the limit check. When none remain it answers `ig`, the
 * reply it already gives for "no new MACs". It adds no reply and no log line.
 *
 * This drives the real json() of an existing host against a real scratch
 * database (tests/lib/api-write-safety-db.php), in process, and reads the
 * hostMAC rows. The by-MAC lookup sees only confirmed MACs, so the owner B
 * keeps its primary MAC, so the request finds the reporting host A.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/client-register-owned-mac-db.test.php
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
        return \FogOwnedMacRequest::read($type, $name);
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
        return \FogOwnedMacRequest::read($type, $name);
    }
}

namespace {

    require_once __DIR__ . '/lib/api-write-safety-db.php';

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP client register owned mac: FOG_TEST_DSN not set\n";
        exit(0);
    }

    /** The fake request the two filter_input() stand-ins read. */
    class FogOwnedMacRequest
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
    FogTestHarness::boot('client-register-owned-mac-db');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    apiRouteBindRealDb($db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

    $addHost = static function ($name, array $macs) use ($pdo) {
        $pdo->prepare('INSERT INTO `hosts` (`hostName`) VALUES (?)')->execute([$name]);
        $id = (int)$pdo->lastInsertId();
        foreach ($macs as $mac => $pending) {
            $pdo->prepare(
                'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (?, ?, ?, ?)'
            )->execute([$id, $mac, 0 === array_search($mac, array_keys($macs), true) ? 1 : 0, $pending]);
        }

        return $id;
    };
    $rows = static function ($id) use ($pdo) {
        $s = $pdo->prepare('SELECT `hmMAC`, `hmPending` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
        $s->execute([$id]);

        // PHP 7.4 returns integer columns as text; cast so both versions agree.
        return json_encode(array_map(static function ($r) {
            return ['hmMAC' => (string)$r['hmMAC'], 'hmPending' => (int)$r['hmPending']];
        }, $s->fetchAll(\PDO::FETCH_ASSOC)));
    };
    $setLimit = static function ($max) use ($pdo) {
        $pdo->exec('DELETE FROM `globalSettings` WHERE `settingKey` IN (\'FOG_QUICKREG_MAX_PENDING_MACS\',\'FOG_ENFORCE_HOST_CHANGES\')');
        $pdo->exec(
            "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES "
            . "('FOG_QUICKREG_MAX_PENDING_MACS', '" . (int)$max . "'), ('FOG_ENFORCE_HOST_CHANGES', '0')"
        );
    };
    $checkin = static function (array $macs) {
        FogOwnedMacRequest::$get = [
            'mac' => implode('|', $macs),
            'hostname' => 'ignored',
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

    $a1 = '02:00:00:00:46:a1';
    $bp = '02:00:00:00:46:b0';
    $b1 = '02:00:00:00:46:b1';
    $b2 = '02:00:00:00:46:b2';
    $f1 = '02:00:00:00:46:f1';
        $f3 = '02:00:00:00:46:f3';
    $c1 = '02:00:00:00:46:c1';
    $b3 = '02:00:00:00:46:b3';

    // One pending MAC at most, set once: getSetting() caches per process.
    $setLimit(1);
    $A = $addHost('hosta', [$a1 => 0]);
    // B holds b1 as a confirmed MAC and b2 as a pending MAC.
    // b3 is stored upper case, as an old row can be.
    $B = $addHost('hostb', [$bp => 0, $b1 => 0, $b2 => 1, strtoupper($b3) => 0]);
    $bRows = $rows($B);

    // An owned confirmed MAC alone: the reply for "no new MACs", nothing moves.
    $payload = $checkin([$a1, $b1]);
    $t->check('[own, owned by B]: replies ig (got ' . json_encode($payload) . ')', ['error' => 'ig'] === $payload);
    $t->check('[own, owned by B]: B keeps its MACs', $bRows === $rows($B));
    $t->check('[own, owned by B]: A gains nothing', json_encode([['hmMAC' => $a1, 'hmPending' => 0]]) === $rows($A));

    // An owned pending MAC is also not taken.
    $payload = $checkin([$a1, $b2]);
    $t->check('[own, pending on B]: replies ig (got ' . json_encode($payload) . ')', ['error' => 'ig'] === $payload);
    $t->check('[own, pending on B]: B keeps its MACs', $bRows === $rows($B));

    // A MAC stored in upper case is owned too: the check does not depend on case.
    $payload = $checkin([$a1, $b3]);
    $t->check('[own, owned upper case]: replies ig (got ' . json_encode($payload) . ')', ['error' => 'ig'] === $payload);
    $t->check('[own, owned upper case]: B keeps its MACs', $bRows === $rows($B));

    // An owned MAC with a free one: the free MAC is stored, pending. The
    // limit is 1, so counting the owned MAC would refuse the batch.
    $payload = $checkin([$a1, $b1, $f1]);
    $t->check('[own, owned, free]: replies complete (got ' . json_encode($payload) . ')', ['complete' => true] === $payload);
    $t->check('[own, owned, free]: B keeps its MACs', $bRows === $rows($B));
    $t->check(
        '[own, owned, free]: only the free MAC is stored, pending',
        json_encode([['hmMAC' => $a1, 'hmPending' => 0], ['hmMAC' => $f1, 'hmPending' => 1]]) === $rows($A)
    );

    // Control: a free MAC alone is stored, as before.
    $C = $addHost('hostc', [$c1 => 0]);
    $payload = $checkin([$c1, $f3]);
    $t->check('control: [own, free] completes (got ' . json_encode($payload) . ')', ['complete' => true] === $payload);
    $t->check('control: B still keeps its MACs', $bRows === $rows($B));
    $t->check(
        'control: C stores the free MAC pending',
        json_encode([['hmMAC' => $c1, 'hmPending' => 0], ['hmMAC' => $f3, 'hmPending' => 1]]) === $rows($C)
    );

    $t->finish();
}
