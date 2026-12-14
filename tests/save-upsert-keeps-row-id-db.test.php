<?php
/**
 * An upsert that meets an existing row keeps that row's id (#2844).
 *
 * FOGController::save() writes a new object as INSERT ... ON DUPLICATE KEY
 * UPDATE. When the unique key met an existing row and no value differed, the
 * server reported insertId() 0, and save() threw "Save completed but no valid
 * ID was assigned" for a write that had stored the data. A host CSV import
 * with an association saves the host twice, and the second save re-upserts
 * the primary MAC, so every such row logged a false "Database save failed".
 * The upsert now ends with `id`=LAST_INSERT_ID(`id`), so insertId() is the
 * existing row's id, changed or not.
 *
 * Cases:
 *   - a new object gets its new id;
 *   - a second object on the same unique key and values gets the EXISTING
 *     row's id, with no throw and no fault logged;
 *   - the same with a changed non-key value: the existing id, value updated;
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

use FOG\Exception\DuplicateKey;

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

$imageType = static function ($name, $type) {
    return (new \FOG\Items\ImageType())->set('name', $name)->set('type', $type);
};
$rows = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$faults = static function () use ($pdo) {
    // The save failure sink writes to the log tables; none may grow.
    return (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hText` LIKE '%no valid ID%' OR `hText` LIKE '%save failed%'")->fetchColumn();
};

$pdo->exec('DELETE FROM `imageTypes`');

// A new object gets its new id.
$a = $imageType('Alpha', 'ka');
$ok = $a->save();
$aid = (int)$a->get('id');
$t->check('a new upsert is saved', false !== $ok);
$t->check('it gets the new row id', $aid > 0
    && $aid === (int)$pdo->query("SELECT `imageTypeID` FROM `imageTypes` WHERE `imageTypeValue` = 'ka'")->fetchColumn());

// The same unique key, the same values: the existing id, no throw.
$thrown = null;
$b = $imageType('Alpha', 'ka');
try {
    $ok = $b->save();
} catch (\Throwable $e) {
    $thrown = $e;
}
$t->check('a no-change duplicate does not throw', null === $thrown);
$t->check('a no-change duplicate is a success', false !== $ok);
$t->check('a no-change duplicate gets the EXISTING id', $aid === (int)$b->get('id'));
$t->check('and stores no second row', 1 === $rows('imageTypes'));

// A changed non-key value: the existing id, value updated.
$c = $imageType('Renamed', 'ka');
$ok = $c->save();
$t->check('a changed duplicate is a success', false !== $ok);
$t->check('a changed duplicate gets the EXISTING id', $aid === (int)$c->get('id'));
$t->check(
    'and the value is updated',
    'Renamed' === $pdo->query("SELECT `imageTypeName` FROM `imageTypes` WHERE `imageTypeValue` = 'ka'")->fetchColumn()
);

// A new row after the duplicates still gets a fresh id (not a stale one).
$d = $imageType('Delta', 'kd');
$d->save();
$t->check('a later new row gets a new id', (int)$d->get('id') > $aid);

// An id that names no row, with a unique key that hits another row.
$e2 = $imageType('Taken', 'ka');
$e2->set('id', 9999);
$thrown = null;
try {
    $e2->save();
} catch (\Throwable $e) {
    $thrown = $e;
}
$t->check('an id that names no row, on a duplicate key, does not throw', null === $thrown);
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
$hid = (int)$host->get('id');
$mk = static function () use ($hid) {
    return (new \FOG\Items\MACAddressAssociation())
        ->set('hostID', $hid)
        ->set('mac', 'aa:bb:cc:dd:ee:01')
        ->set('primary', 1);
};
$m1 = $mk();
$t->check('the first MAC upsert is saved', false !== $m1->save());
$mid = (int)$m1->get('id');
$t->check('it has an id', $mid > 0);
$before = $faults();
$m2 = $mk();
$thrown = null;
try {
    $ok = $m2->save();
} catch (\Throwable $e) {
    $thrown = $e;
}
$t->check('the second, identical MAC upsert does not throw', null === $thrown);
$t->check('it is a success', false !== $ok);
$t->check('it keeps the existing row id', $mid === (int)$m2->get('id'));
$t->check('it logs no failure', $before === $faults());
$t->check('and stores one MAC row', 1 === $rows('hostMAC'));

$t->finish();
