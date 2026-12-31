<?php
/**
 * The hosts of a tie and their MACs do not change between the check of the
 * selected host and the binding of the agent (#4510).
 *
 * THE RISK. The server works out which hosts tie, and then signs a
 * certificate for the selected one. A MAC that moves in between, or a host
 * that is deleted, would give the key of the agent to a host that the check
 * did not pass.
 *
 * A second connection writes just before a statement of the approval: before
 * the locks, the approval sees the change and refuses; after the locks, the
 * write waits and times out.
 *
 * Needs FOG_TEST_DSN. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/select-tied-host-lock-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\Enrollment;
use FOG\Items\AgentEnrollment;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP select tied host locks: FOG_TEST_DSN not set\n";
    exit(0);
}

$work = sys_get_temp_dir() . '/fog-select-lock-' . bin2hex(random_bytes(8));
if (!mkdir($work . '/bin', 0700, true) || !mkdir($work . '/base/nodecert-staging', 0700, true)) {
    echo "FAIL: no work directory\n";
    exit(1);
}
define('FOG_BASE_DIR', $work . '/base');

require_once __DIR__ . '/lib/agent-enroll-db.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollForeignKeys($pdo);
enrollBoot($db);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

register_shutdown_function(static function () use ($work) {
    foreach (
        new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $path
    ) {
        $path->isDir() ? rmdir((string)$path) : unlink((string)$path);
    }
    rmdir($work);
});
// The signer: it writes a certificate and runs nothing.
file_put_contents($work . '/bin/sudo', "#!/bin/sh\nprintf test-leaf > '$work/base/nodecert-staging/'\"\$4\".pem\n");
chmod($work . '/bin/sudo', 0700);
putenv('PATH=' . $work . '/bin:' . getenv('PATH'));

$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$count = 0;
/**
 * A tie of two new hosts and its request, approved for the first host.
 *
 * @param string|null $pattern the statement of the approval that the write
 *                             comes before, or null for no write
 * @param string      $sql     the write, with {a} and {b} for the hosts, and
 *                             {c} for a host outside the tie
 */
$approve = static function ($pattern, $sql = '') use ($pdo, &$count) {
    $count++;
    $macs = [sprintf('02:00:00:00:%02x:0a', $count), sprintf('02:00:00:00:%02x:0b', $count)];
    $a = enrollMacHost($pdo, "tie-$count-a", 0, [$macs[0]]);
    $b = enrollMacHost($pdo, "tie-$count-b", 0, [$macs[1]]);
    $c = enrollMacHost($pdo, "tie-$count-c", 0, []);
    list($poll, $fingerprint) = enrollMacAgent("lock-$count", $macs);
    $poll();
    $find = $pdo->prepare('SELECT `aeID` FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $find->execute([$fingerprint]);
    $id = (int)$find->fetchColumn();
    $rival = 'did not run';
    if (null !== $pattern) {
        $sql = strtr($sql, ['{a}' => $a, '{b}' => $b, '{c}' => $c, '{id}' => $id, '{mac}' => $macs[0]]);
        EnrollMacPdo::$before = [$pattern, static function () use ($pdo, $sql, &$rival) {
            try {
                $pdo->exec($sql);
                $rival = 'wrote';
            } catch (\PDOException $e) {
                $rival = 1205 === (int)($e->errorInfo[1] ?? 0) ? 'waited' : $e->getMessage();
            }
        }];
    }
    try {
        $Row = Enrollment::approve($id, 'admin', null, $a);
        $got = 'issued ' . ((int)$Row->get('hostID') === $a ? 'a' : 'other');
    } catch (\RuntimeException $e) {
        $got = $e->getCode() . ' ' . $e->getMessage();
    }
    EnrollMacPdo::$before = null;
    $row = $pdo->query("SELECT `aeState`, `aeHostID` FROM `agentEnrollment` WHERE `aeID` = $id")->fetch(\PDO::FETCH_NUM);
    $seats = (int)$pdo->query("SELECT COUNT(*) FROM `hostAgents` WHERE `haFingerprint` = " . $pdo->quote($fingerprint))->fetchColumn();

    return ['rival' => $rival, 'got' => $got, 'row' => $row, 'seats' => $seats];
};

$got = $approve(null);
$t->check('no other write: approved, got ' . json_encode($got), 'issued a' === $got['got'] && 1 === $got['seats']);

// Between the first look and the locks.
$first = '/^SELECT hostID FROM hosts WHERE hostID IN .* FOR UPDATE$/';
foreach (
    [
        'a MAC moves to the other tied host' => "UPDATE `hostMAC` SET `hmHostID` = {b} WHERE `hmHostID` = {a}",
        'the other host is deleted, so the tie is gone' => 'DELETE FROM `hosts` WHERE `hostID` = {b}',
        'the selected host is deleted' => 'DELETE FROM `hosts` WHERE `hostID` = {a}',
        'the request has other MACs' => "UPDATE `agentEnrollment` SET `aeIdentity` = JSON_SET(`aeIdentity`, '$.x', '1') WHERE `aeID` = {id}",
    ] as $what => $sql
) {
    $got = $approve($first, $sql);
    $t->check("$what, before the locks: it wrote", 'wrote' === $got['rival']);
    $t->check(
        "$what, before the locks: refused and nothing is written, got " . json_encode($got),
        0 === strpos($got['got'], '409 ') && false !== strpos($got['got'], 'Open "Select host" again.')
        && 'pending' === $got['row'][0] && null === $got['row'][1] && 0 === $got['seats']
    );
}
$got = $approve($first, 'UPDATE `agentEnrollment` SET `aeHostID` = {b} WHERE `aeID` = {id}');
$t->check(
    'a poll binds the request to the other host, before the locks: refused, got ' . json_encode($got),
    'wrote' === $got['rival'] && 0 === strpos($got['got'], '409 ') && 'pending' === $got['row'][0] && 0 === $got['seats']
);

// After the locks: the first write of the approval.
$bind = '/^\s*(INSERT|UPDATE|DELETE)\b/i';
foreach (
    [
        'a MAC moves' => 'UPDATE `hostMAC` SET `hmHostID` = {b} WHERE `hmHostID` = {a}',
        'the MAC is deleted' => "DELETE FROM `hostMAC` WHERE `hmMAC` = '{mac}'",
        'the host is deleted' => 'DELETE FROM `hosts` WHERE `hostID` = {a}',
        'the other host is deleted' => 'DELETE FROM `hosts` WHERE `hostID` = {b}',
        'another agent takes a seat of the host' => "INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES ({a}, 'linux', 'rival')",
    ] as $what => $sql
) {
    $got = $approve($bind, $sql);
    $t->check("$what, after the locks: it waits, and the approval stands, got " . json_encode($got), 'waited' === $got['rival'] && 'issued a' === $got['got'] && 1 === $got['seats']);
}

// The tied hosts have no seat. A locked search for one takes a gap that every
// other new host inserts into, and two approvals then deadlock.
$got = $approve($bind, "INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES ({c}, 'linux', 'far')");
$t->check('a seat of a host outside the tie does not wait, got ' . json_encode($got), 'wrote' === $got['rival'] && 'issued a' === $got['got']);

// The hosts of a request are read, never kept.
$Row = new AgentEnrollment();
$t->check('no request: nothing to select', Enrollment::OFFER_NONE === Enrollment::selectable($Row)['offer']);

$t->finish();
