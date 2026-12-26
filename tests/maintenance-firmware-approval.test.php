<?php
/**
 * Temporary write candidates must match a current local firmware decision.
 * The policy reads are real; the database supplies independent test rows.
 */

use FOG\Base\FOGBase;
use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('maintenance-firmware-approval');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
FOGBase::$settingsCacheTTL = 0;

$guid = '1c842681-4a14-42bf-9b74-4babda850a12';
$secondGuid = 'c7ddceb2-afa5-4059-a668-4ece8bf9ac24';
$sha = str_repeat('a', 64);
$cab = 'bios-2.1.cab';
$version = '2.1a';
$approved = [
    'fdGuid' => $guid,
    'fdVersion' => $version,
    'fdCab' => $cab,
    'fdSha256' => $sha,
    'fdState' => 'approved'
];

$db->responder = static function ($sql, $params) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => FirmwareApproval::SETTING, 'settingValue' => 'off']];
    }
    if (false !== strpos($sql, '`hwmFirmwarePolicy`')) {
        switch ((int)$params[':id']) {
            case 41:
                return [['hwmFirmwarePolicy' => 'off']];
            case 42:
                return [['hwmFirmwarePolicy' => 'none']];
            case 43:
                throw new \PDOException('model read failed');
            case 44:
                return [];
            case 45:
                return [['hwmFirmwarePolicy' => null]];
            default:
                return [['hwmFirmwarePolicy' => 'required']];
        }
    }
    return [];
};
$modelRead = $db->responder;
$canUse = static function (
    array $rows,
    int $hostID = 41,
    bool $readFails = false
) use ($db, $modelRead, $guid, $secondGuid, $version, $cab, $sha): bool {
    $db->responder = static function ($sql, $params) use ($modelRead, $rows, $readFails) {
        if (false !== strpos($sql, 'FROM `firmwareDecision`')) {
            if ($readFails) {
                throw new \PDOException('decision read failed');
            }
            return $rows;
        }
        return $modelRead($sql, $params);
    };
    return FirmwareApproval::maintenanceReleaseApproved(
        $hostID,
        [$guid, $secondGuid],
        $version,
        $cab,
        $sha
    );
};

$t->check('exact approval works when the global and model policy are off', $canUse([$approved]));
$t->check('exact approval works with a required model policy', $canUse([$approved], 46));
$t->check('exact approval works with no assigned model', $canUse([$approved], 45));
$t->check('an existing inventory-only model denies an exact approval', !$canUse([$approved], 42));
$t->check('an unreadable or missing host cannot use an approval', !$canUse([$approved], 43) && !$canUse([$approved], 44));
$t->check('global off alone leaves an undecided release refused', !$canUse([]));
$t->check('failed decision reads refuse the release', !$canUse([$approved], 41, true));

foreach ([
    'GUID' => ['fdGuid' => '27be16d7-f654-449d-a2be-c35408764ee2'],
    'version' => ['fdVersion' => '2.2'],
    'version case' => ['fdVersion' => strtoupper($version)],
    'CAB name' => ['fdCab' => 'other.cab'],
    'CAB case' => ['fdCab' => strtoupper($cab)],
    'digest' => ['fdSha256' => str_repeat('b', 64)],
    'state' => ['fdState' => 'pending']
] as $field => $difference) {
    $t->check("approval cannot be borrowed across $field", !$canUse([$difference + $approved]));
}
$t->check(
    'a device GUID identifies a release regardless of hex letter case',
    $canUse([['fdGuid' => strtoupper($secondGuid)] + $approved])
);
$t->check(
    'an excluded GUID wins for the same device release even without CAB facts',
    !$canUse([$approved, [
        'fdGuid' => $secondGuid,
        'fdState' => 'excluded',
        'fdCab' => '',
        'fdSha256' => ''
    ] + $approved])
);
$t->check(
    'the native exact CAB exclusion still wins across releases',
    !$canUse([$approved, ['fdGuid' => 'unrelated', 'fdVersion' => '1.2', 'fdState' => 'excluded'] + $approved])
);
$t->check('revocation is observed on the next evaluation', $canUse([$approved]) && !$canUse([]));
$t->finish();
