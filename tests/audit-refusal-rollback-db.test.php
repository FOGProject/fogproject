<?php
/**
 * A refusal inside a transaction that rolls back leaves exactly one DENIED
 * audit row (#3392).
 *
 * The rollback takes the row Audit::record() wrote, so it is written again.
 * More than one piece of code watches the rollback, and identify() saves the
 * request's current row again. Neither may add a second row.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/audit-refusal-rollback-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP audit refusal rollback: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';

use FOG\Audit\Audit;

FogTestHarness::boot('audit-refusal-rollback-db');
FogTestHarness::fakeDb();

$name = wsafeSetup();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
directoryTestBindPdodb(
    new \PDO(
        directoryTestDsn($name),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
        ]
    )
);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');
$look = wsafePdo($name);
$denied = function () use ($look) {
    return (int)$look->query("SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied'")->fetchColumn();
};
$row = ['type' => 'api.write', 'outcome' => Audit::DENIED, 'createdBy' => 'tester'];

$t = new FogChecks();

$refused = function ($work) use ($DB) {
    Audit::restoreCurrent(null);
    try {
        $DB->transaction(static function () use ($work) {
            $work();
            throw new \RuntimeException('refused');
        });
    } catch (\RuntimeException $e) {
    }
};

$was = $denied();
$refused(function () use ($row) {
    Audit::record($row);
});
$t->check('record(): one DENIED row (' . ($denied() - $was) . ')', 1 === $denied() - $was);

$was = $denied();
$refused(function () use ($row) {
    Audit::record($row);
    Audit::identify('host', 1, 'h1');
});
$t->check('identify() inside the transaction: one DENIED row (' . ($denied() - $was) . ')', 1 === $denied() - $was);

$was = $denied();
$refused(function () use ($row) {
    Audit::record($row);
});
Audit::identify('host', 1, 'h1');
$t->check('identify() after the rollback: one DENIED row (' . ($denied() - $was) . ')', 1 === $denied() - $was);

$t->finish();
