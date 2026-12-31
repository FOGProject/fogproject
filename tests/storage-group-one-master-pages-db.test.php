<?php
/**
 * The pages keep one master for each storage group (#4582).
 *
 * The node page moves the master flag to the node that is saved with it. A node
 * that a storage group page moves into a group with a master arrives as a
 * normal node. A second master that a group has already does not go away.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/storage-group-one-master-pages-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP one master for each storage group, pages: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('onemaster');
$t = new FogChecks();
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one'), (2, 'two')");
$seed = static function (array $nodes) use ($pdo) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($nodes as $id => list($group, $master, $enabled)) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES ($id, 'node$id', $group, '$master', '$enabled', '/images', '/images', '127.0.0.$id', 'u', 'p', 10)"
        );
    }
};
$nodes = static function () use ($pdo) {
    $out = [];
    foreach ($pdo->query('SELECT `ngmID`, `ngmGroupID`, `ngmIsMasterNode` FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[(int)$row[0]] = $row[1] . '/' . (int)$row[2];
    }
    return $out;
};

// What a page does: it says that it replaces the master.
$seed([1 => [1, 1, 1], 2 => [1, 0, 1]]);
$node = (new StorageNode(2))->set('isMaster', 1);
$error = '';
try {
    $node->save();
} catch (\Exception $e) {
    $error = $e->getCode() . ' ' . $e->getMessage();
}
$t->check("a save refuses a second master and names the first (got '$error')", 0 === strpos($error, '409 Storage node node1 is the master'));
$node->replacesMaster = true;
$t->check('a page that replaces the master can save', (bool)$node->save() && [1 => '1/1', 2 => '1/1'] === $nodes());

// Group 1 has master 1, group 2 has master 2 and node 3.
$move = static function (array $seeded, array $ids) use ($seed, $nodes) {
    $seed($seeded);
    // Through reflection: phpstan sees the stand-in of another test here.
    (new \ReflectionMethod(StorageGroup::class, 'addNode'))->invoke(new StorageGroup(1), $ids);
    return $nodes();
};
$both = [1 => [1, 1, 1], 2 => [2, 1, 1], 3 => [2, 0, 1]];
$got = $move($both, ['2', '3']);
$t->check('a master that moves into a group with a master arrives as a normal node: ' . json_encode($got), [1 => '1/1', 2 => '1/0', 3 => '1/0'] === $got);
$got = $move([1 => [1, 0, 1], 2 => [2, 1, 1]], [2]);
$t->check('it stays a master in a group that has none: ' . json_encode($got), [1 => '1/0', 2 => '1/1'] === $got);
$got = $move([1 => [1, 1, 0], 2 => [2, 1, 1]], [2]);
$t->check('a disabled master does not count: ' . json_encode($got), [1 => '1/1', 2 => '1/1'] === $got);
$got = $move($both, [1, 3]);
$t->check('a node that is in the group already keeps its flag: ' . json_encode($got), [1 => '1/1', 2 => '2/1', 3 => '1/0'] === $got);
$got = $move([1 => [1, 1, 1], 2 => [1, 1, 1], 3 => [2, 0, 1]], [1, 3]);
$t->check('two masters of before keep their flags: ' . json_encode($got), [1 => '1/1', 2 => '1/1', 3 => '1/0'] === $got);

$t->finish();
