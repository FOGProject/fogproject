<?php
/**
 * The sidebar is laid out in sections under plain headings.
 *
 * It used to be one flat list with two collapsible groups. The things that go
 * wrong with sections are all silent:
 *
 *   - a node that no section names drops out of the menu, or lands in the
 *     wrong place. A plugin's node is the case that matters: the core cannot
 *     name it, so it has to land under Plugins, at the end;
 *   - a heading whose nodes were all filtered out by permission renders over
 *     an empty gap, which reads as a rendering fault and not as a permission;
 *   - the sections come out in another order than the one agreed.
 *
 * FOGPage::sectionMenu() holds the layout and runs here with plain values.
 * buildMainMenuItems() runs here too, so the permission filter and the real
 * renderer are in the path.
 *
 * Usage: php tests/sidebar-sections.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Base\FOGPage;
use FOG\Items\User;

FogTestHarness::boot('sidebar-sections');
FogTestHarness::fakeDb();

// A signed-in user, so the sidebar builds at all.
$user = (new User())->set('id', 3)->set('name', 'menu');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}

$t = new FogChecks();
$GLOBALS['node'] = 'home';

$nodeOrder = [
    'home',
    'host', 'group', 'task', 'regprofile', 'hardwaremodel',
    'image', 'postdownload', 'fossecret', 'ipxe', 'winpe',
    'kernels', 'secureboot', 'bootpins',
    'storagegroup', 'storagenode', 'syncpath', 'remoteserver', 'network',
    'service', 'module', 'bundle', 'software', 'snapin', 'printer', 'client',
    'report', 'firmware', 'activity', 'audit', 'logviewer', 'agentactivity',
    'about', 'apidocs', 'apitokens', 'webhooks', 'user', 'usergroup', 'role',
    'site', 'plugin',
];
$headings = [
    'Inventory', 'Imaging', 'Infrastructure', 'Agent', 'Reports',
    'Administration', 'Plugins',
];

/*
 * 1. The layout, driven with plain values.
 */
$menu = [];
// Reverse order on purpose: the layout, not the menu array, decides.
foreach (array_reverse($nodeOrder) as $n) {
    $menu[$n] = [$n, 'fas fa-x'];
}
$menu = ['zz-plugin-node' => ['Zed', 'fas fa-x']] + $menu;
$layout = FOGPage::sectionMenu($menu);
$t->check(
    'the sections come out in the agreed order, Dashboard first and unlabeled',
    array_merge([''], $headings) === array_column($layout, 'label')
);
$flat = [];
foreach ($layout as $section) {
    $flat = array_merge($flat, array_keys($section['nodes']));
}
$t->check(
    'the nodes come out in the agreed order, the unknown one last',
    array_merge($nodeOrder, ['zz-plugin-node']) === $flat
);
$last = end($layout);
$t->check(
    'an unknown plugin node lands under Plugins',
    'Plugins' === $last['label']
    && ['zz-plugin-node'] === array_values(
        array_diff(array_keys($last['nodes']), ['plugin'])
    )
);
$t->check(
    'a menu with no plugin node still shows the Plugins management entry '
    . 'under Administration, not under Plugins',
    ['about', 'apidocs', 'apitokens', 'webhooks', 'user', 'usergroup', 'role',
        'site', 'plugin']
    === array_keys(
        FOGPage::sectionMenu(array_diff_key($menu, ['zz-plugin-node' => 1]))[6]['nodes']
    )
);
$t->check(
    'a section with every node filtered out is not in the layout',
    ['', 'Inventory'] === array_column(
        FOGPage::sectionMenu(
            ['home' => ['Dashboard', 'x'], 'host' => ['Hosts', 'x']]
        ),
        'label'
    )
);

/*
 * 2. The real path: permission filter, hooks, renderer.
 */
/**
 * Builds the sidebar for a user holding these permissions.
 *
 * @param array $perms the permission names
 *
 * @return string
 */
function sectionedSidebarFor(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $main = [];
    $hook = [];
    return (string)FOGPage::buildMainMenuItems($main, $hook);
}
/**
 * The section headings, in order: the nav-header items that sit at the top
 * level of the list. The Reports pages carry nav-headers of their own inside
 * their submenu, so a nav-header found inside a <ul> does not count.
 *
 * @param string $html the sidebar markup
 *
 * @return array
 */
function headingsOf($html)
{
    preg_match_all(
        '#<ul\b|</ul>|<li class="nav-header">(.*?)</li>#',
        $html,
        $m,
        PREG_SET_ORDER
    );
    $depth = 0;
    $found = [];
    foreach ($m as $tok) {
        if ('<ul' === substr($tok[0], 0, 3)) {
            $depth++;
        } elseif ('</ul>' === $tok[0]) {
            $depth--;
        } elseif (0 === $depth) {
            $found[] = $tok[1];
        }
    }
    return $found;
}

FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MAIN_MENU_DATA',
    function ($args) {
        $args['main']['zz-plugin-node'] = ['Zed', 'fas fa-x'];
    }
);
$all = sectionedSidebarFor(['*']);
$t->check(
    'a full-access sidebar carries every heading, in order, ending at Plugins',
    $headings === headingsOf($all)
);
$t->check(
    'the plugin node added through MAIN_MENU_DATA renders under Plugins',
    false !== strpos($all, 'node=zz-plugin-node')
    && strpos($all, 'node=zz-plugin-node') > strpos($all, '>Plugins</li>')
);
$t->check(
    'the Logging group is still one collapsible entry, inside Reports',
    strpos($all, '>Reports</li>') < strpos($all, 'Logging')
    && strpos($all, 'Logging') < strpos($all, '>Administration</li>')
);
$t->check(
    'the User Administration group is gone',
    false === strpos($all, 'User Administration')
);
$t->check(
    'Users, User Groups and Roles are plain entries under Administration',
    strpos($all, '>Administration</li>') < strpos($all, 'node=user')
    && strpos($all, 'node=role') < strpos($all, '>Plugins</li>')
);
// The nodes of the core that have both. No entry of one of the two is left.
preg_match_all('#\?node=(\w+)&sub=export"><i [^>]*></i><p>Import & Export</p>#', $all, $m);
$joined = $m[1];
sort($joined);
$t->check(
    'full access: Export and Import are one entry on each node with both (#4220)',
    ['group', 'host', 'image', 'ipxe', 'printer', 'snapin', 'software',
        'storagegroup', 'storagenode', 'user'] === $joined
    && 0 === preg_match('#<p>(Export|Import) |&sub=import"#', str_replace('<p>Import & Export</p>', '', $all))
);
preg_match_all('#<p>(Create New [^<]*)</p>#', $all, $m);
$t->check(
    'full access: only Hardware Models, whose list has no Add, and the plugin keep Create New (#4219)',
    ['Create New Hardware Model', 'Create New Zz-plugin-node'] === $m[1]
);
foreach (['bundle', 'regprofile', 'role', 'site', 'usergroup'] as $n) {
    $t->check(
        "full access: $n is a direct link to its list",
        false !== strpos($all, 'class="nav-link ajax-page-link" href="../management/index.php?node=' . $n . '"')
        && false === strpos($all, 'node=' . $n . '&sub=')
    );
}
$hostOnly = sectionedSidebarFor(['host.view']);
$t->check(
    'host.view alone: Export Host keeps its own words',
    false !== strpos($hostOnly, '&sub=export"><i class="nav-icon far fa-circle"></i><p>Export Host</p>')
    && false === strpos($hostOnly, 'Import')
);
$shown = headingsOf($hostOnly);
$t->check(
    'a heading whose nodes were all filtered out is not rendered',
    in_array('Inventory', $shown, true)
    && [] === array_intersect(
        $shown,
        ['Imaging', 'Infrastructure', 'Plugins']
    )
);
$t->check('a host viewer can reach Recently Deleted from Administration',
    in_array('Administration', $shown, true) && false !== strpos($hostOnly, 'node=recyclebin'));
$empty = false;
foreach (array_slice(preg_split('#<li class="nav-header">[^<]*</li>#', $hostOnly), 1) as $chunk) {
    $empty = $empty || false === strpos($chunk, 'node=');
}
$t->check('every heading that is rendered has an entry under it', !$empty);

/*
 * 2b. The client modules: one page on two nodes, and one entry (#4043).
 */
/**
 * The links of the sidebar to node=service and node=module.
 *
 * @param array  $perms the permission names
 * @param string $at    the node that is open
 *
 * @return array each link, from <a to </a>
 */
function clientSettingsLinks(array $perms, $at)
{
    $GLOBALS['node'] = $at;
    $html = sectionedSidebarFor($perms);
    $GLOBALS['node'] = 'home';
    preg_match_all('#<a [^>]*node=(?:service|module)\b[^>]*>.*?</a>#s', $html, $m);
    return $m[0];
}
foreach (
    [
        'both' => [['service.view', 'module.view'], 'service', ['service', 'module']],
        'service.view only' => [['service.view'], 'service', ['service']],
        'module.view only' => [['module.view'], 'module', ['module']],
        'full access' => [['*'], 'service', ['service', 'module']],
    ] as $who => list($perms, $opens, $nodes)
) {
    foreach (array_merge(['home'], $nodes) as $at) {
        $links = clientSettingsLinks($perms, $at);
        $link = (string)reset($links);
        $t->check(
            "$who, at node=$at: one entry, Agent/Client Settings, that opens node=$opens",
            1 === count($links)
            && false !== strpos($link, 'Agent/Client Settings')
            && false !== strpos($link, "node=$opens\"")
        );
        $t->check(
            "$who, at node=$at: the entry is " . ('home' === $at ? 'not ' : '') . 'active',
            ('home' !== $at) === (1 === preg_match('/class="[^"]*\bactive\b/', $link))
        );
        // An entry with a submenu is a "#" link, so it is not in $links.
        $t->check(
            "$who, at node=$at: the entry has no submenu",
            false !== strpos($link, 'ajax-page-link')
        );
    }
}

/*
 * 3. The License page heads the Resources section, not a main heading.
 *    API Documentation left it for the API group under Administration.
 */
/**
 * Builds the sidebar and returns its Resources entries.
 *
 * @param array $perms the permission names
 *
 * @return array [main markup, resources markup]
 */
function sidebarWithResources(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $main = [];
    $hook = [];
    $resources = '';
    $html = (string)FOGPage::buildMainMenuItems($main, $hook, $resources);
    return [$html, $resources];
}
list($main, $resources) = sidebarWithResources(['*']);
$t->check(
    'License renders in the Resources entries',
    false !== strpos($resources, 'node=license')
    && false === strpos($resources, 'nav-header')
);
$t->check(
    'License is no longer under a main heading',
    false === strpos($main, 'node=license')
);
$t->check(
    'API Documentation is no longer in Resources, and is in the main menu',
    false === strpos($resources, 'node=apidocs')
    && false !== strpos($main, 'node=apidocs')
);
list($main, $resources) = sidebarWithResources(['host.view']);
$t->check(
    'a user who may not open the License page does not see it',
    false === strpos($resources . $main, 'node=license')
);

/*
 * 4. The page shell: plain-case headings, Resources fed by the menu, and
 *    no collapse control on Plugin Options.
 */
$shell = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/management/other/index.php'
);
$t->check(
    'the shell headings are not all caps',
    false !== strpos($shell, "_('Plugin Options')")
    && false !== strpos($shell, "_('Resources')")
    && false !== strpos($shell, "_('Main Navigation')")
    && false === strpos($shell, "_('PLUGIN OPTIONS')")
    && false === strpos($shell, "_('RESOURCES')")
);
$t->check(
    'the Resources section prints the core resource entries first',
    1 === preg_match(
        "#_\('Resources'\); \?></li>\s*<\?= \\\$this->menuResources; \?>#",
        $shell
    )
);
$t->check(
    'Plugin Options has no collapse control, like every other heading',
    false === strpos($shell, 'plugin-options-alternate')
    && false === strpos(
        (string)file_get_contents(
            dirname(__DIR__) . '/packages/web/management/js/fog/fog.common.js'
        ),
        'plugin-options-alternate'
    )
);

$t->finish();
