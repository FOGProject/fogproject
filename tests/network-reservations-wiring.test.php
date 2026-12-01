<?php
/**
 * The DHCP reservations wiring that guards a security property: the permission
 * of the reads and of the writes, CSRF, no upsert, no REST route, the escaping
 * and the trust guard.
 *
 * #2267 phase 4b. tests/network-reservations-validator.test.php runs the
 * validator, and tests/network-reservations-apply.test.php runs the daemon's
 * write. What they cannot see is a gate that was never wired up, so each check
 * here is one of those, and each fails when the line it pins is taken out.
 *
 * Usage: php tests/network-reservations-wiring.test.php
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

use FOG\Auth\Authorization;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-reservations-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$pageSrc = $src('src/Pages/NetworkManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- Permissions, through the real resolvers ---------------------------
$t->check(
    'sub netreservations on a POST needs settings.edit',
    'settings.edit' === Authorization::resolvePagePermission('network', 'netreservations', true)
);
$t->check(
    'and on a GET settings.view',
    'settings.view' === Authorization::resolvePagePermission('network', 'netreservations', false)
);
$t->check(
    'Authorization.php does not name the sub, so no override was added',
    false === stripos($src('src/Auth/Authorization.php'), 'netreservations')
);

// ---- Not a REST class, and no upsert ---------------------------------------
$t->check(
    'networkreservation is not in Route::$validClasses',
    !in_array('networkreservation', array_map('strtolower', Route::$validClasses), true)
);
$mgrCode = (string)preg_replace(
    ['#/\*.*?\*/#s', '#//[^\n]*#'],
    '',
    $src('src/Managers/NetworkReservationManager.php')
);
$t->check(
    'the manager has no upsert: no ON DUPLICATE KEY, REPLACE or INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE/i', $mgrCode)
);

// ---- The save and the page -----------------------------------------------
$post = methodBody($pageSrc, 'netreservationsPost');
$t->check('the write checks authorization and CSRF first', 1 === preg_match('/^\s*self::checkAuthAndCSRF\(\);/', $post));
$t->check(
    'the write checks settings.edit itself, before it reads anything',
    strpos($post, "Authorization::can('settings.edit')") < strpos($post, 'filter_input(')
    && false !== strpos($post, 'HTTP_FORBIDDEN')
);
$t->check(
    'the write validates with NetworkReservations::validate() and stores only result[values]',
    false !== strpos($post, 'NetworkReservations::validate(')
    && false !== strpos($post, "\$values = \$result['values']")
    && false !== strpos($post, '$manager->add($values,')
    && false !== strpos($post, '$manager->edit($id, $values,')
);
$view = methodBody($pageSrc, '_reservationsView');
$t->check(
    'every value of a row goes through $e(): client, address, hostname, family, host name, message, state',
    false !== strpos($view, "\$e(\$r['client'])")
    && false !== strpos($view, "\$e(\$r['address'])")
    && false !== strpos($view, "\$e(\$r['hostname'])")
    && false !== strpos($view, "\$e(\$r['family'])")
    && false !== strpos($view, "\$e(\$r['hostName'])")
    && false !== strpos($view, "\$e(\$r['message'])")
    && false !== strpos($view, "\$e(\$this->_netStateLabel(\$r['state']))")
);
$t->check(
    'and no client, address, message or host name is used outside $e(); hostname once, in the empty test',
    0 === preg_match_all("/(?<!\\\$e\()\\\$r\['(client|address|message|hostName)'\]/", $view)
    && 1 === preg_match_all("/(?<!\\\$e\()\\\$r\['hostname'\]/", $view)
    && false !== strpos($view, "'' === \$r['hostname']")
);

// ---- The trust guard -------------------------------------------------------
$runner = $src('src/Service/NetworkServiceRunner.php');
$t->check(
    'the trust guard lists .fogreservations when it exists',
    false !== strpos(methodBody($runner, 'trustEntries'), "'/.fogreservations'")
    && false !== strpos(methodBody($runner, 'trustEntries'), '@lstat($real')
);
$t->check(
    'the shared write path runs the script only after the trust decision',
    strpos(methodBody($runner, 'guardedWrite'), 'self::trustDecision(')
    < strpos(methodBody($runner, 'guardedWrite'), 'self::runScript(')
);

$t->finish();
