<?php
/**
 * Every suffixed handler gets the CSRF check, however the sub is spelled.
 *
 * THE BUGS THIS EXISTS FOR. FOGPageManager::render() ran checkAuthAndCSRF()
 * only where the dispatcher APPENDED the Ajax or Post suffix. Two requests
 * skipped it:
 *
 *   - sub=pendingAgentsAjax names the suffixed method itself. It passes
 *     method_exists() on the bare name, so no suffix is appended and no
 *     check ran;
 *   - sub=removeagentseatajax. method_exists() ignores case, so it reaches
 *     the handler, but a case-sensitive suffix test misses it. The role
 *     permission lowercases the sub, so that gate let it through.
 *
 * render() now asks _isSuffixedHandler() once, after both suffix blocks.
 * This test calls that helper, so it checks behavior: the names that must be
 * checked, and the names that must not. It cannot drive render() itself,
 * because render() needs a signed-in user and a failed CSRF check ends the
 * process. So one structural check pins that render() calls the helper before
 * the permission gate.
 *
 * Usage: php tests/dispatcher-csrf-on-suffixed-subs.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('dispatcher-csrf-on-suffixed-subs');

$t = new FogChecks();

$helper = new \ReflectionMethod(\FOG\Base\FOGPageManager::class, '_isSuffixedHandler');
$helper->setAccessible(true);
$suffixed = function ($name) use ($helper) {
    return $helper->invoke(null, $name);
};

foreach (['pendingAgentsAjax', 'pendingagentsajax', 'REMOVEAGENTSEATAJAX', 'editPost', 'EDITPOST', 'removeAgentSeatAjax', 'REMOVEINSTALLEDSOFTWAREPOST'] as $name) {
    $t->check("$name is CSRF-checked", true === $suffixed($name));
}
$postOnly = new \ReflectionMethod(\FOG\Base\FOGPageManager::class, '_isPostHandler');
$postOnly->setAccessible(true);
$t->check('installed software mutation is POST-only', true === $postOnly->invoke(null, 'removeInstalledSoftwarePost'));
$action = new \ReflectionMethod(\FOG\Auth\Authorization::class, '_subToAction');
$action->setAccessible(true);
$t->check(
    'installed software mutation uses the existing host edit permission',
    'edit' === $action->invoke(null, 'removeinstalledsoftware', true)
);
foreach (['edit', 'index', 'list', 'membership'] as $name) {
    $t->check("$name is not a suffixed handler", false === $suffixed($name));
}

// delete and deletemulti have no suffix, but they destroy objects, so they
// are checked too. Bulk delete ran with no CSRF check on every page.
$destr = new \ReflectionMethod(\FOG\Base\FOGPageManager::class, '_isDestructiveHandler');
$destr->setAccessible(true);
foreach (['delete', 'deletemulti', 'DELETEMULTI', 'DeleteMulti'] as $name) {
    $t->check("$name is CSRF-checked as destructive", true === $destr->invoke(null, $name));
}
foreach (['edit', 'index', 'deleteHosts', 'membership'] as $name) {
    $t->check("$name is not a destructive handler", false === $destr->invoke(null, $name));
}

$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/FOGPageManager.php');
$start = strpos($src, 'public function render()');
$call = strpos($src, 'self::_isSuffixedHandler($method)', (int)$start);
$gate = strpos($src, 'Authorization::requirePagePermission(', (int)$start);
$t->check(
    'render() calls the helper before the permission gate',
    false !== $start && false !== $call && false !== $gate && $call < $gate
);
// Two uses before the permission gate: the POST-only refusal, then the
// CSRF condition. A GET skips the CSRF check by design, so both are needed.
$body = substr($src, (int)$start, max(0, (int)$gate - (int)$start));
$t->check(
    'render() uses the destructive helper twice before the permission gate',
    false !== $gate
        && 2 === preg_match_all('/^\s*(&&|\|\|)\s*self::_isDestructiveHandler\(\$method\)/m', $body)
);
$t->check(
    'render() refuses a non-POST destructive request',
    1 === preg_match('/_isDestructiveHandler\(\$method\)\s*&&\s*\'POST\' !== strtoupper/', $body)
);

$t->finish();
