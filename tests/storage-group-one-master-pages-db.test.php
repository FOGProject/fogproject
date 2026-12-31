<?php
/**
 * The pages keep one master for each storage group (#4582).
 *
 * The node page moves the master flag to the node that is saved with it. A node
 * that a storage group page moves into a group with nodes arrives as a normal
 * node. A second master that a group has already does not go away.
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
$node->replaceMaster();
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
$t->check('also in a group that has nodes and no master: ' . json_encode($got), [1 => '1/0', 2 => '1/0'] === $got);
$got = $move([2 => [2, 1, 1]], [2]);
$t->check('alone in an empty group it stays the master: ' . json_encode($got), [2 => '1/1'] === $got);
$got = $move($both, [1, 3]);
$t->check('a node that is in the group already keeps its flag: ' . json_encode($got), [1 => '1/1', 2 => '2/1', 3 => '1/0'] === $got);
$got = $move([1 => [1, 1, 1], 2 => [1, 1, 1], 3 => [2, 0, 1]], [1, 3]);
$t->check('two masters of before keep their flags: ' . json_encode($got), [1 => '1/1', 2 => '1/1', 3 => '1/0'] === $got);

$got = $move([2 => [2, 1, 1], 3 => [2, 1, 1]], [3, 2]);
$t->check('two masters into an empty group: none stays a master: ' . json_encode($got), [2 => '1/0', 3 => '1/0'] === $got);

// The page tells the user which moved master is a normal node now.
$told = static function (array $seeded, array $ids) use ($seed) {
    $seed($seeded);
    $group = new StorageGroup(1);
    (new \ReflectionMethod(StorageGroup::class, 'addNode'))->invoke($group, $ids);
    $page = new \FOG\Pages\StorageGroupManagement();
    $obj = new \ReflectionProperty($page, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, $group);
    $method = new \ReflectionMethod($page, '_madeNormalText');
    $method->setAccessible(true);
    return $method->invoke($page);
};
$text = $told($both, [2, 3]);
$t->check("the page names the moved master only: $text", 1 === preg_match('/No longer a master node, .*: node2\.$/', $text));
$text = $told([1 => [1, 1, 1], 2 => [2, 1, 0], 3 => [2, 0, 1]], [2, 3]);
$t->check("a disabled master and a normal node: no text ($text)", '' === $text);
$text = $told([2 => [2, 1, 1]], [2]);
$t->check("a master that stays one: no text ($text)", '' === $text);

// The page of the group.
$warning = static function (array $seeded) use ($seed) {
    $seed($seeded);
    $page = new \FOG\Pages\StorageGroupManagement();
    $obj = new \ReflectionProperty($page, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, new StorageGroup(1));
    $method = new \ReflectionMethod($page, '_twoMastersWarning');
    $method->setAccessible(true);
    return $method->invoke($page);
};
$html = $warning([1 => [1, 1, 1], 2 => [1, 1, 1], 3 => [1, 0, 1]]);
$t->check('the page names the two masters: ' . $html, false !== strpos($html, 'alert-warning') && false !== strpos($html, 'node1, node2.') && false === strpos($html, 'node3'));
$t->check('one enabled master: no warning', '' === $warning([1 => [1, 1, 1], 2 => [1, 1, 0], 3 => [2, 1, 1]]));

// A user who may not see node 2 gets the warning without its name.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) {
        if ('storagenode' === $arguments['node'] && 2 === $arguments['id']) {
            $arguments['allowed'] = false;
        }
    }
);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['storagegroup.read']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
$html = $warning([1 => [1, 1, 1], 2 => [1, 1, 1]]);
$t->check('a node that the user may not see is not named: ' . $html, false !== strpos($html, 'node1.') && false === strpos($html, 'node2'));

$t->finish();
