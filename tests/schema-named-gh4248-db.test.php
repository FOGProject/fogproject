<?php
/**
 * The step gh4248-image-store-records (#4248, ADR 0076): the table imageStores,
 * and the column of imageStorePlaces that attaches a folder to one.
 *
 *  - an update gets the table, the column with its key and the foreign key,
 *    keeps its rows, and writes none;
 *  - a new install ends with the same two tables;
 *  - a second run changes nothing;
 *  - a folder stays, without a store, when its store row is deleted;
 *  - an ID has one store, and a storage node cannot read either table.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: namedDbOpen() names it with getmypid().
 *
 * Usage: php tests/schema-named-gh4248-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image store records schema: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/named-schema-db.php';
FogTestHarness::boot('schema-named-gh4248-db');
$pdo = namedDbOpen();
$t = new FogChecks();

$steps = array_column(\FOG\Items\Schema::namedSteps(), null, 'id');
$step = $steps['gh4248-image-store-records'] ?? null;
if (!$t->check('the step is registered', null !== $step)) {
    $t->finish();
}
$t->check('it needs the step that makes imageStorePlaces', ['gh4177-image-stores'] === $step['requires']);
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
$run = static function (string $id) use ($steps, $sink, $execute): string {
    \FOG\Db\DatabaseManager::forgetTableColumns();
    $statements = $steps[$id]['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$execute($statement, $id, $statements)) {
            return 'error: ' . $sink->first();
        }
    }
    return '';
};
$state = static function () use ($pdo): array {
    $state = namedTableStates($pdo, (string)$pdo->query('SELECT DATABASE()')->fetchColumn());
    ksort($state);
    return $state;
};
/** The foreign keys of imageStorePlaces: the column => [the parent, its column, the action]. */
$keys = static function () use ($pdo): array {
    return $pdo->query(
        'SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k'
        . ' JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME'
        . " WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'imageStorePlaces'"
        . ' ORDER BY k.COLUMN_NAME'
    )->fetchAll(\PDO::FETCH_NUM);
};
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables'];
$pdo->exec(portableCreate($pdo, $manifest['nfsGroupMembers']['create']));
$node = ['ispNodeID', 'nfsGroupMembers', 'ngmID', 'CASCADE'];
$store = ['ispAttachedStoreID', 'imageStores', 'istID', 'SET NULL'];
/** As information_schema gives it: MySQL 8.0 can spell a parent column in lower case. */
$isSame = static function (array $want, array $have): bool {
    return array_map('strtolower', array_merge([], ...$want)) === array_map('strtolower', array_merge([], ...$have));
};
/** The lines of a table, in one order: a server prints the foreign keys as they were added. */
$lines = static function (string $state): array {
    $lines = preg_split('/,?\n/', $state);
    sort($lines);
    return $lines;
};

// ---- a new install ------------------------------------------------------------------------
$error = $run('gh4177-image-stores') . $run('gh4248-image-store-records');
$new = $state();
$t->check("a new install has the table, the column and both foreign keys ($error)", '' === $error && isset($new['imageStores'])
    && $isSame([$store, $node], $keys()));

// ---- an update ----------------------------------------------------------------------------
$pdo->exec('DROP TABLE `imageStorePlaces`, `imageStores`');
$pdo->exec(portableCreate($pdo, str_replace(
    [', `ispAttachedStoreID` int(11) DEFAULT NULL', ', KEY `ispAttachedStoreID` (`ispAttachedStoreID`)'],
    '',
    $manifest['imageStorePlaces']['create']
)));
$t->check('the old table has no such column', 0 === \FOG\Db\DatabaseManager::getColumns('imageStorePlaces', 'ispAttachedStoreID'));
// The step applies its own foreign key only. The one of the node is for its own step.
$error = $run('gh4248-image-store-records');
$t->check("the step adds its own foreign key only ($error)", '' === $error && $isSame([$store], $keys()));
$error = $run('gh4177-image-stores');
$have = $state();
$t->check("an update ends with the tables of a new install ($error)", '' === $error && $isSame([$store, $node], $keys())
    && array_map($lines, $new) === array_map($lines, $have));

// The reconciler added the column, without its key, before the step ran.
$pdo->exec('ALTER TABLE `imageStorePlaces` DROP FOREIGN KEY `fk_imageStorePlaces_ispAttachedStoreID`, DROP KEY `ispAttachedStoreID`');
$error = $run('gh4248-image-store-records');
$t->check("a column that is there without its key gets the key ($error)", '' === $error && array_map($lines, $new) === array_map($lines, $state()));

// ---- an update with rows, and a second run ------------------------------------------------
$pdo->exec('ALTER TABLE `imageStorePlaces` DROP FOREIGN KEY `fk_imageStorePlaces_ispAttachedStoreID`, DROP COLUMN `ispAttachedStoreID`');
$pdo->exec('DROP TABLE `imageStores`');
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`) VALUES (1, 'node1')");
$id = str_repeat('a', 32);
$pdo->exec("INSERT INTO `imageStorePlaces` (`ispID`, `ispNodeID`, `ispPath`, `ispPathDigest`, `ispStoreID`, `ispCheckedTime`) VALUES"
    . " (1, 1, '/images', 'x', '$id', NOW()), (2, 1, '/mnt', 'y', '$id', NOW())");
$rows = static function () use ($pdo): array {
    return $pdo->query('SELECT `ispID`, `ispPath`, `ispAttachedStoreID` FROM `imageStorePlaces` ORDER BY `ispID`')->fetchAll(\PDO::FETCH_NUM);
};
$error = $run('gh4248-image-store-records');
$got = $rows();
$t->check("the folders on record stay, with no store, and no store is made ($error): " . json_encode($got), '' === $error
    && [['1', '/images', null], ['2', '/mnt', null]] === array_map(static function (array $row): array {
        return [(string)$row[0], $row[1], $row[2]];
    }, $got) && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageStores`')->fetchColumn());
$pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (7, 'node1: /images', '$id', NOW())");
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 7 WHERE `ispID` = 1');
$once = $state();
$error = $run('gh4248-image-store-records');
$t->check("a second run changes nothing ($error)", '' === $error && $once === $state());

// ---- what the database refuses, and does by itself ------------------------------------------
$refuses = static function (string $sql) use ($pdo): bool {
    try {
        $pdo->exec($sql);
    } catch (\PDOException $e) {
        return true;
    }
    return false;
};
$t->check('an ID has one store', $refuses("INSERT INTO `imageStores` (`istName`, `istStoreID`, `istCreatedTime`) VALUES ('two', '$id', NOW())"));
$t->check('a folder is never attached to a store that is not there', $refuses('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 8 WHERE `ispID` = 2'));
$pdo->exec('DELETE FROM `imageStores` WHERE `istID` = 7');
$got = $rows();
$t->check('a deleted store row clears the attachment, and the folder stays: ' . json_encode($got), 2 === count($got) && [null, null] === array_column($got, 2));
// Read through reflection, so the list is a plain array to the analyzer.
$readable = (array)(new \ReflectionClass(\FOG\Db\NodeReadSchema::class))->getConstants()['TABLES'];
$t->check('a storage node cannot read either table', isset($readable['nfsGroupMembers']) && [] === array_intersect_key(
    $readable,
    ['imageStores' => 1, 'imageStorePlaces' => 1]
));

$t->finish();
