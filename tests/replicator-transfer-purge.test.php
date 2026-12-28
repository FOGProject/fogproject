<?php
/**
 * The replicator logs a purge of transfer tokens that failed (#4130).
 *
 * PDODB::query() answers its object also when the statement failed. Only its
 * error says so. FOGReplicator::_purgeExpiredTransfers() compared the answer
 * with false, so a purge that failed on every cycle left no line in the log.
 *
 * Usage: php tests/replicator-transfer-purge.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Service\FOGReplicator;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('replicator-transfer-purge');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/** The replicator class is abstract. */
class PurgeProbe extends FOGReplicator
{
    protected function descriptor()
    {
        return [];
    }
}

if (!defined('DATABASE_USERNAME')) {
    define('DATABASE_USERNAME', 'fogmaster');
}
$log = tempnam(sys_get_temp_dir(), 'purge');
if (false === $log) {
    exit(1);
}
register_shutdown_function(function () use ($log) {
    @unlink($log);
});
FogTestHarness::setStatic('FOG\Service\FOGService', 'log', $log);

/**
 * Runs one purge.
 *
 * @param object      $db    the fake database
 * @param string      $log   the log of the service
 * @param bool|string $error what the DELETE leaves in the error of the database
 *
 * @return array the number of DELETE statements, and the log text
 */
function purgeRun($db, string $log, $error): array
{
    file_put_contents($log, '');
    $deletes = 0;
    $db->responder = function ($sql) use ($db, $error, &$deletes) {
        $db->error = false;
        if (0 === strpos($sql, 'DELETE FROM `contentTransfers`')) {
            $deletes++;
            $db->error = $error;
            return [];
        }
        return null;
    };
    $purge = new \ReflectionMethod(FOGReplicator::class, '_purgeExpiredTransfers');
    if (PHP_VERSION_ID < 80100) {
        $purge->setAccessible(true);
    }
    $purge->invoke((new \ReflectionClass(PurgeProbe::class))->newInstanceWithoutConstructor());
    return [$deletes, (string)file_get_contents($log)];
}

list($deletes, $text) = purgeRun($db, $log, false);
$t->check('a purge that works runs one DELETE and logs nothing (got: ' . trim($text) . ')', 1 === $deletes && '' === $text);
list($deletes, $text) = purgeRun($db, $log, 'the server has gone away');
$t->check(
    'a purge that failed is in the log (got: ' . trim($text) . ')',
    1 === $deletes && false !== strpos($text, 'Removing expired transfer tokens failed')
);

$t->finish();
