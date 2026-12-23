<?php
/**
 * The named schema step gh3104-winpe-submenu gives each WinPE media a boot
 * menu entry inside a WinPE submenu (#3104).
 *
 * THE RISK. The step writes into a menu an administrator owns. It must put
 * the submenu where the Imaging submenu is, never make a second submenu or a
 * second entry for a media that already boots, never touch a row of the
 * submenu's name that is not a submenu, and change nothing on a second run.
 *
 * WHAT THIS RUNS, on a pxeMenu table in its shipped shape with the two
 * WinPE steps (gh2914) applied, and emptied between cases:
 *  1. Imaging submenu present, two media, one booted by an administrator's
 *     entry: the WinPE submenu is made under Imaging, and only the other
 *     media gets an entry, under that submenu.
 *  2. A second run changes nothing.
 *  3. No Imaging row: the submenu is made at the top level.
 *  4. A row named fog.menu.winpe that is not a submenu: nothing is made.
 *  5. Two rows named fog.menu.winpe: nothing is made.
 *  6. The submenu and entry values are the decided ones.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/winpe-submenu-schema-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE submenu schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('winpe-submenu-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

// pxeMenu in the shape the shipped steps leave, before pxeWinpeID.
$pdo->exec(
    'CREATE TABLE `pxeMenu` ('
    . '`pxeID` mediumint(9) NOT NULL AUTO_INCREMENT, '
    . '`pxeName` varchar(100) NOT NULL, '
    . '`pxeDesc` longtext NOT NULL, '
    . '`pxeParams` longtext NOT NULL, '
    . '`pxeRegOnly` INT DEFAULT 0 NOT NULL, '
    . '`pxeArgs` varchar(250) NULL, '
    . '`pxeDefault` INT DEFAULT 0 NOT NULL, '
    . "`pxeHotKeyEnable` ENUM('0','1') NOT NULL, "
    . '`pxeKeySequence` VARCHAR(255) NOT NULL, '
    . '`pxeOrder` INT NULL DEFAULT NULL, '
    . '`pxeParentID` mediumint(9) NULL DEFAULT NULL, '
    . '`pxeSubmenu` TINYINT(1) NOT NULL DEFAULT 0, '
    . 'PRIMARY KEY (`pxeID`)) ENGINE=InnoDB'
);

Schema::$namedFile = null;
$steps = [];
foreach (Schema::namedSteps() as $candidate) {
    $steps[$candidate['id']] = $candidate;
}
$stepId = 'gh3104-winpe-submenu';
if (!$t->check(
    'the steps are shipped',
    isset($steps['gh2914-winpe-media'], $steps['gh2914-pxemenu-winpe'], $steps[$stepId])
)) {
    $t->finish();
}
$t->check(
    'the step requires gh3052-keyreg-into-tools',
    ['gh3052-keyreg-into-tools'] === ($steps[$stepId]['requires'] ?? null)
);

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$runStep = static function (string $id) use ($steps, $exec, $sink): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $sink->reset();
    $statements = $steps[$id]['run']();
    foreach ($statements as $statement) {
        $exec($statement, $id, $statements);
    }
    return $sink->errors;
};
$t->check('the winpeMedia step runs', [] === $runStep('gh2914-winpe-media'));
$t->check('the pxeMenu step runs', [] === $runStep('gh2914-pxemenu-winpe'));

$reset = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM `pxeMenu`');
    $pdo->exec('DELETE FROM `winpeMedia`');
    $pdo->exec('ALTER TABLE `pxeMenu` AUTO_INCREMENT = 1');
};
$menu = static function (string $name) use ($pdo): array {
    $q = $pdo->prepare('SELECT * FROM `pxeMenu` WHERE BINARY `pxeName` = ?');
    $q->execute([$name]);
    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
$addMedia = static function (string $name) use ($pdo): int {
    $q = $pdo->prepare(
        'INSERT INTO `winpeMedia` (`wpmName`) VALUES (?)'
    );
    $q->execute([$name]);
    return (int)$pdo->lastInsertId();
};
$addMenu = static function (string $name, int $sub, ?int $parent = null, ?int $media = null) use ($pdo): int {
    $q = $pdo->prepare(
        "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, "
        . "`pxeHotKeyEnable`, `pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
        . "`pxeSubmenu`, `pxeWinpeID`) VALUES (?, ?, '', 2, '0', '', 1, ?, ?, ?)"
    );
    $q->execute([$name, $name, $parent, $sub, $media]);
    return (int)$pdo->lastInsertId();
};
$sum = static function () use ($pdo): string {
    return (string)$pdo->query('CHECKSUM TABLE `pxeMenu`')->fetch(\PDO::FETCH_ASSOC)['Checksum'];
};

// 1. Imaging present, one media already booted by hand.
$reset();
$imaging = $addMenu('fog.menu.imaging', 1);
$a = $addMedia('Media A');
$b = $addMedia('Media B');
$addMenu('my pe', 0, null, $a);
$err = $runStep($stepId);
$t->check('1. the step runs: ' . implode('; ', $err), [] === $err);
$sub = $menu('fog.menu.winpe');
$t->check('1. one WinPE submenu is made', 1 === count($sub));
$subID = (int)($sub[0]['pxeID'] ?? 0);
$t->check('1. it is under Imaging', $imaging === (int)($sub[0]['pxeParentID'] ?? 0));
$t->check(
    '6. the submenu values are the decided ones',
    'WinPE' === $sub[0]['pxeDesc'] && '' === $sub[0]['pxeParams']
    && 2 === (int)$sub[0]['pxeRegOnly'] && null === $sub[0]['pxeArgs']
    && 0 === (int)$sub[0]['pxeDefault'] && '0' === $sub[0]['pxeHotKeyEnable']
    && '' === $sub[0]['pxeKeySequence'] && 50 === (int)$sub[0]['pxeOrder']
    && 1 === (int)$sub[0]['pxeSubmenu'] && null === $sub[0]['pxeWinpeID']
);
$entry = $menu('fog.winpe.' . $b);
$t->check('1. the other media gets one entry', 1 === count($entry));
$t->check('1. the entry is under the submenu', $subID === (int)($entry[0]['pxeParentID'] ?? 0));
$t->check(
    '6. the entry values are the decided ones',
    'Media B' === $entry[0]['pxeDesc'] && '' === $entry[0]['pxeParams']
    && 2 === (int)$entry[0]['pxeRegOnly'] && null === $entry[0]['pxeArgs']
    && 0 === (int)$entry[0]['pxeDefault'] && '0' === $entry[0]['pxeHotKeyEnable']
    && '' === $entry[0]['pxeKeySequence'] && null === $entry[0]['pxeOrder']
    && 0 === (int)$entry[0]['pxeSubmenu'] && $b === (int)$entry[0]['pxeWinpeID']
);
$t->check('1. the media an administrator booted gets no second entry', [] === $menu('fog.winpe.' . $a));

// 2. A second run.
$before = $sum();
$err = $runStep($stepId);
$t->check('2. a second run has no error', [] === $err);
$t->check('2. a second run changes nothing', $before === $sum());

// 3. No Imaging row.
$reset();
$a = $addMedia('Media A');
$err = $runStep($stepId);
$sub = $menu('fog.menu.winpe');
$t->check('3. no Imaging row: the step runs', [] === $err);
$t->check('3. the submenu is at the top level', 1 === count($sub) && null === $sub[0]['pxeParentID']);
$t->check('3. the entry is made', 1 === count($menu('fog.winpe.' . $a)));

// 4. A row of the name that is not a submenu.
$reset();
$a = $addMedia('Media A');
$addMenu('fog.menu.winpe', 0);
$err = $runStep($stepId);
$t->check('4. the step runs', [] === $err);
$t->check('4. no second row of that name', 1 === count($menu('fog.menu.winpe')));
$t->check('4. no entry is made', [] === $menu('fog.winpe.' . $a));

// 5. Two rows of the name.
$reset();
$a = $addMedia('Media A');
$addMenu('fog.menu.winpe', 1);
$addMenu('fog.menu.winpe', 1);
$err = $runStep($stepId);
$t->check('5. the step runs', [] === $err);
$t->check('5. no third row', 2 === count($menu('fog.menu.winpe')));
$t->check('5. no entry is made', [] === $menu('fog.winpe.' . $a));

$t->finish();
