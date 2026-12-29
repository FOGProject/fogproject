<?php
/**
 * Prints the HTML of the Remote FOG Servers page as JSON, one page for each set
 * of permissions, for the tests that run its script in jsdom.
 *
 * Usage: php tests/lib/remote-server-html.php '{"name": ["remoteserver.view"]}'
 */
require_once __DIR__ . '/fog-test-harness.php';
FogTestHarness::boot('remote-server-html');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$GLOBALS['node'] = 'remoteserver';
$GLOBALS['sub'] = 'list';
$pages = [];
foreach ((array)json_decode($argv[1], true) as $name => $permissions) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $permissions]);
    $page = (new \ReflectionClass(\FOG\Pages\RemoteServerManagement::class))
        ->newInstanceWithoutConstructor();
    ob_start();
    $page->index();
    $pages[$name] = ob_get_clean();
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($pages);
FogTestHarness::verdict();
