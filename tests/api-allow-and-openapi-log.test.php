<?php
/**
 * Three loose ends of #2691.
 *
 * (1) A body that names a list of links the generic routes do not write
 *     (`permissions` on a role, `users` on a site) is refused, on create
 *     and on edit. The generic routes have no case for them in the
 *     association switch, so they answered 200 and wrote nothing. 400
 *     validation.invalid, or 422 under /api/v1/. A role body without those
 *     keys is not refused. The OpenAPI schemas mark the keys readOnly.
 * (2) OpenAPI::document() writes no autoloader "no longer aliased" line:
 *     className() is ucfirst() of the route name and reflects nothing.
 *
 * (The 405 Allow header cases are in api-class-policy-versioned.test.php.)
 *
 * Each role case runs the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php). DB-free: the child uses fakeDb().
 *
 * Usage: php tests/api-allow-and-openapi-log.test.php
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

require_once __DIR__ . '/lib/api-route-cgi.php';

use FOG\Router\OpenAPI;

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the role association cases did not run');
    $t->skip("no php-cgi binary");
}

$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};

$lists = [
    'role' => ['permissions', 'users', 'usergroups'],
    'user' => ['roles', 'usergroups'],
    'usergroup' => ['roles', 'users'],
    'site' => ['users', 'hosts', 'groups', 'usergroups', 'grantroles', 'grantusergroups'],
    'host' => ['softwares', 'bundles', 'powermanagementtasks'],
    'module' => ['hosts'],
    'powermanagement' => ['hosts'],
    'regprofile' => ['groups'],
    'software' => ['hosts'],
    'storagegroup' => ['images', 'snapins'],
];
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $v1 = '/fog/api/v1/' === $prefix;
    $expect = $v1 ? 422 : 400;
    foreach ($lists as $class => $keys) {
        foreach ($keys as $key) {
            $body = json_encode(['name' => 'r', $key => []]);
            // The fake database has a row 1 of the first three classes only.
            $calls = in_array($class, ['role', 'user', 'usergroup'], true)
                ? [['PUT', $class . '/1'], ['POST', $class]]
                : [['POST', $class]];
            foreach ($calls as $c) {
                $r = apiRouteRun(
                    __FILE__,
                    $c[0],
                    $prefix . $c[1],
                    $body,
                    true,
                    ['SNAP_ROLE_ROW' => '1']
                );
                $t->check(
                    "$c[0] $prefix$c[1] with $key is $expect and says why (got {$r['status']})",
                    $expect === $r['status']
                    && false !== strpos((string)$r['body'], "$key cannot be set here")
                );
                if ($v1) {
                    $t->check(
                        "$c[0] $prefix$c[1] with $key is validation.invalid",
                        'validation.invalid' === $code($r)
                    );
                }
            }
        }
    }
    // Control: no such key, so the refusal does not apply. The rows exist
    // (SNAP_ROLE_ROW), so the answer must not be a 404 either.
    foreach (['role', 'user', 'usergroup'] as $class) {
        $r = apiRouteRun(
            __FILE__,
            'PUT',
            $prefix . $class . '/1',
            json_encode(['name' => 'before']),
            true,
            ['SNAP_ROLE_ROW' => '1']
        );
        $t->check(
            "PUT $prefix$class/1 without the keys is not refused for them (got {$r['status']})",
            false === strpos((string)$r['body'], 'cannot be set here')
                && 404 !== $r['status']
        );
    }
}

// (2) The OpenAPI document and the autoloader. Booted after the children, in
// this process; the log goes to a file of its own.
FogTestHarness::boot('api-allow-and-openapi-log');
FogTestHarness::fakeDb();
$log = tempnam(sys_get_temp_dir(), 'oal');
$oldLog = ini_set('error_log', $log);
ini_set('log_errors', '1');
$doc = OpenAPI::document();
ini_set('error_log', (string)$oldLog);
$aliased = [];
foreach ((array)file($log) as $line) {
    if (false !== strpos($line, 'no longer aliased')) {
        $aliased[] = trim($line);
    }
}
unlink($log);
$t->check(
    'OpenAPI::document() logs no "no longer aliased" line ('
    . count($aliased) . ' logged' . ($aliased ? ': ' . $aliased[0] : '') . ')',
    [] === $aliased
);
foreach ($lists as $class => $keys) {
    $schema = OpenAPI::className($class);
    $props = $doc['components']['schemas'][$schema]['properties'] ?? [];
    foreach ($keys as $key) {
        $t->check(
            "the $schema schema marks $key readOnly",
            true === ($props[$key]['readOnly'] ?? null)
        );
    }
}

// The published schema names stay ucfirst() of the route name, for a core
// class and a plugin class alike: generated clients are built on them.
foreach ([
    'tasklog' => 'Tasklog',
    'usergroupmember' => 'Usergroupmember',
    'oidcusergrant' => 'Oidcusergrant',
    'ldapusergrant' => 'Ldapusergrant',
    'ou' => 'Ou',
] as $route => $published) {
    $got = OpenAPI::className($route);
    $t->check("className('$route') is the published $published (got $got)", $published === $got);
}

$t->finish();
