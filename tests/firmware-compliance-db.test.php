<?php
/**
 * Firmware minimums survive the named schema step and are scoped by model.
 * Requires an isolated server via FOG_TEST_DSN.
 *
 * @category Tests
 * @package FOGProject
 */

use FOG\Db\SchemaReconciler;
use FOG\Items\Schema;
use FOG\Util\FirmwareCompliance;

require_once __DIR__ . '/lib/named-schema-db.php';
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware compliance: FOG_TEST_DSN not set\n";
    exit(0);
}
define('FOG_SCHEMA', 570);
FogTestHarness::boot('firmware-compliance-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(SchemaReconciler::portableDdl(
    $manifest['tables']['hardwareModels']['create'],
    SchemaReconciler::serverVersion()
));
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Model 1'), (2, 'Model 2'), (3, 'Model 3')");
$oldCreate = str_replace(
    " `hfVersionFormat` varchar(32) NOT NULL DEFAULT '',",
    '',
    $manifest['tables']['hostFirmware']['create']
);
$pdo->exec($oldCreate);
$pdo->exec("INSERT INTO `hostFirmware` (`hfHostID`, `hfDeviceID`, `hfVersion`) VALUES (1, 'bios', '1.2.3')");

$steps = array_column(Schema::namedSteps(), null, 'id');
foreach (['gh3148-firmware-version-format', 'gh3148-hardware-model-firmware-minimums'] as $id) {
    $run = $steps[$id]['run'];
    foreach ([1, 2] as $pass) {
        $statements = $run();
        foreach ($statements as $statement) {
            $t->check("$id applies on pass $pass", $execute($statement, $id, $statements));
        }
    }
}
$t->check(
    'legacy inventory keeps its version and gains an empty format',
    ['hfVersion' => '1.2.3', 'hfVersionFormat' => ''] === $pdo->query(
        'SELECT `hfVersion`, `hfVersionFormat` FROM `hostFirmware`'
    )->fetch(\PDO::FETCH_ASSOC)
);
$t->check('an existing model defaults to no minimum', FirmwareCompliance::NO_REQUIREMENT === FirmwareCompliance::forModel(1, null)['status']);

$guid = '12345678-1111-2222-aaaa-123456789abc';
$insert = $pdo->prepare(
    'INSERT INTO `hardwareModelFirmwareMinimums` (`hfmModelID`, `hfmGuid`, `hfmVersion`, `hfmVersionFormat`) '
    . "VALUES (?, ?, ?, 'triplet')"
);
$insert->execute([1, $guid, '1.2.3']);
$insert->execute([2, $guid, '2.0.0']);
$device = [['guids' => $guid, 'name' => 'System firmware', 'version' => '1.2.3', 'versionFormat' => 'triplet']];
$t->check('model 1 passes its own minimum', FirmwareCompliance::COMPLIANT === FirmwareCompliance::forModel(1, $device)['status']);
$t->check('model 2 is below its own minimum', FirmwareCompliance::BELOW === FirmwareCompliance::forModel(2, $device)['status']);
$t->check('model 3 has no minimum', FirmwareCompliance::NO_REQUIREMENT === FirmwareCompliance::forModel(3, null)['status']);
$t->check('the legacy snapshot is not used as evidence', FirmwareCompliance::UNKNOWN === FirmwareCompliance::forModel(1, null)['status']);
try {
    $insert->execute([1, strtoupper($guid), '3.0.0']);
    $duplicate = false;
} catch (\PDOException $e) {
    $duplicate = 1062 === ($e->errorInfo[1] ?? null);
}
$t->check('a model cannot hold a duplicate GUID with different case', $duplicate);
try {
    $pdo->exec('DELETE FROM `hardwareModels` WHERE `hwmID` = 1');
    $blocked = false;
} catch (\PDOException $e) {
    $blocked = 1451 === ($e->errorInfo[1] ?? null);
}
$t->check('deleting a model cannot silently remove its minimums', $blocked);
// The devices that the computers of a model reported.
$pdo->exec('CREATE TABLE `hosts` (`hostID` int NOT NULL PRIMARY KEY, `hostHardwareModelID` int DEFAULT NULL)');
$pdo->exec('INSERT INTO `hosts` VALUES (11, 1), (12, 1), (13, 2), (14, NULL)');
$pdo->exec('DELETE FROM `hostFirmware`');
$report = $pdo->prepare(
    'INSERT INTO `hostFirmware` (`hfHostID`, `hfDeviceID`, `hfName`, `hfGuids`, `hfVersion`, `hfVersionFormat`) '
    . 'VALUES (?, ?, ?, ?, ?, ?)'
);
$other = '87654321-1111-2222-aaaa-123456789abc';
foreach ([
    [11, 'bios', 'System firmware', strtoupper($guid) . "\n" . $other, '1.10.0', 'triplet'],
    [12, 'bios', 'System firmware', $guid . "\n" . $other, '1.9.0', 'triplet'],
    [12, 'old', 'No format', $other, '5', ''],
    [12, 'none', 'No GUID', '', '1.0.0', 'triplet'],
    [13, 'dock', 'Dock', $other, '3.0.0', 'triplet'],
    [14, 'tpm', 'TPM', $other, '7.0.0', 'triplet'],
] as $row) {
    $report->execute($row);
}
$t->check(
    'a model lists each device once, with its newest version, and none that cannot be compared',
    [['name' => 'System firmware', 'guids' => [$guid, $other], 'version' => '1.10.0', 'versionFormat' => 'triplet']]
    === FirmwareCompliance::knownDevices(1)
);
$t->check(
    'the host scope limits what is listed',
    ['1.9.0'] === array_column(FirmwareCompliance::knownDevices(1, '`hosts`.`hostID` IN (12, 13)'), 'version')
    && [] === FirmwareCompliance::knownDevices(1, '1 = 0')
);
$t->check('a model with no computer lists nothing', [] === FirmwareCompliance::knownDevices(3));
$pdo->exec('RENAME TABLE `hostFirmware` TO `firmwareAway`');
$t->check('a failed read lists nothing and does not stop the caller', [] === FirmwareCompliance::knownDevices(1));
$pdo->exec('RENAME TABLE `firmwareAway` TO `hostFirmware`');
$read = static function () {
    try {
        return FirmwareCompliance::minimums(2);
    } catch (\Exception $e) {
        return [get_class($e), $e->getMessage()];
    }
};
$pdo->exec('RENAME TABLE `hardwareModelFirmwareMinimums` TO `minimumsAway`');
$t->check('code that runs before the schema step reads no minimum', [] === $read());
$pdo->exec('CREATE TABLE `hardwareModelFirmwareMinimums` (`hfmModelID` int)');
$t->check(
    'another read error is no missing minimum, and its text names no database error',
    ['RuntimeException', 'The firmware minimums could not be read. Try again.'] === $read()
);
$t->finish();
