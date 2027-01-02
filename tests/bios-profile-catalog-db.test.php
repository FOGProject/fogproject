<?php

declare(strict_types=1);

use FOG\Util\BiosProfileCatalog;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP BIOS profile catalog: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

function requireCatalogResult(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        FogTestHarness::verdict(1);
    }
}

$pdo = efdBoot('biosprofiles');
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Fixture A'), (2, 'Fixture B')");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'fixture-reader', 'x')");
$target = [
    'vendor' => 'Fixture Vendor', 'model' => 'Fixture Model',
    'variant' => 'Fixture Variant', 'firmware' => 'V1', 'provider' => 'thinklmi',
];
$settings = [[
    'provider' => 'thinklmi', 'id' => 'KeyboardBeep', 'type' => 'enumeration',
    'choices' => ['Enable', 'Disable'], 'current' => 'Enable',
]];
$report = $target + ['schema' => 1, 'settings' => $settings];
$enable = ['KeyboardBeep' => ['mode' => 'required', 'value' => 'Enable']];
$disable = ['KeyboardBeep' => ['mode' => 'required', 'value' => 'Disable']];

FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['hardwaremodel.view', 'hardwaremodel.edit']]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
try {
    BiosProfileCatalog::save(1, 'Refused', 0, true, $target, $enable, $report);
    requireCatalogResult(false, 'Model viewing does not grant profile editing');
} catch (\Exception $exception) {
    requireCatalogResult($exception->getCode() === 403, 'Model editing does not grant profile editing');
}
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

requireCatalogResult(BiosProfileCatalog::revision(1) === null, 'A model has no default initially');
$initial = BiosProfileCatalog::save(1, 'Quiet', 0, true, $target, $disable, $report);
$pinned = BiosProfileCatalog::revision(1);
requireCatalogResult($pinned !== null && $pinned['id'] === $initial, 'Resolve the new default');
$id = BiosProfileCatalog::profileOfRevision($initial);
$updated = BiosProfileCatalog::save(1, 'Quiet', $initial, true, $target, $enable, $report, $id);
requireCatalogResult($updated !== $initial, 'Edits append revisions');
requireCatalogResult(BiosProfileCatalog::revision(1, $initial) === $pinned, 'An already pinned revision cannot change');
requireCatalogResult(BiosProfileCatalog::revision(1, $initial) !== BiosProfileCatalog::revision(1), 'Default uses the new head');
requireCatalogResult(BiosProfileCatalog::revision(2, $initial) === null, 'Revision cannot cross model boundaries');

$other = BiosProfileCatalog::save(1, 'Diagnostic', 0, true, $target, [], $report);
requireCatalogResult((BiosProfileCatalog::revision(1)['id'] ?? null) === $other, 'A second profile may own the default');
BiosProfileCatalog::save(1, 'Diagnostic', $other, false, $target, [], $report, BiosProfileCatalog::profileOfRevision($other));
requireCatalogResult(BiosProfileCatalog::revision(1) === null, 'Default can be cleared without deleting a revision');

try {
    BiosProfileCatalog::save(1, 'Quiet', $initial, false, $target, $disable, $report, $id);
    requireCatalogResult(false, 'Stale edits must fail');
} catch (\RuntimeException $exception) {
    requireCatalogResult($exception->getCode() === 409, 'Stale edits fail with a conflict');
}
try {
    BiosProfileCatalog::save(1, 'Invalid', 0, false, $target, [
        'KeyboardBeep' => ['mode' => 'required', 'value' => 'Undefined'],
    ], $report);
    requireCatalogResult(false, 'Undocumented choices must fail');
} catch (\InvalidArgumentException $exception) {
    requireCatalogResult($exception->getCode() === 400, 'Unknown choice is invalid input');
}
$count = $pdo->query('SELECT COUNT(*) FROM `hardwareModelBiosProfileRevisions`');
requireCatalogResult($count !== false && (int)$count->fetchColumn() === 4, 'Failed saves leave the catalog unchanged');
if ($count !== false) {
    $count->closeCursor();
}
$audits = $pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'hardwaremodel.biosprofile'");
requireCatalogResult($audits !== false && (int)$audits->fetchColumn() === 4, 'Each saved revision is audited');
if ($audits !== false) {
    $audits->closeCursor();
}
BiosProfileCatalog::change(1, $id, 'Renamed');
$profiles = array_column(BiosProfileCatalog::profiles(1), null, 'id');
requireCatalogResult($profiles[$id]['name'] === 'Renamed' && $profiles[$id]['revision'] === $updated, 'Rename keeps the ID and head revision');
requireCatalogResult(BiosProfileCatalog::revision(1, $initial, $id) === $pinned, 'Revision resolution binds the profile ID');
requireCatalogResult(BiosProfileCatalog::revision(1, $initial, BiosProfileCatalog::profileOfRevision($other)) === null, 'A foreign profile ID cannot read the revision');
BiosProfileCatalog::change(1, $id, null);
requireCatalogResult(BiosProfileCatalog::revision(1, $initial, $id) === null, 'An archived profile is absent from the model resource');
requireCatalogResult(BiosProfileCatalog::pinnedRevision($initial) === $pinned, 'Archiving preserves task revision lookup');
echo "PASS BIOS profile catalog\n";
FogTestHarness::verdict();
