<?php
/**
 * Export and Import are one menu entry and one page (#4220).
 *
 * THE RISKS.
 *
 *  - The form on the export page posts to the open page. That is sub=export,
 *    which answers with the page and imports nothing.
 *  - A user who may not import sees the import card, or a user who may import
 *    sees no way to it.
 *  - Joining the entries in _buildSubMenuItems() takes the key `import` away
 *    from importPost(), or the key `export` from a hook that inserts before it.
 *
 * This runs the real FOGPage::_renderMenuNode(), export() and import() with a
 * fake database and a fake user.
 *
 * Usage: php tests/menu-import-export.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('menu-import-export');
FogTestHarness::fakeDb();

/**
 * A page of any node. Its table is a marker.
 */
class MenuImportExportPage extends \FOG\Base\FOGPage
{
    public function __construct($node = '', $childClass = '')
    {
        $this->node = $node;
        $this->childClass = $childClass;
        $this->name = 'Page Name';
    }
    public function render(
        $colsize = 12,
        $tableId = 'dataTable',
        $buttons = '',
        $tableClass = 'display table table-bordered table-striped',
        $serverSide = true
    ) {
        echo '<table id="' . $tableId . '"></table>';
    }
}

$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'probe');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('FOGBase', 'showhtml', true);

// What a plugin does with its own node, and with a node of the core.
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('SUB_MENULINK_DATA', function ($arguments) {
    switch ($arguments['node']) {
        case 'bothplugin':
            $arguments['menu']['export'] = 'Export Both Things';
            $arguments['menu']['import'] = 'Import Both Things';
            break;
        case 'oneplugin':
            $arguments['menu']['export'] = 'Export One Things';
            break;
        case 'printer':
            FogTestHarness::callStatic(
                'FOGBase',
                'arrayInsertBefore',
                ['export', &$arguments['menu'], 'hooked', 'Hooked Entry']
            );
            break;
    }
});
$importFields = 0;
$hooks->register('IMPORT_FIELDS', function ($arguments) use (&$importFields) {
    $importFields++;
});

/**
 * Signs the user in with these permissions, at this address.
 *
 * @param array  $perms the permission names
 * @param string $node  the open node
 * @param string $sub   the open sub
 *
 * @return void
 */
function mieOpen(array $perms, $node, $sub)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
}
/**
 * The entries of one node in the sidebar.
 *
 * @param array  $perms the permission names
 * @param string $node  the node, which is the open one too
 * @param string $sub   the open sub
 *
 * @return array each entry as [sub, label, active], in order
 */
function mieMenu(array $perms, $node, $sub = 'list')
{
    mieOpen($perms, $node, $sub);
    ob_start();
    FogTestHarness::callStatic('FOGPage', '_renderMenuNode', [$node, ['Things', 'fa']]);
    preg_match_all(
        '#<a class="nav-link ajax-page-link( active)?" href="[^"]*\?node='
        . $node . '&sub=(\w+)"><i [^>]*></i><p>(.*?)</p>#',
        (string)ob_get_clean(),
        $m,
        PREG_SET_ORDER
    );
    $entries = [];
    foreach ($m as $entry) {
        $entries[] = [$entry[2], $entry[3], '' !== $entry[1]];
    }
    return $entries;
}
/**
 * The entries whose sub is export or import.
 *
 * @param array $menu the result of mieMenu()
 *
 * @return array sub => label
 */
function miePair(array $menu)
{
    return array_intersect_key(
        array_column($menu, 1, 0),
        ['export' => 1, 'import' => 1]
    );
}
/**
 * One page, as this user sees it.
 *
 * @param array  $perms the permission names
 * @param string $node  the node
 * @param string $class the item class of the node
 * @param string $sub   export or import
 *
 * @return array [page title, card titles, html, IMPORT_FIELDS events]
 */
function miePage(array $perms, $node, $class, $sub)
{
    global $importFields;
    mieOpen($perms, $node, $sub);
    $page = new MenuImportExportPage($node, $class);
    // What the constructor of FOGPage sets: the address of the open page.
    $page->formAction = "../management/index.php?node=$node&sub=$sub";
    $importFields = 0;
    ob_start();
    $page->$sub();
    $html = (string)ob_get_clean();
    preg_match_all('#<h4 class="card-title">(.*?)</h4>#', $html, $m);
    return [(string)$page->title, $m[1], $html, $importFields];
}
/**
 * The address the import form posts to.
 *
 * @param string $html the page
 *
 * @return string|null null when there is not exactly one import form
 */
function mieAction($html)
{
    if (1 !== preg_match_all('/<form\b[^>]*\bid="import-form"[^>]*>/', $html, $m)
        || 1 !== preg_match('/\baction="([^"]*)"/', $m[0][0], $action)
    ) {
        return null;
    }
    return html_entity_decode($action[1]);
}

$t = new FogChecks();
$one = 'Import & Export';

/*
 * 1. Both rights: one entry, and one page with both parts.
 */
$both = [
    'host' => ['Host', 'Export Host', 'Import Host'],
    'group' => ['Group', 'Export Group', 'Import Group'],
    'image' => ['Image', 'Export Image', 'Import Image'],
    'printer' => ['Printer', 'Export Printer', 'Import Printer'],
    'snapin' => ['Snapin', 'Export Snapin', 'Import Snapin'],
    'software' => ['Software', 'Export Software', 'Import Software'],
    'storagegroup' => [
        'StorageGroup', 'Export Storage Group', 'Import Storage Group'
    ],
    'storagenode' => [
        'StorageNode', 'Export Storage Node', 'Import Storage Node'
    ],
    'user' => ['User', 'Export User', 'Import User'],
    'ipxe' => [
        'PXEMenuOptions', 'Export iPXE Menu Items', 'Import iPXE Menu Items'
    ],
    'bothplugin' => ['Site', 'Export Both Things', 'Import Both Things'],
];
foreach ($both as $node => list($class, $export, $import)) {
    $t->check(
        "$node, full access: one entry, $one, that opens sub=export",
        ['export' => $one] === miePair(mieMenu(['*'], $node))
    );
    foreach (['export', 'import'] as $sub) {
        $active = array_values(array_filter(array_column(
            mieMenu(['*'], $node, $sub),
            2,
            0
        )));
        $t->check(
            "$node, full access: the entry alone is active on sub=$sub",
            [true] === $active
            && in_array(['export', $one, true], mieMenu(['*'], $node, $sub), true)
        );
    }
    list($title, $cards, $html, $events) = miePage(['*'], $node, $class, 'export');
    $t->check(
        "$node, full access: the page is $one, the cards $export and $import",
        $one === $title && [$export, $import] === $cards
    );
    $t->check(
        "$node, full access: one import form, which posts to sub=import",
        "../management/index.php?node=$node&sub=import" === mieAction($html)
        && 1 === substr_count($html, 'id="import-send"')
    );
    $table = strpos($html, '<table id="' . $node . '-export-table">');
    $t->check(
        "$node, full access: the table is before the form, not in it",
        false !== $table && $table < strpos($html, '<form')
    );
    $t->check("$node, full access: IMPORT_FIELDS fires once", 1 === $events);

    // The import page of today: a bookmark still works.
    list($title, $cards, $html, $events) = miePage(['*'], $node, $class, 'import');
    $t->check(
        "$node: sub=import is the import card alone, with its own title",
        $import === $title
        && [$import] === $cards
        && "../management/index.php?node=$node&sub=import" === mieAction($html)
        && false === strpos($html, '-export-table')
        && 1 === $events
    );
}

/*
 * 2. View only: the export entry and the export card, with their own words.
 */
foreach (['host', 'printer', 'storagenode', 'ipxe'] as $node) {
    list($class, $export) = $both[$node];
    $perms = ["$node.view"];
    $menu = mieMenu($perms, $node, 'export');
    $t->check(
        "$node.view: the menu has $export, active, and no import",
        ['export' => $export] === miePair($menu)
        && in_array(['export', $export, true], $menu, true)
    );
    list($title, $cards, $html, $events) = miePage($perms, $node, $class, 'export');
    $t->check(
        "$node.view: the page has the export card alone",
        $export === $title
        && [$export] === $cards
        && false === strpos($html, 'import-form')
        && 0 === $events
    );
}

/*
 * 3. The right to create, and no full access.
 */
$perms = ['storagenode.view', 'storagenode.create'];
$t->check(
    'storagenode.create without full access: the menu has no import',
    ['export' => 'Export Storage Node'] === miePair(mieMenu($perms, 'storagenode'))
);
$menu = mieMenu($perms, 'storagenode', 'import');
$t->check(
    'storagenode.create without full access: Export is not active on sub=import',
    in_array(['export', 'Export Storage Node', false], $menu, true)
);
list($title, $cards, $html) = miePage($perms, 'storagenode', 'StorageNode', 'export');
$t->check(
    'storagenode.create without full access: the page has no import',
    'Export Storage Node' === $title
    && ['Export Storage Node'] === $cards
    && null === mieAction($html)
);
$perms = ['printer.view', 'printer.create'];
list($title, , $html) = miePage($perms, 'printer', 'Printer', 'export');
$t->check(
    'printer.create without full access: one entry, and a page with the form',
    ['export' => $one] === miePair(mieMenu($perms, 'printer'))
    && $one === $title
    && null !== mieAction($html)
);
$t->check(
    'printer.create without printer.view: Import Printer, with its own address',
    ['import' => 'Import Printer'] === miePair(mieMenu(['printer.create'], 'printer'))
);

/*
 * 4. A plugin with one entry, and a hook that inserts before `export`.
 */
list($title, $cards, $html) = miePage(['*'], 'oneplugin', 'Site', 'export');
$t->check(
    'a plugin that adds only Export shows only Export',
    ['export' => 'Export One Things'] === miePair(mieMenu(['*'], 'oneplugin'))
    && 'Export One Things' === $title
    && ['Export One Things'] === $cards
    && null === mieAction($html)
);
$t->check(
    'an entry that a hook puts before export is still before it',
    ['list', 'add', 'hooked', 'export']
    === array_column(mieMenu(['*'], 'printer'), 0)
);
$t->check(
    'the entries after the pair keep their place',
    ['list', 'add', 'export', 'order', 'recentlydeleted']
    === array_column(mieMenu(['*'], 'ipxe'), 0)
);

/*
 * 5. The place is the one of the first of the two, and a lone list is no menu.
 */
$items = static function (array $menu) {
    return FogTestHarness::callStatic('FOGPage', '_sidebarItems', ['host', $menu]);
};
$t->check(
    'import before export: the entry is at the place of import',
    ['list' => 'L', 'export' => $one, 'x' => 'X']
    === $items(['list' => 'L', 'import' => 'I', 'x' => 'X', 'export' => 'E'])
);
$t->check('a lone list is no sub-menu', [] === $items(['list' => 'L']));

/*
 * 6. A node whose menu has no import.
 */
list(, $cards, $html, $events) = miePage(['*'], 'role', 'Role', 'export');
$t->check(
    'role: sub=export has no import card, and the menu no entry',
    1 === count($cards)
    && null === mieAction($html)
    && 0 === $events
    && [] === miePair(mieMenu(['*'], 'role'))
);

/*
 * 7. The built menu keeps both keys and labels, for hooks and importPost().
 */
mieOpen(['*'], 'printer', 'list');
$built = FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', ['printer']);
$t->check(
    'the built menu keeps export and import with their labels',
    ['Export Printer', 'Import Printer']
    === [$built['export'] ?? null, $built['import'] ?? null]
);

$t->finish();
