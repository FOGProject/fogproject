<?php
/**
 * A list draws its Add button and the create form only for a user whose post
 * of that form the server accepts.
 *
 * FOGPage::process() draws the toolbar of every list, core and plugin. The
 * expected answer comes from the server's own check,
 * Authorization::can(resolvePagePermission(node, 'add', true)), and from the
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
            'create' => [["$area.view", $right], $all],
            'full access' => [['*'], $all]
        ] as $label => list($perms, $want)
    ) {
        $html = $draw(ListWithAddForm::class, $node, $perms);
        $t->check("$node, $label", $want === $has($html));
        $t->check(
            "$node, $label: the button agrees with the server",
            $want[0] === Authorization::can($right)
        );
        $t->check("$node, $label: the rest of the toolbar stays", false !== strpos($html, 'id="deleteSelected"'));
    }
}
$t->check(
    'the host list keeps Edit groups without the create right',
    false !== strpos($draw(ListWithAddForm::class, 'host', ['host.view', 'host.edit']), 'id="addSelectedToGroup"')
);
// A plugin page that registers no permission: the server takes full access only.
$t->check('an unregistered page, view only', $none === $has($draw(ListWithAddForm::class, 'noplugin', ['host.view'])));
$t->check('an unregistered page, full access', $all === $has($draw(ListWithAddForm::class, 'noplugin', ['*'])));
// A page that is never checked draws the button for everybody.
$t->check('an exempt page', $all === $has($draw(ListWithAddForm::class, 'home', [])));
$t->check('a page without a create form', $none === $has($draw(ListWithoutAddForm::class, 'image', ['*'])));

$t->finish();
