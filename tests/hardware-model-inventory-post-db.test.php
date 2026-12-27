<?php
/**
 * The FOS inventory post gives a host its hardware model (#2651, ADR 0056 D6,
 * D7), through the real service/inventory.php against a real scratch
 * database.
 *
 * THE RISK. FOS posts the SMBIOS strings of a machine, and the endpoint takes
 * a host by its MAC. The model it assigns decides which rules apply to the
 * host. Without the hook after the save, no host ever gets a model. Without
 * the guards:
 *  - a host a person pinned (Manual 1) is overwritten by the next post;
 *  - a match of two models gives another model than the first in the list;
 *  - an empty read (four blank strings) clears the model of a host;
 *  - a post the report token gate refused still assigns;
 *  - one change writes two audit rows, or an unchanged host writes one.
 *
 * Each case posts to the REAL service/inventory.php in a php-cgi child bound
 * to the scratch database (tests/lib/api-write-safety-db.php). The catalog:
 * manufacturer LENOVO; model 1 (T580) by an exact sysversion rule; models 2
 * and 3 (Yoga A, Yoga B) by two contains rules that both match "Yoga 9i".
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it, and without php-cgi.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-inventory-post-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
if ('1' === (string)getenv('HWM_CHILD')) {
    FogTestHarness::boot('hardware-model-inventory-post-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/inventory.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model inventory post db: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the inventory post cases did not run');
    echo "SKIP hardware model inventory post db: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The catalog.
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A'), (3, 'Yoga B')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(1, 1, 'sysversion', 'exact', 'THINKPAD T580'), "
    . "(2, 1, 'sysversion', 'contains', 'YOGA'), "
    . "(3, 1, 'sysversion', 'contains', 'YOGA 9')"
);

// The hosts. A host created just now is inside the registration window, so a
// post with no token is accepted; one created ten minutes ago is not.
$fresh = gmdate('Y-m-d H:i:s');
$old = gmdate('Y-m-d H:i:s', time() - 600);
$host = $pdo->prepare(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostCreateDate`, `hostHardwareModelID`, `hostHardwareModelManual`) '
    . 'VALUES (?, ?, ?, ?, ?)'
);
$mac = $pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (?, ?, 1)');
$hosts = [
    // id => [name, created, model, manual]
    1 => ['auto-1', $fresh, null, 0],
    2 => ['manual-2', $fresh, null, 1],
    3 => ['two-match-3', $fresh, 1, 0],
    4 => ['empty-4', $fresh, 1, 0],
    5 => ['refused-5', $old, null, 0],
    6 => ['same-6', $fresh, 1, 0],
    7 => ['pinned-none-7', $fresh, null, 1],
];
foreach ($hosts as $id => $h) {
    $host->execute([$id, $h[0], $h[1], $h[2], $h[3]]);
    $mac->execute([$id, sprintf('aa:bb:cc:dd:ee:%02x', $id)]);
}

/**
 * Posts one inventory as FOS does: every value base64 encoded, the MAC plain.
 *
 * @param int   $id     the host
 * @param array $fields the SMBIOS strings to send
 *
 * @return array status, body, log
 */
$post = static function ($id, array $fields) use ($db) {
    $post = ['mac' => sprintf('aa:bb:cc:dd:ee:%02x', $id)];
    foreach ($fields as $name => $value) {
        $post[$name] = base64_encode($value);
    }
    $body = http_build_query($post);

    return problemCgi(
        __FILE__,
        'post',
        [
            'HWM_CHILD' => '1',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'SNAP_REAL_DB' => $db,
            'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
            'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
            'FOG_TEST_PASS' => false === getenv('FOG_TEST_PASS') ? '' : (string)getenv('FOG_TEST_PASS'),
            'REMOTE_ADDR' => '192.0.2.10',
            'QUERY_STRING' => '',
        ],
        $body
    );
};
$model = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = ?');
    $q->execute([$id]);
    $v = $q->fetchColumn();

    return null === $v ? null : (int)$v;
};
$audits = static function ($id) use ($pdo) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = ?");
    $q->execute([$id]);

    return (int)$q->fetchColumn();
};
$inventoryRows = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM `inventory` WHERE `iHostID` = ?');
    $q->execute([$id]);

    return (int)$q->fetchColumn();
};
$match = ['sysman' => 'Lenovo', 'sysversion' => 'ThinkPad T580'];

// An automatic host gets the model of its strings.
$r = $post(1, $match);
$t->check('auto host: the post answers Done, got ' . trim(strip_tags($r['body'])) . ' ' . substr($r['log'], 0, 300), 'Done' === trim($r['body']));
$t->check('auto host: the inventory row was saved', 1 === $inventoryRows(1));
$t->check('auto host: it gets model 1 (T580), got ' . var_export($model(1), true), 1 === $model(1));
$t->check('auto host: exactly one host.hardwaremodel audit row', 1 === $audits(1));
$text = (string)$pdo->query("SELECT `alText` FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = 1")->fetchColumn();
$t->check('the audit row names the old and the new model, got ' . $text, false !== strpos($text, 'none -> T580') && false !== strpos($text, 'matched'));

// The same post again changes nothing and writes no second audit row.
$r = $post(1, $match);
$t->check('auto host, same post again: Done', 'Done' === trim($r['body']));
$t->check('auto host, same post again: still model 1, still one audit row', 1 === $model(1) && 1 === $audits(1));

// The time of the last hardware report (#3089). An old time stands in for an
// earlier report, so no check depends on two posts in one second.
$old = '2020-01-02 03:04:05';
$collected = static function ($id) use ($pdo) {
    return $pdo->query('SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = ' . (int)$id)->fetchColumn();
};
$age = static function ($id) use ($pdo, $old) {
    $pdo->exec("UPDATE `inventory` SET `iObservedAt` = '$old' WHERE `iHostID` = " . (int)$id);
};
$isNew = static function ($id) use ($collected, $old) {
    return is_string($collected($id)) && $collected($id) > $old;
};
$t->check('collected: a hardware post sets the time, got ' . var_export($collected(1), true), $isNew(1));
$age(1);
$r = $post(1, $match);
$t->check('collected: the same post again sets a new time', 'Done' === trim($r['body']) && $isNew(1));
$age(1);
$r = $post(1, ['primaryUser' => 'jdoe', 'other1' => 'A-1', 'other2' => 'Room 4']);
$t->check('collected: a post of the tags only is saved and leaves the time', 'Done' === trim($r['body'])
    && 'A-1' === $pdo->query('SELECT `iOtherTag` FROM `inventory` WHERE `iHostID` = 1')->fetchColumn()
    && $old === $collected(1));
$r = $post(1, ['sysproduct' => '', 'cpuman' => ' ']);
$t->check('collected: a post of blank hardware leaves the time', 'Done' === trim($r['body']) && $old === $collected(1));

// A host already holding the matching model: no audit row.
$r = $post(6, $match);
$t->check('same-model host: Done and the model is unchanged', 'Done' === trim($r['body']) && 1 === $model(6));
$t->check('same-model host: no host.hardwaremodel audit row', 0 === $audits(6));

// A host a person pinned (Manual 1) keeps its choice, with a model or none.
$r = $post(2, $match);
$t->check('manual host: Done and no model written', 'Done' === trim($r['body']) && null === $model(2));
$t->check('manual host: no audit row', 0 === $audits(2));
$r = $post(7, $match);
$t->check('manual host with no model: still no model', 'Done' === trim($r['body']) && null === $model(7));

// Two models match: the host gets the first (#3829), and it is audited.
$r = $post(3, ['sysman' => 'LENOVO', 'sysversion' => 'Yoga 9i']);
$t->check('two models match: Done', 'Done' === trim($r['body']));
$t->check('two models match: the host gets the first in the list, got ' . json_encode($model(3)), 2 === $model(3));
$t->check('two models match: one audit row, reason matched', 1 === $audits(3)
    && false !== strpos((string)$pdo->query("SELECT `alText` FROM `auditLog` WHERE `alType` = 'host.hardwaremodel' AND `alSubjectID` = 3")->fetchColumn(), 'T580 -> Yoga A (matched)'));

// An empty read says nothing about the machine.
$r = $post(4, ['sysman' => '', 'sysproduct' => '', 'sysversion' => '', 'mbproductname' => '', 'sysserial' => 'S1']);
$t->check('empty read: Done', 'Done' === trim($r['body']));
$t->check('empty read: the model is unchanged', 1 === $model(4));
$t->check('empty read: no audit row', 0 === $audits(4));

// A post the report token gate refused writes nothing and assigns nothing.
$r = $post(5, $match);
$t->check('refused post: no Done, got ' . substr($r['body'], 0, 120), 'Done' !== trim($r['body']));
$t->check('refused post: nothing saved and no model', 0 === $inventoryRows(5) && null === $model(5));
$t->check('refused post: no audit row', 0 === $audits(5));

// A rule of any manufacturer reads the serial number and the asset tag (#3584).
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(2, NULL, 'sysserial', 'exact', 'ANY-SERIAL'), (3, NULL, 'caseasset', 'exact', 'ANY-ASSET')"
);
foreach ([10 => ['sysserial', 'any-serial', 2], 11 => ['caseasset', 'any-asset', 3]] as $id => $h) {
    $host->execute([$id, 'any-' . $id, $fresh, null, 0]);
    $mac->execute([$id, sprintf('aa:bb:cc:dd:ee:%02x', $id)]);
    $r = $post($id, ['sysman' => 'Nobody', 'sysproduct' => 'X', $h[0] => $h[1]]);
    $t->check("a rule of any on $h[0] gives the model, got " . var_export($model($id), true) . ' ' . substr($r['log'], 0, 200), $h[2] === $model($id));
}

// Register mode: the MAC belongs to host 8, but the firmware serial is the one
// of host 9. The post is stored on host 9, and the model goes to host 9, not to
// the host the MAC resolved to. Last, because it changes a setting.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('FOG_HOST_IDENTIFY_SMBIOS', '', 'register', 'API System') "
    . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
);
foreach ([8 => ['requester-8', 'SERIAL-A'], 9 => ['target-9', 'SERIAL-B']] as $id => $h) {
    $host->execute([$id, $h[0], $fresh, null, 0]);
    $mac->execute([$id, sprintf('aa:bb:cc:dd:ee:%02x', $id)]);
    $pdo->prepare('INSERT INTO `inventory` (`iHostID`, `iSysserial`) VALUES (?, ?)')->execute([$id, $h[1]]);
}
$r = $post(8, $match + ['sysserial' => 'SERIAL-B']);
$t->check('register mode, retargeted: the post answers Done, got ' . trim(strip_tags($r['body'])) . ' ' . substr($r['log'], 0, 300), 'Done' === trim($r['body']));
$t->check('register mode, retargeted: the post was stored on host 9', 'THINKPAD T580' === strtoupper((string)$pdo->query('SELECT `iSysversion` FROM `inventory` WHERE `iHostID` = 9')->fetchColumn()));
$t->check('register mode, retargeted: host 9 gets model 1, got ' . var_export($model(9), true), 1 === $model(9));
$t->check('register mode, retargeted: the host the MAC named gets no model, got ' . var_export($model(8), true), null === $model(8));
$t->check('register mode, retargeted: the audit row names host 9 only', 1 === $audits(9) && 0 === $audits(8));

$t->finish();
