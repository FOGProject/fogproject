<?php
/**
 * The named step gh2974-node-identities, run on a real database (#2974).
 *
 * Builds nfsGroupMembers as it was before the step, runs every statement of
 * the shipped step twice, and checks:
 *  - nodeIdentities and nodeReportNonces exist, and one foreign key exists
 *    exactly once after two runs;
 *  - deleting a node record removes its key;
 *  - one row for each node record, and a fingerprint may repeat (several
 *    records share one machine);
 *  - a nonce is stored once.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/node-identities-schema-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node identities schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('node-identities-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` ('
    . '`ngmID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`ngmID`)'
    . ') ENGINE=InnoDB'
);

Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh2974-node-identities' === $candidate['id']) {
        $step = $candidate;
    }
}
if (!$t->check('the step is shipped', null !== $step)) {
    $t->finish();
}

$runStep = static function () use ($step, $pdo): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $bad = [];
    foreach ($step['run']() as $statement) {
        if (is_callable($statement)) {
            $got = $statement();
        } else {
            $pdo->exec($statement);
            $got = true;
        }
        if (true !== $got) {
            $bad[] = (string)$got;
        }
    }
    return $bad;
};

$t->check('the step runs on the old shape', [] === $runStep());
$t->check('the step runs a second time', [] === $runStep());

$fks = $pdo->query(
    "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'nodeIdentities' "
    . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'exactly one foreign key exists after two runs: ' . implode(',', $fks),
    ['fk_nodeIdentities_niNodeID'] === $fks
);

$fp = str_repeat('a', 64);
$pdo->exec('INSERT INTO `nfsGroupMembers` VALUES (1), (2)');
$ins = $pdo->prepare(
    'INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`) VALUES (?, ?, ?)'
);
$ins->execute([1, 'k', $fp]);
$ins->execute([2, 'k', $fp]);
$t->check(
    'two node records may share one fingerprint',
    2 === (int)$pdo->query('SELECT COUNT(*) FROM `nodeIdentities`')->fetchColumn()
);
$refused = false;
try {
    $ins->execute([1, 'k2', str_repeat('b', 64)]);
} catch (\PDOException $e) {
    $refused = 1062 === (int)$e->errorInfo[1];
}
$t->check('a second key row for one node record is refused (1062)', $refused);
$refused = false;
try {
    $ins->execute([99, 'k', $fp]);
} catch (\PDOException $e) {
    $refused = 1452 === (int)$e->errorInfo[1];
}
$t->check('a key for a missing node record is refused (1452)', $refused);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$left = $pdo->query('SELECT `niNodeID` FROM `nodeIdentities`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('deleting a node record removes its key only', ['2'] === array_map('strval', $left));

$non = $pdo->prepare('INSERT INTO `nodeReportNonces` (`nrnNonce`, `nrnFingerprint`, `nrnTime`) VALUES (?, ?, ?)');
$non->execute([str_repeat('c', 64), $fp, 1]);
$refused = false;
try {
    $non->execute([str_repeat('c', 64), $fp, 2]);
} catch (\PDOException $e) {
    $refused = 1062 === (int)$e->errorInfo[1];
}
$t->check('a nonce is stored once (1062)', $refused);

$t->finish();
