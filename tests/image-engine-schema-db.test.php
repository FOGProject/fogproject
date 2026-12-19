<?php
/**
 * The #3029 named update preserves old layout and format data and adds the
 * same engine default used by a fresh database.
 */

use FOG\Db\SchemaReconciler;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require_once __DIR__ . '/lib/portable-create.php';

FogTestHarness::boot('image-engine-schema');
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$fresh = $manifest['tables']['images']['create'];
$column = ", `imageEngine` varchar(16) NOT NULL DEFAULT 'partclone'";
$engineWidth = static function () use ($pdo): int {
    return (int)$pdo->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'images' "
        . "AND COLUMN_NAME = 'imageEngine'"
    )->fetchColumn();
};
$pdo->exec(portableCreate($pdo, str_replace($column, '', $fresh)));
$t->check('the legacy schema has no engine column', 0 === $engineWidth());
$pdo->exec(
    "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageFormat`) "
    . "VALUES ('legacy', 'legacy', 3, 1, NULL), ('compressed', 'compressed', 1, 1, '6')"
);

$step = array_column(Schema::namedSteps(), null, 'id')['gh3029-image-engine'] ?? null;
if (!$t->check('the named migration is registered', null !== $step)) {
    $t->finish();
}
$statements = $step['run']();
$executor = namedExecutor(new NamedErrorSink());
$t->check('one DDL statement is needed for upgrade', 1 === count($statements));
foreach ($statements as $statement) {
    $t->check('the updater accepts the DDL', $executor($statement, $step['id'], $statements));
}
$t->check('the named upgrade adds a 16-character engine column', 16 === $engineWidth());
$select = 'SELECT `imageTypeID`, `imageFormat`, `imageEngine` FROM `images` ORDER BY `imageID`';
$rows = $pdo->query($select)->fetchAll(\PDO::FETCH_NUM);
$t->check('both existing rows use Partclone', array_column($rows, 2) === ['partclone', 'partclone']);
$t->check('legacy NULL and compression format are preserved', array_column($rows, 1) === [null, '6']);
$t->check('both disk layouts are preserved', array_map('intval', array_column($rows, 0)) === [3, 1]);
$t->check('a repeat produces no DDL', [] === $step['run']());
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageName` = 'legacy'");
$t->check('WIM definitions can be stored', 'wim' === $pdo->query('SELECT `imageEngine` FROM `images` WHERE `imageID` = 1')->fetchColumn());

$expected = ['tables' => ['images' => $manifest['tables']['images']]];
$pdo->exec("ALTER TABLE `images` MODIFY `imageEngine` varchar(9) NOT NULL DEFAULT 'partclone'");
$t->check('the reconciler widens an existing draft column', 1 === count(SchemaReconciler::repairShape($expected)) && 16 === $engineWidth());
$t->check('widening preserves existing engine values', ['wim', 'partclone'] === array_column($pdo->query($select)->fetchAll(\PDO::FETCH_NUM), 2));
$t->check('a repeat widening is a no-op', [] === SchemaReconciler::repairShape($expected));

$pdo->exec('DROP TABLE `images`');
$pdo->exec(portableCreate($pdo, $fresh));
$t->check('a fresh install has a 16-character engine column', 16 === $engineWidth());
$pdo->exec(
    "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`) VALUES ('fresh', 'fresh', 1, 1)"
);
$t->check('a fresh install has the same default', 'partclone' === $pdo->query('SELECT `imageEngine` FROM `images`')->fetchColumn());
$t->finish();
