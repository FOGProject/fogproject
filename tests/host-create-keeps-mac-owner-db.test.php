<?php
/**
 * A host that an admin creates never takes a MAC from another host (#4508):
 * the Create Host page and the import.
 *
 * THE BUG THIS GUARDS. Both check the MACs before the save, but the save wrote
 * them with an upsert, which moves a stored MAC. So a MAC that another request
 * stored in between moved to the new host. The page also showed the name of a
 * database key for a MAC that waits for approval on another host.
 *
 * A new host writes each MAC with a plain INSERT now (Host::keepMacOwners()).
 * A taken MAC refuses the host with the text of the check, and no host stays.
 * The API create is in tests/api-host-mac-owned-409-db.test.php.
 *
 * This runs the real addPost() and importText() in process against a real
 * scratch database with the real foreign keys. A PDO subclass
 * (tests/lib/agent-enroll-db.php) runs the write of another request, on its
 * own connection, just before one statement.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-create-keeps-mac-owner-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host create keeps the MAC owner: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/agent-enroll-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
enrollBoot($db);
enrollForeignKeys($pdo);
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'snapshot');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$_SESSION = [];
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north')");

/** The real host page, stubbed as EfdPageStub says. */
class HostCreateMacPage extends \FOG\Pages\HostManagement
{
    use EfdPageStub;
}

$n = 0;
/** A MAC no other case uses. */
$mac = static function () use (&$n) {
    return sprintf('02:45:08:01:00:%02x', ++$n);
};
$macsOf = static function ($hostID) use ($pdo) {
    $q = $pdo->prepare('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = ? ORDER BY `hmMAC`');
    $q->execute([(int)$hostID]);

    return $q->fetchAll(\PDO::FETCH_COLUMN);
};
$hostID = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostID` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);

    return (int)$q->fetchColumn();
};
$rival = enrollMacHost($pdo, 'rival', 0, [$mac()]);
/** The write of another request, and $also, before write $nth of a MAC. */
$rivalStores = static function ($m, $nth, ?callable $also = null) use ($pdo, $rival) {
    $seen = 0;
    $race = static function () use (&$race, &$seen, $pdo, $rival, $m, $nth, $also) {
        if (++$seen < $nth) {
            EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', $race];
            return;
        }
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`) VALUES ($rival, '$m')");
        if ($also) {
            $also();
        }
    };
    EnrollMacPdo::$before = ['/INSERT INTO `hostMAC`/', $race];
};

/** Posts the Create Host page and returns [status, error text]. */
$create = static function ($name, $m) {
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'add';
    $_POST = ['host' => $name, 'mac' => $m];
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $_POST;
    ob_start();
    try {
        (new HostCreateMacPage())->addPost();
    } catch (\EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    } finally {
        ob_end_clean();
    }

    return [0, ''];
};
$refused = [400, 'Add host failed! The value of mac is already in use'];

$m = $mac();
$got = $create('ui-free', $m);
$t->check('page, free MAC: creates the host (got ' . json_encode($got) . ')', [201, ''] === $got);
$t->check('page, free MAC: it has the MAC', [$m] === $macsOf($hostID('ui-free')));

$m = $mac();
$rivalStores($m, 1);
$got = $create('ui-race', $m);
EnrollMacPdo::$before = null;
$t->check('page, race: refused (got ' . json_encode($got) . ')', $refused === $got);
$t->check('page, race: the other host keeps the MAC', in_array($m, $macsOf($rival), true));
$t->check('page, race: no host is left behind', 0 === $hostID('ui-race'));

$m = $mac();
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ($rival, '$m', 1)");
$got = $create('ui-wait', $m);
$t->check('page, MAC pending elsewhere: refused (got ' . json_encode($got) . ')', $refused === $got);
$t->check('page, MAC pending elsewhere: the other host keeps it', in_array($m, $macsOf($rival), true));
$t->check('page, MAC pending elsewhere: no host is made', 0 === $hostID('ui-wait'));

/** Imports one host and returns [title, text]. */
$import = static function ($name, array $macs, $assoc) {
    $page = Route::importExportPage('host', 'import');
    $cell = implode('|', $macs);
    list(, $body) = $page->importText("primac,name,associations\n$cell,$name,$assoc\n", false);

    return [(string)($body['title'] ?? ''), (string)($body['warning'] ?? ($body['error'] ?? ''))];
};
// With a site, the save runs in a transaction.
foreach (['no site' => '', 'a site' => 'site:north'] as $case => $assoc) {
    $tag = '' === $assoc ? 'n' : 's';
    $macs = [$mac(), $mac()];
    $got = $import("imp-$tag-free", $macs, $assoc);
    $t->check("import, $case, free MACs: imports (got " . json_encode($got) . ')', 'Import Succeeded' === $got[0]);
    $t->check("import, $case, free MACs: it has them", $macs === $macsOf($hostID("imp-$tag-free")));
    $t->check(
        "import, $case, free MACs: its site",
        ('' === $assoc ? 0 : 1) === (int)$pdo->query(
            'SELECT COUNT(*) FROM `siteHostMembers` WHERE `shmHostID` = ' . $hostID("imp-$tag-free")
        )->fetchColumn()
    );

    foreach (['primary' => ['mac', 0], 'extra' => ['macs', 1]] as $which => list($field, $index)) {
        $macs = [$mac(), $mac(), $mac()];
        $rivalStores($macs[$index], $index + 1);
        \FOG\Audit\Audit::record(['type' => 'host.import', 'subjectType' => 'host', 'subjectLabel' => 'the file']);
        $got = $import("imp-$tag-$which", $macs, $assoc);
        EnrollMacPdo::$before = null;
        $subject = $pdo->query('SELECT `alSubjectID`, `alSubjectLabel` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')
            ->fetch(\PDO::FETCH_NUM);
        $t->check(
            "import, $case, race for the $which MAC: the audit row does not name the removed host (got " . json_encode($subject) . ')',
            0 === (int)$subject[0] && 'the file' === $subject[1]
        );
        $t->check(
            "import, $case, race for the $which MAC: the row fails (got " . json_encode($got) . ')',
            'Import Failed' === $got[0]
                && 0 === strpos($got[1], 'Imported: 0. Already exist: 0. Failed: 1.')
                && false !== strpos($got[1], "Row #2: The value of $field is already in use")
        );
        $t->check("import, $case, race for the $which MAC: the other host keeps it", in_array($macs[$index], $macsOf($rival), true));
        $t->check("import, $case, race for the $which MAC: no host is left behind", 0 === $hostID("imp-$tag-$which"));
        $t->check(
            "import, $case, race for the $which MAC: none of the row's other MACs is stored",
            1 === (int)$pdo->query("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` IN ('" . implode("','", $macs) . "')")->fetchColumn()
        );
    }

    // The write of a MAC fails, the primary one or another one.
    foreach (['primary' => 1, 'extra' => 0] as $which => $primary) {
        $pdo->exec(
            'CREATE TRIGGER `fog_test_refuse_mac` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
            . "BEGIN IF NEW.`hmPrimary` = '$primary' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
        );
        $got = $import("imp-$tag-w$primary", [$mac(), $mac()], $assoc);
        $pdo->exec('DROP TRIGGER `fog_test_refuse_mac`');
        $t->check(
            "import, $case, failed write of the $which MAC: the row fails (got " . json_encode($got) . ')',
            'Import Failed' === $got[0] && 0 === strpos($got[1], 'Imported: 0. Already exist: 0. Failed: 1.')
        );
        $t->check("import, $case, failed write of the $which MAC: no host is left behind", 0 === $hostID("imp-$tag-w$primary"));
    }
}

// The import loses a MAC to another host, and a request that found the new
// host by its name uses it: the host stays, and the result counts it.
foreach (['primary' => 1, 'extra' => 2] as $which => $nth) {
    $macs = [$mac(), $mac()];
    $other = $mac();
    $rivalStores($macs[$nth - 1], $nth, static function () use ($pdo, $hostID, $which, $other) {
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPending`) VALUES ({$hostID("used-$which")}, '$other', 1)");
    });
    $got = $import("used-$which", $macs, '');
    EnrollMacPdo::$before = null;
    $t->check(
        "import, $which MAC taken, host in use: counted as imported, with the reason (got " . json_encode($got) . ')',
        false !== strpos($got[1], 'Imported: 1.') && false !== strpos($got[1], 'Failed: 0.')
            && false !== strpos($got[1], 'is already in use')
            && false !== strpos($got[1], 'The new host stays, because another request uses it.')
    );
    $t->check("import, $which MAC taken, host in use: it stays", in_array($other, $macsOf($hostID("used-$which")), true));
}

$t->finish();
