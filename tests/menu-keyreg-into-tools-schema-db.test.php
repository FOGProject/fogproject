<?php
/**
 * The named schema step gh3052-keyreg-into-tools moves the stock Update
 * Product Key entry (fog.keyreg) into the Tools submenu (#3052).
 *
 * THE RISK. The step moves a row an administrator may own. It must move the
 * row only while it is the stock row, never twice, never leave two Tools
 * submenus, and never touch a row the administrator changed.
 *
 * WHAT THIS RUNS, on the schema at the positional cutoff plus every named
 * step before this one (a fresh copy for each case):
 *  1. Fresh install: the stock row moves into Tools at order 60. This also
 *     pins the stock parameters the step holds as literals.
 *  2. A second run plans nothing and changes nothing.
 *  3. An edited row stays on top: description, hotkey, parameters, regMenu.
 *  4. Tools absent: the step creates it (as gh3052 does) and the row lands in it.
 *  5. An administrator's row named fog.menu.tools that is not a submenu:
 *     nothing moves and no second row is made.
 *  5b. A Tools row with a menu password, a network scope or a changed
 *     regMenu blocks the move, also when the gate lands after the plan.
 *  6. A row edited between the plan and the write stays on top.
 *  7. CRLF parameters (#3054) still count as the stock row.
 *  8. A duplicated or missing fog.keyreg plans nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/menu-keyreg-into-tools-schema-db.test.php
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
    echo "SKIP menu keyreg into tools schema: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('menu-keyreg-into-tools-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
require_once __DIR__ . '/lib/rehearsal-runner.php';

$stepId = 'gh3052-keyreg-into-tools';
Schema::$namedFile = null;
$all = Schema::namedSteps();
$before = [];
$step = null;
foreach ($all as $candidate) {
    if ($stepId === $candidate['id']) {
        $step = $candidate;
        break;
    }
    $before[] = $candidate;
}
$t->check('the step is in the shipped steps file', null !== $step);
if (null === $step) {
    $t->finish();
}

$dbs = ['fog_named_' . getmypid()];
register_shutdown_function(static function () use ($pdo, &$dbs) {
    foreach ($dbs as $name) {
        $pdo->exec("DROP DATABASE IF EXISTS `$name`");
    }
});

/**
 * Run steps in order on the database the connection is in.
 *
 * @return string|null The first error, or null.
 */
$runSteps = static function (array $steps) use ($exec, $sink): ?string {
    foreach ($steps as $one) {
        \FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $one['run']();
        foreach ($statements as $statement) {
            $sink->reset();
            if (!$exec($statement, $one['id'], $statements)) {
                return $sink->first() ?: 'a statement failed in ' . $one['id'];
            }
        }
    }
    return null;
};

// The cutoff is built with sql_mode cleared, as the self-guard test does; the
// named steps run in the server's own mode.
$serverMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode=''");
$base = 'fog_named_' . getmypid();
namedUseDatabase($pdo, $base);
$built = (new RehearsalRunner())->run(0, FOG_SCHEMA);
$t->check(
    'the positional steps build the cutoff: ' . implode('; ', $built['errors']),
    [] === $built['errors'] && FOG_SCHEMA === $built['landed']
);
$pdo->exec('SET SESSION sql_mode=' . $pdo->quote($serverMode));
$err = $runSteps($before);
$t->check('the named steps before this one run: ' . (string)$err, null === $err);

$cloneN = 0;
/**
 * A fresh copy of the database with the steps before this one applied.
 *
 * @return string The new database name, already in use.
 */
$fresh = static function () use ($pdo, $base, &$dbs, &$cloneN): string {
    $to = $base . '_c' . ++$cloneN;
    $dbs[] = $to;
    $pdo->exec("DROP DATABASE IF EXISTS `$to`");
    $pdo->exec("CREATE DATABASE `$to`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $tables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$base' AND TABLE_TYPE = 'BASE TABLE'"
    )->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->exec("CREATE TABLE `$to`.`$table` LIKE `$base`.`$table`");
        $pdo->exec("INSERT INTO `$to`.`$table` SELECT * FROM `$base`.`$table`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    namedUseDatabase($pdo, $to);
    return $to;
};

/**
 * The menu as a tree of names: 'top' lists the top level in display order,
 * and each submenu's name lists its items in display order.
 */
$tree = static function () use ($pdo): array {
    $rows = $pdo->query(
        'SELECT `pxeID`, `pxeName`, `pxeParentID` FROM `pxeMenu` '
        . 'ORDER BY (`pxeOrder` IS NULL), `pxeOrder`, `pxeID`'
    )->fetchAll(\PDO::FETCH_ASSOC);
    $names = [];
    foreach ($rows as $row) {
        $names[(int)$row['pxeID']] = $row['pxeName'];
    }
    $out = ['top' => []];
    foreach ($rows as $row) {
        $parent = (int)$row['pxeParentID'];
        $key = $parent < 1 ? 'top' : ($names[$parent] ?? 'missing');
        $out[$key][] = $row['pxeName'];
    }
    return $out;
};
$count = static function (string $name) use ($pdo): int {
    $q = $pdo->prepare('SELECT COUNT(*) FROM `pxeMenu` WHERE BINARY `pxeName` = ?');
    $q->execute([$name]);
    return (int)$q->fetchColumn();
};
$sum = static function () use ($pdo): string {
    return (string)$pdo->query('CHECKSUM TABLE `pxeMenu`')->fetch(\PDO::FETCH_ASSOC)['Checksum'];
};
$toolsAll = [
    'fog.sysinfo', 'fog.memtest', 'fog.debug', 'fog.fwinventory',
    'fog.fwupdate', 'fog.keyreg',
];

// 1. Fresh cutoff.
$fresh();
$t->check(
    '1. before the step, fog.keyreg is on top and Tools holds five items',
    in_array('fog.keyreg', $tree()['top'], true)
    && 5 === count($tree()['fog.menu.tools'] ?? [])
);
$err = $runSteps([$step]);
$got = $tree();
$t->check('1. the step runs: ' . (string)$err, null === $err);
$t->check(
    '1. fog.keyreg moves into Tools, last, and leaves the top',
    $toolsAll === ($got['fog.menu.tools'] ?? null)
    && !in_array('fog.keyreg', $got['top'], true)
);
$order = (int)$pdo->query(
    "SELECT `pxeOrder` FROM `pxeMenu` WHERE `pxeName` = 'fog.keyreg'"
)->fetchColumn();
$t->check('1. its item order is 60', 60 === $order);
$t->check('1. there is one Tools row', 1 === $count('fog.menu.tools'));

// 2. A second run.
$sumBefore = $sum();
$plan = $step['run']();
$err = $runSteps([$step]);
$t->check(
    '2. a second run plans nothing and changes nothing: ' . (string)$err,
    null === $err && [] === $plan && $sumBefore === $sum()
);

// 3. Edited rows stay on top.
$edits = [
    'description' => "UPDATE `pxeMenu` SET `pxeDesc` = 'Product key' WHERE `pxeName` = 'fog.keyreg'",
    'hotkey' => "UPDATE `pxeMenu` SET `pxeHotKeyEnable` = 1, `pxeKeySequence` = 'k' WHERE `pxeName` = 'fog.keyreg'",
    'parameters' => "UPDATE `pxeMenu` SET `pxeParams` = CONCAT(`pxeParams`, CHAR(10), 'echo x') WHERE `pxeName` = 'fog.keyreg'",
    'regMenu' => "UPDATE `pxeMenu` SET `pxeRegOnly` = 2 WHERE `pxeName` = 'fog.keyreg'",
];
foreach ($edits as $what => $sql) {
    $fresh();
    $pdo->exec($sql);
    $sumBefore = $sum();
    $err = $runSteps([$step]);
    $got = $tree();
    $t->check(
        "3. a changed $what keeps fog.keyreg on top, nothing changes: " . (string)$err,
        null === $err
        && in_array('fog.keyreg', $got['top'], true)
        && 5 === count($got['fog.menu.tools'] ?? [])
        && $sumBefore === $sum()
    );
}

// 4. Tools absent.
$fresh();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = NULL WHERE `pxeParentID` = "
    . "(SELECT `pxeID` FROM (SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools') AS `t`)"
);
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools'");
$t->check('4. the fixture has no Tools row', 0 === $count('fog.menu.tools'));
$err = $runSteps([$step]);
$got = $tree();
$t->check('4. the step runs: ' . (string)$err, null === $err);
$sub = $pdo->query(
    "SELECT `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeOrder`, `pxeParams`, `pxeDefault` "
    . "FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    '4. Tools is created as gh3052 makes it, and holds fog.keyreg',
    1 === $count('fog.menu.tools')
    && ['Tools', '2', '1', '1', '', '0'] === array_map('strval', array_values((array)$sub))
    && ['fog.keyreg'] === ($got['fog.menu.tools'] ?? null)
    && !in_array('fog.keyreg', $got['top'], true)
);
$sumBefore = $sum();
$err = $runSteps([$step]);
$t->check(
    '4. a second run changes nothing',
    null === $err && $sumBefore === $sum() && 1 === $count('fog.menu.tools')
);

// 5. An administrator's row with the submenu's name that is not a submenu.
$fresh();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = NULL WHERE `pxeParentID` = "
    . "(SELECT `pxeID` FROM (SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools') AS `t`)"
);
$pdo->exec("UPDATE `pxeMenu` SET `pxeSubmenu` = 0 WHERE `pxeName` = 'fog.menu.tools'");
$sumBefore = $sum();
$err = $runSteps([$step]);
$t->check(
    '5. an unusable fog.menu.tools row blocks the move: nothing changes, no second row',
    null === $err && $sumBefore === $sum() && 1 === $count('fog.menu.tools')
    && in_array('fog.keyreg', $tree()['top'], true)
);

// 5b. Tools gated by the administrator: a menu password, a network scope, or
// hidden from some hosts (regMenu changed). Keyreg stays on top, nothing changes.
$toolsId = static function () use ($pdo): int {
    return (int)$pdo->query(
        "SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools'"
    )->fetchColumn();
};
$gates = [
    'a menu password' => static function () use ($pdo, $toolsId): void {
        $pdo->exec(
            "INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES (" . $toolsId() . ", 'x')"
        );
    },
    'a network scope' => static function () use ($pdo, $toolsId): void {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec(
            "INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES (" . $toolsId() . ", 1)"
        );
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    },
    'a changed regMenu' => static function () use ($pdo): void {
        $pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 1 WHERE `pxeName` = 'fog.menu.tools'");
    },
];
foreach ($gates as $what => $gate) {
    $fresh();
    $gate();
    $sumBefore = $sum();
    $plan = $step['run']();
    $err = $runSteps([$step]);
    $t->check(
        "5b. Tools with $what: the step plans nothing, keyreg stays on top, nothing changes: " . (string)$err,
        null === $err && [] === $plan && $sumBefore === $sum()
        && in_array('fog.keyreg', $tree()['top'], true)
    );
}
// A gate added between the plan and the write.
foreach (['a menu password', 'a network scope'] as $what) {
    $fresh();
    $statements = $step['run']();
    $t->check("5b. ($what, late) the plan has statements", [] !== $statements);
    $gates[$what]();
    $failed = null;
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $stepId, $statements)) {
            $failed = $sink->first();
            break;
        }
    }
    $t->check(
        "5b. a gate ($what) added after the plan keeps keyreg on top: " . (string)$failed,
        null === $failed && in_array('fog.keyreg', $tree()['top'], true)
        && 5 === count($tree()['fog.menu.tools'] ?? [])
    );
}

// 5c. A gate that lands after statement 1 (the Tools lookup) and before
// statement 2 (the compare-and-set): only the NOT EXISTS in the UPDATE stops it.
foreach (['a menu password', 'a network scope'] as $what) {
    $fresh();
    $statements = $step['run']();
    $t->check("5c. ($what) the plan has two statements", 2 === count($statements));
    $failed = null;
    foreach ([0, 1] as $i) {
        if (1 === $i) {
            $gates[$what]();
        }
        $sink->reset();
        if (!$exec($statements[$i], $stepId, $statements)) {
            $failed = $sink->first();
            break;
        }
    }
    $got = $tree();
    $t->check(
        "5c. $what added between statement 1 and 2 keeps keyreg on top: " . (string)$failed,
        null === $failed && in_array('fog.keyreg', $got['top'], true)
        && 5 === count($got['fog.menu.tools'] ?? [])
    );
}

// 5d. A database without the gate tables: the step still runs and moves.
$fresh();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec('DROP TABLE IF EXISTS `pxeMenuPasswords`');
$pdo->exec('DROP TABLE IF EXISTS `pxeMenuScopes`');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$err = $runSteps([$step]);
$got = $tree();
$order = (int)$pdo->query(
    "SELECT `pxeOrder` FROM `pxeMenu` WHERE `pxeName` = 'fog.keyreg'"
)->fetchColumn();
$t->check(
    '5d. with no gate tables the step runs without error and keyreg moves at order 60: ' . (string)$err,
    null === $err && $toolsAll === ($got['fog.menu.tools'] ?? null) && 60 === $order
);

// 6. A row edited between the plan and the write.
$fresh();
$statements = $step['run']();
$t->check('6. the plan has statements', [] !== $statements);
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Product key' WHERE `pxeName` = 'fog.keyreg'");
$failed = null;
foreach ($statements as $statement) {
    $sink->reset();
    if (!$exec($statement, $stepId, $statements)) {
        $failed = $sink->first();
        break;
    }
}
$got = $tree();
$t->check(
    '6. a row edited after the plan stays on top: ' . (string)$failed,
    null === $failed
    && in_array('fog.keyreg', $got['top'], true)
    && 1 === $count('fog.menu.tools')
);

// 7. CRLF parameters (#3054).
$fresh();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParams` = REPLACE(`pxeParams`, CHAR(10), CONCAT(CHAR(13), CHAR(10))) "
    . "WHERE `pxeName` = 'fog.keyreg'"
);
$cr = (int)$pdo->query(
    "SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeName` = 'fog.keyreg' "
    . "AND `pxeParams` LIKE CONCAT('%', CHAR(13), '%')"
)->fetchColumn();
$err = $runSteps([$step]);
$got = $tree();
$t->check(
    '7. a CRLF row is still the stock row and moves: ' . (string)$err,
    1 === $cr && null === $err
    && in_array('fog.keyreg', $got['fog.menu.tools'] ?? [], true)
);

// 8. A duplicated and a missing fog.keyreg.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`) "
    . "SELECT `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs` FROM `pxeMenu` WHERE `pxeName` = 'fog.keyreg'"
);
$t->check('8. a duplicated row plans nothing', [] === $step['run']());
$fresh();
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.keyreg'");
$t->check('8. a missing row plans nothing', [] === $step['run']());

$t->finish();
