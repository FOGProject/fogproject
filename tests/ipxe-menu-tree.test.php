<?php
/**
 * The Boot Menu Order tree and Clone of iPXE menu items (#2254).
 *
 * All of it runs the real code against a fake database that holds a small
 * menu tree:
 *
 *  - PxeMenuOrder::parseParents() and plan(): the parents the order page
 *    posts, and the write order (parents first, a loop refused).
 *  - PXEMenuOptions::saveTree(): the order save sets order and parent through
 *    save(), so the submenu rules refuse a bad drop and the model's message
 *    comes back.
 *  - PXEMenuOptions::cloneItem(): the copied fields, the name, and what the
 *    copy never takes (default, order, children, a password).
 *  - Authorization: Clone resolves to ipxe.create, the add page's permission.
 *  - IpxeManagement::orderPost() wraps the writes in one transaction. The
 *    handler ends in exit, so that one is a source check.
 *
 * Usage: php tests/ipxe-menu-tree.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ipxe-menu-tree');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

use FOG\Auth\Authorization;
use FOG\Items\PXEMenuOptions;
use FOG\Util\PxeMenuOrder;

/**
 * The fake pxeMenu table and the rows save() wrote, in memory.
 */
class TreeWorld
{
    /** @var array id => the row as the database returns it */
    public $table = [];
    /** @var array bound values of each pxeMenu write */
    public $written = [];
    /** @var array every statement that named a table but pxeMenu */
    public $other = [];

    /**
     * Sets one property. A method, so a static analyzer does not narrow the
     * property to the literal and then call every later read a constant.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
        // Route::getList() (the builder labels) reads through the PDO fake:
        // it answers with the rows of the table as it is now.
        if ('table' === $name && null !== $this->pdo) {
            $rows = array_values($value);
            $this->pdo->rowCount = count($rows);
            $this->pdo->rowFactory = function ($columns, $n) use ($rows) {
                return $rows[$n - 1] ?? null;
            };
        }
    }
    /** @var FogFakePdo|null the fake PDO to feed */
    public $pdo = null;
}
$world = new TreeWorld();
$world->pdo = $db->pdo;
/*
 *   1 S1 (submenu, top)       2 S2 (submenu, in S1)      3 S3 (submenu, in S2)
 *   4 plain (top)             5 leaf (in S1)             6 S4 (submenu, top)
 */
$fixture = function (array $rows) {
    $table = [];
    foreach ($rows as $id => $row) {
        $table[$id] = [
            'pxeID' => $id,
            'pxeName' => $row[0],
            'pxeDesc' => $row[3] ?? 'desc ' . $id,
            'pxeParams' => $row[4] ?? 'echo p' . $id,
            'pxeRegOnly' => $row[5] ?? 4,
            'pxeArgs' => $row[6] ?? 'arg' . $id,
            'pxeDefault' => $row[7] ?? 0,
            'pxeHotKeyEnable' => $row[8] ?? 1,
            'pxeKeySequence' => $row[9] ?? 'k' . $id,
            'pxeOrder' => $row[10] ?? 9,
            'pxeSubmenu' => $row[1],
            'pxeParentID' => $row[2],
        ];
    }
    return $table;
};
$tree = [
    1 => ['S1', 1, null],
    2 => ['S2', 1, 1],
    3 => ['S3', 1, 2],
    4 => ['plain', 0, null],
    5 => ['leaf', 0, 1],
    6 => ['S4', 1, null],
];
$world->setField('table', $fixture($tree));
$db->responder = function ($sql, $p) use ($world) {
    $p = (array)$p;
    if (0 === strpos($sql, 'SELECT `pxeMenu`.* FROM `pxeMenu`')) {
        return $world->table[$p[':id']] ?? [];
    }
    // Is this name taken? (PXEMenuOptions::cloneItem())
    if (0 === strpos($sql, 'SELECT COUNT(*) AS `cnt` FROM `pxeMenu` WHERE `pxeName`')) {
        $n = 0;
        foreach ($world->table as $row) {
            if ($row['pxeName'] === $p[':name']) {
                $n++;
            }
        }
        return ['cnt' => $n];
    }
    // Does a submenu still hold items? (the submenu flag rule)
    if (0 === strpos($sql, 'SELECT COUNT(*) AS `cnt` FROM `pxeMenu`')) {
        $n = 0;
        foreach ($world->table as $row) {
            if ((int)$row['pxeParentID'] === (int)$p[':id']) {
                $n++;
            }
        }
        return ['cnt' => $n];
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenu`')) {
        $world->written[] = $p;
        // A write is seen by the reads after it, as inside the real
        // transaction: the model checks a parent against what was written.
        $id = (int)($p[':pxeID_insert'] ?? 0);
        if ($id > 0 && isset($world->table[$id])) {
            foreach ($p as $key => $value) {
                if (1 === preg_match('/^:(\w+)_insert$/', $key, $m)
                    && array_key_exists($m[1], $world->table[$id])
                ) {
                    $world->table[$id][$m[1]] = $value;
                }
            }
        }
        return [];
    }
    if (false !== strpos($sql, 'INSERT INTO') || false !== strpos($sql, 'UPDATE')) {
        $world->other[] = $sql;
    }
    return null;
};

/*
 * parseParents(): the shape of what the page posts.
 */
$current = [1 => 0, 2 => 1, 3 => 2, 4 => 0, 5 => 1, 6 => 0];
$bad = function ($fn) {
    try {
        $fn();
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
};
$t->check('parseParents: nothing posted keeps every parent',
    PxeMenuOrder::parseParents(null, $current) === $current);
$t->check('parseParents: a posted parent wins, the rest are kept',
    PxeMenuOrder::parseParents(['4' => '6'], $current)
        === [1 => 0, 2 => 1, 3 => 2, 4 => 6, 5 => 1, 6 => 0]);
$t->check('parseParents: blank and 0 are the top level',
    PxeMenuOrder::parseParents(['5' => '', '2' => '0', '3' => 0], $current)
        === [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0]);
foreach ([['99' => '1'], ['abc' => '1'], ['4' => '99'], ['4' => 'x'],
    ['4' => '-1'], ['4' => '1.5'], ['4' => '1 or 1'], ['4' => ['1']],
    ['0' => '1'], 'text'] as $posted) {
    $t->check(
        'parseParents refuses ' . json_encode($posted),
        $bad(function () use ($posted, $current) {
            PxeMenuOrder::parseParents($posted, $current);
        })
    );
}

/*
 * plan(): the write order and the loop check.
 */
$ids = [1, 2, 3, 4, 5, 6];
$plan = PxeMenuOrder::plan($ids, $current);
$byId = [];
foreach ($plan as $w) {
    $byId[$w['id']] = $w;
}
$t->check('plan: order is the place in the posted list, 1 to N',
    [1, 2, 3, 4, 5, 6] === [
        $byId[1]['order'], $byId[2]['order'], $byId[3]['order'],
        $byId[4]['order'], $byId[5]['order'], $byId[6]['order']
    ]);
$t->check('plan: parents are written before their children',
    array_search(1, array_column($plan, 'id'), true)
        < array_search(2, array_column($plan, 'id'), true)
    && array_search(2, array_column($plan, 'id'), true)
        < array_search(3, array_column($plan, 'id'), true));
// S1 and S2 swap places: S2 is the top item and S1 sits in it. The list names
// S1 first (an item the page left out is added at the end, so a list is not
// always parents first). S1 has to be written after S2, or the model sees S2
// still inside S1 and calls it a loop.
$swapParents = [1 => 2, 2 => 0, 3 => 2, 4 => 0, 5 => 1, 6 => 0];
$swap = PxeMenuOrder::plan($ids, $swapParents);
$t->check('plan: a swap is written top first (S2, then S1)',
    array_search(2, array_column($swap, 'id'), true)
        < array_search(1, array_column($swap, 'id'), true));
foreach ([
    'an item in itself' => [1 => 1],
    'a loop of two' => [1 => 2],
    'a loop of three' => [1 => 3],
] as $label => $change) {
    $t->check(
        'plan refuses ' . $label,
        $bad(function () use ($ids, $current, $change) {
            PxeMenuOrder::plan($ids, $change + $current);
        })
    );
}

/*
 * saveTree(): the model rules refuse a bad drop, and the message is theirs.
 */
/**
 * Runs saveTree() for the plan the page would make, and reports the result.
 *
 * @param array $parents item id => parent id, merged over the current ones
 *
 * @return array ['error' => message or '', 'written' => the writes]
 */
$drop = function (array $parents) use ($world, $ids, $current, $fixture, $tree) {
    $world->setField('table', $fixture($tree));
    $world->setField('written', []);
    $error = '';
    try {
        PXEMenuOptions::saveTree(
            PxeMenuOrder::plan($ids, $parents + $current)
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    return ['error' => $error, 'written' => $world->written];
};
$r = $drop([4 => 6]);
$t->check('saveTree: a move into a submenu is written, no error',
    '' === $r['error'] && 6 === count($r['written']));
$writeOf = function (array $written, $name) {
    foreach ($written as $w) {
        if ($w[':pxeName_insert'] === $name) {
            return $w;
        }
    }
    return [];
};
$t->check('saveTree: the moved item carries its new parent and order',
    6 === ($writeOf($r['written'], 'plain')[':pxeParentID_insert'] ?? null)
    && 4 === ($writeOf($r['written'], 'plain')[':pxeOrder_insert'] ?? null));
$t->check('saveTree: an item that stays put keeps its parent',
    1 === ($writeOf($r['written'], 'S2')[':pxeParentID_insert'] ?? null));
$r = $drop([1 => 2, 2 => 0]);
$t->check('saveTree: a swap of a submenu with its child saves, the model sees it top first',
    '' === $r['error'] && 6 === count($r['written']));
$r = $drop([4 => 0, 5 => 0]);
$t->check('saveTree: a move to the top level writes NULL',
    '' === $r['error']
    && array_key_exists(':pxeParentID_insert', $writeOf($r['written'], 'leaf'))
    && null === $writeOf($r['written'], 'leaf')[':pxeParentID_insert']);
$r = $drop([6 => 4]);
$t->check('saveTree: a parent that is not a submenu is refused, with the model message',
    'The parent menu must be an existing submenu.' === $r['error']);
$r = $drop([5 => 4]);
$t->check('saveTree: an item under a leaf is refused',
    'The parent menu must be an existing submenu.' === $r['error']);
// The page-side plan() refuses loops first. A plan that skips it, as a REST
// client or a bug could, still meets the model: S1 into S3, S3 in S2, S2 in S1.
$loopPlan = [['id' => 1, 'order' => 1, 'parent' => 3]];
$world->setField('table', $fixture($tree));
$world->setField('written', []);
$error = '';
try {
    PXEMenuOptions::saveTree($loopPlan);
} catch (\InvalidArgumentException $e) {
    $error = $e->getMessage();
}
$t->check('saveTree: a loop the plan missed is refused by the model, nothing written',
    'A menu cannot be placed inside itself.' === $error
    && 0 === count($world->written));
$world->setField('written', []);
$error = '';
try {
    PXEMenuOptions::saveTree([['id' => 99, 'order' => 1, 'parent' => 0]]);
} catch (\Exception $e) {
    $error = $e->getMessage();
}
$t->check('saveTree: an item that no longer exists is refused',
    '' !== $error && 0 === count($world->written));
// Depth: a chain of 31 submenus, 101 at the top to 131; one more is too deep.
$deep = $tree;
for ($id = 101; $id <= 132; $id++) {
    $deep[$id] = ['D' . $id, 1, 101 === $id ? null : $id - 1];
}
$deep[200] = ['mover', 0, null];
$world->setField('table', $fixture($deep));
$error = '';
try {
    PXEMenuOptions::saveTree([['id' => 200, 'order' => 1, 'parent' => 132]]);
} catch (\InvalidArgumentException $e) {
    $error = $e->getMessage();
}
$t->check('saveTree: a drop deeper than the cap is refused',
    '' !== $error && 0 === count($world->written));
$world->setField('table', $fixture($tree));

// A moved item's goto is checked against its new screen; a warning does not
// block the save.
$world->setField('table', $fixture([
    1 => ['S1', 1, null],
    2 => ['stay', 0, null, 'd', 'goto nowhere'],
    3 => ['mover', 0, null, 'd', "goto nowhere\ngoto bootme"],
    4 => ['okmover', 0, null, 'd', 'goto bootme'],
    5 => ['S2', 1, null, 'd', 'goto nowhere'],
]));
$world->setField('written', []);
$warnings = PXEMenuOptions::saveTree([
    ['id' => 2, 'order' => 1, 'parent' => 0],
    ['id' => 1, 'order' => 2, 'parent' => 0],
    ['id' => 3, 'order' => 3, 'parent' => 1],
    ['id' => 4, 'order' => 4, 'parent' => 1],
    ['id' => 5, 'order' => 5, 'parent' => 1],
]);
$t->check('saveTree: the moved item with an unknown goto gives one warning, and is saved',
    1 === count($warnings) && 5 === count($world->written)
    && false !== strpos($warnings[0], 'mover')
    && false !== strpos($warnings[0], 'nowhere'));
$t->check('saveTree: an item that stayed, a clean mover and a moved submenu give none',
    false === strpos(implode(' ', $warnings), 'stay')
    && false === strpos(implode(' ', $warnings), 'okmover')
    && false === strpos(implode(' ', $warnings), 'S2'));

/*
 * cloneItem()
 */
$world->setField('table', $fixture([
    1 => ['S1', 1, null],
    7 => ['tool', 0, 1, 'The tool', "echo hi\nsleep 1", 4, 'a b c', 1, 1, 'w', 3],
    8 => ['kid', 0, 7],
]));
$world->setField('written', []);
$world->setField('other', []);
$copy = (new PXEMenuOptions(7))->cloneItem();
$w = $world->written[0] ?? [];
$t->check('clone: exactly one item is written (no child, no password)',
    1 === count($world->written) && 0 === count($world->other));
$t->check('clone: the name is <name>_copy',
    'tool_copy' === ($w[':pxeName_insert'] ?? null));
$t->check('clone: description, params, regMenu, args, hotkey, keysequence are copied',
    'The tool' === ($w[':pxeDesc_insert'] ?? null)
    && "echo hi\nsleep 1" === ($w[':pxeParams_insert'] ?? null)
    && 4 === (int)($w[':pxeRegOnly_insert'] ?? -1)
    && 'a b c' === ($w[':pxeArgs_insert'] ?? null)
    && 1 === (int)($w[':pxeHotKeyEnable_insert'] ?? -1)
    && 'w' === ($w[':pxeKeySequence_insert'] ?? null));
$t->check('clone: the parent is copied',
    1 === (int)($w[':pxeParentID_insert'] ?? -1));
$t->check('clone: default is 0, though the original is the default',
    0 === (int)($w[':pxeDefault_insert'] ?? -1));
$t->check('clone: the order is blank, though the original has one',
    array_key_exists(':pxeOrder_insert', $w)
    && null === $w[':pxeOrder_insert']);
$t->check('clone: submenu is copied as 0 for a plain item',
    0 === (int)($w[':pxeSubmenu_insert'] ?? -1));
$t->check('clone: the object returned is the saved copy',
    'tool_copy' === $copy->get('name'));

// A submenu copies as a submenu, empty: its children stay where they are.
$world->setField('written', []);
(new PXEMenuOptions(1))->cloneItem();
$w = $world->written[0] ?? [];
$t->check('clone: a submenu is copied as a submenu, and alone',
    1 === count($world->written)
    && 1 === (int)($w[':pxeSubmenu_insert'] ?? -1)
    && 'S1_copy' === ($w[':pxeName_insert'] ?? null));
$t->check('clone: a top level item has no parent in the copy',
    array_key_exists(':pxeParentID_insert', $w)
    && null === $w[':pxeParentID_insert']);

// _copy2, _copy3, ... until the name is free.
$world->setField('table', $fixture([
    1 => ['tool', 0, null],
    2 => ['tool_copy', 0, null],
    3 => ['tool_copy2', 0, null],
]));
$world->setField('written', []);
(new PXEMenuOptions(1))->cloneItem();
$t->check('clone: the name skips _copy and _copy2 when they are taken',
    'tool_copy3' === ($world->written[0][':pxeName_insert'] ?? null));
// The name column is 100 characters: the copy gives up the end of the name.
$long = str_repeat('n', 100);
$world->setField('table', $fixture([1 => [$long, 0, null]]));
$world->setField('written', []);
(new PXEMenuOptions(1))->cloneItem();
$name = (string)($world->written[0][':pxeName_insert'] ?? '');
$t->check('clone: a 100 character name still fits, and ends in _copy',
    100 === strlen($name) && '_copy' === substr($name, -5));

/*
 * Authorization: Clone is a create.
 */
$t->check('clone resolves to ipxe.create on a POST',
    'ipxe.create' === Authorization::resolvePagePermission('ipxe', 'clonemenu', true));
$t->check('clone resolves to ipxe.create on a GET too',
    'ipxe.create' === Authorization::resolvePagePermission('ipxe', 'clonemenu', false));
$t->check('the order page still resolves to ipxe.edit',
    'ipxe.edit' === Authorization::resolvePagePermission('ipxe', 'order', true));
$t->check('the add page resolves to the same permission as clone',
    Authorization::resolvePagePermission('ipxe', 'add', false)
        === Authorization::resolvePagePermission('ipxe', 'clonemenu', true));

/*
 * The order save is one transaction. orderPost() ends in exit, so the source
 * is read: saveTree() must sit between beginTransaction() and commit(), and
 * the failure path must roll back.
 */
$page = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/IpxeManagement.php'
);
$t->check('orderPost: saveTree() runs between beginTransaction() and commit()',
    1 === preg_match(
        '/beginTransaction\(\);\s*try\s*\{\s*\$warnings = PXEMenuOptions::saveTree\(\$plan\);\s*\$db->commit\(\);/',
        $page
    ));
$t->check('orderPost: a failure rolls back',
    false !== strpos($page, '$db->rollBack();'));

$t->finish();
