<?php
/**
 * A fact hash stored before a host's last completed Deploy is asked for again,
 * on a real server (forum 18344).
 *
 * A Deploy replaces the disk. An image can carry the agent's old "already sent"
 * hash, so the agent sends nothing and the server keeps the old disk's facts.
 * State::facts() now answers want_<kind> true when the stored hostFactState row
 * is older than the end of the host's NEWEST Deploy task, and only when that
 * task is complete. This drives the real State::facts() against real tables:
 *
 *   - with no Deploy task, a stored hash answers want false (baseline);
 *   - a complete Deploy that ended after the hash was stored answers want true;
 *   - the agent then sends the same block: want false, and the next empty poll
 *     stays false (it converges, with no loop);
 *   - a newest Deploy that is in progress or canceled answers want false;
 *   - only the newest Deploy counts: an older complete one followed by a newer
 *     one that is not complete answers want false;
 *   - a Deploy that ended before the hash was stored answers want false;
 *   - the pure helper State::factPredatesDeploy() on its edge inputs;
 *   - an identical hardware block moves the time of the last hardware report,
 *     and a blank one does not (#3089).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_factsdeploy_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-facts-after-deploy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent facts after deploy DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('agent-facts-after-deploy-db');
$fake = FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_factsdeploy_test_' . getmypid();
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

use FOG\Agent\Seat;
use FOG\Agent\State;
use FOG\Items\Host;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

$t = new FogChecks();

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table => $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

// The name the application asks information_schema about must be this one.
putenv('FOG_DIRECTORY_TEST_DB=' . $db);
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'reimaged')");
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_AGENT_INVENTORY_ENABLED', '1')");
Seat::$current = ['hostID' => 1, 'os' => 'windows', 'fingerprint' => 'f'];

$deployType = (int)TaskType::DEPLOYTASKS[0];
$complete = (int)TaskState::getCompleteState();
$hostFor = function () {
    return new Host(1);
};
// A block of the 'software' kind: the same content hashes the same way.
$block = [['name' => 'app', 'version' => '1', 'source' => 'x']];
$kind = 'software';
$key = 'software:windows';

// Sets the stored hash's time directly: the facts() path stamps it with now.
$stamp = function ($when) use ($pdo, $key) {
    $q = $pdo->prepare('UPDATE hostFactState SET hfsUpdated = ? WHERE hfsHostID = 1 AND hfsKind = ?');
    $q->execute([$when, $key]);
};
$addDeploy = function ($state, $end, $type = null) use ($pdo, $deployType) {
    $q = $pdo->prepare(
        'INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime) VALUES (?, 1, ?, ?, ?)'
    );
    $q->execute(['deploy', $state, null === $type ? $deployType : $type, $end]);
};
$reset = function () use ($pdo) {
    $pdo->exec('DELETE FROM tasks');
    $pdo->exec('DELETE FROM hostFactState');
    $pdo->exec('DELETE FROM hostSoftware');
};
$want = function ($body = []) use ($hostFor, $kind) {
    $answer = State::facts($hostFor(), $body);
    return $answer['want_' . $kind] ?? null;
};
$old = '2020-01-01 00:00:00';
$mid = '2020-06-01 00:00:00';

// ---------------------------------------------------------------------------
// 1. Baseline: a stored hash and no Deploy task is not asked for again.
// ---------------------------------------------------------------------------
$reset();
$want([$kind => $block]);
$t->check('baseline: a block is stored under its seat key', 1 === (int)$pdo->query("SELECT COUNT(*) FROM hostFactState WHERE hfsKind='$key'")->fetchColumn());
$t->check('baseline: no Deploy task, an empty poll wants nothing', false === $want());

// ---------------------------------------------------------------------------
// 2. A complete Deploy ended after the hash was stored: ask again, once.
// ---------------------------------------------------------------------------
$stamp($old);
$addDeploy($complete, $mid);
$t->check('deploy after: an empty poll wants the kind', true === $want());
$t->check('deploy after: it keeps wanting it until the agent sends', true === $want());
// The report's own time must move past the Deploy too, not only the hash
// stamp: Directory Membership "Reported" reads the report row (forum 18344).
$pdo->exec("UPDATE hostSoftware SET hsLastSeen = '$old' WHERE hsHostID = 1");
$t->check('deploy after: the agent sends the same block, and the poll wants nothing', false === $want([$kind => $block]));
$t->check(
    'deploy after: the same block is reported again, so its own time passes the Deploy',
    strtotime((string)$pdo->query('SELECT MAX(hsLastSeen) FROM hostSoftware WHERE hsHostID = 1')->fetchColumn()) > strtotime($mid)
);
$t->check('deploy after: the next empty poll wants nothing (it converges)', false === $want());
$t->check('deploy after: the hash is stamped after the Deploy end', strtotime((string)$pdo->query("SELECT hfsUpdated FROM hostFactState WHERE hfsKind='$key'")->fetchColumn()) > strtotime($mid));

// ---------------------------------------------------------------------------
// 3. A newest Deploy that is not complete does not count.
// ---------------------------------------------------------------------------
foreach ([1 => 'queued', 2 => 'checked in', 3 => 'in progress', 5 => 'canceled'] as $state => $label) {
    $reset();
    $want([$kind => $block]);
    $stamp($old);
    $addDeploy($state, $mid);
    $t->check("newest Deploy $label (state $state): want is false", false === $want());
}

// ---------------------------------------------------------------------------
// 4. Only the newest Deploy counts.
// ---------------------------------------------------------------------------
$reset();
$want([$kind => $block]);
$stamp($old);
$addDeploy($complete, $mid);
$addDeploy(3, '2020-07-01 00:00:00');
$t->check('older complete Deploy, newer one in progress: want is false', false === $want());
$reset();
$want([$kind => $block]);
$stamp($old);
$addDeploy(3, $mid);
$addDeploy($complete, '2020-07-01 00:00:00');
$t->check('older in-progress Deploy, newer one complete: want is true', true === $want());
$reset();
$want([$kind => $block]);
$stamp($old);
$addDeploy($complete, $mid, TaskType::CAPTURE);
$t->check('a complete task that is not a Deploy type does not count', false === $want());

// ---------------------------------------------------------------------------
// 5. A Deploy that ended before the hash was stored does not count.
// ---------------------------------------------------------------------------
$reset();
$want([$kind => $block]);
$stamp('2020-08-01 00:00:00');
$addDeploy($complete, $mid);
$t->check('Deploy ended before the hash was stored: want is false', false === $want());

// ---------------------------------------------------------------------------
// 6. The pure helper.
// ---------------------------------------------------------------------------
$t->check('helper: no Deploy end is false', false === State::factPredatesDeploy($old, ''));
$t->check('helper: a zero Deploy end is false', false === State::factPredatesDeploy($old, '0000-00-00 00:00:00'));
$t->check('helper: an empty stored time with a real end is true', true === State::factPredatesDeploy('', $mid));
$t->check('helper: an unreadable stored time is true', true === State::factPredatesDeploy('not a date', $mid));
$t->check('helper: a stored time before the end is true', true === State::factPredatesDeploy($old, $mid));
$t->check('helper: a stored time after the end is false', false === State::factPredatesDeploy('2020-08-01 00:00:00', $mid));

// ---------------------------------------------------------------------------
// 7. The time of the last hardware report (#3089). An identical block never
// reaches InventoryFacts::report(), and it is a report all the same.
// ---------------------------------------------------------------------------
$reset();
$pdo->exec('DELETE FROM inventory');
$hardware = ['sysman' => 'Lenovo', 'sysserial' => 'S-1'];
$collected = static function () use ($pdo) {
    return $pdo->query('SELECT iObservedAt FROM inventory WHERE iHostID = 1')->fetchColumn();
};
$age = static function () use ($pdo, $old) {
    $pdo->exec("UPDATE inventory SET iObservedAt = '$old' WHERE iHostID = 1");
};
$hash = static function () use ($pdo) {
    return $pdo->query("SELECT hfsHash FROM hostFactState WHERE hfsKind = 'inventory'")->fetchColumn();
};
$first = State::facts($hostFor(), ['inventory' => $hardware]);
$t->check('collected: the first block sets the time', is_string($collected()) && false === $first['want_inventory']);
$age();
$before = $hash();
State::facts($hostFor(), ['inventory' => $hardware]);
$t->check('collected: the same block again moves the time', $collected() > $old && $before === $hash());
$age();
State::facts($hostFor(), []);
$t->check('collected: a poll without the block leaves the time', $old === $collected());
State::facts($hostFor(), ['software' => $block]);
State::facts($hostFor(), ['software' => $block]);
$t->check('collected: the same block of another kind leaves the time', $old === $collected());
$blank = ['sysman' => '', 'sysserial' => ' '];
State::facts($hostFor(), ['inventory' => $blank]);
$age();
State::facts($hostFor(), ['inventory' => $blank]);
$t->check('collected: the same blank block again leaves the time', $old === $collected());
// What the schema step does to the hash: the server asks, once.
$pdo->exec("UPDATE hostFactState SET hfsHash = '' WHERE hfsKind = 'inventory'");
$asked = State::facts($hostFor(), []);
$sent = State::facts($hostFor(), ['inventory' => $hardware]);
$t->check(
    'collected: an emptied hash makes the server ask, and the answer sets the time',
    true === $asked['want_inventory'] && false === $sent['want_inventory'] && $collected() > $old
);

Seat::$current = null;

$t->finish();
