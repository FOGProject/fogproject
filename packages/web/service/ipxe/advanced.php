<?php
/**
 * This presents the advanced menu
 *
 * PHP version 7.4+
 *
 * @category Advanced
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\LoginRateLimit;
use FOG\Base\FOGCore;
use FOG\Boot\IpxeBootMenu;
use FOG\Boot\IpxeForm;

/**
 * This presents the advanced menu
 *
 * @category Advanced
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../../commons/base.inc.php';
header('Content-type: text/plain');
/**
 * Parses the statements to print the advanced menu
 *
 * @param array $Send the data to be parsed
 *
 * @return void
 */
$parseMe = function ($Send) {
    foreach ($Send as $ipxe => $val) {
        printf("%s\n", implode("\n", (array)$val));
    }
};
/**
 * Prompt for a credential and re-chain carrying it.
 *
 * iPXE holds no cookie, so there is no session in which a previous login
 * could be remembered. The credential and the decision to emit the menu
 * therefore have to happen in the SAME request -- which is why the old
 * 'loginsuccess' branch, which chained back here with no credential at
 * all, could never have gated anything.
 *
 * @return void
 */
$promptForLogin = function () use ($parseMe, &$menuPasses) {
    $parseMe(
        [
            'loginstuff' => array_merge(
                [
                    '#!ipxe',
                    'clear username',
                    'clear password',
                    'login',
                    'params',
                    'param username ${username}',
                    'param password ${password}',
                ],
                // The menu passwords ride along, or the next request is
                // refused by the gate below (#2254).
                $menuPasses,
                ['chain ${boot-url}/service/ipxe/advanced.php##params']
            )
        ]
    );
    exit;
};
/*
 * A password on fog.advanced or fog.advancedlogin, or on a submenu above
 * one, gates this file as well as the menu stub (#2254): a client can chain
 * here without ever drawing the item. Before any credential is read. An item
 * with no password on its path is unchanged.
 */
$menuGate = IpxeBootMenu::advancedPasswordGate();
if (count($menuGate['refusal']) > 0) {
    $parseMe(['menupassrefused' => $menuGate['refusal']]);
    exit;
}
$menuPasses = $menuGate['carry'];
$login = FOGCore::hasRequestParam('login');
// iPXE sends "+" unescaped and PHP would read it as a space (#2445).
$user = trim((string)IpxeForm::param('username', ''));
$pass = trim((string)IpxeForm::param('password', ''));
if ($login) {
    $promptForLogin();
}
/**
 * FOG_ADVANCED_MENU_LOGIN is what the admin sets to mean "the advanced
 * menu requires a login". It defaults to 0 (schema.php:1871), so the menu
 * is open unless it was deliberately turned on, and that default is
 * preserved here.
 *
 * It was, however, never enforced by the file that actually serves the
 * menu: the printf below sat outside every conditional, so FOG_PXE_ADVANCED
 * was emitted to any caller regardless of the setting or of any credential.
 * The login was decorative in three separate ways -- the setting was never
 * read here, attemptLogin() returns a User OBJECT on both paths so the old
 * `if ($tmp)` could never be false, and the success branch built $Send but
 * never passed it to $parseMe.
 */
if (FOGCore::getSetting('FOG_ADVANCED_MENU_LOGIN')) {
    if ('' === $user) {
        $promptForLogin();
    }
    // authenticateOnly, not attemptLogin: nothing here can carry a session
    // cookie, so establishing one would leave an authenticated session that
    // no request will ever present back. isValid() is the real test.
    // The lockout of the other boot sign-ins (#3633). A locked address gets
    // the answer of a wrong password, and no password is tested.
    $ip = LoginRateLimit::remoteIP();
    $signedIn = false;
    if (!LoginRateLimit::locked($ip)) {
        $signedIn = FOGCore::authenticateOnly($user, $pass)->isValid();
        if ($signedIn) {
            LoginRateLimit::clear($ip, $user);
        } else {
            LoginRateLimit::recordBad($ip, $user);
        }
    }
    if (!$signedIn) {
        $parseMe(
            [
                'loginfail' => array_merge(
                    [
                        '#!ipxe',
                        'clear username',
                        'clear password',
                        'echo Invalid login!',
                        'sleep 3',
                    ],
                    // With the menu passwords, when there are any (#2254).
                    count($menuPasses) > 0
                    ? array_merge(
                        ['params'],
                        $menuPasses,
                        ['chain -ar ${boot-url}/service/ipxe/advanced.php##params']
                    )
                    : ['chain -ar ${boot-url}/service/ipxe/advanced.php']
                )
            ]
        );
        exit;
    }
}
printf(
    "#!ipxe\n%s",
    FOGCore::getSetting('FOG_PXE_ADVANCED')
);
