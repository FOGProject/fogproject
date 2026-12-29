<?php
/**
 * The side menu as the page shell draws it, for side-menu-levels.test.php and
 * side-menu-levels-js.test.sh.
 *
 * The <nav> comes out of management/other/index.php itself, and its entries
 * from FOGPage::buildMainMenuItems(), with a fake database and a fake user.
 *
 * As a script: php side-menu-page.php '{"node": "host", "closed": "imaging"}'
 * prints that <nav>. The keys are the parameters of smpNav().
 */

require_once __DIR__ . '/fog-test-harness.php';

FogTestHarness::boot('side-menu-page');
$smpDb = FogTestHarness::fakeDb();
$smpUser = (new \FOG\Items\User())->set('id', 3)->set('name', 'menu');
foreach (['FOGBase', 'Authorization'] as $smpClass) {
    FogTestHarness::setStatic($smpClass, 'FOGUser', $smpUser);
}
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['FOG_PLUGINSYS_ENABLED' => ['value' => '1', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

/**
 * What the hooks and the database answer.
 */
class SideMenuRig
{
    /** @var string|null the stored menu.closed, null for a read that throws */
    public static $closed = '';
    /** @var bool whether the LDAP plugin is active */
    public static $plugin = true;
    /** @var array node => the entry that a hook removes */
    public static $removed = [];
    /** @var array the parameters of the last read of the preference */
    public static $read = [];
}

$smpDb->responder = static function ($sql, $params) {
    if (false === strpos($sql, 'FROM `userPrefs`')) {
        return null;
    }
    SideMenuRig::$read = $params;
    if (null === SideMenuRig::$closed) {
        throw new \RuntimeException('no database');
    }
    return ['upValue' => SideMenuRig::$closed];
};
$smpHooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$smpHooks->register('MAIN_MENU_DATA', static function ($arguments) {
    if (SideMenuRig::$plugin) {
        $arguments['hook_main']['ldap'] = ['LDAP Management', 'fas fa-key'];
    }
});
$smpHooks->register('SUB_MENULINK_DATA', static function ($arguments) {
    unset($arguments['menu'][SideMenuRig::$removed[$arguments['node']] ?? '']);
});

/**
 * The page shell, as far as its <nav> reads it.
 */
class SideMenuShell extends \FOG\Base\FOGBase
{
    /** @var mixed */
    protected $menu = '';
    /** @var mixed */
    protected $menuHook = '';
    /** @var mixed */
    protected $menuResources = '';

    public function __construct()
    {
    }
    /**
     * Draws the <nav> of the shell.
     *
     * @return string
     */
    public function nav(): string
    {
        \FOG\Base\FOGPage::buildMainMenuItems(
            $this->menu,
            $this->menuHook,
            $this->menuResources
        );
        $shell = (string)file_get_contents(
            dirname(__DIR__, 2) . '/packages/web/management/other/index.php'
        );
        if (1 !== preg_match('#<nav class="mt-2".*?</nav>#s', $shell, $nav)) {
            return '';
        }
        ob_start();
        eval('use FOG\Base\FOGPage; ?>' . $nav[0]);
        return (string)ob_get_clean();
    }
}

/**
 * The <nav> of the side menu.
 *
 * @param array $page node, sub (the page on the screen), perms, closed (the
 *                    stored value), plugin and removed; see SideMenuRig
 *
 * @return string
 */
function smpNav(array $page = []): string
{
    $page += [
        'node' => 'home', 'sub' => '', 'perms' => ['*'], 'closed' => '',
        'plugin' => true, 'removed' => [],
    ];
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $page['perms']]);
    SideMenuRig::$closed = $page['closed'];
    SideMenuRig::$plugin = $page['plugin'];
    SideMenuRig::$removed = $page['removed'];
    $GLOBALS['node'] = $page['node'];
    $GLOBALS['sub'] = $page['sub'];
    return (new SideMenuShell())->nav();
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    echo smpNav((array)json_decode((string)($argv[1] ?? '{}'), true));
    FogTestHarness::markVerdict();
}
