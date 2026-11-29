<?php
/**
 * Who may open, change and delete a Quick Registration Profile (#2201).
 *
 * A profile decides how a machine that boots with `regprofile=<slug>` is
 * named, imaged and grouped, so each action has its own permission:
 * regprofile.view, .create, .edit and .delete. Executed, not read as source:
 * resolvePagePermission() is the call the router makes for a page, and
 * resolveApiPermission() is the one it makes for the REST routes.
 *
 * Usage: php tests/regprofile-permission-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-permission-gate');
FogTestHarness::fakeDb();

$t = new FogChecks();

$page = function ($sub, $post) {
    return FOG\Auth\Authorization::resolvePagePermission('regprofile', $sub, $post);
};

$t->check('the list and the page index need regprofile.view',
    'regprofile.view' === $page('list', false)
    && 'regprofile.view' === $page('', false));
$t->check('the edit form needs regprofile.view', 'regprofile.view' === $page('edit', false));
$t->check('the group list needs regprofile.view',
    'regprofile.view' === $page('getGroupsList', false));
$t->check('the create form and its POST need regprofile.create',
    'regprofile.create' === $page('add', false)
    && 'regprofile.create' === $page('add', true)
    && 'regprofile.create' === $page('addModal', false));
$t->check('saving an edit needs regprofile.edit', 'regprofile.edit' === $page('edit', true));
$t->check('delete needs regprofile.delete',
    'regprofile.delete' === $page('delete', true)
    && 'regprofile.delete' === $page('deletemulti', true));

$registry = FOG\Auth\Authorization::coreRegistry();
$t->check(
    'the four actions are registered, and no others',
    isset($registry['regprofile'])
        && ['view', 'create', 'edit', 'delete'] === $registry['regprofile']
);
$t->check(
    'a role may be granted regprofile.* as a core node',
    FOG\Auth\Authorization::isCoreOwnedNode('regprofile')
);

$api = function ($route, $class) {
    return FOG\Auth\Authorization::resolveApiPermission($route, $class);
};
$t->check('the REST list needs regprofile.view', 'regprofile.view' === $api('list', 'regprofile'));
$t->check('the REST create needs regprofile.create', 'regprofile.create' === $api('create', 'regprofile'));
$t->check('the REST update needs regprofile.edit', 'regprofile.edit' === $api('update', 'regprofile'));
$t->check('the REST delete needs regprofile.delete', 'regprofile.delete' === $api('delete', 'regprofile'));

$t->finish();
