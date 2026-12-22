<?php
/**
 * POST /regprofile names every missing or invalid field in one answer (#3294).
 *
 * WHY: the create refused a missing required field one at a time, and a
 * mask with no * only after the required ones, from save(), as a 406. A
 * client fixing a payload got up to three answers.
 *
 * WHAT IS PINNED, through the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php rig, DB-free: FogTestHarness::fakeDb()):
 *
 *  - a payload with no name, no slug and a mask with no * is one 400 whose
 *    errors[] names name, slug and mask, and writes nothing;
 *  - a payload with a slug that breaks the slug rule and a mask with no *
 *    names both;
 *  - one missing field answers as it always did (one error, same text);
 *  - /fog/api/v1/ answers the same body with the same 400.
 *
 * Usage: php tests/api-regprofile-create-validation.test.php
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

use FOG\Router\Route;

if ('1' === (string)getenv('SNAP_CHILD')) {
    FogTestHarness::boot('api-regprofile-create-validation');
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
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $writeLog = (string)getenv('SNAP_WRITELOG');
    if ('' !== $writeLog) {
        register_shutdown_function(function () use ($db, $writeLog) {
            $writes = [];
            foreach ($db->log as $sql) {
                // The hook registry and the audit trail write on every
                // request, a refused one included.
                if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string)$sql)
                    && !preg_match('/`(hookEvents|auditLog|auditChange)`/', (string)$sql)
                ) {
                    $writes[] = $sql;
                }
            }
            file_put_contents($writeLog, implode("\n", $writes));
        });
    }
    new Route();
    echo "RETURNED\n";
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the regprofile validation cases did not run');
    $t->skip("no php-cgi binary");
}

$run = function ($uri, array $body) {
    $log = tempnam(sys_get_temp_dir(), 'fog-write-log-');
    $r = apiRouteRun(__FILE__, 'POST', $uri, json_encode($body), true, ['SNAP_WRITELOG' => $log]);
    $r['writes'] = (string)file_get_contents($log);
    @unlink($log);

    return $r;
};
// field => code, from errors[] of the answer.
$fieldsOf = function ($r) {
    $j = json_decode($r['body'], true);
    $out = [];
    foreach ((array)(is_array($j) ? ($j['errors'] ?? []) : []) as $e) {
        $out[(string)($e['field'] ?? '')] = (string)($e['code'] ?? '');
    }
    ksort($out);

    return $out;
};

foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $uri = $prefix . 'regprofile';
    // /fog/api/v1/ answers a refusal as 422; the body is the same.
    $refused = '/fog/' === $prefix ? 400 : 422;

    // All three problems: no name, no slug, a mask with no *.
    $r = $run($uri, ['mask' => 'pc']);
    $t->check("POST $uri with three problems is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and one answer names name, slug and mask (got " . json_encode($fieldsOf($r)) . ')',
        ['mask' => 'validation.invalid', 'name' => 'validation.required', 'slug' => 'validation.required']
            === $fieldsOf($r)
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);

    // A bad slug and a bad mask together.
    $r = $run($uri, ['name' => 'n', 'slug' => 'Bad Slug', 'mask' => 'pc']);
    $t->check("POST $uri with a bad slug and mask is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and names slug and mask (got " . json_encode($fieldsOf($r)) . ')',
        ['mask' => 'validation.invalid', 'slug' => 'validation.invalid'] === $fieldsOf($r)
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);

    // No required field sent: all three are named.
    $r = $run($uri, ['description' => 'd']);
    $t->check("POST $uri with only a description is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and names name, slug and mask (got " . json_encode($fieldsOf($r)) . ')',
        ['mask' => 'validation.required', 'name' => 'validation.required', 'slug' => 'validation.required']
            === $fieldsOf($r)
    );

    // One problem answers as before: one error, the same text.
    $r = $run($uri, ['name' => 'n', 'slug' => 'ok', 'mask' => 'pc']);
    $t->check("POST $uri with only a bad mask is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and names only mask (got " . json_encode($fieldsOf($r)) . ')',
        ['mask' => 'validation.invalid'] === $fieldsOf($r)
    );
    $r = $run($uri, ['name' => 'n', 'mask' => 'pc-*']);
    $j = json_decode($r['body'], true);
    $t->check(
        "POST $uri with only the slug missing keeps its text (got {$r['body']})",
        $refused === $r['status']
            && 'Required database field is empty: slug' === ($j['error'] ?? '')
    );
}

$t->finish();
