<?php
/**
 * Scratch-database bootstrap for the directory DB tests.
 *
 * Included by a test that has already checked FOG_TEST_DSN, never run on its
 * own. It creates the database fog_directory_test_<pid> on the server FOG_TEST_DSN
 * names, builds the tables the directory code reads (hosts, hostDirectory as
 * schema 446 had it plus the schema 447 ALTERs, directoryPlacementIntent from
 * schema 448, tasks, an empty taskTypes, agentEnrollment) and
 * leaves host 7 ("B") with an empty hostDirectory row. It never touches any
 * other database: every statement below runs after DATABASE() is checked.
 *
 * Leaves these globals for the including test: $fake (the harness DB double,
 * already pointing at the real PDO), $pdo, $manifest and $database.
 * directory-db-connect.php, included here, has directoryTestPdo() for another
 * connection and directoryTestBindPdodb() for code that reaches the database
 * through the application's PDODB.
 *
 * Environment: FOG_TEST_DSN (mysql:host=...;port=...), FOG_TEST_USER (default
 * root) and FOG_TEST_PASS (default empty). The server needs CREATE on
 * fog_directory_test_<pid>.
 */

require_once __DIR__ . '/directory-db-connect.php';
require_once __DIR__ . '/fog-schema-collector.php';
FogTestHarness::boot(isset($directoryDbName) ? $directoryDbName : 'directory-db');
$fake = FogTestHarness::fakeDb();

$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
// A per-run name (#2532): two runs at once must not share one database.
$database = directoryTestDatabase();
$admin->exec('CREATE DATABASE IF NOT EXISTS `' . $database . '`');
$admin = null;
// Drop it when the creating process ends. A pcntl_fork child runs shutdown
// functions too, so only the process that created it may drop it. It opens a
// new connection: a forked child's exit() closes the one it shares with the
// parent, so a connection kept from here would be gone.
$directoryDbCreatorPid = getmypid();
register_shutdown_function(static function () use ($database, $directoryDbCreatorPid) {
    if (getmypid() !== $directoryDbCreatorPid) {
        return;
    }
    try {
        $drop = new \PDO(
            preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
            false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
            false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $drop->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot drop ' . $database . ': ' . $e->getMessage() . "\n");
    }
});

$pdo = directoryTestPdo();
$fake->pdo = $pdo;

$manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['hostDirectory', 'hosts', 'hostAgents', 'multicastSessions', 'tasks', 'taskTypes', 'agentEnrollment', 'globalSettings', 'directoryPlacementIntent'] as $table) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
}
// globalSettings: the application's own PDODB reads it on every model load.
foreach (['hosts', 'hostAgents', 'multicastSessions', 'tasks', 'taskTypes', 'agentEnrollment', 'globalSettings'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}
if (!function_exists('directorySeat')) {
    /**
     * Seeds (or, with an empty fingerprint, removes) a host's seat for one
     * OS. The directory code reads the host's agent key from its directory
     * seat in hostAgents (fog-agent#53), never from the hosts mirror, so a
     * test that needs a key on a host seeds the seat itself.
     *
     * @param \PDO   $pdo         the scratch database
     * @param int    $hostID      the host
     * @param string $fingerprint the key's fingerprint, '' to remove the seat
     * @param string $os          the seat's OS
     *
     * @return void
     */
    function directorySeat(\PDO $pdo, $hostID, $fingerprint, $os = 'windows')
    {
        $pdo->prepare('DELETE FROM `hostAgents` WHERE `haHostID` = ? AND `haOS` = ?')
            ->execute([(int)$hostID, $os]);
        if ('' !== $fingerprint) {
            $pdo->prepare('INSERT INTO `hostAgents` (`haHostID`,`haOS`,`haFingerprint`) VALUES (?,?,?)')
                ->execute([(int)$hostID, $os, $fingerprint]);
        }
    }
}
// hostDirectory as schema 446 left it, then the real schema 447 statements.
$pdo->exec(
    portableCreate(
        $pdo,
        preg_replace(
            '/`hdRejoin(?:Config|State)`\s+text\s+(?:DEFAULT NULL|NULL DEFAULT NULL),\s*/i',
            '',
            $manifest['tables']['hostDirectory']['create']
        )
    )
);
$steps = fogCollectSchemaSteps(
    dirname(__DIR__, 2) . '/packages/web/commons/schema.php',
    $database,
    448
);
$step447 = $steps[446] ?? null;
if (!is_array($step447) || array_keys($step447) !== [0, 1]
    || strpos($step447[0], 'ALTER TABLE `hostDirectory` ADD COLUMN `hdRejoinConfig`') !== 0
    || strpos($step447[1], 'ALTER TABLE `hostDirectory` ADD COLUMN `hdRejoinState`') !== 0) {
    throw new \RuntimeException('schema 447 must be the two hostDirectory ALTERs at index 446');
}
foreach ($step447 as $statement) {
    $pdo->exec($statement);
}
// Schema 448: the placement intent table, from the real step.
$step448 = $steps[447] ?? null;
if (!is_array($step448) || array_keys($step448) !== [0]
    || strpos($step448[0], 'CREATE TABLE IF NOT EXISTS `directoryPlacementIntent`') !== 0) {
    throw new \RuntimeException('schema 448 must be the directoryPlacementIntent CREATE at index 447');
}
$pdo->exec($step448[0]);
$expectedColumns = $manifest['tables']['hostDirectory']['columns'];
$actualColumns = $pdo->query('SHOW COLUMNS FROM hostDirectory')->fetchAll(\PDO::FETCH_ASSOC);
if (array_column($actualColumns, 'Field') !== array_keys($expectedColumns)) {
    throw new \RuntimeException('migrated hostDirectory columns differ from schema-expected.php');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$pdo->exec(
    "INSERT INTO hosts (hostID,hostName,hostADDomain,hostUseAD,hostAgentFingerprint)"
    . " VALUES (7,'B','corp.example',1,'" . str_repeat('f', 64) . "')"
);
directorySeat($pdo, 7, str_repeat('f', 64));
$pdo->exec('INSERT INTO hostDirectory (hdHostID) VALUES (7)');
// A test that keeps the harness's fake PDODB reads the seats from the
// scratch database: Seat::directorySeat() goes through FOGBase::$DB, which the
// fake answers with nothing. Any other statement falls through unchanged.
$fake->responder = static function ($sql, $params) use ($fake) {
    if (!preg_match('/^\s*SELECT\b.*\bhostAgents\b/is', $sql)) {
        return null;
    }
    // $fake->pdo, not the parent's connection: a forked claim process
    // swaps in its own.
    $statement = $fake->pdo->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
    $statement->closeCursor();
    return $rows;
};
