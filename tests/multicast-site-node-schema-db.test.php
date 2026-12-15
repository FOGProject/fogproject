<?php
/**
 * The named step gh2892-multicast-site-node, run on a real database (#2892
 * phase 1, slice S0).
 *
 * Builds multicastSessions as it was before the step (no msNodeID, no
 * msParentID), runs every statement of the shipped step, and checks:
 *  - the step runs a second time and every statement answers true;
 *  - deleting a site node sets msNodeID to NULL and keeps the session;
 *  - deleting a parent sets msParentID to NULL and keeps the child;
 *  - the unique key refuses a second child for one (parent, site node), and
 *    allows many rows whose msParentID is NULL.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/multicast-site-node-schema-db.test.php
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
    echo "SKIP multicast site node schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('multicast-site-node-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

// The two tables the step touches, in their shape before the step.
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` ('
    . '`ngmID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`ngmID`)'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TABLE `multicastSessions` ('
    . '`msID` int(11) NOT NULL AUTO_INCREMENT, '
    . "`msName` varchar(250) NOT NULL DEFAULT '', "
    . 'PRIMARY KEY (`msID`)) ENGINE=InnoDB'
);

Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh2892-multicast-site-node' === $candidate['id']) {
        $step = $candidate;
    }
}
if (!$t->check('the step is shipped', null !== $step)) {
    $t->finish();
}

// Every statement of the step, in order. A callable answers true or an error.
$runStep = static function () use ($step): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $bad = [];
    foreach ($step['run']() as $statement) {
        $got = is_callable($statement) ? $statement() : $statement;
        if (true !== $got) {
            $bad[] = (string)$got;
        }
    }
    return $bad;
};

$t->check('the step runs on the old shape', [] === $runStep());
$t->check('the step runs a second time', [] === $runStep());

$columns = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'multicastSessions'"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check('msNodeID exists', in_array('msNodeID', $columns, true));
$t->check('msParentID exists', in_array('msParentID', $columns, true));
$fks = $pdo->query(
    "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'multicastSessions' "
    . "AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
)->fetchAll(\PDO::FETCH_COLUMN);
sort($fks);
$t->check(
    'exactly the two foreign keys exist after two runs: ' . implode(',', $fks),
    ['fk_multicastSessions_msNodeID', 'fk_multicastSessions_msParentID'] === $fks
);

// SET NULL on a deleted node.
$pdo->exec('INSERT INTO `nfsGroupMembers` VALUES (1), (2)');
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`) VALUES (10, 'parent')");
$pdo->exec(
    "INSERT INTO `multicastSessions` (`msID`, `msName`, `msNodeID`, `msParentID`) "
    . "VALUES (11, 'child', 1, 10)"
);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$row = $pdo->query('SELECT * FROM `multicastSessions` WHERE `msID` = 11')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'deleting a node keeps the session and sets msNodeID to NULL',
    is_array($row) && null === $row['msNodeID'] && '10' === (string)$row['msParentID']
);

// SET NULL on a deleted parent.
$pdo->exec(
    "INSERT INTO `multicastSessions` (`msID`, `msName`, `msNodeID`, `msParentID`) "
    . "VALUES (12, 'child2', 2, 10)"
);
$pdo->exec('DELETE FROM `multicastSessions` WHERE `msID` = 10');
$row = $pdo->query('SELECT * FROM `multicastSessions` WHERE `msID` = 12')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'deleting a parent keeps the child and sets msParentID to NULL',
    is_array($row) && null === $row['msParentID'] && '2' === (string)$row['msNodeID']
);

// The unique key: one child for each (parent, site node).
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`) VALUES (20, 'parent2')");
$pdo->exec('INSERT INTO `nfsGroupMembers` VALUES (3)');
$pdo->exec(
    "INSERT INTO `multicastSessions` (`msName`, `msNodeID`, `msParentID`) "
    . "VALUES ('c1', 3, 20)"
);
$refused = false;
try {
    $pdo->exec(
        "INSERT INTO `multicastSessions` (`msName`, `msNodeID`, `msParentID`) "
        . "VALUES ('c2', 3, 20)"
    );
} catch (\PDOException $e) {
    $refused = 1062 === (int)$e->errorInfo[1];
}
$t->check('a second child for one (parent, node) is refused (1062)', $refused);

// Rows with no parent never collide: NULL is distinct in a unique key.
$pdo->exec("INSERT INTO `multicastSessions` (`msName`) VALUES ('a'), ('b')");
$pdo->exec("INSERT INTO `multicastSessions` (`msName`, `msNodeID`) VALUES ('c', 3), ('d', 3)");
$t->check('rows with a NULL parent do not collide', true);

$t->finish();
