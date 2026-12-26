<?php
/**
 * The /api/v1 request side and the create answer (ADR 0050 section 9).
 *
 * Every case builds the REAL Route in a php-cgi child on the fake database
 * (tests/lib/api-route-cgi.php, tests/lib/api-v1-rig.php). The child names
 * the values bound by every INSERT and UPDATE, and by every list query, so
 * the test reads what would reach the database.
 *
 * WHAT IS PINNED:
 *
 *  - A v1 update or create with a datetime that carries a zone stores it in
 *    the storage zone (`2026-12-12T08:03:00-06:00` is stored as
 *    `2026-12-12 14:03:00`). A naive value, a bare date, a number and a
 *    boolean are 422 validation.invalid naming the field in errors[], and
 *    nothing is written. A JSON false into a tinyint(1) column is stored 0.
 *  - The unversioned routes do not move: a naive value is stored as sent, a
 *    value with a zone is stored as the text it is, and false is stored false.
 *  - A v1 create is 201 with `Location: <webroot>api/v1/<class>/<id>`, for
 *    the default webroot and for two others. The unversioned create is 200
 *    with no Location. An update is 200 with no Location.
 *  - The body of a v1 create or update is shaped as a v1 read.
 *  - A v1 filter operand on a datetime column is RFC 3339 with a zone and is
 *    compared in the storage zone; a naive or bare-date operand is 422. The
 *    unversioned filter keeps Y-m-d and Y-m-d H:i:s, and refuses a zone.
 *  - createSnapinWithFile() arms the v1 shape, sends the Location and prints
 *    201 (a multipart upload cannot run on the fake database, so that arm is
 *    pinned in the source).
 *
 * Usage: php tests/api-v1-write.test.php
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

require_once __DIR__ . '/lib/api-v1-rig.php';
require_once __DIR__ . '/lib/route-source.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v1 write cases did not run');
    $t->skip("no php-cgi binary");
}

$env = ['SNAP_V1_CLASS' => 'image', 'SNAP_V1_WRITES' => '1', 'SNAP_V1_BINDS' => '1'];
$run = function ($method, $uri, $body = '', array $more = []) use ($env) {
    return apiRouteRun(__FILE__, $method, $uri, '' === $body ? '' : json_encode($body), true, $more + $env);
};
// The JSON of every statement the child bound, from its log.
$writes = function ($r) {
    preg_match_all('/WRITE (\{.*\})/', $r['log'], $m);

    return $m[1];
};
$imageWrite = function ($r) use ($writes) {
    foreach ($writes($r) as $w) {
        if (false !== strpos($w, 'imageLastDeploy') || false !== strpos($w, 'imageEnabled')) {
            return (array)json_decode($w, true);
        }
    }

    return null;
};
$binds = function ($r) {
    preg_match_all('/BIND ("(?:[^"\\\\]|\\\\.)*")/', $r['log'], $m);

    return array_map('json_decode', $m[1]);
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};
$field = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['errors'][0]['field'] ?? '') : '';
};

// ---------------------------------------------------------------- update

$r = $run('PUT', '/fog/api/v1/image/1', ['deployed' => '2026-12-12T08:03:00-06:00', 'isEnabled' => false]);
$w = $imageWrite($r);
$t->check("v1 PUT with a zone is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('v1 PUT stores the datetime in the storage zone (UTC here)', is_array($w) && '2026-12-12 14:03:00' === ($w[':imageLastDeploy_set'] ?? null));
$t->check('v1 PUT stores JSON false as 0', is_array($w) && 0 === ($w[':imageEnabled_set'] ?? null));
$t->check('v1 PUT sends no Location', !isset($r['headers']['location']));
$b = json_decode($r['body'], true);
$t->check('v1 PUT body is shaped as a v1 read', is_array($b) && '2026-11-01T09:15:30Z' === ($b['createdTime'] ?? '') && true === ($b['isEnabled'] ?? null) && array_key_exists('deployed', $b) && null === $b['deployed']);

$r = $run('PUT', '/fog/api/v1/image/1', ['deployed' => '2026-12-12T14:03:00Z']);
$w = $imageWrite($r);
$t->check('v1 PUT with Z stores the same instant', is_array($w) && '2026-12-12 14:03:00' === ($w[':imageLastDeploy_set'] ?? null));

foreach (
    [
        'a naive datetime' => '2026-12-12 14:03:00',
        'a naive T datetime' => '2026-12-12T14:03:00',
        'a bare date' => '2026-12-12',
        'a number' => 1796860800,
        'a boolean' => true,
        'text' => 'tomorrow',
    ] as $label => $bad
) {
    $r = $run('PUT', '/fog/api/v1/image/1', ['deployed' => $bad]);
    $t->check("v1 PUT with $label is 422 (got {$r['status']})", 422 === $r['status']);
    $t->check("v1 PUT with $label is validation.invalid", 'validation.invalid' === $code($r));
    $t->check("v1 PUT with $label names deployed in errors[] (got '" . $field($r) . "')", 'deployed' === $field($r));
    $t->check("v1 PUT with $label writes nothing", null === $imageWrite($r));
}

// Unversioned: no change.
$r = $run('PUT', '/fog/image/1', ['deployed' => '2026-12-12 14:03:00', 'isEnabled' => false]);
$w = $imageWrite($r);
$t->check("unversioned PUT with a naive value is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('unversioned PUT stores the naive value as sent', is_array($w) && '2026-12-12 14:03:00' === ($w[':imageLastDeploy_set'] ?? null));
$t->check('unversioned PUT stores false as false, not 0', is_array($w) && false === ($w[':imageEnabled_set'] ?? null));
$r = $run('PUT', '/fog/image/1', ['deployed' => '2026-12-12T08:03:00-06:00']);
$w = $imageWrite($r);
$t->check('unversioned PUT with a zone is stored as the text sent', is_array($w) && '2026-12-12T08:03:00-06:00' === ($w[':imageLastDeploy_set'] ?? null));
$b = json_decode($r['body'], true);
$t->check('unversioned PUT body is not reshaped', is_array($b) && '2026-11-01 09:15:30' === ($b['createdTime'] ?? '') && '1' === ($b['isEnabled'] ?? null));

// ---------------------------------------------------------------- create

$create = ['name' => 'n', 'path' => 'p', 'imageTypeID' => 1, 'osID' => 1, 'imagePartitionTypeID' => 1];
$r = $run('POST', '/fog/api/v1/image', $create + ['deployed' => '2026-12-12T14:03:00Z', 'isEnabled' => true]);
$w = $imageWrite($r);
$t->check("v1 POST is 201 (got {$r['status']} {$r['body']})", 201 === $r['status']);
$t->check("v1 POST sends Location (got '" . ($r['headers']['location'] ?? '') . "')", '/fog/api/v1/image/1' === ($r['headers']['location'] ?? ''));
$t->check('v1 POST stores the datetime in the storage zone', is_array($w) && '2026-12-12 14:03:00' === ($w[':imageLastDeploy_insert'] ?? null));
$t->check('v1 POST stores true as 1', is_array($w) && 1 === ($w[':imageEnabled_insert'] ?? null));
$b = json_decode($r['body'], true);
$t->check('v1 POST body is the new object, shaped as a v1 read', is_array($b) && 1 === ($b['id'] ?? null) && '2026-11-01T09:15:30Z' === ($b['createdTime'] ?? ''));
$t->check('v1 POST is JSON', 0 === strpos($r['type'], 'application/json'));

$r = $run('POST', '/fog/api/v1/image', $create + ['engine' => 'wim', 'isEnabled' => true]);
$w = $imageWrite($r);
$t->check('v1 POST creates WIM metadata', 201 === $r['status'] && 'wim' === ($w[':imageEngine_insert'] ?? null));
foreach (['/fog/api/v1/image', '/fog/image'] as $uri) {
    foreach (['other', 'imageEng0', 'v1x'] as $engine) {
        $r = $run('POST', $uri, $create + ['engine' => $engine, 'isEnabled' => true]);
        $t->check("$uri rejects imaging engine $engine without writing", 400 === $r['status'] && null === $imageWrite($r));
    }
}
$r = $run('PUT', '/fog/api/v1/image/1', ['engine' => 'wim', 'isEnabled' => true]);
$t->check('an existing Partclone image cannot be relabeled through v1 PUT', 400 === $r['status'] && null === $imageWrite($r));

// The boot entry cleanup of an image is 0, 1 or 2 (#3989).
$clean = function ($r) {
    return json_encode(json_decode($r['body'], true)['cleanBootEntries'] ?? null);
};
foreach (['0', '1', '2'] as $stored) {
    $more = ['SNAP_V1_CLEANBOOT' => $stored];
    $r = $run('GET', '/fog/api/v1/image/1', '', $more);
    $t->check("v1 GET answers the number $stored (got " . $clean($r) . ')', $stored === $clean($r));
    $r = $run('GET', '/fog/image/1', '', $more);
    $t->check("unversioned GET answers the text $stored (got " . $clean($r) . ')', "\"$stored\"" === $clean($r));
    foreach (['/fog/api/v1/image', '/fog/image'] as $uri) {
        foreach ([(int)$stored, $stored] as $value) {
            $r = $run('POST', $uri, $create + ['cleanBootEntries' => $value, 'isEnabled' => true]);
            $got = $imageWrite($r)[':imageCleanBootEntries_insert'] ?? null;
            $t->check("POST $uri stores " . json_encode($value) . ' (got ' . json_encode($got) . ')', $stored === (string)$got);
        }
    }
}
foreach (['/fog/api/v1/image', '/fog/image'] as $uri) {
    foreach ([3, -1, 1.5, '2abc', '', null, true, false] as $bad) {
        $label = json_encode($bad);
        $r = $run('POST', $uri, $create + ['cleanBootEntries' => $bad, 'isEnabled' => true]);
        $t->check("POST $uri refuses $label (got {$r['status']})", 400 === $r['status'] && null === $imageWrite($r));
        $r = $run('PUT', "$uri/1", ['cleanBootEntries' => $bad, 'isEnabled' => false]);
        $t->check("PUT $uri/1 refuses $label (got {$r['status']})", 400 === $r['status'] && null === $imageWrite($r));
    }
}

$r = $run('POST', '/fog/api/v1/image', $create + ['deployed' => '2026-12-12 14:03:00']);
$t->check("v1 POST with a naive datetime is 422 (got {$r['status']})", 422 === $r['status']);
$t->check('... validation.invalid naming deployed', 'validation.invalid' === $code($r) && 'deployed' === $field($r));
$t->check('... and nothing is inserted', null === $imageWrite($r) && !isset($r['headers']['location']));

$r = $run('POST', '/fog/image', $create + ['deployed' => '2026-12-12 14:03:00']);
$t->check("unversioned POST is 200 (got {$r['status']})", 200 === $r['status']);
$t->check('unversioned POST sends no Location', !isset($r['headers']['location']));
$b = json_decode($r['body'], true);
$t->check('unversioned POST body is not reshaped', is_array($b) && '2026-11-01 09:15:30' === ($b['createdTime'] ?? ''));

foreach (['/fogx/' => '/fogx/api/v1/image/1', '/' => '/api/v1/image/1'] as $webroot => $location) {
    $r = $run('POST', $webroot . 'api/v1/image', $create, ['SNAP_WEBROOT' => $webroot]);
    $t->check("v1 POST on the webroot $webroot is 201 (got {$r['status']})", 201 === $r['status']);
    $t->check("... with Location $location (got '" . ($r['headers']['location'] ?? '') . "')", $location === ($r['headers']['location'] ?? ''));
}

// createSnapinWithFile() needs a multipart upload and an SFTP node; the fake
// cannot run it, so its v1 arm is pinned in the source.
$source = fogRouteSource();
$arm = '';
if (1 === preg_match('/function createSnapinWithFile\(\)\n    \{\n        \$id = self::_handle.*?\n    \}\n/s', $source, $m)) {
    $arm = $m[0];
}
$t->check('createSnapinWithFile arms the v1 shape before the read', 1 === preg_match("/_armV1\\(self::_scope\\(\\), 'single', 'snapin'\\);\\s+(?:self|Route)::indiv\\('Snapin'/", $arm));
$t->check('createSnapinWithFile sends the Location on v1', false !== strpos($arm, "_v1Location('snapin'"));
$t->check('createSnapinWithFile still prints 201', false !== strpos($arm, 'HTTP_CREATED'));

// ---------------------------------------------------------------- filters

$filter = function ($prefix, $value) use ($run) {
    return $run('GET', '/fog/' . $prefix . 'image?filter=' . rawurlencode('createdTime[gte]=' . $value));
};
foreach (
    [
        '2026-12-12T00:00:00Z' => '2026-12-12 00:00:00',
        '2026-12-11T18:00:00-06:00' => '2026-12-12 00:00:00',
        '2026-12-12T09:00:00+09:00' => '2026-12-12 00:00:00',
    ] as $operand => $bound
) {
    $r = $filter('api/v1/', $operand);
    $t->check("v1 filter $operand is 200 (got {$r['status']})", 200 === $r['status']);
    $t->check("v1 filter $operand is compared as $bound", in_array($bound, $binds($r), true));
}
foreach (['2026-12-12 00:00:00', '2026-12-12T00:00:00', '2026-12-12', 'x'] as $bad) {
    $r = $filter('api/v1/', $bad);
    $t->check("v1 filter " . json_encode($bad) . " is 422 (got {$r['status']})", 422 === $r['status']);
    $t->check('... validation.invalid', 'validation.invalid' === $code($r));
    $t->check('... naming createdTime', false !== strpos($r['body'], 'createdTime'));
}
foreach (['2026-12-12', '2026-12-12 00:00:00'] as $good) {
    $r = $filter('', $good);
    $t->check("unversioned filter $good is 200 (got {$r['status']})", 200 === $r['status']);
}
$r = $filter('', '2026-12-12T00:00:00Z');
$t->check("unversioned filter with a zone is still 400 (got {$r['status']})", 400 === $r['status']);
$t->check('... with the unversioned message', false !== strpos($r['body'], 'Y-m-d or Y-m-d H:i:s'));

$t->finish();
