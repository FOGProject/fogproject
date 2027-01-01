<?php
/**
 * The kernel line carries captureautorepair=0 on a capture when
 * FOG_CAPTURE_AUTO_REPAIR is 0, and only then (fos#283).
 *
 * FOS repairs a damaged partition table with fixparts when the argument is
 * absent, so the setting on (1) sends nothing and an upgrade changes no
 * boot. A deploy or a non-imaging task never carries it. The named schema
 * step that seeds the setting is pinned as well.
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php). Requires no database.
 *
 * Usage: php tests/capture-auto-repair-kernel-arg.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

FogTestHarness::boot('capture-auto-repair-kernel-arg');

$t = new \FogChecks();

// name => [task type, setting value, expected argument value or null]
/** @var array<string, array{array, string, string|null}> $cases */
$cases = [
    'capture, off' => [PARITY_CAPTURE, '0', '0'],
    'capture, on' => [PARITY_CAPTURE, '1', null],
    'capture, empty' => [PARITY_CAPTURE, '', null],
    'deploy, off' => [PARITY_DEPLOY, '0', null],
    'multicast deploy, off' => [PARITY_MULTICAST, '0', null],
    'a non-imaging task, off' => [PARITY_NON_IMAGING, '0', null],
];

/**
 * A task scenario with the setting at one value.
 *
 * @param array  $taskType the task type
 * @param string $value    FOG_CAPTURE_AUTO_REPAIR
 *
 * @return array
 */
function taskWith(array $taskType, $value)
{
    $task = isset($taskType['multicast']) ? ['imageID' => 1] : [];
    $extra = isset($taskType['multicast'])
        ? ['mcastAssoc' => [['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1, 'port' => 53000, 'maxwait' => 7]]]
        : [];

    return parityScenario(
        $taskType,
        [],
        $task,
        ['settings' => ['FOG_CAPTURE_AUTO_REPAIR' => $value]] + $extra
    );
}

foreach ($cases as $name => list($type, $value, $want)) {
    list($kernel, $fields) = renderParity(taskWith($type, $value));
    $vars = kernelVars($kernel);
    $t->check("$name: the kernel line rendered", '' !== $kernel);
    $t->check(
        "$name: captureautorepair is " . (null === $want ? 'not sent' : "sent as $want"),
        ($vars['captureautorepair'] ?? null) === $want
    );
    $t->check(
        "$name: the hostinfo reply agrees with the kernel line",
        is_array($fields) && (($fields['captureautorepair'] ?? null) === $want)
    );
}

// The schema step seeds the setting on, in the General Settings category.
$text = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/commons/schema-named.php'
);
$t->check(
    'the named step gh283-capture-auto-repair-setting exists',
    false !== strpos($text, "'id' => 'gh283-capture-auto-repair-setting'")
);
$t->check(
    'the step inserts FOG_CAPTURE_AUTO_REPAIR as 1 with INSERT IGNORE',
    1 === preg_match(
        "/INSERT IGNORE INTO `globalSettings`.*?'FOG_CAPTURE_AUTO_REPAIR'.*?'1', 'General Settings'/s",
        $text
    )
);

$t->finish();
