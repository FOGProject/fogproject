<?php
/**
 * An upsert that meets an existing row keeps that row's id (#2844).
 *
 * FOGController::save() writes a new object as INSERT ... ON DUPLICATE KEY
 * UPDATE. When the unique key met an existing row and no value differed, the
 * server reported insertId() 0, and save() failed with "Save completed but no
 * valid ID was assigned" (and logged it) for a write that had stored the data.
 * A host CSV import with an association saves the host twice, and the second
 * save re-upserts the primary MAC, so every such row logged a false "Database
 * save failed". The upsert now ends with `id`=LAST_INSERT_ID(`id`), so
 * insertId() is the existing row's id, changed or not.
 *
 * An upsert that changes nothing (the server counts 0 rows) is a clean save,
 * like an existing object with no change: no history line and no audit row.
 * A changed duplicate still writes both.
 *
 * Cases:
 *   - a new object gets its new id, a history line and an audit row;
 *   - a second object on the same unique key and values is a success with
 *     the EXISTING row's id, and writes no history and no audit row;
 *   - the same with a changed non-key value: the existing id, value updated,
 *     one history line and an audit row;
 *   - the same on hostMAC (the real import case, MACAddressAssociation);
 *   - an id that names no row, with a unique key that hits another row;
 *   - a plainInsert() duplicate still throws DuplicateKey (#2756).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/save-upsert-keeps-row-id-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP save upsert keeps row id: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Audit\Audit;
use FOG\Exception\DuplicateKey;
use FOG\Items\User;

$t = new FogChecks();

$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('save-upsert-keeps-row-id');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// Sign a real user in, so logHistory() writes, and open an audit header, so
// _auditChanges() writes. Without both, a "no row written" check cannot fail.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (9001, 'upsert-tester', 'x')");
$actingUser = new User(9001);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $actingUser);
$GLOBALS['currentUser'] = $actingUser;
$t->check('premise: the acting user is valid, so logHistory() writes', $actingUser->isValid());
$t->check('premise: an audit header exists', (bool)Audit::record(['type' => 'test', 'subjectType' => 'imagetype', 'subjectID' => 1]));

$imageType = static function ($name, $type) {
    return (new \FOG\Items\ImageType())->set('name', $name)->set('type', $type);
};
$rows = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
// Only the saved object's own lines: the hook system saves its own HookEvent
// rows (with history lines) the first time it runs.
$historyRows = static function ($subjectType = 'imagetype') use ($pdo) {
    $count = $pdo->prepare('SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = ?');
    $count->execute([$subjectType]);

    return (int)$count->fetchColumn();
};
$auditRows = static function () use ($rows) {
    return $rows('auditChange');
};

$pdo->exec('DELETE FROM `imageTypes`');

// A new object gets its new id, a history line and an audit row.
$h0 = $historyRows();
$a0 = $auditRows();
$firstSave = $imageType('Alpha', 'ka');
$saved = $firstSave->save();
$firstId = (int)$firstSave->get('id');
$t->check('a new upsert is saved', false !== $saved);
$t->check('it gets the new row id', $firstId > 0
    && $firstId === (int)$pdo->query("SELECT `imageTypeID` FROM `imageTypes` WHERE `imageTypeValue` = 'ka'")->fetchColumn());
$t->check('a new row writes a history line', $historyRows() === $h0 + 1);
$t->check('a new row writes an audit row', $auditRows() > $a0);

// The same unique key, the same values: success, the existing id, and a
// clean save (the server counts 0 rows, so no history and no audit row).
$h0 = $historyRows();
$a0 = $auditRows();
$unchangedDup = $imageType('Alpha', 'ka');
$saved = $unchangedDup->save();
$t->check('a no-change duplicate is a success', false !== $saved);
$t->check('a no-change duplicate gets the EXISTING id', $firstId === (int)$unchangedDup->get('id'));
$t->check('and stores no second row', 1 === $rows('imageTypes'));
$t->check('and writes no history line', $historyRows() === $h0);
$t->check('and writes no audit row', $auditRows() === $a0);

// A changed non-key value: the existing id, value updated, history and audit.
$h0 = $historyRows();
$a0 = $auditRows();
$changedDup = $imageType('Renamed', 'ka');
$saved = $changedDup->save();
$t->check('a changed duplicate is a success', false !== $saved);
$t->check('a changed duplicate gets the EXISTING id', $firstId === (int)$changedDup->get('id'));
$t->check(
    'and the value is updated',
    'Renamed' === $pdo->query("SELECT `imageTypeName` FROM `imageTypes` WHERE `imageTypeValue` = 'ka'")->fetchColumn()
);
$t->check('and writes one history line', $historyRows() === $h0 + 1);
$t->check('and writes an audit row', $auditRows() > $a0);

// A new row after the duplicates still gets a fresh id (not a stale one).
$laterNew = $imageType('Delta', 'kd');
$laterNew->save();
$t->check('a later new row gets a new id', (int)$laterNew->get('id') > $firstId);

// An id that names no row, with a unique key that hits another row.
$namedIdDup = $imageType('Taken', 'ka');
$namedIdDup->set('id', 9999);
$saved = $namedIdDup->save();
$t->check('an id that names no row, on a duplicate key, is a success', false !== $saved);
$t->check('and stores no second row for it', 2 === $rows('imageTypes'));

// plainInsert() keeps its DuplicateKey (#2756).
$caught = false;
try {
    $imageType('Other', 'ka')->plainInsert()->save();
} catch (DuplicateKey $e) {
    $caught = true;
}
$t->check('a plainInsert() duplicate still throws DuplicateKey', $caught);

// The import case: a host's primary MAC upserted a second time.
$host = (new \FOG\Items\Host())->set('name', 'imphost');
$host->save();
$hostId = (int)$host->get('id');
$primaryMac = static function () use ($hostId) {
    return (new \FOG\Items\MACAddressAssociation())
        ->set('hostID', $hostId)
        ->set('mac', 'aa:bb:cc:dd:ee:01')
        ->set('primary', 1);
};
$firstMac = $primaryMac();
$t->check('the first MAC upsert is saved', false !== $firstMac->save());
$macId = (int)$firstMac->get('id');
$t->check('it has an id', $macId > 0);
$h0 = $historyRows('macaddressassociation');
$a0 = $auditRows();
$secondMac = $primaryMac();
$saved = $secondMac->save();
$t->check('the second, identical MAC upsert is a success', false !== $saved);
$t->check('it keeps the existing row id', $macId === (int)$secondMac->get('id'));
$t->check('and stores one MAC row', 1 === $rows('hostMAC'));
$t->check('and writes no history line and no audit row', $historyRows('macaddressassociation') === $h0 && $auditRows() === $a0);
$t->check(
    'premise: the first MAC upsert did write a history line',
    $historyRows('macaddressassociation') >= 1
);

$t->finish();
