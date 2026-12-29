<?php
/**
 * IpxeBootMenu::_initrdLine() keeps a plugin's own init line (#2892 phase 2).
 *
 * THE RISK. When a site node serves the boot files, the menu replaces the
 * plain `imgfetch <init>` line with a node fetch plus a fallback to this
 * server. A plugin on IPXE_EDIT may have rewritten the init line to its own
 * source. If the node fetch still replaced it, the plugin's choice would be
 * lost and the client would load the init from the node instead.
 *
 * WHAT THIS PINS, on an instance built without its constructor:
 *   - no node picked: the init line is emitted as is.
 *   - a node picked and the line as built: the node fetch is emitted.
 *   - a node picked and a plugin rewrote the line: the plugin's line is
 *     emitted alone, with no node fetch.
 */
require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Boot\IpxeBootMenu;

FogTestHarness::boot('ipxe-initrd-line');

$fail = 0;
$check = function ($label, $want, $got) use (&$fail) {
    if ($want === $got) {
        echo "ok   $label\n";
        return;
    }
    $fail++;
    echo "FAIL $label [want " . var_export($want, true) . ', got ' . var_export($got, true) . "]\n";
};

$class = new \ReflectionClass(IpxeBootMenu::class);
$line = function (array $props) use ($class) {
    $menu = $class->newInstanceWithoutConstructor();
    foreach ($props as $name => $value) {
        $p = $class->getProperty($name);
        $p->setAccessible(true);
        $p->setValue($menu, $value);
    }
    $m = $class->getMethod('_initrdLine');
    $m->setAccessible(true);
    return $m->invoke($menu);
};

$plain = 'imgfetch init.xz';
$fetch = 'imgfetch --timeout 10000 http://172.30.0.2/fog/service/ipxe/init.xz || imgfetch init.xz';

$check(
    'no node picked: the line as built',
    $plain,
    $line(['_initrd' => $plain, '_initrdDefault' => $plain, '_initrdFetch' => ''])
);
$check(
    'node picked, line as built: the node fetch',
    $fetch,
    $line(['_initrd' => $plain, '_initrdDefault' => $plain, '_initrdFetch' => $fetch])
);
$check(
    'node picked, plugin rewrote the line: the plugin line alone',
    'imgfetch http://x/init.xz',
    $line(['_initrd' => 'imgfetch http://x/init.xz', '_initrdDefault' => $plain, '_initrdFetch' => $fetch])
);

if ($fail > 0) {
    echo "FAIL $fail check(s)\n";
    FogTestHarness::verdict(1);
}
echo "ok all checks passed\n";
FogTestHarness::verdict(0);
