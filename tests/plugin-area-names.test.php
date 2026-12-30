<?php
/**
 * A plugin area has the title of its menu entry (#4385).
 *
 * THE RISK. The permission boxes of a role and the scope grid of a token named
 * a plugin area by its node, such as "Windowskey", while the menu says
 * "Windows Keys".
 *
 * Both are drawn by their own methods. The plugin is a pair of listeners.
 *
 * Usage: php tests/plugin-area-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Role;
use FOG\Pages\RoleManagement;
use FOG\Util\TokenIssueForm;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('plugin-area-names');
FogTestHarness::fakeDb();
$t = new FogChecks();

$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register(
    'PERMISSION_REGISTRY_DATA',
    function ($args) {
        $args['registry']['windowskey'] = ['view', 'edit'];
        $args['registry']['nomenu'] = ['view'];
    }
);
$hooks->register(
    'MAIN_MENU_DATA',
    function ($args) {
        $args['hook_main']['windowskey'] = ['Windows <Keys>', 'fas fa-key'];
        // A core area keeps its own label.
        $args['hook_main']['host'] = ['Plugin Hosts', 'fas fa-desktop'];
    }
);
FogTestHarness::setStatic('Authorization', '_registry', null);

/**
 * The text of the first cell of each row.
 *
 * @param string $html the grid
 *
 * @return string[]
 */
function panAreas(string $html): array
{
    preg_match_all('#<tr><td>(.*?)</td>#', $html, $m);
    return $m[1];
}

$page = (new \ReflectionClass(RoleManagement::class))
    ->newInstanceWithoutConstructor();
$obj = new \ReflectionProperty(RoleManagement::class, 'obj');
if (PHP_VERSION_ID < 80100) {
    $obj->setAccessible(true);
}
$obj->setValue($page, (new Role())->set('id', 1)->set('permissions', []));
ob_start();
$page->rolePermission();
$role = (string)ob_get_clean();
$choices = TokenIssueForm::scopeChoices();
$scope = TokenIssueForm::scopeMatrix('scopes', 'scopes[]', $choices, $choices);

foreach (['role page' => $role, 'scope grid' => $scope] as $where => $html) {
    $areas = panAreas($html);
    $t->check(
        "$where: a plugin area has its menu title, escaped",
        in_array('Windows &lt;Keys&gt;', $areas, true)
        && !in_array('Windowskey', $areas, true)
    );
    $t->check(
        "$where: a plugin area with no menu entry keeps its node name",
        in_array('Nomenu', $areas, true)
    );
    $t->check(
        "$where: a core area keeps its own label",
        in_array('Hosts', $areas, true)
        && !in_array('Plugin Hosts', $areas, true)
    );
    $t->check(
        "$where: the value of a box keeps the node name",
        false !== strpos($html, 'value="windowskey.edit"')
    );
}

$t->finish();
