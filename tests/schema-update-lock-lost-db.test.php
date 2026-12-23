<?php
/**
 * A schema update stops when its connection drops (#2894).
 *
 * FOG_TEST_SERIAL: this test holds a server-wide GET_LOCK.
 *
 * THE RISK. The update lock and the relaxed sql_mode belong to the
 * connection. PDODB::transaction() opens a new connection when the old one
 * is dead, so the update would go on without either, beside another updater
 * that took the lock.
 *
 * WHAT THIS RUNS. Schema::runNamedSteps() on a scratch database, as the
 * updater page wires it, with a step whose connection is killed inside its
 * transaction():
 *  - the step fails and is not recorded, and no later statement or step runs,
 *    whether the step reports the error or hides it;
 *  - another updater can take the lock, and the stopped one does not free it;
 *  - a second run finishes the update;
 *  - a caller that never took the lock is not checked.
 * tests/schema-update-dropped-connection-db.test.php runs the page itself.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-update-lock-lost-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema update lock lost: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-update-lock-lost-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$dsn = (string)getenv('FOG_TEST_DSN');
$user = getenv('FOG_TEST_USER');
$user = false === $user ? 'root' : $user;
$pass = (string)getenv('FOG_TEST_PASS');
preg_match('/host=([^;]*)/i', $dsn, $host);
preg_match('/port=(\d+)/i', $dsn, $port);
// What PDODB needs to open a connection.
define('DATABASE_TYPE', 'mysql');
define('DATABASE_HOST', ($host[1] ?? 'localhost') . (isset($port[1]) ? ';port=' . $port[1] : ''));
define('DATABASE_USERNAME', $user);
define('DATABASE_PASSWORD', $pass);
// PDODB gets its own connection: the one above drops the database at the end.
FOG\Db\PDODB::disconnect();
FogTestHarness::getStatic('FOGBase', 'DB')->link();

$t = new FogChecks();
$db = 'fog_named_' . getmypid();
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', $dsn) . ';dbname=' . $db,
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$column = function ($sql) use ($admin) {
    return implode(',', $admin->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$lock = 'fog_schema_update.' . $db;

$admin->exec('CREATE TABLE ran (what VARCHAR(20)) ENGINE=InnoDB');

// The first run of the step loses its connection between two inserts. A
// marker row, written by another connection, tells the second run apart.
$steps = function ($answer) {
    return <<<PHP
[
    ['id' => 'gh1-before', 'run' => function (): array {
        return ["INSERT INTO `ran` VALUES ('before')"];
    }],
    ['id' => 'gh2-dropped', 'requires' => ['gh1-before'], 'run' => function (): array {
        \$db = self::\$DB;
        return [
            function () use (\$db) {
                try {
                    \$db->transaction(function () use (\$db) {
                        \$db->query("INSERT INTO `ran` VALUES ('half')");
                        dropConnectionOnce();
                        \$db->query("INSERT INTO `ran` VALUES ('whole')");
                    });
                } catch (\\Throwable \$e) {
                    return $answer;
                }
                return true;
            },
            "INSERT INTO `ran` VALUES ('same step')",
        ];
    }],
    ['id' => 'gh3-later', 'requires' => ['gh2-dropped'], 'run' => function (): array {
        return ["INSERT INTO `ran` VALUES ('later')"];
    }],
]
PHP;
};
$drop = false;
function dropConnectionOnce(): void
{
    global $drop, $admin;
    if (!$drop) {
        return;
    }
    $drop = false;
    $id = FogTestHarness::getStatic('FOGBase', 'DB')
        ->query('SELECT CONNECTION_ID() AS `id`')->fetch()->get('id');
    $admin->exec('KILL ' . (int)$id);
}

foreach (['reported' => '$e->getMessage()', 'hidden' => 'true'] as $how => $answer) {
    $file = namedFixture($steps($answer));
    $admin->exec('DELETE FROM `ran`');
    $sink->reset();
    $t->check("$how: the updater holds the lock", Schema::acquireUpdateLock() && null === Schema::updateLockLost());
    $drop = true;
    // PHP warns about the dead connection.
    $out = @Schema::runNamedSteps($exec);
    $t->check("$how: the step fails", 'gh2-dropped' === $out['failed'] && ['gh1-before'] === $out['ran']);
    $t->check("$how: nothing ran after the drop", 'before' === $column('SELECT what FROM ran'));
    $t->check("$how: the step is not recorded", 'gh1-before' === $column('SELECT snsID FROM schemaNamedSteps'));
    $t->check("$how: the lock is reported lost", is_string(Schema::updateLockLost()));
    if ('hidden' === $how) {
        $t->check(
            'hidden: the error names the step and says to run the update again',
            0 === strpos((string)$out['error'], 'gh2-dropped: ') && false !== strpos((string)$out['error'], 'Run it again')
        );
    } else {
        $t->check('reported: the error of the step is kept', 1 === $sink->count());
    }
    $t->check("$how: another updater can take the lock", '1' === $column("SELECT GET_LOCK('$lock', 10)"));
    Schema::releaseUpdateLock();
    $t->check("$how: the stopped updater does not free it", $column("SELECT IS_USED_LOCK('$lock')") === $column('SELECT CONNECTION_ID()'));
    $column("SELECT RELEASE_LOCK('$lock')");

    $locked = Schema::acquireUpdateLock();
    $out = Schema::runNamedSteps($exec);
    $t->check("$how: a second run finishes the update", $locked && null === $out['error'] && ['gh2-dropped', 'gh3-later'] === $out['ran']);
    $t->check("$how: each statement took effect once", 'before,half,whole,same step,later' === $column('SELECT what FROM ran'));
    Schema::releaseUpdateLock();
    $admin->exec('DELETE FROM schemaNamedSteps');
    unlink($file);
}

$file = namedFixture("[['id' => 'gh4-plain', 'run' => function (): array { return ['DO 1']; }]]");
$out = Schema::runNamedSteps($exec);
$t->check('a caller that took no lock is not checked', null === Schema::updateLockLost() && ['gh4-plain'] === $out['ran']);
unlink($file);

$t->finish();
