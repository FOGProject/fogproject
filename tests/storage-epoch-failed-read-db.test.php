<?php
/**
 * One failed read does not make a process store local time as UTC (#4529).
 *
 * THE BUG. StorageEpoch kept "no boundary" before it read the row, and the
 * connection took a failed read for "no table". A service that met one failed
 * read stored the time of FOG_TZ_INFO in columns that hold UTC, until it was
 * restarted. So did a service that started while a backup was restored: the
 * table, or the whole database, was not there yet.
 *
 * This runs the real PDODB connect and the real reads in one long process.
 * storageEpoch is a view here, so that a read of it can fail with an error
 * that is not "no such table": error 1242.
 *
 * The pauses between two reads are set by hand, so no check depends on how
 * fast the test runs. No global setting of the server is changed.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/storage-epoch-failed-read-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Db\PDODB;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage epoch failed read: FOG_TEST_DSN not set\n";
    exit(0);
}

// Per-run name (#2532).
$database = 'fog_epoch_read_test_' . getmypid();
$user = false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : (string)getenv('FOG_TEST_PASS');
$dsn = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');

// PDODB reads its connection from these.
define('DATABASE_TYPE', 'mysql');
define('DATABASE_HOST', (string)preg_replace('/^mysql:(host=)?/', '', $dsn));
define('DATABASE_USERNAME', $user);
define('DATABASE_PASSWORD', $pass);
define('DATABASE_NAME', $database);

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('storage-epoch-failed-read-db');
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);

$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
register_shutdown_function(static function () use ($admin, $database) {
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
});
$create = static function () use ($admin, $database) {
    $admin->exec("CREATE DATABASE `$database`");
    $admin->exec("USE `$database`");
    $admin->exec('CREATE TABLE `two` (`n` int NOT NULL)');
    $admin->exec('INSERT INTO `two` VALUES (1), (2)');
    $admin->exec('CREATE TABLE `written` (`at` datetime NOT NULL, `utc` datetime NOT NULL, `dflt` datetime NOT NULL)');
    $admin->exec('CREATE TABLE `counted` (`id` int NOT NULL AUTO_INCREMENT PRIMARY KEY, `n` int NOT NULL)');
};
$create();

/**
 * A view whose read works or fails with 1242.
 *
 * @param string $name    the view
 * @param array  $columns name => SQL literal, one row
 * @param bool   $works   whether a read of it works
 *
 * @return void
 */
$view = static function ($name, array $columns, $works) use ($admin) {
    $select = [];
    foreach ($columns as $column => $value) {
        $select[] = ($works ? $value : '(SELECT `n` FROM `two`)') . " AS `$column`";
    }
    $admin->exec("CREATE OR REPLACE VIEW `$name` AS SELECT " . implode(', ', $select));
};
$epoch = static function ($works) use ($view) {
    $view('storageEpoch', [
        'seID' => '1',
        'seBoundary' => "'2025-01-01 00:00:00'",
        'seZone' => "'Pacific/Kiritimati'",
        'seDbZone' => "'UTC'",
        'seSchema' => '396',
    ], $works);
};
$setting = static function ($works) use ($view) {
    $view('globalSettings', [
        'settingKey' => "'FOG_TZ_INFO'",
        'settingValue' => "'Pacific/Kiritimati'",
    ], $works);
};
$pauseEnds = static function () {
    FogTestHarness::setStatic('FOGBase', '_nextRead', []);
};
$pauseLasts = static function () {
    $next = hrtime(true) + 3600 * 1000000000;
    FogTestHarness::setStatic('FOGBase', '_nextRead', [
        'storageEpoch' => $next, 'FOG_TZ_INFO' => $next, 'displayTimeZone' => $next,
    ]);
};
$pauseLeft = static function ($what) {
    return ((FogTestHarness::getStatic('FOGBase', '_nextRead')[$what] ?? 0) - hrtime(true)) / 1000000000;
};
/**
 * A process that has read nothing yet, on a new connection.
 *
 * @return PDODB
 */
$start = static function () use ($pauseEnds) {
    PDODB::disconnect();
    FogTestHarness::setStatic('FOGBase', 'DB', null);
    FogTestHarness::setStatic('DatabaseManager', 'DB', null);
    FogTestHarness::setStatic('StorageEpoch', '_row', false);
    FogTestHarness::setStatic('StorageEpoch', '_noTable', false);
    FogTestHarness::setStatic('StorageEpoch', '_boundary', null);
    FogTestHarness::setStatic(PDODB::class, '_epochRow', null);
    FogTestHarness::setStatic(PDODB::class, '_dbName', DATABASE_NAME);
    $pauseEnds();
    // Held: a discarded PDODB closes the shared connection.
    static $held = [];
    $held[] = $db = new PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    return $db;
};
/**
 * Stores the time as a service does, and gives how far it is from UTC.
 *
 * @param PDODB $db the connection
 *
 * @return array the seconds the PHP date and the server's NOW() are off, or
 *               null when the write was refused
 */
$store = static function ($db) use ($admin) {
    $admin->exec('DELETE FROM `written`');
    $db->query(
        'INSERT INTO `written` VALUES (:at, UTC_TIMESTAMP(), NOW())',
        [],
        [':at' => FOGBase::storageNow()]
    );
    $row = $admin->query('SELECT * FROM `written`')->fetch(\PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $utc = strtotime($row['utc']);
    return [abs(strtotime($row['at']) - $utc), abs(strtotime($row['dflt']) - $utc)];
};
$isUtc = static function ($off) {
    return null !== $off && $off[0] < 60 && $off[1] < 60;
};
// The zone of NOW(). The server of a test often runs at UTC itself, so the
// seconds above cannot show an unpinned session: this can.
$sessionZone = static function ($db) {
    return $db->query('SELECT @@session.time_zone AS `z`')->fetch()->get('z');
};
/**
 * Whether insertId() still gives the new ID after a date was asked for.
 *
 * @param PDODB    $db   the connection
 * @param callable $date asks for the date
 *
 * @return bool
 */
$keepsId = static function ($db, callable $date) use ($admin) {
    $db->query('INSERT INTO `counted` (`n`) VALUES (1)');
    $date();
    return (int)$admin->query('SELECT MAX(`id`) FROM `counted`')->fetchColumn() === $db->insertId();
};
$isLinked = static function () {
    return (bool)FogTestHarness::getStatic(PDODB::class, '_link');
};
$zoneFaults = static function () {
    $lines = [];
    foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
        $lines = array_merge($lines, preg_grep('/No database connection: /', file($file) ?: []) ?: []);
    }
    return $lines;
};

$t = new FogChecks();
// 14 hours from UTC, so that a wrong zone cannot look right.
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'Pacific/Kiritimati');
// The logger reads settings. No row: nothing is logged to the database.
$setting(true);

// A long process, and only its first read fails.
$epoch(true);
$db = $start();
$t->check('the connection runs at +00:00', '+00:00' === $sessionZone($db));
$epoch(false);
$t->check('a time stored while the read fails is UTC', $isUtc($store($db)));
$epoch(true);
$pauseEnds();
$t->check('and so is a later one', $isUtc($store($db)));

// The same, when the connection was made without the row: the wrong answer
// is not kept.
$epoch(false);
$db = $start();
$t->check('a connection that cannot read the zone is not handed out', !$isLinked());
$t->check('so the write is refused, with the error of a failed write', null === $store($db) && !empty($db->error));
$t->check('the reason can be read', false !== strpos($db->connectError(), '1242'));
$db->link();
$faults = $zoneFaults();
$t->check('the fault log names the reason, once for two tries', 1 === count($faults) && false !== strpos((string)reset($faults), '1242'));
$epoch(true);
$db->link();
$t->check('the next link() connects at +00:00', '+00:00' === $sessionZone($db));
$t->check('and a time stored in the same process is UTC', $isUtc($store($db)));
$epoch(false);
$db = $start();
$t->check('a later refusal is logged again', 2 === count($zoneFaults()));
// The client's name or address is not for a log that every local user reads.
$denied = new \PDOException("SELECT command denied to user 'fog'@'client.example.org' for table 'storageEpoch'");
FogTestHarness::setStatic(PDODB::class, '_zoneFailed', true);
FogTestHarness::setStatic(PDODB::class, '_zoneFaultLogged', false);
FogTestHarness::callStatic(PDODB::class, '_refuseLink', [$denied]);
$faults = $zoneFaults();
$line = (string)end($faults);
$t->check(
    'the line names the account and the table, and not the client',
    false !== strpos($line, "'fog'@'...' for table 'storageEpoch'") && false === strpos($line, 'client.example.org')
);

// No connection answer at all: a read shows the old zone, but does not keep it.
$epoch(true);
$db = $start();
$epoch(false);
FogTestHarness::setStatic(PDODB::class, '_epochRow', null);
$failed = PDODB::$failedQueries;
$t->check('a read in the failed moment shows the old zone', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$t->check('and starts a pause', isset(FogTestHarness::getStatic('FOGBase', '_nextRead')['storageEpoch']));
$pauseLasts();
for ($i = 0; $i < 100; $i++) {
    FOGBase::formatTime('2026-12-30 10:00:00', 'Y-m-d H:i:s');
}
$t->check('a hundred dates cost one failed query', 1 === PDODB::$failedQueries - $failed);
$epoch(true);
$t->check('within the pause it is not asked again', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$pauseEnds();
$t->check('after the pause the zone is UTC', 'UTC' === FOGBase::storageTimeZone()->getName());

// No table: an old database, the installer, or a backup that is restored.
$admin->exec('DROP VIEW `storageEpoch`');
$db = $start();
$t->check('a database without the table connects', $isLinked());
$t->check('and has no boundary', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$t->check('the pause after "no table" is the longer one', $pauseLeft('storageEpoch') > 2 * FOGBase::READ_PAUSE_SECONDS);
$failed = PDODB::$failedQueries;
$selects = static function () use ($db) {
    return (int)$db->link()->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
};
$before = $selects();
$pauseEnds();
FOGBase::storageTimeZone();
FOGBase::storageTimeZone();
$t->check('the next try is one query', 1 === $selects() - $before);
$t->check('which does not fail, so nothing is logged', $failed === PDODB::$failedQueries);
$now = [FOGBase::class, 'storageNow'];
$pauseEnds();
$t->check('insertId() holds after a date, with no table', $keepsId($db, $now));
$admin->exec('CREATE TABLE `storageEpoch` (`seID` int, `seBoundary` datetime, `seZone` varchar(64), `seDbZone` varchar(64), `seSchema` int)');
$pauseEnds();
$t->check('insertId() holds after a date, with an empty table', $keepsId($db, $now));
$db->query('SELECT 1');
$t->check('an empty table has no boundary', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$admin->exec("INSERT INTO `storageEpoch` VALUES (1, '2025-01-01 00:00:00', 'Pacific/Kiritimati', 'UTC', 396)");
$pauseEnds();
$t->check('insertId() holds after a date, when the row is new', $keepsId($db, $now));
$db->query('SELECT 1');
$t->check('once the row is there, the same process stores UTC', $isUtc($store($db)));
$t->check('and its connection runs at +00:00', '+00:00' === $sessionZone($db));

// A row that this process knows holds for each new connection.
$again = static function () {
    PDODB::disconnect();
    return new PDODB();
};
$admin->exec('DELETE FROM `storageEpoch`');
$held = [$again()];
$t->check('a new connection to an empty table runs at +00:00', '+00:00' === $sessionZone($held[0]));
$admin->exec('DROP TABLE `storageEpoch`');
$held[] = $again();
$t->check('and so does one with no table', '+00:00' === $sessionZone($held[1]));

// The database itself is not there when the process connects.
$admin->exec("DROP DATABASE `$database`");
$held[] = $again();
$t->check(
    'and so does one with no database',
    $isLinked() && '+00:00' === $held[2]->link()->query('SELECT @@session.time_zone')->fetchColumn()
);
$db = $start();
$t->check('a new process connects without the database', $isLinked());
$create();
$epoch(true);
$setting(true);
$zone = null;
$db->transaction(static function () use ($db, $sessionZone, &$zone) {
    $zone = $sessionZone($db);
});
$t->check('START TRANSACTION selects the new database, and the first statement in it runs at +00:00', '+00:00' === $zone);
$admin->exec("DROP DATABASE `$database`");
$db = $start();
$create();
$epoch(false);
$setting(true);
$thrown = false;
try {
    $db->transaction(static function () use ($db) {
        $db->query('INSERT INTO `written` VALUES (NOW(), UTC_TIMESTAMP(), NOW())');
    });
} catch (\PDOException $e) {
    $thrown = true;
}
$t->check(
    'and when its zone cannot be read, nothing is written',
    $thrown && !$isLinked() && 0 === (int)$admin->query('SELECT COUNT(*) FROM `written`')->fetchColumn()
);

// FOG_TZ_INFO decides when a cron schedule runs. setEnv() reads it once.
$epoch(true);
$start();
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
FogTestHarness::setStatic('FOGBase', 'TimeZone', null);
$setting(false);
FOGCore::setEnv();
FogTestHarness::setStatic('FOGBase', 'TimeZone', $GLOBALS['TimeZone']);
$t->check('a failed read of FOG_TZ_INFO gives the zone of PHP', 'Pacific/Kiritimati' !== FOGBase::defaultDisplayTimeZone()->getName());
$setting(true);
$pauseEnds();
$t->check('the next read of it does not change insertId()', $keepsId($db, [FOGBase::class, 'defaultDisplayTimeZone']));
$db->query('SELECT 1');
$t->check('which is not kept', 'Pacific/Kiritimati' === FOGBase::defaultDisplayTimeZone()->getName());

// The zone that a person chose.
$pref = static function ($works) use ($view) {
    $view('userPrefs', [
        'upUserID' => '1',
        'upKey' => "'" . FOGBase::TIMEZONE_PREF . "'",
        'upValue' => "'America/New_York'",
    ], $works);
};
FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', 1)->set('name', 'fog'));
FOGBase::forgetDisplayPreferences();
$pref(false);
$failed = PDODB::$failedQueries;
$t->check('a failed read of the chosen zone shows the default', 'Pacific/Kiritimati' === FOGBase::displayTimeZone()->getName());
$pauseLasts();
FOGBase::displayTimeZone();
$t->check('and asks once', 1 === PDODB::$failedQueries - $failed);
$pref(true);
// The pause is over: the read is due again, and it is not the first one.
FogTestHarness::setStatic('FOGBase', '_nextRead', ['displayTimeZone' => 0]);
$t->check('the next read of it does not change insertId()', $keepsId($db, [FOGBase::class, 'displayTimeZone']));
$db->query('SELECT 1');
$t->check('which is not kept', 'America/New_York' === FOGBase::displayTimeZone()->getName());
FOGBase::forgetDisplayPreferences();
$db->query('INSERT INTO `counted` (`n`) VALUES (1)');
$t->check('the first read of it does not wait', 'America/New_York' === FOGBase::displayTimeZone()->getName());

$t->finish();
