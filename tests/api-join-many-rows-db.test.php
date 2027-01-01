<?php
/**
 * PUT /{class}/join writes every row its body names (#3434).
 *
 * It read the rows through the list, so ?length=5 wrote 5 of them and answered
 * 202, and about 2,500 ids ran out of memory. Now it reads the ids alone:
 *
 *   - ?start=, ?length=, ?sort= and ?filter= of the request change nothing;
 *   - the most ids that a request may have (Route::EXPAND_MAX_ITEMS) all
 *     write, with the memory limit of a FOG server, and one more writes none;
 *   - an id named twice is one row.
 *
 * Drives the real router against a real per-run database, on both prefixes.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-join-many-rows-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    ini_set('memory_limit', '128M');
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP join many rows: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the route reads.
$pdo->exec("SET SESSION sql_mode = ''");
$limit = \FOG\Router\Route::EXPAND_MAX_ITEMS;
$ids = range(5001, 5001 + $limit);
foreach (['hosts' => ['hostID', 'hostName'], 'inventory' => ['iID', 'iHostID']] as $table => $columns) {
    foreach (array_chunk($ids, 500) as $chunk) {
        $pdo->exec(sprintf(
            'INSERT INTO `%s` (`%s`) VALUES %s',
            $table,
            implode('`, `', $columns),
            implode(', ', array_map(static function ($id) use ($table) {
                return 'hosts' === $table ? "($id, 'h$id')" : "($id, $id)";
            }, $chunk))
        ));
    }
}
$written = static function ($value) use ($pdo) {
    $row = $pdo->prepare('SELECT COUNT(*) FROM `inventory` WHERE `iOtherTag` = ?');
    $row->execute([$value]);

    return (int)$row->fetchColumn();
};
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $put = static function ($query, array $ids, $value) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, 'PUT', "$prefix/inventory/join$query", json_encode(['ids' => $ids, 'other1' => $value]));
    };
    foreach (['?length=5', '?start=10&length=5', '?sort=-id&length=1', '?filter=id=5001'] as $query) {
        $r = $put($query, array_slice($ids, 0, 60), $prefix . $query);
        $n = $written($prefix . $query);
        $t->check("$prefix/inventory/join$query writes all 60 rows: {$r['status']} wrote $n", 202 === $r['status'] && 60 === $n);
    }
    // The second 5001 is in another chunk. Two saves of one host would clash
    // on the MAC.
    $mac = '/fog' === $prefix ? '00:11:22:33:44:01' : '00:11:22:33:44:02';
    $r = wsafeRequest(__FILE__, $db, 'PUT', "$prefix/host/join", json_encode(['ids' => array_merge([5001], range(90001, 91005), [5001]), 'macs' => [$mac]]));
    $t->check("$prefix an id named twice is one row: {$r['status']} " . substr((string)$r['body'], 0, 200), 202 === $r['status']);
    $r = $put('', array_slice($ids, 0, $limit), $prefix . 'all');
    $n = $written($prefix . 'all');
    $t->check("$prefix $limit ids all write: {$r['status']} wrote $n " . substr((string)$r['body'], 0, 200), 202 === $r['status'] && $limit === $n);
    $r = $put('', $ids, $prefix . 'over');
    $n = $written($prefix . 'over');
    $t->check("$prefix one more writes none: {$r['status']} wrote $n", ('/fog' === $prefix ? 400 : 422) === $r['status'] && 0 === $n);
}

$t->finish();
