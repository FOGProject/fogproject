<?php
/**
 * The snapin backend of a software entry, on a real server (#2793).
 *
 * Runs the real schema steps 559 and 560, then drives the real code:
 *
 *   - Software::save() refuses each invalid snapin entry with its message,
 *     saves a valid one, and does not refuse a save that changes neither the
 *     install snapin nor the backend (a snapin deleted under the entry set
 *     the column to NULL; later saves must still pass);
 *   - '' and 0 store NULL for either snapin id;
 *   - an entry on another backend ignores the five fields;
 *   - SoftwareSet::desired() carries the exact `snapin` keys for a snapin
 *     entry only, install is null when the snapin is gone or disabled, and
 *     a raised revision moves State::revision();
 *   - the payload route's capability enum lists snapin, software, update.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_swsnapin_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/software-snapin-backend-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP software snapin backend DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/software-snapin-fixture.php';

use FOG\Agent\SoftwareSet;
use FOG\Agent\State;
use FOG\Items\Host;
use FOG\Items\Software;
use FOG\Router\OpenAPI;

FogTestHarness::boot('software-snapin-backend-db');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

list($admin, $pdo, $db) = swSnapinFixture('swsnapin');
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
swSnapinRunSteps($pdo, $db);

$t = new FogChecks();

$one = function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$pdo->exec(
    'INSERT INTO snapins (sID, sName, sFilePath, sArgs, sRunWith, sRunWithArgs,'
    . ' sEnabled, sPackType, sHash, sSize) VALUES '
    . "(12, 'Acme VPN PSADT', 'acme-vpn.zip', '/q', 'cmd.exe', '/c', 1, 1, 'ABCDEF', 1048576),"
    . "(13, 'Acme VPN remove', 'acme-vpn-rm.ps1', '', 'powershell.exe', '-File', 1, 0, '0123', 55)"
);
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'h1')");

/**
 * A snapin entry that is valid unless a test spoils one field.
 *
 * @param array $over fields to replace
 *
 * @return Software
 */
function swEntry(array $over = [])
{
    static $n = 0;
    $n++;
    $f = array_merge(
        [
            'name' => 'entry ' . $n,
            'package' => 'acme-vpn-' . $n,
            'backend' => 'snapin',
            'version' => '',
            'state' => 'present',
            'installSnapin' => 12,
            'uninstallSnapin' => 13,
            'detectType' => 'registry',
            'detectValue' => 'HKLM\\SOFTWARE\\Acme\\VPN\\Version',
            'revision' => 1,
        ],
        $over
    );
    $S = new Software();
    foreach ($f as $key => $val) {
        $S->set($key, $val);
    }
    return $S;
}

/**
 * The refusal message save() throws for an entry, or '' when it saves.
 *
 * @param Software $S the entry
 *
 * @return string
 */
function swSaveMessage(Software $S)
{
    try {
        $S->save();
        return '';
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

// ---------------------------------------------------------------------------
// 1. save(): each refusal, with its message.
// ---------------------------------------------------------------------------
$t->check(
    'save: no install snapin is refused',
    'A snapin entry needs an install snapin.'
    === swSaveMessage(swEntry(['installSnapin' => '']))
);
$t->check(
    'save: an install snapin that does not exist is refused',
    'A snapin entry needs an install snapin.'
    === swSaveMessage(swEntry(['installSnapin' => 99999]))
);
$t->check(
    'save: an unknown detection type is refused',
    'A snapin entry needs a detection rule.'
    === swSaveMessage(swEntry(['detectType' => 'bogus']))
);
$t->check(
    'save: an empty detection type is refused',
    'A snapin entry needs a detection rule.'
    === swSaveMessage(swEntry(['detectType' => '']))
);
$t->check(
    'save: an empty detection value is refused',
    'A snapin entry needs a detection rule.'
    === swSaveMessage(swEntry(['detectValue' => '']))
);
$t->check(
    'save: a detection value over 65,535 bytes is refused',
    'The detection rule is too long.'
    === swSaveMessage(swEntry(['detectValue' => str_repeat('a', 65536)]))
);
$t->check(
    'save: version latest is refused',
    'A snapin entry has no source to track; set an exact version or leave it empty.'
    === swSaveMessage(swEntry(['version' => 'latest']))
);
$t->check(
    'save: state absent with no uninstall snapin is refused',
    'An absent snapin entry needs an uninstall snapin.'
    === swSaveMessage(swEntry(['state' => 'absent', 'uninstallSnapin' => '']))
);
$t->check(
    'save: none of the refusals wrote a row',
    0 === (int)$one('SELECT COUNT(*) FROM software')
);

// ---------------------------------------------------------------------------
// 2. save(): a valid entry, the unique package, and NULL for "no snapin".
// ---------------------------------------------------------------------------
$edge = swEntry(['package' => 'edge', 'detectValue' => str_repeat('a', 65535)]);
$t->check('save: a detection value of exactly 65,535 bytes saves', '' === swSaveMessage($edge));
$edgeID = (int)$edge->get('id');
$t->check(
    'save: and is stored whole',
    65535 === (int)$one("SELECT LENGTH(swDetectValue) FROM software WHERE swID = $edgeID")
);

$good = swEntry(['package' => 'acme-vpn']);
$t->check('save: a valid snapin entry saves', '' === swSaveMessage($good));
$goodID = (int)$good->get('id');
$row = $pdo->query("SELECT * FROM software WHERE swID = $goodID")->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'save: the five fields are stored',
    12 === (int)$row['swInstallSnapinID']
    && 13 === (int)$row['swUninstallSnapinID']
    && 'registry' === $row['swDetectType']
    && 'HKLM\\SOFTWARE\\Acme\\VPN\\Version' === $row['swDetectValue']
    && 1 === (int)$row['swRevision']
);
$t->check(
    'save: the same package on another snapin entry is refused',
    'Another snapin entry already uses this package id.'
    === swSaveMessage(swEntry(['package' => 'acme-vpn']))
);
$t->check(
    'save: and the comparison ignores case',
    'Another snapin entry already uses this package id.'
    === swSaveMessage(swEntry(['package' => 'ACME-VPN']))
);
$t->check(
    'save: a choco entry may share the package of a snapin entry',
    '' === swSaveMessage(swEntry(['package' => 'acme-vpn', 'backend' => 'choco']))
);
$again = new Software($goodID);
$again->set('description', 'edited');
$t->check(
    'save: an entry does not collide with its own package',
    '' === swSaveMessage($again)
);

$empty = swEntry(['package' => 'empty-uninstall', 'uninstallSnapin' => '']);
$t->check('save: an empty uninstall snapin saves on a present entry', '' === swSaveMessage($empty));
$t->check(
    'save: and stores NULL for it',
    null === $pdo->query(
        'SELECT swUninstallSnapinID FROM software WHERE swID = ' . (int)$empty->get('id')
    )->fetchColumn()
);
$zero = swEntry(['package' => 'zero-uninstall', 'uninstallSnapin' => 0]);
$t->check('save: a 0 uninstall snapin saves', '' === swSaveMessage($zero));
$t->check(
    'save: and stores NULL, not 0, for it',
    null === $pdo->query(
        'SELECT swUninstallSnapinID FROM software WHERE swID = ' . (int)$zero->get('id')
    )->fetchColumn()
);
$null = swEntry(['package' => 'null-uninstall', 'uninstallSnapin' => null]);
$t->check('save: a null uninstall snapin saves and stores NULL', '' === swSaveMessage($null));
$zeroInstall = new Software($goodID);
$zeroInstall->set('installSnapin', 0);
$t->check(
    'save: changing the install snapin to 0 is refused',
    'A snapin entry needs an install snapin.' === swSaveMessage($zeroInstall)
);
$t->check(
    'save: and the refused save left the install snapin alone',
    12 === (int)$one("SELECT swInstallSnapinID FROM software WHERE swID = $goodID")
);
$absentNone = new Software($goodID);
$absentNone->set('state', 'absent')->set('uninstallSnapin', 0);
$t->check(
    'save: changing the state to absent with no uninstall snapin is refused',
    'An absent snapin entry needs an uninstall snapin.' === swSaveMessage($absentNone)
);
$toSnapin = swEntry(['package' => 'was-choco', 'backend' => 'choco', 'installSnapin' => '']);
swSaveMessage($toSnapin);
$switch = new Software((int)$toSnapin->get('id'));
$switch->set('backend', 'snapin')->set('detectType', 'msi')->set('detectValue', '{X}');
$t->check(
    'save: changing the backend to snapin with no install snapin is refused',
    'A snapin entry needs an install snapin.' === swSaveMessage($switch)
);

// A revision below zero or not a whole number is refused for every writer
// (the page says the same), not left to a database error.
$revMsg = 'Revision must be a whole number, zero or more.';
$t->check(
    'save: a revision of -1 is refused with the revision message',
    $revMsg === swSaveMessage(swEntry(['package' => 'rev-neg', 'revision' => -1]))
);
$t->check(
    'save: a revision that is not a number is refused',
    $revMsg === swSaveMessage(swEntry(['package' => 'rev-text', 'revision' => 'abc']))
);
$t->check(
    'save: a negative revision on a choco entry is refused too',
    $revMsg === swSaveMessage(swEntry(['package' => 'rev-choco', 'backend' => 'choco', 'revision' => -5]))
);
$t->check(
    'save: a revision of 0 saves',
    '' === swSaveMessage(swEntry(['package' => 'rev-zero', 'revision' => 0]))
);
$t->check(
    'save: and a refused revision wrote no row',
    0 === (int)$one("SELECT COUNT(*) FROM software WHERE swPackage IN ('rev-neg', 'rev-text', 'rev-choco')")
);

// ---------------------------------------------------------------------------
// 3. A deleted snapin sets the column to NULL; later saves must still pass.
// ---------------------------------------------------------------------------
$pdo->exec(
    "INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES (20, 'tmp install', 'a.zip', 1), (21, 'tmp remove', 'b.zip', 1)"
);
$orphan = swEntry(['package' => 'orphan', 'installSnapin' => 20, 'uninstallSnapin' => 21]);
$t->check('delete: premise, the entry with two snapins saves', '' === swSaveMessage($orphan));
$orphanID = (int)$orphan->get('id');
$absentOrphan = swEntry(['package' => 'absent-orphan', 'installSnapin' => 12, 'uninstallSnapin' => 21, 'state' => 'absent']);
$t->check('delete: premise, the absent entry saves', '' === swSaveMessage($absentOrphan));
$absentOrphanID = (int)$absentOrphan->get('id');
$pdo->exec('DELETE FROM snapins WHERE sID IN (20, 21)');
$t->check(
    'delete: the entry rows stay and both columns are NULL',
    null === $pdo->query("SELECT swInstallSnapinID FROM software WHERE swID = $orphanID")->fetchColumn()
    && null === $pdo->query("SELECT swUninstallSnapinID FROM software WHERE swID = $orphanID")->fetchColumn()
    && null === $pdo->query("SELECT swUninstallSnapinID FROM software WHERE swID = $absentOrphanID")->fetchColumn()
);
$later = new Software($orphanID);
$later->set('description', 'after the snapin was deleted');
$t->check(
    'delete: a save that changes neither field passes with a NULL install snapin',
    '' === swSaveMessage($later)
);
$later = new Software($absentOrphanID);
$later->set('description', 'after the snapin was deleted');
$t->check(
    'delete: a save that changes none of state, uninstall and backend passes on an absent entry with a NULL uninstall snapin',
    '' === swSaveMessage($later)
);
$later = new Software($absentOrphanID);
$later->set('state', 'present')->set('state', 'absent');
$t->check(
    'delete: setting the same state again still passes',
    '' === swSaveMessage($later)
);
$later = new Software($orphanID);
$later->set('revision', 5);
$t->check('delete: a save that raises the revision passes', '' === swSaveMessage($later));

// ---------------------------------------------------------------------------
// 4. An entry on another backend ignores the five fields.
// ---------------------------------------------------------------------------
foreach (['choco', 'winget', 'flatpak', 'snap'] as $backend) {
    $other = swEntry(
        [
            'package' => "other-$backend",
            'backend' => $backend,
            'version' => 'flatpak' === $backend || 'snap' === $backend ? '' : 'latest',
            'installSnapin' => '',
            'detectType' => 'bogus',
            'detectValue' => '',
            'state' => 'absent',
            'uninstallSnapin' => 0,
        ]
    );
    $t->check("save: a $backend entry ignores the snapin rules", '' === swSaveMessage($other));
}
$choco = swEntry(
    ['package' => 'choco-with-snapin', 'backend' => 'choco', 'installSnapin' => 12, 'uninstallSnapin' => 13]
);
swSaveMessage($choco);
$chocoID = (int)$choco->get('id');
$t->check(
    'save: a choco entry may hold a snapin id, and it is stored',
    12 === (int)$one("SELECT swInstallSnapinID FROM software WHERE swID = $chocoID")
);
$chocoZero = swEntry(['package' => 'choco-zero', 'backend' => 'choco', 'installSnapin' => 0]);
$t->check('save: a choco entry with a 0 snapin id saves (no FK error)', '' === swSaveMessage($chocoZero));
$t->check(
    'save: and stores NULL',
    null === $pdo->query(
        'SELECT swInstallSnapinID FROM software WHERE swID = ' . (int)$chocoZero->get('id')
    )->fetchColumn()
);

// ---------------------------------------------------------------------------
// 5. desired(): the snapin object.
// ---------------------------------------------------------------------------
$pdo->exec('DELETE FROM softwareAssoc');
$pdo->exec(
    "INSERT INTO softwareAssoc (swaHostID, swaSoftwareID, swaSequence) VALUES (1, $goodID, 1), (1, $chocoID, 2)"
);
$desired = SoftwareSet::desired(new Host(1), true);
$byPackage = [];
foreach ($desired['entries'] as $entry) {
    $byPackage[$entry['package']] = $entry;
}
$snapinEntry = $byPackage['acme-vpn'] ?? [];
$t->check(
    'desired: a snapin entry carries a snapin object with exactly the specified keys',
    ['revision', 'detect', 'install', 'uninstall'] === array_keys($snapinEntry['snapin'] ?? [])
    && ['type', 'value'] === array_keys($snapinEntry['snapin']['detect'])
    && ['id', 'file', 'size', 'sha512', 'args', 'run_with', 'run_with_args', 'pack']
        === array_keys($snapinEntry['snapin']['install'] ?? [])
    && ['id', 'file', 'size', 'sha512', 'args', 'run_with', 'run_with_args', 'pack']
        === array_keys($snapinEntry['snapin']['uninstall'] ?? [])
);
$t->check(
    'desired: the values come from the entry and its snapins',
    1 === $snapinEntry['snapin']['revision']
    && ['type' => 'registry', 'value' => 'HKLM\\SOFTWARE\\Acme\\VPN\\Version']
        === $snapinEntry['snapin']['detect']
    && [
        'id' => 12,
        'file' => 'acme-vpn.zip',
        'size' => 1048576,
        'sha512' => 'abcdef',
        'args' => '/q',
        'run_with' => 'cmd.exe',
        'run_with_args' => '/c',
        'pack' => true,
    ] === $snapinEntry['snapin']['install']
    && 13 === $snapinEntry['snapin']['uninstall']['id']
    && false === $snapinEntry['snapin']['uninstall']['pack']
);
$t->check(
    'desired: the entry keeps its existing keys beside snapin',
    ['id', 'backend', 'package', 'version', 'state', 'source', 'args', 'timeout', 'stop_snapins', 'snapin']
    === array_keys($snapinEntry)
);
$t->check(
    'desired: a choco entry with a stored snapin id has no snapin key',
    isset($byPackage['choco-with-snapin'])
    && !array_key_exists('snapin', $byPackage['choco-with-snapin'])
);

$revBefore = State::revision(['software' => $desired]);
$pdo->exec("UPDATE software SET swRevision = 2 WHERE swID = $goodID");
$revAfter = State::revision(['software' => SoftwareSet::desired(new Host(1), true)]);
$t->check('revision: raising swRevision changes State::revision()', $revBefore !== $revAfter);
$pdo->exec("UPDATE software SET swRevision = 2 WHERE swID = $chocoID");
$t->check(
    'revision: the revision of a choco entry is not part of the state',
    $revAfter === State::revision(['software' => SoftwareSet::desired(new Host(1), true)])
);

$pdo->exec('UPDATE snapins SET sEnabled = 0 WHERE sID = 12');
$block = null;
foreach (SoftwareSet::desired(new Host(1), true)['entries'] as $entry) {
    if ('acme-vpn' === $entry['package']) {
        $block = $entry['snapin'];
    }
}
$t->check(
    'desired: a disabled install snapin is sent as install null',
    null !== $block && null === $block['install'] && 13 === $block['uninstall']['id']
);
$pdo->exec('UPDATE snapins SET sEnabled = 1 WHERE sID = 12');
$pdo->exec('UPDATE snapins SET sEnabled = 0 WHERE sID = 13');
foreach (SoftwareSet::desired(new Host(1), true)['entries'] as $entry) {
    if ('acme-vpn' === $entry['package']) {
        $block = $entry['snapin'];
    }
}
$t->check(
    'desired: a disabled uninstall snapin is sent as uninstall null',
    null === $block['uninstall'] && 12 === $block['install']['id']
);
$pdo->exec('UPDATE snapins SET sEnabled = 1 WHERE sID = 13');

$pdo->exec(
    "INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES (30, 'doomed', 'd.zip', 1)"
);
$doomed = swEntry(['package' => 'doomed', 'installSnapin' => 30, 'uninstallSnapin' => '']);
swSaveMessage($doomed);
$pdo->exec(
    'INSERT INTO softwareAssoc (swaHostID, swaSoftwareID, swaSequence) VALUES (1, '
    . (int)$doomed->get('id') . ', 3)'
);
$pdo->exec('DELETE FROM snapins WHERE sID = 30');
foreach (SoftwareSet::desired(new Host(1), true)['entries'] as $entry) {
    if ('doomed' === $entry['package']) {
        $block = $entry['snapin'];
    }
}
$t->check(
    'desired: install is null when the install snapin is gone, uninstall null when there is none',
    null === $block['install'] && null === $block['uninstall']
);

// An old agent (no software-backends-v1) is never sent a snapin entry.
$old = SoftwareSet::desired(new Host(1), false);
$t->check(
    'desired: an agent without the backend feature gets no snapin entry',
    [] === array_filter(
        $old['entries'],
        function ($e) {
            return 'snapin' === $e['backend'];
        }
    )
);

// ---------------------------------------------------------------------------
// 6. The payload route's capability enum.
// ---------------------------------------------------------------------------
$doc = OpenAPI::document(true);
$enum = $doc['paths']['/agent/v1/payload/{capability}/{id}']['get']['parameters'][0]['schema']['enum'] ?? null;
$t->check(
    'openapi: the payload capability enum is snapin, software, update',
    ['snapin', 'software', 'update'] === $enum
);

$t->finish();
