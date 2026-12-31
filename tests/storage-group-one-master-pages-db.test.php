<?php
/**
 * The pages keep one master for each storage group (#4582).
 *
 * A save on the node page takes the master flag from the other nodes only when
 * it makes the node an enabled master of the group. The master choice of the
 * group page takes an enabled node of the group, or changes nothing. A node that
 * a storage group page moves into a group with nodes arrives as a normal node. A
 * second master that a group has already does not go away.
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
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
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
$t->check('a page that replaces the master can save', (bool)$node->save() && [1 => '1/0', 2 => '1/1'] === $nodes());

// The real node page. Nothing answers at the address of a node.
class OneMasterNodePage extends \FOG\Pages\StorageNodeManagement
{
    use EfdPageStub;
}
class OneMasterGroupPage extends \FOG\Pages\StorageGroupManagement
{
    use EfdPageStub;
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class () {
    public function isAvailable($urls)
    {
        return array_fill(0, count((array)$urls), false);
    }
});
$answer = static function () {
    $body = (array)json_decode((string)$GLOBALS['efd_last_body'], true);
    return (string)($body['warning'] ?? $body['error'] ?? $body['msg'] ?? '');
};
$lost = 'No longer a master node, because a storage group can have only one: ';
$movedText = 'No longer a master node, because a moved node arrives as a normal node: ';
// Opens the page of node 1, changes $change (null = the box is off) and saves.
$edit = static function (array $seeded, array $change, ?callable $between = null) use ($seed, $nodes, $answer) {
    $seed($seeded);
    foreach (efdForms(efdParse(efdRender(OneMasterNodePage::class, 'storagenode')), 'storagenode') as list($tab, $form)) {
        if ('storagenode-general' === $tab) {
            $post = efdDefaults(efdElements($form));
        }
    }
    $post['fog_base'] = json_encode(efdBaseline(OneMasterNodePage::class, 'storagenode'));
    if ($between) {
        $between();
    }
    $post = array_filter(array_merge($post, $change), static function ($value) {
        return null !== $value;
    });
    $GLOBALS['efd_last_body'] = '';
    list($status) = efdPost(OneMasterNodePage::class, 'storagenode', 'storagenode-general', $post);
    return [$status, $nodes(), $answer()];
};
$expect = static function ($what, array $got, array $want, string $names, ?string $text = null) use ($t, $lost) {
    $says = '' === $names
        ? false === strpos($got[2], 'No longer a master')
        : false !== strpos($got[2], ($text ?? $lost) . $names . '.');
    $t->check("$what: " . json_encode($got), 202 === $got[0] && $want === $got[1] && $says);
};
$two = [1 => [1, 1, 1], 2 => [1, 1, 1]];
$expect('two masters, only Max Clients changes: both stay', $edit($two, ['maxClients' => 11]), [1 => '1/1', 2 => '1/1'], '');
$t->check('Max Clients is stored', 11 === (int)$pdo->query('SELECT `ngmMaxClients` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn());
$expect('two masters, the box goes off: the other one is the master', $edit($two, ['isMaster' => null]), [1 => '1/0', 2 => '1/1'], '');
$expect('two masters, one is disabled: the other one stays', $edit($two, ['isEnabled' => null]), [1 => '1/1', 2 => '1/1'], '');
$expect('the box goes on: the other one loses the flag', $edit([1 => [1, 0, 1], 2 => [1, 1, 1], 3 => [2, 1, 1]], ['isMaster' => 'on']), [1 => '1/1', 2 => '1/0', 3 => '2/1'], 'node2');
$expect('a disabled master goes on', $edit([1 => [1, 1, 0], 2 => [1, 1, 1]], ['isEnabled' => 'on']), [1 => '1/1', 2 => '1/0'], 'node2');
$expect('a disabled master that stays disabled takes nothing', $edit([1 => [1, 1, 0], 2 => [1, 1, 1]], ['maxClients' => 11]), [1 => '1/1', 2 => '1/1'], '');
$expect('a disabled node that gets the box takes nothing', $edit([1 => [1, 0, 0], 2 => [1, 1, 1]], ['isMaster' => 'on']), [1 => '1/1', 2 => '1/1'], '');
$expect('a master that comes from another group', $edit([1 => [2, 1, 1], 2 => [1, 1, 1], 3 => [2, 1, 1]], ['storagegroupID' => 1]), [1 => '1/1', 2 => '1/0', 3 => '2/1'], 'node2');
// The page shows a normal node, and node 2 is the master. Before the save,
// another user makes both of them masters. The stored row counts.
$expect('the row counts, not the page', $edit([1 => [1, 0, 1], 2 => [1, 1, 1]], ['maxClients' => 11], static function () use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1'");
}), [1 => '1/1', 2 => '1/1'], '');
// The page shows a master, and another user turned the flag off meanwhile.
$expect('a flag that another user turned off does not come back', $edit($two, ['maxClients' => 11], static function () use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 1");
}), [1 => '1/0', 2 => '1/1'], '');
// Another save holds the row of node 2, and this one cannot wait for it.
$other = efdConnect((string)$pdo->query('SELECT DATABASE()')->fetchColumn());
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$got = $edit([1 => [1, 0, 1], 2 => [1, 1, 1]], ['isMaster' => 'on'], static function () use ($other) {
    $other->beginTransaction();
    $other->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 2 FOR UPDATE')->fetchAll();
});
$other->rollBack();
$t->check('a save that cannot lock the other nodes stores nothing: ' . json_encode($got), 500 === $got[0] && [1 => '1/0', 2 => '1/1'] === $got[1]);

// The add page.
$add = static function (array $boxes) use ($seed, $nodes, $answer) {
    $seed([1 => [1, 1, 1], 2 => [2, 1, 1]]);
    $GLOBALS['efd_last_body'] = '';
    efdRequest('storagenode', '', $boxes + ['storagenode' => 'added', 'ip' => '127.0.0.9', 'user' => 'u', 'pass' => 'p',
        'storagegroupID' => 1, 'maxClients' => 10, 'path' => '/images', 'ftppath' => '/images', 'sshport' => 22, 'ftpport' => 21]);
    try {
        (new OneMasterNodePage())->addPost();
    } catch (EfdSent $sent) {
        $GLOBALS['efd_last_body'] = json_encode($sent->body);
    }
    return [201 === ($sent->status ?? 0) ? 202 : 0, array_values($nodes()), $answer()];
};
$expect('a new enabled master takes the flag', $add(['isMaster' => 'on', 'isEnabled' => 'on']), ['1/0', '2/1', '1/1'], 'node1');
$expect('a new disabled master takes nothing', $add(['isMaster' => 'on']), ['1/1', '2/1', '1/1'], '');
$expect('a new normal node takes nothing', $add(['isEnabled' => 'on']), ['1/1', '2/1', '1/0'], '');

// The group page: its General tab picks no master, and its master choice can
// pick each of the two.
$group = static function (string $tab, array $post, ?array $seeded = null, ?callable $before = null) use ($seed, $nodes, $answer) {
    $seed($seeded ?? [1 => [1, 1, 1], 2 => [1, 1, 1], 3 => [2, 1, 1]]);
    if ($before) {
        $before();
    }
    $GLOBALS['efd_last_body'] = '';
    $GLOBALS['filter_input_array_fixture'] = $post;
    list($status) = efdPost(OneMasterGroupPage::class, 'storagegroup', $tab, $post);
    return [$status, $nodes(), $answer()];
};
$expect('the General tab of the group', $group('storagegroup-general', ['storagegroup' => 'one', 'description' => 'new']), [1 => '1/1', 2 => '1/1', 3 => '2/1'], '');
$expect('the group page picks the first master', $group('storagegroup-storagenode', ['confirmmaster' => 1, 'master' => '1']), [1 => '1/1', 2 => '1/0', 3 => '2/1'], 'node2');
$expect('the group page picks the second master', $group('storagegroup-storagenode', ['confirmmaster' => 1, 'master' => '2']), [1 => '1/0', 2 => '1/1', 3 => '2/1'], 'node1');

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

$pick = static function ($master, array $seeded) use ($group) {
    return $group('storagegroup-storagenode', ['confirmmaster' => 1, 'master' => $master], $seeded);
};
$expect('the node that is the master already', $pick('1', [1 => [1, 1, 1], 2 => [1, 0, 1]]), [1 => '1/1', 2 => '1/0'], '');
$expect('a disabled node that is the only master already', $pick('1', [1 => [1, 1, 0], 2 => [1, 0, 1]]), [1 => '1/1', 2 => '1/0'], '');
$expect('the present master is disabled', $pick('2', [1 => [1, 1, 0], 2 => [1, 0, 1]]), [1 => '1/0', 2 => '1/1'], 'node1');
$expect('a blank choice', $pick('', [1 => [1, 1, 1], 2 => [1, 0, 1]]), [1 => '1/0', 2 => '1/0'], '');
$refused = static function ($what, array $got, int $status, array $want, string $says) use ($t) {
    $t->check("$what changes nothing: " . json_encode($got), $status === $got[0] && $want === $got[1] && false !== strpos($got[2], $says));
};
$refused('a disabled pick', $pick('2', [1 => [1, 1, 1], 2 => [1, 0, 0]]), 400, [1 => '1/1', 2 => '1/0'], 'Enable it first');
$refused('a disabled pick of two masters', $pick('2', [1 => [1, 1, 1], 2 => [1, 1, 0]]), 400, [1 => '1/1', 2 => '1/1'], 'Enable it first');
$refused('a node that moved to another group', $pick('2', [1 => [1, 1, 1], 2 => [2, 0, 1]]), 400, [1 => '1/1', 2 => '2/0'], 'is not in this storage group');
// The server refuses one write of the two, each in turn.
foreach (['1' => 'the new master', '0' => 'the old master'] as $flag => $which) {
    $pdo->exec("CREATE TRIGGER `refuse_flag` BEFORE UPDATE ON `nfsGroupMembers` FOR EACH ROW"
        . " IF NEW.`ngmIsMasterNode` = '$flag' AND OLD.`ngmIsMasterNode` <> '$flag' THEN"
        . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
    $refused("a failed write of $which", $pick('2', [1 => [1, 1, 1], 2 => [1, 0, 1]]), 500, [1 => '1/1', 2 => '1/0'], 'Storage Group Update Failed');
    if ('0' === (string)$flag) {
        // On the node page the node itself is written first.
        $refused('a node save that cannot change the other master', $edit([1 => [1, 0, 1], 2 => [1, 1, 1]], ['isMaster' => 'on']), 500, [1 => '1/0', 2 => '1/1'], 'Storage Node Update Failed');
    }
    $pdo->exec('DROP TRIGGER `refuse_flag`');
}
$refused('a post with no choice', $group('storagegroup-storagenode', ['confirmmaster' => 1], [1 => [1, 1, 1], 2 => [1, 0, 1]]), 400, [1 => '1/1', 2 => '1/0'], 'Choose a storage node');

foreach ([['1'], '0', '-1', '1x', ' 1', "1\n", 'null'] as $bad) {
    $refused('the choice ' . json_encode($bad), $pick($bad, [1 => [1, 1, 1], 2 => [1, 0, 1]]), 400, [1 => '1/1', 2 => '1/0'], 'Choose a storage node');
}

// Two nodes move into group 1. Node 3 goes there as a normal node, and node 2
// stays the master. The write of node 2 fails, or another request holds node 1.
$pdo->exec("CREATE TRIGGER `refuse_move` BEFORE UPDATE ON `nfsGroupMembers` FOR EACH ROW"
    . " IF OLD.`ngmID` = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF");
$move = ['confirmadd' => 1, 'additems' => [2, 3]];
$seeded = [1 => [1, 0, 1], 2 => [2, 1, 1], 3 => [2, 1, 1]];
$refused('a move that fails after its first write', $group('storagegroup-storagenode', $move, $seeded), 500, [1 => '1/0', 2 => '2/1', 3 => '2/1'], 'Storage Group Update Failed');
$pdo->exec('DROP TRIGGER `refuse_move`');
$seeded = [1 => [1, 1, 1], 2 => [2, 1, 1], 3 => [2, 0, 1]];
$got = $group('storagegroup-storagenode', $move, $seeded, static function () use ($other) {
    $other->beginTransaction();
    $other->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 1");
});
$other->rollBack();
$refused('a move while another request clears the master', $got, 500, [1 => '1/1', 2 => '2/1', 3 => '2/0'], 'Storage Group Update Failed');
$expect('a move of two nodes', $group('storagegroup-storagenode', $move, $seeded), [1 => '1/1', 2 => '1/0', 3 => '1/0'], 'node2', $movedText);
// One post moves node 2 and makes it the master. It says who lost the flag.
$expect('a move that also makes the node the master', $group('storagegroup-storagenode', ['additems' => [2], 'confirmmaster' => 1, 'master' => '2'] + $move, $seeded), [1 => '1/0', 2 => '1/1', 3 => '2/0'], 'node1');
$refused('a move with a disabled pick', $group('storagegroup-storagenode', $move + ['confirmmaster' => 1, 'master' => '3'], [3 => [2, 0, 0]] + $seeded), 400, [1 => '1/1', 2 => '2/1', 3 => '2/0'], 'Enable it first');

// The page tells the user which moved master is a normal node now.
$told = static function (array $seeded, array $ids) use ($seed) {
    $seed($seeded);
    $group = new StorageGroup(1);
    (new \ReflectionMethod(StorageGroup::class, 'addNode'))->invoke($group, $ids);
    $page = new \FOG\Pages\StorageGroupManagement();
    $obj = new \ReflectionProperty($page, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, $group);
    $method = new \ReflectionMethod($page, '_lostMastersText');
    $method->setAccessible(true);
    return $method->invoke($page, []);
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
$t->check('the page names the two masters: ' . $html, false !== strpos($html, 'alert-warning') && false !== strpos($html, 'node1, node2.') && false !== strpos($html, 'use &quot;Make master&quot;') && false === strpos($html, 'node3'));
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
// Through reflection, as addNode() above.
$says = new \ReflectionMethod(StorageNode::class, 'replacedMastersText');
$text = $says->invoke(null, [1 => 'node1', 2 => 'node2']);
$t->check("the answer of a save does not name it: $text", $lost . 'node1.' === $text);
$text = $says->invoke(null, [2 => 'node2']);
$t->check("it says that there is one: $text", 0 === strpos($text, 'Another storage node') && false === strpos($text, 'node2'));
$t->check('a node that the user may not see is not named: ' . $html, false !== strpos($html, 'node1.') && false === strpos($html, 'node2'));

$t->finish();
