<?php
/**
 * The named schema step gh3584-retire-capone never offers an image with fewer
 * limits than Capone had (#3584).
 *
 * THE RISK. "Deploy by Hardware Model" offers the converted images with no
 * login. A menu password, a network limit or "Not Registered Hosts" on the
 * Capone menu item must hold there too. A limit that cannot be copied must stop
 * the conversion. An update that is interrupted and runs again must not forget
 * the limits, because the menu item is gone by then.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff and the steps this one requires: the step for each limit
 * that is copied, then for each one that is not. Then the step is interrupted
 * after each of its statements, the blank plugins row of a boot is inserted,
 * and the step runs again. The result is compared with a run that was not
 * interrupted. Last, every other named step runs, and requests go to the real
 * boot menu.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-named-gh3584-retire-capone-limits-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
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
    echo "SKIP schema gh3584 retire capone limits: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/capone-retire-db.php';

$database = 'fog_named_' . getmypid();
$rig = new CaponeRetireRig('schema-named-gh3584-retire-capone-limits-db', $database);
$pdo = $rig->pdo;
$t = $rig->t;
$rig->images();
// The step logs each line of its report. The checks read the audit row.
ini_set('error_log', '/dev/null');

$pdo->exec(
    'INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`) VALUES '
    . "(80, 'elsewhere', 'subnet', '10.9.8.0', 24, '10.9.8.1', '10.9.8.2'), "
    . "(81, 'bench', 'subnet', '192.0.2.0', 24, '192.0.2.1', '192.0.2.2')"
);
$deployID = (int)$pdo->query("SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.deploymodel'")->fetchColumn();
$t->check('setup: the entry is on the menu', $deployID > 0);
$hash = password_hash('pw', PASSWORD_DEFAULT);
$roleID = (int)$pdo->query('SELECT MIN(`rID`) FROM `roles`')->fetchColumn();
$userID = (int)$pdo->query('SELECT MIN(`uId`) FROM `users`')->fetchColumn();
$t->check('setup: there is a user to have set the password', $userID > 0);
$lock = static function (int $menuID) use ($pdo, $hash, $userID) {
    $pdo->prepare(
        "INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`, `pmpSetBy`, `pmpSetAt`) VALUES (?, ?, ?, '2026-01-02 03:04:05')"
    )->execute([$menuID, $hash, $userID]);
};
$stored = ["$hash|$userID|2026-01-02 03:04:05"];
$bind = static function (int $menuID, int $scopeID) use ($pdo) {
    $pdo->exec("INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES ($menuID, $scopeID)");
};
// A Capone item 990 in the submenu 992, itself in the submenu 991.
$item = static function (int $shown = 2) use ($pdo, $rig, $deployID, $roleID) {
    $rig->seed([['Latitude 5400', 901], ['T590', 902]]);
    $pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 2 WHERE `pxeID` = $deployID");
    $pdo->exec('DELETE FROM `pxeMenuPasswords`');
    $pdo->exec('DELETE FROM `pxeMenuScopes`');
    $pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeID` IN (990, 991, 992) OR `pxeName` = 'fog.capone'");
    $pdo->exec(
        'INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeParentID`) VALUES '
        . "(991, 'site.outer', 'Outer', 2, 1, NULL), (992, 'site.inner', 'Inner', 2, 1, 991), "
        . "(990, 'fog.capone', 'Capone Deploy', $shown, 0, 992)"
    );
    $pdo->exec("INSERT IGNORE INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES ($roleID, 'capone.view')");
};
// What limits fog.deploymodel now: the password row, the networks, and who
// sees it (2 is all hosts).
$held = static function () use ($pdo, $deployID): array {
    return [
        $pdo->query("SELECT CONCAT_WS('|', `pmpHash`, `pmpSetBy`, `pmpSetAt`) FROM `pxeMenuPasswords` WHERE `pmpMenuID` = $deployID")
            ->fetchAll(\PDO::FETCH_COLUMN),
        array_map('intval', $pdo->query(
            "SELECT `pmsScopeID` FROM `pxeMenuScopes` WHERE `pmsMenuID` = $deployID ORDER BY `pmsScopeID`"
        )->fetchAll(\PDO::FETCH_COLUMN)),
        (int)$pdo->query("SELECT `pxeRegOnly` FROM `pxeMenu` WHERE `pxeID` = $deployID")->fetchColumn()
    ];
};

// ---------------------------------------------------------------------------
// Limits that are copied.
// ---------------------------------------------------------------------------
$item();
$err = $rig->runStep();
$t->check(
    'an item with no limit converts, and nothing is copied: ' . (string)$err,
    null === $err && 2 === count($rig->models()) && [[], [], 2] === $held() && !$rig->says('carried over')
);

$item();
$lock(990);
$err = $rig->runStep();
$t->check(
    'the menu password is copied as it is stored: ' . (string)$err,
    null === $err && 2 === count($rig->models()) && [$stored, [], 2] === $held()
);
$t->check(
    'the report says so, and holds no hash',
    $rig->says('2 of 2 ', 'were carried over to "Deploy by Hardware Model": a menu password.') && !$rig->says('$2y$')
);

$item();
$bind(990, 80);
$bind(990, 81);
$err = $rig->runStep();
$t->check(
    'the networks are copied: ' . (string)$err,
    null === $err && 2 === count($rig->models()) && [[], [80, 81], 2] === $held()
    && $rig->says('carried over', 'only the networks elsewhere (10.9.8.0/24), bench (192.0.2.0/24)')
);

$item(0);
$err = $rig->runStep();
$t->check(
    '"Not Registered Hosts" is copied: ' . (string)$err,
    null === $err && 2 === count($rig->models()) && [[], [], 0] === $held()
    && $rig->says('2 of 2 ', 'were carried over to "Deploy by Hardware Model": shown only with "Not Registered Hosts".')
);

$item(0);
$lock(990);
$bind(990, 80);
$err = $rig->runStep();
$t->check(
    'all three limits are copied together: ' . (string)$err,
    null === $err && 2 === count($rig->models()) && [$stored, [80], 0] === $held()
    && $rig->says('carried over', 'a menu password; only the networks elsewhere (10.9.8.0/24); shown only with "Not Registered Hosts"')
);

// The images of others do not matter when there is no limit to carry.
$item();
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (7, 901)');
$err = $rig->runStep();
$t->check(
    'with no limit, a model with images changes nothing: ' . (string)$err,
    null === $err && 3 === count($rig->models())
);

// Nothing to convert: the entry gets no limit it does not need.
$item(0);
$lock(990);
$pdo->exec('UPDATE `capone` SET `cImageID` = 0');
$err = $rig->runStep();
$t->check(
    'no converted rule copies no limit: ' . (string)$err,
    null === $err && [[], [], 2] === $held() && !$rig->says('carried over')
);

// ---------------------------------------------------------------------------
// Limits that cannot be copied.
// ---------------------------------------------------------------------------
$none = static function (string $label, string ...$parts) use ($t, $rig, $held) {
    $before = [$held(), $rig->models()];
    $err = $rig->runStep();
    $t->check(
        "$label: nothing converts and nothing is copied: " . (string)$err,
        null === $err && $before === [$held(), $rig->models()]
    );
    $t->check("$label: the report says why", $rig->says('0 of 2 ', 'so no rule was converted', ...$parts));
};
foreach ([
    1 => 'Registered Hosts', 3 => 'Debug Options', 4 => 'Advanced Options', 5 => 'Advanced Login Required',
    6 => 'Pending Registered Hosts', 7 => 'Do not list on menu'
] as $shown => $label) {
    $item($shown);
    $none("an item shown with $shown", 'shown only with "' . $label . '"');
}
$t->check(
    'what the plugin left is still removed when nothing converts',
    [0, 0] === $rig->leftovers() && 0 === $rig->count("`pxeMenu` WHERE `pxeName` = 'fog.capone'")
);

// The parameters of an item run in place of its kernel line, so a check of the
// administrator's own can be in them.
$item();
$pdo->exec("UPDATE `pxeMenu` SET `pxeParams` = 'isset \${net9/mac} || goto s3cretMENU' WHERE `pxeID` = 990");
$none('an item with parameters', 'The limits: its own parameters.');
$t->check('the report does not hold the parameters', !$rig->says('s3cret'));
$item();
$pdo->exec("UPDATE `pxeMenu` SET `pxeParams` = ' \r\n ' WHERE `pxeID` = 990");
$err = $rig->runStep();
$t->check(
    'blank parameters are none: ' . (string)$err,
    null === $err && 2 === count($rig->models())
);

$above = 'a submenu above it has a limit';
$item();
$lock(992);
$none('a password on the submenu', $above, 'on the submenu "Inner": a menu password');
$item();
$bind(991, 80);
$none('a network on the submenu above it', $above, 'on the submenu "Outer": only the networks elsewhere');
$item();
$pdo->exec('UPDATE `pxeMenu` SET `pxeRegOnly` = 1 WHERE `pxeID` = 991');
$none('a submenu for registered hosts', $above, 'on the submenu "Outer": shown only with "Registered Hosts"');
$item(0);
$pdo->exec('UPDATE `pxeMenu` SET `pxeRegOnly` = 0 WHERE `pxeID` = 991');
$none('a submenu for unregistered hosts', $above, 'on the submenu "Outer": shown only with "Not Registered Hosts"');
$item();
$pdo->exec('UPDATE `pxeMenu` SET `pxeParentID` = 992 WHERE `pxeID` = 991');
$none('submenus in a loop', $above);

$own = 'that entry has limits of its own';
$item();
$lock(990);
$lock($deployID);
$none('an entry with its own password', 'The limits: a menu password.', $own);
$item();
$lock(990);
$bind($deployID, 81);
$none('an entry with its own network', $own);
$item(0);
$pdo->exec("UPDATE `pxeMenu` SET `pxeRegOnly` = 6 WHERE `pxeID` = $deployID");
$none('an entry for pending hosts only', $own);
$item();
$bind(990, 81);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Mine')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (7, 901)');
$none('a model that has images already', 'a hardware model has images already');
$item();
$lock(990);
$pdo->exec("UPDATE `pxeMenu` SET `pxeName` = 'away' WHERE `pxeID` = $deployID");
$none('no Deploy by Hardware Model entry', 'does not have that entry exactly once');
$pdo->exec("UPDATE `pxeMenu` SET `pxeName` = 'fog.deploymodel' WHERE `pxeID` = $deployID");
$item();
$lock(990);
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeRegOnly`) VALUES ('fog.capone', 'Second', 2)");
$none('two Capone items, one with a password', 'on one Capone item');

// ---------------------------------------------------------------------------
// An interruption after each statement, then a boot and a second run.
// ---------------------------------------------------------------------------
$state = static function () use ($rig, $held): array {
    return [
        'models' => $rig->models(),
        'limits' => $held(),
        'report' => $rig->report(),
        'plugins rows and settings' => $rig->leftovers(),
        'menu item' => $rig->count("`pxeMenu` WHERE `pxeName` = 'fog.capone'"),
        'role grants' => $rig->count("`rolePermissions` WHERE `rpName` = 'capone.view'")
    ];
};
$statements = count($rig->steps[CaponeRetireRig::STEP]['run']());
foreach ([
    'no limit' => [static function () use ($item) {
        $item();
    }, 2],
    'a copied limit' => [static function () use ($item, $lock, $bind) {
        $item(0);
        $lock(990);
        $bind(990, 80);
    }, 2],
    'a password on the submenu' => [static function () use ($item, $lock) {
        $item();
        $lock(992);
    }, 0]
] as $label => list($prepare, $converted)) {
    $prepare();
    $err = $rig->runStep();
    $whole = $state();
    $t->check(
        "$label: control, a run with no interruption: " . (string)$err,
        null === $err && $converted === count($whole['models']) && $rig->says("$converted of 2 ")
        && [0, 0] === $whole['plugins rows and settings'] && 0 === $whole['menu item'] && 0 === $whole['role grants']
    );
    for ($n = 1; $n < $statements; $n++) {
        $prepare();
        $err = $rig->runStep(CaponeRetireRig::STEP, $n);
        $rig->boot();
        $err = $err ?? $rig->runStep();
        $now = $state();
        $differs = array_keys(array_filter($whole, static function ($value, $key) use ($now): bool {
            return $value !== $now[$key];
        }, ARRAY_FILTER_USE_BOTH));
        $t->check(
            "$label: interrupted after statement $n, the next run ends the same: " . (string)$err
            . ' differs: ' . implode(', ', $differs),
            null === $err && [] === $differs
        );
    }
}

// ---------------------------------------------------------------------------
// The boot endpoint, after a conversion with a limit. The child is the one of
// deploy-by-model-db.test.php: it posts one request to the real boot menu, on
// this database, from the address 192.0.2.50.
// ---------------------------------------------------------------------------
foreach (array_keys($rig->steps) as $id) {
    if (CaponeRetireRig::STEP !== $id && !isset($rig->ran[$id])) {
        $err = $rig->runStep($id);
        $t->check("setup: $id runs: " . (string)$err, null === $err);
    }
}
$pdo->exec("SET SESSION sql_mode=''");
foreach ([
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (901, 960, '1'), (902, 960, '1')",
    "UPDATE `images` SET `imagePath` = `imageName`, `imageOSID` = 1 WHERE `imageID` IN (901, 902)"
] as $sql) {
    $pdo->exec($sql);
}
// Seeds are in place: run the step, and check that it ran.
$convert = static function (string $label) use ($rig, $t) {
    $err = $rig->runStep();
    $t->check("$label: the step converts: " . (string)$err, null === $err && 2 === count($rig->models()));
};
$boot = static function (array $fields = []) use ($pdo, $rig, $database): array {
    $pdo->exec('DELETE FROM `tasks`');
    $proc = proc_open(
        [
            PHP_BINARY,
            __DIR__ . '/deploy-by-model-db.test.php',
            '--menu',
            $database,
            http_build_query(
                $fields + [
                    'deploymodel' => '1', 'manufacturer' => 'Nobody', 'product' => 'Latitude 5400',
                    'mac0' => '00:11:22:33:44:99'
                ],
                // iPXE sends a space as %20. Its "+" is a plus.
                '',
                '&',
                PHP_QUERY_RFC3986
            )
        ],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    return [$rig->count('`tasks`'), $out];
};
$item();
$convert('control');
list($made, $out) = $boot();
$t->check(
    'control: with no limit the endpoint deploys the converted image [' . substr($out, 0, 300) . ']',
    1 === $made && false !== strpos($out, 'fogtoken=')
);

$item();
$lock(990);
$convert('a menu password');
list($made, $out) = $boot();
$t->check(
    'the endpoint refuses without the copied password [' . substr($out, 0, 300) . ']',
    0 === $made && false === strpos($out, 'fogtoken=') && false !== stripos($out, 'password')
);
list($made, $out) = $boot(["menupass$deployID" => 'wrong']);
$t->check('and with a wrong one [' . substr($out, 0, 300) . ']', 0 === $made && false !== strpos($out, 'That password is not valid.'));
list($made, $out) = $boot(["menupass$deployID" => 'pw']);
$t->check('the Capone password opens it [' . substr($out, 0, 300) . ']', 1 === $made);

foreach ([80 => 0, 81 => 1] as $scope => $expect) {
    $item();
    $bind(990, $scope);
    $convert("network $scope");
    list($made, $out) = $boot();
    $t->check(
        ($expect ? 'inside' : 'outside') . ' the copied network the endpoint '
        . ($expect ? 'deploys' : 'refuses') . ' [' . substr($out, 0, 300) . ']',
        $expect === $made && ($expect || false !== strpos($out, 'That menu is not available.'))
    );
}

// A pending machine passes with "All Hosts", and not with the copied "Not
// Registered Hosts". An unregistered one passes with both.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (912, 'pending', '1')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (912, '02:aa:00:00:09:12', '1')");
$pending = ['mac0' => '02:aa:00:00:09:12'];
foreach ([2 => 1, 0 => 0] as $shown => $expect) {
    $item($shown);
    $convert("an item shown with $shown");
    list($made, $out) = $boot($pending);
    $t->check(
        "an item shown with $shown: the endpoint " . ($expect ? 'deploys' : 'refuses') . ' a pending machine ['
        . substr($out, 0, 300) . ']',
        $expect === $made && ($expect || false !== strpos($out, 'This host must be registered'))
    );
    list($made, $out) = $boot();
    $t->check("an item shown with $shown: an unregistered machine deploys [" . substr($out, 0, 300) . ']', 1 === $made);
}

$t->finish();
