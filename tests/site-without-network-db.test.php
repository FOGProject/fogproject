<?php
/**
 * A site with no network, on a real database (#3688).
 *
 * THE RISK. The step makes nsNetwork and nsPrefix nullable. A step that is not
 * idempotent breaks the second update, and one that changes data changes a
 * live scope. A manager that stores '' and 0 instead of NULL lets only one such
 * site exist, because of the unique key. A menu limit read that drops such a
 * row makes its entry unlimited, so everyone sees it.
 *
 * Runs the shipped step on networkScopes in its shape before the step, twice,
 * then NetworkScopeManager on the result.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/site-without-network-db.test.php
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
    echo "SKIP site without network: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('site-without-network-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;
use FOG\Managers\NetworkScopeManager;
use FOG\Net\NetworkScopes as N;

$t = new FogChecks();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$new = $manifest['tables']['networkScopes']['create'];
$old = str_replace(
    ['`nsNetwork` varchar(45) DEFAULT NULL', '`nsPrefix` tinyint(3) unsigned DEFAULT NULL'],
    ['`nsNetwork` varchar(45) NOT NULL', '`nsPrefix` tinyint(3) unsigned NOT NULL'],
    $new,
    $replaced
);
if (!$t->check('the manifest has both columns as DEFAULT NULL', 2 === $replaced)) {
    $t->finish();
}
$pdo->exec(portableCreate($pdo, $old));
foreach (['networkScopeNodes', 'pxeMenuScopes', 'nfsGroups', 'nfsGroupMembers'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}
$pdo->exec(
    'INSERT INTO `networkScopes` (`nsName`,`nsKind`,`nsNetwork`,`nsPrefix`,`nsRangeStart`,`nsRangeEnd`) '
    . "VALUES ('Branch','relay','10.20.0.0',24,'10.20.0.10','10.20.0.20'),('Student','relay','10.21.0.0',24,'','')"
);
$rows = function () use ($pdo) {
    return $pdo->query('SELECT * FROM `networkScopes` ORDER BY `nsID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$show = function (string $table = 'networkScopes') use ($pdo): string {
    $create = (string)$pdo->query("SHOW CREATE TABLE `$table`")->fetch(\PDO::FETCH_NUM)[1];
    return preg_replace(['/ AUTO_INCREMENT=\d+/', "/`$table`/"], ['', '`T`'], $create);
};
$before = $rows();

// ---- A: the step ----------------------------------------------------------------
Schema::$namedFile = null;
$steps = array_column(Schema::namedSteps(), null, 'id');
$id = 'gh3688-site-without-network';
if (!$t->check('the step is shipped', isset($steps[$id]))) {
    $t->finish();
}
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$run = static function () use ($steps, $id, $exec, $sink): array {
    FOG\Db\DatabaseManager::forgetTableColumns();
    $sink->reset();
    $statements = $steps[$id]['run']();
    foreach ($statements as $statement) {
        $exec($statement, $id, $statements);
    }
    return $sink->errors;
};
$t->check('the step runs on the old table', [] === $run());
$first = $show();
$t->check('the step runs a second time', [] === $run());
$t->check('the second run changes nothing', $first === $show());
$t->check('no row changes', $before === $rows());
$pdo->exec(portableCreate($pdo, str_replace('`networkScopes`', '`fresh`', $new)));
$t->check('an upgraded table is the table of the manifest', $first === $show('fresh'));

// ---- B: the manager -----------------------------------------------------------------
$mgr = new NetworkScopeManager();
$site = ['name' => 'Annex 1', 'description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '', 'network' => '',
    'prefix' => 0, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '', 'dns' => '', 'leaseTime' => null, 'family' => 'v4',
    'enabled' => true, 'storageNodeIDs' => [4]];
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`,`ngName`) VALUES (2,'siteb')");
$a = $mgr->add($site, 1);
$b = $mgr->add(['name' => 'Annex 2', 'storageNodeIDs' => [], 'storageGroupID' => 2] + $site, 1);
$raw = function ($id) use ($pdo) {
    return $pdo->query('SELECT `nsNetwork`,`nsPrefix`,`nsEnabled` FROM `networkScopes` WHERE `nsID` = ' . (int)$id)->fetch(\PDO::FETCH_NUM);
};
$isNone = function ($id) use ($raw) {
    list($network, $prefix, $on) = $raw($id);
    return null === $network && null === $prefix && 0 === (int)$on;
};
$t->check('two such sites are stored at once, NULL in both columns and disabled', $a > 0 && $b > 0 && $isNone($a) && $isNone($b));
$found = $mgr->find($a);
$t->check('find() gives "" and 0, never null, and the nodes', '' === $found['network'] && 0 === $found['prefix'] && [4] === $found['storageNodeIDs']);

$refuses = function (callable $write) use ($rows) {
    $was = $rows();
    try {
        $write();
    } catch (\InvalidArgumentException $e) {
        return $was === $rows();
    }
    return false;
};
$t->check('add() refuses one with no nodes', $refuses(function () use ($mgr, $site) {
    $mgr->add(['name' => 'X', 'storageNodeIDs' => []] + $site, 1);
}));
$t->check('add() refuses one with a registration profile', $refuses(function () use ($mgr, $site) {
    $mgr->add(['name' => 'X', 'regProfileID' => 7] + $site, 1);
}));
$t->check('add() refuses one with a range', $refuses(function () use ($mgr, $site) {
    $mgr->add(['name' => 'X', 'rangeStart' => '10.1.0.1', 'rangeEnd' => '10.1.0.9'] + $site, 1);
}));

// The network set and cleared by edit.
$student = ['name' => 'Student'] + $site;
$mgr->edit($a, ['network' => '10.30.0.0', 'prefix' => 24] + $site);
$t->check('edit() sets a network', ['10.30.0.0', 24] === [$raw($a)[0], (int)$raw($a)[1]]);
$mgr->edit($a, $site);
$t->check('edit() clears it again', null === $raw($a)[0] && null === $raw($a)[1]);
$pdo->exec('INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) VALUES (11,2)');
$t->check('edit() refuses to clear the network of a menu limit', $refuses(function () use ($mgr, $student) {
    $mgr->edit(2, $student);
}));

// ---- B2: another save between the read of the caller and the write --------------------
// The second connection commits after the caller read the row, so the refusal
// can come only from the locked read inside the write.
$other = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ';dbname=fog_named_' . getmypid(),
    getenv('FOG_TEST_USER') ?: 'root',
    getenv('FOG_TEST_PASS') ?: '',
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
// The outer transaction reads both tables first, which fixes its snapshot. A
// plain read after that would miss the other save. MariaDB 11.6+
// (innodb_snapshot_isolation) refuses the locking read of such a row with
// error 1020 before the check decides, and nothing is written either way. On
// any other server a database error means the locking read itself is broken.
$isMaria = false !== stripos((string)$pdo->query('SELECT VERSION()')->fetchColumn(), 'mariadb');
$behind = function (string $change, callable $write, string $want) use ($pdo, $other, $rows, $isMaria) {
    $code = '';
    try {
        FogTestHarness::getStatic('FOGBase', 'DB')->transaction(function () use ($pdo, $other, $change, $write, $rows) {
            $rows();
            $pdo->query('SELECT * FROM `pxeMenuScopes`')->fetchAll();
            $other->exec($change);
            $write();
        });
    } catch (\Throwable $e) {
        $code = $e->getMessage();
    }
    return $want === $code || ($isMaria && false !== strpos($code, 'General error: 1020 '));
};
$branch = $mgr->add(['name' => 'Raced', 'network' => '10.40.0.0', 'prefix' => 24] + $site, 1);
$clear = function () use ($mgr, $site, $branch) {
    $mgr->edit($branch, ['name' => 'Raced'] + $site);
};
$kept = function () use ($raw, $branch) {
    return '10.40.0.0' === $raw($branch)[0];
};
$t->check(
    'a registration profile bound after the read refuses the clearing',
    $behind("UPDATE `networkScopes` SET `nsRegProfileID` = 7 WHERE `nsID` = $branch", $clear, 'profile_bound') && $kept()
);
$other->exec("UPDATE `networkScopes` SET `nsRegProfileID` = NULL WHERE `nsID` = $branch");
$t->check(
    'a menu limit set after the read refuses the clearing',
    $behind("INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) VALUES (21,$branch)", $clear, 'menu_limit') && $kept()
);
$other->exec('DELETE FROM `pxeMenuScopes` WHERE `pmsMenuID` = 21');
$t->check(
    'a range set after the read refuses the clearing',
    $behind(
        "UPDATE `networkScopes` SET `nsRangeStart` = '10.40.0.5', `nsRangeEnd` = '10.40.0.9' WHERE `nsID` = $branch",
        $clear,
        'range_no_network'
    ) && $kept()
);
$other->exec("UPDATE `networkScopes` SET `nsRangeStart` = '', `nsRangeEnd` = '' WHERE `nsID` = $branch");
$mgr->setMenuScopes(22, [2]);
$t->check(
    'a network cleared after the read refuses the menu limit, and the limits of the entry stay',
    $behind("UPDATE `networkScopes` SET `nsNetwork` = NULL, `nsPrefix` = NULL WHERE `nsID` = $branch", function () use ($mgr, $branch) {
        $mgr->setMenuScopes(22, [2, $branch]);
    }, get_class($mgr)::noNetworkLimitText()) && [2] === $mgr->menuScopeIDs(22)
);
$other->exec("UPDATE `networkScopes` SET `nsNetwork` = '10.40.0.0', `nsPrefix` = 24 WHERE `nsID` = $branch");
// Both writes hold the scope row until they commit. NOWAIT answers at once.
$held = function (callable $write) use ($other, $branch) {
    $locked = false;
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(function () use ($write, $other, $branch, &$locked) {
        $write();
        try {
            $other->query("SELECT `nsID` FROM `networkScopes` WHERE `nsID` = $branch FOR UPDATE NOWAIT")->fetchAll();
        } catch (\PDOException $e) {
            $locked = in_array((int)$e->errorInfo[1], [1205, 3572], true);
        }
    });
    return $locked;
};
$t->check('setMenuScopes() holds the scope row', $held(function () use ($mgr, $branch) {
    $mgr->setMenuScopes(23, [$branch]);
}) && [$branch] === $mgr->menuScopeIDs(23));
$mgr->setMenuScopes(23, []);
$t->check('edit() holds the scope row, and clears it when nothing uses it', $held($clear) && null === $raw($branch)[0]);
$mgr->remove($branch);
$mgr->setMenuScopes(22, []);

// ---- C: the readers -----------------------------------------------------------------
// Rows that no writer makes: such a site as a menu limit, and one turned on.
$pdo->exec("INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) VALUES (12,$a)");
$pdo->exec("UPDATE `networkScopes` SET `nsEnabled` = 1 WHERE `nsID` = $a");
$limits = [];
foreach ((array)$mgr->menuLimits() as $limit) {
    $limits[(int)$limit['menuID']][] = $limit;
}
$t->check('menuLimits() keeps the row, so its entry stays limited', isset($limits[11], $limits[12]));
$open = 0;
foreach (['10.21.0.5', '0.0.0.0', '::', '2001:db8::1'] as $ip) {
    $open += null === N::scopeForAddress($ip, $limits[12] ?? [['network' => $ip, 'prefix' => 32]]) ? 0 : 1;
}
$t->check('no address satisfies that limit', 0 === $open);
$on = $mgr->enabled();
$t->check('enabled(), which the DHCP file writer reads, leaves it out', ['Branch', 'Student'] === array_column($on, 'name'));
$t->check('the DHCP file has no line for it', false === strpos(N::render($on), 'v4 ' . $a . ' '));
$t->check('no address finds it in the whole list', null === N::scopeForAddress('0.0.0.0', $mgr->all()) && null === N::scopeForAddress('::', $mgr->all()));

$t->finish();
