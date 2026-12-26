<?php
/**
 * The #3571 named step adds the four edition columns of a task, and the key on
 * taskWimEditionID.
 *
 *  - an existing task reads 0, 0, 0 and NULL after the step, and no other
 *    column of its row changes;
 *  - the step checks each column and the key on its own: it works on a
 *    database with none, with one and with all of the columns, with and
 *    without the key;
 *  - a second run changes nothing;
 *  - a delete of the edition keeps the task;
 *  - Task reads and writes the columns.
 *
 * Needs FOG_TEST_DSN; skips without it. Its scratch database is per run:
 * efdBoot() names it with getmypid().
 *
 * Usage: php tests/wim-edition-tasks-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Schema;
use FOG\Items\Task;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition task schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

const WTS_KEY = 'fk_tasks_taskWimEditionID';
const WTS_COLUMNS = ['taskWimIndex', 'taskWimAppliedBytes', 'taskWimGeneration', 'taskWimEditionID'];

$pdo = efdBoot('wimeditiontaskstep');
$t = new FogChecks();

$row = static function () use ($pdo) {
    return $pdo->query("SELECT * FROM `tasks` WHERE `taskName` = 'legacy'")->fetch(\PDO::FETCH_ASSOC);
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `tasks`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `tasks`')->fetchAll(\PDO::FETCH_NUM));
};
$keys = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `REFERENCED_TABLE_NAME`, `DELETE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`'
        . " WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `CONSTRAINT_NAME` = '" . WTS_KEY . "'"
    )->fetchAll(\PDO::FETCH_NUM);
};

$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEngine`)'
    . " VALUES (1, 'owner', 'owner', 1, 1, 1, 'wim'), (2, 'edition', 'edition', 1, 1, 1, 'wim')"
);
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (4, 'Complete', 4)");
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttInitrd`, `ttKernelArgs`, `ttKernel`, `ttIsAdvanced`)'
    . " VALUES (1, 'Deploy', 'i', 'fog', 'both', '', 'type=down', '', '0')"
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'h1')");
$pdo->exec(
    'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`)'
    . " VALUES ('legacy', 1, 4, 1, 1)"
);
$step = array_column(Schema::namedSteps(), null, 'id')['gh3571-wim-edition-tasks'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$t->check('it requires the edition step, and nothing else', ['gh3571-wim-editions'] === $step['requires']);
// As the updater runs them: true, or the text of an error.
$run = static function () use ($step) {
    $answers = [];
    foreach ($step['run']() as $callback) {
        $answers[] = $callback();
    }
    return $answers;
};

$drop = static function (array $columns) {
    return 'ALTER TABLE `tasks` ' . implode(
        ', ',
        array_map(static function ($column) {
            return "DROP COLUMN `$column`";
        }, $columns)
    );
};
$cases = [
    'no column and no key' => [$drop(WTS_COLUMNS)],
    'all columns with no key' => [],
    'all columns and the key' => [
        'ALTER TABLE `tasks` ADD CONSTRAINT `' . WTS_KEY . '` FOREIGN KEY (`taskWimEditionID`)'
        . ' REFERENCES `images` (`imageID`) ON DELETE SET NULL'
    ],
];
foreach (WTS_COLUMNS as $column) {
    $cases["only $column"] = [$drop(array_diff(WTS_COLUMNS, [$column]))];
    $cases["all but $column"] = [$drop([$column])];
}
$new = array_flip(WTS_COLUMNS);
foreach ($cases as $case => $statements) {
    if ([] !== $keys()) {
        $pdo->exec('ALTER TABLE `tasks` DROP FOREIGN KEY `' . WTS_KEY . '`');
    }
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
    $before = array_diff_key($row(), $new);
    $answers = $run();
    $t->check("$case: the step works: " . json_encode($answers), [true, true, true, true, true] === $answers);
    $after = $row();
    $t->check(
        "$case: an existing task is no task of an edition: " . json_encode(array_intersect_key($after, $new)),
        [0, 0, 0] === array_map('intval', [$after['taskWimIndex'], $after['taskWimAppliedBytes'], $after['taskWimGeneration']])
            && array_key_exists('taskWimEditionID', $after) && null === $after['taskWimEditionID']
    );
    $t->check("$case: no other column changes", $before === array_diff_key($after, $new));
    $t->check("$case: one key to images, SET NULL: " . json_encode($keys()), [['images', 'SET NULL']] === $keys());
    $once = $shape();
    $t->check("$case: a second run changes nothing", [true, true, true, true, true] === $run() && $once === $shape());
}
$types = [];
foreach ($pdo->query("SHOW COLUMNS FROM `tasks` LIKE 'taskWim%'")->fetchAll(\PDO::FETCH_ASSOC) as $column) {
    // MySQL 8 names no display width.
    $types[$column['Field']] = [preg_replace('/\(\d+\)/', '', strtolower($column['Type'])), $column['Null'], $column['Default']];
}
ksort($types);
$t->check('the four columns have their types and defaults: ' . json_encode($types), [
    'taskWimAppliedBytes' => ['bigint unsigned', 'NO', '0'],
    'taskWimEditionID' => ['int', 'YES', null],
    'taskWimGeneration' => ['int unsigned', 'NO', '0'],
    'taskWimIndex' => ['int unsigned', 'NO', '0']
] === $types);

$id = (int)$row()['taskID'];
$Task = new Task($id);
$t->check('Task reads the defaults', 0 === (int)$Task->get('wimIndex') && 1 > (int)$Task->get('wimEditionID'));
// 5 GB is above 32 bits.
$Task->set('wimIndex', 6)->set('wimAppliedBytes', 5368709120)->set('wimGeneration', 4)->set('wimEditionID', 2)->save();
$stored = (new Task($id));
$t->check('Task stores and reads the four fields', [6, 5368709120, 4, 2] === [
    (int)$stored->get('wimIndex'), (int)$stored->get('wimAppliedBytes'), (int)$stored->get('wimGeneration'), (int)$stored->get('wimEditionID')
]);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
$after = $row();
$t->check(
    'a delete of the edition keeps the task and its index, with no edition',
    null === $after['taskWimEditionID'] && 6 === (int)$after['taskWimIndex'] && 1 === (int)$after['taskImageID']
);
$t->finish();
