<?php
/**
 * The named step gh3643-image-engine-jobs adds the table imageEngineJobs
 * (#3643).
 *
 *  - the step makes the table with the columns, types and defaults of the
 *    plan, and a row with only the required columns reads the defaults;
 *  - a second run of the step changes nothing;
 *  - an image has one job at the most;
 *  - the foreign key of the map deletes the job when its image row goes, and
 *    no other job.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/image-engine-jobs-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine jobs schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('enginejobs');
$t = new FogChecks();

$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `imageEngineJobs`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `imageEngineJobs`')->fetchAll(\PDO::FETCH_ASSOC));
};

// ----- the step, on a database from before it

$pdo->exec('DROP TABLE `imageEngineJobs`');
$step = array_column(Schema::namedSteps(), null, 'id')['gh3643-image-engine-jobs'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$t->check('the step requires gh3643-image-data-state', ['gh3643-image-data-state'] === ($step['requires'] ?? null));
$statements = $step['run']();
$t->check('the step returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec(portableCreate($pdo, $statement));
}
$columns = [];
foreach ($pdo->query(
    'SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `EXTRA` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'imageEngineJobs' ORDER BY `ORDINAL_POSITION`"
)->fetchAll(\PDO::FETCH_NUM) as list($name, $type, $nullable, $default, $extra)) {
    // MySQL 8 shows int, and MariaDB shows int(11) and quotes a default.
    $default = 'NULL' === $default ? null : $default;
    $columns[$name] = preg_replace('/^int\(11\)/', 'int', $type) . ('YES' === $nullable ? ' null' : '')
        . (null === $default ? '' : ' default ' . trim((string)$default, "'")) . ('' === $extra ? '' : " $extra");
}
$t->check('the columns: ' . json_encode($columns), [
    'iejID' => 'int auto_increment',
    'iejImageID' => 'int',
    'iejFrom' => 'varchar(16)',
    'iejTo' => 'varchar(16)',
    'iejPriorState' => 'tinyint(1) default 0',
    'iejPath' => 'text',
    'iejPlaces' => 'mediumtext',
    'iejState' => 'varchar(16) default queued',
    'iejStarted' => 'datetime null',
    'iejBusy' => 'datetime null',
    'iejCleaned' => 'datetime null',
    'iejReason' => 'text null',
    'iejCreatedBy' => 'varchar(255)',
    'iejCreated' => 'datetime',
    'iejUpdated' => 'datetime'
] === $columns);
$table = $pdo->query(
    'SELECT `ENGINE`, `TABLE_COLLATION`, `ROW_FORMAT` FROM `information_schema`.`TABLES`'
    . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('imageEngineJobs', 'imageDeploySources')"
)->fetchAll(\PDO::FETCH_NUM);
$t->check(
    'the engine, the charset and the row format are those of imageDeploySources: ' . json_encode($table),
    2 === count($table) && $table[0] === $table[1] && 'InnoDB' === $table[0][0]
);

// ----- rows

// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (1, 'a', 'a'), (2, 'b', 'b')");
$add = static function (int $imageID) use ($pdo): bool {
    try {
        $pdo->exec(
            'INSERT INTO `imageEngineJobs` (`iejImageID`, `iejFrom`, `iejTo`, `iejPath`, `iejPlaces`, `iejCreatedBy`,'
            . " `iejCreated`, `iejUpdated`) VALUES ($imageID, 'partclone', 'wim', 'a', '{}', 'jane', NOW(), NOW())"
        );
        return true;
    } catch (\PDOException $e) {
        return false;
    }
};
$t->check('each image can have a job', $add(1) && $add(2));
$t->check('a second job of one image is refused', !$add(1));
$row = $pdo->query('SELECT * FROM `imageEngineJobs` WHERE `iejImageID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'a new job is queued, not started, not busy and not clean: ' . json_encode($row),
    ['queued', '0', null, null, null, null] === [
        $row['iejState'], (string)$row['iejPriorState'], $row['iejStarted'], $row['iejBusy'], $row['iejCleaned'], $row['iejReason']
    ]
);

$before = $shape();
foreach ($step['run']() as $statement) {
    $pdo->exec(portableCreate($pdo, $statement));
}
$t->check('a second run changes nothing', $before === $shape());

// ----- the image goes

$keys = array_values(array_filter(
    require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php',
    static function (array $key): bool {
        return 'imageEngineJobs' === $key['child'];
    }
));
if ($t->check('the map has one foreign key for the table, and it is on', 1 === count($keys) && true === $keys[0]['enabled'])) {
    list($key) = $keys;
    $pdo->exec(
        "ALTER TABLE `{$key['child']}` ADD CONSTRAINT `fk_iej` FOREIGN KEY (`{$key['column']}`)"
        . " REFERENCES `{$key['parent']}` (`{$key['pcolumn']}`) ON DELETE {$key['action']}"
    );
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 1');
    $left = $pdo->query('SELECT `iejImageID` FROM `imageEngineJobs`')->fetchAll(\PDO::FETCH_COLUMN);
    $t->check('the job goes with its image, and no other one: ' . json_encode($left), ['2'] === array_map('strval', $left));
}

$t->finish();
