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
 *  - a slug longer than its column, a mask with no * and no name is one
 *    answer naming all three: the column-length problem no longer stops
 *    the create before the others are found;
 *  - another class does the same: a host with a too-long kernelArgs and no
 *    name names both; a host with only the too-long field answers as
 *    before;
 *  - PUT /regprofile/1 with a bad slug or mask is 400, naming the field
 *    with the create's text, not the 406 save() answered;
 *  - a scope or server-owned refusal still answers first, alone: a host
 *    with a too-long kernelArgs, a pub_key and no name names only pub_key,
 *    and writes nothing;
 *  - /fog/api/v1/ answers the same body with 422;
 *  - /fog/api/v1/ only: a host with a datetime without a zone and no name
 *    is one 422 naming both; with only the date, the body is the one it
 *    always was.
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
        // The stored profile a PUT loads: valid slug and mask.
        if (preg_match('/^\s*SELECT\b/i', (string)$sql)
            && false !== strpos($sql, '`regProfiles`')
            && false !== strpos($sql, '`rpID`')
            && false === stripos($sql, 'COUNT(')
        ) {
            return [
                'rpID' => 1,
                'rpName' => 'p',
                'rpSlug' => 'p',
                'rpDesc' => '',
                'rpMask' => 'pc-*',
                'rpNextNumber' => 0,
                'rpImageID' => null,
                'rpProductKey' => 0,
                'rpDeploy' => 0,
                'rpEnabled' => 1,
                'rpCreatedTime' => '2026-01-01 00:00:00',
                'rpCreatedBy' => 'snapshot',
                'rpManageMenu' => 0,
                'rpMenuID' => null,
            ];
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

$run = function ($uri, array $body, $method = 'POST') {
    $log = tempnam(sys_get_temp_dir(), 'fog-write-log-');
    $r = apiRouteRun(__FILE__, $method, $uri, json_encode($body), true, ['SNAP_WRITELOG' => $log]);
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

// The texts RegProfile::slugMessage() and maskMessage() send.
$slugText = 'The slug may hold lower case letters, digits and hyphens, must '
    . 'start with a letter or a digit, and may be 64 characters at most.';
$maskText = 'The hostname mask needs at least one * for the host number.';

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

    // A slug longer than its column, a bad mask and no name: all three,
    // not only the column-length problem.
    $r = $run($uri, ['name' => '', 'slug' => str_repeat('a', 65), 'mask' => 'pc']);
    $j = json_decode($r['body'], true);
    $t->check("POST $uri with a long slug, a bad mask and no name is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and names name, slug and mask (got " . json_encode($fieldsOf($r)) . ')',
        ['mask' => 'validation.invalid', 'name' => 'validation.required', 'slug' => 'validation.invalid']
            === $fieldsOf($r)
    );
    $t->check(
        "... and the mixed codes answer validation.invalid (got " . json_encode($j['code'] ?? null) . ')',
        'validation.invalid' === ($j['code'] ?? null)
    );
    $t->check(
        "... and the slug keeps the column-length text (got {$r['body']})",
        false !== strpos((string)($j['error'] ?? ''), 'slug is longer than 64 characters')
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);

    // Another class: a host with a too-long kernelArgs and no name.
    $r = $run($prefix . 'host', ['kernelArgs' => str_repeat('a', 251)]);
    $t->check("POST {$prefix}host with a long kernelArgs and no name is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check(
        "... and names kernelArgs and name (got " . json_encode($fieldsOf($r)) . ')',
        ['kernelArgs' => 'validation.invalid', 'name' => 'validation.required'] === $fieldsOf($r)
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);
    // Only the too-long field: one error, the text it always had.
    $r = $run($prefix . 'host', ['name' => 'h1', 'kernelArgs' => str_repeat('a', 251)]);
    $j = json_decode($r['body'], true);
    $t->check(
        "POST {$prefix}host with only a long kernelArgs keeps its body (got {$r['status']} {$r['body']})",
        $refused === $r['status']
            && 'kernelArgs is longer than 250 characters' === ($j['error'] ?? '')
            && 'validation.invalid' === ($j['code'] ?? '')
            && ['kernelArgs' => 'validation.invalid'] === $fieldsOf($r)
    );
    // A server-owned field is refused at once, before the collected
    // problems are answered: only pub_key is named.
    $r = $run($prefix . 'host', ['kernelArgs' => str_repeat('a', 251), 'pub_key' => 'x']);
    $j = json_decode($r['body'], true);
    $t->check(
        "POST {$prefix}host with a long kernelArgs and a pub_key names only pub_key (got {$r['status']} {$r['body']})",
        $refused === $r['status']
            && 'pub_key is maintained by the server and cannot be set' === ($j['error'] ?? '')
            && ['pub_key' => 'validation.invalid'] === $fieldsOf($r)
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);

    // v1 only: a datetime without a zone is collected with the others.
    if ('/fog/api/v1/' === $prefix) {
        $dateText = 'deployed must be a date and time with a zone, for example 2026-12-12T14:03:00Z';
        $r = $run($prefix . 'host', ['deployed' => '2026-12-12 14:03:00']);
        $t->check("POST {$prefix}host with a naive date and no name is 422 (got {$r['status']})", 422 === $r['status']);
        $t->check(
            "... and names deployed and name (got " . json_encode($fieldsOf($r)) . ')',
            ['deployed' => 'validation.invalid', 'name' => 'validation.required'] === $fieldsOf($r)
        );
        $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);
        // Only the date: one error, the body it always had.
        $r = $run($prefix . 'host', ['name' => 'h1', 'deployed' => '2026-12-12 14:03:00']);
        $j = json_decode($r['body'], true);
        $t->check(
            "POST {$prefix}host with only a naive date keeps its body (got {$r['status']} {$r['body']})",
            422 === $r['status']
                && $dateText === ($j['error'] ?? '')
                && 'validation.invalid' === ($j['code'] ?? '')
                && [['field' => 'deployed', 'code' => 'validation.invalid', 'message' => $dateText]]
                    === ($j['errors'] ?? null)
        );
        $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);
    }

    // PUT: a bad slug or mask is a refused field value, not a 406.
    $r = $run($uri . '/1', ['slug' => 'Bad Slug'], 'PUT');
    $j = json_decode($r['body'], true);
    $t->check("PUT $uri/1 with a bad slug is $refused (got {$r['status']} {$r['body']})", $refused === $r['status']);
    $t->check(
        "... and names slug with the create's text (got " . json_encode($fieldsOf($r)) . ')',
        ['slug' => 'validation.invalid'] === $fieldsOf($r)
            && $slugText === ($j['error'] ?? '')
    );
    $t->check("... and writes nothing (got '{$r['writes']}')", '' === $r['writes']);
    $r = $run($uri . '/1', ['mask' => 'pc'], 'PUT');
    $j = json_decode($r['body'], true);
    $t->check(
        "PUT $uri/1 with a bad mask is $refused naming mask (got {$r['status']} {$r['body']})",
        $refused === $r['status']
            && ['mask' => 'validation.invalid'] === $fieldsOf($r)
            && $maskText === ($j['error'] ?? '')
    );
}

$t->finish();
