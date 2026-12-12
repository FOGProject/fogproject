<?php
/**
 * Cursor (keyset) pagination on the list route (API phase 2, slice S3).
 *
 * Every case runs the real Route constructor in a php-cgi child
 * (tests/lib/api-route-cgi.php) against the fake database. The child writes
 * the SQL it ran and every value it bound, so the checks read the real
 * statements and bindings. The fake database does not sort or filter, so the
 * ORDER BY and WHERE text is what is pinned here; tests/api-cursor-db.test.php
 * walks real pages on a real server.
 *
 * WHAT IS PINNED:
 *
 *  - The cursor round-trips: base64url, no padding, JSON {v, s, k, d}.
 *  - Every malformed cursor, a sort spec that differs from the request's, a
 *    sort key that can be NULL, and start beside cursor are 400
 *    validation.invalid (422 on /api/v1), before any query on the class.
 *  - The keyset clause for ascending, descending, mixed and id-only sorts is
 *    the expanded row comparison, agrees with the ORDER BY, and carries its
 *    values in bindings only.
 *  - The keyset clause narrows the row query only: the filtered count and the
 *    total count do not carry it or its bindings.
 *  - A previous page (d=p) flips the ORDER BY and the comparison, and the rows
 *    come back in the requested order.
 *  - nextCursor and prevCursor, nextUrl and prevUrl in cursor mode; offset
 *    mode adds no key to the envelope.
 *
 * Usage: php tests/api-cursor.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    register_shutdown_function(
        static function () {
            $file = (string)getenv('API_CU_SQL_LOG');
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
    FogTestHarness::failIfCiLacksCgi('the cursor cases did not run');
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
    $log = tempnam(sys_get_temp_dir(), 'fog-cursor-');
    $r = apiRouteRun($script, 'GET', $uri, '', true, ['API_CU_SQL_LOG' => $log]);
    $raw = json_decode((string)@file_get_contents($log), true);
    @unlink($log);
    $r['json'] = json_decode($r['body'], true);
    $r['sql'] = array_merge((array)($raw['pdo'] ?? []), (array)($raw['db'] ?? []));
    $r['bind'] = (array)($raw['bind'] ?? []);
    return $r;
};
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
$bound = static function (array $r, $sql) {
    $out = [];
    foreach ($r['bind'] as $b) {
        if ($b['sql'] === $sql) {
            $out[$b['key']] = $b['val'];
        }
    }
    return $out;
};
$readsHosts = static function (array $r) {
    foreach ($r['sql'] as $s) {
        if (1 === preg_match('/\bFROM\s+`hosts`/i', (string)$s)) {
            return true;
        }
    }
    return false;
};
$b64 = static function ($raw) {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
};
$cursor = static function ($spec, array $k, $d = 'n') use ($b64) {
    return $b64(json_encode(['v' => 1, 's' => $spec, 'k' => $k, 'd' => $d]));
};
$ids = static function (array $r) {
    return array_map(static function ($row) {
        return (int)$row['id'];
    }, (array)($r['json']['data'] ?? []));
};
$orderOf = static function ($sql) {
    return 1 === preg_match('/(ORDER BY[^\n]*)/', $sql, $m) ? $m[1] : '';
};

// First page and the round trip.
$r = $run('/fog/host?cursor=&length=2');
$t->check('first page answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$row = $rowSql($r);
$t->check('first page orders by the id', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostID` ASC'));
$t->check('first page asks for one row more than the page size', 1 === preg_match('/LIMIT 0, 3\b/', $row));
$t->check('first page has no keyset clause', 1 !== preg_match('/WHERE/', $row));
$t->check('first page prevCursor is null', array_key_exists('prevCursor', $r['json']) && null === $r['json']['prevCursor']);
$next = $r['json']['nextCursor'] ?? null;
$t->check('first page has a nextCursor (3 rows came back for 2)', is_string($next) && '' !== $next);
$t->check('the page holds the page size, not the extra row', 2 === count((array)$r['json']['data']));
$t->check('firstUrl and lastUrl are null', null === $r['json']['firstUrl'] && null === $r['json']['lastUrl']);
$t->check('prevUrl is null on the first page', null === $r['json']['prevUrl']);
$t->check(
    'nextUrl carries the cursor, the length and no start',
    is_string($r['json']['nextUrl'] ?? null)
    && false !== strpos($r['json']['nextUrl'], 'cursor=' . $next)
    && false !== strpos($r['json']['nextUrl'], 'length=2')
    && false === strpos($r['json']['nextUrl'], 'start=')
);
$t->check('the Link header carries rel="next"', false !== strpos((string)($r['headers']['link'] ?? ''), 'rel="next"'));
$decoded = json_decode((string)base64_decode(strtr((string)$next, '-_', '+/'), true), true);
$t->check(
    'the cursor is {v:1, s, k:[id], d:n} of the last row',
    1 === ($decoded['v'] ?? null) && 'id' === ($decoded['s'] ?? null) && 'n' === ($decoded['d'] ?? null)
    && 1 === count((array)($decoded['k'] ?? [])) && 2 === (int)$decoded['k'][0]
);
$t->check('the cursor has no base64 padding and only the url alphabet', 1 === preg_match('/^[A-Za-z0-9_-]+$/', (string)$next));

// The next page: keyset clause, bound.
$r = $run('/fog/host?length=2&cursor=' . $next);
$row = $rowSql($r);
$t->check('cursor page answers 200 (got ' . $r['status'] . ')', 200 === $r['status']);
$t->check(
    'ascending keyset: id > placeholder, in the row query',
    1 === preg_match('/WHERE \(`hosts`\.`hostID` > :binding_0\)/', $row)
);
$t->check('the keyset value is bound', [':binding_0' => '2'] === $bound($r, $row));
$t->check('the cursor page orders by the id', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostID` ASC'));
$filtered = $filteredSql($r);
$t->check('the filtered count has no keyset clause', '' === $filtered);
$cnt = $find($r, '/^SELECT COUNT\(`hostID`\)/');
$t->check('the counts carry no keyset binding', [] === $bound($r, $cnt));
$t->check('a cursor page has a prevCursor', is_string($r['json']['prevCursor'] ?? null));
$prevDecoded = json_decode((string)base64_decode(strtr((string)$r['json']['prevCursor'], '-_', '+/'), true), true);
$t->check('the prevCursor is the first row with d=p', 'p' === ($prevDecoded['d'] ?? null) && 1 === (int)($prevDecoded['k'][0] ?? 0));
$t->check('recordsFiltered is the count of the whole filter', 3 === ($r['json']['recordsFiltered'] ?? null));

// With a filter, the filtered count keeps the filter and not the keyset.
$r = $run('/fog/host?length=2&cursor=' . $next . '&filter=' . rawurlencode('createdTime[gte]=2026-01-02'));
$filtered = $filteredSql($r);
$t->check(
    'filter plus cursor: the filtered count has the filter and not the keyset',
    '' !== $filtered && false !== strpos($filtered, '`hostCreateDate` >= :binding_0') && false === strpos($filtered, '`hostID` >')
);
$t->check('the filtered count binds the filter only', [':binding_0' => '2026-01-02'] === $bound($r, $filtered));
$row = $rowSql($r);
$t->check(
    'the row query has the filter and the keyset, with distinct bindings',
    1 === preg_match('/>= :binding_0 AND \(`hosts`\.`hostID` > :binding_1\)/', $row)
    && [':binding_0' => '2026-01-02', ':binding_1' => '2'] === $bound($r, $row)
);

// Descending, mixed and id-only sorts.
$r = $run('/fog/host?length=2&sort=-createdTime&cursor=');
$row = $rowSql($r);
$t->check(
    'desc sort: ORDER BY the key DESC, then the id',
    false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostCreateDate` DESC, `hosts`.`hostID` ASC')
);
$next = (string)($r['json']['nextCursor'] ?? '');
$decoded = json_decode((string)base64_decode(strtr($next, '-_', '+/'), true), true);
$t->check('desc sort: the spec is -createdTime,id and k has two values', '-createdTime,id' === ($decoded['s'] ?? null) && 2 === count((array)($decoded['k'] ?? [])));
$t->check('desc sort: k holds the raw column value, not a formatted one', 'hostCreateDate-2' === ($decoded['k'][0] ?? null));
$r = $run('/fog/host?length=2&sort=-createdTime&cursor=' . $next);
$row = $rowSql($r);
$t->check(
    'desc keyset: (a < v0) OR (a = v1 AND id > v2)',
    1 === preg_match(
        '/WHERE \(\(`hosts`\.`hostCreateDate` < :binding_0\) OR \(`hosts`\.`hostCreateDate` = :binding_1 AND `hosts`\.`hostID` > :binding_2\)\)/',
        $row
    )
);
$t->check(
    'desc keyset: three bindings, values not in the SQL',
    [':binding_0' => 'hostCreateDate-2', ':binding_1' => 'hostCreateDate-2', ':binding_2' => '2'] === $bound($r, $row)
    && false === strpos($row, 'hostCreateDate-2')
);
$cur = $cursor('name,-id', ['zz9name', 7]);
$r = $run('/fog/host?length=2&sort=name,-id&cursor=' . $cur);
$row = $rowSql($r);
$t->check('mixed sort: ORDER BY name ASC, id DESC', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostName` ASC, `hosts`.`hostID` DESC'));
$t->check('mixed sort: the id appears once in the ORDER BY', 1 === substr_count($orderOf($row), 'hostID'));
$t->check(
    'mixed keyset: (name > v0) OR (name = v1 AND id < v2)',
    1 === preg_match(
        '/WHERE \(\(`hosts`\.`hostName` > :binding_0\) OR \(`hosts`\.`hostName` = :binding_1 AND `hosts`\.`hostID` < :binding_2\)\)/',
        $row
    )
);
$t->check('mixed keyset: the value is bound and not in the SQL', false === strpos($row, 'zz9name') && 'zz9name' === ($bound($r, $row)[':binding_0'] ?? null));
$r = $run('/fog/host?length=2&sort=-id&cursor=' . $cursor('-id', [9]));
$row = $rowSql($r);
$t->check('id-only desc: ORDER BY id DESC and id < v', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostID` DESC') && 1 === preg_match('/WHERE \(`hosts`\.`hostID` < :binding_0\)/', $row));
$r = $run('/fog/host?length=2&sort=id,name&cursor=' . $cursor('id', [9]));
$t->check('keys after the id are dropped from the sort', 200 === $r['status'] && 1 === preg_match('/WHERE \(`hosts`\.`hostID` > :binding_0\)/', $rowSql($r)));

// A previous page flips the order and the comparison, and reverses the rows.
$r = $run('/fog/host?cursor=' . $cursor('id', [5], 'p'));
$row = $rowSql($r);
$t->check('d=p: ORDER BY the id DESC', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostID` DESC'));
$t->check('d=p: id < v', 1 === preg_match('/WHERE \(`hosts`\.`hostID` < :binding_0\)/', $row));
// The fake database returns 1, 2, 3 whatever the ORDER BY says, as a reversed
// (DESC) read would hand them over in reverse; the rows come back reversed.
$t->check('d=p: the fetched rows are reversed back', [3, 2, 1] === $ids($r));
$t->check('d=p with no earlier row: prevCursor is null', null === $r['json']['prevCursor']);
$t->check('d=p: nextCursor is set', is_string($r['json']['nextCursor'] ?? null));
$r = $run('/fog/host?length=2&sort=-createdTime&cursor=' . $cursor('-createdTime,id', ['x', 5], 'p'));
$row = $rowSql($r);
$t->check('d=p desc: ORDER BY flips every key', false !== strpos($orderOf($row), 'ORDER BY `hosts`.`hostCreateDate` ASC, `hosts`.`hostID` DESC'));
$t->check(
    'd=p desc: the comparison flips every key',
    1 === preg_match('/\(`hosts`\.`hostCreateDate` > :binding_0\) OR \(`hosts`\.`hostCreateDate` = :binding_1 AND `hosts`\.`hostID` < :binding_2\)/', $row)
);
$t->check('d=p with 3 rows for a page of 2: the extra row is dropped and prevCursor is set', 2 === count((array)$r['json']['data']) && is_string($r['json']['prevCursor'] ?? null));

// Refusals, before any query on the class.
$good = $cursor('id', [3]);
$bad = [
    'not base64url' => 'not!base64',
    'padded' => $good . '=',
    'not JSON' => $b64('not json'),
    'a JSON list' => $b64('[1,2]'),
    'a JSON string' => $b64('"x"'),
    'wrong version' => $b64(json_encode(['v' => 2, 's' => 'id', 'k' => [3], 'd' => 'n'])),
    'version as text' => $b64(json_encode(['v' => '1', 's' => 'id', 'k' => [3], 'd' => 'n'])),
    'a member missing' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [3]])),
    'an extra member' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [3], 'd' => 'n', 'x' => 1])),
    'wrong direction' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [3], 'd' => 'x'])),
    'k not a list' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => ['a' => 3], 'd' => 'n'])),
    'k too long' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [3, 4], 'd' => 'n'])),
    'k empty' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [], 'd' => 'n'])),
    'k with null' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [null], 'd' => 'n'])),
    'k with a float' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [1.5], 'd' => 'n'])),
    'k with an array' => $b64(json_encode(['v' => 1, 's' => 'id', 'k' => [[3]], 'd' => 'n'])),
    'a sort spec the request does not have' => $cursor('-createdTime,id', ['x', 3]),
    'too long' => str_repeat('A', 3000),
];
foreach ($bad as $label => $value) {
    $r = $run('/fog/host?cursor=' . $value);
    $t->check(
        "cursor $label is 400 validation.invalid (got {$r['status']})",
        400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null)
    );
    $t->check("cursor $label runs no host query", !$readsHosts($r));
}
$r = $run('/fog/api/v1/host?cursor=' . rawurlencode('not!base64'));
$t->check('a bad cursor is 422 on /api/v1', 422 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null));
$r = $run('/fog/host?sort=name&cursor=' . $good);
$t->check('a cursor made for another sort is refused', 400 === $r['status'] && !$readsHosts($r));
$r = $run('/fog/host?sort=-id&cursor=' . $good);
$t->check('a cursor with the same key count but another direction is refused', 400 === $r['status'] && !$readsHosts($r));
$r = $run('/fog/host?sort=name,id&cursor=' . $cursor('description,id', ['x', 3]));
$t->check('a cursor with the same key count but another key is refused', 400 === $r['status'] && !$readsHosts($r));
$r = $run('/fog/host?sort=deployed&cursor=');
$t->check(
    'a sort key that can be NULL is refused, naming the key',
    400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null) && false !== strpos((string)($r['json']['error'] ?? ''), 'deployed')
);
$t->check('a nullable key runs no host query', !$readsHosts($r));
$r = $run('/fog/host?sort=imageID,name&cursor=');
$t->check('a second nullable key is refused too', 400 === $r['status'] && false !== strpos((string)($r['json']['error'] ?? ''), 'imageID'));
$r = $run('/fog/host?sort=description&cursor=');
$t->check(
    'a longtext sort key is refused, naming the key',
    400 === $r['status'] && !$readsHosts($r) && false !== strpos((string)($r['json']['error'] ?? ''), 'description')
);
// One shared cap on the whole cursor: the encoder refuses what the decoder
// would refuse.
FogTestHarness::boot('api-cursor');
FogTestHarness::fakeDb();
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$tooLong = null;
try {
    FogTestHarness::callStatic('Route', '_cursorEncode', ['id', [str_repeat('x', 3500), 1], 'n']);
} catch (\RuntimeException $e) {
    $tooLong = json_decode($e->getMessage(), true);
}
$short = FogTestHarness::callStatic('Route', '_cursorEncode', ['id', [str_repeat('x', 300), 1], 'n']);
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
$t->check('an encoded cursor over the cap is refused with validation.invalid', 'validation.invalid' === ($tooLong['code'] ?? null));
$t->check('a 300 byte key still makes a cursor', is_string($short) && strlen($short) <= 4096);
$r = $run('/fog/host?cursor=' . $cursor('id', [3]) . 'AAAA' . str_repeat('A', 4100));
$t->check('a cursor over the cap is refused on read', 400 === $r['status'] && !$readsHosts($r));
$r = $run('/fog/os?sort=family&cursor=');
$t->check(
    'an enum sort key is refused, naming the key',
    400 === $r['status'] && false !== strpos((string)($r['json']['error'] ?? ''), 'family')
);
$r = $run('/fog/host?sort=name&cursor=');
$t->check('a NOT NULL sort key is allowed', 200 === $r['status']);
$r = $run('/fog/host?cursor=&start=0');
$t->check('start beside cursor is 400 validation.invalid', 400 === $r['status'] && 'validation.invalid' === ($r['json']['code'] ?? null) && !$readsHosts($r));
$r = $run('/fog/api/v1/host?cursor=&start=0');
$t->check('start beside cursor is 422 on /api/v1', 422 === $r['status']);
$r = $run('/fog/host?cursor=&sort=bogus');
$t->check('an unknown sort key beside a cursor is still validation.unknown_field', 400 === $r['status'] && 'validation.unknown_field' === ($r['json']['code'] ?? null));

// Other routes ignore ?cursor=, and offset mode adds no key.
$r = $run('/fog/host/count?cursor=garbage');
$t->check('count ignores cursor', 200 === $r['status']);
$r = $run('/fog/host?length=2&start=0');
$t->check(
    'offset mode has no cursor members',
    200 === $r['status'] && !array_key_exists('nextCursor', $r['json']) && !array_key_exists('prevCursor', $r['json'])
    && is_string($r['json']['nextUrl'] ?? null) && false !== strpos($r['json']['nextUrl'], 'start=2')
);
$r = $run('/fog/host?length=2&sort=name');
$t->check('sort without cursor adds no cursor members', !array_key_exists('nextCursor', $r['json']) && !array_key_exists('prevCursor', $r['json']));

$t->finish();
