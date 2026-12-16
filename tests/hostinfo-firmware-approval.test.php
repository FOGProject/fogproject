<?php
/**
 * service/hostinfo.php sends fwapproval and fwdecisions, and only for a
 * Firmware Update task (#2457, phase 3).
 *
 * FOS reads the two values from /tmp/hinfo.continue and picks only approved
 * firmware releases from them. So the server alone decides them: no
 * HOST_INFO_EXPOSE listener and no kernel argument may set them. This runs
 * hostinfo.php's own merge block through tests/lib/hostinfo-parity.php, with
 * the real FirmwareApproval::hostinfoFields() and a database stand-in that
 * answers the firmwareDecision read. It checks that:
 *
 *  - a Firmware Update task (type 30) gets the mode, and the base64 of the
 *    compact JSON list, one object per decision row;
 *  - no decision row gives the base64 of `[]`;
 *  - any other task type gets both fields, empty;
 *  - a stored value other than `off` reads as `required`, an empty one too;
 *  - a listener on HOST_INFO_EXPOSE and a kernel argument cannot set them,
 *    on a Firmware Update task or on any other;
 *  - the list FOS decodes is byte-equal to tests/fixtures/fwdecisions-sample.json.
 *
 * SHARED FIXTURE NOTE. fogproject keeps tests/fixtures/fwdecisions-sample.json.
 * The fos repository keeps tests/checks/fixtures/firmware-update/
 * fwdecisions-sample.json. The two copies must match byte for byte: JSON has
 * no comment, so the note is here and in the README.md of that fos directory.
 * The two repositories share no file, so this test pins the server's half of
 * the format and the fos test pins FOS's half.
 *
 * Needs no database.
 *
 * Usage: php tests/hostinfo-firmware-approval.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new FogChecks();

const FWA_UPDATE = [
    'id' => 30, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => 'mode=fwupdate',
];

$fixturePath = __DIR__ . '/fixtures/fwdecisions-sample.json';
$fixture = (string)file_get_contents($fixturePath);
$list = json_decode($fixture, true);
$t->check(
    'the fixture is a compact JSON list of guid, version and state',
    is_array($list) && 3 === count($list)
        && $fixture === json_encode($list, JSON_UNESCAPED_SLASHES)
);
// The rows the database holds for that list.
$rows = [];
foreach ((array)$list as $item) {
    $rows[] = [
        'fdGuid' => strtoupper($item['guid']),
        'fdVersion' => $item['version'],
        'fdState' => $item['state'],
    ];
}

$run = function (array $type, array $extra = [], array $host = []) use ($rows) {
    return hostinfoFields(
        parityScenario($type, $host, [], $extra + ['firmwareRows' => $rows])
    );
};

$fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'off']]);
$t->check(
    'a Firmware Update task with the setting off gets fwapproval off',
    'off' === ($fields['fwapproval'] ?? null)
);
$t->check(
    'fwdecisions is the base64 of the fixture, byte for byte, with the GUIDs lowercase',
    base64_encode($fixture) === ($fields['fwdecisions'] ?? null)
);
$t->check(
    'fwdecisions is one shell-safe token',
    1 === preg_match('/\A[A-Za-z0-9+\/=]+\z/', (string)($fields['fwdecisions'] ?? ''))
);
$fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'required']]);
$t->check(
    'the setting required gives fwapproval required',
    'required' === ($fields['fwapproval'] ?? null)
);
foreach (['' => 'an empty value', 'garbage' => 'a value that is not a mode', 'Required ' => 'required with a space'] as $value => $what) {
    $fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => $value]]);
    $t->check(
        "$what reads as required",
        'required' === ($fields['fwapproval'] ?? null)
    );
}
$fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => ' OFF ']]);
$t->check(
    'off is read after trim and lower case',
    'off' === ($fields['fwapproval'] ?? null)
);
$fields = hostinfoFields(
    parityScenario(
        FWA_UPDATE,
        [],
        [],
        ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'off'], 'firmwareRows' => []]
    )
);
$t->check(
    'no decision row gives the base64 of []',
    base64_encode('[]') === ($fields['fwdecisions'] ?? null)
);

// The firmware policy of the hardware model of the host (#2651, ADR 0057). It
// only tightens: the stricter of the setting and the policy is sent.
foreach ([
    ['off', 'required', 'required'],
    ['off', 'none', 'required'],
    ['off', 'off', 'off'],
    ['off', '', 'off'],
    ['required', 'off', 'required'],
    ['required', 'none', 'required'],
    ['required', 'bogus', 'required'],
    ['off', 'bogus', 'required'],
] as list($global, $policy, $expect)) {
    $fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => $global], 'firmwarePolicy' => $policy]);
    $t->check(
        "setting $global, model policy '$policy': fwapproval is $expect",
        $expect === ($fields['fwapproval'] ?? null)
    );
}
foreach (['off', 'required'] as $global) {
    $fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => $global], 'firmwarePolicy' => 'none']);
    $t->check(
        "policy none, setting $global: no decision is sent, so nothing is approved",
        base64_encode('[]') === ($fields['fwdecisions'] ?? null)
    );
}
$fields = $run(FWA_UPDATE, ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'off'], 'firmwarePolicyThrows' => true]);
$t->check(
    'a failed policy read sends required',
    'required' === ($fields['fwapproval'] ?? null)
);
$fields = $run(PARITY_DEPLOY, ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'off'], 'firmwarePolicy' => 'none']);
$t->check(
    'a deploy without the firmware first flag sends nothing, whatever the policy',
    '' === ($fields['fwapproval'] ?? null) && '' === ($fields['fwdecisions'] ?? null)
);

// Any other task type: both fields present, empty.
$planted = ['settings' => ['FOG_FIRMWARE_APPROVAL' => 'required']];
foreach ([
    'a deploy' => PARITY_DEPLOY,
    'a capture' => PARITY_CAPTURE,
    'a Hardware Inventory task' => PARITY_NON_IMAGING,
    'a Firmware Inventory task' => ['id' => 29] + PARITY_NON_IMAGING,
    'a Secure Boot dbx Update task' => ['id' => 32] + PARITY_NON_IMAGING,
] as $what => $type) {
    $fields = $run($type, $planted);
    $t->check(
        "$what sends fwapproval and fwdecisions, both empty",
        array_key_exists('fwapproval', $fields) && '' === $fields['fwapproval']
            && array_key_exists('fwdecisions', $fields) && '' === $fields['fwdecisions']
    );
}

// A listener and a kernel argument cannot set them.
$listener = ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => [
    'fwapproval' => 'off',
    'fwdecisions' => 'bGlzdGVuZXI=',
]]]];
$fields = $run(FWA_UPDATE, $listener + $planted);
$t->check(
    'a HOST_INFO_EXPOSE listener cannot change either field on a Firmware Update task',
    'required' === ($fields['fwapproval'] ?? null)
        && base64_encode($fixture) === ($fields['fwdecisions'] ?? null)
);
$fields = $run(PARITY_DEPLOY, $listener + $planted);
$t->check(
    'a HOST_INFO_EXPOSE listener cannot set either field on another task',
    '' === ($fields['fwapproval'] ?? null) && '' === ($fields['fwdecisions'] ?? null)
);
$fields = $run(FWA_UPDATE, $planted, ['kernelArgs' => 'fwapproval=off fwdecisions=bGlzdGVuZXI=']);
$t->check(
    'a fwapproval= and fwdecisions= in the host kernelArgs change neither field',
    'required' === ($fields['fwapproval'] ?? null)
        && base64_encode($fixture) === ($fields['fwdecisions'] ?? null)
);
$fields = $run(PARITY_DEPLOY, $planted, ['kernelArgs' => 'fwapproval=off fwdecisions=bGlzdGVuZXI=']);
$t->check(
    'a kernel argument cannot set them on another task either',
    '' === ($fields['fwapproval'] ?? null) && '' === ($fields['fwdecisions'] ?? null)
);

// Where the block sits in hostinfo.php: after the content values, before
// the printf loop.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
$content = (int)strpos($source, 'ContentToken::forTask(');
$block = (int)strpos($source, 'FirmwareApproval::hostinfoFields(');
$loop = (int)strpos($source, 'foreach ((array)$repFields as $key => $val) {');
$t->check(
    'hostinfo.php builds the two fields after the ContentToken block and before the printf loop',
    $content > 0 && $block > $content && $loop > $block
);

$t->finish();
