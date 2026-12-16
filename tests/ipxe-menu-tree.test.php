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

/**
 * The harness fake, plus the scalar PDODB::get('total') gives.
 *
 * PXEMenuOptionsManager::exists() reads `get('total')` and expects a number.
 * The harness fake flattens a column to a list, and a list is always true.
 * The responder sets $scalar for that query, and get() hands it out once.
 */
class TreeFakeDb extends FogFakeDb
{
    /** @var int|null the value get('total') answers next */
    public $scalar = null;

    public function get($field = '')
    {
        if ('total' === $field && null !== $this->scalar) {
            $value = $this->scalar;
            $this->scalar = null;
            return $value;
        }
        return parent::get($field);
    }
}
$db = new TreeFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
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
    /** @var int[] the items that have a password */
    public $passwords = [];
    /** @var array the bound values of each password copy */
    public $copies = [];
    /** @var array the bound values of each network copy (#2313) */
    public $networkCopies = [];
    /** @var bool whether the password copy fails */
    public $copyFails = false;
    /** @var bool whether the DELETE of a pxeMenu row fails */
    public $deleteFails = false;
    /** @var int[] the pxeMenu ids deleted */
    public $deleted = [];
    /** @var bool whether the read of the password store fails */
    public $storeFails = false;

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
        // The factory reads the table live, so a write shows in the next list.
        if ('table' === $name && null !== $this->pdo) {
            $this->pdo->rowCount = count($value);
            $this->pdo->rowFactory = function ($columns, $n) {
                return array_values($this->table)[$n - 1] ?? null;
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
            'pxeWinpeID' => null,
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
$db->nextInsertId = 99;
$db->responder = function ($sql, $p) use ($world, $db) {
    $p = (array)$p;
    if (0 === strpos($sql, 'SELECT `pxeMenu`.* FROM `pxeMenu`')) {
        return $world->table[$p[':id']] ?? [];
    }
    // Is this name taken? PXEMenuOptionsManager::exists() sends a COUNT as
    // `total` and binds `name` and `id` (see FOGManagerController).
    if (false !== strpos($sql, 'AS `total`')) {
        $n = 0;
        foreach ($world->table as $row) {
            if ($row['pxeName'] === ($p['name'] ?? null)) {
                $n++;
            }
        }
        $db->scalar = $n;
        return [['total' => $n]];
    }
    // The items on one screen: a submenu's children, or the top menu.
    if (0 === strpos($sql, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeParentID`')) {
        $rows = [];
        foreach ($world->table as $row) {
            $isTop = false !== strpos($sql, 'IS NULL');
            $parent = $row['pxeParentID'];
            if ($isTop ? null === $parent : (int)$parent === (int)$p[':id']) {
                $rows[] = ['pxeID' => $row['pxeID']];
            }
        }
        return $rows;
    }
    // save() of a loaded item is UPDATE ... SET <changed columns> WHERE
    // <id>. Seen as the same write as an INSERT of those columns: the :x_set
    // params become :x_insert and the id joins them.
    if (0 === strpos($sql, 'UPDATE `pxeMenu` SET')
        && false !== strpos($sql, ':fog_pk_id')
    ) {
        // The columns it did not write keep their stored value, so the whole
        // row is what the assertions below read, as before.
        $asInsert = [':pxeID_insert' => $p[':fog_pk_id']];
        foreach ((array)($world->table[(int)$p[':fog_pk_id']] ?? []) as $col => $value) {
            $asInsert[':' . $col . '_insert'] = $value;
        }
        foreach ($p as $key => $value) {
            if (1 === preg_match('/^:(\w+)_set$/', $key, $m)) {
                $asInsert[':' . $m[1] . '_insert'] = $value;
            }
        }
        $p = $asInsert;
        $sql = 'INSERT INTO `pxeMenu`';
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
    // The password store (#2254): which items have one, and Clone's copy.
    if (0 === strpos($sql, 'SELECT `pmpMenuID` FROM `pxeMenuPasswords`')) {
        if ($world->storeFails) {
            $db->error = 'store unreadable';
            $db->errorCode = 2006;
            return [];
        }
        $db->error = false;
        $rows = [];
        foreach ($world->passwords as $id) {
            $rows[] = ['pmpMenuID' => $id];
        }
        return $rows;
    }
    if (0 === strpos($sql, 'INSERT INTO `pxeMenuPasswords`')
        && false !== strpos($sql, 'SELECT')
    ) {
        $world->copies[] = $p;
        $db->error = $world->copyFails ? 'copy failed' : false;
        $db->affected = $world->copyFails ? 0 : 1;
        return [];
    }
    // The networks an item is limited to (#2313): Clone's copy.
    if (0 === strpos($sql, 'INSERT INTO `pxeMenuScopes`')) {
        $world->networkCopies[] = $p;
        $db->error = false;
        $db->affected = 1;
        return [];
    }
    // The audit row of the network copy.
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM `pxeMenu`')) {
        $world->deleted[] = $p;
        $db->error = $world->deleteFails ? 'delete failed' : false;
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

// A loop already in the stored data does not block an order save. Only a
// loop with a row whose parent changes is refused.
$legacy = [8 => 9, 9 => 8, 10 => 0, 11 => 0];
$legacyIds = [8, 9, 10, 11];
$plans = null;
try {
    $plans = PxeMenuOrder::plan($legacyIds, $legacy, $legacy);
} catch (\InvalidArgumentException $e) {
    $plans = null;
}
$t->check('plan: a loop already in the data does not block an order-only save',
    is_array($plans) && 4 === count($plans));
$plans = null;
try {
    $plans = PxeMenuOrder::plan($legacyIds, [10 => 8] + $legacy, $legacy);
} catch (\InvalidArgumentException $e) {
    $plans = null;
}
$t->check('plan: a row moved under a stored loop, but not on it, is not refused',
    is_array($plans) && 4 === count($plans));
$t->check('plan: a change that makes a new loop is refused with the current parents',
    $bad(function () {
        PxeMenuOrder::plan([1, 2], [1 => 2, 2 => 1], [1 => 0, 2 => 1]);
    }));
$t->check('plan: a loop entered at an unchanged row is refused when another row on it changed',
    $bad(function () {
        // 2 stays under 1; 1 moves under 2. The walk meets the loop at 2,
        // which did not change, so every row on the loop must be looked at.
        PxeMenuOrder::plan([2, 1], [1 => 2, 2 => 1], [1 => 0, 2 => 1]);
    }));
$t->check('plan: a change that closes a loop through a stored one is refused',
    $bad(function () use ($legacyIds, $legacy) {
        // 9 moves under 10 and 10 moves under 9: a new loop of changed
        // rows, beside the stored loop.
        PxeMenuOrder::plan(
            $legacyIds,
            [9 => 10, 10 => 9] + $legacy,
            $legacy
        );
    }));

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

// The warnings are the ones the move adds, for every item (changeWarnings).
// A warning does not block the save.
$world->setField('table', $fixture([
    1 => ['S1', 1, null],
    2 => ['stay', 0, null, 'd', 'goto mover'],
    3 => ['mover', 0, null, 'd', 'goto bootme'],
    4 => ['badmover', 0, null, 'd', "goto other\ngoto nowhere"],
    5 => ['S2', 1, null, 'd', 'goto nowhere'],
    6 => ['other', 0, null, 'd', 'goto bootme'],
]));
$world->setField('written', []);
$warnings = PXEMenuOptions::saveTree([
    ['id' => 3, 'order' => 1, 'parent' => 1],
    ['id' => 4, 'order' => 2, 'parent' => 1],
    ['id' => 5, 'order' => 3, 'parent' => 1],
]);
$all = implode(' | ', $warnings);
$t->check('saveTree: the three moves are saved though they warn',
    3 === count($world->written));
$t->check('saveTree: an item that stays put and has goto <moved item> warns',
    1 === preg_match('/Item stay: .*mover/', $all));
// A tree save moves several items, so every warning names its item.
$t->check('saveTree: a moved item gets all its own warnings, named',
    1 === preg_match('/Item badmover: .*other/', $all)
    && 1 === preg_match('/Item badmover: .*nowhere/', $all));
$t->check('saveTree: a clean item, a clean mover and a submenu give none',
    false === strpos($all, 'Item other:') && false === strpos($all, 'Item mover:')
    && false === strpos($all, 'Item S2:') && 3 === count($warnings));
$t->check('saveTree: no warning is listed twice',
    count($warnings) === count(array_unique($warnings)));
// A move that makes a label collide: M defines :install and moves into S,
// where N defines :install too. M gets its own warning for it.
$collideRows = $fixture([
    1 => ['S', 1, null],
    2 => ['N', 0, 1, 'd', ":install\necho n"],
    3 => ['M', 0, null, 'd', ":install\ngoto install"],
]);
$world->setField('table', $collideRows);
$warnings = PXEMenuOptions::saveTree([['id' => 3, 'order' => 1, 'parent' => 1]]);
$t->check('saveTree: a moved item whose label now collides on its new screen warns',
    1 === count($warnings)
    && 0 === strpos($warnings[0], 'Item M: ')
    && false !== strpos($warnings[0], 'install'));
// The moved item's name is the label: "install" defines no :install in its
// params, and N on S does. N's goto install now jumps to N's own block, and
// the builder's :install for the moved item comes after it. N reports it.
$world->setField('table', $fixture([
    1 => ['S', 1, null],
    2 => ['N', 0, 1, 'd', ":install\necho n"],
    3 => ['install', 0, null, 'd', 'echo plain'],
]));
$warnings = PXEMenuOptions::saveTree([['id' => 3, 'order' => 1, 'parent' => 1]]);
$t->check('saveTree: a moved item whose name is a label on its new screen warns',
    1 === count($warnings) && 0 === strpos($warnings[0], 'Item N: ')
    && false !== strpos($warnings[0], ':install'));
// A moved submenu: its name is a label on its new screen too.
$world->setField('table', $fixture([
    1 => ['S', 1, null],
    2 => ['N', 0, 1, 'd', ":tools\necho n"],
    3 => ['tools', 1, null],
]));
$warnings = PXEMenuOptions::saveTree([['id' => 3, 'order' => 1, 'parent' => 1]]);
$t->check('saveTree: a moved submenu whose name is a label there warns',
    1 === count($warnings) && 0 === strpos($warnings[0], 'Item N: ')
    && false !== strpos($warnings[0], ':tools'));
// The same two items, M staying on the top menu: no warning.
$world->setField('table', $collideRows);
$warnings = PXEMenuOptions::saveTree([['id' => 3, 'order' => 1, 'parent' => 0]]);
$t->check('saveTree: the same item left on its own screen gives none',
    [] === $warnings);
// Only the changed fields are written, and an item that changes neither is
// left alone.
$world->setField('table', $fixture([6 => ['other', 0, null, 'd', 'goto bootme']]));
$world->setField('written', []);
PXEMenuOptions::saveTree([['id' => 6, 'order' => 9, 'parent' => 0]]);
$t->check('saveTree: an item that keeps its order and parent is not written',
    0 === count($world->written));
// A legacy row that is already against a rule (a default item in a
// submenu) is not refused for an order-only save.
$world->setField('table', $fixture([
    1 => ['S1', 1, null],
    2 => ['legacy', 0, 1, 'd', 'echo x', 4, '', 1],
]));
$world->setField('written', []);
$error = '';
try {
    PXEMenuOptions::saveTree([['id' => 2, 'order' => 5, 'parent' => 1]]);
} catch (\Exception $e) {
    $error = $e->getMessage();
}
$t->check('saveTree: an order-only save of a legacy default-in-submenu row passes',
    '' === $error && 1 === count($world->written)
    && 5 === ($world->written[0][':pxeOrder_insert'] ?? null));
// A drop that moves the default item into a submenu is refused with the
// default rule's message, and nothing is written.
$world->setField('table', $fixture([
    1 => ['S1', 1, null],
    4 => ['dflt', 0, null, 'd', 'echo x', 4, '', 1],
]));
$world->setField('written', []);
$error = '';
$class = '';
try {
    PXEMenuOptions::saveTree([['id' => 4, 'order' => 9, 'parent' => 1]]);
} catch (\Exception $e) {
    $error = $e->getMessage();
    $class = get_class($e);
}
$t->check('saveTree: moving the default item into a submenu is a clean refusal',
    \InvalidArgumentException::class === $class
    && false !== strpos($error, 'The default item must be on the top menu')
    && 0 === count($world->written));
// A subtree moves whole: its deepest item must still fit under the cap.
$deep = $tree;
for ($id = 101; $id <= 131; $id++) {
    $deep[$id] = ['D' . $id, 1, 101 === $id ? null : $id - 1];
}
$deep[300] = ['branch', 1, null];
$deep[301] = ['twig', 1, 300];
$world->setField('table', $fixture($deep));
$world->setField('written', []);
$error = '';
$class = '';
try {
    PXEMenuOptions::saveTree([['id' => 300, 'order' => 9, 'parent' => 131]]);
} catch (\Exception $e) {
    $error = $e->getMessage();
    $class = get_class($e);
}
$t->check('saveTree: a subtree whose deepest item would pass the cap is refused, nothing written',
    \InvalidArgumentException::class === $class
    && false !== strpos($error, 'levels deep')
    && 0 === count($world->written));
$world->setField('written', []);
unset($deep[301]);
$world->setField('table', $fixture($deep));
PXEMenuOptions::saveTree([['id' => 300, 'order' => 9, 'parent' => 131]]);
$t->check('saveTree: the same move without the twig fits',
    1 === count($world->written));
$world->setField('table', $fixture($tree));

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
$t->check('clone: the networks are copied from the original, to the copy',
    1 === count($world->networkCopies)
    && 7 === ($world->networkCopies[0][':from'] ?? null)
    && (int)$copy->get('id') === ($world->networkCopies[0][':to'] ?? null));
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

// A clone of a protected item is protected: the hash is copied (#2254).
$world->setField('table', $fixture([7 => ['tool', 0, null]]));
$world->setField('passwords', [7]);
$world->setField('copies', []);
$world->setField('deleted', []);
$copy = (new PXEMenuOptions(7))->cloneItem(3);
$t->check('clone: a protected item\'s password is copied to the copy',
    1 === count($world->copies)
    && 7 === ($world->copies[0][':from'] ?? null)
    && (int)$copy->get('id') === ($world->copies[0][':to'] ?? null)
    && 3 === ($world->copies[0][':by'] ?? null)
    && [] === $world->deleted);
// An open item copies no password.
$world->setField('passwords', []);
$world->setField('copies', []);
(new PXEMenuOptions(7))->cloneItem(3);
$t->check('clone: an open item copies no password',
    [] === $world->copies);
// The copy fails: the new item is removed, and the clone is refused.
$world->setField('passwords', [7]);
$world->setField('copyFails', true);
$world->setField('deleted', []);
$msg = '';
try {
    (new PXEMenuOptions(7))->cloneItem(3);
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
$t->check('clone: a failed password copy removes the copy and refuses',
    false !== strpos($msg, 'so the clone was removed')
    && 1 === count($world->deleted));
// The removal fails too: the message names the open copy.
$world->setField('deleteFails', true);
$msg = '';
try {
    (new PXEMenuOptions(7))->cloneItem(3);
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
$t->check('clone: when the removal fails too, the message names the open copy',
    false !== strpos($msg, 'Delete tool_copy now'));
$world->setField('copyFails', false);
$world->setField('deleteFails', false);
$db->error = false;
// The store cannot be read: Clone fails closed. It treats the item as
// protected and tries the copy; that fails too, so the clone is refused.
$world->setField('passwords', []);
$world->setField('storeFails', true);
$world->setField('copyFails', true);
$world->setField('copies', []);
$world->setField('deleted', []);
$msg = '';
try {
    (new PXEMenuOptions(7))->cloneItem(3);
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
$t->check('clone: an unreadable password store refuses, never an open copy',
    1 === count($world->copies)
    && 1 === count($world->deleted)
    && false !== strpos($msg, 'so the clone was removed'));
$world->setField('storeFails', false);
$world->setField('copyFails', false);
$world->setField('passwords', []);
$db->error = false;
$db->errorCode = false;

// POST sub=clonemenu with no id: an item that does not exist is refused as a
// bad request (InvalidArgumentException is the page's 400), nothing written.
$world->setField('written', []);
$class = '';
try {
    (new PXEMenuOptions())->cloneItem();
} catch (\Exception $e) {
    $class = get_class($e);
}
$t->check('clone: no item is a refusal, and nothing is written',
    \InvalidArgumentException::class === $class
    && 0 === count($world->written));

// A copy of an item that defines a :label warns: the copy sits on the same
// screen, so the label is defined twice there.
$world->setField('table', $fixture([
    7 => ['tool', 0, null, 'd', ":again\necho hi\ngoto again"],
    8 => ['plain', 0, null, 'd', 'echo hi'],
]));
// The page builds the message before the clone, so the real private method
// is called, on the original item.
$cloneMessage = new \ReflectionMethod(
    \FOG\Pages\IpxeManagement::class,
    '_cloneMessage'
);
$cloneMessage->setAccessible(true);
$msg = (string)$cloneMessage->invoke(null, new PXEMenuOptions(7));
$t->check('clone: a copy of an item that defines a label warns',
    0 === strpos($msg, 'Menu cloned! ') && false !== strpos($msg, 'again'));
$msg = (string)$cloneMessage->invoke(null, new PXEMenuOptions(8));
$t->check('clone: a copy of a plain item gives the plain message',
    'Menu cloned!' === $msg);
$msg = (string)$cloneMessage->invoke(null, new PXEMenuOptions());
$t->check('clone: no item gives the plain message (the build refuses it)',
    'Menu cloned!' === $msg);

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
$t->check('clonemenuPost: the success message carries the copy\'s warnings',
    1 === preg_match(
        '/handleAddPost\(\s*\'Ipxe\',\s*\'IPXE_ADD\',\s*self::_cloneMessage\(\$this->obj\)/',
        $page
    ));
$t->check('orderPost: a failure rolls back',
    false !== strpos($page, '$db->rollBack();'));

$t->finish();
