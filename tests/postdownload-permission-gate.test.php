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
    'syncpath is registered with view and edit, and nothing else',
    isset($registry['syncpath']) && ['view', 'edit'] === $registry['syncpath']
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
    'there is no syncpath create or delete to grant',
    !in_array('create', $registry['syncpath'], true)
    && !in_array('delete', $registry['syncpath'], true)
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

$t->finish();
