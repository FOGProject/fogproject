<?php
/**
 * A session report with too many entries does not stop a check-in, and
 * writes no false history (#4323).
 *
 * Drives the real UserSessions::report() against real tables:
 *
 *   - more than MAX_SESSIONS open sessions: the closed ones are handled, and
 *     the open set is left out, so nothing is opened and no session is closed
 *     because it is missing. A cut set would close live sessions;
 *   - any number of closed sessions: all are handled, because the agent
 *     forgets a closed session after a 200;
 *   - a report that fails in a later transaction and is sent again writes its
 *     legacy and audit rows one time;
 *   - at the limit, all is as before.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_usersess_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-user-sessions-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent user sessions DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('agent-user-sessions-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_usersess_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
// A per-run name leaves one database per run unless it is dropped (#2532).
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = new \PDO(
    directoryTestDsn($db),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (7, 'terminal')");

use FOG\Agent\UserSessions;
use FOG\Items\Host;

$t = new FogChecks();
$max = UserSessions::MAX_SESSIONS;

/**
 * Reported sessions with the keys <prefix>0, <prefix>1 and so on.
 *
 * @param string $prefix the start of each key
 * @param int    $count  how many
 * @param bool   $closed whether each one has ended
 *
 * @return array
 */
function usSessions($prefix, $count, $closed = false)
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $s = ['key' => $prefix . $i, 'user' => 'user' . $i, 'started_at' => '2026-12-01T08:00:00Z'];
        if ($closed) {
            // A different end for each, so a wrong one shows.
            $s['ended_at'] = gmdate('Y-m-d\TH:i:s\Z', 1796137200 + $i);
            $s['end_reason'] = 'logout';
        }
        $out[] = $s;
    }

    return $out;
}

/**
 * The end each closed session must be stored with, on the storage clock.
 *
 * @param array $sessions reported closed sessions
 *
 * @return array session key => DATETIME string
 */
function usEnds(array $sessions)
{
    $out = [];
    foreach ($sessions as $s) {
        $out[$s['key']] = \FOG\Base\FOGBase::niceDate($s['ended_at'])->format('Y-m-d H:i:s');
    }
    ksort($out);

    return $out;
}

$report = function (array $block) {
    return FogTestHarness::errorLogOf(function () use ($block) {
        UserSessions::report(new Host(7), $block);
    });
};
$reset = function () use ($pdo) {
    foreach (['hostUserSession', 'userTracking', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
};
$count = function ($sql) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM ' . $sql)->fetchColumn();
};
$ends = function () use ($pdo) {
    $out = $pdo->query(
        "SELECT husSessionKey, husEndedAt FROM hostUserSession WHERE husEndReason='logout'"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    ksort($out);
    return $out;
};
$openKeys = function () use ($pdo) {
    return $pdo->query(
        'SELECT husSessionKey FROM hostUserSession WHERE husEndedAt IS NULL ORDER BY husSessionKey'
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$audits = "auditLog WHERE alType='agent.usersession'";

// ---------------------------------------------------------------------------
// 1. One open session over the limit, and one closed session.
// ---------------------------------------------------------------------------
$report(['open' => usSessions('live', 2)]);
$t->check('premise: two sessions are open on the server', ['live0', 'live1'] === $openKeys());
$closed = usSessions('live', 1, true);
$lines = $report(['open' => usSessions('new', $max + 1), 'closed' => $closed]);
$t->check('too many open: the reported close is stored with its reported time', usEnds($closed) === $ends());
$t->check(
    'too many open: the other session stays open, and nothing is opened: ' . implode(', ', array_slice($openKeys(), 0, 3)),
    ['live1'] === $openKeys()
);
$t->check(
    'too many open: one line: ' . implode(' / ', $lines),
    ['fog agent: host 7: open sessions list of 513 entries, limit 512: not stored'] === $lines
);
$t->check('too many open: the legacy table gets the one logout', 1 === $count("userTracking WHERE utAction='0'"));
$t->check('too many open: the legacy table gets no login for a session left out', 2 === $count("userTracking WHERE utAction='1'"));

$auditsBefore = $count($audits);
$report(['open' => usSessions('new', $max + 1), 'closed' => []]);
$t->check('too many open and none closed: no row changes', ['live1'] === $openKeys() && 1 === count($ends()));
$t->check('too many open and none closed: no audit row', $auditsBefore === $count($audits));

// ---------------------------------------------------------------------------
// 2. Exactly the limit, for each of the two lists in one report.
// ---------------------------------------------------------------------------
$reset();
$closed = usSessions('done', $max, true);
$open = usSessions('live', $max);
// Not usable, and one sent twice: neither counts.
$open[] = $open[0];
$open[] = ['key' => 'no-start', 'user' => 'x'];
$lines = $report(['open' => $open, 'closed' => $closed]);
$t->check('at the limit: every open session is stored', $max === count($openKeys()));
$t->check('at the limit: every closed session is stored', usEnds($closed) === $ends());
$t->check('at the limit: no line', [] === $lines);
$report(['open' => array_slice($open, 0, 1), 'closed' => []]);
$t->check('and a session missing from the next open set is still closed', ['live0'] === $openKeys());

// ---------------------------------------------------------------------------
// 3. 1,100 closed sessions: three transactions, and no session is lost.
// ---------------------------------------------------------------------------
$reset();
$report(['open' => usSessions('done', 3)]);
$closed = usSessions('done', 1100, true);
$lines = $report(['open' => [], 'closed' => $closed]);
$t->check('1,100 closed: all are closed with their reported times', usEnds($closed) === $ends());
$t->check('1,100 closed: none is open', [] === $openKeys());
$t->check('1,100 closed: no line, because nothing is left out', [] === $lines);
$t->check('1,100 closed: one legacy logout each', 1100 === $count("userTracking WHERE utAction='0'"));

// ---------------------------------------------------------------------------
// 4. A later transaction fails, and the agent sends the report again. The
//    number of stored rows shows the size of a transaction: MAX_SESSIONS when
//    the second one is refused, twice that when the third one is.
// ---------------------------------------------------------------------------
$block = ['open' => usSessions('live', 1), 'closed' => $closed];
foreach (['done600' => $max, 'done1099' => 2 * $max] as $refused => $stored) {
    $reset();
    $pdo->exec(
        "CREATE TRIGGER usRefuse BEFORE INSERT ON hostUserSession FOR EACH ROW "
        . "BEGIN IF NEW.husSessionKey='$refused' THEN "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='refused by the test'; END IF; END"
    );
    $threw = false;
    FogTestHarness::errorLogOf(function () use ($block, &$threw) {
        try {
            UserSessions::report(new Host(7), $block);
        } catch (\PDOException $e) {
            $threw = true;
        }
    });
    $pdo->exec('DROP TRIGGER usRefuse');
    $t->check("$refused refused: the report fails", $threw);
    $t->check(
        "$refused refused: the transactions before it are stored: " . count($ends()),
        $stored === count($ends()) && [] === $openKeys()
    );
    $t->check("$refused refused: no legacy row yet", 0 === $count('userTracking'));
    $t->check("$refused refused: no audit row yet", 0 === $count($audits));
}

$report($block);
$t->check('sent again: all are closed with their reported times', usEnds($closed) === $ends());
$t->check('sent again: the open session is open', ['live0'] === $openKeys());
$t->check('sent again: one legacy logout each, not two', 1100 === $count("userTracking WHERE utAction='0'"));
$t->check('sent again: one legacy login', 1 === $count("userTracking WHERE utAction='1'"));
$t->check('sent again: one audit row', 1 === $count($audits));

$t->finish();
