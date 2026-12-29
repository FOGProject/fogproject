<?php
/**
 * The named schema step gh4191-menu-empty-args moves the stock boot menu
 * entries that hold '' as their arguments into their submenus (#4191).
 *
 * THE RISK. gh3052-menu-submenus and gh3052-keyreg-into-tools leave such an
 * entry on top. The new step must move it, and must not move a row that an
 * administrator changed or put back, leave two submenus, or stop between the
 * Imaging entries and the WinPE submenu that follows them.
 *
 * WHAT THIS RUNS. Each case starts from the menu before gh3052-menu-submenus,
 * sets '' and an order on the nine entries, and runs the two old steps:
 *  1. The nine rows are still on top. The new step moves them, whatever their
 *     order is, and a second run changes nothing.
 *  2. A changed entry stays on top, and the other eight move.
 *  3. An entry that is not one to move: the order of the old steps, NULL
 *     arguments, another submenu, two rows with its name.
 *  4. A submenu with a menu password or a network scope, or one that is not
 *     the stock one, gets no entry.
 *  5. Two updaters make one submenu, also when both run at the same time.
 *  6. The WinPE submenu of 1.9 follows an entry into Imaging.
 *  7. A new install keeps its menu.
 *  8. A failed statement fails the step, which is then not recorded as run.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/menu-submenus-empty-args-db.test.php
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
    echo "SKIP menu submenus empty args: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('menu-submenus-empty-args-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);

require_once __DIR__ . '/lib/schema-placeholders.php';
fogDefineSchemaPlaceholders(dirname(__DIR__) . '/packages/web/commons/schema.php');
require_once __DIR__ . '/lib/rehearsal-runner.php';

$stepId = 'gh4191-menu-empty-args';
Schema::$namedFile = null;
$steps = array_column(Schema::namedSteps(), null, 'id');
$t->check('the step is in the shipped steps', isset($steps[$stepId]));
if (!isset($steps[$stepId])) {
    $t->finish();
}
$step = $steps[$stepId];
$oldSteps = [$steps['gh3052-menu-submenus'], $steps['gh3052-keyreg-into-tools']];
$before = array_slice(
    $steps,
    0,
    (int)array_search('gh3052-menu-submenus', array_keys($steps), true)
);

/**
 * Run statements of a step.
 *
 * @return string|null The first error, or null.
 */
$runStatements = static function (array $statements) use ($exec, $sink, $stepId): ?string {
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $stepId, $statements)) {
            return $sink->first() ?: 'a statement failed';
        }
    }
    return null;
};
/**
 * Run steps in order.
 *
 * @return string|null The first error, or null.
 */
$runSteps = static function (array $list) use ($runStatements): ?string {
    foreach ($list as $one) {
        \FOG\Db\DatabaseManager::forgetTableColumns();
        $err = $runStatements($one['run']());
        if (null !== $err) {
            return $one['id'] . ': ' . $err;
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
$t->check('the named steps before the old steps run: ' . (string)$err, null === $err);

// Only these tables change, so a case restores them and not the database.
$tables = ['pxeMenu', 'pxeMenuPasswords', 'pxeMenuScopes'];
foreach ($tables as $table) {
    $pdo->exec("CREATE TABLE `keep_$table` LIKE `$table`");
    $pdo->exec("INSERT INTO `keep_$table` SELECT * FROM `$table`");
}

// Each entry of the step: its submenu, and its order there.
$entries = [
    'fog.memtest' => ['fog.menu.tools', 20],
    'fog.keyreg' => ['fog.menu.tools', 60],
    'fog.fwinventory' => ['fog.menu.tools', 40],
    'fog.fwupdate' => ['fog.menu.tools', 50],
    'fog.deployimage' => ['fog.menu.imaging', 10],
    'fog.deployimagepin' => ['fog.menu.imaging', 20],
    'fog.multijoin' => ['fog.menu.imaging', 30],
    'fog.multijoinpin' => ['fog.menu.imaging', 40],
    'fog.enrollsecureboot' => ['fog.menu.secureboot', 10],
];
$imaging = array_keys(array_filter($entries, static function (array $to): bool {
    return 'fog.menu.imaging' === $to[0];
}));

$set = static function (string $name, string $assign) use ($pdo): void {
    $pdo->exec("UPDATE `pxeMenu` SET $assign WHERE BINARY `pxeName` = " . $pdo->quote($name));
};
/**
 * Start a case: the menu before the old steps, '' in the given entries, the
 * changes of the case, and then the two old steps.
 *
 * @param array         $names  The entries that get ''.
 * @param string        $assign More to set on each of them, or ''.
 * @param callable|null $change Changes to make before the old steps.
 *
 * @return string|null The first error, or null.
 */
$start = static function (
    array $names,
    string $assign = '',
    ?callable $change = null
) use (
    $pdo,
    $tables,
    $set,
    $runSteps,
    $oldSteps
): ?string {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($tables as $table) {
        $pdo->exec("DELETE FROM `$table`");
        $pdo->exec("INSERT INTO `$table` SELECT * FROM `keep_$table`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    foreach ($names as $name) {
        $set($name, "`pxeArgs` = ''" . ('' === $assign ? '' : ", $assign"));
    }
    if (null !== $change) {
        $change();
    }
    return $runSteps($oldSteps);
};
/**
 * Where each row is: name => [the parent's name, or 'top'; order; arguments].
 * Of two rows with one name, the later one counts.
 */
$menu = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query(
        "SELECT `m`.`pxeName`, IF(COALESCE(`m`.`pxeParentID`, 0) = 0, 'top', `p`.`pxeName`) AS `parent`, "
        . '`m`.`pxeOrder`, `m`.`pxeArgs` FROM `pxeMenu` `m` '
        . 'LEFT JOIN `pxeMenu` `p` ON `p`.`pxeID` = `m`.`pxeParentID` ORDER BY `m`.`pxeID`'
    )->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[$row[0]] = [$row[1], null === $row[2] ? null : (int)$row[2], $row[3]];
    }
    return $out;
};
/**
 * The given entries that are not in their submenu with the order of the old
 * steps and ''.
 */
$notMoved = static function (array $names) use ($menu, $entries): array {
    $now = $menu();
    return array_values(array_filter($names, static function ($name) use ($now, $entries) {
        return [$entries[$name][0], $entries[$name][1], ''] !== $now[$name];
    }));
};
/**
 * The given rows that are not on the top menu.
 */
$notOnTop = static function (array $names) use ($menu): array {
    $now = $menu();
    return array_values(array_filter($names, static function ($name) use ($now) {
        return 'top' !== $now[$name][0];
    }));
};
$count = static function (string $name) use ($pdo): int {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM `pxeMenu` WHERE BINARY `pxeName` = ' . $pdo->quote($name)
    )->fetchColumn();
};
$idOf = static function (string $name) use ($pdo): int {
    return (int)$pdo->query(
        'SELECT `pxeID` FROM `pxeMenu` WHERE BINARY `pxeName` = ' . $pdo->quote($name)
    )->fetchColumn();
};
$sum = static function () use ($pdo): string {
    return (string)$pdo->query('CHECKSUM TABLE `pxeMenu`')->fetch(\PDO::FETCH_ASSOC)['Checksum'];
};
$addSubmenu = static function (string $name, string $desc, int $order = 1) use ($pdo): void {
    $pdo->exec(
        'INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeOrder`, `pxeSubmenu`) '
        . 'VALUES (' . $pdo->quote($name) . ', ' . $pdo->quote($desc) . ", 2, $order, 1)"
    );
};
$all = array_keys($entries);

// 1. The nine entries move, whatever their order is.
$orders = [
    'the order of the schema' => '',
    'no order' => '`pxeOrder` = NULL',
    'the order of a drag' => '`pxeOrder` = 3',
];
foreach ($orders as $what => $assign) {
    $err = $start($all, $assign);
    $t->check(
        "1. ($what) the nine rows are on top after the two old steps: "
        . $err . implode(', ', $notOnTop($all)),
        null === $err && [] === $notOnTop($all)
    );
    $err = $runSteps([$step]);
    $t->check(
        "1. ($what) each one moves, with the order of the old steps, and keeps '': "
        . $err . implode(', ', $notMoved($all)),
        null === $err && [] === $notMoved($all)
    );
    $sumBefore = $sum();
    $err = $runSteps([$step]);
    $t->check(
        "1. ($what) a second run changes nothing: " . $err,
        null === $err && $sumBefore === $sum()
    );
}
$t->check(
    '1. the step makes the missing Imaging submenu as the old steps make one',
    ['Imaging', '', '2', null, '0', '0', '', '1', null, '1', null] === array_map(
        static function ($value) {
            return null === $value ? null : (string)$value;
        },
        (array)$pdo->query(
            'SELECT `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeDefault`, `pxeHotKeyEnable`, '
            . '`pxeKeySequence`, `pxeOrder`, `pxeParentID`, `pxeSubmenu`, `pxeWinpeID` '
            . "FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.imaging'"
        )->fetch(\PDO::FETCH_NUM)
    )
);

// 2. A changed entry stays, and the others move.
$edits = [
    'another description' => "`pxeDesc` = 'My entry'",
    'a description in other case' => '`pxeDesc` = UPPER(`pxeDesc`)',
    'other parameters' => "`pxeParams` = CONCAT(`pxeParams`, 'echo x')",
    'other arguments' => "`pxeArgs` = 'mode=x'",
    'arguments of one space' => "`pxeArgs` = ' '",
    'a hotkey' => "`pxeHotKeyEnable` = 1, `pxeKeySequence` = 'k'",
    'a key sequence that is off' => "`pxeKeySequence` = 'k'",
    'a default' => '`pxeDefault` = 1',
    'another regMenu' => '`pxeRegOnly` = 3',
    'the submenu flag' => '`pxeSubmenu` = 1',
    'WinPE media' => '`pxeWinpeID` = 999',
];
foreach ($edits as $what => $assign) {
    foreach (['fog.memtest', 'fog.deployimage'] as $name) {
        $err = $start($all, '', static function () use ($pdo, $set, $name, $assign): void {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $set($name, $assign);
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        });
        $was = $menu()[$name];
        $err = $err ?? $runSteps([$step]);
        $left = $notMoved(array_values(array_diff($all, [$name])));
        $t->check(
            "2. $name with $what stays as it is, the others move: " . $err . implode(', ', $left),
            null === $err && 'top' === $was[0] && $was === $menu()[$name] && [] === $left
        );
    }
}
$err = $start($all, "`pxeParams` = REPLACE(`pxeParams`, CHAR(10), CONCAT(CHAR(13), CHAR(10)))");
$crRows = (int)$pdo->query(
    "SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeArgs` = '' AND LOCATE(CHAR(13), `pxeParams`) > 0"
)->fetchColumn();
$err = $err ?? $runSteps([$step]);
$t->check(
    '2. an entry with CRLF line ends in its parameters moves (#3054): ' . $err . implode(', ', $notMoved($all)),
    null === $err && 7 === $crRows && [] === $notMoved($all)
);

// 3. Rows that are not ones to move.
$err = $start($all, '', static function () use ($set, $entries): void {
    foreach ($entries as $name => list(, $order)) {
        $set($name, "`pxeOrder` = $order");
    }
});
$sumBefore = $sum();
$err = $err ?? $runSteps([$step]);
$t->check(
    "3. each entry with '' and the order of the old steps stays on top, and no submenu is made: "
    . $err . implode(', ', $notOnTop($all)),
    null === $err && [] === $notOnTop($all) && $sumBefore === $sum()
);

$err = $start([]);
$moved = [] === array_filter($all, static function ($name) use ($menu, $entries) {
    return $entries[$name][0] !== $menu()[$name][0];
});
foreach ($all as $name) {
    $set($name, '`pxeParentID` = NULL, `pxeOrder` = 3');
}
$sumBefore = $sum();
$err = $err ?? $runSteps([$step]);
$t->check(
    '3. an entry with NULL that an administrator moved back stays on top: ' . $err,
    null === $err && $moved && [] === $notOnTop($all) && $sumBefore === $sum()
);

$err = $start($all, '', static function () use ($addSubmenu, $set, $idOf, $all): void {
    $addSubmenu('my.menu', 'My menu');
    foreach ($all as $name) {
        $set($name, '`pxeParentID` = ' . $idOf('my.menu'));
    }
});
$sumBefore = $sum();
$err = $err ?? $runSteps([$step]);
$t->check(
    '3. an entry in another submenu stays there: ' . $err,
    null === $err && 'my.menu' === $menu()['fog.memtest'][0] && $sumBefore === $sum()
);

$err = $start($all, '', static function () use ($pdo): void {
    $pdo->exec(
        'INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`) '
        . 'SELECT `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs` '
        . "FROM `pxeMenu` WHERE `pxeName` = 'fog.memtest'"
    );
});
$err = $err ?? $runSteps([$step]);
$t->check(
    '3. two rows with the name of one entry stay on top: ' . $err,
    null === $err && 2 === (int)$pdo->query(
        "SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeName` = 'fog.memtest' AND `pxeParentID` IS NULL"
    )->fetchColumn()
);

// 4. A submenu that the step does not use.
$subs = [
    'fog.menu.tools' => 'Tools',
    'fog.menu.imaging' => 'Imaging',
    'fog.menu.secureboot' => 'Secure Boot Enrollment',
];
$blocks = [
    'a menu password' => static function (int $id) use ($pdo): void {
        $pdo->exec("INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES ($id, 'x')");
    },
    'a network scope' => static function (int $id) use ($pdo): void {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec("INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES ($id, 1)");
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    },
    'another regMenu' => static function (int $id) use ($pdo): void {
        $pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 1 WHERE `pxeID` = $id");
    },
    'another description' => static function (int $id) use ($pdo): void {
        $pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'Mine' WHERE `pxeID` = $id");
    },
    'no submenu flag' => static function (int $id) use ($pdo): void {
        $pdo->exec("UPDATE `pxeMenu` SET `pxeSubmenu` = 0 WHERE `pxeID` = $id");
    },
];
foreach ($subs as $sub => $desc) {
    $in = array_keys(array_filter($entries, static function (array $to) use ($sub): bool {
        return $sub === $to[0];
    }));
    foreach ($blocks as $what => $block) {
        $err = $start($all, '', static function () use ($addSubmenu, $sub, $desc): void {
            $addSubmenu($sub, $desc);
            $addSubmenu('fog.menu.winpe', 'WinPE', 50);
        });
        $block($idOf($sub));
        $err = $err ?? $runSteps([$step]);
        $left = $notMoved(array_values(array_diff($all, $in)));
        $t->check(
            "4. $sub with $what gets no entry, the others move: "
            . $err . implode(', ', array_merge($notOnTop($in), $left)),
            null === $err && [] === $notOnTop($in) && [] === $left && 1 === $count($sub)
        );
        if ('fog.menu.imaging' === $sub) {
            $t->check(
                "4. $sub with $what: the WinPE submenu stays on top",
                [] === $notOnTop(['fog.menu.winpe'])
            );
        }
    }
}

// 5. Two updaters.
$err = $start($all);
$first = $step['run']();
$second = $step['run']();
foreach ($first as $i => $statement) {
    $err = $err ?? $runStatements([$statement]) ?? $runStatements([$second[$i]]);
}
$t->check(
    '5. two updaters that run statement by statement make one submenu of each: ' . $err,
    null === $err && [] === $notMoved($all)
    && [1, 1, 1] === array_map($count, array_keys($subs))
);

// The other updater is a process of its own: it makes the submenu, moves an
// entry, and commits a second later, while the step already runs.
$err = $start($all);
$rival = proc_open(
    [PHP_BINARY, '-r', <<<'PHP'
        $user = getenv('FOG_TEST_USER');
        $pass = getenv('FOG_TEST_PASS');
        $pdo = new PDO(
            preg_replace('/;?dbname=[^;]*/i', '', getenv('FOG_TEST_DSN')) . ';dbname=' . $argv[1],
            false === $user ? 'root' : $user,
            false === $pass ? '' : $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->beginTransaction();
        $pdo->exec(
            'INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeOrder`, `pxeSubmenu`) '
            . "VALUES ('fog.menu.imaging', 'Imaging', 2, 1, 1)"
        );
        $pdo->exec(
            'UPDATE `pxeMenu` SET `pxeOrder` = 10, `pxeParentID` = ' . $pdo->lastInsertId()
            . " WHERE `pxeName` = 'fog.deployimage'"
        );
        echo "open\n";
        sleep(1);
        $pdo->commit();
        PHP, $base],
    [1 => ['pipe', 'w']],
    $pipes
);
$open = "open\n" === fgets($pipes[1]);
$err = $err ?? $runSteps([$step]);
fclose($pipes[1]);
$rivalExit = proc_close($rival);
$t->check(
    '5. the step waits for another updater, and uses the submenu that it made: ' . $err,
    null === $err && $open && 0 === $rivalExit
    && 1 === $count('fog.menu.imaging') && [] === $notMoved($all)
);

// 6. The WinPE submenu, as gh3104-winpe-submenu of 1.9 makes it.
$addWinpe = static function () use ($addSubmenu): void {
    $addSubmenu('fog.menu.winpe', 'WinPE', 50);
};
$err = $start($all, '', $addWinpe);
$err = $err ?? $runSteps([$step]);
$t->check(
    '6. the WinPE submenu moves into Imaging with the entries, and keeps its order: ' . $err,
    null === $err && ['fog.menu.imaging', 50] === array_slice($menu()['fog.menu.winpe'], 0, 2)
    && [] === $notMoved($all)
);

$err = $start(['fog.multijoin'], '', $addWinpe);
$hadImaging = 1 === $count('fog.menu.imaging');
$err = $err ?? $runSteps([$step]);
$t->check(
    '6. it also moves when an old step made the Imaging submenu: ' . $err,
    null === $err && $hadImaging && [] === $notMoved(['fog.multijoin'])
    && ['fog.menu.imaging', 50] === array_slice($menu()['fog.menu.winpe'], 0, 2)
);

$err = $start(array_values(array_diff($all, $imaging)), '', $addWinpe);
$hadImaging = 1 === $count('fog.menu.imaging');
$err = $err ?? $runSteps([$step]);
$t->check(
    '6. it stays when no entry moves into Imaging: ' . $err,
    null === $err && $hadImaging && [] === $notOnTop(['fog.menu.winpe'])
    && [] === $notMoved(array_values(array_diff($all, $imaging)))
);

$winpeEdits = [
    'another order' => '`pxeOrder` = 40',
    'no order' => '`pxeOrder` = NULL',
    'another description' => "`pxeDesc` = 'My WinPE'",
    'another regMenu' => '`pxeRegOnly` = 1',
    'no submenu flag' => '`pxeSubmenu` = 0',
    'a default' => '`pxeDefault` = 1',
    'a hotkey' => '`pxeHotKeyEnable` = 1',
    'a key sequence' => "`pxeKeySequence` = 'w'",
    'WinPE media' => '`pxeWinpeID` = 999',
];
foreach ($winpeEdits as $what => $assign) {
    $err = $start($all, '', static function () use ($pdo, $addWinpe, $set, $assign): void {
        $addWinpe();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $set('fog.menu.winpe', $assign);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    });
    $err = $err ?? $runSteps([$step]);
    $t->check(
        "6. a WinPE submenu with $what stays on top, the entries move: " . $err,
        null === $err && [] === $notOnTop(['fog.menu.winpe']) && [] === $notMoved($all)
    );
}
$err = $start($all, '', static function () use ($addWinpe): void {
    $addWinpe();
    $addWinpe();
});
$err = $err ?? $runSteps([$step]);
$t->check(
    '6. two rows with its name stay on top: ' . $err,
    null === $err && [] === $notMoved($all) && 2 === (int)$pdo->query(
        "SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeName` = 'fog.menu.winpe' AND `pxeParentID` IS NULL"
    )->fetchColumn()
);

// 7. A new install.
$err = $start([]);
$sumBefore = $sum();
$err = $err ?? $runSteps([$step]);
$t->check(
    '7. a new install keeps the menu that the old steps give: ' . $err,
    null === $err && $sumBefore === $sum()
);

// 8. A failed statement, through the real updater loop. The ledger holds
// every other step, so the loop runs this one only.
$t->check('8. the ledger is there', null === Schema::ensureNamedLedger());
foreach (array_diff(array_keys($steps), [$stepId]) as $id) {
    Schema::recordNamed($id);
}
$recorded = static function () use ($pdo, $stepId): bool {
    return 1 === (int)$pdo->query(
        'SELECT COUNT(*) FROM `schemaNamedSteps` WHERE `snsID` = ' . $pdo->quote($stepId)
    )->fetchColumn();
};
$refuse = static function (string $name) use ($pdo): void {
    $pdo->exec(
        'CREATE TRIGGER `t4191_refuse` BEFORE UPDATE ON `pxeMenu` FOR EACH ROW '
        . "BEGIN IF OLD.`pxeName` = '$name' THEN "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
    );
};
$failures = [
    'the read of the menu' => [
        static function () use ($pdo): void {
            $pdo->exec('RENAME TABLE `pxeMenu` TO `away_pxeMenu`');
        },
        static function () use ($pdo): void {
            $pdo->exec('RENAME TABLE `away_pxeMenu` TO `pxeMenu`');
        },
    ],
    'the read of the menu passwords' => [
        static function () use ($pdo): void {
            $pdo->exec('RENAME TABLE `pxeMenuPasswords` TO `away_pxeMenuPasswords`');
            $pdo->exec('CREATE TABLE `pxeMenuPasswords` (`x` int)');
        },
        static function () use ($pdo): void {
            $pdo->exec('DROP TABLE `pxeMenuPasswords`');
            $pdo->exec('RENAME TABLE `away_pxeMenuPasswords` TO `pxeMenuPasswords`');
        },
    ],
    'the move of the WinPE submenu' => [
        static function () use ($refuse): void {
            $refuse('fog.menu.winpe');
        },
        static function () use ($pdo): void {
            $pdo->exec('DROP TRIGGER `t4191_refuse`');
        },
    ],
];
foreach ($failures as $what => list($break, $mend)) {
    $err = $start($all, '', $addWinpe);
    $sumBefore = $sum();
    $break();
    $sink->reset();
    $out = Schema::runNamedSteps($exec);
    $noted = $recorded();
    $mend();
    $t->check(
        "8. $what fails: the step fails, is not recorded, and moves nothing: " . $err . $out['error'],
        null === $err && $stepId === $out['failed'] && [] === $out['ran']
        && $sink->count() > 0 && !$noted && $sumBefore === $sum()
    );
    $out = Schema::runNamedSteps($exec);
    $t->check(
        "8. $what works again: the next run moves every row, and is recorded: " . $out['error'],
        [$stepId] === $out['ran'] && $recorded() && [] === $notMoved($all)
        && 'fog.menu.imaging' === $menu()['fog.menu.winpe'][0]
    );
    $pdo->exec('DELETE FROM `schemaNamedSteps` WHERE `snsID` = ' . $pdo->quote($stepId));
}

$t->finish();
