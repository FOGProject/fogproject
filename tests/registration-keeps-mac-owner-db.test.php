<?php
/**
 * An FOS registration never moves a MAC that another host has (#4508).
 *
 * THE BUG THIS GUARDS. A registration left out a MAC that another host has,
 * but the check and the write were two steps, and the write was an upsert that
 * moves a stored MAC. So a request in between lost its MAC, the primary one
 * included. A failed read of the owners said that each MAC is free, so the
 * write moved them too.
 *
 * Each MAC of a registration is a plain INSERT now (Host::keepMacOwners()).
 * A taken primary MAC refuses the registration and removes the new host.
 *
 * The removal has a limit of its own: another request can find the new host
 * by its name, store the same MAC there and answer `complete` to its computer.
 * Such a host stays, and a row on this host is not a MAC of another one.
 *
 * This runs the real private methods in process, through reflection, against
 * a real scratch database with the real foreign keys. A PDO subclass
 * (tests/lib/agent-enroll-db.php) fails one read, or runs the write of
 * another request, on its own connection, just before one statement.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * FOG_TEST_SERIAL: races two connections for the lock of a host; CPU load from tests running beside it makes the timing flaky.
 *
 * Usage: FOG_TEST_DSN=... php tests/registration-keeps-mac-owner-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registration keeps the MAC owner: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/agent-enroll-db.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollBoot($db);
enrollForeignKeys($pdo);
$setting = $pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)');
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

/** The MACs of a host: MAC => [primary, pending]. */
$macsOf = static function ($hostID) use ($pdo) {
    $q = $pdo->prepare('SELECT `hmMAC`, `hmPrimary`, `hmPending` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
    $q->execute([(int)$hostID]);
    $out = [];
    foreach ($q->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[$row[0]] = [(int)$row[1], (int)$row[2]];
    }

    return $out;
};
$hostCount = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hosts`')->fetchColumn();
};
$newest = static function () use ($pdo) {
    return (int)$pdo->query('SELECT MAX(`hostID`) FROM `hosts`')->fetchColumn();
};
/** The outcome and the text of the newest audit row. */
$lastAudit = static function () use ($pdo) {
    return $pdo->query('SELECT `alOutcome`, `alText` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')
        ->fetch(\PDO::FETCH_NUM);
};
$n = 0;
/** A MAC no other case uses. */
$mac = static function () use (&$n) {
    return sprintf('02:45:08:00:00:%02x', ++$n);
};
/** A Registration that has read the MACs of its request. */
$registration = static function (array $macs) {
    $reg = (new \ReflectionClass(\FOG\Boot\Registration::class))
        ->newInstanceWithoutConstructor();
    foreach (
        [
            'PriMAC' => $macs[0],
            'MACs' => array_slice($macs, 1),
            'macsimple' => str_replace(':', '', $macs[0]),
            'description' => 'test',
        ] as $prop => $value
    ) {
        $p = new \ReflectionProperty($reg, $prop);
        $p->setAccessible(true);
        $p->setValue($reg, $value);
    }

    return $reg;
};
/** Runs one private method and returns what the person at the computer reads. */
$register = static function ($method, array $macs) use ($registration) {
    $name = 'r' . substr(str_replace(':', '', $macs[0]), 4);
    // FOS posts these base64-encoded; stripAndDecode() undoes it.
    $_POST = array_map('base64_encode', ['host' => $name, 'sysserial' => $name]);
    \FOG\Audit\Audit::record(['type' => 'host.register', 'subjectType' => 'host']);
    // Each request starts with no host.
    FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
    $run = new \ReflectionMethod(\FOG\Boot\Registration::class, $method);
    $run->setAccessible(true);
    ob_start();
    try {
        $run->invoke($registration($macs));
    } catch (\Throwable $e) {
        echo 'THREW: ' . $e->getMessage();
    }

    return ob_get_clean();
};
/** The write of another request, before the next statement that matches. */
$rivalStores = static function ($match, $hostID, $mac) use ($pdo) {
    EnrollMacPdo::$before = [$match, static function () use ($pdo, $hostID, $mac) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($hostID, '$mac', 1)");
    }];
};
$readFails = static function ($match) {
    EnrollMacPdo::$before = [$match, static function () {
        throw new \PDOException('SQLSTATE[HY000]: refused by the test');
    }];
};
$insert = '/INSERT INTO `hostMAC`/';
$done = 'Done, without imaging!';
$taken = 'Registration stopped: another host has the MAC address of this computer.';
$stays = ' The new host stays, because FOG could not remove it safely. Check it in the host list.';
$rival = enrollMacHost($pdo, 'rival', 0, [$mac()]);

foreach (['_quickReg', '_quickRegAuto', '_fullReg'] as $method) {
    // The normal case: the first MAC is the primary one.
    $macs = [$mac(), $mac()];
    $out = $register($method, $macs);
    $t->check("$method, all free: registers (got: $out)", $done === $out);
    $t->check("$method, all free: has both MACs", [$macs[0] => [1, 0], $macs[1] => [0, 0]] === $macsOf($newest()));

    // Another request stores the primary MAC just before this one does.
    $macs = [$mac(), $mac()];
    $hosts = $hostCount();
    $rivalStores($insert, $rival, $macs[0]);
    $out = $register($method, $macs);
    EnrollMacPdo::$before = null;
    $t->check("$method, race for the primary: refused (got: $out)", $taken === $out);
    $t->check("$method, race for the primary: the other host keeps it", isset($macsOf($rival)[$macs[0]]));
    $t->check("$method, race for the primary: no host is left behind", $hosts === $hostCount());
    $t->check("$method, race for the primary: the audit row says so", ['failed', 'primary MAC in use'] === $lastAudit());

    // Another request stores the additional MAC after the read of the owners.
    $macs = [$mac(), $mac(), $mac()];
    $seen = 0;
    $race = static function () use (&$race, &$seen, $insert, $pdo, $rival, $macs) {
        // The first write is the primary MAC; the second comes after the read.
        if (++$seen < 2) {
            EnrollMacPdo::$before = [$insert, $race];
            return;
        }
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '{$macs[1]}')");
    };
    EnrollMacPdo::$before = [$insert, $race];
    $out = $register($method, $macs);
    EnrollMacPdo::$before = null;
    $t->check("$method, race for another MAC: registers (got: $out)", $done === $out);
    $t->check("$method, race for another MAC: the other host keeps it", isset($macsOf($rival)[$macs[1]]));
    $t->check(
        "$method, race for another MAC: the new host has the others",
        [$macs[0] => [1, 0], $macs[2] => [0, 0]] === $macsOf($newest())
    );

    // Another host has the second MAC.
    $macs = [$mac(), $mac()];
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '{$macs[1]}', 1)");
    $before = $macsOf($rival);
    $out = $register($method, $macs);
    $t->check("$method, second MAC held: registers (got: $out)", $done === $out);
    $t->check("$method, second MAC held: with its own MAC only", [$macs[0] => [1, 0]] === $macsOf($newest()));
    $t->check("$method, second MAC held: the other host keeps it", $before === $macsOf($rival));

    // Two registrations of one computer at once. The other one finds the new
    // host by its name, stores the primary MAC there for an admin to approve,
    // and answers `complete`.
    $macs = [$mac(), $mac()];
    $hosts = $hostCount();
    EnrollMacPdo::$before = [$insert, static function () use ($pdo, $newest, $macs) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$newest()}, '{$macs[0]}', 1)");
    }];
    $out = $register($method, $macs);
    EnrollMacPdo::$before = null;
    $t->check("$method, one computer twice: registers (got: $out)", $done === $out);
    $t->check("$method, one computer twice: one host", $hosts + 1 === $hostCount());
    $t->check(
        "$method, one computer twice: the MAC is primary and approved",
        [$macs[0] => [1, 0], $macs[1] => [0, 0]] === $macsOf($newest())
    );

    // Another host takes the primary MAC, and a request that found the new
    // host by its name stores a row for it. The host is not this one's alone.
    foreach (
        [
            'a MAC' => "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES (%d, '%s', 1)",
            'an inventory' => 'INSERT INTO `inventory` (`iHostID`) VALUES (%d)',
            'a task' => 'INSERT INTO `tasks` (`taskHostID`, `taskStateID`, `taskTypeID`) VALUES (%d, 1, 1)',
            'a group' => 'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (%d, 7)',
        ] as $what => $sql
    ) {
        $macs = [$mac()];
        $other = $mac();
        $hosts = $hostCount();
        EnrollMacPdo::$before = [$insert, static function () use ($pdo, $newest, $rival, $macs, $sql, $other) {
            $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '{$macs[0]}')");
            $pdo->exec(sprintf($sql, $newest(), $other));
        }];
        $out = $register($method, $macs);
        EnrollMacPdo::$before = null;
        $t->check("$method, $what of another request: the person reads it (got: $out)", $taken . $stays === $out);
        $t->check("$method, $what of another request: the host stays", $hosts + 1 === $hostCount());
        $t->check("$method, $what of another request: the audit row is failed", ['failed', 'primary MAC in use'] === $lastAudit());
        $t->check(
            "$method, $what of another request: the audit row names the host",
            $newest() === (int)$pdo->query('SELECT `alSubjectID` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')->fetchColumn()
        );
    }

    // Another host has the primary MAC as a pending one: seen before a host
    // is made. Then the same with a failed read of that owner.
    $held = $mac();
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '$held', 1)");
    $before = $macsOf($rival);
    $hosts = $hostCount();
    foreach (['known' => null, 'not read' => '/^\s*SELECT `hostMAC`\.\*/'] as $case => $match) {
        if (null !== $match) {
            $readFails($match);
        }
        $out = $register($method, [$held]);
        $fired = null === EnrollMacPdo::$before;
        EnrollMacPdo::$before = null;
        $t->check("$method, primary held, $case: refused (got: $out)", $fired && $taken === $out);
        $t->check("$method, primary held, $case: the owner keeps it", $before === $macsOf($rival));
        $t->check("$method, primary held, $case: no host is made", $hosts === $hostCount());
        $t->check("$method, primary held, $case: the audit row says so", ['failed', 'primary MAC in use'] === $lastAudit());
    }

    // The write of an additional MAC fails: the host does not stay.
    $macs = [$mac(), $mac()];
    $hosts = $hostCount();
    $pdo->exec(
        'CREATE TRIGGER `fog_test_refuse_other` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
        . "BEGIN IF NEW.`hmPrimary` = 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
    );
    $out = $register($method, $macs);
    $pdo->exec('DROP TRIGGER `fog_test_refuse_other`');
    $t->check("$method, failed write: says so (got: $out)", 'A MAC address could not be stored.' === $out);
    $t->check("$method, failed write: no host is left behind", $hosts === $hostCount());
}

// Enforce mode: the firmware names a host, and its new MACs are attached.
$attach = static function ($hostID, array $macs) use ($registration) {
    $run = new \ReflectionMethod(\FOG\Boot\Registration::class, '_smbiosOutcome');
    $run->setAccessible(true);
    try {
        return $run->invoke($registration($macs), 'enforce', ['sysserial' => 'SER-1'], $hostID, 0);
    } catch (\Throwable $e) {
        return 'THREW: ' . $e->getMessage();
    }
};
$own = $mac();
$known = enrollMacHost($pdo, 'known', 0, [$own]);

$macs = [$mac(), $mac()];
$rivalStores($insert, $rival, $macs[0]);
$out = $attach($known, $macs);
EnrollMacPdo::$before = null;
$t->check("attach, race: still attaches (got: $out)", 'attach' === $out);
$t->check('attach, race: the other host keeps its MAC', isset($macsOf($rival)[$macs[0]]));
$t->check('attach, race: the free MAC is attached', [$own => [1, 0], $macs[1] => [0, 0]] === $macsOf($known));
$t->check(
    'attach, race: the audit row names only what was attached',
    ['allowed', 'firmware identity: attached ' . $macs[1]] === $lastAudit()
);

$held = $mac();
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '$held', 1)");
$beforeRival = $macsOf($rival);
$beforeKnown = $macsOf($known);
$out = $attach($known, [$held]);
$t->check("attach, MAC held: answered as known (got: $out)", 'attach' === $out);
$t->check('attach, MAC held: nothing moved', $beforeRival === $macsOf($rival) && $beforeKnown === $macsOf($known));
$t->check(
    'attach, MAC held: the audit row says so',
    ['allowed', 'firmware identity: attached none (a host already has every MAC)'] === $lastAudit()
);

// Its own MAC that waits for an admin: it stays pending, and the approval
// that comes later still works.
$wait = $mac();
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($known, '$wait', 1)");
$before = $macsOf($known);
$out = $attach($known, [$wait]);
$t->check("attach, own pending MAC: answered as known (got: $out)", 'attach' === $out);
$t->check('attach, own pending MAC: nothing changes', $before === $macsOf($known));
(new \FOG\Managers\MACAddressAssociationManager())->update(['mac' => $wait], '', ['pending' => '0']);
$t->check('attach, own pending MAC: an admin can approve it', [0, 0] === $macsOf($known)[$wait]);

// An admin still moves a MAC on purpose: without keepMacOwners() the write
// is the one it was.
(new \FOG\Items\Host($known))->addMAC([$held]);
$t->check('control: addMAC() of an admin moves the MAC', isset($macsOf($known)[$held]) && !isset($macsOf($rival)[$held]));

// removeHalfMade() against a request that stores a MAC of the same host at the
// same time, in a process of its own. It comes after the look at the rows, so
// it waits for the lock of the host, and then the host is gone: it cannot say
// `complete`. No request ends as the victim of a deadlock.
$Half = (new \FOG\Items\Host())
    ->set('name', 'half-made')
    ->addPriMAC($mac())
    ->keepMacOwners()
    ->plainInsert();
$Half->save();
$halfID = (int)$Half->get('id');
$late = $mac();
$child = null;
$pipes = [];
$waited = false;
EnrollMacPdo::$before = ['/DELETE FROM `hosts`/', static function () use ($pdo, $db, $halfID, $late, &$child, &$pipes, &$waited) {
    $code = '$u = getenv("FOG_TEST_USER"); $p = getenv("FOG_TEST_PASS");'
        . '$d = new PDO($argv[1], false === $u ? "root" : $u, false === $p ? "" : $p, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        . 'try { $d->exec($argv[2]); echo "stored"; } catch (PDOException $e) { echo $e->errorInfo[1]; }';
    $child = proc_open(
        [
            PHP_BINARY,
            '-r',
            $code,
            directoryTestDsn($db),
            "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($halfID, '$late', 1)"
        ],
        [1 => ['pipe', 'w']],
        $pipes
    );
    // Until the server shows that the INSERT runs, and so waits.
    for ($i = 0; $i < 100 && !$waited; $i++) {
        usleep(100000);
        $q = $pdo->prepare(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `DB` = ? AND `INFO` LIKE ?'
        );
        $q->execute([$db, "INSERT INTO `hostMAC`%$late%"]);
        $waited = (int)$q->fetchColumn() > 0;
    }
}];
$gone = $Half->removeHalfMade();
EnrollMacPdo::$before = null;
$said = $child ? stream_get_contents($pipes[1]) : 'no child';
if ($child) {
    fclose($pipes[1]);
    proc_close($child);
}
$t->check('removal and a late MAC: the late one waits', $waited);
$t->check("removal and a late MAC: it is refused, the host is gone (got: $said)", '1452' === $said);
$t->check('removal and a late MAC: the host is removed', $gone && 0 === (int)$Half->get('id'));
$t->check(
    'removal and a late MAC: no row is left',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostID` = $halfID")->fetchColumn()
        && [] === $macsOf($halfID)
);

$t->finish();
