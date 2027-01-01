<?php

use FOG\Util\HardwareCompliance;
use FOG\Util\HardwareComplianceRules as Rules;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('hardware-compliance');
$tests = new FogChecks();

$rule = static function (string $metric, string $op, array $values): array {
    return compact('metric', 'op', 'values');
};
$profile = static function (array ...$alternatives): array {
    $number = 0;
    return [
        'name' => 'Policy',
        'revision' => 1,
        'origins' => ['Group / Practice'],
        'alternatives' => Rules::validate(array_map(static function (array $rules) use (&$number): array {
            return ['name' => 'Configuration ' . ++$number, 'rules' => $rules];
        }, $alternatives))
    ];
};
$state = static function (array $profiles, array $facts): string {
    return Rules::evaluate($profiles, $facts, Rules::policyIssue($profiles))['state'];
};
$date = '2027-01-01 09:00:00';
$now = HardwareCompliance::niceDate($date)->getTimestamp();
$cutoff = $now - 86400;
$fact = static function (string $field, $value, string $time = '2027-01-01 09:00:00') use ($now, $cutoff): array {
    return HardwareCompliance::fact($field, $value, $time, $now, $cutoff);
};

$tests->check('no profile is not applicable', 'Not applicable' === $state([], []));
$tests->check('FOS usable RAM is a strict, byte-valued observation', [
    'fos_ram' => 16642998272, 'agent_ram' => null
] === HardwareCompliance::memoryMeasurements('MemTotal: 16252928 kB'));
$tests->check('bare native agent MiB remains a separate measurement', [
    'fos_ram' => null, 'agent_ram' => 17179869184
] === HardwareCompliance::memoryMeasurements('16384'));
$tests->check('arbitrary or zero RAM input is not guessed', [
    'fos_ram' => null, 'agent_ram' => null
] === HardwareCompliance::memoryMeasurements('MemTotal: 0 GB'));
$link = $profile([$rule('link', 'min', ['1000'])]);
$tests->check('link minimum is inclusive', 'Compliant' === $state([$link], ['link' => $fact('link', '1000')]));
$tests->check('observed slower link is a mismatch', 'Non-compliant' === $state([$link], ['link' => $fact('link', '100')]));
$tests->check('missing link is unknown', 'Unknown' === $state([$link], []));
$tests->check('old positive link is unknown', 'Unknown' === $state([$link], ['link' => $fact('link', '100', '2026-12-30 09:00:00')]));
$tests->check('threshold date is included', '' === $fact('link', '1000', '2026-12-31 09:00:00')['reason']);
$tests->check('invalid, future and zero measurements are not usable', [
    'invalid_observation', 'invalid_observation', 'invalid_observation'
] === [
    $fact('link', '1000', '2027-13-40 99:00:00')['reason'],
    $fact('link', '1000', '2027-01-01 09:00:01')['reason'],
    $fact('link', '0')['reason']
]);

$mixed = $profile(
    [$rule('product', 'eq', ['Model AB']), $rule('link', 'min', ['1000'])],
    [$rule('product', 'in', ['Model BC', 'Model CD']), $rule('bios', 'eq', ['Firm v2'])]
);
$facts = ['link' => $fact('link', '1000'), 'product' => $fact('product', 'Model BC')];
$tests->check('rules cannot pass by pooling values across alternatives', 'Unknown' === $state([$mixed], $facts));
$facts['bios'] = $fact('bios', 'Firm v2');
$tests->check('a complete passing alternative suffices', 'Compliant' === $state([$mixed], $facts));
$tests->check('a known mismatch defeats an alternative with an unknown sibling', 'Non-compliant' === $state([$mixed], [
    'product' => $fact('product', 'Model DE')
]));
$tests->check('each assigned profile must pass', 'Non-compliant' === $state([$mixed, $link], [
    'product' => $fact('product', 'Model BC'), 'bios' => $fact('bios', 'Firm v2'), 'link' => $fact('link', '100')
]));
$minimum = $profile([$rule('fos_ram', 'min', ['32000'])]);
$maximum = $profile([$rule('fos_ram', 'max', ['16000'])]);
$tests->check('contradictory assignments are configuration issues', 'policy_conflict' === Rules::policyIssue([$minimum, $maximum]));
$tests->check('conflicting policy is Unknown', 'Unknown' === $state([$minimum, $maximum], []));
$conflict = Rules::evaluate([$minimum, $maximum], [], 'policy_conflict');
$tests->check('configuration errors describe both incompatible operands', [[32000], [16000]] === array_column($conflict['rows'], 'values')
    && ['policy_conflict', 'policy_conflict'] === array_column($conflict['rows'], 'reason'));
$tests->check('a feasible alternative avoids a false conflict', '' === Rules::policyIssue([
    $minimum, $profile([$rule('fos_ram', 'max', ['16000'])], [$rule('bios', 'eq', ['Firm v2'])])
]));
$tests->check('pairwise compatible domains can conflict jointly', 'policy_conflict' === Rules::policyIssue([
    $profile([$rule('product', 'in', ['Model AB', 'Model BC'])]),
    $profile([$rule('product', 'in', ['Model BC', 'Model CD'])]),
    $profile([$rule('product', 'in', ['Model AB', 'Model CD'])])
]));
$boot = $profile([$rule('secure_boot', 'eq', ['enforcing'])]);
$tests->check('native setup state differs from enforcing', 'Non-compliant' === $state([$boot], ['secure_boot' => $fact('secure_boot', 'setup')]));
$tests->check('legacy boot cannot prove UEFI enforcement', 'Unknown' === $state([$boot], ['secure_boot' => $fact('secure_boot', 'nonefi')]));
foreach ([
    $rule('link', 'eq', ['1000']),
    $rule('fos_ram', 'max', ['9999999999999999999999']),
    $rule('bios', 'min', ['Version 2']),
    $rule('product', 'eq', ['To Be Filled By O.E.M.']),
    $rule('secure_boot', 'eq', ['unknown'])
] as $invalid) {
    try {
        $profile([$invalid]);
        $rejected = false;
    } catch (\InvalidArgumentException $exception) {
        $rejected = true;
    }
    $tests->check('rejects invalid operand or operator for ' . $invalid['metric'], $rejected);
}
$tests->finish();
