<?php
/**
 * A plugin's API_CLASS_POLICY holds under /api/v1/ as it does unversioned.
 *
 * WHY: the policy gate and the 405 refusal read the request path. The
 * refusal's Allow header is built from Route::_requestPath(), which must read
 * the logical path (the webroot plus what follows api/v1), not the raw
 * REQUEST_URI. With the raw URI, /fog/api/v1/plugrdo/5 is not a route and
 * Allow comes out empty.
 *
 * Each case runs the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php). The child declares the policy of three
 * plugin classes and gives the user an admin ('*') or a plain permission set.
 *
 * WHAT IS PINNED:
 *
 *  - A non-admin GET list and GET class on an admin-only class answers 403
 *    under /fog/ and under /fog/api/v1/ (problem+json, auth.forbidden).
 *  - An admin POST or PUT on a read-delete-only class answers 405 under both
 *    prefixes, with the same Allow header (problem+json,
 *    request.method_not_allowed under v1).
 *  - A non-admin POST on an admin-only, read-delete-only class is 403, not 405.
 *
 * DB-free: the child uses FogTestHarness::fakeDb().
 *
 * Usage: php tests/api-class-policy-versioned.test.php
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

use FOG\Base\Hook;
use FOG\Router\Route;

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The same request rig as apiRouteChild(), plus the policy and a chosen
    // permission set.
    FogTestHarness::boot('api-class-policy-versioned');

    /**
     * A plugin's hook: an admin-only class, a ledger and a read-delete-only
     * class.
     */
    class VersionedPolicyHook extends Hook
    {
        public $name = 'VersionedPolicyHook';
        public $description = 'test double';
        public $active = true;

        /**
         * Declares the policies.
         *
         * @param mixed $arguments the policy map
         *
         * @return void
         */
        public function declarePolicy($arguments)
        {
            $arguments['policies']['plugadmin'] = ['adminOnly' => true];
            $arguments['policies']['plugledger'] = [
                'adminOnly' => true,
                'readDeleteOnly' => true
            ];
            $arguments['policies']['plugrdo'] = ['readDeleteOnly' => true];
        }
    }

    define('FOG_VERSION', '1.6.0-snapshot');
    define('FOG_CHANNEL', 'snapshot');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    $webroot = '/fog/';
    $userVars = \FOG\Base\FOGCore::getClass('User', '', true);
    $userRow = [];
    foreach ($userVars['databaseFields'] as $column) {
        $userRow[$column] = '';
    }
    $userRow['uId'] = 1;
    $userRow['uName'] = 'snapshot';
    $userRow['uAllowAPI'] = 1;
    $userRow['uAPIToken'] = 'sha256:' . hash('sha256', 'usertoken');
    $db->responder = function ($sql, $params) use ($userRow, $webroot) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => '1'],
                ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'sha256:' . hash('sha256', 'servertoken')],
                ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => $webroot],
            ];
        }
        if (false !== strpos($sql, '`users`') && false !== strpos($sql, 'uAPIToken')) {
            return $userRow;
        }

        return null;
    };
    foreach (
        [
            '_initialized' => true,
            'requesturi' => (string)($_SERVER['REQUEST_URI'] ?? '/'),
            'reqmethod' => (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'post' => 'POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'ajax' => false,
            'httpproto' => 'https',
            'httphost' => '192.168.1.100',
            'remoteaddr' => '192.168.102.20',
            'scriptname' => $webroot . 'api/index.php',
            'querystring' => (string)($_SERVER['QUERY_STRING'] ?? ''),
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    $perms = 'admin' === getenv('SNAP_PERMS')
        ? ['*']
        : ['host.view', 'host.create', 'host.edit', 'host.delete', 'settings.view'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    $hooks = new \FOG\Base\HookManager();
    FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
    FogTestHarness::setStatic('Route', '_classPolicies', null);
    FogTestHarness::setStatic('Route', '_classPoliciesListeners', null);
    $hooks->register('API_CLASS_POLICY', [new VersionedPolicyHook(), 'declarePolicy']);
    FogTestHarness::setStatic(
        'Route',
        'validClasses',
        array_merge((array)Route::$validClasses, ['plugadmin', 'plugledger', 'plugrdo'])
    );
    new Route();
    echo "RETURNED\n";
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the versioned class policy cases did not run');
    $t->skip("no php-cgi binary");
}

$run = function ($method, $uri, $perms) {
    return apiRouteRun(__FILE__, $method, $uri, '{}', true, ['SNAP_PERMS' => $perms]);
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};
$problem = function ($r) {
    return 0 === strpos($r['type'], 'application/problem+json');
};

foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $v1 = '/fog/api/v1/' === $prefix;

    // (a) an admin-only class: a non-admin read is 403.
    foreach (['plugadmin/list', 'plugadmin'] as $path) {
        $r = $run('GET', $prefix . $path, 'plain');
        $t->check("non-admin GET $prefix$path is 403", 403 === $r['status']);
        if ($v1) {
            $t->check("non-admin GET $prefix$path is problem+json", $problem($r));
            $t->check("non-admin GET $prefix$path is auth.forbidden", 'auth.forbidden' === $code($r));
        }
    }

    // (b) a read-delete-only class: an admin write is 405 and Allow is what
    // the logical path routes.
    foreach (
        [
            ['POST', 'plugrdo', 'GET, HEAD'],
            ['PUT', 'plugrdo/5', 'GET, HEAD, DELETE'],
            ['PUT', 'plugrdo/5/edit', ''],
            ['POST', 'plugledger', 'GET, HEAD'],
            // PATCH on /{class}/{id} is a refused write, like PUT (ADR 0050
            // section 9), so it answers what the path routes. PATCH on the
            // collection is an unmatched verb (#2691): FastRoute lists every
            // verb it holds a route for, the refused POST included (GET, not
            // HEAD). Allow drops the refused ones and adds none.
            ['PATCH', 'plugrdo', 'GET'],
            ['PATCH', 'plugrdo/5', 'GET, HEAD, DELETE'],
            ['PATCH', 'plugrdo/5/edit', ''],
            ['OPTIONS', 'plugrdo', 'GET'],
        ] as $c
    ) {
        $r = $run($c[0], $prefix . $c[1], 'admin');
        $t->check("admin $c[0] $prefix$c[1] is 405", 405 === $r['status']);
        $t->check(
            "admin $c[0] $prefix$c[1] answers Allow: [$c[2]] (got ["
            . ($r['headers']['allow'] ?? '-') . '])',
            $c[2] === ($r['headers']['allow'] ?? null)
        );
        if ($v1) {
            $t->check("admin $c[0] $prefix$c[1] is problem+json", $problem($r));
            $t->check(
                "admin $c[0] $prefix$c[1] is request.method_not_allowed",
                'request.method_not_allowed' === $code($r)
            );
        }
    }

    // A non-admin is refused before it learns the route is read-only.
    $r = $run('POST', $prefix . 'plugledger', 'plain');
    $t->check("non-admin POST {$prefix}plugledger is 403, not 405", 403 === $r['status']);
}

$t->finish();
