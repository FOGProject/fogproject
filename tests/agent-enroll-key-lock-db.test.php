<?php
/**
 * Two first contacts with one agent key are answered one after the other
 * (#4507).
 *
 * THE BUG THIS GUARDS. Both requests found no row for the key. With
 * directory-join-target-v1, the second resolved to the pending host that the
 * first had just made, and stored its row. The first then met the unique key
 * and deleted its host, which took the second one's row with it. Without the
 * feature, the second stored a conflict with no host, and the good request
 * kept that reason for good. With no MAC, the first ended with a 500.
 *
 * The second request is a real one, in a child process with a connection of
 * its own. It starts just before the first writes its row, and the first goes
 * on when the second has ended or waits for the lock.
 *
 * FOG_TEST_SERIAL: holds GET_LOCK, and a request waits a limited number of
 * seconds for it, so a neighbor's CPU load could fail the wait.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/agent-enroll-key-lock-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent enroll key lock: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/agent-enroll-db.php';

use FOG\Agent\Enrollment;

/** The answer of handle() to a body: "<code> <JSON body or reason>". */
$ask = static function (array $body) {
    try {
        list($code, $payload) = Enrollment::handle($body, '203.0.113.9');

        return $code . ' ' . json_encode($payload);
    } catch (\RuntimeException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    } catch (\Throwable $e) {
        return '500 ' . get_class($e);
    }
};

// The second request.
$child = json_decode((string)getenv('ENROLL_LOCK_CHILD'), true);
if (is_array($child)) {
    enrollBoot($child['db']);
    file_put_contents($child['out'], $ask($child['body']));
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollBoot($db);
enrollForeignKeys($pdo);
$pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')
    ->execute(['FOG_HOST_IDENTIFY_SMBIOS', 'register']);

$lockName = static function ($fp, $database) {
    $name = new \ReflectionMethod(Enrollment::class, '_keyLockName');
    $name->setAccessible(true);

    return $name->invoke(null, $database, $fp);
};
$isFree = static function ($fp) use ($pdo, $lockName, $db) {
    $q = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
    $q->execute([$lockName($fp, $db)]);

    return '1' === (string)$q->fetchColumn();
};
/** Starts a request in a child: [process, answer file]. */
$start = static function (array $body) use ($db) {
    $out = (string)tempnam(sys_get_temp_dir(), 'enroll-lock-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['ENROLL_LOCK_CHILD' => json_encode(['db' => $db, 'out' => $out, 'body' => $body])] + getenv()
    );

    return [$proc, $out];
};
/** Waits until the child has ended or waits for a lock. */
$settled = static function (array $second) use ($pdo, $db) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `DB` = ? AND `STATE` = 'User lock'");
    for ($end = microtime(true) + 60; microtime(true) < $end; usleep(20000)) {
        $q->execute([$db]);
        if ((int)$q->fetchColumn() > 0) {
            return 'waits';
        }
        if (!proc_get_status($second[0])['running']) {
            return 'ended';
        }
    }

    return 'timeout';
};
/** The answer of the child, when it has ended. */
$answerOf = static function (array $second) {
    proc_close($second[0]);
    $answer = (string)file_get_contents($second[1]);
    unlink($second[1]);

    return $answer;
};
/** The rows of a key: [host id, reason, state]. */
$rows = static function ($fp) use ($pdo) {
    $q = $pdo->prepare('SELECT `aeHostID`, `aeReason`, `aeState` FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $q->execute([$fp]);

    return $q->fetchAll(\PDO::FETCH_NUM);
};
$hosts = static function () use ($pdo) {
    return array_map('intval', $pdo->query('SELECT `hostID` FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$waiting = static function ($reason) {
    return '202 ' . json_encode(['status' => 'pending', 'reason' => $reason, 'retry_after' => 300]);
};
$busy = '409 enrollment_host_save_failed';
$insert = '/INSERT INTO `agentEnrollment`/';

// Two at once, on both paths and with no MAC.
foreach ([
    'dir' => [['02:45:09:00:00:01', '02:45:09:00:00:02'], true, 'unknown-host'],
    'old' => [['02:45:09:00:00:03', '02:45:09:00:00:04'], false, 'unknown-host'],
    'no MAC' => [[], false, 'no-mac'],
] as $what => list($macs, $feature, $reason)) {
    list(, $fp, $body) = enrollMacAgent('two-' . strtr($what, ' ', '-'), $macs, $feature);
    $had = $hosts();
    $second = [];
    $was = '';
    EnrollMacPdo::$before = [$insert, static function () use ($start, $settled, $body, &$second, &$was) {
        $second = $start($body);
        $was = $settled($second);
    }];
    $first = $ask($body);
    $other = $answerOf($second);
    $new = array_values(array_diff($hosts(), $had));
    $t->check("$what: the second waits for the first (it $was)", 'waits' === $was);
    $t->check("$what: the first gets its answer (got: $first)", $waiting($reason) === $first);
    $t->check("$what: the second gets the same one (got: $other)", $waiting($reason) === $other);
    $t->check("$what: one host for a machine with a MAC, else none", ($macs ? 1 : 0) === count($new));
    $t->check(
        "$what: one request, with the reason of the first and its host, got " . json_encode($rows($fp)),
        [[$new[0] ?? null, $reason, 'pending']] == $rows($fp)
    );
    $t->check("$what: the lock is free", $isFree($fp));
}

// The other request was issued while this one waited. It is not an agent that
// lost its certificate.
list($poll, $fp, $body) = enrollMacAgent('issued', ['02:45:09:00:00:05']);
$hold = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$hold->execute([$lockName($fp, $db)]);
$t->check('the test holds the lock', '1' === (string)$hold->fetchColumn());
$second = $start($body);
$was = $settled($second);
$id = enrollMacHost($pdo, 'first-issued', 0, ['02:45:09:00:00:15']);
$pdo->prepare(
    'REPLACE INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeOS`, `aeReason`, `aeState`, `aeCert`) '
    . "VALUES (?, ?, 'first', ?, 'linux', 'unknown-host', 'issued', '')"
)->execute([$id, $fp, json_encode($body['identity'])]);
$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName($fp, $db)]);
$other = $answerOf($second);
$t->check("issued meanwhile: try again (it $was, got: $other)", 'waits' === $was && $busy === $other);
$t->check('issued meanwhile: the request stays issued', [[$id, 'unknown-host', 'issued']] == $rows($fp));

// A lock that does not come free: 409, and nothing is written.
list($poll, $fp) = enrollMacAgent('busy', ['02:45:09:00:00:06']);
$had = $hosts();
$hold->execute([$lockName($fp, $db)]);
$answer = $poll();
$t->check("lock held elsewhere: try again (got: $answer)", $busy === $answer);
$t->check('lock held elsewhere: no host and no request', $had === $hosts() && [] === $rows($fp));
$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName($fp, $db)]);
$answer = $poll();
$t->check("lock free again: pending (got: $answer)", $waiting('unknown-host') === $answer);

// A poll of a stored row takes no lock.
$hold->execute([$lockName($fp, $db)]);
$from = microtime(true);
$answer = $poll();
$t->check("a poll of a stored row does not wait (got: $answer)", $waiting('unknown-host') === $answer && microtime(true) - $from < 4);
$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName($fp, $db)]);

// The row does not store, with and without a MAC: 409, and the lock is free.
foreach (['no MAC' => [], 'a MAC' => ['02:45:09:00:00:07']] as $what => $macs) {
    list($poll, $fp) = enrollMacAgent('fail-' . count($macs), $macs);
    $had = $hosts();
    $pdo->exec("CREATE TRIGGER `refuse_ae` BEFORE INSERT ON `agentEnrollment` FOR EACH ROW SIGNAL SQLSTATE '45000'");
    $answer = $poll();
    $pdo->exec('DROP TRIGGER `refuse_ae`');
    $t->check("no row stored, $what: try again (got: $answer)", $busy === $answer);
    $t->check("no row stored, $what: no host stays", $had === $hosts());
    $t->check("no row stored, $what: the lock is free after the exception", $isFree($fp));
}

// The lock did not hold (its connection was lost): the key is stored by
// another request that names the host this one made. That host stays.
list($poll, $fp) = enrollMacAgent('backstop', ['02:45:09:00:00:08'], true);
$named = 0;
EnrollMacPdo::$before = [$insert, static function () use ($pdo, $fp, &$named) {
    $named = (int)$pdo->query("SELECT `hmHostID` FROM `hostMAC` WHERE `hmMAC` = '02:45:09:00:00:08'")->fetchColumn();
    $pdo->prepare(
        'INSERT INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeReason`, `aeState`) '
        . "VALUES (?, ?, 'other', '{}', 'known-host-no-agent', 'pending')"
    )->execute([$named, $fp]);
}];
$answer = $poll();
$t->check("no lock, the other names this host: try again (got: $answer)", $busy === $answer);
$t->check(
    '... and the host and the request are there',
    in_array($named, $hosts(), true) && [[$named, 'known-host-no-agent', 'pending']] == $rows($fp)
);

// The lock name: within 64 characters, and its own for each database and key.
$long = str_repeat('d', 64);
$t->check('the lock name is at most 64 characters', strlen($lockName(str_repeat('a', 64), $long)) <= 64);
$t->check('another database has another lock', $lockName($fp, 'fog') !== $lockName($fp, 'fog2'));
$t->check('another key has another lock', $lockName('a', 'fog') !== $lockName('b', 'fog'));

$t->finish();
