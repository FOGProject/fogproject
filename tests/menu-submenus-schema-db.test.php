<?php
/**
 * The named schema step gh3052-menu-submenus groups the stock iPXE menu into
 * submenus (#3052).
 *
 * THE RISK. The step moves rows an administrator may own. It must move a row
 * only while it is the stock row, never twice, never leave two submenus, and
 * never touch a row the administrator changed, a plugin added or a second
 * updater already moved.
 *
 * WHAT THIS RUNS, on the schema at the positional cutoff plus every named
 * step before this one (a fresh copy for each case):
 *  1. Fresh install: every listed row moves. The literals in the step are
 *     the stock values, because a row that differs from them stays on top.
 *  2. A second run changes nothing, and plans nothing.
 *  3. A row changed before the step stays on top, its siblings move.
 *  4. A plugin row, a duplicated name, a missing row and a renamed row.
 *  5. An administrator's row that has a submenu's name, and is not one.
 *  6. A partial run by hand: the next run finishes in the same submenu.
 *  7. An error partway (a trigger refuses one update): the step reports it,
 *     and the next run finishes with one row per submenu.
 *  8. A row edited between the plan and the write stays on top.
 *  9. A registration profile's entry moves, a hand-edited one stays.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/menu-submenus-schema-db.test.php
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
    echo "SKIP menu submenus schema: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('menu-submenus-schema-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
require_once __DIR__ . '/lib/rehearsal-runner.php';

$stepId = 'gh3052-menu-submenus';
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
/**
 * Whether two trees hold the same lists. The order of the keys does not
 * count: it follows the ids, and the order of the lists is what matters.
 */
$sameTree = static function (array $a, array $b): bool {
    ksort($a);
    ksort($b);
    return $a === $b;
};
$count = static function (string $name) use ($pdo): int {
    $q = $pdo->prepare('SELECT COUNT(*) FROM `pxeMenu` WHERE BINARY `pxeName` = ?');
    $q->execute([$name]);
    return (int)$q->fetchColumn();
};

$expected = [
    'top' => [
        'fog.local', 'fog.menu.registration', 'fog.menu.imaging',
        'fog.menu.secureboot', 'fog.menu.tools', 'fog.keyreg',
        'fog.advanced', 'fog.advancedlogin',
    ],
    'fog.menu.registration' => ['fog.reginput', 'fog.reg'],
    'fog.menu.imaging' => [
        'fog.deployimage', 'fog.deployimagepin', 'fog.multijoin',
        'fog.multijoinpin',
    ],
    'fog.menu.secureboot' => [
        'fog.enrollsecureboot', 'fog.enrollsecurebootunattended',
    ],
    'fog.menu.tools' => [
        'fog.sysinfo', 'fog.memtest', 'fog.debug', 'fog.fwinventory',
        'fog.fwupdate',
    ],
];

// 1. Fresh cutoff.
$fresh();
$err = $runSteps([$step]);
$t->check('1. the step runs on the cutoff: ' . (string)$err, null === $err);
$t->check(
    '1. every listed row moves into its submenu, in order, and the top is as planned',
    $sameTree($expected, $tree())
);
$sub = $pdo->query(
    "SELECT `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeOrder`, `pxeParams`, `pxeDefault` "
    . "FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.tools'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    '1. a submenu row is a visible-to-all submenu with order 1',
    ['Tools', '2', '1', '1', '', '0'] === array_map('strval', array_values((array)$sub))
);
$ordersOk = $pdo->query(
    "SELECT `pxeName`, `pxeOrder` FROM `pxeMenu` WHERE `pxeName` IN "
    . "('fog.reginput', 'fog.reg', 'fog.enrollsecurebootunattended', 'fog.fwupdate')"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    '1. item orders leave 20 free in Registration (10, 30)',
    10 === (int)$ordersOk['fog.reginput'] && 30 === (int)$ordersOk['fog.reg']
    && 20 === (int)$ordersOk['fog.enrollsecurebootunattended']
    && 50 === (int)$ordersOk['fog.fwupdate']
);

// 2. A second run.
$sum = static function () use ($pdo): string {
    return (string)$pdo->query('CHECKSUM TABLE `pxeMenu`')->fetch(\PDO::FETCH_ASSOC)['Checksum'];
};
$sumBefore = $sum();
$plan = $step['run']();
$err = $runSteps([$step]);
$t->check(
    '2. a second run plans nothing and changes nothing: ' . (string)$err,
    null === $err && [] === $plan && $sumBefore === $sum()
);

// 3. Rows changed before the step stay on top.
$fresh();
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Memory test' WHERE `pxeName` = 'fog.memtest'");
$pdo->exec("UPDATE `pxeMenu` SET `pxeHotKeyEnable` = 1, `pxeKeySequence` = 'd' WHERE `pxeName` = 'fog.debug'");
$pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 3 WHERE `pxeName` = 'fog.multijoin'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec("UPDATE `pxeMenu` SET `pxeWinpeID` = 999 WHERE `pxeName` = 'fog.fwinventory'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$err = $runSteps([$step]);
$got = $tree();
$t->check('3. the step runs: ' . (string)$err, null === $err);
$t->check(
    '3. changed rows (description, hotkey, regMenu, WinPE) stay on top',
    4 === count(array_intersect(
        ['fog.memtest', 'fog.debug', 'fog.multijoin', 'fog.fwinventory'],
        $got['top']
    ))
);
$t->check(
    '3. their siblings move',
    ['fog.sysinfo', 'fog.fwupdate'] === ($got['fog.menu.tools'] ?? null)
    && ['fog.deployimage', 'fog.deployimagepin', 'fog.multijoinpin']
        === ($got['fog.menu.imaging'] ?? null)
);

// 4. Plugin row, duplicate name, missing row, renamed row.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`) VALUES ('plug.thing', 'A plugin entry', 2)"
);
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`) "
    . "SELECT `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs` FROM `pxeMenu` WHERE `pxeName` = 'fog.sysinfo'"
);
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.fwupdate'");
$pdo->exec("UPDATE `pxeMenu` SET `pxeName` = 'my.reg' WHERE `pxeName` = 'fog.reg'");
$err = $runSteps([$step]);
$got = $tree();
$t->check('4. the step runs: ' . (string)$err, null === $err);
$t->check(
    '4. the plugin row stays on top, untouched',
    in_array('plug.thing', $got['top'], true)
);
$t->check(
    '4. a duplicated fog.sysinfo keeps both rows on top',
    2 === count(array_keys($got['top'], 'fog.sysinfo', true))
);
$t->check(
    '4. a deleted fog.fwupdate still lets Tools be created',
    ['fog.memtest', 'fog.debug', 'fog.fwinventory'] === ($got['fog.menu.tools'] ?? null)
);
$t->check(
    '4. a renamed fog.reg stays on top, Registration holds only fog.reginput',
    in_array('my.reg', $got['top'], true)
    && ['fog.reginput'] === ($got['fog.menu.registration'] ?? null)
);

// 5. An administrator's row with a submenu's name that is not a submenu.
$fresh();
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`) VALUES ('fog.menu.tools', 'My tools entry', 2)");
$err = $runSteps([$step]);
$got = $tree();
$t->check('5. the step runs: ' . (string)$err, null === $err);
$t->check(
    '5. the Tools group is skipped and no second fog.menu.tools is made',
    1 === $count('fog.menu.tools')
    && !isset($got['fog.menu.tools'])
    && 5 === count(array_intersect(
        ['fog.sysinfo', 'fog.memtest', 'fog.debug', 'fog.fwinventory', 'fog.fwupdate'],
        $got['top']
    ))
);
$t->check(
    '5. the other groups still move',
    4 === count($got['fog.menu.imaging'] ?? [])
);

// 6. A partial run by hand.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeOrder`, `pxeSubmenu`) "
    . "VALUES ('fog.menu.registration', 'Registration', 2, 1, 1)"
);
$subId = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
$pdo->exec("UPDATE `pxeMenu` SET `pxeParentID` = $subId, `pxeOrder` = 10 WHERE `pxeName` = 'fog.reginput'");
$err = $runSteps([$step]);
$t->check('6. the step runs: ' . (string)$err, null === $err);
$t->check(
    '6. fog.reg joins the same submenu, and there is one Registration row',
    1 === $count('fog.menu.registration')
    && $sameTree($expected, $tree())
);

// 7. An error partway.
$fresh();
$pdo->exec(
    "CREATE TRIGGER `t3052_refuse` BEFORE UPDATE ON `pxeMenu` FOR EACH ROW "
    . "BEGIN IF OLD.`pxeName` = 'fog.multijoin' THEN "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
);
$err = $runSteps([$step]);
$t->check(
    '7. the step reports the error: ' . (string)$err,
    null !== $err && false !== strpos((string)$err, 'refused by the test')
);
$pdo->exec('DROP TRIGGER `t3052_refuse`');
$err = $runSteps([$step]);
$t->check('7. the next run succeeds: ' . (string)$err, null === $err);
$t->check(
    '7. the result equals a fresh run, one row per submenu',
    $sameTree($expected, $tree())
    && 1 === $count('fog.menu.registration') && 1 === $count('fog.menu.imaging')
    && 1 === $count('fog.menu.secureboot') && 1 === $count('fog.menu.tools')
);

// 8. A row edited between the plan and the write.
$fresh();
$statements = $step['run']();
$pdo->exec("UPDATE `pxeMenu` SET `pxeParams` = 'echo changed' WHERE `pxeName` = 'fog.memtest'");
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
    '8. a row edited after the plan stays on top, its siblings move: ' . (string)$failed,
    null === $failed
    && in_array('fog.memtest', $got['top'], true)
    && ['fog.sysinfo', 'fog.debug', 'fog.fwinventory', 'fog.fwupdate'] === ($got['fog.menu.tools'] ?? null)
);

// 9. Registration profile entries.
$fresh();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeOrder`) VALUES "
    . "('fog.reg.lab', 'Register: Lab', '', 0, 'mode=autoreg regprofile=lab', 32), "
    . "('fog.reg.hand', 'Register: Hand edited', '', 0, 'mode=autoreg regprofile=hand', 33)"
);
$labId = (int)$pdo->query("SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.reg.lab'")->fetchColumn();
$handId = (int)$pdo->query("SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.reg.hand'")->fetchColumn();
$pdo->exec(
    "INSERT INTO `regProfiles` (`rpName`, `rpSlug`, `rpMask`, `rpEnabled`, `rpMenuID`) VALUES "
    . "('Lab', 'lab', 'LAB-', 1, $labId), ('Hand', 'hand', 'HAND-', 1, $handId)"
);
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Register: my own words' WHERE `pxeID` = $handId");
$err = $runSteps([$step]);
$got = $tree();
$t->check('9. the step runs: ' . (string)$err, null === $err);
$order = (int)$pdo->query("SELECT `pxeOrder` FROM `pxeMenu` WHERE `pxeID` = $labId")->fetchColumn();
$t->check(
    '9. an unchanged profile entry moves into Registration with order 31',
    ['fog.reginput', 'fog.reg', 'fog.reg.lab'] === ($got['fog.menu.registration'] ?? null)
    && 31 === $order
);
$t->check(
    '9. a hand-edited profile entry stays on top',
    in_array('fog.reg.hand', $got['top'], true)
);

// 10. CRLF params (#3054). The edit form stored CRLF line ends, so a login
// chain row that only got a menu password holds the stock lines with CRLF.
$fresh();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParams` = REPLACE(`pxeParams`, CHAR(10), CONCAT(CHAR(13), CHAR(10))) "
    . "WHERE `pxeName` IN ('fog.deployimage', 'fog.deployimagepin', 'fog.debug', 'fog.fwupdate')"
);
$crRows = (int)$pdo->query(
    "SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeParams` LIKE CONCAT('%', CHAR(13), '%')"
)->fetchColumn();
$pdo->exec(
    "INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) "
    . "SELECT `pxeID`, 'x' FROM `pxeMenu` WHERE `pxeName` = 'fog.deployimage'"
);
$err = $runSteps([$step]);
$got = $tree();
$t->check('10. the step runs: ' . (string)$err, null === $err);
$t->check(
    '10. the fixture really holds CRLF in four rows',
    4 === $crRows
);
$t->check(
    '10. login-chain rows stored with CRLF move, one with a menu password too',
    ['fog.deployimage', 'fog.deployimagepin', 'fog.multijoin', 'fog.multijoinpin']
        === ($got['fog.menu.imaging'] ?? null)
    && 2 === count(array_intersect(
        ['fog.debug', 'fog.fwupdate'],
        (array)($got['fog.menu.tools'] ?? [])
    ))
);

// 11. Profile entries follow fog.reg: when it stays, they stay.
$fresh();
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Register quickly' WHERE `pxeName` = 'fog.reg'");
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeOrder`) VALUES "
    . "('fog.reg.lab', 'Register: Lab', '', 0, 'mode=autoreg regprofile=lab', 32)"
);
$labId = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
$pdo->exec(
    "INSERT INTO `regProfiles` (`rpName`, `rpSlug`, `rpMask`, `rpEnabled`, `rpMenuID`) VALUES "
    . "('Lab', 'lab', 'LAB-', 1, $labId)"
);
$err = $runSteps([$step]);
$got = $tree();
$t->check('11. the step runs: ' . (string)$err, null === $err);
$t->check(
    '11. with fog.reg edited, it and the profile entry stay on top, fog.reginput moves',
    in_array('fog.reg', $got['top'], true)
    && in_array('fog.reg.lab', $got['top'], true)
    && ['fog.reginput'] === ($got['fog.menu.registration'] ?? null)
);

// A profile entry with its regProfiles row, for cases 12 and 13.
$addLab = static function () use ($pdo): int {
    $pdo->exec(
        "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeOrder`) VALUES "
        . "('fog.reg.lab', 'Register: Lab', '', 0, 'mode=autoreg regprofile=lab', 32)"
    );
    $id = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    $pdo->exec(
        "INSERT INTO `regProfiles` (`rpName`, `rpSlug`, `rpMask`, `rpEnabled`, `rpMenuID`) VALUES "
        . "('Lab', 'lab', 'LAB-', 1, $id)"
    );
    return $id;
};

// 12. fog.reg edited between the plan and the write: its compare-and-set
// misses, so the profile entry must stay on top with it.
$fresh();
$addLab();
$statements = $step['run']();
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Register quickly' WHERE `pxeName` = 'fog.reg'");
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
    '12. fog.reg edited after the plan: it and the profile entry stay on top: ' . (string)$failed,
    null === $failed
    && in_array('fog.reg', $got['top'], true)
    && in_array('fog.reg.lab', $got['top'], true)
    && ['fog.reginput'] === ($got['fog.menu.registration'] ?? null)
);

// 13. fog.reg already in the step's Registration submenu from an earlier,
// interrupted run: the profile entry still joins it.
$fresh();
$addLab();
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeOrder`, `pxeSubmenu`) "
    . "VALUES ('fog.menu.registration', 'Registration', 2, 1, 1)"
);
$subId = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = $subId, `pxeOrder` = 10 WHERE `pxeName` = 'fog.reginput'"
);
$pdo->exec(
    "UPDATE `pxeMenu` SET `pxeParentID` = $subId, `pxeOrder` = 30 WHERE `pxeName` = 'fog.reg'"
);
$err = $runSteps([$step]);
$got = $tree();
$t->check('13. the step runs: ' . (string)$err, null === $err);
$t->check(
    '13. with fog.reg already in Registration, the profile entry joins it',
    ['fog.reginput', 'fog.reg', 'fog.reg.lab'] === ($got['fog.menu.registration'] ?? null)
    && 1 === $count('fog.menu.registration')
);

$t->finish();
