<?php
/**
 * One failed read does not make a process store local time as UTC (#4529).
 *
 * THE BUG. StorageEpoch kept "no boundary" before it read the row, and the
 * connection took a failed read for "no table". A service that met one failed
 * read stored the time of FOG_TZ_INFO in columns that hold UTC, until it was
 * restarted.
 *
 * This runs the real PDODB connect and the real reads in one long process.
 * storageEpoch is a view here, so that a read of it can fail with an error
 * that is not "no such table": error 1242.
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

$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$database`");
register_shutdown_function(static function () use ($admin, $database) {
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
});
$admin->exec("USE `$database`");
$admin->exec('CREATE TABLE `two` (`n` int NOT NULL)');
$admin->exec('INSERT INTO `two` VALUES (1), (2)');
$admin->exec('CREATE TABLE `written` (`at` datetime NOT NULL, `utc` datetime NOT NULL, `dflt` datetime NOT NULL)');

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
/**
 * A process that has read nothing yet, on a new connection.
 *
 * @return PDODB
 */
$start = static function () {
    PDODB::disconnect();
    FogTestHarness::setStatic('FOGBase', 'DB', null);
    FogTestHarness::setStatic('DatabaseManager', 'DB', null);
    FogTestHarness::setStatic('StorageEpoch', '_row', false);
    FogTestHarness::setStatic('StorageEpoch', '_boundary', null);
    if (property_exists(PDODB::class, '_epochRow')) {
        FogTestHarness::setStatic(PDODB::class, '_epochRow', null);
        FogTestHarness::setStatic('FOGBase', '_nextRead', []);
    }
    FogTestHarness::setStatic(PDODB::class, '_dbName', DATABASE_NAME);
    // Held: a discarded PDODB closes the shared connection.
    static $held = [];
    $held[] = $db = new PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    return $db;
};
$pauseEnds = static function () {
    if (property_exists(FOGBase::class, '_nextRead')) {
        FogTestHarness::setStatic('FOGBase', '_nextRead', []);
    }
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
$sessionZone = static function ($db) {
    return $db->link()->query('SELECT @@session.time_zone')->fetchColumn();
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
$t->check(
    'a connection that cannot read the zone is not handed out',
    false === FogTestHarness::getStatic(PDODB::class, '_link')
);
$t->check('so the write is refused, with the error of a failed write', null === $store($db) && !empty($db->error));
$t->check('the reason can be read', false !== strpos($db->connectError(), '1242'));
$epoch(true);
$t->check('the next link() connects at +00:00', '+00:00' === $sessionZone($db));
$t->check('and a time stored in the same process is UTC', $isUtc($store($db)));

// No connection answer at all: a read shows the old zone, but does not keep it.
$epoch(true);
$db = $start();
$epoch(false);
if (property_exists(PDODB::class, '_epochRow')) {
    FogTestHarness::setStatic(PDODB::class, '_epochRow', null);
}
$failed = PDODB::$failedQueries;
$t->check('a read in the failed moment shows the old zone', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
for ($i = 0; $i < 100; $i++) {
    FOGBase::formatTime('2026-12-30 10:00:00', 'Y-m-d H:i:s');
}
$t->check('a hundred dates cost one failed query', 1 === PDODB::$failedQueries - $failed);
$epoch(true);
$t->check('within the pause it is not asked again', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$pauseEnds();
$t->check('after the pause the zone is UTC', 'UTC' === FOGBase::storageTimeZone()->getName());

// No table is an answer: an old database, or the installer.
$admin->exec('DROP VIEW `storageEpoch`');
$db = $start();
$t->check('a database without the table connects', (bool)FogTestHarness::getStatic(PDODB::class, '_link'));
$t->check('and has no boundary', 'Pacific/Kiritimati' === FOGBase::storageTimeZone()->getName());
$failed = PDODB::$failedQueries;
$pauseEnds();
FOGBase::storageTimeZone();
$t->check('which is kept, with no second query', $failed === PDODB::$failedQueries);

// Nor does the installer have a database at first: error 1046.
PDODB::disconnect();
FogTestHarness::setStatic(PDODB::class, '_dbName', $database . '_none');
$none = new PDODB();
$t->check('a server without the FOG database connects', (bool)FogTestHarness::getStatic(PDODB::class, '_link'));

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
FOGBase::displayTimeZone();
$t->check('and asks once', 1 === PDODB::$failedQueries - $failed);
$pref(true);
$pauseEnds();
$t->check('which is not kept', 'America/New_York' === FOGBase::displayTimeZone()->getName());

$t->finish();
