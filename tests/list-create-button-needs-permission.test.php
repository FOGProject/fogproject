<?php
/**
 * A list draws a toolbar button, and the modal behind it, only for a user
 * whose post the server accepts: Add, Delete selected, Edit groups, Mass edit
 * and Queue Task.
 *
 * FOGPage::process() draws the toolbar of every list, core and plugin. The
 * expected answer comes from the server's own check,
 * Authorization::can(resolvePagePermission(node, sub, true)), and from the
 * list of permissions here.
 *
 * Usage: php tests/list-create-button-needs-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('list-create-button-needs-permission');
FogTestHarness::fakeDb();

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}

/** A page that can add, and one that cannot. */
class ListWithAddForm extends FOGPage
{
    public function addModal()
    {
        echo '<form id="create-form"></form>';
    }
}
class ListWithoutAddForm extends FOGPage
{
}
/** The host list's three extra controls. */
class ListWithHostActions extends ListWithAddForm
{
    public static function massEditActions()
    {
        return [
            'items' => [['id' => 'massEditSelected', 'text' => 'Edit']],
            'modal' => '<div id="massEditModal"></div>'
        ];
    }
    public function queueTaskActions()
    {
        return [
            'items' => [
                ['id' => 'quicktask-1', 'text' => 'Deploy', 'class' => 'quicktask'],
                ['id' => 'queueTask', 'text' => 'Queue Task']
            ],
            'modal' => '<div id="queueTaskModal"></div>'
        ];
    }
}
/** A list whose script posts "Delete selected" to its own sub. */
class ListWithOwnDelete extends FOGPage
{
    public function __construct()
    {
    }
}

$draw = static function ($class, $node, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'list';
    $page = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    return $page->process();
};
$has = static function ($html) {
    return [
        false !== strpos($html, 'id="createnew"'),
        false !== strpos($html, 'id="createnewModal"'),
        false !== strpos($html, 'id="create-form"')
    ];
};

$t = new FogChecks();
$all = [true, true, true];
$none = [false, false, false];
foreach (['image', 'snapin', 'printer', 'host', 'group', 'storagenode', 'ipxe'] as $node) {
    $right = Authorization::resolvePagePermission($node, 'add', true);
    $area = strstr($right, '.', true);
    foreach (
        [
            'view only' => [["$area.view"], $none],
            'view and edit' => [["$area.view", "$area.edit"], $none],
            'create on another page' => [["$area.view", 'module.create'], $none],
            // A new storage node takes full access as well.
            'create' => [["$area.view", $right], 'storagenode' === $node ? $none : $all],
            'full access' => [['*'], $all]
        ] as $label => list($perms, $want)
    ) {
        $html = $draw(ListWithAddForm::class, $node, $perms);
        $t->check("$node, $label", $want === $has($html));
        $t->check(
            "$node, $label: the button agrees with the server",
            $want[0] === (Authorization::can($right)
                && ('storagenode' !== $node || Authorization::can('*')))
        );
        $mayDelete = Authorization::can(
            Authorization::resolvePagePermission($node, 'deletemulti', true)
        );
        $t->check(
            "$node, $label: Delete selected agrees with the server",
            $mayDelete === (false !== strpos($html, 'id="deleteSelected"'))
        );
    }
    $delete = Authorization::resolvePagePermission($node, 'deletemulti', true);
    $area = strstr($delete, '.', true);
    $without = $draw(ListWithAddForm::class, $node, ["$area.view", "$area.edit"]);
    $t->check(
        "$node, view and edit: no Delete selected, no confirm modal",
        false === strpos($without, 'id="deleteSelected"')
        && false === strpos($without, 'id="deleteModal"')
    );
    $with = $draw(ListWithAddForm::class, $node, ["$area.view", $delete]);
    $t->check(
        "$node, delete: Delete selected and its modal",
        false !== strpos($with, 'id="deleteSelected"')
        && false !== strpos($with, 'id="deleteModal"')
    );
}

// The host list: [control => [the markup of it, the sub its post goes to]].
$actions = [
    'Edit groups' => [['id="addSelectedToGroup"', 'id="addToGroupModal"'], 'savegroup'],
    'Mass edit' => [['id="massEditSelected"', 'id="massEditModal"'], 'massedit'],
    'Queue Task' => [['id="queueTask"', 'id="queueTaskModal"', 'id="quicktask-1"'], 'deploymulti']
];
foreach (
    [
        ['host.view'],
        ['host.view', 'host.edit'],
        ['host.view', 'host.task'],
        ['host.view', 'group.edit'],
        ['*']
    ] as $perms
) {
    $html = $draw(ListWithHostActions::class, 'host', $perms);
    foreach ($actions as $label => list($marks, $sub)) {
        $may = Authorization::can(
            Authorization::resolvePagePermission('host', $sub, true)
        );
        foreach ($marks as $mark) {
            $t->check(
                implode(' ', $perms) . ": $label $mark agrees with the server",
                $may === (false !== strpos($html, $mark))
            );
        }
    }
}
$t->check(
    'the host list keeps Edit groups without the create right',
    false !== strpos($draw(ListWithAddForm::class, 'host', ['host.view', 'group.edit']), 'id="addSelectedToGroup"')
);

// One button for the edits and one for the tasks: the first action that the user
// may use is the button, the others are in its menu, and one alone has no menu.
$run = static function ($html) {
    preg_match_all(
        '/<(?:button|a)\b[^>]*\bid="(deleteSelected|massEditSelected|addSelectedToGroup|createnew|quicktask-1|queueTask)"[^>]*>/',
        $html,
        $m,
        PREG_SET_ORDER
    );
    $out = [];
    foreach ($m as $one) {
        $out[] = (false === strpos($one[0], 'dropdown-item') ? '' : 'menu:') . $one[1];
    }
    return implode(' ', $out);
};
foreach (
    [
        'deleteSelected massEditSelected menu:addSelectedToGroup createnew quicktask-1 menu:queueTask' => ['*'],
        'massEditSelected' => ['host.view', 'host.edit'],
        'addSelectedToGroup' => ['host.view', 'group.edit'],
        'quicktask-1 menu:queueTask' => ['host.view', 'host.task']
    ] as $want => $perms
) {
    $html = $draw(ListWithHostActions::class, 'host', $perms);
    $t->check(implode(' ', $perms) . ": the row is $want", $want === $run($html), $run($html));
    $t->check(
        implode(' ', $perms) . ': a menu only where there is a second action',
        substr_count($want, 'menu:') === substr_count($html, 'dropdown-toggle-split')
    );
}
$t->check(
    'the row says what to select for a button that is off',
    false !== strpos($html, '<div class="btn-actionbox" data-select-hint="Select one or more rows first">')
);

// The pages that post the delete elsewhere, each with the right its post takes.
foreach (
    [
        'ApiTokenManagement' => ['apitokens', 'apitoken.delete', 'apitoken.view'],
        'BootPinManagement' => ['bootpins', 'task.task', 'task.view'],
        'FosSecretManagement' => ['fossecret', 'fossecret.delete', 'fossecret.view'],
        'WebhookManagement' => ['webhooks', 'webhook.delete', 'webhook.view']
    ] as $class => list($node, $right, $view)
) {
    // Not $sub: at file scope that is the global process() reads.
    $deleteSub = (new \ReflectionClass('FOG\\Pages\\' . $class))->getDefaultProperties()['deleteSub'] ?? '';
    $t->check(
        "$class names the sub its delete posts to",
        $right === Authorization::resolvePagePermission($node, $deleteSub, true)
    );
    FogTestHarness::setStatic('Authorization', '_registry', null);
    foreach ([[$view], [$right]] as $perms) {
        FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
        $GLOBALS['node'] = $node;
        $GLOBALS['sub'] = 'list';
        $page = new ListWithOwnDelete();
        $page->deleteSub = $deleteSub;
        $t->check(
            "$class, {$perms[0]}: Delete selected",
            ([$right] === $perms) === (false !== strpos($page->process(), 'id="deleteSelected"'))
        );
    }
}
// A page with no delete sub: an item is deleted from its own page (#3844).
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$GLOBALS['node'] = 'image';
$GLOBALS['sub'] = 'list';
$page = new ListWithOwnDelete();
$page->deleteSub = '';
$html = $page->process();
$t->check(
    'a page with no delete sub: no Delete selected and no confirm modal, with full access',
    false === strpos($html, 'id="deleteSelected"') && false === strpos($html, 'id="deleteModal"')
);
// A plugin page that registers no permission: the server takes full access only.
$t->check('an unregistered page, view only', $none === $has($draw(ListWithAddForm::class, 'noplugin', ['host.view'])));
$t->check('an unregistered page, full access', $all === $has($draw(ListWithAddForm::class, 'noplugin', ['*'])));
// A page that is never checked draws the button for everybody.
$t->check('an exempt page', $all === $has($draw(ListWithAddForm::class, 'home', [])));
$t->check('a page without a create form', $none === $has($draw(ListWithoutAddForm::class, 'image', ['*'])));

$t->finish();
