<?php

/** Both native menu renderers must arm the same selected imaging task. */
require __DIR__ . '/lib/fog-test-harness.php';

$test = new FogChecks();
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$imaging = static function (int $id, string $name, bool $capture, string $at): array {
    return [
        'id' => $id,
        'hostID' => 1,
        'name' => $name,
        'typeID' => $capture ? 2 : 1,
        'stateID' => 1,
        'createdTime' => $at,
        'storagenodeID' => 1,
        'storagegroupID' => 1,
        'capture' => $capture,
        'tasktype' => [
            'id' => $capture ? 2 : 1,
            'imaging' => true,
            'capture' => $capture,
            'initneeded' => true,
            'kernelArgs' => $capture ? 'type=up' : 'type=down',
        ],
        'image' => [
            'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
            'imagetype' => 'mps', 'partitiontype' => 'all',
        ],
    ];
};
$deploy = $imaging(83, 'z-first', false, '2026-01-01 10:00:00');
$capture = $imaging(84, 'a-second', true, '2026-01-01 10:00:01');
$snapin = [
    'id' => 85, 'hostID' => 1, 'name' => 'a-snapin', 'typeID' => 13, 'stateID' => 1,
    'createdTime' => '2026-01-01 10:00:02', 'snapin' => true,
];
$cases = [
    'P01 running snapin' => [[$deploy, array_replace($snapin, ['stateID' => 3])], [], 3],
    'P02 running deploy' => [[array_replace($deploy, ['stateID' => 3]), $snapin], [83], 1],
    'P03 queued deploy' => [[$snapin, $deploy], [83], 1],
    'P04 deploy held by verified-image policy' => [[$snapin, $deploy], [], 1],
    'P05 queued capture' => [[$snapin, $capture], [84], 1],
    'P06 names reversed' => [[$capture, $deploy, $snapin], [83], 1],
    'P07 earlier snapin canceled by deploy' => [[array_replace($snapin, ['stateID' => 5]), $deploy], [83], 5],
    'P08a refused capture leaves a queued snapin' => [[$snapin], [], 1],
    'P08b capture after explicit snapin cancellation' => [[$capture, array_replace($snapin, ['stateID' => 5])], [84], 5],
    'P09a canceled deploy releases snapin' => [[array_replace($deploy, ['stateID' => 5]), $snapin], [], 1],
    'P09b completed deploy releases snapin' => [[array_replace($deploy, ['stateID' => 4]), $snapin], [], 1],
    'P10 standalone deployment' => [[$deploy], [83], 0],
    'P10 standalone capture' => [[$capture], [84], 0],
    'P10 standalone snapin' => [[$snapin], [], 1],
];
foreach ($cases as $label => [$queue, $expected, $jobState]) {
    foreach (['IpxeBootMenu', 'UbootBootMenu'] as $menu) {
        $scenario = [
            'host' => ['id' => 1, 'name' => 'testhost', 'task' => $queue[0]],
            'taskOrder' => $queue,
            'snapinJob' => ['id' => 5, 'stateID' => $jobState],
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'remoteaddr' => '192.0.2.10',
            'groupMasters' => [1 => 1],
            'printArm' => true,
        ];
        $held = 'P04 deploy held by verified-image policy' === $label;
        if ($held) {
            $scenario['verifiedNodes'] = [];
        }
        $classFile = dirname(__DIR__) . '/packages/web/src/Boot/' . $menu . '.php';
        $process = proc_open(
            [PHP_BINARY, $renderer, (string)json_encode($scenario), $classFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        if (!is_resource($process)) {
            throw new \RuntimeException("Could not start the $menu renderer");
        }
        fclose($pipes[0]);
        $response = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $found = preg_match('/^#arm (\[[^\r\n]*\])\r?$/m', $response, $match);
        $arm = $found ? json_decode($match[1], true) : null;
        $ids = is_array($arm) ? array_values(array_unique(array_column($arm, 'task'))) : null;
        $passed = 0 === $exit && $ids === $expected && (!$held || false !== stripos($response, 'not verified'));
        $test->check("$menu: $label" . ($passed ? '' : ' (arms ' . json_encode($ids) . ')'), $passed);
    }
}
$test->finish();
