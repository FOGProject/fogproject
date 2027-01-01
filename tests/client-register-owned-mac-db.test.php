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
 * Two gaps were left (#4508): another request could store the MAC between the
 * check and the write, and a failed read of the owners said that each MAC is
 * free. Each write is a plain INSERT now, and the failed read answers `db`.
 * The same holds for a new host, which does not stay when it is not complete.
 *
 * This drives the real json() of an existing and of a new host against a real
 * scratch database, in process, and reads the hostMAC rows. The by-MAC lookup
 * sees only confirmed MACs, so the owner B keeps its primary MAC, so the
 * request finds the reporting host A. A PDO subclass
 * (tests/lib/agent-enroll-db.php) fails one read, or runs the write of another
 * request, on its own connection, just before one statement.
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

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP client register owned mac: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require_once __DIR__ . '/lib/agent-enroll-db.php';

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
    enrollBoot($db);
    enrollForeignKeys($pdo);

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
    $checkin = static function (array $macs, $hostname = 'ignored') {
        FogOwnedMacRequest::$get = [
            'mac' => implode('|', $macs),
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

    // #4508: the write of another request, and a failed read of the owners.
    $n = 0;
    $mac = static function () use (&$n) {
        return sprintf('02:00:00:00:45:%02x', ++$n);
    };
    $macsOf = static function ($id) use ($rows) {
        return array_column(json_decode($rows($id), true), 'hmPending', 'hmMAC');
    };
    $hostID = static function ($name) use ($pdo) {
        $s = $pdo->prepare('SELECT `hostID` FROM `hosts` WHERE `hostName` = ?');
        $s->execute([$name]);

        return (int)$s->fetchColumn();
    };
    $audits = static function () use ($pdo) {
        return (int)$pdo->query('SELECT COUNT(*) FROM `auditLog`')->fetchColumn();
    };
    $lastAudit = static function () use ($pdo) {
        $row = $pdo->query(
            'SELECT `alType`, `alOutcome`, `alAffectedCount` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1'
        )->fetch(\PDO::FETCH_NUM);

        return [$row[0], $row[1], (int)$row[2]];
    };
    $insert = '/INSERT INTO `hostMAC`/';
    $otherStores = static function ($id, $m) use ($pdo, $insert) {
        EnrollMacPdo::$before = [$insert, static function () use ($pdo, $id, $m) {
            $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($id, '$m')");
        }];
    };
    $readFails = static function () {
        EnrollMacPdo::$before = ['/FROM `hostMAC` .* AND `hmHostID` <> :id/', static function () {
            throw new \PDOException('SQLSTATE[HY000]: refused by the test');
        }];
    };
    $failed = ['error' => 'db'];
    $ig = ['error' => 'ig'];
    $complete = ['complete' => true];

    // An existing host, and B stores the MAC just before the check-in does.
    list($own, $m) = [$mac(), $mac()];
    $D = $addHost('hostd', [$own => 0]);
    $before = $audits();
    $otherStores($B, $m);
    $payload = $checkin([$own, $m]);
    EnrollMacPdo::$before = null;
    $t->check('existing host, race: replies ig (got ' . json_encode($payload) . ')', $ig === $payload);
    $t->check('existing host, race: B keeps the MAC, confirmed', 0 === ($macsOf($B)[$m] ?? null));
    $t->check('existing host, race: the host gains nothing', [$own => 0] === $macsOf($D));
    $t->check('existing host, race: no audit row', $before === $audits());

    // The same when the MAC is on this host by then, and approved: it stays so.
    $m = $mac();
    $otherStores($D, $m);
    $payload = $checkin([$own, $m]);
    EnrollMacPdo::$before = null;
    $t->check('own MAC, race: replies ig (got ' . json_encode($payload) . ')', $ig === $payload);
    $t->check('own MAC, race: it stays approved', [$own => 0, $m => 0] === $macsOf($D));

    // The read of the owners fails. The next check-in stores the free MAC.
    list($own, $free) = [$mac(), $mac()];
    $E = $addHost('hoste', [$own => 0]);
    $bRows = $rows($B);
    $before = $audits();
    $readFails();
    $payload = $checkin([$own, $b2, $free]);
    EnrollMacPdo::$before = null;
    $t->check('existing host, failed read: replies db (got ' . json_encode($payload) . ')', $failed === $payload);
    $t->check('existing host, failed read: nothing is stored', $bRows === $rows($B) && [$own => 0] === $macsOf($E));
    $t->check('existing host, failed read: no audit row', $before === $audits());
    $payload = $checkin([$own, $b2, $free]);
    $t->check('existing host, next check-in: completes (got ' . json_encode($payload) . ')', $complete === $payload);
    $t->check('existing host, next check-in: the free MAC is pending', [$own => 0, $free => 1] === $macsOf($E));
    $t->check('existing host, next check-in: the audit row counts it', ['host.pendingmac', 'allowed', 1] === $lastAudit());

    // An admin approves that MAC, and the host is found by it.
    (new \FOG\Managers\MACAddressAssociationManager())->update(['mac' => $free], '', ['pending' => '0']);
    $payload = $checkin([$free]);
    $t->check('approved MAC: finds its host (got ' . json_encode($payload) . ')', $ig === $payload);
    $t->check('approved MAC: nothing changes', [$own => 0, $free => 0] === $macsOf($E));

    // A new host, and B stores its first MAC, then its second one. Each time
    // just before the check-in writes it: the second one after the read of
    // the owners.
    foreach (['first' => 0, 'second' => 1] as $which => $index) {
        $macs = [$mac(), $mac(), $mac()];
        if (0 === $index) {
            $otherStores($B, $macs[0]);
        } else {
            EnrollMacPdo::$before = [$insert, static function () use ($otherStores, $B, $macs) {
                $otherStores($B, $macs[1]);
            }];
        }
        $payload = $checkin($macs, "new-$which");
        EnrollMacPdo::$before = null;
        $t->check("new host, race for the $which MAC: B keeps it", 0 === ($macsOf($B)[$macs[$index]] ?? null));
        if (0 === $index) {
            $t->check('new host, race for the first MAC: replies db (got ' . json_encode($payload) . ')', $failed === $payload);
            $t->check('new host, race for the first MAC: no host is left behind', 0 === $hostID('new-first'));
            $t->check('new host, race for the first MAC: the audit row is failed', ['host.register', 'failed', 0] === $lastAudit());
            continue;
        }
        $t->check('new host, race for the second MAC: completes (got ' . json_encode($payload) . ')', $complete === $payload);
        $t->check(
            'new host, race for the second MAC: it has the others',
            [$macs[0] => 0, $macs[2] => 0] === $macsOf($hostID('new-second'))
        );
    }

    // A new host, and B has the second MAC.
    $macs = [$mac(), $b2];
    $bRows = $rows($B);
    $payload = $checkin($macs, 'new-held');
    $t->check('new host, second MAC held: completes (got ' . json_encode($payload) . ')', $complete === $payload);
    $t->check('new host, second MAC held: has its own MAC only', [$macs[0] => 0] === $macsOf($hostID('new-held')));
    $t->check('new host, second MAC held: B keeps its MACs', $bRows === $rows($B));

    // Two check-ins of one computer at once. The real second one runs just
    // before the first writes its MAC, and finds the new host by its name.
    $m = $mac();
    $second = null;
    EnrollMacPdo::$before = [$insert, static function () use ($checkin, $m, &$second) {
        $Host = (new \ReflectionProperty(\FOG\Base\FOGBase::class, 'Host'));
        $Host->setAccessible(true);
        $first = $Host->getValue();
        $second = $checkin([$m], 'new-twice');
        $Host->setValue(null, $first);
    }];
    $payload = $checkin([$m], 'new-twice');
    EnrollMacPdo::$before = null;
    $t->check('one computer twice: the second completes (got ' . json_encode($second) . ')', $complete === $second);
    $t->check('one computer twice: the first completes (got ' . json_encode($payload) . ')', $complete === $payload);
    $t->check('one computer twice: the host has the MAC, approved', [$m => 0] === $macsOf($hostID('new-twice')));
    $payload = $checkin([$m], 'new-twice');
    $t->check('one computer twice: the next check-in finds the host (got ' . json_encode($payload) . ')', $ig === $payload);

    // B takes the first MAC, and another request stores a MAC for the new
    // host: the host stays, and the audit row names it.
    list($m, $other) = [$mac(), $mac()];
    EnrollMacPdo::$before = [$insert, static function () use ($pdo, $B, $m, $other, $hostID) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($B, '$m')");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$hostID('new-used')}, '$other', 1)");
    }];
    $payload = $checkin([$m], 'new-used');
    EnrollMacPdo::$before = null;
    $t->check('host in use: replies db (got ' . json_encode($payload) . ')', $failed === $payload);
    $t->check('host in use: it stays with the other MAC', [$other => 1] === $macsOf($hostID('new-used')));
    $audit = $pdo->query('SELECT `alOutcome`, `alText`, `alSubjectID` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')
        ->fetch(\PDO::FETCH_NUM);
    $t->check(
        'host in use: the audit row says so (got ' . json_encode($audit) . ')',
        'failed' === $audit[0] && $hostID('new-used') === (int)$audit[2]
            && 'host name or MAC taken; the host stays, it could not be removed safely' === $audit[1]
    );

    // The primary MAC of a new host waits for approval on B. No lookup by MAC
    // finds it, so the check-in is a new registration.
    $wait = $mac();
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($B, '$wait', 1)");
    $bRows = $rows($B);
    $payload = $checkin([$wait, $mac()], 'new-wait');
    $t->check('new host, primary pending on B: replies db (got ' . json_encode($payload) . ')', $failed === $payload);
    $t->check('new host, primary pending on B: no host is left behind', 0 === $hostID('new-wait'));
    $t->check('new host, primary pending on B: B keeps its MACs', $bRows === $rows($B));
    $t->check('new host, primary pending on B: the audit row is failed', ['host.register', 'failed', 0] === $lastAudit());

    // The callers that refuse a taken MAC (the API, an import) do not read a
    // failed query as "free" either.
    $readFails();
    try {
        (new \FOG\Items\Host($E))->assertMacsFree([$b2], 'macs');
        $answer = 'free';
    } catch (\RuntimeException $e) {
        $answer = $e->getMessage();
    }
    EnrollMacPdo::$before = null;
    $t->check(
        "assertMacsFree(), failed read: refuses (got $answer)",
        'FOG could not check which hosts have these MAC addresses. Please try again.' === $answer
    );

    $t->finish();
}
