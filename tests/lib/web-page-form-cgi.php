<?php
/**
 * Run authenticated management-page forms through real CGI request parsing
 * and FOGPageManager. A test supplies a user and connects its scratch DB in
 * the child before dispatch. The test owns the fixture and its lifetime.
 */

use FOG\Auth\CSRF;
use FOG\Base\FOGPageManager;
use FOG\Items\User;

require_once __DIR__ . '/problem-cgi.php';
require_once __DIR__ . '/fog-test-harness.php';

/**
 * @param array $route Management URL parameters
 * @param array $fields Form fields, including any repeated values
 * @param array $fixture Environment for the child fixture
 * @return array HTTP status, headers, body and diagnostics
 */
function webPageFormPost(string $script, array $route, array $fields, array $fixture): array
{
    $query = http_build_query($route);
    return problemCgi($script, '', [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/fog/management/index.php?' . $query,
        'QUERY_STRING' => $query,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ] + $fixture, http_build_query($fields + ['_csrf' => 'page-form-fixture']));
}

/**
 * @param string[] $permissions Permissions of the fixture's signed-in user
 */
function webPageFormDispatch(User $user, array $permissions): void
{
    foreach (['node', 'sub', 'id', 'type'] as $name) {
        $GLOBALS[$name] = filter_input(INPUT_GET, $name);
    }
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    FogTestHarness::setStatic('Authorization', '_permCache', [(int)$user->get('id') => $permissions]);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $_SESSION[CSRF::SESSION_KEY] = 'page-form-fixture';
    FogTestHarness::markVerdict();
    (new FOGPageManager())->render();
    FogTestHarness::verdict(0);
}
