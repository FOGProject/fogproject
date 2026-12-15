<?php
/**
 * Who may fetch a snapin through the software payload route (#2793).
 *
 * GET /agent/v1/payload/software/{snapinID} is decided by
 * SoftwareSet::payloadSnapin(), on a real server. A snapin is served only
 * when it exists, is enabled, and is the install or uninstall snapin of an
 * enabled snapin entry that desired() sends to the calling host. Every
 * refusal is the same 404, so the id space is no oracle.
 *
 * Also pins, on a real database after schema steps 559 and 560: both foreign
 * keys are declared with ON DELETE SET NULL, a deleted snapin leaves the
 * entry and sets the column to NULL, and a payload request that cannot open
 * the file (no storage node) answers 503 and touches no task, job or host
 * task row.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_swpayload_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/software-snapin-payload-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP software snapin payload DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/software-snapin-fixture.php';

use FOG\Agent\SoftwareSet;
use FOG\Items\Host;

FogTestHarness::boot('software-snapin-payload-db');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

list($admin, $pdo, $db) = swSnapinFixture('swpayload');
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
swSnapinRunSteps($pdo, $db);

$t = new FogChecks();
$one = function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};

// ---------------------------------------------------------------------------
// 1. The foreign keys step 560 declares.
// ---------------------------------------------------------------------------
$fks = $pdo->query(
    'SELECT kcu.COLUMN_NAME, rc.DELETE_RULE, rc.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME'
    . ' FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
    . ' JOIN information_schema.KEY_COLUMN_USAGE kcu'
    . ' ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA'
    . ' AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME'
    . " WHERE rc.CONSTRAINT_SCHEMA = " . $pdo->quote($db) . " AND rc.TABLE_NAME = 'software'"
    . ' ORDER BY kcu.COLUMN_NAME'
)->fetchAll(\PDO::FETCH_ASSOC);
// MySQL 8.0.13 reports REFERENCED_COLUMN_NAME lower-cased ('sid'); compare it
// case-insensitively. The column is still named, and the rule still pinned.
foreach ($fks as &$fk) {
    $fk['REFERENCED_COLUMN_NAME'] = 'sid' === strtolower($fk['REFERENCED_COLUMN_NAME'])
        ? 'sID' : $fk['REFERENCED_COLUMN_NAME'];
}
unset($fk);
$t->check(
    'schema: both snapin columns reference snapins.sID with ON DELETE SET NULL',
    [
        ['COLUMN_NAME' => 'swInstallSnapinID', 'DELETE_RULE' => 'SET NULL', 'REFERENCED_TABLE_NAME' => 'snapins', 'REFERENCED_COLUMN_NAME' => 'sID'],
        ['COLUMN_NAME' => 'swUninstallSnapinID', 'DELETE_RULE' => 'SET NULL', 'REFERENCED_TABLE_NAME' => 'snapins', 'REFERENCED_COLUMN_NAME' => 'sID'],
    ] === $fks
);
$cols = $pdo->query("SHOW COLUMNS FROM software")->fetchAll(\PDO::FETCH_ASSOC | \PDO::FETCH_UNIQUE);
$t->check(
    'schema: swInstallSnapinID and swUninstallSnapinID are nullable int(11) with no default',
    'int(11)' === $cols['swInstallSnapinID']['Type'] && 'YES' === $cols['swInstallSnapinID']['Null']
    && null === $cols['swInstallSnapinID']['Default']
    && 'int(11)' === $cols['swUninstallSnapinID']['Type'] && 'YES' === $cols['swUninstallSnapinID']['Null']
);
$t->check(
    'schema: swDetectType, swDetectValue and swRevision have the specified shape',
    'varchar(16)' === $cols['swDetectType']['Type'] && 'NO' === $cols['swDetectType']['Null']
    && '' === $cols['swDetectType']['Default']
    && 'text' === $cols['swDetectValue']['Type'] && 'YES' === $cols['swDetectValue']['Null']
    && 'int(10) unsigned' === $cols['swRevision']['Type'] && 'NO' === $cols['swRevision']['Null']
    && '0' === (string)$cols['swRevision']['Default']
);

// ---------------------------------------------------------------------------
// 2. Fixture: host 1 (and group 1 holding host 3), host 2 with nothing.
// ---------------------------------------------------------------------------
$pdo->exec(
    'INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES '
    . "(12, 'install', 'a.zip', 1), (13, 'uninstall', 'b.zip', 1),"
    . "(14, 'unused', 'c.zip', 1), (15, 'disabled entry only', 'd.zip', 1),"
    . "(16, 'choco only', 'e.zip', 1), (17, 'disabled snapin', 'f.zip', 0),"
    . "(18, 'unassigned entry only', 'g.zip', 1), (19, 'group entry', 'h.zip', 1),"
    . "(20, 'absent target', 'i.zip', 1)"
);
$pdo->exec(
    "INSERT INTO hosts (hostID, hostName) VALUES (1, 'h1'), (2, 'h2'), (3, 'h3')"
);
$entry = function ($id, $name, $backend, $install, $uninstall, $enabled = 1) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO software (swID, swName, swBackend, swPackage, swEnabled,'
        . ' swInstallSnapinID, swUninstallSnapinID, swDetectType, swDetectValue)'
        . " VALUES (?, ?, ?, ?, ?, ?, ?, 'registry', 'HKLM\\\\x')"
    )->execute([$id, $name, $backend, $name, $enabled, $install, $uninstall]);
};
$entry(1, 'sent', 'snapin', 12, 13);
$entry(2, 'disabled entry', 'snapin', 15, null, 0);
$entry(3, 'choco entry', 'choco', 16, null);
$entry(4, 'sent with disabled snapin', 'snapin', 17, null);
$entry(5, 'unassigned entry', 'snapin', 18, null);
$entry(6, 'group entry', 'snapin', 19, null);
$pdo->exec(
    'INSERT INTO softwareAssoc (swaHostID, swaSoftwareID, swaSequence) VALUES '
    . '(1, 1, 1), (1, 2, 2), (1, 3, 3), (1, 4, 4), (2, 5, 1)'
);
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (1, 'lab')");
$pdo->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (3, 1)');
$pdo->exec('INSERT INTO groupSoftwareAssoc (gswaGroupID, gswaSoftwareID, gswaSequence) VALUES (1, 6, 1)');

/**
 * The status and message of the refusal payloadSnapin() throws, or the
 * snapin id it returns.
 *
 * @param int $hostID   the host
 * @param int $snapinID the snapin
 *
 * @return string "ok:<id>" or "<code>:<message>"
 */
$ask = function ($hostID, $snapinID) {
    try {
        return 'ok:' . (int)SoftwareSet::payloadSnapin(new Host($hostID), $snapinID)->get('id');
    } catch (\RuntimeException $e) {
        return $e->getCode() . ':' . $e->getMessage();
    }
};
$refused = '404:no such software payload';

// ---------------------------------------------------------------------------
// 3. payloadSnapin(): accepted.
// ---------------------------------------------------------------------------
$t->check('payload: the install snapin of a sent snapin entry is served', 'ok:12' === $ask(1, 12));
$t->check('payload: the uninstall snapin of a sent snapin entry is served', 'ok:13' === $ask(1, 13));
$t->check(
    'payload: a snapin of an entry the host gets through a group is served',
    'ok:19' === $ask(3, 19)
);

// ---------------------------------------------------------------------------
// 4. payloadSnapin(): refused, always the one 404.
// ---------------------------------------------------------------------------
$t->check('payload: an unknown snapin id is a 404', $refused === $ask(1, 99999));
$t->check('payload: id 0 is a 404', $refused === $ask(1, 0));
$t->check('payload: a snapin no entry uses is a 404', $refused === $ask(1, 14));
$t->check(
    'payload: a snapin used only by a disabled entry (retained, not sent) is a 404',
    $refused === $ask(1, 15)
);
$t->check(
    'payload: a snapin stored on a non-snapin entry is a 404',
    $refused === $ask(1, 16)
);
$t->check(
    'payload: a disabled snapin is a 404 even for a sent entry',
    $refused === $ask(1, 17)
);
$t->check(
    'payload: a snapin of an entry assigned to another host is a 404',
    $refused === $ask(1, 18) && 'ok:18' === $ask(2, 18)
);
$t->check(
    'payload: a host outside the entry\'s group gets a 404 for the group entry',
    $refused === $ask(1, 19) && $refused === $ask(2, 19)
);
$t->check(
    'payload: the snapins of the sent entry are a 404 to a host that does not get it',
    $refused === $ask(2, 12) && $refused === $ask(3, 13)
);
$pdo->exec('UPDATE software SET swEnabled = 0 WHERE swID = 1');
$t->check(
    'payload: disabling the entry makes its snapins a 404',
    $refused === $ask(1, 12) && $refused === $ask(1, 13)
);
$pdo->exec('UPDATE software SET swEnabled = 1 WHERE swID = 1');
$t->check('payload: enabling it again serves them', 'ok:12' === $ask(1, 12));
$pdo->exec('DELETE FROM softwareAssoc WHERE swaHostID = 1 AND swaSoftwareID = 1');
$t->check(
    'payload: unassigning the entry makes its snapins a 404 (the package stays; see the design)',
    $refused === $ask(1, 12) && $refused === $ask(1, 13)
);
$pdo->exec('INSERT INTO softwareAssoc (swaHostID, swaSoftwareID, swaSequence) VALUES (1, 1, 1)');
$pdo->exec("UPDATE snapins SET sEnabled = 0 WHERE sID = 13");
$t->check(
    'payload: a disabled uninstall snapin is a 404 while the install snapin stays served',
    $refused === $ask(1, 13) && 'ok:12' === $ask(1, 12)
);
$pdo->exec("UPDATE snapins SET sEnabled = 1 WHERE sID = 13");

// ---------------------------------------------------------------------------
// 5. A snapin delete sets the foreign key to NULL.
// ---------------------------------------------------------------------------
$entry(7, 'doomed', 'snapin', 20, 20);
$pdo->exec('DELETE FROM snapins WHERE sID = 20');
$t->check(
    'delete: the entry stays and both snapin columns are NULL',
    1 === (int)$one('SELECT COUNT(*) FROM software WHERE swID = 7')
    && null === $pdo->query('SELECT swInstallSnapinID FROM software WHERE swID = 7')->fetchColumn()
    && null === $pdo->query('SELECT swUninstallSnapinID FROM software WHERE swID = 7')->fetchColumn()
);
$t->check(
    'payload: the deleted snapin is a 404',
    $refused === $ask(1, 20)
);

// ---------------------------------------------------------------------------
// 6. A payload request that cannot open the file touches no task row.
// ---------------------------------------------------------------------------
$tables = ['tasks', 'snapinTasks', 'snapinJobs'];
$snapshot = function () use ($pdo, $tables) {
    $out = [];
    foreach ($tables as $table) {
        $out[$table] = [
            $pdo->query("CHECKSUM TABLE `$table`")->fetch(\PDO::FETCH_NUM)[1],
            (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()
        ];
    }
    return $out;
};
$before = $snapshot();
$status = null;
try {
    SoftwareSet::payload(new Host(1), 12);
} catch (\RuntimeException $e) {
    $status = $e->getCode();
}
$t->check('payload(): with no storage node it answers 503', 503 === $status);
$t->check(
    'payload(): and changes no tasks, snapinTasks or snapinJobs row',
    $before === $snapshot()
);
$status = null;
try {
    SoftwareSet::payload(new Host(1), 14);
} catch (\RuntimeException $e) {
    $status = $e->getCode();
}
$t->check('payload(): a refused snapin is a 404 before any node is asked', 404 === $status);

// The route reaches payloadSnapin() through State::PAYLOADS, by capability.
$payloads = (new \ReflectionClassConstant(\FOG\Agent\State::class, 'PAYLOADS'))->getValue();
$class = is_array($payloads) ? ($payloads['software'] ?? null) : null;
$t->check(
    'route: the software capability is a payload handled by SoftwareSet',
    SoftwareSet::class === $class
);

$t->finish();
