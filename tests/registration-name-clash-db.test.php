<?php
/**
 * An FOS registration never merges into a host that holds its name (#2928,
 * scorecard row 76).
 *
 * THE BUG THIS GUARDS. Registration saved the new host with the upsert
 * (INSERT ... ON DUPLICATE KEY UPDATE) on `hostName`. A taken name, then, was
 * not refused: the existing host took the caller's MAC as a primary MAC, lost
 * its group list and had its description, image and inventory replaced. Three
 * paths reach it with no race at all, from an anonymous FOS POST:
 *
 *  - _quickRegAuto() with a name pattern that has no `*`: the name is the
 *    pattern with the posted serial in it;
 *  - _quickReg(): the name is the MAC without separators;
 *  - _fullReg(): only a race between its exists() check and the save.
 *
 * Each save is a plain INSERT now. A clash answers with text and writes
 * nothing: _fullReg() the existing "Hostname already used, please try again",
 * the quick paths one message that names no value.
 *
 * This runs the real private methods in process, through reflection, against
 * a real scratch database (tests/lib/api-write-safety-db.php), and dumps the
 * victim's rows before and after. The controls run first: a free name still
 * registers. The one race case runs last, because the race seam in
 * tests/lib/api-route-cgi.php fires once per process.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/registration-name-clash-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registration name clash: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('registration-name-clash-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// getSetting() caches per process, so one pattern serves every case.
$setting = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
    . "VALUES (?, '', ?, 'Test') ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
);
foreach (
    [
        'FOG_QUICKREG_AUTOPOP' => '1',
        'FOG_QUICKREG_SYS_NAME' => 'PC-{SYSSERIAL}',
        'FOG_QUICKREG_IMG_WHEN_REG' => '0',
        'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
        'FOG_QUICKREG_GROUP_ASSOC' => '',
        'FOG_QUICKREG_IMG_ID' => '0',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}

$addHost = static function ($name, $mac, $description) use ($pdo) {
    $pdo->prepare('INSERT INTO `hosts` (`hostName`, `hostDesc`) VALUES (?, ?)')
        ->execute([$name, $description]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (?, ?, 1, 0)'
    )->execute([$id, $mac]);
    $pdo->prepare('INSERT INTO `inventory` (`iHostID`, `iPrimaryUser`) VALUES (?, ?)')
        ->execute([$id, 'victim-user']);

    return $id;
};
$dump = static function () use ($pdo) {
    $out = [];
    foreach (['hosts', 'hostMAC', 'inventory', 'groupMembers'] as $table) {
        $out[$table] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_ASSOC);
    }

    return json_encode($out);
};
$count = static function ($name) use ($pdo) {
    $s = $pdo->prepare('SELECT COUNT(*) FROM `hosts` WHERE `hostName` = ?');
    $s->execute([$name]);

    return (int)$s->fetchColumn();
};
/**
 * Runs one private Registration method for one machine.
 *
 * @param string $method the method
 * @param string $mac    the machine's primary MAC
 * @param array  $post   the POST body
 *
 * @return string what the registration echoed
 */
$register = static function ($method, $mac, array $post) {
    $reg = (new \ReflectionClass(\FOG\Boot\Registration::class))
        ->newInstanceWithoutConstructor();
    foreach (
        [
            'PriMAC' => $mac,
            'MACs' => [],
            'macsimple' => strtolower(str_replace(':', '', $mac)),
            'description' => 'test',
        ] as $prop => $value
    ) {
        $p = new \ReflectionProperty($reg, $prop);
        $p->setAccessible(true);
        $p->setValue($reg, $value);
    }
    // FOS posts these base64-encoded; stripAndDecode() undoes it.
    $_POST = array_map('base64_encode', $post);
    $run = new \ReflectionMethod($reg, $method);
    $run->setAccessible(true);
    ob_start();
    try {
        $run->invoke($reg);
    } catch (\Throwable $e) {
        echo 'THREW: ' . $e->getMessage();
    }

    return ob_get_clean();
};

// Controls: a free name registers, on each path.
$out = $register('_quickRegAuto', '52:54:00:29:28:01', ['sysserial' => 'FREE-1']);
$t->check('control: quick registration with a free name answers Done (got: ' . $out . ')', 'Done, without imaging!' === $out);
$t->check('control: the quick host exists', 1 === $count('PC-FREE-1'));
$out = $register('_quickReg', '52:54:00:29:28:02', []);
$t->check('control: _quickReg with a free MAC name answers Done (got: ' . $out . ')', 'Done, without imaging!' === $out);
$t->check('control: the MAC-named host exists', 1 === $count('525400292802'));
$out = $register('_fullReg', '52:54:00:29:28:05', ['host' => 'full-free', 'primaryuser' => 'jdoe']);
$t->check('control: the full registration of a free name makes the host (got: ' . $out . ')', 1 === $count('full-free'));
// #3089: a machine that registers here belongs to this server. The primary
// user that a person types makes an inventory row, and that is no hardware
// report.
$origins = $pdo->query(
    "SELECT `hostName`, `hostExportOrigin` FROM `hosts` WHERE `hostName` IN ('PC-FREE-1', '525400292802', 'full-free')"
    . ' ORDER BY `hostName`'
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'control: each registered host is marked local, got ' . json_encode($origins),
    ['local', 'local', 'local'] === array_values($origins)
);
$typed = $pdo->query(
    'SELECT `iPrimaryUser`, `iObservedAt` FROM `inventory` JOIN `hosts` ON `iHostID` = `hostID`'
    . " WHERE `hostName` = 'full-free'"
)->fetch(\PDO::FETCH_NUM);
$t->check('control: a typed primary user sets no collection time, got ' . json_encode($typed), ['jdoe', null] === $typed);

// _quickRegAuto: a host already holds the name the pattern builds. No race.
$addHost('PC-ABC-123', '02:00:00:00:29:a1', 'victim one');
$before = $dump();
$out = $register('_quickRegAuto', '52:54:00:29:28:a1', ['sysserial' => 'abc-123']);
$t->check(
    '_quickRegAuto: the taken name is refused with the new text (got: ' . $out . ')',
    0 === strpos($out, 'Quick registration stopped: a host with this name already exists.')
);
$t->check('_quickRegAuto: the answer does not echo the name', false === strpos($out, 'ABC-123'));
$t->check('_quickRegAuto: the victim host, MACs, inventory and groups are unchanged', $before === $dump());

// _quickReg: a host already carries the MAC-as-name and owns another MAC.
$addHost('525400292803', '02:00:00:00:29:a2', 'victim two');
$before = $dump();
$out = $register('_quickReg', '52:54:00:29:28:03', []);
$t->check(
    '_quickReg: the taken name is refused with the new text (got: ' . $out . ')',
    0 === strpos($out, 'Quick registration stopped: a host with this name already exists.')
);
$t->check('_quickReg: the victim host, MACs, inventory and groups are unchanged', $before === $dump());

// _fullReg, last: the one race case. A rival takes the name between the
// exists() check and the INSERT.
$before = $dump();
putenv('SNAP_RACE_MATCH=/^\s*INSERT INTO `hosts`/');
putenv('SNAP_RACE_SQL=INSERT INTO `hosts` (`hostName`, `hostDesc`) VALUES (\'race-host\', \'rival\')');
putenv('SNAP_RACE_OWN_CONN=1');
$out = $register('_fullReg', '52:54:00:29:28:04', ['host' => 'race-host']);
putenv('SNAP_RACE_MATCH');
putenv('SNAP_RACE_SQL');
putenv('SNAP_RACE_OWN_CONN');
$t->check(
    '_fullReg race: answers "Hostname already used" (got: ' . $out . ')',
    0 === strpos($out, 'Hostname already used, please try again')
);
$s = $pdo->query("SELECT `hostDesc` FROM `hosts` WHERE `hostName` = 'race-host'");
$t->check('_fullReg race: the rival host row is the rival\'s', 'rival' === (string)$s->fetchColumn());
$t->check(
    '_fullReg race: the caller MAC is not bound to the rival',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` = '52:54:00:29:28:04'")->fetchColumn()
);
$t->check(
    '_fullReg race: the other hosts are unchanged',
    json_decode($before, true)['hostMAC'] === json_decode($dump(), true)['hostMAC']
);

$t->finish();
