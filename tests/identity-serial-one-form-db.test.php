<?php
/**
 * A serial with & < > or a quote finds its host in every path (#4546).
 *
 * THE BUG THIS GUARDS. service/inventory.php HTML-escaped what FOS posted, so
 * it stored and compared `A&amp;B-9`. Registration, the boot menu and the
 * agent use `A&B-9`. In register mode a computer registered, and then its
 * inventory was refused, because the escaped serial named no host. After an
 * inventory that was accepted, the boot menu did not find the host.
 *
 * Now each path stores and compares the plain value. A row that an earlier
 * version stored in the escaped form still matches, and two different serials
 * do not.
 *
 * The real service/auto.register.php and service/inventory.php run in a
 * php-cgi child bound to a scratch database, and so do the two private steps
 * of the boot menu. The agent's resolver runs in the child too.
 *
 * Needs FOG_TEST_DSN; FOG_TEST_USER and FOG_TEST_PASS are read too. Skips
 * without it, and without php-cgi. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/identity-serial-one-form-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
if ('1' === (string)getenv('ISF_CHILD')) {
    FogTestHarness::boot('identity-serial-one-form-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $case = (string)($_GET['case'] ?? '');
    if ('boot' === $case) {
        // The two steps of the boot menu that read the firmware.
        FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host((int)getenv('ISF_MAC_HOST')));
        foreach (['_applySmbiosIdentity', '_recordBootIdentifiers'] as $name) {
            $step = new \ReflectionMethod(\FOG\Boot\IpxeBootMenu::class, $name);
            $step->setAccessible(true);
            if (\FOG\Base\FOGBase::$Host->isValid()) {
                $step->invoke(null);
            }
        }
        echo 'host=' . (int)\FOG\Base\FOGBase::$Host->get('id');
        exit;
    }
    if ('agent' === $case) {
        echo json_encode(\FOG\Agent\MachineIdentity::resolve(
            ['system_serial' => (string)filter_input(INPUT_POST, 'sysserial'), 'macs' => []]
        ));
        exit;
    }
    if ('escape' === $case) {
        // What the host page and a report chart make of a reported value.
        $bad = (string)filter_input(INPUT_POST, 'value');
        echo \FOG\Base\FOGPage::makeInput('form-control', 'sysserial', '', 'text', 'sysserial', $bad);
        echo \FOG\Base\FOGPage::renderChartPanel('c', 'T', ['labels' => [$bad]]);
        exit;
    }
    if ('edit' === $case || 'facts' === $case) {
        \FOG\Audit\Audit::record(['type' => 'test.' . $case, 'subjectType' => 'host', 'subjectID' => 50]);
        if ('facts' === $case) {
            \FOG\Agent\InventoryFacts::report(new \FOG\Items\Host(50), $_POST);
        } else {
            // The save of the host page and of the API: load, set, save.
            $row = (new \FOG\Items\Inventory())->set('hostID', 50)->load('hostID');
            foreach ($_POST as $field => $value) {
                $row->set($field, $value);
            }
            $row->save();
        }
        exit;
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/' . basename($case));
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP identity serial one form db: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the serial form cases did not run');
    echo "SKIP identity serial one form db: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$setting = $pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)');
foreach (
    [
        'FOG_HOST_IDENTIFY_SMBIOS' => 'register',
        'FOG_REGISTRATION_ENABLED' => '1',
        'FOG_QUICKREG_AUTOPOP' => '0',
        'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}

/** Stores a host made just now, so its inventory needs no report token. */
$host = static function ($id, $name, $mac, $serial) use ($pdo) {
    $pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`, `hostCreateDate`) VALUES (?, ?, ?)')
        ->execute([$id, $name, gmdate('Y-m-d H:i:s')]);
    $pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (?, ?, 1, 0)')
        ->execute([$id, $mac]);
    $pdo->prepare('INSERT INTO `inventory` (`iHostID`, `iSysserial`) VALUES (?, ?)')->execute([$id, $serial]);
};
/** Runs one request. The FOS endpoints get base64, the others plain values. */
$run = static function ($case, array $post, $macHost = 0, array $plain = []) use ($db) {
    if ('.php' === substr($case, -4)) {
        $post = array_map('base64_encode', $post);
    }
    $post += $plain;

    return problemCgi(
        __FILE__,
        $case,
        [
            'ISF_CHILD' => '1',
            'ISF_MAC_HOST' => (string)$macHost,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'SNAP_REAL_DB' => $db,
            'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
            'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
            'FOG_TEST_PASS' => false === getenv('FOG_TEST_PASS') ? '' : (string)getenv('FOG_TEST_PASS'),
            'REMOTE_ADDR' => '192.0.2.10',
        ],
        http_build_query($post)
    );
};
$stored = static function ($id, $column = 'iSysserial') use ($pdo) {
    return (string)$pdo->query("SELECT `$column` FROM `inventory` WHERE `iHostID` = " . (int)$id)->fetchColumn();
};
$said = static function (array $r) {
    return trim($r['body']) . ' ' . substr($r['log'], 0, 400);
};

// Host 1 owns the shared adapter.
$adapter = '02:45:46:00:00:01';
$host(1, 'adapter-owner', $adapter, 'OWNER-1');

// 1. The report: a new computer on the adapter registers, and its inventory
//    is stored. The other values are stored plain too.
$serial = 'A&B <9> "x" \'y\'';
$escaped = 'A&amp;B &lt;9&gt; &quot;x&quot; &#039;y&#039;';
$r = $run('auto.register.php', ['mac' => $adapter, 'sysserial' => $serial]);
$new = (int)$pdo->query('SELECT MAX(`hostID`) FROM `hosts`')->fetchColumn();
$t->check('registration makes a new host, got ' . $said($r), $new > 1);
$t->check('registration stores the plain serial, got ' . $stored($new), $serial === $stored($new));
$r = $run('inventory.php', [
    'mac' => $adapter,
    'sysserial' => $serial,
    'mbserial' => 'M&B',
    'caseasset' => 'T&G',
    'sysuuid' => 'U&U-1',
    'sysman' => 'R&D',
    'other1' => 'O&1',
    'primaryUser' => 'P&U',
    'hdinfo' => 'Model=H&D "x", FwRev=F&W, SerialNo=S&N',
]);
$t->check('the inventory of the new host is accepted, got ' . $said($r), 'Done' === trim($r['body']));
$t->check('the inventory stores the plain serial, got ' . $stored($new), $serial === $stored($new));
$t->check('the inventory stores the plain board serial', 'M&B' === $stored($new, 'iMbserial'));
$t->check('the inventory stores the plain asset tag', 'T&G' === $stored($new, 'iCaseasset'));
foreach ([
    'iSystemUUID' => 'U&U-1',
    'iSysman' => 'R&D',
    'iOtherTag' => 'O&1',
    'iPrimaryUser' => 'P&U',
    'iHdmodel' => 'H&D "x"',
    'iHdfirmware' => 'F&W',
    'iHdserial' => 'S&N',
] as $column => $plain) {
    $t->check(
        "the inventory stores a plain $column, got " . $stored($new, $column),
        0 === strcasecmp($plain, $stored($new, $column))
    );
}
$t->check('the owner of the adapter keeps its inventory', 'OWNER-1' === $stored(1));

// 2. Host 50 has a row from an earlier version. Every path finds it.
$pdo->exec('DELETE FROM `inventory` WHERE `iHostID` = ' . $new);
foreach (['' => 'the stored form', 'lower' => 'another case'] as $how => $what) {
    $pdo->exec('DELETE FROM `hosts` WHERE `hostID` = 50');
    $pdo->exec('DELETE FROM `hostMAC` WHERE `hmHostID` = 50');
    $pdo->exec('DELETE FROM `inventory` WHERE `iHostID` = 50');
    $host(50, 'legacy', '02:45:46:00:00:50', $escaped);
    $sent = 'lower' === $how ? strtolower($serial) : $serial;
    $r = $run('boot', ['sysserial' => $sent], 1);
    $t->check("boot finds the old row, $what, got " . $said($r), 'host=50' === trim($r['body']));
    $r = $run('boot', ['sysserial' => $sent], 50);
    $t->check(
        "boot sees no other serial in the old row, $what, got " . $said($r),
        'host=50' === trim($r['body']) && false === strpos($r['log'], 'inventory')
    );
    $r = $run('agent', ['sysserial' => $sent]);
    $t->check("the agent finds the old row, $what, got " . $said($r), '{"status":"resolved","host_id":50}' === trim($r['body']));
    $r = $run('auto.register.php', ['mac' => $adapter, 'sysserial' => $sent]);
    $t->check(
        "registration finds the old row, $what, got " . $said($r),
        'This machine already registered as legacy' === trim($r['body'])
    );
    $r = $run('inventory.php', ['mac' => $adapter, 'sysserial' => $sent]);
    $t->check("the inventory finds the old row, $what, got " . $said($r), 'Done' === trim($r['body']));
    $t->check("the inventory makes the old row plain, $what, got " . $stored(50), $sent === $stored(50));
    $r = $run('boot', ['sysserial' => $sent], 1);
    $t->check("boot finds the host after its inventory, $what, got " . $said($r), 'host=50' === trim($r['body']));
}

// 3. Another serial finds nothing. A computer that reports the escaped text
//    itself is not the one with the plain serial.
$pdo->prepare('UPDATE `inventory` SET `iSysserial` = ? WHERE `iHostID` = 50')->execute(['C&D-7']);
foreach (['C&amp;D-7', 'C&D-8', 'C%D-7', 'C&%-7', 'CD-7'] as $other) {
    $r = $run('agent', ['sysserial' => $other]);
    $t->check("$other does not find C&D-7, got " . $said($r), '{"status":"unresolved","host_id":0}' === trim($r['body']));
    $r = $run('inventory.php', ['mac' => $adapter, 'sysserial' => $other]);
    $t->check("the inventory of $other is refused, got " . $said($r), 'Done' !== trim($r['body']));
}
$t->check('the refused posts changed nothing', 'C&D-7' === $stored(50) && 'OWNER-1' === $stored(1));

// 4. A computer that only changes the form of a value gets no audit row. A
//    new value does, and so does every edit by a person.
$mac = ['mac' => $adapter];
foreach (['inventory.php' => $mac, 'facts' => [], 'edit' => []] as $case => $extra) {
    $pdo->exec(
        "UPDATE `inventory` SET `iSysserial` = 'C&amp;D-7', `iSysman` = 'R&amp;D', `iSysproduct` = 'P&amp;Q',"
        . " `iSysversion` = 'V&W' WHERE `iHostID` = 50"
    );
    $pdo->exec('DELETE FROM `auditChange`');
    $r = $run($case, $extra + [
        'sysserial' => 'C&D-7',
        'sysman' => 'R&D',
        'sysproduct' => 'P&R',
        'sysversion' => 'V&amp;W',
    ]);
    $t->check(
        "$case makes the old values plain, got " . $said($r),
        'R&D' === $stored(50, 'iSysman') && 'C&D-7' === $stored(50)
    );
    $changes = $pdo->query(
        "SELECT `acField`, `acOldValue`, `acNewValue` FROM `auditChange` WHERE `acSubjectType` = 'inventory'"
        . " AND `acField` LIKE 'sys%' ORDER BY `acField`"
    )->fetchAll(\PDO::FETCH_NUM);
    $want = [['sysproduct', 'P&amp;Q', 'P&R'], ['sysversion', 'V&W', 'V&amp;W']];
    if ('edit' === $case) {
        $want = [
            ['sysman', 'R&amp;D', 'R&D'],
            $want[0],
            ['sysserial', 'C&amp;D-7', 'C&D-7'],
            $want[1],
        ];
    }
    $t->check("$case has the right audit rows, got " . json_encode($changes), $want === $changes);
}

// 5. A plain value with a byte that is not UTF-8 does not lose the inventory.
$r = $run('inventory.php', ['mac' => $adapter, 'sysserial' => 'C&D-7'], 0, ['sysman' => "Caf\xE9 & <Co>"]);
$t->check('a value that is not UTF-8 is accepted, got ' . $said($r), 'Done' === trim($r['body']));
$t->check(
    'its bad byte is U+FFFD and the rest stays plain, got ' . $stored(50, 'iSysman'),
    "Caf\u{FFFD} & <Co>" === $stored(50, 'iSysman')
);
// The base64 of such a value stays as it was sent: it can be a plain serial.
$run('inventory.php', ['mac' => $adapter, 'sysserial' => 'C&D-7', 'sysman' => "Caf\xE9 1"]);
$t->check(
    'a base64 value with a bad byte stays base64 text, got ' . $stored(50, 'iSysman'),
    base64_encode("Caf\xE9 1") === $stored(50, 'iSysman')
);

// 6. The stored text is plain, so the host page and the report charts escape it.
$page = $run('escape', ['value' => '"><img src=x onerror=alert(1)>'])['body'];
$t->check(
    'makeInput() escapes the value',
    false !== strpos($page, 'value="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;"')
);
$t->check(
    'renderChartPanel() puts no markup of a label in the page',
    false === strpos($page, '<img') && false !== strpos($page, '\u003Cimg')
);

$t->finish();
