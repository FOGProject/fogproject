<?php
/**
 * The named schema step gh3049-replace-host-menu adds the Replace Existing
 * Host entry (fog.replacehost) to the boot menu (#3049).
 *
 * THE RISK. The step writes a row an administrator may already own. It must
 * make exactly one row, never touch an existing fog.replacehost, put the row
 * under Registration only when Registration is the stock submenu, and never
 * leave two rows when two updaters run at once.
 *
 * WHAT THIS RUNS, on the schema at the positional cutoff plus every named
 * step before this one (a fresh copy for each case):
 *  1. Fresh install: the row lands under Registration at order 20, with the
 *     exact stock values.
 *  2. A second run plans nothing and changes nothing.
 *  3. Registration absent, or edited so it cannot be reused: the row is top
 *     level, at the order of Full Registration, so after it.
 *  4. An existing fog.replacehost row is left untouched, and no second row
 *     is made.
 *  5. A Registration with a menu password still gets the row under it: the
 *     sibling entries carry the same gate.
 *  6. The order inside Registration: Full 10, Replace 20, Quick 30, then a
 *     profile entry at 31.
 *  7. A plan made while Registration was usable, then Registration removed
 *     before the write: the INSERT still makes one top-level row.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/menu-replacehost-schema-db.test.php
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
    echo "SKIP menu replacehost schema: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('menu-replacehost-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
require_once __DIR__ . '/lib/rehearsal-runner.php';

$stepId = 'gh3049-replace-host-menu';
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
$row = static function () use ($pdo): array {
    $r = $pdo->query(
        "SELECT `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeDefault`, "
        . "CAST(`pxeHotKeyEnable` AS CHAR) AS `hk`, `pxeKeySequence`, `pxeOrder`, "
        . "`pxeSubmenu`, `pxeWinpeID`, `pxeParentID` FROM `pxeMenu` "
        . "WHERE BINARY `pxeName` = 'fog.replacehost'"
    )->fetch(\PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
};
$regID = static function () use ($pdo): int {
    return (int)$pdo->query(
        "SELECT `pxeID` FROM `pxeMenu` WHERE BINARY `pxeName` = 'fog.menu.registration'"
    )->fetchColumn();
};

// 1. Fresh cutoff.
$fresh();
$t->check(
    '1. before the step there is no fog.replacehost row',
    0 === $count('fog.replacehost')
    && ['fog.reginput', 'fog.reg'] === array_slice($tree()['fog.menu.registration'] ?? [], 0, 2)
);
$err = $runSteps([$step]);
$got = $tree();
$t->check('1. the step runs: ' . (string)$err, null === $err);
$r = $row();
$t->check(
    '1. one row, under Registration, at order 20',
    1 === $count('fog.replacehost')
    && (int)$r['pxeParentID'] === $regID()
    && 20 === (int)$r['pxeOrder']
    && !in_array('fog.replacehost', $got['top'], true)
);
$t->check(
    '1. the stock values are exact',
    'Replace Existing Host' === $r['pxeDesc']
    && '' === $r['pxeParams']
    && 0 === (int)$r['pxeRegOnly']
    && 'mode=replacehost' === $r['pxeArgs']
    && 0 === (int)$r['pxeDefault']
    && '0' === $r['hk']
    && '' === $r['pxeKeySequence']
    && 0 === (int)$r['pxeSubmenu']
    && null === $r['pxeWinpeID']
);
$t->check(
    '6. the order in Registration is Full 10, Replace 20, Quick 30',
    ['fog.reginput', 'fog.replacehost', 'fog.reg'] === array_slice($got['fog.menu.registration'] ?? [], 0, 3)
);

// 2. A second run.
$sumBefore = $sum();
$plan = $step['run']();
$err = $runSteps([$step]);
$t->check(
    '2. a second run plans nothing and changes nothing: ' . (string)$err,
    null === $err && [] === $plan && $sumBefore === $sum() && 1 === $count('fog.replacehost')
);

// 3a. Registration absent: its items go to the top, then the submenu goes.
$fresh();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = NULL WHERE `pxeParentID` = "
    . "(SELECT `pxeID` FROM (SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.registration') AS `t`)"
);
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.registration'");
$fullOrder = (int)$pdo->query(
    "SELECT `pxeOrder` FROM `pxeMenu` WHERE `pxeName` = 'fog.reginput'"
)->fetchColumn();
$err = $runSteps([$step]);
$got = $tree();
$r = $row();
$topAt = array_search('fog.replacehost', $got['top'], true);
$t->check(
    '3. Registration absent: the row is top level, after Full Registration, at its order: ' . (string)$err,
    null === $err
    && 1 === $count('fog.replacehost')
    && 0 === (int)$r['pxeParentID']
    && $fullOrder === (int)$r['pxeOrder']
    && false !== $topAt
    && $topAt > array_search('fog.reginput', $got['top'], true)
);

// 3b. Registration edited so it cannot be reused.
$fresh();
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Reg' WHERE `pxeName` = 'fog.menu.registration'");
$err = $runSteps([$step]);
$got = $tree();
$t->check(
    '3. an edited Registration is not reused: the row is top level: ' . (string)$err,
    null === $err
    && 1 === $count('fog.replacehost')
    && in_array('fog.replacehost', $got['top'], true)
    && !in_array('fog.replacehost', $got['fog.menu.registration'] ?? [], true)
);

// 3c. Two rows named like Registration block it.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeOrder`) "
    . "VALUES ('fog.menu.registration', 'Registration', 2, 1, 5)"
);
$err = $runSteps([$step]);
$got = $tree();
$t->check(
    '3. a duplicated Registration blocks it: the row is top level: ' . (string)$err,
    null === $err
    && 1 === $count('fog.replacehost')
    && in_array('fog.replacehost', $got['top'], true)
);

// 4. An existing fog.replacehost row.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeArgs`, `pxeOrder`) "
    . "VALUES ('fog.replacehost', 'My replace', 0, 'mode=replacehost debug', 99)"
);
$sumBefore = $sum();
$plan = $step['run']();
$err = $runSteps([$step]);
$t->check(
    '4. an existing fog.replacehost row is left untouched, no second row: ' . (string)$err,
    null === $err && [] === $plan && $sumBefore === $sum() && 1 === $count('fog.replacehost')
);

// 5. A menu password on Registration does not block the row.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES ("
    . $regID() . ", 'x')"
);
$err = $runSteps([$step]);
$r = $row();
$t->check(
    '5. a gated Registration still gets the row under it: ' . (string)$err,
    null === $err && 1 === $count('fog.replacehost')
    && (int)$r['pxeParentID'] === $regID() && 20 === (int)$r['pxeOrder']
);

// 6b. A profile entry at 31 follows Quick Registration.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeArgs`, `pxeOrder`, `pxeParentID`) "
    . "VALUES ('fog.reg.lab', 'Register: Lab', 0, 'mode=autoreg regprofile=lab', 31, " . $regID() . ")"
);
$err = $runSteps([$step]);
$t->check(
    '6. Full 10, Replace 20, Quick 30, profile 31: ' . (string)$err,
    null === $err
    && ['fog.reginput', 'fog.replacehost', 'fog.reg', 'fog.reg.lab']
        === array_slice($tree()['fog.menu.registration'] ?? [], 0, 4)
);

// 7. The plan saw a usable Registration; it is gone when the INSERT runs.
$fresh();
$statements = $step['run']();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = NULL WHERE `pxeParentID` = "
    . "(SELECT `pxeID` FROM (SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.registration') AS `t`)"
);
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.registration'");
$ok = true;
foreach ($statements as $statement) {
    $sink->reset();
    $ok = $exec($statement, $stepId, $statements) && $ok;
}
$r = $row();
$t->check(
    '7. Registration removed after the plan: one top-level row, no error',
    $ok && 1 === $count('fog.replacehost') && 0 === (int)$r['pxeParentID']
);
// And the same statements run again make no second row.
foreach ($statements as $statement) {
    $exec($statement, $stepId, $statements);
}
$t->check('7. running the same plan twice makes one row', 1 === $count('fog.replacehost'));

$t->finish();
