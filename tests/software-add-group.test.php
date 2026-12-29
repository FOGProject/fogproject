<?php
/**
 * Link software and Create New Software are one button with a menu (#4218).
 *
 * The Software tab of a host, a group and a bundle is one shared grid,
 * FOGPageRender::renderSoftwareGrid(). It is drawn here for each owner and for
 * four users: full access, edit without software.create, a locked grid, and
 * view only.
 *
 * The other association tabs keep their own Create New X button, so the output
 * of renderAssocCreate() is pinned byte for byte. Plugins call it too.
 *
 * DB-free. Usage: php tests/software-add-group.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPage;
use FOG\Items\Host;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('software-add-group');
FogTestHarness::fakeDb();
$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}

$as = static function ($node, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'edit';
};

/** Draws the grid of one owner, and returns the page as an XPath to query. */
$draw = static function ($node, $class, array $perms, $locked) use ($as) {
    $as($node, $perms);
    $ref = new \ReflectionClass('FOG\\Pages\\' . $class);
    $page = $ref->newInstanceWithoutConstructor();
    $obj = $ref->getProperty('obj');
    $obj->setAccessible(true);
    $obj->setValue($page, (new Host())->set('id', 7));
    $call = $ref->getMethod('renderSoftwareGrid');
    $call->setAccessible(true);
    ob_start();
    $call->invoke($page, "$node-software", $node, '', $locked);
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . ob_get_clean() . '</body>');
    return new \DOMXPath($dom);
};

/** The one element that a query finds, or null for none or several. */
$only = static function (\DOMXPath $page, $query) {
    $found = $page->query($query);
    $node = $found && 1 === $found->length ? $found->item(0) : null;
    return $node instanceof \DOMElement ? $node : null;
};

$t = new FogChecks();
$footer = "//div[@class='card-footer']";
foreach (
    [
        'host' => 'HostManagement',
        'group' => 'GroupManagement',
        'bundle' => 'BundleManagement'
    ] as $node => $class
) {
    $slug = "$node-software";
    $group = "$footer/div[@class='btn-group float-end']";

    // Full access: one gray group, Link is the button, Create is in the menu.
    $page = $draw($node, $class, ['*'], false);
    $link = $only($page, "$group/button[@id='$slug-link']");
    $t->check(
        "$node: Link software is the gray button of a group on the right",
        $link
        && 'btn btn-secondary' === $link->getAttribute('class')
        && 'button' === $link->getAttribute('type')
        && !$link->hasAttribute('disabled')
        && 'Link software' === $link->textContent
    );
    $arrow = $only($page, "$group/button[contains(@class, 'dropdown-toggle-split')]");
    $t->check(
        "$node: the arrow is gray and on",
        $arrow
        && false !== strpos($arrow->getAttribute('class'), 'btn-secondary')
        && !$arrow->hasAttribute('disabled')
    );
    $items = $page->query("$group/ul//*[contains(@class, 'dropdown-item')]");
    $create = $items && 1 === $items->length ? $items->item(0) : null;
    $t->check(
        "$node: Create New Software is the one item of the menu",
        $create instanceof \DOMElement
        && 'button' === $create->tagName
        && "$slug-create" === $create->getAttribute('id')
        && 'Create New Software' === $create->textContent
    );
    $t->check(
        "$node: the item carries the node and the address that the script reads",
        $create instanceof \DOMElement
        && 'software' === $create->getAttribute('data-create-node')
        && "../management/index.php?node=$node&sub=edit&id=7&tab=$slug" === $create->getAttribute('data-assoc-action')
    );
    $t->check(
        "$node: each of the two IDs and each dialog is there once",
        $only($page, "//*[@id='$slug-link']")
        && $only($page, "//*[@id='$slug-create']")
        && $only($page, "$footer/div[@id='$slug-linkModal']")
        && $only($page, "$footer/div[@id='$slug-createModal']//div[@id='$slug-create-form']")
    );

    // No arrow: the user may not create software, or the grid is locked.
    foreach (
        [
            'no software.create' => [["$node.view", "$node.edit"], false],
            'locked' => [['*'], true]
        ] as $label => list($perms, $locked)
    ) {
        $page = $draw($node, $class, $perms, $locked);
        $link = $only($page, "$footer/button[@id='$slug-link']");
        $t->check(
            "$node, $label: Link software is a plain gray button on the right",
            $link
            && 'btn btn-secondary float-end' === $link->getAttribute('class')
            && 'Link software' === $link->textContent
        );
        $t->check(
            "$node, $label: Link software is " . ($locked ? 'off' : 'on'),
            $link && $locked === $link->hasAttribute('disabled')
        );
        $t->check(
            "$node, $label: no arrow, no Create New Software and no dialog for it",
            0 === $page->query("//*[contains(@class, 'dropdown')]")->length
            && 0 === $page->query("//*[starts-with(@id, '$slug-create')]")->length
        );
        $t->check(
            "$node, $label: the Link dialog is there",
            null !== $only($page, "$footer/div[@id='$slug-linkModal']")
        );
    }

    // Software.create alone does not open the grid of an owner that the user
    // may not edit.
    $page = $draw($node, $class, ["$node.view", 'software.view', 'software.create'], false);
    $t->check(
        "$node, view only: the grid is there, with no button and no dialog",
        $only($page, "//table[@id='$slug-grid']")
        && 0 === $page->query('//button')->length
        && 0 === $page->query("//*[contains(@class, 'modal')]")->length
    );
}

// The button and the dialog of an ordinary association tab.
$as('host', ['*']);
$buttons = '<i>before</i>';
$modal = FOGPage::renderAssocCreate('host-group', 'group', $buttons, 7);
$t->check(
    "renderAssocCreate() adds the same button as before, got\n$buttons",
    '<i>before</i><button id="host-group-create" class="btn btn-secondary float-end"'
    . '  type="button" data-create-node="group" data-assoc-action="../management/index.php'
    . '?node=host&amp;sub=edit&amp;id=7&amp;tab=host-group" >Create New Group</button>' === $buttons
);
$t->check(
    "renderAssocCreate() returns the same dialog as before, got\n$modal",
    '<div class="modal modal-primary fade" style="display: none;" id="host-group-createModal" tabindex="-1">'
    . '<div class="modal-dialog modal-lg"><div class="modal-content">'
    . '<div class="modal-header">Create New Group</div>'
    . '<div class="modal-body"><div id="host-group-create-form"></div></div>'
    . '<div class="modal-footer">'
    . '<button id="host-group-create-cancel" class="btn btn-outline-secondary float-start"'
    . '  type="button" data-bs-dismiss="modal" >Cancel</button>'
    . '<button id="host-group-create-send" class="btn btn-primary float-end"  type="button" >Create</button>'
    . '</div></div></div></div>' === $modal
);
$buttons = '';
FOGPage::renderAssocCreate('host-ou', 'ou', $buttons, 7, 'OU');
$t->check(
    'renderAssocCreate() still takes a display name',
    false !== strpos($buttons, '>Create New OU</button>')
);
$as('host', ['host.view', 'host.edit']);
$buttons = '<i>before</i>';
$modal = FOGPage::renderAssocCreate('host-group', 'group', $buttons, 7);
$t->check(
    'renderAssocCreate() adds nothing for a user who may not create',
    '<i>before</i>' === $buttons && '' === $modal
);

$t->finish();
