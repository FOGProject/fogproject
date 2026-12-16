<?php
/**
 * The firmware policy of a hardware model only tightens (#2651, ADR 0057).
 *
 * THE RISK. A machine reports its own SMBIOS strings, so a machine chooses
 * its own automatic model. If a model policy could loosen the global
 * FOG_FIRMWARE_APPROVAL setting, a machine that reports the strings of a
 * permissive model would give itself the permissive policy. The effective
 * mode must be the stricter of the setting and the policy, whether the host
 * was pinned (hostHardwareModelManual 1) or chose its model by inventory (0).
 *
 * WHAT THIS DRIVES, through the real FirmwareApproval with a database
 * stand-in that answers the one SELECT that joins the host to its model:
 *  - effectiveMode() for both settings and every policy;
 *  - modeForHost() for the same table, with the manual flag at 0 and 1: the
 *    result is the same, and the SQL never names the flag;
 *  - an unknown policy reads as required;
 *  - a database that throws reads as required;
 *  - a host with no model reads as the setting;
 *  - the cab gate refuses everything at `none`, and an exclusion is never
 *    relaxed at any level.
 *
 * Needs no database.
 *
 * Usage: php tests/firmware-model-policy.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('firmware-model-policy');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
\FOG\Base\FOGBase::$settingsCacheTTL = 0;

/**
 * What the stand-in holds.
 */
class FmpWorld
{
    /** @var string the FOG_FIRMWARE_APPROVAL value */
    public $mode = 'off';
    /** @var string|null the policy of the host's model; null is no model */
    public $policy = null;
    /** @var int the manual flag of the host; the read must not use it */
    public $manual = 0;
    /** @var bool whether the policy read throws */
    public $throws = false;
    /** @var array every statement the read ran */
    public $sql = [];

    /**
     * Sets one property, so an analyzer does not narrow it to a literal.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}
$world = new FmpWorld();
$db->responder = function ($sql, $params) use ($world) {
    $sql = (string)preg_replace('/\s+/', ' ', $sql);
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => 'FOG_FIRMWARE_APPROVAL', 'settingValue' => $world->mode]];
    }
    if (false !== strpos($sql, '`hwmFirmwarePolicy`')) {
        $world->sql[] = $sql;
        if ($world->throws) {
            throw new \PDOException('read failed');
        }
        // A read that names the manual flag gets no row for a pinned host,
        // so a policy that applied only to automatic hosts fails the
        // manual-1 cases (ADR 0057: the read must not depend on the flag).
        if (false !== stripos($sql, 'Manual') && $world->manual) {
            return [];
        }
        return [['hwmFirmwarePolicy' => $world->policy]];
    }
    return [];
};

$rank = ['off' => 0, 'required' => 1, 'none' => 2];
$policies = ['', 'off', 'required', 'none'];
foreach (['off', 'required'] as $global) {
    foreach ($policies as $policy) {
        $expect = '' === $policy || $rank[$global] >= $rank[$policy] ? $global : $policy;
        $t->check(
            "effectiveMode($global, '$policy') is $expect",
            $expect === FirmwareApproval::effectiveMode($global, $policy)
        );
        foreach ([0, 1] as $manual) {
            $world->setField('mode', $global);
            $world->setField('policy', $policy);
            $world->setField('manual', $manual);
            $t->check(
                "modeForHost: setting $global, policy '$policy', manual $manual is $expect",
                $expect === FirmwareApproval::modeForHost(12)
            );
        }
    }
}
$t->check(
    'the SQL that reads the policy never names the manual flag',
    [] !== $world->sql && 0 === count(array_filter($world->sql, function ($s) {
        return false !== stripos($s, 'Manual');
    }))
);
foreach (['bogus', 'OFF', ' none', 'Required'] as $policy) {
    foreach (['off', 'required'] as $global) {
        $t->check(
            "an unknown policy '$policy' with setting $global reads as required",
            'required' === FirmwareApproval::effectiveMode($global, $policy)
        );
    }
}
$t->check(
    'a setting that is not a mode reads as required, whatever the policy',
    'required' === FirmwareApproval::effectiveMode('garbage', '')
        && 'required' === FirmwareApproval::effectiveMode('garbage', 'off')
        && 'none' === FirmwareApproval::effectiveMode('garbage', 'none')
);

$world->setField('mode', 'off');
$world->setField('policy', null);
$t->check('a host with no model reads as the setting (off)', 'off' === FirmwareApproval::modeForHost(12));
$world->setField('mode', 'required');
$t->check('a host with no model reads as the setting (required)', 'required' === FirmwareApproval::modeForHost(12));
$world->setField('mode', 'off');
$world->setField('policy', 'bogus');
$t->check('a bad stored policy reads as required', 'required' === FirmwareApproval::modeForHost(12));

$world->setField('mode', 'off');
$world->setField('policy', 'off');
$world->setField('throws', true);
$t->check('a policy read that throws reads as required', 'required' === FirmwareApproval::modeForHost(12));
$world->setField('throws', false);

foreach (['off', 'required', 'none'] as $mode) {
    $t->check(
        "cabAllowed($mode): an excluded row refuses, with an approved row beside it",
        !FirmwareApproval::cabAllowed($mode, ['excluded'])
            && !FirmwareApproval::cabAllowed($mode, ['approved', 'excluded'])
    );
}
$t->check(
    'cabAllowed(none) refuses with an approved row and with no row',
    !FirmwareApproval::cabAllowed('none', ['approved']) && !FirmwareApproval::cabAllowed('none', [])
);
$t->check(
    'cabAllowed keeps off and required as they were',
    FirmwareApproval::cabAllowed('off', [])
        && FirmwareApproval::cabAllowed('required', ['approved'])
        && !FirmwareApproval::cabAllowed('required', [])
);
$t->check(
    'POLICIES is empty, off, required and none, and nothing else',
    ['', 'off', 'required', 'none'] === (new \ReflectionClassConstant(FirmwareApproval::class, 'POLICIES'))->getValue()
);

// policyFromModel(): true only when the model policy tightened the rule.
foreach ([
    ['off', 'required', true],
    ['required', 'required', false],
    ['required', 'off', false],
    ['off', '', false],
    ['required', '', false],
    ['off', 'none', true],
    ['required', 'none', true],
    ['none', 'none', false],
] as [$g, $p, $want]) {
    $t->check(
        "policyFromModel($g, '$p') is " . json_encode($want),
        $want === FirmwareApproval::policyFromModel($g, $p)
    );
}

// The host Firmware tab line: the label of the EFFECTIVE mode, and the
// model named only when its policy tightened the rule.
$t->check(
    'tab line: global required, model off says the global setting',
    'Firmware policy: Flash approved releases only (global setting)'
        === FirmwareApproval::policyLine('required', 'off', 'T580')
);
$t->check(
    'tab line: global off, model required names the model',
    'Firmware policy: Flash approved releases only (from model T580)'
        === FirmwareApproval::policyLine('off', 'required', 'T580')
);
$t->check(
    'tab line: no model says the global setting',
    'Firmware policy: Flash any offered release (global setting)'
        === FirmwareApproval::policyLine('off', '', '')
);
$hostPage = (string)file_get_contents(__DIR__ . '/../packages/web/src/Pages/HostManagement.php');
$t->check(
    'the host Firmware tab builds its line with policyLine()',
    false !== strpos($hostPage, 'FirmwareApproval::policyLine(')
);

$t->finish();
