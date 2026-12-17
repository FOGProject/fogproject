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
    $html = (string)FOGPage::buildMainMenuItems($main, $hook, $resources);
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

$t->finish();
