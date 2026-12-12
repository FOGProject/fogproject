<?php
/**
 * Cursor pagination against a real database (API phase 2, slice S3).
 *
 * tests/api-cursor.test.php pins the SQL text on a fake database, which does
 * not sort or filter. This walks real pages through the real router: 41 `hosts`
 * rows whose building ties (4 values; hostName is unique), walked forward by
 * nextCursor to the end and then backward by prevCursor to the start, for an
 * id sort, a descending sort, and a mixed sort. Every row must appear exactly
 * once, in the order the database itself gives with the same ORDER BY.
 *
 * Needs FOG_TEST_DSN (SKIP without it). Creates its own database per process
 * (tests/lib/api-write-safety-db.php) and drops it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-cursor-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api cursor db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec('DELETE FROM `hosts`');
$insert = $pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`, `hostBuilding`) VALUES (?, ?, ?)');
$ids = range(1, 41);
shuffle($ids);
foreach ($ids as $id) {
    // hostName is unique; the ties are on the 4 buildings.
    $insert->execute([$id, 'h' . (100 - $id), $id % 4]);
}

/**
 * One list request.
 *
 * @param string $query The query string.
 *
 * @return array The decoded body, with status.
 */
$get = static function ($query) use ($db) {
    $r = wsafeRequest(__FILE__, $db, 'GET', '/fog/host?' . $query);
    $j = json_decode($r['body'], true);
    return is_array($j) ? ['status' => $r['status']] + $j : ['status' => $r['status']];
};
/**
 * Walks every page forward from the first, then back from the last.
 *
 * @param string $sort   The sort parameter, or ''.
 * @param int    $length The page size.
 *
 * @return array forward ids, backward ids (in forward order), page count
 */
$walk = static function ($sort, $length) use ($get) {
    $base = ('' === $sort ? '' : 'sort=' . rawurlencode($sort) . '&') . 'length=' . $length . '&cursor=';
    $forward = [];
    $pages = 0;
    $page = $get($base);
    $lastPage = $page;
    while (true) {
        $pages++;
        foreach ((array)($page['data'] ?? []) as $row) {
            $forward[] = (int)$row['id'];
        }
        $lastPage = $page;
        if (!is_string($page['nextCursor'] ?? null) || $pages > 100) {
            break;
        }
        $page = $get($base . rawurlencode($page['nextCursor']));
    }
    // Back from the last page, by prevCursor, to the first.
    $back = [];
    $page = $lastPage;
    $guard = 0;
    while ($guard++ < 100) {
        $back = array_merge(array_map(static function ($row) {
            return (int)$row['id'];
        }, (array)($page['data'] ?? [])), $back);
        if (!is_string($page['prevCursor'] ?? null)) {
            break;
        }
        $page = $get($base . rawurlencode($page['prevCursor']));
    }
    return [$forward, $back, $pages, $lastPage];
};

$cases = [
    ['', 'id ASC', 'ORDER BY `hostID` ASC'],
    ['-building', 'building DESC, id ASC', 'ORDER BY `hostBuilding` DESC, `hostID` ASC'],
    ['building,-id', 'building ASC, id DESC', 'ORDER BY `hostBuilding` ASC, `hostID` DESC'],
    ['-building,name', 'building DESC, name ASC, id ASC', 'ORDER BY `hostBuilding` DESC, `hostName` ASC, `hostID` ASC'],
];
foreach ($cases as list($sort, $label, $orderBy)) {
    $truth = array_map('intval', $pdo->query("SELECT `hostID` FROM `hosts` $orderBy")->fetchAll(\PDO::FETCH_COLUMN));
    foreach ([7, 41, 1] as $length) {
        list($forward, $back, $pages, $last) = $walk($sort, $length);
        $tag = "sort '$sort' length $length";
        $t->check("$tag: forward walk saw every row once, in database order", $forward === $truth);
        $t->check("$tag: backward walk from the last page saw every row once, in order", $back === $truth);
        $t->check("$tag: page count is ceil(41 / length)", (int)ceil(41 / $length) === $pages);
        $t->check("$tag: the last page has no nextCursor", array_key_exists('nextCursor', $last) && null === $last['nextCursor']);
        $t->check("$tag: recordsFiltered is 41 on the last page", 41 === ($last['recordsFiltered'] ?? null));
    }
}

// The first page has no prevCursor; a middle page has both.
$first = $get('length=10&cursor=');
$t->check('the first page has no prevCursor', array_key_exists('prevCursor', $first) && null === $first['prevCursor']);
$mid = $get('length=10&cursor=' . rawurlencode((string)$first['nextCursor']));
$t->check('a middle page has both cursors', is_string($mid['prevCursor'] ?? null) && is_string($mid['nextCursor'] ?? null));
$t->check('a middle page has recordsFiltered of the whole filter', 41 === ($mid['recordsFiltered'] ?? null));
$t->check('a cursor page of 10 holds 10', 10 === count((array)$mid['data']));

// A filter narrows the walk, and recordsFiltered counts the filter.
$filtered = $get('length=5&cursor=&filter=' . rawurlencode('building=1'));
$expected = (int)$pdo->query('SELECT COUNT(*) FROM `hosts` WHERE `hostBuilding` = 1')->fetchColumn();
$t->check('a filtered cursor page reports the filtered count', $expected === ($filtered['recordsFiltered'] ?? null));
$second = $get('length=5&filter=' . rawurlencode('building=1') . '&cursor=' . rawurlencode((string)$filtered['nextCursor']));
$t->check('a filtered second page keeps the same recordsFiltered', $expected === ($second['recordsFiltered'] ?? null));

// A TEXT key is refused, so a long value never reaches a cursor.
$r = $get('sort=description&cursor=');
$t->check('a longtext sort key is refused with validation.invalid naming the key', 400 === $r['status'] && 'validation.invalid' === ($r['code'] ?? null) && false !== strpos((string)($r['error'] ?? ''), 'description'));

// Offset paging is untouched.
$offset = $get('length=7&start=14');
$t->check('offset paging still works', 200 === $offset['status'] && 7 === count((array)$offset['data']) && !array_key_exists('nextCursor', $offset));

$t->finish();
