<?php
/**
 * iPXE boot menu submenus, to any depth (#2254).
 *
 * Two halves:
 *
 *  - The model. The REAL PXEMenuOptions::save() runs against a fake database
 *    that holds a small menu tree. Each refusal is checked: a parent that is
 *    not a submenu, a parent that does not exist, a bad value, the item as its
 *    own parent, a loop of two and of three levels, and clearing the submenu
 *    flag while items sit in it. ancestors() is checked, with a loop of
 *    corrupt data that must stop at the cap.
 *  - The boot menu. IpxeBootMenu is run by the boot-menu renderer. The top
 *    menu lists only the top level and shows a submenu as a stub that asks
 *    boot.php for it. menuItem() draws the direct children, points :fog.back at
 *    the parent or the top, and refuses what the client may not see. A client
 *    can post any menuitem id, so a hidden item AND a visible item under a
 *    hidden ancestor, at any depth, are refused.
 *
 * Each rendered scenario runs in its own process, as in
 * bootmenu-ipxe-output.test.php.
 *
 * Usage: php tests/ipxe-submenu.test.php [path/to/IpxeBootMenu.php]
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = $argv[1] ?? $root . '/packages/web/src/Boot/IpxeBootMenu.php';

FogTestHarness::boot('ipxe-submenu');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

use FOG\Items\PXEMenuOptions;

/*
 * The model half: a tree of five items in a fake pxeMenu table.
 *
 *   1 S1 (submenu)
 *     2 S2 (submenu)
 *       3 S3 (submenu)
 *     5 leaf item
 *   4 plain item (not a submenu)
 */
/**
 * The fake table and the rows save() wrote, in memory.
 */
class SubmenuWorld
{
    /** @var array id => the row as the database returns it */
    public $table = [];
    /** @var array bound values of each pxeMenu write */
    public $written = [];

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
    }
}
$world = new SubmenuWorld();
$setRows = function (array $rows) use ($world) {
    $table = [];
    foreach ($rows as $id => $row) {
        $table[$id] = [
            'pxeID' => $id,
            'pxeName' => $row[0],
            'pxeDesc' => '',
            'pxeParams' => '',
            'pxeRegOnly' => 2,
            'pxeArgs' => null,
            'pxeDefault' => 0,
            'pxeHotKeyEnable' => 0,
            'pxeKeySequence' => '',
            'pxeOrder' => null,
            'pxeSubmenu' => $row[1],
            'pxeParentID' => $row[2],
            'pxeWinpeID' => null,
        ];
    }
    $world->setField('table', $table);
};
$tree = [
    1 => ['S1', 1, null],
    2 => ['S2', 1, 1],
    3 => ['S3', 1, 2],
    4 => ['plain', 0, null],
    5 => ['leaf', 0, 1],
];
$setRows($tree);
$db->responder = function ($sql, $p) use ($world) {
    $p = (array)$p;
    if (0 === strpos($sql, 'SELECT `pxeMenu`.* FROM `pxeMenu`')) {
        return $world->table[$p[':id']] ?? [];
    }
    if (0 === strpos($sql, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeParentID`')) {
        $rows = [];
        foreach ($world->table as $row) {
            if ((int)$row['pxeParentID'] === (int)$p[':id']) {
                $rows[] = ['pxeID' => $row['pxeID']];
            }
        }
        return $rows;
    }
    // A new item is an INSERT; a loaded one, save()'s UPDATE of the changed
    // columns, keyed by :fog_pk_id (a manager's mass UPDATE has none).
    if (0 === strpos($sql, 'INSERT INTO `pxeMenu`')
        || (0 === strpos($sql, 'UPDATE `pxeMenu` SET')
            && false !== strpos($sql, ':fog_pk_id'))
    ) {
        $world->written[] = $p;
        return [];
    }
    return null;
};

/**
 * Whether save() refuses, for item $id (0 is a new item) given the fields set.
 *
 * @param int   $id     the item to load, or 0 for a new one
 * @param array $fields field => value to set
 *
 * @return bool
 */
$refused = function ($id, array $fields) use ($world) {
    $item = new PXEMenuOptions($id ?: '');
    if (!$id) {
        $item->set('name', 'fog.new');
    }
    foreach ($fields as $k => $v) {
        $item->set($k, $v);
    }
    $world->setField('written', []);
    try {
        $item->save();
    } catch (\InvalidArgumentException $e) {
        return !count($world->written);
    }
    return false;
};
/**
 * The pxeParentID save() wrote, or 'nothing written'.
 *
 * @param int   $id     the item to load, or 0 for a new one
 * @param array $fields field => value to set
 *
 * @return mixed
 */
$wroteParent = function ($id, array $fields) use ($world) {
    $item = new PXEMenuOptions($id ?: '');
    if (!$id) {
        $item->set('name', 'fog.new');
    }
    foreach ($fields as $k => $v) {
        $item->set($k, $v);
    }
    $world->setField('written', []);
    $item->save();
    // :_insert on a new item, :_set on a loaded one (only changed columns).
    $w = count($world->written) ? $world->written[0] : null;
    if (null === $w) {
        return 'nothing written';
    }
    if (array_key_exists(':pxeParentID_insert', $w)) {
        return $w[':pxeParentID_insert'];
    }
    return array_key_exists(':pxeParentID_set', $w)
        ? $w[':pxeParentID_set']
        : 'nothing written';
};

$t->check('a new item may sit in a submenu',
    1 === $wroteParent(0, ['parent' => 1]));
$t->check('the parent may be posted as a string',
    2 === $wroteParent(0, ['parent' => '2']));
foreach ([null, '', '  ', 0, '0'] as $blank) {
    $t->check(
        'a blank parent ' . json_encode($blank) . ' is stored as NULL',
        null === $wroteParent(0, ['parent' => $blank])
    );
}
$t->check('a parent that is not a submenu is refused',
    $refused(0, ['parent' => 4]));
$t->check('a parent that does not exist is refused',
    $refused(0, ['parent' => 99]));
foreach (['abc', '-3', '1.5', '1 or 1', [1]] as $bad) {
    $t->check(
        'a parent of ' . json_encode($bad) . ' is refused',
        $refused(0, ['parent' => $bad])
    );
}
$t->check('an item cannot be its own parent',
    $refused(1, ['parent' => 1]));
$t->check('a loop of two is refused (S1 into S2, which is in S1)',
    $refused(1, ['parent' => 2]));
$t->check('a loop of three levels is refused (S1 into S3, S3 in S2, S2 in S1)',
    $refused(1, ['parent' => 3]));
$t->check('a move that makes no loop is kept (S3 into S1)',
    1 === $wroteParent(3, ['parent' => 1]));
$t->check('an item can move to the top level (S3 to NULL)',
    null === $wroteParent(3, ['parent' => '']));
$t->check('a submenu with items in it cannot stop being one',
    $refused(1, ['submenu' => 0]));
// A name that becomes a label the builder writes itself would take over
// every goto to it; Back would run that item.
foreach (['fog.back', 'MENU', 'bootme', 'console_set'] as $taken) {
    $t->check(
        'the name ' . $taken . ' is refused',
        $refused(0, ['name' => $taken])
    );
}
$t->check('a name that is close to a builder label is kept',
    1 === $wroteParent(0, ['name' => 'fog.back2', 'parent' => 1]));

// Depth: a chain of 32 submenus, 101 at the top and 132 at the bottom. An
// item under 131 has 31 parents, which menuItem() can walk; an item under
// 132 would have 32, which it refuses, so the save refuses it first.
$deep = $tree;
for ($id = 101; $id <= 132; $id++) {
    $deep[$id] = ['D' . $id, 1, 101 === $id ? null : $id - 1];
}
$setRows($deep);
$t->check('an item 31 levels deep is kept',
    131 === $wroteParent(0, ['parent' => 131]));
$t->check('an item 32 levels deep is refused',
    $refused(0, ['parent' => 132]));
// A moved submenu takes its items with it. S1 holds S2, which holds S3:
// two levels below S1. Under 130 (29 parents) S1 would have 30 parents and
// S3 32, too deep; under 128 S3 lands at 30 and fits.
$t->check('a submenu whose items would end too deep is refused',
    $refused(1, ['parent' => 130]));
$t->check('a submenu whose items still fit is kept',
    128 === $wroteParent(1, ['parent' => 128]));
$setRows($tree);
// The default item (#2254): the countdown runs on the top menu only.
$t->check('an item inside a submenu cannot be made the default',
    $refused(5, ['default' => 1]));
$t->check('a submenu cannot be made the default',
    $refused(1, ['default' => 1]));
// Only the default changes, so only it is written: not a parent write, any write.
$plain = new PXEMenuOptions(4);
$plain->set('default', 1);
$world->setField('written', []);
$plain->save();
$t->check('a plain top-menu item can be the default',
    1 === count($world->written)
    && array_key_exists(':pxeDefault_set', $world->written[0]));
$withDefault = $world->table;
$withDefault[4]['pxeDefault'] = 1;
$world->setField('table', $withDefault);
$t->check('the default item cannot be moved into a submenu',
    $refused(4, ['parent' => 1]));
$t->check('the default item cannot be made a submenu',
    $refused(4, ['submenu' => 1]));
$setRows($tree);
// Deleting a submenu (#2254): its items would fall to the top menu, where a
// goto fog.back fails. S1 holds S2 and leaf; S2 holds S3.
$leftBehind = function (array $ids) {
    try {
        PXEMenuOptions::assertNoItemsLeftBehind($ids);
    } catch (\InvalidArgumentException $e) {
        return 409 === $e->getCode();
    }
    return false;
};
$t->check('delete: a submenu that still holds items is refused, 409',
    $leftBehind([1]));
$t->check('delete: a submenu deleted with all it holds is allowed',
    !$leftBehind([1, 2, 3, 5]));
$t->check('delete: a submenu with nothing in it, or a plain item, is allowed',
    !$leftBehind([3]) && !$leftBehind([4]));
$t->check('delete: one item deep in the set still counts (S2 without S3)',
    $leftBehind([1, 2, 5]));
$destroyRefused = false;
try {
    (new PXEMenuOptions(1))->destroy();
} catch (\InvalidArgumentException $e) {
    $destroyRefused = true;
}
$t->check('delete: the edit page delete, destroy(), takes the same rule',
    $destroyRefused);
// Route::deletemass() cannot run outside a server, so this reads its source.
// The guard must sit in the outermost-call block (where the admin lockout
// guard is), before the cascade starts: the method body is read in full by
// brace depth, and the guard block by the same rule.
$blockAfter = function ($src, $marker) {
    $at = strpos($src, $marker);
    if (false === $at) {
        return '';
    }
    $open = strpos($src, '{', $at);
    $depth = 0;
    $len = strlen($src);
    for ($i = $open; $i < $len; $i++) {
        if ('{' === $src[$i]) {
            $depth++;
        } elseif ('}' === $src[$i] && 0 === --$depth) {
            return substr($src, $open, $i - $open + 1);
        }
    }
    return '';
};
$routeSrc = (string)file_get_contents(
    $root . '/packages/web/src/Router/Route.php'
);
$massBody = $blockAfter($routeSrc, 'public static function deletemass(');
$outerBlock = $blockAfter($massBody, 'if (self::$_deleteDepth < 1)');
$t->check('delete: deletemass runs the guard on the outermost call',
    false !== strpos(
        $outerBlock,
        'PXEMenuOptions::assertNoItemsLeftBehind((array)$itemIDs)'
    )
    && false !== strpos($outerBlock, "if ('pxemenuoptions' === \$classname)"));
$t->check('a submenu whose only items are submenus still has items (S2)',
    $refused(2, ['submenu' => 0]));
$t->check('a submenu with no items can stop being one (S3)',
    !$refused(3, ['submenu' => 0]));
$t->check('an item with no items in it can become a submenu',
    !$refused(4, ['submenu' => 1]));

$ids = function (array $items) {
    return array_map(function ($i) {
        return (int)$i->get('id');
    }, $items);
};
$t->check('ancestors(): nearest first, to the top',
    [2, 1] === $ids((new PXEMenuOptions(3))->ancestors()));
$t->check('ancestors(): a top level item has none',
    [] === (new PXEMenuOptions(1))->ancestors());
// A parent that was deleted without the foreign key: the walk stops there.
$setRows([7 => ['orphan', 0, 88]]);
$t->check('ancestors(): stops at a parent that does not exist',
    [] === (new PXEMenuOptions(7))->ancestors());
// Corrupt data: 8 and 9 name each other. The cap ends the walk.
$setRows([8 => ['A', 1, 9], 9 => ['B', 1, 8]]);
$loop = (new PXEMenuOptions(8))->ancestors();
$t->check('ancestors(): a loop in the data stops at the cap of 32',
    PXEMenuOptions::MAX_DEPTH === count($loop));
$setRows($tree);

/*
 * The boot menu half.
 */

/**
 * Renders one scenario and returns the script it printed.
 *
 * @param array $request the request fields
 * @param array $rows    the extra menu rows
 *
 * @return string
 */
$render = function (array $request, array $rows, array $more = []) use ($renderer, $classFile) {
    $scenario = [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'] + $request,
        'menuRows' => $rows,
    ] + $more;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    );
    return (string)shell_exec($cmd);
};
/**
 * The names the `item` lines of a menu list, in order.
 *
 * @param string $out the script
 *
 * @return string[]
 */
$itemsOf = function ($out) {
    // Only the lines after the last :MENU: the top menu is a separate
    // script in a refusal, and a submenu has one.
    $at = strrpos($out, "\n:MENU\n");
    $menu = false === $at ? $out : substr($out, $at);
    preg_match_all('/^item (?:--key \S+ )?([^-\s]\S*) /m', $menu, $m);
    return $m[1];
};

/*
 *   100 sub.a (submenu, top)               "Tools menu"
 *     101 item.b                            params B_PARAMS
 *     102 sub.c (submenu)                   params C_PARAMS, which is unused
 *       103 item.d                          params D_PARAMS
 *   104 item.top                            params TOP_PARAMS
 *   110 sub.hidden (submenu, regMenu 3)     shown only with debug
 *     111 sub.vis (submenu, regMenu 2)      visible, under a hidden parent
 *       112 item.deep (regMenu 2)           visible, two levels under it
 *   113 item.hiddenleaf (regMenu 3, under sub.a)
 *   120, 121 name each other                corrupt data
 */
$rows = [
    ['id' => 100, 'name' => 'sub.a', 'description' => 'Tools menu',
        'submenu' => 1, 'params' => 'echo A_PARAMS'],
    ['id' => 101, 'name' => 'item.b', 'parent' => 100,
        'params' => 'echo B_PARAMS'],
    ['id' => 102, 'name' => 'sub.c', 'parent' => 100, 'submenu' => 1,
        'description' => 'More tools', 'params' => 'echo C_PARAMS'],
    ['id' => 103, 'name' => 'item.d', 'parent' => 102,
        'params' => 'echo D_PARAMS'],
    ['id' => 104, 'name' => 'item.top', 'params' => 'echo TOP_PARAMS'],
    ['id' => 110, 'name' => 'sub.hidden', 'regMenu' => '3', 'submenu' => 1,
        'params' => 'echo HIDDEN_PARAMS'],
    ['id' => 111, 'name' => 'sub.vis', 'parent' => 110, 'submenu' => 1,
        'params' => 'echo VIS_PARAMS'],
    ['id' => 112, 'name' => 'item.deep', 'parent' => 111,
        'params' => 'echo DEEP_PARAMS'],
    ['id' => 113, 'name' => 'item.hiddenleaf', 'parent' => 100,
        'regMenu' => '3', 'params' => 'echo HIDDENLEAF_PARAMS'],
    ['id' => 120, 'name' => 'loop.a', 'parent' => 121, 'submenu' => 1],
    ['id' => 121, 'name' => 'loop.b', 'parent' => 120, 'submenu' => 1],
];
$notAvailable = 'That menu is not available.';

// The top menu.
$top = $render([], $rows);
$topItems = $itemsOf($top);
$t->check('top menu: a top level item and a top level submenu are listed',
    in_array('item.top', $topItems, true)
    && in_array('sub.a', $topItems, true));
$t->check('top menu: items inside a submenu are not listed',
    !array_intersect(
        ['item.b', 'sub.c', 'item.d', 'item.hiddenleaf', 'sub.vis', 'item.deep'],
        $topItems
    ));
$block = function ($out, $label) {
    // From the label to the next label: what iPXE runs when it is chosen.
    $at = strpos($out, "\n:$label\n");
    if (false === $at) {
        return '';
    }
    $rest = substr($out, $at + 1);
    $next = strpos($rest, "\n:", 1);
    return false === $next ? $rest : substr($rest, 0, $next);
};
$stub = $block($top, 'sub.a');
$t->check('top menu: a submenu is a stub that asks for it by id',
    false !== strpos($stub, "\nparam menuitem 100\n")
    && 'goto bootme' === substr(rtrim($stub), -11));
$t->check('top menu: a submenu\'s own Parameters never reach the script',
    false === strpos($top, 'A_PARAMS'));
$t->check('top menu: no child\'s Parameters reach the script',
    false === strpos($top, 'B_PARAMS')
    && false === strpos($top, 'C_PARAMS')
    && false === strpos($top, 'D_PARAMS'));
$t->check('top menu: a plain item keeps its Parameters',
    false !== strpos($top, 'TOP_PARAMS'));
$t->check('top menu: a hidden submenu is not listed and has no stub',
    !in_array('sub.hidden', $topItems, true)
    && false === strpos($top, 'menuitem 110'));
$t->check('top menu: has no Back item',
    !in_array('fog.back', $topItems, true));

// A submenu.
$sub = $render(['menuitem' => '100'], $rows);
$subItems = $itemsOf($sub);
$t->check('submenu: lists its direct items, then Back',
    ['item.b', 'sub.c', 'fog.back'] === $subItems);
$t->check('submenu: the title is the description of the submenu',
    false !== strpos($sub, "\n:MENU\nmenu Tools menu\n"));
$t->check('submenu: the colors and host line of the top menu are kept',
    false !== strpos($sub, 'item --gap Host is NOT registered!')
    && false !== strpos($sub, 'colour --rgb'));
$t->check('submenu: a child item keeps its Parameters',
    false !== strpos($sub, 'B_PARAMS'));
$t->check('submenu: a nested submenu is a stub, not its Parameters or items',
    false !== strpos($sub, 'param menuitem 102')
    && false === strpos($sub, 'C_PARAMS')
    && false === strpos($sub, 'D_PARAMS'));
$t->check('submenu: nothing from the top level or a deeper level is listed',
    !array_intersect(['item.top', 'item.d', 'sub.a'], $subItems));
$t->check('submenu: a hidden child is not listed',
    !in_array('item.hiddenleaf', $subItems, true)
    && false === strpos($sub, 'HIDDENLEAF_PARAMS'));
$t->check('submenu: has no timeout and no default',
    false !== strpos($sub, "\nchoose target && goto \${target}\n")
    && false === strpos($sub, 'choose --default'));
$back = (string)substr($sub, (int)strpos($sub, "\n:fog.back\n"));
$back = substr($back, 0, (int)strpos($back, ':bootme'));
$t->check('submenu at the top: :fog.back asks for the top menu',
    false !== strpos($sub, "\n:fog.back\n")
    && false === strpos($back, 'menuitem'));
$t->check('submenu: :bootme is kept and the script ends in it',
    1 === preg_match(
        '/\n:bootme\nchain -ar [^\n]+boot\.php##params \|\|\ngoto MENU\nautoboot\n$/',
        $sub
    ));

// A submenu inside a submenu.
$nested = $render(['menuitem' => '102'], $rows);
$nestedBack = (string)substr($nested, (int)strpos($nested, "\n:fog.back\n"));
$nestedBack = substr($nestedBack, 0, (int)strpos($nestedBack, ':bootme'));
$t->check('nested submenu: lists its own item only, then Back',
    ['item.d', 'fog.back'] === $itemsOf($nested));
$t->check('nested submenu: the title is its own description',
    false !== strpos($nested, "\n:MENU\nmenu More tools\n"));
$t->check('nested submenu: :fog.back asks for the submenu one level up',
    false !== strpos($nestedBack, 'param menuitem 100')
    && false === strpos($nestedBack, 'param menuitem 102'));
$t->check('nested submenu: its item has its Parameters',
    false !== strpos($nested, 'D_PARAMS'));

// Refusals. Each answers with the notice and shows the top menu, and
// no part of the requested menu.
$refusal = function ($out, $leak) use ($notAvailable) {
    return false !== strpos($out, $notAvailable)
        && false === strpos($out, $leak)
        && 1 !== preg_match('/^menu \S/m', $out);
};
$t->check('refused: an id that is no item',
    $refusal($render(['menuitem' => '9999'], $rows), 'B_PARAMS'));
foreach (['abc', '0', '-1', '100abc', '1e2', '100;1', '0100'] as $badId) {
    $out = $render(['menuitem' => $badId], $rows);
    $t->check(
        "refused: the id " . json_encode($badId) . ' is not a plain id',
        $refusal($out, 'B_PARAMS')
    );
}
$t->check('refused: an item that is not a submenu',
    $refusal($render(['menuitem' => '101'], $rows), 'B_PARAMS'));
$t->check('refused: a submenu this host is not shown',
    $refusal($render(['menuitem' => '110'], $rows), 'VIS_PARAMS'));
$t->check('refused: a visible submenu under a hidden submenu',
    $refusal($render(['menuitem' => '111'], $rows), 'DEEP_PARAMS'));
$t->check('refused: a submenu in a loop of corrupt data',
    $refusal($render(['menuitem' => '120'], $rows), 'loop.b'));
// The same ids are drawn once the host may see the hidden ancestor, so the
// refusals above are the visibility rule and not something else.
$shown = $render(['menuitem' => '111', 'debug' => '1'], $rows);
$t->check('control: the same id is drawn when the hidden submenu is shown',
    false === strpos($shown, $notAvailable)
    && ['item.deep', 'fog.back'] === $itemsOf($shown));
$t->check('control: :fog.back from it names the hidden parent, which is shown',
    false !== strpos($shown, 'param menuitem 110'));

// debug (regMenu 3) must survive every hop: the request that lists a debug
// submenu, the request that opens it, and the one Back makes.
$debugTop = $render(['debug' => '1'], $rows);
$debugStub = $block($debugTop, 'sub.hidden');
$t->check('debug: the top menu lists a regMenu 3 submenu',
    in_array('sub.hidden', $itemsOf($debugTop), true));
$t->check('debug: its stub posts debug, so opening it is not refused',
    false !== strpos($debugStub, "\nparam debug 1\n")
    && false !== strpos($debugStub, "\nparam menuitem 110\n"));
$t->check('debug: no debug in the request, none in a stub',
    false === strpos($block($top, 'sub.a'), 'param debug'));
$debugOpen = $render(['menuitem' => '110', 'debug' => '1'], $rows);
$t->check('debug: opening it with debug draws it',
    false === strpos($debugOpen, $notAvailable)
    && ['sub.vis', 'fog.back'] === $itemsOf($debugOpen));
$t->check('debug: :fog.back from a debug submenu carries debug',
    false !== strpos($block($debugOpen, 'fog.back'), "\nparam debug 1\n"));
$t->check('debug: :fog.back without debug carries none',
    false === strpos($block($sub, 'fog.back'), 'param debug'));

// An item named "back" must not replace the Back item, its label or script.
$backRows = $rows;
$backRows[] = ['id' => 130, 'name' => 'back', 'parent' => 100,
    'params' => 'echo USERBACK_PARAMS'];
$withBack = $render(['menuitem' => '100'], $backRows);
$t->check('an item named back sits beside Back and keeps its own script',
    ['item.b', 'sub.c', 'back', 'fog.back'] === $itemsOf($withBack)
    && false !== strpos($withBack, 'USERBACK_PARAMS')
    && false !== strpos($block($withBack, 'fog.back'), "\nparam menuAccess 1\n")
    && false === strpos($block($withBack, 'fog.back'), 'USERBACK_PARAMS'));
$t->check('Back has no hotkey',
    false === strpos($withBack, 'item --key'));

// The countdown default (#2254). An item inside a submenu, or a submenu, is
// no item the top menu's countdown can boot, so a row that says so anyway
// falls back to fog.local. A name with a space defaults to its label.
$defaultOf = function ($out) {
    return preg_match('/choose --default (\S+) --timeout/', $out, $m)
        ? $m[1] : '';
};
$asDefault = function ($rows, $id) {
    foreach ($rows as $i => $row) {
        $rows[$i]['default'] = $row['id'] === $id ? '1' : '0';
    }
    return $rows;
};
$t->check('default: a top-menu item is the countdown default',
    'item.top' === $defaultOf($render([], $asDefault($rows, 104))));
$t->check('default: an item inside a submenu falls back to fog.local',
    'fog.local' === $defaultOf($render([], $asDefault($rows, 101))));
$t->check('default: a submenu falls back to fog.local',
    'fog.local' === $defaultOf($render([], $asDefault($rows, 100))));
$spaced = $rows;
$spaced[] = ['id' => 140, 'name' => 'boot disk', 'params' => 'exit'];
$t->check('default: a name with a space defaults to its label',
    'boot_disk' === $defaultOf($render([], $asDefault($spaced, 140))));
// The countdown boots only an item this host is shown on the top menu. iPXE
// would select the first item for a --default it cannot find, and a submenu
// there would leave the host waiting with no countdown.
$hidden = $rows;
$hidden[] = ['id' => 150, 'name' => 'hidden.default', 'regMenu' => '3',
    'params' => 'exit'];
$t->check('default: an item hidden from this host falls back to fog.local',
    'fog.local' === $defaultOf($render([], $asDefault($hidden, 150))));
$subFirst = $rows;
array_unshift($subFirst, ['id' => 160, 'name' => 'aaa.sub', 'submenu' => 1,
    'params' => '']);
// An item inside it: a submenu with nothing visible in it is not listed (#3052).
$subFirst[] = ['id' => 161, 'name' => 'aaa.item', 'parent' => 160,
    'params' => 'exit'];
$noLocal = $render([], $asDefault($subFirst, 101), [
    'dropItems' => ['fog.local'],
    'menuOrder' => ['aaa.sub' => 0],
]);
$pick = $defaultOf($noLocal);
$topItems = $itemsOf($noLocal);
$t->check('default: with fog.local gone too, no countdown, never a guess',
    'aaa.sub' === ($topItems[0] ?? '')
    && false === strpos($noLocal, 'choose --default')
    && false !== strpos($noLocal, "\nchoose target && goto \${target}\n"));

// A hidden submenu hides its items from the handlers too (#2254): qihost runs
// fog.deployimage by name, so it must refuse an unregistered host when the
// item sits in a submenu that host is not shown (sub.hidden, regMenu 3).
$qihost = function ($parentID) use ($render, $rows) {
    $withDeploy = $rows;
    $withDeploy[] = ['id' => 170, 'name' => 'fog.deployimage', 'regMenu' => '2',
        'parent' => $parentID, 'params' => 'echo DEPLOY'];
    return $render(
        ['qihost' => '1', 'imageID' => '1', 'username' => 'menuuser',
            'password' => 'x'],
        $withDeploy,
        ['dropItems' => ['fog.deployimage'], 'login' => true,
            'requestMacs' => ['aa:bb:cc:dd:ee:ff']]
    );
};
$must = 'This host must be registered before it can be imaged.';
$t->check('qihost: an item in a hidden submenu is refused',
    false !== strpos($qihost(110), $must));
$t->check('qihost: an item in a shown submenu is not refused',
    false === strpos($qihost(100), $must));

// A name with trailing space: the item line writes its label with the
// underscore, so the default must name the same label.
$trail = $rows;
$trail[] = ['id' => 180, 'name' => 'trail ', 'params' => 'exit'];
$t->check('default: a name with a trailing space matches its item line',
    'trail_' === $defaultOf($render([], $asDefault($trail, 180))));
// Nothing plain on the top menu: no countdown at all.
$allSub = [['id' => 190, 'name' => 'only.sub', 'submenu' => 1, 'params' => '']];
$bare = $render([], $allSub, ['dropItems' => array_merge(
    ['fog.local', 'fog.memtest', 'fog.reginput', 'fog.keyreg', 'fog.reg',
        'fog.deployimage', 'fog.multijoin', 'fog.quickdel', 'fog.sysinfo',
        'fog.debug', 'fog.advanced', 'fog.advancedlogin']
)]);
$t->check('default: no plain item on the top menu means no countdown',
    false === strpos($bare, 'choose --default')
    && false !== strpos($bare, "\nchoose target && goto \${target}\n"));

// A submenu with nothing visible inside is not listed and not opened (#3052).
//   130 sub.empty (submenu, no items)
//   131 sub.regonly (submenu)
//     132 item.regonly (regMenu 0: shown to an unregistered host only)
//   133 sub.outer (submenu) holding only 134 sub.inner (submenu, no items)
$emptyRows = $rows;
$emptyRows[] = ['id' => 130, 'name' => 'sub.empty', 'submenu' => 1];
$emptyRows[] = ['id' => 131, 'name' => 'sub.regonly', 'submenu' => 1];
$emptyRows[] = ['id' => 132, 'name' => 'item.regonly', 'parent' => 131,
    'regMenu' => '0', 'params' => 'echo REGONLY_PARAMS'];
$emptyRows[] = ['id' => 133, 'name' => 'sub.outer', 'submenu' => 1];
$emptyRows[] = ['id' => 134, 'name' => 'sub.inner', 'parent' => 133,
    'submenu' => 1];
$registered = ['host' => ['id' => 1, 'name' => 'testhost']];
$regTop = $itemsOf($render([], $emptyRows, $registered));
$t->check('empty submenu: a registered host is not shown a submenu with '
    . 'nothing visible in it, nor one that holds only empty submenus',
    !array_intersect(['sub.empty', 'sub.regonly', 'sub.outer'], $regTop)
    && in_array('sub.a', $regTop, true));
foreach ([130, 133] as $emptyID) {
    $t->check("empty submenu: a posted menuitem $emptyID is refused",
        $refusal(
            $render(['menuitem' => (string)$emptyID], $emptyRows, $registered),
            'REGONLY_PARAMS'
        ));
}
$unregTop = $itemsOf($render([], $emptyRows));
$t->check('empty submenu: an unregistered host is shown the submenu that '
    . 'holds an item it can see, and it opens',
    in_array('sub.regonly', $unregTop, true)
    && !in_array('sub.empty', $unregTop, true)
    && !in_array('sub.outer', $unregTop, true)
    && ['item.regonly', 'fog.back'] === $itemsOf(
        $render(['menuitem' => '131'], $emptyRows)
    ));

// The harness stub of PXEMenuOptions copies MAX_DEPTH, so the render tests
// above check menuItem() against the model's real cap only while the two
// values match. Read both from source: the two classes share one name and
// cannot both be loaded here.
$depthOf = function ($file) {
    $src = (string)file_get_contents($file);
    return preg_match('/const MAX_DEPTH = (\d+);/', $src, $m) ? (int)$m[1] : -1;
};
$realDepth = $depthOf($root . '/packages/web/src/Items/PXEMenuOptions.php');
$t->check('the harness stub uses the model\'s MAX_DEPTH',
    $realDepth > 0
    && $realDepth === $depthOf($root . '/tests/lib/bootmenu-harness.php'));

// The harness stub copies canBeDefault() too, so the default render tests
// check the model's real rule only while the two bodies match.
$bodyOf = function ($file) {
    $src = (string)file_get_contents($file);
    return preg_match('/function canBeDefault\(\): bool\s*\{(.*?)\n    \}/s', $src, $m)
        ? trim($m[1]) : '';
};
$realBody = $bodyOf($root . '/packages/web/src/Items/PXEMenuOptions.php');
$t->check('the harness stub uses the model\'s canBeDefault() rule',
    '' !== $realBody
    && $realBody === $bodyOf($root . '/tests/lib/bootmenu-harness.php'));

$t->finish();
