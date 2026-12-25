<?php
/**
 * The chains of a boot menu that carry a login go to the main server when a
 * storage node renders it (#2988, ADR 0062).
 *
 * A storage node writes nothing to the database and cannot check an account.
 * Every menu item, form or chain that posts a login (the hidden menu, the
 * product key, the session join, the pin join and deploy, and a menu item
 * whose script holds `login`) must chain to ${boot-url}, the main server, on a
 * node, so the account is checked there and the tasking or key change is made
 * there. A plain menu fetch stays on the node. A menu that the main server
 * renders is unchanged. The test runs the REAL IpxeBootMenu methods with
 * NodeWrites::useForTest() set once as a node and once as the main server.
 *
 * Usage: php tests/ipxe-login-chains-go-to-main-on-node.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\IpxeBootMenu;
use FOG\Service\NodeWrites;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ipxe-login-chains-go-to-main-on-node');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

const NODE_URL = 'http://node.test/fog/service';
const MAIN = 'chain -ar ${boot-url}/service/ipxe/boot.php##params';
const LOCAL = 'chain -ar ' . NODE_URL . '/ipxe/boot.php##params';

/**
 * A menu with the web host of a node, and nothing else set up.
 *
 * @return IpxeBootMenu
 */
function newNodeMenu()
{
    $m = (new \ReflectionClass(IpxeBootMenu::class))->newInstanceWithoutConstructor();
    $p = new \ReflectionProperty(IpxeBootMenu::class, '_booturl');
    $p->setAccessible(true);
    $p->setValue($m, NODE_URL);
    return $m;
}

/**
 * What a private or public menu method prints.
 *
 * @param string $method the method
 * @param array  $args   its arguments
 *
 * @return string
 */
function renderMenuMethod($method, array $args = [])
{
    $m = newNodeMenu();
    $r = new \ReflectionMethod(IpxeBootMenu::class, $method);
    $r->setAccessible(true);
    ob_start();
    $ret = $r->invokeArgs($m, $args);
    $out = (string)ob_get_clean();
    return $out . (is_array($ret) ? implode("\n", array_map('strval', $ret)) : '');
}

/**
 * A menu item row whose script holds the lines of $params.
 *
 * @param string $params the script
 *
 * @return object
 */
function item($params)
{
    return (object)[
        'id' => 99,
        'name' => 'fog.custom',
        'description' => 'x',
        'params' => $params,
        'winpeID' => 0,
        'submenu' => 0,
    ];
}

$loginItem = "login\nparams\nparam mac0 \${net0/mac}\nparam username \${username}\nparam password \${password}\n"
    . "param qihost 1\nisset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$plainItem = "params\nparam mac0 \${net0/mac}\nparam sysuuid \${uuid}\nisset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";

// ---- a storage node ---------------------------------------------------------
NodeWrites::useForTest(null, true);

$key = renderMenuMethod('keyreg');
$t->check('node: the product key form chains to the main server', false !== strpos($key, MAIN) && false === strpos($key, NODE_URL));
$sess = renderMenuMethod('_sessChain', [['echo join'], ['param sessionName x']]);
$t->check('node: the session join carries the login to the main server', false !== strpos($sess, MAIN) && false === strpos($sess, NODE_URL));

// The hidden menu: the login, then the chain.
$hid = new \ReflectionProperty(IpxeBootMenu::class, '_hiddenmenu');
$hid->setAccessible(true);
$tm = new \ReflectionProperty(IpxeBootMenu::class, '_timeout');
$tm->setAccessible(true);
$ks = new \ReflectionProperty(IpxeBootMenu::class, '_KS');
$ks->setAccessible(true);
$bx = new \ReflectionProperty(IpxeBootMenu::class, '_bootexittype');
$bx->setAccessible(true);
$menu = newNodeMenu();
$hid->setValue($menu, true);
$tm->setValue($menu, 3);
$ks->setValue($menu, new \FOG\Items\KeySequence(0));
$bx->setValue($menu, 'exit 0');
$cb = new \ReflectionMethod(IpxeBootMenu::class, '_chainBoot');
$cb->setAccessible(true);
ob_start();
$cb->invoke($menu, false, false);
$hidden = (string)ob_get_clean();
$t->check('node: the hidden menu login chains to the main server', false !== strpos($hidden, MAIN) && false === strpos($hidden, NODE_URL));
$hid->setValue($menu, false);
ob_start();
$cb->invoke($menu, false, false);
$shown = (string)ob_get_clean();
$t->check('node: a plain menu fetch (no login) stays on the node', false !== strpos($shown, LOCAL) && false === strpos($shown, '${boot-url}/service/ipxe/boot.php##params'));

// The menu items.
$sc = new \ReflectionMethod(IpxeBootMenu::class, '_menuScript');
$sc->setAccessible(true);
$cr = new \ReflectionProperty(IpxeBootMenu::class, '_carry');
$cr->setAccessible(true);
$m = newNodeMenu();
$cr->setValue($m, []);
$lg = implode("\n", $sc->invoke($m, item($loginItem), '', [':fog.custom']));
$t->check('node: an item with a login goes to :bootlogin, both ways out of its script', false !== strpos($lg, 'goto bootlogin') && false === strpos($lg, 'goto bootme'));
$pinItem = "echo -n Please enter the session PIN > \nread bootpin\nparams\nparam bootpin \${bootpin}\n"
    . "isset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$pn = implode("\n", $sc->invoke($m, item($pinItem), '', [':fog.pin']));
$t->check('node: a boot PIN item goes to :bootlogin', false !== strpos($pn, 'goto bootlogin') && false === strpos($pn, 'goto bootme'));
// A login written inline, and an item that passes the account itself.
$inline = "login || goto MENU\nparams\nparam mac0 \${net0/mac}\nisset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$il = implode("\n", $sc->invoke($m, item($inline), '', [':fog.custom']));
$t->check('node: an inline `login ||` item goes to :bootlogin', false !== strpos($il, 'goto bootlogin') && false === strpos($il, 'goto bootme'));
$acct = "read username\nread password\nparams\nparam username \${username}\nparam password \${password}\n"
    . "isset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$ac = implode("\n", $sc->invoke($m, item($acct), '', [':fog.custom']));
$t->check('node: an item that passes the account itself goes to :bootlogin', false !== strpos($ac, 'goto bootlogin') && false === strpos($ac, 'goto bootme'));
$pl = implode("\n", $sc->invoke($m, item($plainItem), '', [':fog.custom']));
$t->check('node: an item without a login still goes to :bootme', false !== strpos($pl, 'goto bootme') && false === strpos($pl, 'bootlogin'));
$mb = new \ReflectionMethod(IpxeBootMenu::class, '_menuBootme');
$mb->setAccessible(true);
$tail = implode("\n", $mb->invoke(newNodeMenu()));
$t->check('node: :bootlogin chains to the main server and :bootme stays on the node', false !== strpos($tail, ":bootlogin\n" . MAIN . ' ||')
    && false !== strpos($tail, ":bootme\n" . LOCAL . ' ||'));

// A menu password is posted to the main server: the node cannot verify it.
const MAIN_ADV = 'chain -ar ${boot-url}/service/ipxe/advanced.php';
const LOCAL_ADV = 'chain -ar ' . NODE_URL . '/ipxe/advanced.php';
$cp = new \ReflectionMethod(IpxeBootMenu::class, '_chainParams');
$cp->setAccessible(true);
$carried = newNodeMenu();
$cr->setValue($carried, [5]);
$out = implode("\n", $cp->invoke($carried));
$t->check('node: _chainParams with a carried password chains to the main server', false !== strpos($out, MAIN) && false === strpos($out, NODE_URL) && false !== strpos($out, "param menupass5 \${mp5}"));
$t->check('node: that chain also holds :bootlogin for an item script', false !== strpos($out, ":bootme\n:bootlogin\n" . MAIN));
$out = implode("\n", $cp->invoke(newNodeMenu()));
$t->check('node: _chainParams without a password stays on the node', false !== strpos($out, LOCAL) && false === strpos($out, 'bootlogin'));
$out = implode("\n", $cp->invoke(newNodeMenu(), ['param menupass7 ${mp7}', 'param menuitem 3']));
$t->check('node: a password line in the params chains to the main server', false !== strpos($out, MAIN));
$out = implode("\n", $cp->invoke(newNodeMenu(), ['param menupass7 ${mp7}'], false));
$t->check('node: a block with a password and no tail jumps to :bootlogin', false !== strpos($out, 'goto bootlogin') && false === strpos($out, 'goto bootme'));
$out = implode("\n", $cp->invoke(newNodeMenu(), ['param menuAccess 1'], false));
$t->check('node: a block without a password and no tail jumps to :bootme', false !== strpos($out, 'goto bootme') && false === strpos($out, 'bootlogin'));
$passItem = "params\nparam mac0 \${net0/mac}\nparam menupass5 \${mp5}\nisset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$ps = implode("\n", $sc->invoke(newNodeMenu(), item($passItem), '', [':fog.custom']));
$t->check('node: an item script that posts a menu password goes to :bootlogin', false !== strpos($ps, 'goto bootlogin') && false === strpos($ps, 'goto bootme'));
$cr->setValue($m, [5]);
$ps = implode("\n", $sc->invoke($m, item($plainItem), '', [':fog.custom']));
$t->check('node: an item run with a carried password goes to :bootlogin', false !== strpos($ps, 'goto bootlogin') && false === strpos($ps, 'goto bootme'));
$cr->setValue($m, []);

// The platform and SMBIOS fields of an item script (#3553). The script jumps
// away at the first absent NIC, so each field must be sent before that line.
$fields = ['platform', 'buildarch', 'sysuuid', 'sysserial', 'mbserial', 'caseasset'];
for ($i = 0; $i < \FOG\Base\SmbiosIdentity::MEMORY_INSTANCES; $i++) {
    $fields[] = "memserial$i";
}
/**
 * The fields that a script does not send exactly once before its first jump.
 *
 * @param string   $script the emitted script
 * @param string[] $fields the field names
 *
 * @return string[]
 */
function badFields($script, array $fields)
{
    $jump = strpos($script, '|| goto ');
    $head = false === $jump ? '' : substr($script, 0, $jump);
    return array_values(array_filter($fields, function ($f) use ($script, $head) {
        $re = '/^param ' . $f . '( |$)/m';
        return 1 !== preg_match_all($re, $head) || 1 !== preg_match_all($re, $script);
    }));
}
$bad = badFields($lg, $fields);
$t->check('node: a login item sends each platform and SMBIOS field once, before the first jump; not so: ' . implode(' ', $bad), [] === $bad);
$t->check('node: a login item ends with goto bootlogin', 'goto bootlogin' === substr($lg, -14));
$bad = badFields($ps, $fields);
$t->check('node: an item with a carried password and its own sysuuid line sends each field once; not so: ' . implode(' ', $bad), [] === $bad);
$t->check('node: the carried password is still sent, before the first jump', 1 === substr_count($ps, 'param menupass5 ${mp5}')
    && strpos($ps, 'param menupass5 ${mp5}') < strpos($ps, '|| goto '));
$ownItem = "params\nparam mac0 \${net0/mac}\nparam platform custom\n# param buildarch is left to FOG\n"
    . "isset \${net1/mac} && param mac1 \${net1/mac} || goto bootme";
$own = implode("\n", $sc->invoke($m, item($ownItem), '', [':fog.custom']));
$bad = badFields($own, $fields);
$t->check('a custom item keeps its own platform line and gets the other fields; not so: ' . implode(' ', $bad), [] === $bad
    && false !== strpos($own, "\nparam platform custom\n") && false === strpos($own, 'param platform ${platform}'));
$late = implode("\n", $sc->invoke($m, item("params\nisset \${net1/mac} && param mac1 \${net1/mac} || goto bootme\nparam sysuuid own"), '', [':fog.custom']));
$t->check('a field that a custom item sends only after a jump is also sent before it, and the own line stays last',
    strpos($late, 'param sysuuid ${uuid}') < strpos($late, '|| goto ') && false !== strpos($late, 'param sysuuid ${uuid}')
    && strpos($late, 'param sysuuid own') > strpos($late, '|| goto '));
$t->check('an item without a login ends with goto bootme', 'goto bootme' === substr($own, -11));
$two = implode("\n", $sc->invoke($m, item("params\nparam platform custom\nparams\nparam a 1"), '', [':fog.custom']));
$lists = explode("\nparams\n", $two);
$t->check('a second params line starts a new list, with its own fields', 3 === count($lists)
    && false === strpos($lists[1], '${platform}') && false !== strpos($lists[2], 'param platform ${platform}'));
$none = implode("\n", $sc->invoke($m, item('echo hello'), '', [':fog.custom']));
$t->check('an item with no params line is unchanged: the SMBIOS lines at the end, no platform', 0 === strpos($none, ":fog.custom\necho hello\nparam sysuuid \${uuid}\n")
    && false === strpos($none, 'param platform') && "}\ngoto bootme" === substr($none, -13));

$al = renderMenuMethod('advLogin');
$t->check('node: advLogin without a password stays on the node', false !== strpos($al, LOCAL_ADV) && false === strpos($al, MAIN_ADV));
$adv = new \ReflectionMethod(IpxeBootMenu::class, 'advLogin');
$ob = function ($menu) use ($adv) {
    ob_start();
    $adv->invoke($menu);
    return (string)ob_get_clean();
};
$al = $ob($carried);
$t->check('node: advLogin with a password chains advanced.php to the main server', false !== strpos($al, MAIN_ADV . '##params') && false === strpos($al, LOCAL_ADV));
$mo = $sc; // _menuScript holds the numbered cases
$row11 = (object)[
    'id' => 11, 'name' => 'fog.advanced', 'description' => 'x', 'params' => '',
    'args' => '', 'winpeID' => 0, 'submenu' => 0,
];
ob_start();
$ret = $mo->invoke($carried, $row11, '', []);
ob_end_clean();
$c11 = implode("\n", (array)$ret);
$t->check('node: menu item 11 with a password chains advanced.php to the main server', false !== strpos($c11, MAIN_ADV . '##params') && false === strpos($c11, LOCAL_ADV));
ob_start();
$ret = $mo->invoke(newNodeMenu(), $row11, '', []);
ob_end_clean();
$c11 = implode("\n", (array)$ret);
$t->check('node: menu item 11 without a password stays on the node', false !== strpos($c11, LOCAL_ADV));
// The archive generation form is also checked with the real menu in boot-pin-menu.test.php.
$t->check('the join, deploy and archive confirmation forms carry the boot PIN', 3 === substr_count((string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php'), "'param bootpin \${bootpin}',"));

// ---- the main server --------------------------------------------------------
NodeWrites::useForTest(null, false);

$out = implode("\n", $cp->invoke($carried));
$t->check('main: _chainParams with a carried password stays local', false !== strpos($out, LOCAL) && false === strpos($out, 'bootlogin') && false === strpos($out, '${boot-url}'));
$al = $ob($carried);
$t->check('main: advLogin with a password stays local', false !== strpos($al, LOCAL_ADV . '##params') && false === strpos($al, MAIN_ADV));
ob_start();
$ret = $mo->invoke($carried, $row11, '', []);
ob_end_clean();
$t->check('main: menu item 11 with a password stays local', false !== strpos(implode("\n", (array)$ret), LOCAL_ADV . '##params'));

$key = renderMenuMethod('keyreg');
$t->check('main: the product key form is unchanged', false !== strpos($key, LOCAL) && false === strpos($key, '${boot-url}/service/ipxe/boot.php'));
$sess = renderMenuMethod('_sessChain', [['echo join'], ['param sessionName x']]);
$t->check('main: the session join is unchanged', false !== strpos($sess, LOCAL) && false === strpos($sess, '${boot-url}/service/ipxe/boot.php'));
$hid->setValue($menu, true);
ob_start();
$cb->invoke($menu, false, false);
$hidden = (string)ob_get_clean();
$t->check('main: the hidden menu is unchanged', false !== strpos($hidden, LOCAL) && false === strpos($hidden, '${boot-url}/service/ipxe/boot.php'));
$lg = implode("\n", $sc->invoke(newNodeMenu(), item($loginItem), '', [':fog.custom']));
$t->check('main: an item with a login still goes to :bootme', false !== strpos($lg, 'goto bootme') && false === strpos($lg, 'bootlogin'));
$tail = implode("\n", $mb->invoke(newNodeMenu()));
$t->check('main: no :bootlogin label is emitted', false === strpos($tail, 'bootlogin') && false !== strpos($tail, LOCAL));
// A plugin hook (Location) moved the web server to a node: the second hop
// of a login flow rendered by the main server must not land on that node.
$moved = newNodeMenu();
$mv = new \ReflectionProperty(IpxeBootMenu::class, '_hookMovedWeb');
$mv->setAccessible(true);
$mv->setValue($moved, true);
$bc = new \ReflectionMethod(IpxeBootMenu::class, '_bootChain');
$bc->setAccessible(true);
$t->check('main, hook moved the web server: a login chain goes to ${boot-url}', MAIN === $bc->invoke($moved, true));
$t->check('main, hook moved the web server: a plain chain stays where the hook put it', false !== strpos($bc->invoke($moved, false), NODE_URL));
$t->check('main, no hook: a login chain is unchanged', LOCAL === $bc->invoke(newNodeMenu(), true));
// The login menu items and :bootlogin follow the same flag.
$cr->setValue($moved, []);
$lg = implode("\n", $sc->invoke($moved, item($loginItem), '', [':fog.custom']));
$t->check('main, hook moved the web server: a login item goes to :bootlogin', false !== strpos($lg, 'goto bootlogin') && false === strpos($lg, 'goto bootme'));
$tail = implode("\n", $mb->invoke($moved));
$t->check('main, hook moved the web server: :bootlogin chains to ${boot-url}', false !== strpos($tail, ":bootlogin\n" . MAIN . ' ||'));
// A no-tail block with a carried password jumps to :bootlogin, so the shared
// chain below several of them must hold that label too.
$bl = new \ReflectionMethod(IpxeBootMenu::class, '_bootmeLabels');
$bl->setAccessible(true);
$t->check('main, hook moved the web server: no carried password, one label', [':bootme'] === $bl->invoke($moved));
$cr->setValue($moved, [5]);
$block = implode("\n", $cp->invoke($moved, ['param imageID ${imageID}'], false));
$t->check(
    'main, hook moved the web server: the label a carried block jumps to is above the shared chain',
    false !== strpos($block, 'goto bootlogin') && [':bootme', ':bootlogin'] === $bl->invoke($moved)
);
$cr->setValue($moved, []);

// ---- the other chains, by source: each carries the main flag ----------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php');
$t->check('those three hold every label their blocks jump to', 3 === substr_count($src, '...$this->_bootmeLabels(),'));
$t->check('the pin join, the pin deploy, the image list and the model image list chain through _bootChain(true)', 4 === substr_count($src, '$this->_bootChain(true),'));

// An empty log path is a no-op: PHP 8 throws ValueError from fopen('').
$wl = new \ReflectionMethod(\FOG\Service\FOGService::class, 'wlog');
$wl->setAccessible(true);
$threw = false;
try {
    $wl->invoke(null, 'x', '');
} catch (\Throwable $e) {
    $threw = true;
}
$t->check('wlog with an empty path does nothing and does not throw', !$threw);

NodeWrites::useForTest(null, null);
$t->finish();
