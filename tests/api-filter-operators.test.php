<?php
/**
 * Filter operators on the list and count routes (API phase 2, slice S2):
 * field[gt]=, [gte], [lt], [lte], [ne], [like] in ?filter= and in the
 * /list/<whereItems> path form.
 *
 * Every case runs the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php) against the fake database. The child writes
 * the SQL it ran and every value it bound to a file the parent reads, so the
 * checks see the real statement text and the real bindings.
 *
 * WHAT IS PINNED:
 *
 *  - Each operator compiles to `table`.`column` <op> :binding_N, and the value
 *    reaches the database as a binding. The value never appears in any SQL
 *    text.
 *  - The row query and the filtered count carry the clause and the binding.
 *    The total count carries neither.
 *  - Two operators on one key AND together (a date window).
 *  - The path form and ?filter= give the same SQL.
 *  - A date column takes only Y-m-d or Y-m-d H:i:s. Other columns take any
 *    non-empty text.
 *  - An unknown operator, an empty value, an array value or a bad date is 400
 *    validation.invalid, and 422 on /api/v1, before any SQL on the class.
 *  - A secret field is refused with an operator, as without one.
 *  - Plain equality and a comma list keep their shape.
 *  - names and ids refuse an operator map. count accepts it.
 *
 * Usage: php tests/api-filter-operators.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The SQL the request ran and what it bound, for the parent.
    register_shutdown_function(
        static function () {
            $file = (string)getenv('API_FO_SQL_LOG');
            if ('' === $file) {
                return;
            }
            $db = FogTestHarness::getStatic('FOGBase', 'DB');
            file_put_contents(
                $file,
                json_encode(['pdo' => $db->pdo->log, 'db' => $db->log, 'bind' => $db->pdo->bindLog])
            );
        }
    );
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the filter operator cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$script = __FILE__;
/**
 * One request, with the SQL and the bindings.
 *
 * @param string $uri The request URI.
 *
 * @return array apiRouteRun() answer plus json, sql (list) and bind (list).
 */
$run = static function ($uri) use ($script) {
    $log = tempnam(sys_get_temp_dir(), 'fog-filterops-');
    $r = apiRouteRun($script, 'GET', $uri, '', true, ['API_FO_SQL_LOG' => $log]);
    $raw = json_decode((string)@file_get_contents($log), true);
    @unlink($log);
    $r['json'] = json_decode($r['body'], true);
    $r['sql'] = array_merge((array)($raw['pdo'] ?? []), (array)($raw['db'] ?? []));
    $r['bind'] = (array)($raw['bind'] ?? []);
    return $r;
};
/**
 * The first statement matching a pattern, or ''.
 *
 * @param array  $r  A $run() answer.
 * @param string $re The pattern.
 *
 * @return string
 */
$find = static function (array $r, $re) {
    foreach ($r['sql'] as $s) {
        if (1 === preg_match($re, (string)$s)) {
            return (string)$s;
        }
    }
    return '';
};
$rowSql = static function (array $r) use ($find) {
    return $find($r, '/FROM\s+`hosts`.*ORDER BY/s');
};
$filteredSql = static function (array $r) use ($find) {
    return $find($r, '/^SELECT COUNT\(`hostID`\)\s+FROM `hosts`.*\bWHERE\b/s');
};
/**
 * The values bound to one statement, by key.
 *
 * @param array  $r    A $run() answer.
 * @param string $sql  The statement text.
 *
 * @return array key => value
 */
$bound = static function (array $r, $sql) {
    $out = [];
    foreach ($r['bind'] as $b) {
        if ($b['sql'] === $sql) {
            $out[$b['key']] = $b['val'];
        }
    }
    return $out;
};
/**
 * Whether any logged statement contains a text.
 *
 * @param array  $r    A $run() answer.
 * @param string $text The text.
 *
 * @return bool
 */
$anySqlHas = static function (array $r, $text) {
    foreach ($r['sql'] as $s) {
        if (false !== strpos((string)$s, $text)) {
            return true;
        }
    }
    return false;
};
$readsHosts = static function (array $r) {
    foreach ($r['sql'] as $s) {
        if (1 === preg_match('/\bFROM\s+`hosts`/i', (string)$s)) {
            return true;
        }
    }
    return false;
};

// Each operator: SQL with a placeholder, the value bound, never in the text.
$ops = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'ne' => '<>', 'like' => 'LIKE'];
foreach ($ops as $op => $sqlOp) {
    $value = 'zq9' . $op . 'xv';
    $r = $run('/fog/host?filter=' . rawurlencode("name[$op]=$value"));
    $row = $rowSql($r);
    $t->check("$op: answers 200 (got {$r['status']})", 200 === $r['status']);
    $t->check(
        "$op: row query compares `hosts`.`hostName` $sqlOp a placeholder",
        1 === preg_match('/`hosts`\.`hostName` ' . preg_quote($sqlOp, '/') . ' :binding_0\b/', $row)
    );
    $t->check("$op: the value is bound", [':binding_0' => $value] === $bound($r, $row));
    $t->check("$op: the value is in no SQL text", !$anySqlHas($r, $value));
}

// like turns * into %.
$r = $run('/fog/host?filter=' . rawurlencode('name[like]=ab*cd'));
$t->check('like: * becomes % in the bound value', [':binding_0' => 'ab%cd'] === $bound($r, $rowSql($r)));

// #2887: ?filter= is decoded once. A value encoded once inside the string
// reaches the query as written.
$r = $run('/fog/host?filter=' . rawurlencode('name=' . rawurlencode('a&b')));
$t->check('encoded & in a value answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
// A plain equality is written into the SQL text, not bound.
$t->check('encoded & in a value reaches the row query as a&b', false !== strpos($rowSql($r), "`hostName` = 'a&b'"));
$r = $run('/fog/host?filter=' . rawurlencode('name=' . rawurlencode('%41')));
$t->check('encoded %41 in a value answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
// The % is not decoded to A. A % in a value is the filter's own wildcard, so it becomes LIKE.
$t->check('encoded %41 in a value reaches the row query as LIKE %41', false !== strpos($rowSql($r), "`hostName` LIKE '%41'"));

// A date window on hosts.createdTime: two operators AND together.
$from = '2026-01-02 03:04:05';
$to = '2026-02-03';
$window = "createdTime[gte]=$from&createdTime[lt]=$to";
$r = $run('/fog/host?filter=' . rawurlencode($window));
$row = $rowSql($r);
$t->check('date window answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$t->check(
    'date window: gte and lt on hostCreateDate, ANDed',
    1 === preg_match(
        '/`hosts`\.`hostCreateDate` >= :binding_0 AND `hosts`\.`hostCreateDate` < :binding_1/',
        $row
    )
);
$t->check('date window: both values bound', [':binding_0' => $from, ':binding_1' => $to] === $bound($r, $row));
$t->check('date window: no date text in any SQL', !$anySqlHas($r, '2026-01-02') && !$anySqlHas($r, '2026-02-03'));
$filtered = $filteredSql($r);
$t->check('date window: the filtered count has the clause', '' !== $filtered && false !== strpos($filtered, '`hosts`.`hostCreateDate` >= :binding_0'));
$t->check('date window: the filtered count has the bindings', [':binding_0' => $from, ':binding_1' => $to] === $bound($r, $filtered));
$total = $find($r, '/^SELECT COUNT\(`hostID`\)\s+FROM `hosts`(?!.*\bWHERE\b)/s');
$t->check('date window: the total count has no clause and no binding', '' !== $total && [] === $bound($r, $total));

// The path form compiles to the same SQL.
$pathUri = '/fog/host/list/' . rawurlencode($window);
$p = $run($pathUri);
$t->check('path form answers 200 (got ' . $p['status'] . ')', 200 === $p['status']);
$t->check('path form: same row SQL as ?filter=', '' !== $rowSql($p) && $rowSql($p) === $row);
$t->check('path form: same bindings', $bound($p, $rowSql($p)) === $bound($r, $row));

// count shares the operator.
$r = $run('/fog/host/count?filter=' . rawurlencode($window));
$cnt = $filteredSql($r);
$t->check('count answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$t->check('count: the clause is in the count query', false !== strpos($cnt, '`hosts`.`hostCreateDate` >= :binding_0'));
$t->check('count: the values are bound', [':binding_0' => $from, ':binding_1' => $to] === $bound($r, $cnt));

// Bad dates, on a date column only.
foreach (['2026-13-45', '2026-1-2', '2026-01-02T03:04:05', '2026-01-02 03:04', 'yesterday', '2026-02-30'] as $bad) {
    $r = $run('/fog/host?filter=' . rawurlencode("createdTime[gte]=$bad"));
    $t->check(
        "bad date $bad is 400 validation.invalid (got {$r['status']})",
        400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null)
    );
    $t->check("bad date $bad runs no host query", !$readsHosts($r));
}
$r = $run('/fog/api/v1/host?filter=' . rawurlencode('createdTime[gte]=nope'));
$t->check('bad date is 422 on /api/v1 (got ' . $r['status'] . ')', 422 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?filter=' . rawurlencode('deployed[lt]=2026-05-06'));
$t->check('a datetime column takes Y-m-d', 200 === $r['status']);
$r = $run('/fog/host?filter=' . rawurlencode('name[gt]=2026-13-45'));
$t->check('a text column takes any value', 200 === $r['status']);

// Unknown operator, empty value, array value.
$r = $run('/fog/host?filter=' . rawurlencode('name[between]=x'));
$t->check('unknown operator is 400 validation.invalid (got ' . $r['status'] . ')', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$t->check('the error names the key and the operator', false !== strpos((string)($r['json']['error'] ?? ''), 'name') && false !== strpos((string)($r['json']['error'] ?? ''), 'between'));
$t->check('unknown operator runs no host query', !$readsHosts($r));
$r = $run('/fog/api/v1/host?filter=' . rawurlencode('name[between]=x'));
$t->check('unknown operator is 422 on /api/v1', 422 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?filter=' . rawurlencode('name[gt]='));
$t->check('an empty operator value is 400 validation.invalid', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?filter=' . rawurlencode('name[gt][]=a'));
$t->check('an array operator value is 400 validation.invalid', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$t->check('empty and array values run no host query', !$readsHosts($r));

// Secret and unknown keys are refused with an operator, as without one.
$r = $run('/fog/host?filter=' . rawurlencode('ADPass[gt]=a'));
$t->check('a secret field with an operator is 400 (got ' . $r['status'] . ')', 400 === $r['status']);
$t->check('the secret-field refusal runs no host query', !$readsHosts($r));
$r = $run('/fog/host?filter=' . rawurlencode('token[like]=a*'));
$t->check('a second secret field with an operator is 400', 400 === $r['status'] && !$readsHosts($r));
$r = $run('/fog/host?filter=' . rawurlencode('bogus[gt]=a'));
$t->check('an unknown key with an operator is request.unknown_filter', 400 === $r['status'] && 'request.unknown_filter' === ($r['json']['code'] ?? null));

// Plain equality and the comma list keep their shape: values quoted inline,
// no binding from the filter.
$r = $run('/fog/host?filter=' . rawurlencode('name=plainone'));
$row = $rowSql($r);
$t->check('plain equality keeps `hostName` = inline', 1 === preg_match("/WHERE\s+`hostName` = 'plainone'\s/", $row));
$t->check('plain equality binds nothing', [] === $bound($r, $row));
$r = $run('/fog/host?filter=' . rawurlencode('name=plaina,plainb'));
$row = $rowSql($r);
$t->check('a comma list keeps IN (...) inline', 1 === preg_match("/WHERE\s+`hostName` IN \('plaina','plainb'\)\s/", $row));
$t->check('a comma list binds nothing', [] === $bound($r, $row));
$r = $run('/fog/host?filter=' . rawurlencode('name=pla*'));
$t->check('a plain wildcard keeps LIKE inline', 1 === preg_match("/WHERE\s+`hostName` LIKE 'pla%'\s/", $rowSql($r)));
$r = $run('/fog/host?filter=' . rawurlencode('name[]=x1&name[]=x2'));
$t->check('a numeric-key array stays an IN list', 200 === $r['status'] && 1 === preg_match("/`hostName` IN \('x1','x2'\)/", $rowSql($r)));

// An operator beside a plain filter: both apply, the plain one unchanged.
$r = $run('/fog/host?filter=' . rawurlencode('name=plainone&createdTime[gte]=2026-01-02'));
$row = $rowSql($r);
$t->check(
    'plain and operator filters ANDed',
    1 === preg_match("/\(\s*`hostName` = 'plainone'\) AND \(`hosts`\.`hostCreateDate` >= :binding_0\)/", $row)
);

// names and ids cannot bind an operator, so they refuse it.
foreach (['names', 'ids'] as $route) {
    $r = $run("/fog/host/$route?filter=" . rawurlencode('name[gt]=a'));
    $t->check("$route refuses an operator (got {$r['status']})", 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
    $t->check("$route runs no host query on a refusal", !$readsHosts($r));
    $r = $run("/fog/api/v1/host/$route?filter=" . rawurlencode('name[gt]=a'));
    $t->check("$route refusal is 422 on /api/v1", 422 === $r['status']);
}

// The request's ?filter= is taken and checked once. A path filter that holds
// only operator maps used to leave it for _buildSql(), which read it with no
// class and so no key check: a secret-field prefix oracle.
foreach (['count', 'list'] as $route) {
    $r = $run("/fog/host/$route/" . rawurlencode('createdTime[gte]=2000-01-01') . '?filter=' . rawurlencode('sec_tok=ab*'));
    $t->check(
        "host/$route: a secret field in ?filter= beside an operator path is not queried (got {$r['status']})",
        !$anySqlHas($r, 'hostSecToken` LIKE') && !$anySqlHas($r, "'ab%'") && !$anySqlHas($r, 'hostSecToken` =')
    );
}
$r = $run('/fog/host/list/' . rawurlencode('createdTime[gte]=2000-01-01') . '?filter=' . rawurlencode('sec_tok=ab*'));
$t->check('the path operator filter still applies', 1 === preg_match('/`hosts`\.`hostCreateDate` >= :binding_0/', $rowSql($r)));
$r = $run('/fog/setting/list/' . rawurlencode('id[gt]=0') . '?filter=' . rawurlencode('value=guess*'));
$t->check('setting: a value filter beside an operator path is not queried', !$anySqlHas($r, 'guess'));
$r = $run('/fog/host/names/' . rawurlencode('name=zzplain') . '?filter=' . rawurlencode('sec_tok=ab*'));
$t->check('names: a path filter outranks ?filter=, which is never read', !$anySqlHas($r, "'ab%'"));

// _operatorWhere() commits its bindings only with the clause that uses them.
FogTestHarness::boot('api-filter-operators');
FogTestHarness::fakeDb();
$vars = \FOG\Base\FOGCore::getClass('Host', '', true);
$m = new \ReflectionMethod(\FOG\Router\Route::class, '_operatorWhere');
if (PHP_VERSION_ID < 80100) {
    $m->setAccessible(true);
}
/**
 * Calls _operatorWhere() and returns the clause and the bindings it left.
 *
 * @param array $ops The operator map.
 *
 * @return array [clause, bindings]
 */
$operatorWhere = static function (array $ops) use ($m, $vars) {
    // Decoded, so the static analyzer does not read the by-reference
    // argument as the literal empty array.
    $bindings = (array)json_decode('[]', true);
    $args = [$vars, $ops, &$bindings];
    $clause = $m->invokeArgs(null, $args);
    return [$clause, (array)json_decode((string)json_encode($args[2]), true)];
};
list($clause, $left) = $operatorWhere(['name' => ['gt' => 'a'], 'bogus' => ['gt' => 'b']]);
$t->check('an undeclared key makes the clause match nothing', '1=0' === $clause);
$t->check('and leaves no binding behind', 0 === count($left));
list($clause, $left) = $operatorWhere(['name' => ['gt' => 'a']]);
$t->check('a good clause commits its binding', 1 === preg_match('/:binding_0$/', (string)$clause) && 1 === count($left));

$t->finish();
