<?php
/**
 * Who may read and change the post-download scripts and Storage Sync (#2322).
 *
 * A script runs as root in FOS on every host that deploys, so
 * postdownload.edit equals admin. The primary group of a sync path decides
 * whose root-run scripts replace the other groups', so syncpath.edit equals
 * admin too. No schema step seeds either permission, so only a holder of '*'
 * has them until an administrator grants them. Executed, not read as source:
 * resolvePagePermission() is the call the router makes for a page, and can()
 * is the one every button asks.
 *
 * Usage: php tests/postdownload-permission-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('postdownload-permission-gate');
FogTestHarness::fakeDb();

$t = new FogChecks();

$page = function ($sub, $post) {
    return FOG\Auth\Authorization::resolvePagePermission('postdownload', $sub, $post);
};

$registry = FOG\Auth\Authorization::coreRegistry();
$t->check(
    'the node is registered with view and edit, and nothing else',
    isset($registry['postdownload'])
        && ['view', 'edit'] === $registry['postdownload']
);
$t->check(
    'a role may be granted postdownload.* as a core node',
    FOG\Auth\Authorization::isCoreOwnedNode('postdownload')
);

$t->check(
    'the page and a file read need postdownload.view',
    'postdownload.view' === $page('', false)
    && 'postdownload.view' === $page('getfile', false)
    && 'postdownload.view' === $page('getfilelist', false)
);
// The check POST would resolve to edit by default, which would take it away
// from a viewer. The override keeps it on view.
$t->check(
    'the script check is a POST that needs only postdownload.view',
    'postdownload.view' === $page('checkscript', true)
);
$t->check(
    'save, create and delete each need postdownload.edit',
    'postdownload.edit' === $page('save', true)
    && 'postdownload.edit' === $page('newscript', true)
    && 'postdownload.edit' === $page('removescript', true)
);

// The script history (phase 2). Reading a version needs only view. Restoring
// one writes a root-run script, and purging one removes the record of what ran,
// so both are POSTs that need edit. Neither name starts with a prefix that
// _subToAction() maps to another action.
$t->check(
    'the history list and one version need postdownload.view',
    'postdownload.view' === $page('gethistory', false)
    && 'postdownload.view' === $page('getrevision', false)
);
$t->check(
    'restore and purge of history each need postdownload.edit',
    'postdownload.edit' === $page('restorescript', true)
    && 'postdownload.edit' === $page('purgehistory', true)
);
// The one-time import from the master node (S3) copies a share into the script
// store, so a POST needs edit. Its name must not start with import, add,
// create or upload: _subToAction() maps those to create, which this page
// does not register.
$t->check(
    'the import from the master node is a POST that needs postdownload.edit',
    'postdownload.edit' === $page('pullfrommaster', true)
);

// can(): a user with the permissions of an operator cannot edit.
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [
        1 => ['*'],
        2 => ['host.view', 'host.edit', 'image.view', 'task.view', 'task.task'],
        3 => ['postdownload.view', 'syncpath.view'],
    ]
);
$t->check(
    'an operator without a grant cannot edit scripts',
    !FOG\Auth\Authorization::can('postdownload.edit', 2)
    && !FOG\Auth\Authorization::can('postdownload.view', 2)
);
$t->check(
    'a viewer reads the scripts and cannot edit them',
    FOG\Auth\Authorization::can('postdownload.view', 3)
    && !FOG\Auth\Authorization::can('postdownload.edit', 3)
);
$t->check(
    'a holder of * can edit scripts',
    FOG\Auth\Authorization::can('postdownload.edit', 1)
);

// Storage Sync: the same shape, on its own node.
$sync = function ($sub, $post) {
    return FOG\Auth\Authorization::resolvePagePermission('syncpath', $sub, $post);
};
$t->check(
    'syncpath is registered with view, create, edit and delete (#2336)',
    isset($registry['syncpath'])
        && ['view', 'create', 'edit', 'delete'] === $registry['syncpath']
);
$t->check(
    'a role may be granted syncpath.* as a core node',
    FOG\Auth\Authorization::isCoreOwnedNode('syncpath')
);
$t->check(
    'the list, the edit page and its grids need syncpath.view',
    'syncpath.view' === $sync('', false)
    && 'syncpath.view' === $sync('list', true)
    && 'syncpath.view' === $sync('edit', false)
    && 'syncpath.view' === $sync('getStoragegroupsList', false)
    && 'syncpath.view' === $sync('getSyncpathPrimaryStoragegroups', false)
);
$t->check(
    'every write of the edit page is a POST that needs syncpath.edit',
    'syncpath.edit' === $sync('edit', true)
);
$t->check(
    'the create page and its POST need syncpath.create',
    'syncpath.create' === $sync('add', false)
    && 'syncpath.create' === $sync('add', true)
    && 'syncpath.create' === $sync('addModal', false)
);
$t->check(
    'a delete needs syncpath.delete',
    'syncpath.delete' === $sync('delete', true)
    && 'syncpath.delete' === $sync('deletemulti', true)
);
$t->check(
    'the REST classes of a sync path map onto the syncpath node',
    'syncpath.view' === FOG\Auth\Authorization::resolveApiPermission('list', 'syncpath')
    && 'syncpath.edit' === FOG\Auth\Authorization::resolveApiPermission('update', 'syncpathassociation')
);
$t->check(
    'a viewer reads Storage Sync and cannot edit it',
    FOG\Auth\Authorization::can('syncpath.view', 3)
    && !FOG\Auth\Authorization::can('syncpath.edit', 3)
);
$t->check(
    'an operator without a grant has no Storage Sync access',
    !FOG\Auth\Authorization::can('syncpath.view', 2)
    && !FOG\Auth\Authorization::can('syncpath.edit', 2)
);
$t->check(
    'a holder of * can edit Storage Sync',
    FOG\Auth\Authorization::can('syncpath.edit', 1)
);
$t->check(
    'a holder of * can create and delete a Storage Sync item; a viewer cannot',
    FOG\Auth\Authorization::can('syncpath.create', 1)
    && FOG\Auth\Authorization::can('syncpath.delete', 1)
    && !FOG\Auth\Authorization::can('syncpath.create', 3)
    && !FOG\Auth\Authorization::can('syncpath.delete', 3)
);

// The sidebar: the create link shows only to a holder of syncpath.create.
$subMenu = new \ReflectionMethod('FOG\\Base\\FOGPage', '_buildSubMenuItems');
$subMenu->setAccessible(true);
$menuFor = function ($userID) use ($subMenu) {
    $user = (new \FOG\Items\User())->set('id', $userID)->set('name', 'u' . $userID);
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    return $subMenu->invoke(null, 'syncpath');
};
$adminMenu = $menuFor(1);
$t->check(
    'a holder of * sees "Create New Storage Sync Item" in the sidebar',
    'Create New Storage Sync Item' === ($adminMenu['add'] ?? null)
    && 'List All Storage Sync Items' === ($adminMenu['list'] ?? null)
);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [
        1 => ['*'],
        2 => ['host.view', 'host.edit', 'image.view', 'task.view', 'task.task'],
        3 => ['postdownload.view', 'syncpath.view'],
        4 => ['syncpath.view', 'syncpath.edit'],
        5 => ['syncpath.view', 'syncpath.create'],
    ]
);
$t->check(
    'a viewer and an editor see no create link',
    !isset($menuFor(3)['add']) && !isset($menuFor(4)['add'])
);
$t->check(
    'a holder of syncpath.create sees the create link',
    isset($menuFor(5)['add'])
);

// REST stays read-only for a sync item: POST /syncpath matches no route.
$prop = new \ReflectionProperty('FOG\Router\Route', 'router');
$prop->setAccessible(true);
$define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
$define->setAccessible(true);
$router = \FastRoute\simpleDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);
$prop->setValue(null, $router);
foreach ([['POST', '/syncpath'], ['PUT', '/syncpath/5'], ['DELETE', '/syncpath/5']] as $w) {
    $t->check(
        "$w[0] $w[1] matches no route",
        \FastRoute\Dispatcher::FOUND !== $router->dispatch($w[0], $w[1])[0]
    );
}
$t->check(
    'control: GET /syncpath and POST /storagegroup still match',
    \FastRoute\Dispatcher::FOUND === $router->dispatch('GET', '/syncpath')[0]
    && \FastRoute\Dispatcher::FOUND === $router->dispatch('POST', '/storagegroup')[0]
);

$t->finish();
