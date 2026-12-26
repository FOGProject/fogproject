<?php
/**
 * Replay-safe observer attribution when upgrading existing inventory.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP inventory observer schema: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/named-schema-db.php';
FogTestHarness::boot('schema-named-gh3089-inventory-observer-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables'];
foreach (['inventory', 'remoteApplyObjects', 'peerExportIdentity', 'hostFactState'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest[$table]['create']));
}
$pdo->exec('ALTER TABLE inventory DROP COLUMN iObserverServerID, DROP COLUMN iObservation');
$a = str_repeat('a', 32);
$b = str_repeat('b', 32);
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1,?)')->execute([$a]);
$pdo->exec("INSERT INTO inventory (iID,iHostID,iObservedAt,iOtherTag) VALUES
    (1,11,'2026-01-02 03:04:05','local'),(2,12,'2026-01-02 03:04:05','received'),
    (3,13,'2026-01-03 03:04:05','reported again'),(4,14,NULL,'no report')");
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'inventory', 1, 2, '{}', ?, 0),
    (?, 'inventory', 2, 3, '{}', ?, 0)")->execute([
        $b,'{"collectedAt":"2026-01-02 03:04:05"}',$b,'{"collectedAt":"2026-01-02 03:04:05"}',
    ]);
$pdo->exec("INSERT INTO hostFactState (hfsHostID,hfsKind,hfsHash) VALUES
    (11,'inventory','previous'),(12,'inventory','previous'),(14,'inventory','previous')");
$step = null;
foreach (\FOG\Items\Schema::namedSteps() as $candidate) {
    if ($candidate['id'] === 'gh3089-inventory-observer') {
        $step = $candidate;
        break;
    }
}
$t->check('the inventory observer step is registered', $step !== null);
if ($step === null) {
    $t->finish();
}
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
$run = static function () use ($step, $sink, $execute): ?string {
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$execute($statement, $step['id'], $statements)) {
            return $sink->first();
        }
    }
    return null;
};
$error = $run();
$t->check('upgrade classifies a received row, a newer native report and an unobserved row: ' . $error,
    $error === null && [$a,$b,$a,''] === $pdo->query('SELECT iObserverServerID FROM inventory ORDER BY iID')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('upgrade preserves tags and does not invent a snapshot',
    ['local','received','reported again','no report'] === $pdo->query('SELECT iOtherTag FROM inventory ORDER BY iID')->fetchAll(\PDO::FETCH_COLUMN)
    && 4 === (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE iObservation IS NULL')->fetchColumn());
$t->check('upgrade asks the agent of a local and of a received row without a snapshot again',
    ['','','previous'] === $pdo->query('SELECT hfsHash FROM hostFactState ORDER BY hfsHostID')->fetchAll(\PDO::FETCH_COLUMN));
$pdo->exec("UPDATE inventory SET iObservation='{}' WHERE iID=1");
// An observation has no binding, so only its observer says that it is received.
$pdo->prepare("INSERT INTO inventory (iID,iHostID,iObservedAt,iObserverServerID,iObservation)
    VALUES (5,15,'2026-01-02 03:04:05',?,'{}')")->execute([$b]);
$pdo->exec("UPDATE hostFactState SET hfsHash='fresh' WHERE hfsHostID=11");
$error = $run();
$t->check('replay keeps current provenance and a hash from a later receipt', $error === null
    && '{}' === $pdo->query('SELECT iObservation FROM inventory WHERE iID=1')->fetchColumn()
    && 'fresh' === $pdo->query('SELECT hfsHash FROM hostFactState WHERE hfsHostID=11')->fetchColumn());
$t->check('replay keeps the observer of a received observation',
    $b === $pdo->query('SELECT iObserverServerID FROM inventory WHERE iID=5')->fetchColumn());
$t->finish();
