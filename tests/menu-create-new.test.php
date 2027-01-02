<?php
/**
 * The sidebar has no Create New entry for a node whose list has the Add
 * dialog (#4219).
 *
 * THE RISKS.
 *
 *  - A new node with an Add dialog is not put in FOGPage::LIST_ADD_NODES, so
 *    its Create New entry stays.
 *  - A node in that list has no dialog, so nothing in the UI creates an item.
 *  - The entry of a plugin, or of Hardware Models, goes too.
 *  - _buildSubMenuItems() loses the key `add`, which plugin hooks read.
 *
 * This runs the real FOGPage::_renderMenuNode() with a fake database and a
 * fake user. The page classes come from src/Pages.
 *
 * Usage: php tests/menu-create-new.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('menu-create-new');
FogTestHarness::fakeDb();

$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'probe');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'SUB_MENULINK_DATA',
    function ($arguments) {
        if ('addplugin' === $arguments['node']) {
            $arguments['menu']['add'] = 'Create New Plugin Thing';
        }
        if ('printer' === $arguments['node']) {
            FogTestHarness::callStatic(
                'FOGBase',
                'arrayInsertAfter',
                ['add', &$arguments['menu'], 'hooked', 'Hooked Entry']
            );
        }
    }
);

/**
 * Signs the user in with these permissions, at this address.
 *
 * @param array  $perms the permission names
 * @param string $node  the open node
 * @param string $sub   the open sub
 *
 * @return void
 */
function mcnOpen(array $perms, $node, $sub)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
}
/**
 * One node of the sidebar, while its own page is open.
 *
 * @param array  $perms the permission names
 * @param string $node  the node
 * @param string $sub   the open sub
 *
 * @return string
 */
function mcnMenu(array $perms, $node, $sub = 'list')
{
    mcnOpen($perms, $node, $sub);
    ob_start();
    FogTestHarness::callStatic('FOGPage', '_renderMenuNode', [$node, ['Things', 'fa']]);
    return (string)ob_get_clean();
}
/**
 * The links of the entries below the node.
 *
 * @param string $html the result of mcnMenu()
 *
 * @return array sub => whether the entry is marked
 */
function mcnEntries($html)
{
    preg_match_all('#class="nav-link ajax-page-link( active)?" href="[^"]*&sub=(\w+)"#', $html, $m);
    return array_combine($m[2], array_map('boolval', $m[1]));
}
/**
 * Whether the node is a direct link to its list, marked and with no entries.
 *
 * @param string $html the result of mcnMenu()
 * @param string $node the node
 *
 * @return bool
 */
function mcnDirect($html, $node)
{
    return false !== strpos(
        $html,
        'class="nav-link ajax-page-link active" href="../management/index.php?node=' . $node . '"'
    ) && false === strpos($html, 'nav-treeview');
}

$t = new FogChecks();

// node => the page class that serves it.
$pages = [];
foreach ((array)glob(dirname(__DIR__) . '/packages/web/src/Pages/*.php') as $file) {
    $ref = new \ReflectionClass('FOG\\Pages\\' . basename((string)$file, '.php'));
    $node = (string)($ref->getDefaultProperties()['node'] ?? '');
    if ('' !== $node) {
        $pages[$node] = $ref;
    }
}
$listed = (new \ReflectionClass(\FOG\Base\FOGPage::class))->getConstant('LIST_ADD_NODES') ?: [];
$t->check('the list of nodes with an Add dialog has 18 nodes', 18 === count($listed));

/*
 * 1. Each node of the list, with full access and with view only.
 */
$direct = [];
foreach ($listed as $node) {
    $t->check(
        "$node: its page has addModal()",
        isset($pages[$node]) && $pages[$node]->hasMethod('addModal')
    );
    foreach (['full access' => ['*'], 'view only' => ["$node.view"]] as $who => $perms) {
        foreach (['list', 'add'] as $sub) {
            $html = mcnMenu($perms, $node, $sub);
            $t->check(
                "$node, $who, on sub=$sub: no Create New entry",
                '' !== $html
                && false === strpos($html, 'sub=add')
                && false === strpos($html, 'Create New')
            );
        }
        // $html is the menu on sub=add.
        $entries = mcnEntries($html);
        $t->check(
            "$node, $who, on sub=add: the node is open and marked, and no entry is",
            [] === array_filter($entries)
            && (
                [] === $entries
                ? mcnDirect($html, $node)
                : false !== strpos($html, '<li class="nav-item menu-open"><a class="fog-menu-name nav-link active"')
            )
        );
        if ('full access' === $who && mcnDirect($html, $node)) {
            $direct[] = $node;
        }
    }
    mcnOpen(['*'], $node, 'list');
    $built = FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', [$node]);
    $t->check("$node: the built menu keeps the key add", '' !== (string)($built['add'] ?? ''));
}
sort($direct);
$t->check(
    'full access: a node with only a list is a direct link to it',
    ['bundle', 'certificate', 'regprofile', 'role', 'site', 'usergroup'] === $direct
);

/*
 * 2. No node is forgotten: the entry goes exactly where there is a dialog.
 */
list($main) = FogTestHarness::callStatic('FOGPage', '_mainMenuEntries');
$dialog = [];
foreach (array_keys($main) as $node) {
    mcnOpen(['*'], $node, 'list');
    $built = FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', [$node]);
    if (isset($built['add'], $pages[$node]) && $pages[$node]->hasMethod('addModal')) {
        $dialog[] = $node;
    }
}
$want = $listed;
sort($want);
sort($dialog);
$t->check(
    'the list is the core nodes of the sidebar with an add entry and an addModal(): '
    . implode(' ', array_merge(array_diff($dialog, $want), array_diff($want, $dialog))),
    $dialog === $want
);
// It has an addModal() and no entry of its own: Hardware Models lists it.
$t->check(
    'hardwaremanufacturer has no entry of its own in the sidebar',
    !isset($main['hardwaremanufacturer'])
    && isset($pages['hardwaremanufacturer'])
    && !in_array('hardwaremanufacturer', $listed, true)
);

/*
 * 3. What stays.
 */
$html = mcnMenu(['*'], 'hardwaremodel', 'add');
$t->check(
    'hardwaremodel, which has no dialog, keeps its entry, marked on sub=add',
    !$pages['hardwaremodel']->hasMethod('addModal')
    && false !== strpos($html, '<p>Create New Hardware Model</p>')
    && true === (mcnEntries($html)['add'] ?? null)
);
$t->check(
    'a plugin that sets menu[add] keeps its entry',
    false !== strpos(mcnMenu(['*'], 'addplugin'), 'node=addplugin&sub=add"><i class="nav-icon far fa-circle"></i><p>Create New Plugin Thing</p>')
);
$t->check(
    'an entry that a hook puts after add is still there',
    ['list', 'hooked', 'export'] === array_keys(mcnEntries(mcnMenu(['*'], 'printer')))
);

$t->finish();
