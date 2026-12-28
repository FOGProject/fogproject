<?php
/**
 * An edit page shows its Save buttons only to a user whose post the server
 * accepts.
 *
 * Every tab of an edit page posts to sub=edit. FOGPage::tabFields() renders
 * the tabs of every edit page, core and plugin. For a user whom that post
 * refuses, makeButton() hides the buttons that write. The buttons stay in the
 * page: the tab scripts read the action and method of the post from them.
 *
 * Usage: php tests/edit-page-commit-buttons-need-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('edit-page-commit-buttons-need-permission');
FogTestHarness::fakeDb();

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}

$commit = [
    'general-send',
    'host-printer-send',
    'host-printer-remove',
    'host-snapin-order-save',
    // Commit buttons of edit tabs that the suffix does not find.
    'ad-clear',
    'approve-report-key',
    'clear-node-key',
    'confirm-node-pin',
    'read-node-pin',
    'deletepowermanagementConfirm',
    'macaddress-add',
    'macaddress-table-delete',
    'ondemandCreateBtn',
    'pm-delete',
    'powermanagement-delete',
    'regenerate-node-key',
    'scheduleBtn',
    'scheduleCreateBtn',
    'storagenode-addresses-add'
];
// Split buttons, which makeSplitButton() draws.
$split = ['macaddress-table-update-image', 'scheduleBtn'];
// Not a write to this page: each keeps its own check, or writes nothing.
// tasking-send posts to sub=deploy, which needs the task permission. The two
// Remove buttons post to subs that need delete, not edit.
$other = [
    'tasking-send',
    'hardwaremodel-rule-remove',
    'hardwaremanufacturer-alias-remove',
    'host-group-create',
    'host-group-create-send',
    'host-group-create-cancel',
    'host-software-remove-cancel'
];
$button = static function ($id) {
    return FOGPage::makeButton($id, 'x', 'btn', 'data-x="1"');
};
$tabs = [
    [
        'name' => 'General',
        'id' => 'general',
        'generator' => static function () use ($button, $commit, $other, $split) {
            // A tab that renders tabs of its own must not end the lock.
            echo FOGPage::tabFields([], false);
            foreach (array_merge($commit, $other) as $id) {
                echo $button($id);
            }
            foreach ($split as $id) {
                echo FOGPage::makeSplitButton($id, 'x', []);
            }
        }
    ]
];
$splitHidden = static function ($html, $id) {
    return 1 === preg_match(
        '/<div class="btn-group float-end d-none"><button[^>]* id="' . $id . '"/',
        $html
    );
};
$hidden = static function ($html, $id) {
    return false !== strpos($html, "id=\"$id\" class=\"btn d-none\"");
};

$t = new FogChecks();
foreach (
    [
        'view only' => [['host.view'], 'edit'],
        'view and task' => [['host.view', 'host.task'], 'edit'],
        'edit' => [['host.view', 'host.edit'], 'edit'],
        'full access' => [['*'], 'edit'],
        'view only, not an edit page' => [['host.view'], 'list']
    ] as $label => list($perms, $sub)
) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = $sub;
    $html = FOGPage::tabFields($tabs, false);
    $refused = 'edit' === $sub && !Authorization::can(
        Authorization::resolvePagePermission('host', 'edit', true)
    );
    $t->check(
        "$label: the case is what it says",
        $refused === in_array($label, ['view only', 'view and task'], true)
    );
    foreach ($commit as $id) {
        $t->check("$label: $id", $refused === $hidden($html, $id));
    }
    foreach ($split as $id) {
        $t->check("$label: split $id", $refused === $splitHidden($html, $id));
    }
    foreach ($other as $id) {
        $t->check("$label: $id stays", false !== strpos($html, "id=\"$id\" class=\"btn\""));
    }
    $t->check(
        "$label: the buttons stay in the page",
        count($commit) + count($other) === substr_count($html, 'data-x="1"')
    );
    $t->check(
        "$label: a button after the tabs is not touched",
        false !== strpos($button('general-send'), 'class="btn"')
    );
}

$t->finish();
