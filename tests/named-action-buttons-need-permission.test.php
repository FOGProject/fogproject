<?php
/**
 * A button that posts to its own sub shows only to a user whom that post
 * accepts: Delete on an edit page, Create New on an association tab, the FOS
 * secret buttons, Add rule, Request PIN and the pending host and MAC lists.
 *
 * Usage: php tests/named-action-buttons-need-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Image;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('named-action-buttons-need-permission');
FogTestHarness::fakeDb();

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);

$as = static function ($node, $sub, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
};
$page = static function ($class, $method) {
    $page = (new \ReflectionClass('FOG\\Pages\\' . $class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, (new Image())->set('id', 7));
    ob_start();
    $page->$method();
    return ob_get_clean();
};
$has = static function ($html, $id) {
    return false !== strpos($html, "id=\"$id\"");
};

$t = new FogChecks();

// Delete on an edit page takes the delete right, not the edit right.
foreach (['image', 'storagenode', 'host'] as $node) {
    foreach (
        [
            'view and edit' => [["$node.view", "$node.edit"], true],
            'view and delete' => [["$node.view", "$node.delete"], false],
            'full access' => [['*'], false]
        ] as $label => list($perms, $hidden)
    ) {
        $as($node, 'edit', $perms);
        $html = FOGPage::makeButton('general-delete', 'x', 'btn');
        $t->check(
            "$node, $label: Delete",
            $hidden === (false !== strpos($html, 'd-none'))
        );
    }
}

// Create New X also needs the edit of the page that holds the tab.
foreach (
    [
        'create only' => [['host.view', 'group.create'], false],
        'edit only' => [['host.view', 'host.edit'], false],
        'edit and create' => [['host.view', 'host.edit', 'group.create'], true]
    ] as $label => list($perms, $shown)
) {
    $as('host', 'edit', $perms);
    $buttons = '';
    $modal = FOGPage::renderAssocCreate('host-group', 'group', $buttons, 7);
    $t->check("Create New, $label: button", $shown === $has($buttons, 'host-group-create'));
    $t->check("Create New, $label: modal", $shown === ('' !== $modal));
}

// FOS secrets: Add secret takes create, Replace value takes edit.
foreach (
    [
        [['fossecret.view'], false, false, false],
        [['fossecret.view', 'fossecret.create'], true, false, true],
        [['fossecret.view', 'fossecret.edit'], false, true, true],
        [['*'], true, true, true]
    ] as list($perms, $add, $replace, $form)
) {
    $as('fossecret', 'list', $perms);
    $html = $page('FosSecretManagement', 'index');
    $label = implode(' ', $perms);
    $t->check("$label: Add secret", $add === $has($html, 'fossecret-add'));
    $t->check("$label: Replace value", $replace === $has($html, 'fossecret-replace'));
    $t->check("$label: the form", $form === $has($html, 'fossecret-value'));
}

// Add rule posts to addrule, which takes create.
foreach (
    [
        [['hardwaremodel.view', 'hardwaremodel.edit'], false],
        [['hardwaremodel.view', 'hardwaremodel.create'], true]
    ] as list($perms, $shown)
) {
    $as('hardwaremodel', 'edit', $perms);
    $html = $page('HardwareModelManagement', 'hardwaremodelRules');
    $t->check(
        implode(' ', $perms) . ': Add rule',
        $shown === $has($html, 'hardwaremodel-rule-add')
    );
}

// Request PIN also needs the Deploy task type.
foreach (
    [
        [['image.view', 'task.task'], false],
        [['image.view', 'tasktype.1'], false],
        [['image.view', 'task.task', 'tasktype.1'], true]
    ] as list($perms, $shown)
) {
    $as('image', 'edit', $perms);
    $html = $page('ImageManagement', 'imageBootPin');
    $t->check(
        implode(' ', $perms) . ': Request PIN',
        $shown === $has($html, 'image-request-pin')
    );
}

// Pending hosts and pending MACs.
foreach (
    [
        [['host.view'], false, false],
        [['host.view', 'host.edit'], true, false],
        [['host.view', 'host.delete'], false, true],
        [['*'], true, true]
    ] as list($perms, $edit, $delete)
) {
    $label = implode(' ', $perms);
    $as('host', 'pending', $perms);
    $html = $page('HostManagement', 'pending');
    $t->check("$label: approve hosts", $edit === $has($html, 'approve'));
    $t->check("$label: delete hosts", $delete === $has($html, 'delete'));
    $as('host', 'pendingMacs', $perms);
    $html = $page('HostManagement', 'pendingMacs');
    foreach (['approve', 'approveAll', 'delete'] as $id) {
        $t->check("$label: MAC $id", $edit === $has($html, $id));
    }
}

$t->finish();
