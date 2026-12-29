<?php
/**
 * The levels of the side menu, as PHP draws them (#4238).
 *
 * THE RISKS.
 *
 *  - The name of an area leads to a page that its own entries do not offer:
 *    one that a permission or a hook took away.
 *  - Boot, API, Logging or Reports gets a link, and it has no page.
 *  - A closed section flashes open, or a failed read of the preference closes
 *    the menu or breaks the page.
 *  - The section with the page on the screen is closed.
 *  - A treeview list is inside another: AdminLTE then toggles an area twice.
 *
 * This draws the <nav> of the real page shell (tests/lib/side-menu-page.php)
 * and reads it as a document.
 *
 * Usage: php tests/side-menu-levels.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/side-menu-page.php';

use FOG\Base\FOGPage;
use FOG\Util\SavedPrefs;

$t = new FogChecks();
$same = static function ($what, $want, $got) use ($t) {
    $t->check(
        $what . ': want ' . json_encode($want) . ', got ' . json_encode($got),
        $want === $got
    );
};

/**
 * One drawn menu.
 */
class SideMenu
{
    /** @var \DOMXPath */
    private $_xpath;

    /**
     * @param array $page the parameters of smpNav()
     */
    public function __construct(array $page = [])
    {
        $doc = new \DOMDocument();
        // A raw & in an address is what the menu has always had.
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . smpNav($page));
        $this->_xpath = new \DOMXPath($doc);
    }
    /**
     * @param string        $query the XPath
     * @param \DOMNode|null $in    where to look
     *
     * @return array the elements
     */
    public function all(string $query, $in = null): array
    {
        return iterator_to_array($this->_xpath->query($query, $in), false);
    }
    /**
     * The areas with entries: name => what its row and its entries are.
     *
     * @return array
     */
    public function areas(): array
    {
        $areas = [];
        foreach ($this->all('//li[ul[contains(@class, "nav-treeview")]]') as $li) {
            $row = $this->all('*[1]', $li)[0];
            $button = $this->all('button', $li)[0] ?? null;
            $areas[trim($row->textContent)] = [
                'row' => $row->nodeName,
                'href' => $this->_address($row),
                'arrow' => $button ? $button->getAttribute('aria-label') : null,
                'open' => $button && 'true' === $button->getAttribute('aria-expanded'),
                'drawn' => false !== strpos($li->getAttribute('class'), 'menu-open'),
                'entries' => array_map(
                    [$this, '_address'],
                    $this->all('ul/li/a[contains(@class, "ajax-page-link")]', $li)
                )
            ];
        }
        return $areas;
    }
    /**
     * The sections: key => whether the button says that it is open.
     *
     * @return array
     */
    public function sections(): array
    {
        $open = [];
        foreach ($this->all('//li[@class="fog-menu-section"]/button') as $button) {
            $open[$button->getAttribute('data-section')]
                = 'true' === $button->getAttribute('aria-expanded');
        }
        return $open;
    }
    /**
     * The entries that are marked as the current page.
     *
     * @return array
     */
    public function current(): array
    {
        return array_map([$this, '_address'], $this->all('//*[@aria-current]'));
    }
    /**
     * The closed sections as the script gets them.
     *
     * @return string
     */
    public function stored(): string
    {
        $nav = $this->all('//nav')[0] ?? null;
        return $nav ? $nav->getAttribute('data-closed') : '';
    }
    /**
     * @param \DOMElement $link a link
     *
     * @return string node/sub, or '' without an address
     */
    private function _address($link): string
    {
        parse_str((string)parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
        return implode('/', $query);
    }
}

/*
 * 1. The sections and their markup.
 */
$menu = new SideMenu();
$keys = [
    'inventory', 'imaging', 'infrastructure', 'agent', 'reports',
    'administration', 'pluginoptions', 'resources',
];
$same('the sections, all open', array_fill_keys($keys, true), $menu->sections());
$same(
    'Dashboard is first, under no heading',
    'Dashboard',
    trim($menu->all('(//nav//li)[1]')[0]->textContent)
);
$same(
    'no heading of a section is plain text',
    [],
    $menu->all('//li[contains(@class, "nav-header")][not(ancestor::ul[contains(@class, "nav-treeview")])]')
);
foreach ($menu->all('//li[@class="fog-menu-section"]') as $li) {
    $button = $menu->all('*[1][self::button]', $li)[0];
    $key = $button->getAttribute('data-section');
    $list = $menu->all('*[2][self::ul]', $li)[0];
    $t->check(
        "$key: a real button for the list beside it",
        'button' === $button->getAttribute('type')
        && '' !== $list->getAttribute('id')
        && $button->getAttribute('aria-controls') === $list->getAttribute('id')
    );
    $t->check("$key: its list has entries", [] !== $menu->all('li[contains(@class, "nav-item")]', $list));
}
$same(
    'no treeview list is inside another',
    [],
    $menu->all('//ul[@data-lte-toggle="treeview"]//ul[@data-lte-toggle="treeview"]')
);
$same(
    'the License page is the first of the Resources',
    'License',
    trim($menu->all('//ul[@id="fog-menu-resources"]/li[1]')[0]->textContent)
);
$plugins = $menu->all('//ul[contains(@class, "plugin-options")]')[0];
$same(
    'the list that the plugin page fills keeps its attributes',
    ['nav sidebar-menu flex-column plugin-options', 'treeview', 'true'],
    [
        $plugins->getAttribute('class'),
        $plugins->getAttribute('data-lte-toggle'),
        $plugins->getAttribute('data-accordion')
    ]
);
$empty = (new SideMenu(['plugin' => false]))->all('//ul[contains(@class, "plugin-options")]')[0] ?? null;
$same(
    'without a plugin that list is there, with nothing in it, also no space',
    false,
    $empty ? $empty->hasChildNodes() : null
);

/*
 * 2. The names of the areas.
 */
$noPage = ['Boot', 'API', 'Logging', 'Reports'];
$views = [
    'host.view', 'image.view', 'printer.view', 'user.view', 'software.view',
    'snapin.view', 'group.view', 'storagegroup.view', 'ipxe.view', 'winpe.view',
    'settings.view', 'hardwaremodel.view', 'report.view', 'activity.view',
];
foreach (['full access' => ['*'], 'view only' => $views] as $who => $perms) {
    $areas = (new SideMenu(['perms' => $perms]))->areas();
    foreach ($areas as $name => $area) {
        if (in_array($name, $noPage, true)) {
            $same(
                "$who, $name: the row is one button, with no address",
                ['button', '', ''],
                [$area['row'], $area['href'], $area['arrow']]
            );
            continue;
        }
        $same(
            "$who, $name: a link to its first entry, and an arrow with a name",
            ['a', $area['entries'][0], "Show or hide $name"],
            [$area['row'], $area['href'], $area['arrow']]
        );
    }
    $same("$who: the areas without a page are there", [], array_diff($noPage, array_keys($areas)));
    foreach (
        [
            'Hosts' => 'host/overview', 'Groups' => 'group/overview',
            'Images' => 'image/overview', 'Storage Groups' => 'storagegroup/overview',
            'Snapins' => 'snapin/overview', 'Software' => 'software/overview',
            'Network' => 'network/netoverview', 'Printers' => 'printer/list',
            'Users' => 'user/list', 'Hardware Models' => 'hardwaremodel/list',
        ] as $name => $href
    ) {
        $same("$who: $name opens $href", $href, $areas[$name]['href'] ?? null);
    }
}
$areas = (new SideMenu())->areas();
$same('LDAP, a plugin, opens its list', 'ldap/list', $areas['LDAP Management']['href']);
$same('Roles, with only a list, is a direct link', false, isset($areas['Roles']));
$areas = (new SideMenu(['removed' => ['host' => 'overview']]))->areas();
$same('a hook removes the Overview: the first entry that is left', 'host/list', $areas['Hosts']['href']);
SideMenuRig::$removed = [];
$same(
    'an entry in MENU_SUB_NODE has the address of the other node',
    '../management/index.php?node=hardwaremanufacturer&sub=list',
    FogTestHarness::callStatic('FOGPage', '_menuEntryAddress', ['hardwaremodel', 'manufacturers'])
);

/*
 * 3. The page on the screen.
 */
foreach (
    [
        ['host', 'overview', ['Hosts'], ['host/overview']],
        ['host', 'edit', ['Hosts'], []],
        ['winpe', 'list', ['Boot', 'WinPE Boot Media'], ['winpe/list']],
        ['audit', 'list', ['Logging'], ['audit']],
        ['role', 'list', [], ['role']],
        ['hardwaremanufacturer', 'list', ['Hardware Models'], ['hardwaremanufacturer/list']],
        ['hardwaremanufacturer', 'edit', ['Hardware Models'], ['hardwaremanufacturer/list']],
        ['host', 'import', ['Hosts'], ['host/export']],
        ['module', 'edit', [], ['service']],
    ] as list($node, $sub, $open, $current)
) {
    $menu = new SideMenu(['node' => $node, 'sub' => $sub]);
    $areas = $menu->areas();
    $same(
        "$node/$sub: the open areas",
        $open,
        array_keys(array_filter($areas, static function ($area) {
            return $area['drawn'];
        }))
    );
    $same(
        "$node/$sub: each button says what is drawn",
        [],
        array_filter($areas, static function ($area) {
            return $area['open'] !== $area['drawn'];
        })
    );
    $same("$node/$sub: aria-current on the lowest entry alone", $current, $menu->current());
}

/*
 * 4. The closed sections.
 */
$closed = static function (array $page): array {
    return array_keys((new SideMenu($page))->sections(), false, true);
};
$same('one closed section', ['imaging'], $closed(['closed' => 'imaging']));
$same(
    'it is the preference of the signed-in user',
    [3, 'menu.closed'],
    array_values(SideMenuRig::$read)
);
$same(
    'the two sections of the shell close too',
    ['pluginoptions', 'resources'],
    $closed(['closed' => 'resources,pluginoptions'])
);
foreach (
    [
        'the section of the page' => ['host', 'list', 'inventory'],
        'the section of a page that is no entry' => ['host', 'edit', 'inventory'],
        'Plugin Options with the page of a plugin' => ['ldap', 'list', 'pluginoptions'],
        'Resources with the License page' => ['license', '', 'resources'],
    ] as $what => list($node, $sub, $key)
) {
    $page = ['node' => $node, 'sub' => $sub, 'closed' => "$key,imaging"];
    $same("$what is open, and another one stays closed", ['imaging'], $closed($page));
    $t->check(
        "$what: the script still gets it as closed",
        in_array($key, explode(',', (new SideMenu($page))->stored()), true)
    );
}
foreach (['nosuchsection', '', ',', 'Imaging', '"><b>'] as $value) {
    $same(
        "the value '$value' closes nothing, and does not reach the page",
        [[], ''],
        [$closed(['closed' => $value]), (new SideMenu(['closed' => $value]))->stored()]
    );
}
$same('an unknown key beside a known one', ['agent'], $closed(['closed' => 'nosuchsection,agent']));
$same('a read that fails closes nothing', [], $closed(['closed' => null]));
$same(
    'the section of the plugin nodes has a key too',
    ['inventory' => 'Inventory', 'plugins' => 'Plugins'],
    array_column(FOGPage::sectionMenu(['host' => ['H', 'x'], 'zz' => ['Z', 'x']]), 'label', 'key')
);

/*
 * 5. The Preferences dialog.
 */
FogTestHarness::getStatic('FOGBase', 'DB')->responder = static function ($sql) {
    return false === strpos($sql, 'FROM `userPrefs`')
        ? null
        : [['upKey' => 'menu.closed', 'upValue' => 'imaging']];
};
$same(
    'the dialog lists Side menu, Closed sections, with Reset',
    [[
        'id' => 'menu',
        'title' => 'Side menu',
        'button' => 'Reset',
        'rows' => [['id' => 'closed', 'name' => 'Closed sections', 'note' => '', 'keys' => ['menu.closed']]]
    ]],
    SavedPrefs::listed(3, [], time())['groups']
);

$t->finish();
