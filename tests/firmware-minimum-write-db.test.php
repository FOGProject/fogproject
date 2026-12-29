<?php
/**
 * Shared minimum writes check both permissions and commit their audit with the change (#3148).
 * Requires an isolated server via FOG_TEST_DSN.
 *
 * @category Tests
 * @package FOGProject
 */

use FOG\Service\NodeWrites;
use FOG\Util\FirmwareCompliance;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware minimum writes: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('firmwareminimum');
$t = new FogChecks();
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Model 1'), (2, 'Model 2')");
$guid = '12345678-1111-2222-aaaa-123456789abc';
$model = 'hardwaremodel.edit';
$firmware = 'firmware.approve';
$grant = static function (array $permissions): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
};
$write = static function (?string $value, string $format = 'triplet') use ($guid): int {
    try {
        FirmwareCompliance::setMinimum(1, strtoupper($guid), $value, $format);
        return 200;
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
};
$rows = static function () use ($pdo): array {
    return $pdo->query(
        'SELECT `hfmModelID`, `hfmGuid`, `hfmVersion`, `hfmVersionFormat` '
        . 'FROM `hardwareModelFirmwareMinimums` ORDER BY `hfmModelID`'
    )->fetchAll(\PDO::FETCH_NUM);
};
$audit = static function () use ($pdo): array {
    return $pdo->query(
        'SELECT `alCreatedBy`, `alSubjectType`, `alSubjectID`, `alOutcome`, `alText` FROM `auditLog` '
        . "WHERE `alType` = 'hardwaremodel.firmwareminimum' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
};

foreach ([[], [$model], [$firmware]] as $permissions) {
    $grant($permissions);
    $t->check('each incomplete permission set refuses a write', 403 === $write('1.2.3') && [] === $rows());
}
$grant([$model, $firmware]);
NodeWrites::useForTest(null, true);
$t->check('even an authorized write must go to the main server', 403 === $write('1.2.3') && [] === $rows());
NodeWrites::useForTest();
$t->check('a value must match the declared format', 400 === $write('1.2') && [] === $rows());
$t->check('an unknown format is refused', 400 === $write('1.2.3', 'unknown') && [] === $rows());
try {
    FirmwareCompliance::setMinimum(1, 'bad-guid', '1.2.3', 'triplet');
    $badGuid = 200;
} catch (\InvalidArgumentException $e) {
    $badGuid = (int)$e->getCode();
}
$t->check('an invalid GUID is refused', 400 === $badGuid && [] === $rows());
try {
    FirmwareCompliance::setMinimum(3, $guid, '1.2.3', 'triplet');
    $missing = 200;
} catch (\InvalidArgumentException $e) {
    $missing = (int)$e->getCode();
}
$t->check('a missing model is refused', 404 === $missing && [] === $rows());
$t->check('refused writes have no change audit', [] === $audit());
$t->check('both permissions allow a normalized GUID', 200 === $write('1.2.3') && [[1, $guid, '1.2.3', 'triplet']] === $rows());
$t->check('repeating a value does not create another audit', 200 === $write('1.2.3') && 1 === count($audit()));

$grant([$model]);
$t->check('removal also requires both permissions', 403 === $write(null) && 1 === count($rows()));
$grant([$model, $firmware]);
FirmwareCompliance::setMinimum(2, $guid, '9.0.0', 'triplet');
$t->check('updating one model leaves the other model alone', 200 === $write('1.2.3.4', 'quad') && [
    [1, $guid, '1.2.3.4', 'quad'], [2, $guid, '9.0.0', 'triplet']
] === $rows());

$pdo->exec("CREATE TRIGGER `refuse_minimum_audit` BEFORE INSERT ON `auditLog` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture denies audit'");
$t->check('an audit failure rolls back a write', 200 !== $write('2.3.4') && [1, $guid, '1.2.3.4', 'quad'] === $rows()[0]);
$t->check('an audit failure rolls back removal', 200 !== $write(null) && [1, $guid, '1.2.3.4', 'quad'] === $rows()[0]);
$pdo->exec('DROP TRIGGER `refuse_minimum_audit`');
$t->check('both permissions allow removal', 200 === $write(null) && [[2, $guid, '9.0.0', 'triplet']] === $rows());
$t->check('repeating a removal does not create another audit', 200 === $write(null) && 4 === count($audit()));

$auditRows = $audit();
$initial = ['version' => '1.2.3', 'versionFormat' => 'triplet'];
$updated = ['version' => '1.2.3.4', 'versionFormat' => 'quad'];
foreach ([0 => [null, $initial], 2 => [$initial, $updated], 3 => [$updated, null]] as $index => [$old, $new]) {
    $row = $auditRows[$index] ?? [];
    $t->check(
        'each audit names the actor and exact change',
        ['field-tester', 'hardwaremodel', 1, 'allowed'] === array_slice($row, 0, 4)
        && ['guid' => $guid, 'before' => $old, 'after' => $new] === json_decode($row[4] ?? '', true)
    );
}
$t->finish();
