<?php
/**
 * The limits of the lists in a request that are not lists of ids.
 *
 * Each case is one request through the real router (a php-cgi child) against
 * a scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - POST /{class}/import takes at most RouteImportExport::MAX_IMPORT_ROWS
 *    rows, as JSON or as CSV. One more is a 400 on the unversioned route and a
 *    422 on /api/v1, errors[] names `rows`, and nothing is written;
 *  - the most rows are not refused for their number: they have no name column,
 *    so the text is another one and the test writes no rows;
 *  - an enrollment with a list that is too long is accepted. The server keeps
 *    the first entries and writes one line to the log.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-request-list-limits-db.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';

use FOG\Router\RouteAgent;
use FOG\Router\RouteImportExport;
use FOG\Router\RouteRequest;

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api request list limits: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('api-request-list-limits-db');
FogTestHarness::fakeDb();
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$dump = static function () use ($pdo) {
    $rows = [];
    foreach (['hosts', 'hostMAC', 'pxeMenu'] as $table) {
        $rows[] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($rows);
};

// ---- the rows of an import.
$max = RouteImportExport::MAX_IMPORT_ROWS;
$export = (int)(new \ReflectionClassConstant('FOG\Base\FOGManagerController', 'MAX_ROWS'))->getValue();
$t->check('an import takes what an export can hold', $export > 0 && $max >= $export);
$says = "at most $max rows";
$json = static function ($count) {
    return '{"rows":[' . implode(',', array_fill(0, $count, '{"x":1}')) . ']}';
};
$list = static function ($count) {
    return "\xEF\xBB\xBF[" . implode(',', array_fill(0, $count, '{"x":1}')) . ']';
};
$csv = static function ($count) {
    // A blank line is no row.
    return "x\n\n" . str_repeat("1\n", $count);
};
$cases = [
    ['a JSON document', 'host', 'application/json', $json],
    ['a JSON list after a BOM', 'host', 'application/json', $list],
    ['a CSV', 'pxemenuoptions', 'text/csv', $csv],
];
foreach (['/fog' => 400, '/fog/api/v1' => 422] as $prefix => $status) {
    foreach ($cases as list($what, $class, $type, $body)) {
        $label = "$prefix, $what";
        $before = $dump();
        $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/$class/import", $body($max + 1), ['CONTENT_TYPE' => $type]);
        $text = substr($r['body'], 0, 300);
        $answer = json_decode($r['body'], true) ?: [];
        $t->check("$label: one too many is a $status, got {$r['status']} $text", $status === $r['status']);
        $t->check(
            "$label: errors[] names rows and the limit: $text",
            ['rows'] === array_column($answer['errors'] ?? [], 'field')
            && 'validation.invalid' === ($answer['errors'][0]['code'] ?? '')
            && false !== strpos($answer['errors'][0]['message'] ?? '', $says)
        );
        $t->check("$label: nothing is written", $before === $dump());

        $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/$class/import", $body($max), ['CONTENT_TYPE' => $type]);
        $text = substr($r['body'], 0, 300);
        $t->check(
            "$label: $max rows are read: {$r['status']} $text",
            false === strpos($r['body'], $says) && false !== strpos($r['body'], 'Header is missing the required')
        );
    }
}
// The lines of a CSV are not its rows.
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/pxemenuoptions/import', "x\n\"" . str_repeat("\n", $max + 5) . "\"\n", ['CONTENT_TYPE' => 'text/csv']);
$t->check(
    'a cell with many line breaks is one row: ' . substr($r['body'], 0, 300),
    false === strpos($r['body'], $says) && false !== strpos($r['body'], 'Header is missing the required')
);
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/host/import',
    '{"rows":[{"primac":"02:00:00:00:77:01","name":"imported"}]}',
    ['CONTENT_TYPE' => 'application/json']
);
$t->check(
    'an import still works: ' . $r['status'] . ' ' . substr($r['body'], 0, 300),
    202 === $r['status'] && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostName` = 'imported'")->fetchColumn()
);

// ---- the lists of an enrollment.
$enroll = static function ($name, array $identity, array $features) use ($db, $pdo) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_csr_export(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), $csr);
    $r = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/agent/v1/enroll',
        (string)json_encode([
            'protocol' => 1,
            'csr_pem' => $csr,
            'identity' => $identity,
            'hostname' => $name,
            'os' => 'linux',
            'features' => $features,
        ]),
        ['CONTENT_TYPE' => 'application/json', 'HTTPS' => 'on'],
        false
    );
    $s = $pdo->prepare('SELECT `aeIdentity` FROM `agentEnrollment` WHERE `aeHostname` = ?');
    $s->execute([$name]);

    return [$r['status'] . ' ' . substr($r['body'], 0, 200), json_decode((string)$s->fetchColumn(), true) ?: []];
};
$macs = static function ($byte, $count) {
    return array_map(static function ($i) use ($byte) {
        return sprintf('02:00:00:%02x:%02x:%02x', $byte, $i >> 8, $i & 255);
    }, range(1, $count));
};
$most = RouteAgent::MAX_MACS;
foreach ([[0, 'fits'], [1, 'long']] as list($over, $name)) {
    $sent = $macs($over, $most + $over);
    $warnings = array_map('strval', range(1, RouteAgent::MAX_WARNINGS + $over));
    list($answer, $stored) = $enroll('agent-' . $name, ['macs' => $sent, 'warnings' => $warnings], []);
    $t->check("$name: the enrollment is accepted: $answer", 0 === strpos($answer, '202') && false !== strpos($answer, 'pending'));
    $t->check("$name: the first $most MAC addresses are kept", array_slice($sent, 0, $most) === ($stored['macs'] ?? null));
    $t->check("$name: the first warnings are kept", array_slice($warnings, 0, RouteAgent::MAX_WARNINGS) === ($stored['warnings'] ?? null));
}
foreach ([[0, 'last'], [1, 'after']] as list($over, $name)) {
    $features = array_fill(0, RouteAgent::MAX_FEATURES - 1 + $over, 'other');
    $features[] = \FOG\Agent\MachineIdentity::FEATURE;
    list($answer, $stored) = $enroll('feature-' . $name, ['macs' => $macs(9 + $over, 1)], $features);
    $t->check("feature $name: the enrollment is accepted: $answer", 0 === strpos($answer, '202'));
    $t->check("feature $name: only the first entries are read", (0 === $over) === isset($stored['_directoryIdentity']));
}

// ---- the log. In this process, so that the test can read it.
$log = tempnam(sys_get_temp_dir(), 'fog-list-limits-');
$fault = new \ReflectionMethod('FOG\Base\FOGBase', '_faultLogPath');
$fault->setAccessible(true);
$path = (string)$fault->invoke(null) ?: $log;
ini_set('error_log', $log);
$read = new \ReflectionMethod(RouteAgent::class, '_agentBody');
$read->setAccessible(true);
$lines = static function () use ($path) {
    return substr_count((string)@file_get_contents($path), "only the first " . RouteAgent::MAX_FEATURES . ' entries of features are used');
};
$start = $lines();
RouteRequest::useBody((object)['features' => array_fill(0, RouteAgent::MAX_FEATURES, 'other')]);
$t->check('a list at the limit is whole', RouteAgent::MAX_FEATURES === count($read->invoke(null)['features']));
$t->check('and logs nothing', $start === $lines());
RouteRequest::useBody((object)['features' => array_fill(0, RouteAgent::MAX_FEATURES + 1, 'other'), 'agent_version' => '1']);
$body = $read->invoke(null);
$t->check('a longer list is cut, and the rest of the body stays', RouteAgent::MAX_FEATURES === count($body['features']) && '1' === $body['agent_version']);
$t->check('and logs one line', $start + 1 === $lines());
@unlink($log);

$t->finish();
