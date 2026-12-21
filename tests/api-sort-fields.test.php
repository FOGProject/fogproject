<?php
/**
 * ?sort= and ?fields= on the list route, ?fields= on the single GET, and the
 * validation.unknown_field code (API phase 2, slice S1).
 *
 * Every request case runs the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php) against the fake database, and the child
 * writes the SQL it ran to a file the parent reads. So these checks drive the
 * real caller: the dispatcher, listem()/indiv(), complex()/order() and the
 * printer() emitter. Nothing sets state by hand.
 *
 * WHAT IS PINNED:
 *
 *  - sort=a,-b builds ORDER BY `table`.`column` with the directions, and the
 *    primary key still ends the clause.
 *  - A secret field is unknown to sort and to fields, like to filter. The
 *    valid list in the 400 does not name it.
 *  - An unknown key answers 400 validation.unknown_field, 422 on /api/v1, and
 *    no query for the class runs.
 *  - More than 5 sort keys, or a key twice, answers validation.invalid.
 *  - fields trims list rows and a single entity to the asked keys plus id, and
 *    keeps what expand= added. The list envelope is not touched.
 *  - Reads that are not the dispatched list or single GET (count) ignore both.
 *
 * Usage: php tests/api-sort-fields.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGManagerController;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/read-scope.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The SQL the request ran, for the parent to read after the exit.
    register_shutdown_function(
        static function () {
            $file = (string)getenv('API_SF_SQL_LOG');
            if ('' === $file) {
                return;
            }
            $db = FogTestHarness::getStatic('FOGBase', 'DB');
            file_put_contents(
                $file,
                json_encode(['pdo' => $db->pdo->log, 'db' => $db->log])
            );
        }
    );
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the sort and fields cases did not run');
    $t->skip("no php-cgi binary");
}

// Part 1: order() itself, with no request.
FogTestHarness::boot('api-sort-fields');
$columns = [
    ['db' => 'osID', 'dt' => 'id'],
    ['db' => 'osName', 'dt' => 'name'],
    ['db' => 'osDescription', 'dt' => 'description'],
];
$sort = static function (array $keys) {
    $out = [];
    foreach ($keys as $key) {
        $out[] = ['table' => 'os', 'column' => $key[0], 'dir' => $key[1]];
    }
    return $out;
};
$t->check(
    'order(): sort keys end with the id',
    'ORDER BY `os`.`osName` ASC, `os`.`osDescription` DESC, `osID` ASC'
    === FOGManagerController::order([], $columns, 'name', $sort([['osName', 'ASC'], ['osDescription', 'DESC']]))
);
$t->check(
    'order(): a sort that ends with the id gets no second id',
    'ORDER BY `os`.`osName` ASC, `os`.`osID` DESC'
    === FOGManagerController::order([], $columns, 'name', $sort([['osName', 'ASC'], ['osID', 'DESC']]))
);
$dt = [
    'order' => [['column' => 2, 'dir' => 'desc']],
    'columns' => [
        ['data' => 'id', 'orderable' => 'true'],
        ['data' => 'name', 'orderable' => 'true'],
        ['data' => 'description', 'orderable' => 'true'],
    ],
];
$t->check(
    'order(): a sort replaces the DataTables order',
    'ORDER BY `os`.`osName` ASC, `osID` ASC'
    === FOGManagerController::order($dt, $columns, 'name', $sort([['osName', 'ASC']]))
);
$t->check(
    'order(): no sort leaves the DataTables order as it was',
    'ORDER BY `osDescription` DESC, `osID` ASC' === FOGManagerController::order($dt, $columns, 'name', null)
);
$t->check(
    'order(): a sort key that is not a plain identifier is dropped',
    'ORDER BY `osName` ASC, `osID` ASC'
    === FOGManagerController::order([], $columns, 'name', [['table' => 'os', 'column' => 'x`; DROP', 'dir' => 'ASC']])
);

// Part 2: the real route, in a child per request.
$script = __FILE__;
/**
 * One request, with the SQL it ran.
 *
 * @param string $uri  The request URI.
 * @param array  $env  More child environment.
 *
 * @return array The apiRouteRun() answer plus json and sql (list of text).
 */
$run = static function ($uri, array $env = []) use ($script) {
    $log = tempnam(sys_get_temp_dir(), 'fog-sortfields-sql-');
    $r = apiRouteRun($script, 'GET', $uri, '', true, $env + ['API_SF_SQL_LOG' => $log]);
    $raw = json_decode((string)@file_get_contents($log), true);
    @unlink($log);
    $r['json'] = json_decode($r['body'], true);
    $r['sql'] = array_merge((array)($raw['pdo'] ?? []), (array)($raw['db'] ?? []));
    return $r;
};
/**
 * The row-query statements: the ones that read the os table and order.
 *
 * @param array $r A $run() answer.
 *
 * @return array
 */
$ordered = static function (array $r) {
    return array_values(
        array_filter($r['sql'], static function ($s) {
            return 1 === preg_match('/FROM\s+`os`.*ORDER BY/s', (string)$s);
        })
    );
};
/**
 * Whether any statement reads the class's table.
 *
 * @param array  $r     A $run() answer.
 * @param string $table The table.
 *
 * @return bool
 */
$readsTable = static function (array $r, $table) {
    foreach ($r['sql'] as $s) {
        if (1 === preg_match('/\bFROM\s+`' . preg_quote($table, '/') . '`/i', (string)$s)) {
            return true;
        }
    }
    return false;
};

// sort: the mapped columns, the directions, the id at the end.
$r = $run('/fog/os?sort=name,-description');
$o = $ordered($r);
$t->check('sort list answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$t->check(
    'sort=name,-description orders by the mapped columns and ends with the id',
    1 === count($o) && false !== strpos($o[0], 'ORDER BY `os`.`osName` ASC, `os`.`osDescription` DESC, `osID` ASC')
);
$r = $run('/fog/os?sort=-name');
$o = $ordered($r);
$t->check(
    'a leading minus is DESC',
    1 === count($o) && false !== strpos($o[0], 'ORDER BY `os`.`osName` DESC, `osID` ASC')
);
$r = $run('/fog/os?sort=-id');
$o = $ordered($r);
$t->check(
    'sort=-id orders by the id alone',
    1 === count($o) && false !== strpos($o[0], 'ORDER BY `os`.`osID` DESC') && false === strpos($o[0], '`osID` ASC')
);
$r = $run('/fog/os?sort=name,,');
$o = $ordered($r);
$t->check(
    'empty sort items are ignored',
    200 === $r['status'] && 1 === count($o) && false !== strpos($o[0], 'ORDER BY `os`.`osName` ASC, `osID` ASC')
);
$r = $run('/fog/os');
$o = $ordered($r);
$t->check(
    'no sort keeps the default order',
    1 === count($o) && false !== strpos($o[0], 'ORDER BY `osName` ASC, `osID` ASC') && false === strpos($o[0], '`os`.`osName`')
);

// Unknown and secret keys.
$r = $run('/fog/os?sort=bogus,name');
$t->check('unknown sort key is 400 (got ' . $r['status'] . ')', 400 === $r['status']);
$t->check('unknown sort key code is validation.unknown_field', 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check(
    'the 400 names the key and carries the valid list',
    false !== strpos((string)($r['json']['error'] ?? ''), 'bogus')
    && in_array('name', (array)($r['json']['valid'] ?? []), true)
    && !in_array('bogus', (array)($r['json']['valid'] ?? []), true)
);
$t->check('an unknown sort key runs no query on the class', !$readsTable($r, 'os'));
$r = $run('/fog/api/v1/os?sort=bogus');
$t->check('unknown sort key is 422 on /api/v1 (got ' . $r['status'] . ')', 422 === $r['status']);
$t->check('the 422 keeps the code', 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check('the 422 keeps the valid list', in_array('name', (array)($r['json']['valid'] ?? []), true));

$r = $run('/fog/host?sort=ADPass');
$t->check('a secret host field is unknown to sort', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check(
    'the valid list does not offer a secret field',
    [] !== (array)($r['json']['valid'] ?? [])
    && [] === array_intersect(['ADPass', 'token', 'sec_tok', 'productKey'], (array)$r['json']['valid'])
);
$r = $run('/fog/user?sort=-password');
$t->check('a secret user field is unknown to sort', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check(
    'no user list query ran',
    [] === array_filter($r['sql'], static function ($s) {
        return false !== strpos((string)$s, 'uCreateDate');
    })
);

// Limits.
$r = $run('/fog/host?sort=name,description,ip,building,createdTime,deployed');
$t->check('six sort keys are refused (got ' . $r['status'] . ')', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?sort=name,description,ip,building,createdTime');
$t->check('five sort keys are allowed', 200 === $r['status']);
$r = $run('/fog/host?sort=name,-name');
$t->check('a key twice is refused', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/api/v1/host?sort=name,-name');
$t->check('a key twice is 422 on /api/v1', 422 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?sort=name,description,ip,building,createdTime,deployed,name');
$t->check('too many keys and a duplicate is still one refusal', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));

// count is not a sorted read: it neither validates nor applies the sort.
$r = $run('/fog/os/count?sort=bogus');
$t->check('count ignores sort (got ' . $r['status'] . ')', 200 === $r['status']);

// fields on a list.
$plain = $run('/fog/os');
$rowKeys = array_keys((array)($plain['json']['data'][0] ?? []));
$t->check(
    'baseline: a plain list row carries grid-only keys',
    in_array('DT_RowId', $rowKeys, true) && in_array('mainlink', $rowKeys, true) && in_array('description', $rowKeys, true)
);
$r = $run('/fog/os?fields=name');
$rows = (array)($r['json']['data'] ?? []);
$t->check('fields list answers 200 with rows', 200 === $r['status'] && count($rows) > 0);
$allTrimmed = count($rows) > 0;
foreach ($rows as $row) {
    $keys = array_keys((array)$row);
    sort($keys);
    $allTrimmed = $allTrimmed && ['id', 'name'] === $keys;
}
$t->check('fields=name leaves id and name on every row', $allTrimmed);
$t->check(
    'the list envelope is not trimmed',
    isset($r['json']['recordsTotal'], $r['json']['recordsFiltered'], $r['json']['recordsReturned'])
    && array_key_exists('nextUrl', $r['json'])
    && count($rows) === count((array)($plain['json']['data'] ?? []))
);
$r = $run('/fog/os?fields=,name,description,');
$keys = array_keys((array)($r['json']['data'][0] ?? []));
sort($keys);
$t->check('fields trims empty items and keeps two keys plus id', ['description', 'id', 'name'] === $keys);
$r = $run('/fog/os?fields=id');
$keys = array_keys((array)($r['json']['data'][0] ?? []));
$t->check('fields=id leaves the id alone', ['id'] === $keys);

// fields: unknown and secret keys, refused before any query.
$r = $run('/fog/os?fields=name,bogus');
$t->check('unknown fields key is 400 (got ' . $r['status'] . ')', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check('an unknown fields key runs no query on the class', !$readsTable($r, 'os'));
$t->check('the fields 400 carries the valid list', in_array('name', (array)($r['json']['valid'] ?? []), true));
$r = $run('/fog/api/v1/os?fields=bogus');
$t->check('unknown fields key is 422 on /api/v1', 422 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?fields=ADPass');
$t->check('a secret host field is unknown to fields', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check('fields does not offer a secret field', [] === array_intersect(['ADPass', 'token', 'sec_tok'], (array)($r['json']['valid'] ?? [])));
$r = $run('/fog/user?fields=token,name');
$t->check('a secret user field is unknown to fields', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$r = $run('/fog/os?fields=-name');
$t->check('a minus is not a direction in fields', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));

// fields keeps what expand= added.
// The fake database cannot load a host for expand=, so this one runs in this
// process: the real _listExpandRows() on a host seeded into the relation
// cache, then the real printer(). Route::sendResponse() throws its body while
// a rethrow depth is set, which is how the emitted JSON is read back.
FogTestHarness::fakeDb();
$_SERVER['QUERY_STRING'] = 'fields=name&expand=groups';
fogScopeSet(
    'relCache',
    ['host:1' => (new \FOG\Items\Host())->set('id', 1)->set('name', 'h')]
);
FogTestHarness::callStatic('Route', 'parseExpand');
FogTestHarness::callStatic('RoutePrefixShim', '_armFields', [fogRequestScope(), 'host', 'list']);
$payload = FogTestHarness::callStatic(
    'RouteRead',
    '_listExpandRows',
    [
        fogRequestScope(),
        [
            'recordsTotal' => 1, '_lang' => 'host',
            // The row already has `groups`, as a host row does, and carries
            // the plugin envelope enrichPluginItems() adds.
            'data' => [[
                'id' => 1, 'name' => 'h', 'DT_RowId' => 'row_1', 'ip' => '10.0.0.1',
                'groups' => 'already-here', 'pluginItems' => ['p' => 1],
            ]],
        ],
        'host',
        'host',
    ]
);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$emitted = null;
try {
    Route::printer($payload);
} catch (\RuntimeException $e) {
    $emitted = json_decode($e->getMessage(), true);
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
$keys = array_keys((array)($emitted['data'][0] ?? []));
sort($keys);
$t->check('expand with fields emitted a list', is_array($emitted) && 1 === count((array)($emitted['data'] ?? [])));
$t->check('fields keeps the expanded relation and its companions', in_array('groups', $keys, true) && in_array('groups_total', $keys, true));
$t->check(
    'fields keeps id and the asked key, and drops the rest, when expanded',
    ['groups', 'groups_total', 'groups_truncated', 'id', 'name'] === $keys
);
$t->check('the envelope survives the trim in the emitter', 1 === ($emitted['recordsTotal'] ?? null));
$_SERVER['QUERY_STRING'] = '';

// An error body is never trimmed: fields armed, then a 400 emitted.
$_SERVER['QUERY_STRING'] = 'fields=name';
FogTestHarness::callStatic('RoutePrefixShim', '_armFields', [fogRequestScope(), 'os', 'single']);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$emitted = null;
try {
    Route::printer(['error' => 'x', 'code' => 'request.invalid', 'valid' => ['a']], 400);
} catch (\RuntimeException $e) {
    $emitted = json_decode($e->getMessage(), true);
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
$t->check('an error body keeps its members when fields is armed', 'request.invalid' === ($emitted['code'] ?? null) && isset($emitted['valid']));
$_SERVER['QUERY_STRING'] = '';

// pluginItems is a fields key (the plugin envelope), never a sort or filter key.
$r = $run('/fog/os?fields=name,pluginItems');
$t->check('fields=pluginItems is accepted (got ' . $r['status'] . ')', 200 === $r['status']);
$r = $run('/fog/os?sort=pluginItems');
$t->check('sort=pluginItems is unknown', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$r = $run('/fog/os?filter=' . rawurlencode('pluginItems=x'));
$t->check('filter=pluginItems is unknown', 400 === $r['status'] && 'request.unknown_filter' === ($r['json']['code'] ?? null));
FogTestHarness::fakeDb();
$_SERVER['QUERY_STRING'] = 'fields=name,pluginItems';
FogTestHarness::callStatic('RoutePrefixShim', '_armFields', [fogRequestScope(), 'host', 'list']);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$emitted = null;
try {
    Route::printer(['_lang' => 'host', 'data' => [['id' => 1, 'name' => 'h', 'ip' => 'x', 'pluginItems' => ['p' => 1]]]]);
} catch (\RuntimeException $e) {
    $emitted = json_decode($e->getMessage(), true);
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
$_SERVER['QUERY_STRING'] = '';
$keys = array_keys((array)($emitted['data'][0] ?? []));
sort($keys);
$t->check('fields=name,pluginItems keeps the plugin envelope and drops the rest', ['id', 'name', 'pluginItems'] === $keys);

// fields on a single GET.
$r = $run('/fog/os/1?fields=name', ['SNAP_OS_ROW' => '1']);
$keys = array_keys((array)$r['json']);
sort($keys);
$t->check('single GET with fields answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$t->check('single GET keeps id and the asked key only', ['id', 'name'] === $keys);
$full = $run('/fog/os/1', ['SNAP_OS_ROW' => '1']);
$t->check('baseline: a plain single GET carries more keys', count((array)$full['json']) > 2);
$r = $run('/fog/os/1?fields=bogus', ['SNAP_OS_ROW' => '1']);
$t->check('single GET unknown key is 400', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));
$t->check('single GET unknown key runs no query on the class', !$readsTable($r, 'os') && !array_filter($r['sql'], static function ($s) {
    return false !== strpos((string)$s, 'osID');
}));
$r = $run('/fog/api/v1/os/1?fields=bogus', ['SNAP_OS_ROW' => '1']);
$t->check('single GET unknown key is 422 on /api/v1', 422 === $r['status']);
$r = $run('/fog/host/1?fields=ADPass', ['SNAP_OS_ROW' => '1']);
$t->check('single GET refuses a secret field', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));

$t->finish();
