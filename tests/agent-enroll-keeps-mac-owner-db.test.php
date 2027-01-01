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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent enroll keeps the MAC owner: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/agent-enroll-db.php';
require_once __DIR__ . '/lib/boot-filter-input-fixture.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollBoot($db);
enrollForeignKeys($pdo);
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

// The additional MACs of two registered hosts. While they wait for approval
// they name no host, so this is a new computer.
$own = $mac();
$dockA = $mac();
$dockB = $mac();
$a = enrollMacHost($pdo, 'two-a', 0, [$mac(), $dockA]);
$b = enrollMacHost($pdo, 'two-b', 0, [$mac(), $dockB]);
$pdo->exec("UPDATE `hostMAC` SET `hmPending` = 1 WHERE `hmMAC` IN ('$dockA', '$dockB')");
$beforeA = $macsOf($a);
$beforeB = $macsOf($b);
list($poll, $fp) = enrollMacAgent('two-wait', [$own, $dockA, $dockB]);
$answer = $poll();
$t->check("two hosts, MACs that wait: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$t->check('two hosts, MACs that wait: each keeps its MAC', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));
$t->check('two hosts, MACs that wait: the new host has its own MAC as primary', [$own => 'primary'] === $macsOf($row($fp)[0] ?? 0));
$lines = $kept();
$t->check(
    'two hosts, MACs that wait: one log line names both MACs',
    1 === count($lines) && false !== strpos($lines[0], $dockA) && false !== strpos($lines[0], $dockB)
);
$poll();
$t->check('two hosts, MACs that wait: the later poll moves nothing', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));

// Approved, they tie between the two hosts (#4506). An administrator decides,
// also when one MAC is free. Both hosts were deployed just now, so the deploy
// window is open, and the agent has a valid token.
$pdo->exec("UPDATE `hostMAC` SET `hmPending` = 0 WHERE `hmMAC` IN ('$dockA', '$dockB')");
$hosts = $hostCount();
list($poll, $fp) = enrollMacAgent('two-docks', [$mac(), $dockA, $dockB], false, $token);
foreach (['first contact', 'later poll'] as $when) {
    $answer = $poll();
    $t->check("two hosts tie, $when: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("two hosts tie, $when: stored with no host", $conflict === $row($fp) && $hosts === $hostCount());
    $t->check("two hosts tie, $when: each keeps its MAC", $beforeA === $macsOf($a) && $beforeB === $macsOf($b));
    $t->check("two hosts tie, $when: the token is not spent", 5 === $tokenUses());
}

// The same with no MAC of its own.
list($poll, $fp) = enrollMacAgent('two-none', [$dockA, $dockB], false, $token);
$answer = $poll();
$t->check("two hosts, none free: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
$answer = $poll();
$t->check("two hosts, none free: the later poll is the same (got: $answer)", $waiting('identity-conflict') === $answer);
$t->check('two hosts, none free: stored with no host', $conflict === $row($fp));
$t->check('two hosts, none free: each keeps its MAC', $beforeA === $macsOf($a) && $beforeB === $macsOf($b));
$t->check('two hosts, none free: the token is not spent', 5 === $tokenUses());

// A pending host never settles a tie (#4506). Anybody can make one with the
// public route, here with the serial of the next request. An agent with the
// directory feature has a resolver that accepts pending hosts.
foreach (['a tie' => 1, 'most of the MACs' => 2] as $what => $count) {
    foreach (['old' => false, 'dir' => true] as $path => $feature) {
        $name = "made-$path-$count";
        $sent = 1 === $count ? [$mac()] : [$mac(), $mac()];
        list($poll, $fp) = enrollMacAgent($name, $sent, $feature);
        $poll();
        $made = (int)($row($fp)[0] ?? 0);
        $sent[] = $mac();
        enrollMacHost($pdo, "reg-$path-$count", 0, [$sent[$count]]);
        if ($feature || 1 === $count) {
            list($poll, $fp) = enrollMacAgent($name, $sent, $feature, $token);
            foreach (['first contact', 'later poll'] as $when) {
                $answer = $poll();
                $t->check("$path, pending host, $what, $when: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
                $t->check("$path, pending host, $what, $when: stored with no host", $made > 0 && $conflict === $row($fp));
                $t->check("$path, pending host, $what, $when: the token is not spent", 5 === $tokenUses());
            }
        }
        // Approved by an administrator, the same host settles it.
        $pdo->exec("UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = $made");
        list($poll, $fp) = enrollMacAgent($name, $sent, $feature);
        $answer = $poll();
        $t->check("$path, registered host, $what: it is the answer (got: $answer)", $waiting('known-host-no-agent') === $answer);
        $t->check("$path, registered host, $what: stored with it", [$made, 'known-host-no-agent', 'pending'] === $row($fp));
    }
}

// Not a tie: the stored serial of the registered host proves that it is another
// machine, so its MAC is on a shared adapter (forum 18319). The pending host
// that the hardware names is the answer, never the registered one.
$sent = [$mac(), $mac()];
list($poll, $fp) = enrollMacAgent('shared-dir', [$sent[0]], true);
$poll();
$made = (int)($row($fp)[0] ?? 0);
$other = enrollMacHost($pdo, 'shared-owner', 0, [$sent[1]]);
$pdo->exec("INSERT INTO `inventory` (`iHostID`, `iSysserial`) VALUES ($other, 'SER-another')");
list($poll, $fp) = enrollMacAgent('shared-dir', $sent, true);
foreach (['first contact', 'later poll'] as $when) {
    $answer = $poll();
    $t->check("dir, shared adapter, $when: pending for a known host (got: $answer)", $waiting('known-host-no-agent') === $answer);
    $t->check("dir, shared adapter, $when: bound to the pending host", $made > 0 && [$made, 'known-host-no-agent', 'pending'] === $row($fp));
    $t->check(
        "dir, shared adapter, $when: no MAC moves",
        [$sent[0] => 'primary'] === $macsOf($made) && [$sent[1] => 'primary'] === $macsOf($other)
    );
}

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

// The agent with the feature matches pending hosts too (#4509). A MAC alone
// names no pending host for it: the request waits for an admin. This server
// has no signer, so an approval that gets past the checks ends there: it takes
// a use of the token and gives it back (#4569), and approve() answers 503.
$token2 = 'tok-4509-' . bin2hex(random_bytes(8));
$pdo->prepare('INSERT INTO `agentEnrollToken` (`atName`, `atHash`, `atUses`) VALUES (?, ?, 9)')
    ->execute(['zz-4509', hash('sha256', $token2)]);
// A trigger counts the uses that were taken.
$pdo->exec('CREATE TABLE `zzTaken` (`id` INT AUTO_INCREMENT PRIMARY KEY)');
$pdo->exec(
    'CREATE TRIGGER `zz_taken` AFTER UPDATE ON `agentEnrollToken` FOR EACH ROW BEGIN '
    . "IF NEW.`atName` = 'zz-4509' AND NEW.`atUses` < OLD.`atUses` THEN INSERT INTO `zzTaken` VALUES (NULL); END IF; END"
);
$spent = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `zzTaken`')->fetchColumn();
};
$approve = static function ($fingerprint) use ($pdo) {
    $q = $pdo->prepare('SELECT `aeID` FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $q->execute([$fingerprint]);
    try {
        \FOG\Agent\Enrollment::approve((int)$q->fetchColumn(), 'admin');
    } catch (\RuntimeException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }

    return 'approved';
};
$signer = '503 agent certificate issuance is not configured';
$noSigner = '503 ' . json_encode(['status' => 'error', 'reason' => 'signing']);
$blank = static function (array $macs) {
    return ['identity' => ['system_uuid' => '', 'system_serial' => '', 'macs' => $macs]];
};

foreach (['approved' => 'the token', 'deleted' => 'the deploy window'] as $end => $path) {
    $own = $mac();
    $dock = $mac();
    $pending = enrollMacHost($pdo, "dir-$end", 1, [$mac(), $dock]);
    $before = $macsOf($pending);
    $hosts = $hostCount();
    list($poll, $fp) = enrollMacAgent("dir-pend-$end", [$own, $dock], true, 'approved' === $end ? $token2 : '');
    foreach (['first contact', 'a later poll'] as $when) {
        $answer = $poll();
        $t->check("dir, pending host by MAC, $path, $when: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
        $t->check("dir, pending host by MAC, $path, $when: stored with no host", $conflict === $row($fp));
    }
    $t->check(
        "dir, pending host by MAC, $path: nothing spent, moved or made",
        0 === $spent() && $before === $macsOf($pending) && $hosts === $hostCount()
    );
    $answer = $approve($fp);
    $t->check("dir, pending host by MAC, $path: Approve has no host yet (got: $answer)", '409 enrollment is not bound to a host' === $answer);
    // The admin decides about the host. Then the owner of the agent gets on.
    $pdo->exec(
        'approved' === $end
        ? "UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = $pending"
        : "DELETE FROM `hosts` WHERE `hostID` = $pending"
    );
    $answer = $poll();
    $t->check("dir, the host is $end: still a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
    $stored = $row($fp);
    $t->check(
        "dir, the host is $end: the request has a host, got " . json_encode($stored),
        'approved' === $end
            ? [$pending, 'identity-conflict', 'pending'] === $stored
            : $stored[0] > $pending && [$own => 'primary', $dock => 'additional'] === $macsOf($stored[0])
    );
    $answer = $poll();
    $t->check("dir, the host is $end: nothing approves it alone (got: $answer)", $waiting('identity-conflict') === $answer && 0 === $spent());
    $answer = $approve($fp);
    $t->check("dir, the host is $end: an admin can approve it (got: $answer)", $signer === $answer);
}

// A boot request has no login. It writes no identity to a pending host, so it
// cannot make a match there.
$boot = static function ($mac, array $post) {
    $GLOBALS['filter_input_fixture'] = [INPUT_GET => [], INPUT_POST => $post];
    \FOG\Base\FOGCore::getHostItem(false, false, true, false, false, $mac);
    $record = new \ReflectionMethod(\FOG\Boot\IpxeBootMenu::class, '_recordBootIdentifiers');
    $record->setAccessible(true);
    $record->invoke(null);
    $GLOBALS['filter_input_fixture'] = [INPUT_GET => [], INPUT_POST => []];
};
$stored = static function ($hostID) use ($pdo) {
    return $pdo->query("SELECT `iSystemUUID`, `iSysserial` FROM `inventory` WHERE `iHostID` = $hostID")->fetchAll(\PDO::FETCH_NUM);
};
$uuids = ['4c4c4544-0031-4a10-8052-b4c04f4a3101', '4c4c4544-0031-4a10-8052-b4c04f4a3102'];
foreach (['no inventory' => [], 'an inventory' => [[$uuids[0], 'SER-owner']]] as $has => $was) {
    $name = 'dir-boot-' . count($was);
    $macs = [$mac()];
    $pending = enrollMacHost($pdo, "$name-host", 1, $macs);
    foreach ($was as $values) {
        $pdo->prepare("INSERT INTO `inventory` (`iHostID`, `iSystemUUID`, `iSysserial`) VALUES ($pending, ?, ?)")->execute($values);
    }
    // With an inventory, its serial: without it a new UUID is refused already.
    $report = ['sysuuid' => $uuids[1], 'sysserial' => $was ? 'SER-owner' : "SER-$name"];
    $boot($macs[0], $report);
    $t->check("boot, pending host with $has: nothing written, got " . json_encode($stored($pending)), $was === $stored($pending));
    list($poll, $fp) = enrollMacAgent($name, $macs, true, $token2);
    $identity = ['identity' => ['system_uuid' => $uuids[1], 'system_serial' => $was ? '' : "SER-$name", 'macs' => $macs]];
    $answer = $poll($identity);
    $t->check("boot, pending host with $has: the agent waits for an admin (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("boot, pending host with $has: nothing bound or spent", $conflict === $row($fp) && 0 === $spent());
    $pdo->exec("UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = $pending");
    $boot($macs[0], $report);
    $t->check("boot, approved host with $has: the UUID is written", $uuids[1] === ($stored($pending)[0][0] ?? ''));
    $pdo->exec("DELETE FROM `inventory` WHERE `iHostID` = $pending");
}

// A pending host that has the hardware identity, which an enroll request gave
// it when it made the host: the match stays, and so do the automatic approvals.
$macs = [$mac()];
$pending = enrollMacHost($pdo, 'dir-hw', 1, $macs);
$pdo->exec("INSERT INTO `inventory` (`iHostID`, `iSysserial`) VALUES ($pending, 'SER-dir-hw-t'), (" . enrollMacHost($pdo, 'dir-hw-2', 1, []) . ", 'SER-dir-hw-d')");
list($poll, $fp) = enrollMacAgent('dir-hw-t', $macs, true, $token2);
$answer = $poll();
$t->check("dir, pending host by hardware: the token approves (got: $answer)", $noSigner === $answer && 1 === $spent());
$t->check('dir, pending host by hardware: bound to it', [$pending, 'known-host-no-agent', 'pending'] === $row($fp));
list($poll) = enrollMacAgent('dir-hw-d', [$mac()], true);
$answer = $poll();
$t->check("dir, pending host by hardware: the deploy window approves (got: $answer)", $noSigner === $answer);

// The agent's own pending host. A machine with no usable hardware identity
// finds it by the MAC only, on each later poll.
$macs = [$mac()];
list($poll, $fp) = enrollMacAgent('dir-own', $macs, true);
$answer = $poll($blank($macs));
$t->check("dir, own host: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$bound = $row($fp);
$t->check('dir, own host: it has the MAC', $macs === array_keys($macsOf($bound[0] ?? 0)));
$answer = $poll($blank($macs));
$t->check("dir, own host: the later poll is the same (got: $answer)", $waiting('unknown-host') === $answer && $bound === $row($fp));
$answer = $approve($fp);
$t->check("dir, own host: an admin can approve it (got: $answer)", $signer === $answer);
$answer = $poll($blank($macs) + ['token' => $token2]);
$t->check("dir, own host: a token approves it later (got: $answer)", $noSigner === $answer && 2 === $spent());
$macs2 = [$mac()];
list($poll2) = enrollMacAgent('dir-own-token', $macs2, true, $token2);
$answer = $poll2($blank($macs2));
$t->check("dir, own host: a token approves it at first contact (got: $answer)", $noSigner === $answer && 3 === $spent());

// The same machine with a new key, before anyone approved the host.
list($poll, $fp) = enrollMacAgent('dir-new-key', $macs, true, $token2);
$answer = $poll($blank($macs));
$t->check("dir, new key: a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer && $conflict === $row($fp));
$pdo->exec("UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = {$bound[0]}");
$poll($blank($macs));
$t->check('dir, new key: bound when the admin approved the host', [$bound[0], 'identity-conflict', 'pending'] === $row($fp));
$answer = $approve($fp);
$t->check("dir, new key: an admin can approve it (got: $answer)", $signer === $answer && 3 === $spent());

// A request that an older version bound to a pending host by the MAC alone.
foreach (['known-host-no-agent', 'rebind', 'new-seat'] as $i => $reason) {
    $macs = [$mac()];
    $pending = enrollMacHost($pdo, "dir-old-$i", 1, $macs);
    list($poll, $fp) = enrollMacAgent("dir-old-agent-$i", $macs, true, $token2);
    $poll();
    $pdo->prepare('UPDATE `agentEnrollment` SET `aeHostID` = ?, `aeReason` = ? WHERE `aeFingerprint` = ?')
        ->execute([$pending, $reason, $fp]);
    $answer = $poll();
    $t->check("dir, bound before, $reason: now a pending conflict (got: $answer)", $waiting('identity-conflict') === $answer);
    $t->check("dir, bound before, $reason: nothing spent, the host stays", 3 === $spent() && [$pending, 'identity-conflict', 'pending'] === $row($fp));
    $answer = $approve($fp);
    $t->check("dir, bound before, $reason: an admin can approve it (got: $answer)", $signer === $answer);
}
$t->check(
    'dir: no certificate went out, so each use came back',
    9 === (int)$pdo->query("SELECT `atUses` FROM `agentEnrollToken` WHERE `atName` = 'zz-4509'")->fetchColumn()
);
$kept();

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

// The FOG client of the same computer checks in at the same time: it finds the
// new host by its name, stores the MAC there as pending, and is told that it
// is registered (#4508).
$only = $mac();
$hosts = $hostCount();
$newest = static function () use ($pdo) {
    return (int)$pdo->query('SELECT MAX(`hostID`) FROM `hosts`')->fetchColumn();
};
list($poll, $fp) = enrollMacAgent('race-client', [$only]);
EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', static function () use ($pdo, $newest, $only) {
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$newest()}, '$only', 1)");
}];
$answer = $poll();
EnrollMacPdo::$before = null;
$t->check("race with the client: pending as an unknown host (got: $answer)", $waiting('unknown-host') === $answer);
$t->check('race with the client: the host stays', $hosts + 1 === $hostCount() && $newest() === ($row($fp)[0] ?? 0));
$t->check('race with the client: it has the MAC as primary', [$only => 'primary'] === $macsOf($newest()));
$t->check(
    'race with the client: the MAC is approved',
    0 === (int)$pdo->query("SELECT `hmPending` FROM `hostMAC` WHERE `hmMAC` = '$only'")->fetchColumn()
);
// The same, but this request loses its MAC to another host.
list($only, $other) = [$mac(), $mac()];
$hosts = $hostCount();
list($poll, $fp) = enrollMacAgent('race-used', [$only]);
EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', static function () use ($pdo, $newest, $rival, $only, $other) {
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '$only')");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$newest()}, '$other', 1)");
}];
$answer = $poll();
EnrollMacPdo::$before = null;
$t->check("host in use: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
$t->check('host in use: it stays with the MAC of the client', $hosts + 1 === $hostCount() && [$other] === array_keys($macsOf($newest())));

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

// Two first contacts with one key at the same time, when the lock of the key
// did not hold the other one back. It stores its host and its row first,
// before this one reads the owners or just before it writes its own row.
// tests/agent-enroll-key-lock-db.test.php has the lock.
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

// A value that does not fit its column is cut and stored once, so the next
// request is a poll. A row that did not store made each repeat a first
// contact, which waits for the lock of the key.
$long = str_repeat('a', 300);
foreach ([
    'hostname' => ['hostname', $long, 'aeHostname', str_repeat('a', 191)],
    'multibyte hostname' => ['hostname', str_repeat("\u{e9}", 300), 'aeHostname', str_repeat("\u{e9}", 191)],
    'hostname with an emoji' => ['hostname', "pc\u{1f600}-7", 'aeHostname', 'pc-7'],
    'os' => ['os', $long, 'aeOS', str_repeat('a', 20)],
    'arch' => ['arch', $long, 'aeArch', str_repeat('a', 20)],
    'agent version' => ['agent_version', 'v' . $long, 'aeAgentVersion', str_repeat('a', 50)],
    'agent version with two v' => ['agent_version', 'vv1.2', 'aeAgentVersion', 'v1.2'],
] as $what => list($field, $value, $column, $want)) {
    list($poll, $fp) = enrollMacAgent('wide-' . strlen($what), [$mac()]);
    $hosts = $hostCount();
    $answer = $poll([$field => $value]);
    $t->check("wide $what: pending (got: $answer)", $waiting('unknown-host') === $answer);
    $stored = $whole($fp);
    $t->check("wide $what: stored once, cut to the column", [$want] === array_column($stored, $column));
    $answer = $poll([$field => $value]);
    $t->check("wide $what: the next request is a poll (got: $answer)", $waiting('unknown-host') === $answer);
    $t->check("wide $what: one host", $hosts + 1 === $hostCount());
}
// A CSR or an identity that its column cannot hold has no useful cut: a plain refusal,
// before the lock and before a host is made.
list(, , $body) = enrollMacAgent('big', []);
foreach ([
    'CSR' => [['csr_pem' => str_repeat("x\n", 40000) . $body['csr_pem']], '400 {"status":"error","reason":"csr"}'],
    'CSR, emoji before' => [['csr_pem' => "\u{1f600}\n" . $body['csr_pem']], '400 {"status":"error","reason":"csr"}'],
    'CSR, emoji after' => [['csr_pem' => $body['csr_pem'] . "\u{1f600}\n"], '400 {"status":"error","reason":"csr"}'],
    'identity' => [['identity' => ['system_serial' => str_repeat('a', 70000), 'macs' => [$mac()]]], '400 identity_request_invalid'],
    'identity that does not encode' => [['identity' => ['system_serial' => INF, 'macs' => [$mac()]]], '400 identity_request_invalid'],
] as $what => list($more, $want)) {
    list($poll, $fp) = enrollMacAgent('big-' . strlen($what), []);
    if (isset($more['csr_pem'])) {
        $fp = \FOG\Agent\Enrollment::fingerprint($more['csr_pem']);
        $t->check("$what: OpenSSL reads the CSR", null !== $fp);
    }
    $locked = false;
    EnrollMacPdo::$before = ['/GET_LOCK/', static function () use (&$locked) {
        $locked = true;
    }];
    $hosts = $hostCount();
    $answer = $poll($more);
    EnrollMacPdo::$before = null;
    $t->check("$what: does not fit, refused (got: $answer)", $want === $answer);
    $t->check("$what: no lock, no host, no request", !$locked && $hosts === $hostCount() && [] === $whole((string)$fp));
}

// A temporary maintenance host (#3146) reserves a MAC after the owners were
// read. The MAC lock of the first write is the next statement that can show it.
$reserve = static function ($name, $mac) use ($pdo) {
    $id = enrollMacHost($pdo, $name, 0, [$mac]);
    $pdo->exec("UPDATE `hosts` SET `hostMaintenanceOnly` = 1 WHERE `hostID` = $id");

    return $id;
};
$macLock = '/GET_LOCK\(:name, 5\)/';
$binned = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `deletedObjects`')->fetchColumn();
};
foreach (['old' => false, 'dir' => true] as $path => $feature) {
    // An additional MAC, after the first one was free: it is left out.
    $sent = [$mac(), $mac(), $mac()];
    $temp = 0;
    list($poll, $fp) = enrollMacAgent("res-$path", $sent, $feature);
    $kept();
    EnrollMacPdo::$before = [$macLock, static function () use ($reserve, $sent, $path, &$temp) {
        $temp = $reserve("tmp-$path", $sent[1]);
    }];
    $answer = $poll();
    EnrollMacPdo::$before = null;
    $lines = $kept();
    // The directory identity names two hosts while the reservation lasts, so
    // guardDirectoryIdentity() answers "ask again" for the stored row.
    $want = $feature ? '409 enrollment_identity_unresolved' : $waiting('unknown-host');
    $t->check("$path, an additional MAC reserved: the answer (got: $answer)", $want === $answer);
    $t->check("$path, an additional MAC reserved: the request waits", ['unknown-host', 'pending'] === array_slice((array)$row($fp), 1));
    $t->check(
        "$path, an additional MAC reserved: the new host has the others",
        [$sent[0] => 'primary', $sent[2] => 'additional'] === $macsOf($row($fp)[0] ?? 0)
    );
    $t->check("$path, an additional MAC reserved: the reservation stays", [$sent[1] => 'primary'] === $macsOf($temp));
    $t->check(
        "$path, an additional MAC reserved: one log line names it",
        1 === count($lines) && false !== strpos($lines[0], 'another host holds them: ' . $sent[1])
    );
    // The first MAC, or any MAC before the owners are read: refused, and
    // nothing is stored, so the next request gets the complete host.
    foreach ([
        'one MAC, owner read' => [1, 0, '/SELECT `hmMAC` FROM `hostMAC`/'],
        'one MAC, first MAC lock' => [1, 0, $macLock],
        'first of three, owner read' => [3, 0, '/SELECT `hmMAC` FROM `hostMAC`/'],
        'second of three, owner read' => [3, 1, '/SELECT `hmMAC` FROM `hostMAC`/'],
        'first of three, first MAC lock' => [3, 0, $macLock],
    ] as $what => list($count, $at, $match)) {
        $sent = [];
        while (count($sent) < $count) {
            $sent[] = $mac();
        }
        $temp = 0;
        list($poll, $fp) = enrollMacAgent("rf-$path-" . $n, $sent, $feature, $token);
        EnrollMacPdo::$before = [$match, static function () use ($reserve, $sent, $at, $n, &$temp) {
            $temp = $reserve("tmp-rf-$n", $sent[$at]);
        }];
        $hosts = $hostCount();
        $bin = $binned();
        $uses = $tokenUses();
        $answer = $poll();
        EnrollMacPdo::$before = null;
        $t->check("$path, reserved, $what: try again (got: $answer)", '409 enrollment_host_save_failed' === $answer);
        $t->check("$path, reserved, $what: no request, and only the temporary host is new", $hosts + 1 === $hostCount() && null === $row($fp));
        $t->check("$path, reserved, $what: the token is not spent", $uses === $tokenUses());
        $t->check("$path, reserved, $what: the reservation stays", [$sent[$at] => 'primary'] === $macsOf($temp));
        $t->check("$path, reserved, $what: nothing goes to the recycle bin", $bin === $binned());
        $pdo->exec("DELETE FROM `hosts` WHERE `hostID` = $temp");
        // The token approves it now. This server has no signer, so it ends there.
        $answer = $poll();
        $t->check("$path, reserved, $what, ended: the token reaches the signer (got: $answer)", '503 {"status":"error","reason":"signing"}' === $answer);
        $all = array_fill_keys($sent, 'additional');
        $all[$sent[0]] = 'primary';
        $t->check("$path, reserved, $what, ended: the host has each MAC", $all === $macsOf($row($fp)[0] ?? 0));
        $pdo->exec("UPDATE `agentEnrollToken` SET `atUses` = 5 WHERE `atName` = 'zz-4507'");
    }
    $only = $mac();
    $reserve("tmp-only-$path", $only);
    list($poll, $fp) = enrollMacAgent("res-only-$path", [$only], $feature);
    // Reserved before the request: refused at the start, as before.
    $answer = $poll();
    $t->check(
        "$path, reserved before: refused at once (got: $answer)",
        '409 {"status":"conflict","reason":"firmware-maintenance"}' === $answer && null === $row($fp)
    );
}
// Another error of the MAC write is not taken for a reservation.
foreach ([503 => '503 not a reservation', 409 => '409 enrollment_host_save_failed'] as $code => $want) {
    list($poll, $fp) = enrollMacAgent("res-err-$code", [$mac(), $mac()]);
    EnrollMacPdo::$before = [$macLock, static function () use ($code) {
        throw new \RuntimeException('not a reservation', $code);
    }];
    $hosts = $hostCount();
    $answer = $poll();
    EnrollMacPdo::$before = null;
    $t->check("MAC write fails with $code: not swallowed (got: $answer)", $want === $answer);
    $t->check("MAC write fails with $code: no host and no request", $hosts === $hostCount() && null === $row($fp));
}

$t->finish();
