<?php
/**
 * One graphics card with a comma in the vendor name is one card (#3539).
 *
 * The Inventory tab of a host cut "Red Hat, Inc." in two, so it showed a
 * second card with no product. The strings are the ones FOS and the FOG
 * Agent store: names joined with a comma and no space.
 *
 * Usage: php tests/inventory-gpu-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('inventory-gpu-names');

$t = new FogChecks();

$cases = [
    'one card, a comma in the vendor' => [
        'Red Hat, Inc.', 'Virtio 1.0 GPU',
        [['Red Hat, Inc.', 'Virtio 1.0 GPU']]
    ],
    'two cards, a comma in the second vendor' => [
        'Oracle Corporation,Red Hat, Inc.',
        'VirtualBox Graphics Adapter (WDDM),Red Hat QXL controller',
        [
            ['Oracle Corporation', 'VirtualBox Graphics Adapter (WDDM)'],
            ['Red Hat, Inc.', 'Red Hat QXL controller']
        ]
    ],
    'two cards, a comma in the first vendor' => [
        'Advanced Micro Devices, Inc. [AMD/ATI],NVIDIA Corporation', 'Cezanne,TU117M',
        [
            ['Advanced Micro Devices, Inc. [AMD/ATI]', 'Cezanne'],
            ['NVIDIA Corporation', 'TU117M']
        ]
    ],
    'more vendors than products' => ['A,B', 'x', [['A', 'x'], ['B', '']]],
    'more products than vendors' => ['A', 'x,y', [['A', 'x'], ['', 'y']]],
    'no value stored' => [null, '', [['', '']]],
];
foreach ($cases as $label => list($vendors, $products, $want)) {
    $t->check($label, $want === \FOG\Items\Inventory::getGpus($vendors, $products));
}

// The page reads the cards from there, and does not split the names itself.
$page = (string)file_get_contents(__DIR__ . '/../packages/web/src/Pages/HostManagement.php');
$t->check(
    'the Inventory tab uses getGpus()',
    false !== strpos($page, 'Inventory::getGpus(')
    && 0 === preg_match('/explode\(\s*\',\',\s*\$gpu/', $page)
);

$t->finish();
