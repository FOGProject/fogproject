<?php
/**
 * service/hostinfo.php always sends fogreporttoken, and only its own mint
 * decides the value (#2549).
 *
 * The six report endpoints write only for a post that carries the report
 * token of the host's task. hostinfo.php mints it with
 * ReportToken::forTask(), after the HOST_INFO_EXPOSE hook, the kernel line's
 * variables and the content values. So no listener and no kernel argument
 * can choose the token FOS keeps. This runs hostinfo.php's own merge block
 * through tests/lib/hostinfo-parity.php and checks that:
 *
 *  - without report=1 the field is sent, empty;
 *  - with report=1 it is 64 lowercase hex, new on each call;
 *  - a HOST_INFO_EXPOSE listener that sets it is overwritten;
 *  - a fogreporttoken= in the host's kernelArgs is overwritten.
 *
 * The mint and the stored hash are in report-token.test.php. Needs no
 * database.
 *
 * Usage: php tests/hostinfo-report-token.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new FogChecks();

$hex = '/\A[0-9a-f]{64}\z/';
$planted = str_repeat('e', 64);

$fields = hostinfoFields(parityScenario(PARITY_DEPLOY));
$t->check(
    'without report=1 the field is sent empty',
    array_key_exists('fogreporttoken', $fields) && '' === $fields['fogreporttoken']
);

$asked = function (array $host = [], array $extra = []) {
    $scenario = parityScenario(PARITY_DEPLOY, $host, [], $extra);
    $scenario['request']['report'] = '1';
    return hostinfoFields($scenario);
};
$one = $asked();
$two = $asked();
$t->check(
    'with report=1 the field is 64 lowercase hex',
    1 === preg_match($hex, (string)($one['fogreporttoken'] ?? ''))
);
$t->check(
    'each call mints a new token',
    ($one['fogreporttoken'] ?? 'a') !== ($two['fogreporttoken'] ?? 'a')
);
$t->check(
    'FOS gets the ID of its task with the token, and none without it (#4443)',
    (int)($one['fogtaskid'] ?? 0) > 0 && !array_key_exists('fogtaskid', hostinfoFields(parityScenario(PARITY_DEPLOY)))
);

$fields = $asked(
    [],
    ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => ['fogreporttoken' => $planted]]]]
);
$t->check(
    'a HOST_INFO_EXPOSE listener cannot choose the token',
    1 === preg_match($hex, (string)($fields['fogreporttoken'] ?? ''))
    && $planted !== $fields['fogreporttoken']
);
$fields = hostinfoFields(
    parityScenario(
        PARITY_DEPLOY,
        [],
        [],
        ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => ['fogreporttoken' => $planted]]]]
    )
);
$t->check(
    'a listener cannot send a token when FOS did not ask',
    array_key_exists('fogreporttoken', $fields) && '' === $fields['fogreporttoken']
);
$fields = $asked(['kernelArgs' => 'fogreporttoken=' . $planted]);
$t->check(
    'a fogreporttoken= in the host kernelArgs cannot choose the token',
    1 === preg_match($hex, (string)($fields['fogreporttoken'] ?? ''))
    && $planted !== $fields['fogreporttoken']
);
$fields = hostinfoFields(parityScenario(PARITY_DEPLOY, ['kernelArgs' => 'fogreporttoken=' . $planted]));
$t->check(
    'and without report=1 a kernelArgs value is overwritten with empty',
    array_key_exists('fogreporttoken', $fields) && '' === $fields['fogreporttoken']
);

$t->finish();
