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
 *  - the other column types the database refuses (#2698) are 400 naming the
 *    field and write nothing: an integer out of range or not a number, a
 *    4-byte character in a utf8mb3 column, an enum outside its list, a bad
 *    date, a text over its byte limit. The edge the server accepts is not
 *    refused: the type's maximum, a 3-byte character, an enum in another
 *    case, a valid date, and '' where the model writes NULL or a default.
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
    $userRow['uAPIToken'] = 'sha256:' . hash('sha256', 'usertoken');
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
    $imageRow['imageOSID'] = 1;
    $imageRow[$imageVars['databaseFields']['name']] = 'before';
    // The task an edit loads, built the same way.
    $taskVars = \FOG\Base\FOGCore::getClass('Task', '', true);
    $taskRow = [];
    foreach ($taskVars['databaseFields'] as $column) {
        $taskRow[$column] = '';
    }
    $taskRow[$taskVars['databaseFields']['id']] = 1;
    foreach ((array)$taskVars['databaseFieldsRequired'] as $required) {
        $taskRow[$taskVars['databaseFields'][$required]] = 1;
    }
    $taskRow[$taskVars['databaseFields']['name']] = 'before';
    // isValid() needs a host or a boot token: a hostless task has the token.
    $taskRow[$taskVars['databaseFields']['hostID']] = null;
    $taskRow[$taskVars['databaseFields']['tokenHash']] = 'token';
    // The load joins the host's primary MAC in; Host reads it as an address.
    $taskRow['hmMAC'] = '00:11:22:33:44:55';
    // The host and the storage node a sealed-column edit loads (#3156), built
    // the same way.
    $sealedRows = [];
    foreach (['Host' => 'hosts', 'StorageNode' => 'nfsGroupMembers'] as $model => $sealedTable) {
        $modelVars = \FOG\Base\FOGCore::getClass($model, '', true);
        $row = [];
        foreach ($modelVars['databaseFields'] as $column) {
            $row[$column] = '';
        }
        $row[$modelVars['databaseFields']['id']] = 1;
        foreach ((array)$modelVars['databaseFieldsRequired'] as $required) {
            $row[$modelVars['databaseFields'][$required]] = 1;
        }
        $row[$modelVars['databaseFields']['name']] = 'before';
        $sealedRows[$sealedTable] = $row;
    }
    $db->responder = function ($sql, $params) use ($userRow, $imageRow, $taskRow, $sealedRows, $webroot) {
        foreach ($sealedRows as $sealedTable => $sealedRow) {
            if (false !== strpos($sql, 'FROM `' . $sealedTable . '`')
                && false !== strpos($sql, ':id')
                && false === strpos($sql, 'COUNT(')
            ) {
                return $sealedRow;
            }
        }
        // SNAP_PLUGIN_CHARSET: answer the catalog query of a plugin table
        // with one varchar column in this character set.
        if (false !== strpos($sql, 'information_schema')
            && '' !== (string)getenv('SNAP_PLUGIN_CHARSET')
        ) {
            return [[
                'c' => 'pcol',
                'ty' => 'varchar(40)',
                'n' => 'NO',
                'cs' => (string)getenv('SNAP_PLUGIN_CHARSET'),
            ]];
        }
        // The task type permissions are one per ttID on the server.
        if (false !== strpos($sql, 'FROM `taskTypes`')) {
            return [['ttID' => 1, 'ttName' => 'Deploy']];
        }
        if (false !== strpos($sql, 'FROM `tasks`')
            && false !== strpos($sql, ':id')
            && false === strpos($sql, 'COUNT(')
        ) {
            return $taskRow;
        }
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
    // SNAP_WRITELOG=<file>: at the end of the request, write the INSERT,
    // UPDATE and DELETE statements it ran there (#2698: a refused value
    // writes nothing).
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
    // SNAP_PROBE_CHARSET=1: print the character set FOGBase finds for a column
    // of a table the manifest does not carry (a plugin table), and stop.
    if ('1' === (string)getenv('SNAP_PROBE_CHARSET')) {
        $probe = new \ReflectionMethod('FOG\Base\FOGBase', 'columnCharset');
        $probe->setAccessible(true);
        echo 'CHARSET=' . $probe->invoke(null, 'zzplugintable', 'pcol') . "\n";
        $probe = new \ReflectionMethod('FOG\Base\FOGBase', 'columnType');
        $probe->setAccessible(true);
        echo 'TYPE=' . $probe->invoke(null, 'zzplugintable', 'pcol') . "\n";
        // The route's own check of a body value with an emoji in that column.
        $probe = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_columnValueProblem');
        $probe->setAccessible(true);
        echo 'PROBLEM=' . $probe->invoke(null, 'pname', 'zzplugintable', 'pcol', "n\u{1F600}", []) . "\n";
        exit(0);
    }
    new Route();
    echo "RETURNED\n";
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the field length cases did not run');
    $t->skip("no php-cgi binary");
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

    // (d) the other column types (#2698). A refused value is 400 naming the
    // field and writes nothing; an edge the server accepts is not refused.
    $refusedCase = function ($method, $uri, array $body, $field) use ($t, $refused, $ver, $code, $fieldOf) {
        $log = tempnam(sys_get_temp_dir(), 'fog-write-log-');
        $r = apiRouteRun(__FILE__, $method, $uri, json_encode($body), true, ['SNAP_WRITELOG' => $log]);
        $writes = (string)file_get_contents($log);
        @unlink($log);
        $label = "$method $uri " . json_encode($body, JSON_UNESCAPED_UNICODE);
        $t->check("$label is $refused (got {$r['status']})", $refused === $r['status']);
        $t->check("$label names $field", false !== strpos($r['body'], $field));
        if ($ver) {
            $t->check("$label is validation.invalid on $field (got '" . $fieldOf($r) . "')", 'validation.invalid' === $code($r) && $field === $fieldOf($r));
        }
        $t->check("$label writes nothing (got '$writes')", '' === $writes);
    };
    $passedCase = function ($method, $uri, array $body, $field) use ($t) {
        $r = apiRouteRun(__FILE__, $method, $uri, json_encode($body), true);
        $label = "$method $uri " . json_encode($body, JSON_UNESCAPED_UNICODE);
        $refusedHere = in_array($r['status'], [400, 422], true) && false !== strpos($r['body'], $field);
        $t->check("$label is not refused for $field (got {$r['status']} {$r['body']})", !$refusedHere);
    };
    // A value the model changes in set() is judged as stored: the write
    // happens (a status under 400 and an INSERT or UPDATE).
    $wroteCase = function ($method, $uri, array $body, $field) use ($t) {
        $log = tempnam(sys_get_temp_dir(), 'fog-write-log-');
        $r = apiRouteRun(__FILE__, $method, $uri, json_encode($body), true, ['SNAP_WRITELOG' => $log]);
        $writes = (string)file_get_contents($log);
        @unlink($log);
        $label = "$method $uri " . json_encode($body, JSON_UNESCAPED_UNICODE);
        // The fake database cannot read a created row back, so a create ends
        // in 404 after its INSERT; a refusal is 400 or 422 and a failed write 500.
        $t->check("$label is accepted (got {$r['status']} {$r['body']})", !in_array($r['status'], [400, 422, 500], true));
        $t->check("$label writes (got '$writes', status {$r['status']} {$r['body']})", '' !== $writes);
    };
    $img = $prefix . 'image/1';

    // integer: imageProtect is mediumint, imageEnabled tinyint(1).
    foreach (['8388608', 8388608, '-8388609', 'abc', '12abc', 1e10, '1e10'] as $bad) {
        $refusedCase('PUT', $img, ['protected' => $bad], 'protected');
    }
    foreach (['8388607', 8388607, '-8388608', '', ' 5 ', 5.0, true, '3.5'] as $good) {
        $passedCase('PUT', $img, ['protected' => $good], 'protected');
    }
    $refusedCase('PUT', $img, ['isEnabled' => '128'], 'isEnabled');
    $refusedCase('PUT', $img, ['isEnabled' => '-129'], 'isEnabled');
    $passedCase('PUT', $img, ['isEnabled' => '127'], 'isEnabled');
    // imageServerSize is bigint unsigned: no negative, 2^64 - 1 is the top.
    $refusedCase('PUT', $img, ['srvsize' => '-1'], 'srvsize');
    $refusedCase('PUT', $img, ['srvsize' => '18446744073709551616'], 'srvsize');
    $passedCase('PUT', $img, ['srvsize' => '18446744073709551615'], 'srvsize');
    // A key that ends in "id" is made 0 or NULL by save() unless it is an
    // integer, so only a number past the column is refused (imageOSID is
    // mediumint).
    // Image requires osID, so the reference check refuses a value that is no
    // id (#3392). Only that check may: the column check does not.
    foreach (['abc', ''] as $noID) {
        $r = apiRouteRun(__FILE__, 'PUT', $img, json_encode(['osID' => $noID]), true);
        $refusedHere = in_array($r['status'], [400, 422], true) && false !== strpos($r['body'], 'osID');
        $t->check(
            "PUT $img osID " . json_encode($noID) . " is not refused for its column (got {$r['status']} {$r['body']})",
            !$refusedHere || false !== strpos($r['body'], 'A referenced object does not exist.')
        );
    }
    $passedCase('PUT', $img, ['osID' => '8388607'], 'osID');
    $refusedCase('PUT', $img, ['osID' => '8388608'], 'osID');

    // 4-byte character in a utf8mb3 column: varchar and longtext.
    $refusedCase('PUT', $img, ['name' => "n\u{1F600}"], 'name');
    $refusedCase('PUT', $img, ['description' => "d\u{1F600}"], 'description');
    $refusedCase('POST', $prefix . 'image', ['name' => "n\u{1F600}"], 'name');
    $passedCase('PUT', $img, ['name' => "n\u{20AC}\u{e9}"], 'name');
    $passedCase('PUT', $img, ['description' => "d\u{20AC}"], 'description');

    // date and datetime: imageLastDeploy is datetime.
    foreach (['abc', '2026-02-30', '2026-12-11 25:00:00', '2026-13-01'] as $bad) {
        $refusedCase('PUT', $img, ['deployed' => $bad], 'deployed');
    }
    // A trailing Z, an offset and any number of fraction digits are the
    // database's to judge, so they reach it.
    // Unversioned only: on /api/v1 a datetime must be RFC 3339 with a zone
    // and every other spelling is 422 (ADR 0050 section 9, api-v1-write).
    if (!$ver) {
        foreach (['2026-12-11 10:11:12', '2026-12-11', '2026-12-11T10:11:12', '20261211', '', '0000-00-00 00:00:00', '2026-12-11T10:11:12Z', '2026-12-11T10:11:12+00:00', '2026-12-11 10:11:12-05:00', '2026-12-11 10:11:12.1234567'] as $good) {
            $passedCase('PUT', $img, ['deployed' => $good], 'deployed');
        }
        foreach (['2026-12-11T10:11:12+00:00', '2026-12-11 10:11:12.1234567'] as $good) {
            $wroteCase('PUT', $img, ['deployed' => $good], 'deployed');
        }
    }

    // enum: architectures.archIsAccess is both, host or image.
    $refusedCase('POST', $prefix . 'architecture', ['name' => 'a', 'access' => 'nobody'], 'access');
    $passedCase('POST', $prefix . 'architecture', ['name' => 'a', 'access' => 'host'], 'access');
    $passedCase('POST', $prefix . 'architecture', ['name' => 'a', 'access' => 'HOST'], 'access');
    $passedCase('POST', $prefix . 'architecture', ['name' => 'a', 'access' => ''], 'access');

    // text: osDescription holds 65535 bytes; 65536 is refused. Bytes, not
    // characters: 32768 two-byte characters are 65536 bytes.
    $refusedCase('POST', $prefix . 'os', ['name' => 'o', 'description' => str_repeat('a', 65536)], 'description');
    $refusedCase('POST', $prefix . 'os', ['name' => 'o', 'description' => str_repeat("\u{e9}", 32768)], 'description');
    $passedCase('POST', $prefix . 'os', ['name' => 'o', 'description' => str_repeat('a', 65535)], 'description');
    $passedCase('POST', $prefix . 'os', ['name' => 'o', 'description' => str_repeat("\u{e9}", 32767)], 'description');

    // The checked value is the one set() leaves. A password is hashed (an
    // emoji in it is not a 4-byte problem), a 10-digit epoch becomes a date.
    $wroteCase('POST', $prefix . 'user', ['name' => 'newuser', 'password' => "p\u{1F600}ssword1"], 'password');
    // Task::set() reads 10 digits as an epoch and formats a date from it
    // (niceDate() takes only the ones PHP parses as a date, such as this).
    // Unversioned only: a naive datetime is 422 on /api/v1 (ADR 0050
    // section 9).
    if (!$ver) {
        foreach (['scheduledStartTime', 'checkInTime'] as $key) {
            $wroteCase('PUT', $prefix . 'task/1', [$key => '1234567890'], $key);
        }
        $wroteCase('PUT', $prefix . 'task/1', ['scheduledStartTime' => '2026-12-11 10:00:00'], 'scheduledStartTime');
    }
    // 10 digits that PHP cannot read as a date make set() throw, as on
    // dev-branch (#2711); the type check does not answer for them.
    // save() turns a truthy submenu into 1; the integer check sees that.
    foreach (['on', 'true', 'yes', '1', 1, true] as $on) {
        $wroteCase('POST', $prefix . 'pxemenuoptions', ['name' => 'm', 'submenu' => $on], 'submenu');
    }
    // MySQL's other date spellings: any punctuation, and YYMMDD[hhmmss].
    // (Unversioned only, as above: /api/v1 takes RFC 3339 with a zone.)
    if (!$ver) {
        foreach (['261211101112', '261211', '2026_12_11', '2026^12^11 10:11:12', '2612111011', '2026:12:11', '12:00:00', '2026-12-11 10.11.12', '20261211T101112', '999-01-01'] as $good) {
            $passedCase('PUT', $img, ['deployed' => $good], 'deployed');
        }
    }
    // A key save() drops or rewrites is not judged as sent: RegProfile never
    // writes menuID (nor nextNumber on an edit). A create: the fake database
    // has no row to edit.
    $passedCase('POST', $prefix . 'regprofile', ['name' => 'r', 'menuID' => '99999999'], 'menuID');
    // save() replaces createdTime, so a bad one is not refused.
    // (Unversioned only: /api/v1 refuses a datetime with no zone, 422.)
    if (!$ver) {
        $wroteCase('PUT', $img, ['createdTime' => 'not a date'], 'createdTime');
    }

    // A table the manifest does not carry (a plugin table): the character
    // set comes from information_schema, with the column's definition.
    foreach (['utf8mb3' => true, 'utf8mb4' => false] as $set => $refusesEmoji) {
        $r = apiRouteRun(__FILE__, 'GET', $prefix . 'image', '', true, ['SNAP_PROBE_CHARSET' => '1', 'SNAP_PLUGIN_CHARSET' => $set]);
        $t->check("a plugin column in $set reports CHARSET=$set (got '" . trim($r['body']) . "')", false !== strpos($r['body'], "CHARSET=$set\n"));
        $t->check(
            "an emoji in a plugin column in $set is " . ($refusesEmoji ? 'refused' : 'accepted') . " (got '" . trim($r['body']) . "')",
            $refusesEmoji
                ? false !== strpos($r['body'], 'PROBLEM=pname contains a character')
                : false !== strpos($r['body'], "PROBLEM=\n")
        );
    }

    // (e) a sealed column grew to text (#3156), but the API keeps the limit
    // of the plain value it held before: 250 characters. The manifest types
    // these columns text, so this is the StoredSecret::plainLimit() fallback.
    foreach (
        [
            ['host', 'ADPass'],
            ['storagenode', 'pass'],
            ['storagenode', 'key'],
        ] as $sealed
    ) {
        list($node, $field) = $sealed;
        $r = $run('PUT', $prefix . $node . '/1', [$field => str_repeat('a', 251)]);
        $t->check("PUT {$prefix}$node/1 $field of 251 is $refused (got {$r['status']} {$r['body']})", $refused === $r['status']);
        $t->check("... and the message names $field and 250 (got {$r['body']})", false !== strpos($r['body'], "$field is longer than 250"));
        if ($ver) {
            $t->check("... on the field $field (got '" . $fieldOf($r) . "')", $field === $fieldOf($r));
        }
        $passedCase('PUT', $prefix . $node . '/1', [$field => str_repeat('a', 250)], $field);
    }
}

$t->finish();
