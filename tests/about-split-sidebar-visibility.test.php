<?php
/**
 * Who sees License, API Documentation, API Tokens and Webhooks in the sidebar.
 *
 * The first two keep their rule: License needs settings.view, as the About
 * page it left does, and API Documentation needs settings.view (its
 * NODE_ALIASES entry). API Tokens and Webhooks changed on purpose, and Tom
 * approved it: they follow their OWN permission (apitoken.view, webhook.view)
 * instead of also needing settings.view, because they are no longer a link
 * under the About page.
 *
 * The sidebar is built by the real FOGPage::buildMainMenuItems() for a user
 * holding exactly the listed permissions.
 *
 * DB-free. Boots through FogTestHarness with a fake DB.
 *
 * Usage: php tests/about-split-sidebar-visibility.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Base\FOGPage;
use FOG\Items\User;

FogTestHarness::boot('about-split-sidebar-visibility');
FogTestHarness::fakeDb();

$user = (new User())->set('id', 3)->set('name', 'menu');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
$GLOBALS['node'] = 'home';

/**
 * Builds the sidebar for a user holding these permissions.
 *
 * The name of an area has the address of its first entry (#4238). It is taken
 * out, so that each check below finds the entry itself.
 *
 * @param array $perms the permission names
 *
 * @return array [main markup, resources markup]
 */
function asvSidebar(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $main = [];
    $hook = [];
    $resources = '';
    $html = (string)preg_replace(
        '#<a class="fog-menu-name\b.*?</a>#s',
        '',
        (string)FOGPage::buildMainMenuItems($main, $hook, $resources)
    );
    return [$html, $resources];
}

$t = new FogChecks();
$apiGroup = '<p>API<i class="nav-arrow';

// Rows: permission set => [license in Resources, apidocs, apitokens, webhooks,
// API group label]. Every entry is "is it in the sidebar".
$rows = [
    'settings.view' => [true, true, false, false, true],
    'apitoken.view' => [false, false, true, false, true],
    'webhook.view' => [false, false, false, true, true],
    'host.view' => [false, false, false, false, false],
];
foreach ($rows as $permString => $want) {
    list($main, $resources) = asvSidebar([$permString]);
    $all = $main . $resources;
    $t->check(
        "$permString: License is in Resources only when allowed",
        $want[0] === (false !== strpos($resources, 'node=license'))
        && false === strpos($main, 'node=license')
    );
    $t->check(
        "$permString: API Documentation shows only when allowed",
        $want[1] === (false !== strpos($main, 'node=apidocs'))
        && false === strpos($resources, 'node=apidocs')
    );
    $t->check(
        "$permString: API Tokens shows only on its own permission",
        $want[2] === (false !== strpos($all, 'node=apitokens'))
    );
    $t->check(
        "$permString: Webhooks shows only on its own permission",
        $want[3] === (false !== strpos($all, 'node=webhooks'))
    );
    $t->check(
        "$permString: the API group label shows when any child does",
        $want[4] === (false !== strpos($main, $apiGroup))
    );
}

// An administrator sees all four, and the three API entries sit under the
// one group label, in order.
list($main, $resources) = asvSidebar(['*']);
$t->check(
    '* sees License in Resources and the API group in the main menu',
    false !== strpos($resources, 'node=license')
    && false !== strpos($main, $apiGroup)
);
$g = strpos($main, $apiGroup);
$docs = strpos($main, 'node=apidocs', (int)$g);
$tokens = strpos($main, 'node=apitokens', (int)$g);
$hooks = strpos($main, 'node=webhooks', (int)$g);
$t->check(
    '* sees API Documentation, API Tokens and Webhooks under that label, in order',
    false !== $g && false !== $docs && false !== $tokens && false !== $hooks
    && $docs < $tokens && $tokens < $hooks
);

// ---------------------------------------------------------------------------
// The Boot group. Kernels & Inits and Secure Boot keep the settings.view rule
// of the About page they left. Boot PINs follows its own permission
// (task.task) and no longer needs settings.view, which Tom decided for the
// API pair and the Boot PINs alike. Deleted Menu Items is a link under the
// iPXE Menu, so it shows to whoever sees that entry (ipxe.view): there is no
// settings.view filter on it.
//
// Rows: permission set => [kernels, secureboot, bootpins, Deleted Menu Items,
// Boot group label].
// ---------------------------------------------------------------------------
$bootGroup = '<p>Boot<i class="nav-arrow';
$bootRows = [
    ['settings.view', [true, true, false, false, true]],
    ['apitoken.view', [false, false, false, false, false]],
    ['task.task', [false, false, true, false, true]],
    ['ipxe.view', [false, false, false, true, true]],
    ['settings.view+ipxe.view', [true, true, false, true, true]],
    ['host.view', [false, false, false, false, false]],
];
foreach ($bootRows as $row) {
    list($permString, $want) = $row;
    list($main, $resources) = asvSidebar(explode('+', $permString));
    $t->check(
        "$permString: Kernels & Inits shows only on settings.view",
        $want[0] === (false !== strpos($main, 'node=kernels&sub=kernel'))
    );
    $t->check(
        "$permString: Secure Boot shows only on settings.view",
        $want[1] === (false !== strpos($main, 'node=secureboot'))
    );
    $t->check(
        "$permString: Boot PINs shows only on its own permission",
        $want[2] === (false !== strpos($main, 'node=bootpins'))
    );
    $t->check(
        "$permString: Deleted Menu Items shows only with the iPXE Menu",
        $want[3] === (false !== strpos($main, 'node=ipxe&sub=recentlydeleted'))
    );
    $t->check(
        "$permString: the Boot group label shows when any child does",
        $want[4] === (false !== strpos($main, $bootGroup))
    );
}
list($main, $resources) = asvSidebar(['*']);
$g = strpos($main, $bootGroup);
$pos = [];
foreach (['ipxe', 'winpe', 'kernels', 'secureboot', 'bootpins'] as $n) {
    $pos[$n] = false === $g ? false : strpos($main, 'node=' . $n, (int)$g);
}
$t->check(
    '* sees the five Boot entries under one label, in order',
    false !== $g && !in_array(false, $pos, true)
    && $pos['ipxe'] < $pos['winpe'] && $pos['winpe'] < $pos['kernels']
    && $pos['kernels'] < $pos['secureboot'] && $pos['secureboot'] < $pos['bootpins']
);
$t->check(
    '* sees the label after the Imaging heading and before Infrastructure',
    false !== $g
    && $g > strpos($main, 'Imaging')
    && $g < strpos($main, 'Infrastructure')
);

// Image Stores (#4248) has no permission of its own: it shows with Storage Nodes.
foreach (['storagenode.view' => true, 'storagenode.edit' => false, 'storagegroup.view' => false, 'settings.view' => false] as $permString => $want) {
    list($main, $resources) = asvSidebar([$permString]);
    $t->check("$permString: Image Stores " . ($want ? 'shows' : 'does not show'), $want === (false !== strpos($main . $resources, 'node=imagestores')));
}
list($main, $resources) = asvSidebar(['*']);
preg_match_all('/\?node=(\w+)/', $main, $links);
// Storage Nodes has a link for each of its subs, and Image Stores has one.
$t->check(
    '* sees Image Stores with one entry, directly after Storage Nodes: ' . implode(' ', $links[1]),
    1 === substr_count(implode(' ', $links[1]), 'imagestores') && false !== strpos(implode(' ', $links[1]), 'storagenode imagestores syncpath')
);

// The About page's own sub-menu no longer lists the three that left.
$aboutSrc = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Base/FOGPage.php'
);
$aboutList = '';
if (preg_match("/case 'about':(.*?)case 'network':/s", $aboutSrc, $m)) {
    $aboutList = $m[1];
}
$t->check(
    'the About sub-menu offers none of license, apitokens or webhooks',
    '' !== $aboutList
    && false === strpos($aboutList, "'license'")
    && false === strpos($aboutList, "'apitokens'")
    && false === strpos($aboutList, "'webhooks'")
);
$t->check(
    'the About sub-menu offers none of the Boot group pages either',
    '' !== $aboutList
    && false === strpos($aboutList, "'kernel'")
    && false === strpos($aboutList, "'initrd'")
    && false === strpos($aboutList, "'secureBoot'")
    && false === strpos($aboutList, "'bootpins'")
    && false === strpos($aboutList, "'recentlydeleted'")
);

$t->finish();
