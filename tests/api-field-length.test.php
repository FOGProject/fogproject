<?php
/**
 * The REST create and edit refuse a string longer than its column (#2694).
 *
 * WHY: the OpenAPI document publishes maxLength for every char(N) and
 * varchar(N) column, but the server never enforced it. Strict SQL mode then
 * refused the write (1406 Data too long) and the route answered 500 for a bad
 * value. PUT /fog/image/<id> {"format":"10"} was the report: imageFormat is
 * char(1).
 *
 * WHAT IS PINNED, through the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php rig, DB-free: FogTestHarness::fakeDb()):
 *
 *  - an image format that is not a number from 0 to 6 is 400
 *    validation.invalid naming `format` (422 under /fog/api/v1/, strict mode);
 *  - a varchar(N) value of N + 1 characters is 400 naming the field, on edit
 *    and on create; exactly N characters passes; N multibyte characters
 *    (more than N bytes) pass, because the column counts characters.
 *
 * Usage: php tests/api-field-length.test.php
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
    FogTestHarness::boot('api-field-length');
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
    $userRow['uAPIToken'] = 'usertoken';
    // The image an edit loads. Built from $databaseFields so a schema change
    // cannot leave it describing a table that no longer exists.
    $imageVars = \FOG\Base\FOGCore::getClass('Image', '', true);
    $imageRow = [];
    foreach ($imageVars['databaseFields'] as $column) {
        $imageRow[$column] = '';
    }
    // The load joins these tables' columns in; an absent one is a warning.
    foreach (['OS', 'ImagePartitionType', 'ImageType', 'Architecture'] as $joined) {
        $joinedVars = \FOG\Base\FOGCore::getClass($joined, '', true);
        foreach ($joinedVars['databaseFields'] as $column) {
            $imageRow[$column] = '';
        }
    }
    $imageRow[$imageVars['databaseFields']['id']] = 1;
    // isValid() needs every required field filled.
    foreach ((array)$imageVars['databaseFieldsRequired'] as $required) {
        $imageRow[$imageVars['databaseFields'][$required]] = 1;
    }
    $imageRow[$imageVars['databaseFields']['name']] = 'before';
    $db->responder = function ($sql, $params) use ($userRow, $imageRow, $webroot) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => '1'],
                ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'servertoken'],
                ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => $webroot],
            ];
        }
        if (false !== strpos($sql, '`users`') && false !== strpos($sql, 'uAPIToken')) {
            return $userRow;
        }
        // The load is a joined SELECT of one image by id; the name-exists
        // COUNT of a create is not it.
        if (false !== strpos($sql, 'FROM `images`')
            && false !== strpos($sql, ':id')
            && false === strpos($sql, 'COUNT(')
        ) {
            return $imageRow;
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
    new Route();
    echo "RETURNED\n";
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the field length cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$run = function ($method, $uri, array $body) {
    return apiRouteRun(__FILE__, $method, $uri, json_encode($body), true);
};
$fieldOf = function ($r) {
    $j = json_decode($r['body'], true);
    if (!is_array($j)) {
        return '';
    }
    // The problem body names the field under errors[].field.
    foreach ((array)($j['errors'] ?? []) as $e) {
        if (isset($e['field'])) {
            return (string)$e['field'];
        }
    }

    return '';
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};

// Image name is varchar(40), format is char(1).
foreach (['/fog/' => 400, '/fog/api/v1/' => 422] as $prefix => $refused) {
    $ver = '/fog/api/v1/' === $prefix;

    // (a) format: out of range, too long, not a number.
    // 1.8446744073709552e19 is past 2^63: (int) of it is 0.
    foreach (['10', '7', 'x', '-1', 10, 7, 3.5, true, 1.8446744073709552e19] as $bad) {
        $label = "PUT {$prefix}image/1 format " . json_encode($bad);
        $r = $run('PUT', $prefix . 'image/1', ['format' => $bad]);
        $t->check("$label is $refused (got {$r['status']})", $refused === $r['status']);
        if ($ver) {
            $t->check("$label is validation.invalid", 'validation.invalid' === $code($r));
            $t->check("$label names format (got '" . $fieldOf($r) . "')", 'format' === $fieldOf($r));
        } else {
            $t->check("$label names format", false !== strpos($r['body'], 'format'));
        }
    }
    // A valid format passes the check; whatever happens next, it is not the
    // refusal.
    // '' is what an image with no format reads back as. save() trims, so
    // ' 3' stores '3'; a whole float stored '3' before too.
    foreach (['0', '3', '6', 3, '', ' 3', '3 ', 3.0] as $good) {
        $label = "PUT {$prefix}image/1 format " . json_encode($good);
        $r = $run('PUT', $prefix . 'image/1', ['format' => $good]);
        $t->check("$label is not refused (got {$r['status']} {$r['body']})", $r['status'] < 400);
    }

    // (b) varchar(40): N + 1 refused, N and N multibyte characters pass.
    $over = str_repeat('a', 41);
    $r = $run('PUT', $prefix . 'image/1', ['name' => $over]);
    $t->check("PUT {$prefix}image/1 name of 41 is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check('... and the message names name and 40', false !== strpos($r['body'], 'name is longer than 40'));
    if ($ver) {
        $t->check('... as validation.invalid', 'validation.invalid' === $code($r));
        $t->check("... on the field name (got '" . $fieldOf($r) . "')", 'name' === $fieldOf($r));
    }
    $r = $run('PUT', $prefix . 'image/1', ['name' => str_repeat('a', 40)]);
    $t->check("PUT {$prefix}image/1 name of exactly 40 is not refused (got {$r['status']} {$r['body']})", $r['status'] < 400);
    // save() trims, so 40 characters plus a trailing space stored 40.
    $r = $run('PUT', $prefix . 'image/1', ['name' => str_repeat('a', 40) . ' ']);
    $t->check("PUT {$prefix}image/1 name of 40 plus a space is not refused (got {$r['status']} {$r['body']})", $r['status'] < 400);
    // 40 characters, 80 bytes.
    $r = $run('PUT', $prefix . 'image/1', ['name' => str_repeat("\u{e9}", 40)]);
    $t->check("PUT {$prefix}image/1 name of 40 multibyte characters is not refused (got {$r['status']} {$r['body']})", $r['status'] < 400);
    $r = $run('PUT', $prefix . 'image/1', ['name' => str_repeat("\u{e9}", 41)]);
    $t->check("PUT {$prefix}image/1 name of 41 multibyte characters is $refused (got {$r['status']})", $refused === $r['status']);

    // (c) create path. Host name is varchar(16).
    $r = $run('POST', $prefix . 'host', ['name' => str_repeat('h', 17)]);
    $t->check("POST {$prefix}host name of 17 is $refused (got {$r['status']})", $refused === $r['status']);
    $t->check('... and the message names name and 16', false !== strpos($r['body'], 'name is longer than 16'));
    $r = $run('POST', $prefix . 'host', ['name' => str_repeat('h', 16)]);
    $t->check("POST {$prefix}host name of exactly 16 is not refused for length (got {$r['status']} {$r['body']})", false === strpos($r['body'], 'is longer than'));
    $r = $run('POST', $prefix . 'image', ['name' => 'n', 'format' => '10']);
    $t->check("POST {$prefix}image format 10 is $refused (got {$r['status']})", $refused === $r['status']);
    $r = $run('POST', $prefix . 'image', ['name' => 'n', 'format' => '3']);
    $t->check("POST {$prefix}image format 3 is not refused for format (got {$r['status']} {$r['body']})", false === strpos($r['body'], 'format must be'));
}

$t->finish();
