<?php
/**
 * FOGManagerController::order() ends every ORDER BY with the primary key
 * (phase 4, item D).
 *
 * THE RISK. LIMIT/OFFSET over rows that tie on the sort column is not
 * deterministic: MySQL may return the tied rows in a different order for each
 * page, so a client that pages through a list sees a row twice and another
 * never. Ending the ORDER BY with the unique id makes every order total.
 *
 * Part 1 pins the SQL text, with no database and never skipped. Part 2 pages
 * through rows that all share a few names against a real scratch database and
 * needs FOG_TEST_DSN (that part only is skipped, with a notice, when unset).
 *
 * Usage: FOG_TEST_DSN=... php tests/api-order-tiebreak.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGManagerController;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-order-tiebreak');
$t = new FogChecks();

$columns = [
    ['db' => 'osID', 'dt' => 'id'],
    ['db' => 'osName', 'dt' => 'name'],
    ['db' => 'osDescription', 'dt' => 'description'],
];
$request = static function (array $order) {
    return [
        'order' => $order,
        'columns' => [
            ['data' => 'id', 'orderable' => 'true'],
            ['data' => 'name', 'orderable' => 'true'],
            ['data' => 'description', 'orderable' => 'true'],
        ],
    ];
};

// Default order: the named column, then the id.
$t->check(
    'the default order by name ends with the id',
    'ORDER BY `osName` ASC, `osID` ASC' === FOGManagerController::order([], $columns, 'name')
);
$t->check(
    'the default order by id is not doubled',
    'ORDER BY `osID` ASC' === FOGManagerController::order([], $columns, 'id')
);
$t->check(
    'a default order that names nothing falls back to the id alone',
    'ORDER BY `osID` ASC' === FOGManagerController::order([], $columns, 'nonesuch')
);

// A client order.
$t->check(
    'a client order by name DESC ends with the id ASC',
    'ORDER BY `osName` DESC, `osID` ASC' === FOGManagerController::order($request([['column' => 1, 'dir' => 'desc']]), $columns)
);
$t->check(
    'a client order by id is not doubled',
    'ORDER BY `osID` DESC' === FOGManagerController::order($request([['column' => 0, 'dir' => 'desc']]), $columns)
);
$t->check(
    'a client order by two columns gets one id at the end',
    'ORDER BY `osName` ASC, `osDescription` DESC, `osID` ASC'
    === FOGManagerController::order($request([['column' => 1, 'dir' => 'asc'], ['column' => 2, 'dir' => 'desc']]), $columns)
);
$t->check(
    'a client order whose last key is the id gets nothing more',
    'ORDER BY `osName` ASC, `osID` DESC'
    === FOGManagerController::order($request([['column' => 1, 'dir' => 'asc'], ['column' => 0, 'dir' => 'desc']]), $columns)
);
$t->check(
    'a client order with no usable key falls back to the id',
    'ORDER BY `osID` ASC' === FOGManagerController::order(
        ['order' => [['column' => 0, 'dir' => 'asc']], 'columns' => [['data' => 'x', 'orderable' => 'false']]],
        $columns
    )
);
$t->check(
    'a grid with no id column is left as it was',
    'ORDER BY `osName` ASC' === FOGManagerController::order([], [['db' => 'osName', 'dt' => 'name']], 'name')
);

// Part 2: paging through ties.
if (!getenv('FOG_TEST_DSN')) {
    echo "NOTE api order tiebreak: FOG_TEST_DSN not set, paging walk skipped\n";
    $t->finish();
}
require_once __DIR__ . '/lib/api-write-safety-db.php';
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec('DELETE FROM `os`');
$insert = $pdo->prepare('INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (?, ?, ?)');
// 60 rows, 3 distinct descriptions, inserted out of id order. The walk is a
// smoke test of the result: MariaDB hands ties back in a stable order, so it
// stays green without the tie-breaker (a red-proof showed it). The clause
// checks above are the gate; this proves the clause pages correctly.
$rowCount = 60;
$ids = range(1, $rowCount);
shuffle($ids);
foreach ($ids as $id) {
    // osName is unique, so the ties are on the description.
    $insert->execute([$id, 'name' . $id, 'desc' . ($id % 3)]);
}
foreach (
    [
        'default' => FOGManagerController::order([], $columns, 'description'),
        'client' => FOGManagerController::order($request([['column' => 2, 'dir' => 'desc']]), $columns),
    ] as $label => $orderBy
) {
    $seen = [];
    for ($offset = 0; $offset < $rowCount; $offset += 7) {
        $page = $pdo->query("SELECT `osID` FROM `os` $orderBy LIMIT 7 OFFSET $offset")->fetchAll(\PDO::FETCH_COLUMN);
        $seen = array_merge($seen, $page);
    }
    $t->check(
        "$label order: paging by 7 over $rowCount rows with 3 descriptions shows each row exactly once",
        $rowCount === count($seen) && $rowCount === count(array_unique($seen))
    );
    $whole = $pdo->query("SELECT `osID` FROM `os` $orderBy")->fetchAll(\PDO::FETCH_COLUMN);
    $t->check("$label order: the pages join into the whole list in the same order", $whole == $seen);
}

$t->finish();
