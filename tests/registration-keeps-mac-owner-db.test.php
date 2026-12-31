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
 * A taken primary MAC refuses the registration and removes the new host. A
 * failed read of the owners does the same.
 *
 * This runs the real private methods in process, through reflection, against
 * a real scratch database with the real foreign keys. A PDO subclass
 * (tests/lib/agent-enroll-db.php) fails one read, or runs the write of
 * another request, on its own connection, just before one statement.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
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
$ownersRead = '/FROM `hostMAC` .* AND `hmHostID` <> :id/';
$done = 'Done, without imaging!';
$taken = 'Registration stopped: another host has the MAC address of this computer.';
$unread = 'FOG could not check which hosts have these MAC addresses. Please try again.';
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

    // The read of the owners fails while another host has the second MAC.
    $macs = [$mac(), $mac()];
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '{$macs[1]}', 1)");
    $before = $macsOf($rival);
    $hosts = $hostCount();
    $readFails($ownersRead);
    $out = $register($method, $macs);
    EnrollMacPdo::$before = null;
    $t->check("$method, failed read: asks to try again (got: $out)", $unread === $out);
    $t->check("$method, failed read: nothing moved", $before === $macsOf($rival));
    $t->check("$method, failed read: no host is left behind", $hosts === $hostCount());
    $t->check("$method, failed read: the audit row says so", ['failed', 'MAC insert failed'] === $lastAudit());
    $out = $register($method, $macs);
    $t->check("$method, failed read: the next try registers (got: $out)", $done === $out);
    $t->check("$method, failed read: with its own MAC only", [$macs[0] => [1, 0]] === $macsOf($newest()));
    $t->check("$method, failed read: the other host keeps its pending MAC", $before === $macsOf($rival));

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
$readFails($ownersRead);
$out = $attach($known, [$held]);
EnrollMacPdo::$before = null;
$t->check("attach, failed read: asks to try again (got: $out)", 'THREW: ' . $unread === $out);
$t->check('attach, failed read: nothing moved', $beforeRival === $macsOf($rival) && $beforeKnown === $macsOf($known));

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

$t->finish();
