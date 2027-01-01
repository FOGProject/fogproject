<?php
/**
 * The list, export and import pages are titled with the label of their menu
 * entry, and the title does not depend on what the user may do.
 *
 * The titles used to be built from the class name: "All Softwares", "Export
 * Softwares", "Import OIDC List". The menu holds a whole phrase for each.
 * The menu also drops the entries a user cannot open, and empties itself when
 * only the list is left, so a title read after that was the page's name
 * ("Printer Management") for a user who may only view printers.
 *
 * The export page of a user who may import too has both parts, so its title is
 * "Import & Export" (#4220). Its export card keeps the label of the entry.
 *
 * This runs the real FOGPage methods with a fake database and a fake user.
 *
 * Usage: php tests/page-titles-come-from-the-menu.test.php
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('page-titles');
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * The signed-in user. Its permissions are in Authorization::$_permCache.
 */
class TitleTestUser extends \FOG\Items\User
{
    public function __construct()
    {
    }
    public function isValid()
    {
        return true;
    }
    public function get($key = '')
    {
        return 'id' === $key ? 7 : '';
    }
}

/**
 * A page of any node.
 */
class TitleTestPage extends \FOG\Base\FOGPage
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
    }
}

/**
 * A page whose list has the Add button.
 */
class TitleTestAddPage extends TitleTestPage
{
    public function addModal()
    {
        echo '<form></form>';
    }
}

/**
 * A plugin that names its list and its export, and no import.
 */
class TitleTestHook extends \FOG\Base\Hook
{
    public function __construct()
    {
    }
    public function menu($arguments)
    {
        if ('titleplugin' !== $arguments['node']) {
            return;
        }
        $arguments['menu']['list'] = 'List All Title Things';
        $arguments['menu']['export'] = 'Export Title Things';
    }
}

FogTestHarness::getStatic('FOGBase', 'HookManager')
    ->register('SUB_MENULINK_DATA', [new TitleTestHook(), 'menu']);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new TitleTestUser());
FogTestHarness::setStatic('FOGBase', 'showhtml', true);
// index() lists a node only when it is one of these. A plugin adds its own.
FogTestHarness::setStatic(
    'FOGBase',
    'searchPages',
    array_merge(
        FogTestHarness::getStatic('FOGBase', 'searchPages'),
        ['titleplugin']
    )
);

$permissions = function (array $held) {
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $held]);
};
$menu = function ($node) {
    return array_keys(
        FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', [$node])
    );
};
$page = function ($node, $class, $method) {
    $page = new TitleTestPage($node, $class);
    ob_start();
    try {
        $page->$method();
    } finally {
        $html = ob_get_clean();
    }
    return [(string)$page->title, (string)$html];
};

// node => [class, list title, export title, import title]
$nodes = [
    'printer' => ['Printer', 'List All Printers', 'Export Printer', 'Import Printer'],
    'user' => ['User', 'List All Users', 'Export User', 'Import User'],
    'software' => ['Software', 'List All Software', 'Export Software', 'Import Software'],
    'storagenode' => [
        'StorageNode', 'List All Storage Nodes',
        'Export Storage Node', 'Import Storage Node'
    ],
    'ipxe' => [
        'PXEMenuOptions', 'All Boot Menu Items',
        'Export iPXE Menu Items', 'Import iPXE Menu Items'
    ],
    // No export or import entry in the menu.
    'role' => ['Role', 'List All Roles', 'Export Items', 'Import Items'],
    // The label a plugin sets with its hook.
    'titleplugin' => [
        'Site', 'List All Title Things', 'Export Title Things', 'Import Items'
    ],
];

foreach (['an administrator' => ['*'], 'a view-only user' => null] as $who => $held) {
    foreach ($nodes as $node => list($class, $list, $export, $import)) {
        $permissions($held ?? [$node . '.view']);
        list($got) = $page($node, $class, 'index');
        $t->check("$who, $node list: \"$got\"", $list === $got);
        list($got, $html) = $page($node, $class, 'export');
        // Only an administrator may import, on a node whose menu has an import.
        $alone = null === $held || 'Import Items' === $import;
        $t->check(
            "$who, $node export: \"$got\"",
            ($alone ? $export : 'Import & Export') === $got && false !== strpos($html, '>' . $export . '</h4>')
        );
        list($got) = $page($node, $class, 'import');
        $t->check("$who, $node import: \"$got\"", $import === $got);
    }
}

// The cases above are only worth something if the menu really is cut down.
$permissions(['role.view']);
$t->check('a view-only user has no role sub-menu', [] === $menu('role'));
$permissions(['printer.view']);
$t->check(
    'a view-only user is offered no printer create or import',
    [] === array_intersect(['add', 'import'], $menu('printer'))
);
$permissions(['*']);
$t->check(
    'an administrator is offered list, add, export and import',
    ['list', 'add', 'export', 'import'] === $menu('printer')
);

// The Excel button takes its file name from here: it is the old title.
foreach ([
    'software' => ['Software', 'Export Softwares'],
    'storagenode' => ['StorageNode', 'Export Storagenodes'],
    'ipxe' => ['PXEMenuOptions', 'Export iPXE Menu Items'],
] as $node => list($class, $file)) {
    list(, $html) = $page($node, $class, 'export');
    $t->check(
        "the Excel file of $node keeps its name",
        false !== strpos($html, 'data-export-file="' . $file . '"')
    );
}

// The Add dialog of a list has the title of the menu's add entry (#4465). It
// was "Create New" and the node name: "Create New Ipxe". A plugin node keeps
// that form.
foreach ([
    'ipxe' => 'Create New iPXE Menu',
    'usergroup' => 'Create New User Group',
    'host' => 'Create New Host',
    'titleplugin' => 'Create New Titleplugin',
] as $node => $title) {
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'list';
    $html = (new TitleTestAddPage($node))->process();
    $t->check(
        "the Add dialog of $node says \"$title\"",
        1 === preg_match(
            '#id="createnewModal".*?<div class="modal-header">([^<]*)</div>#s',
            $html,
            $m
        ) && $title === $m[1]
    );
}

$t->finish();
