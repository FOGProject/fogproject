<?php
/**
 * Both boot menus keep fogcontenturl, fogcontentpin, fogcontenttoken and
 * fogcontentmanifest off the kernel line (ADR 0046).
 *
 * The four names reach FOS only in the service/hostinfo.php reply, because
 * the kernel line travels over the PXE wire. Each menu builds the line from
 * three sources that an administrator can type into: FOG_KERNEL_ARGS, the
 * host's kernel arguments, and the task type's arguments. IpxeBootMenu and
 * UbootBootMenu each add the first two to the base line, and
 * BootMenuBase::flattenKernelArgs() adds all three to the tasking. So each
 * source is rendered alone, through each menu, in the plain and the quoted
 * form, and the line must hold no content name while a neighboring argument
 * stays. Removing the strip at any one of those places turns one of these
 * red.
 *
 * Renders with tests/lib/bootmenu-render.php. Needs no database.
 *
 * Usage: php tests/bootmenu-strips-content-args.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new \FogChecks();
$root = dirname(__DIR__);

$menus = [
    'ipxe' => [$root . '/packages/web/src/Boot/IpxeBootMenu.php', '/^kernel .*$/m'],
    'uboot' => [$root . '/packages/web/src/Boot/UbootBootMenu.php', '/^\s*append .*$/m'],
];
$forms = [
    'plain' => 'fogcontenturl=https://x fogcontentpin=p fogcontenttoken=t fogcontentmanifest=m',
    'quoted' => '"fogcontenturl=https://x" "fogcontentpin=p q" "fogcontenttoken=t" "fogcontentmanifest=m n"',
    // Linux ends a token only at unquoted whitespace, so a name joined to a
    // closing quote is the same token, and a stray quote swallows what
    // follows it up to the next quote.
    'joined' => '"fogcontenturl=a"fogcontenturl=evil fogcontentpin="a"fogcontentpin=b'
        . ' fogcontenttoken=a"b c"',
    // FOS's shell loop splits on whitespace and eval drops quotes from a
    // name, so these become the variables too.
    'shell' => '"fogcontenturl"=x fogcontent\'\'pin=y foo="a fogcontenttoken=z"',
    // eval also honors +=, an empty expansion inside the name, and ; or &&.
    'eval' => 'fogcontenturl+=x fogcontent${x}pin=y a;fogcontenttoken=z b&&fogcontenturl=w',
];
$sources = [
    'FOG_KERNEL_ARGS' => function ($args) {
        return parityScenario(PARITY_DEPLOY, [], [], ['settings' => ['FOG_KERNEL_ARGS' => "$args keepme=1"]]);
    },
    'the host arguments' => function ($args) {
        return parityScenario(PARITY_DEPLOY, ['kernelArgs' => "$args keepme=1"]);
    },
    'the task type arguments' => function ($args) {
        return parityScenario(['kernelArgs' => "type=down $args keepme=1"] + PARITY_DEPLOY);
    },
];

foreach ($menus as $menu => list($classFile, $linePattern)) {
    foreach ($sources as $source => $build) {
        foreach ($forms as $form => $args) {
            $scenario = $build($args);
            $scenario['printHostinfoFields'] = false;
            $out = (string)shell_exec(
                sprintf(
                    '%s %s %s %s 2>&1',
                    escapeshellarg(PHP_BINARY),
                    escapeshellarg(__DIR__ . '/lib/bootmenu-render.php'),
                    escapeshellarg((string)json_encode($scenario)),
                    escapeshellarg($classFile)
                )
            );
            $line = preg_match($linePattern, $out, $m) ? $m[0] : '';
            $t->check("$menu: the kernel line rendered ($source, $form)", '' !== $line);
            $t->check(
                "$menu: no content name from $source on the kernel line ($form)",
                '' !== $line && false === stripos($line, 'fogcontent')
            );
            $t->check(
                "$menu: the neighboring argument from $source stays ($form)",
                false !== strpos($line, 'keepme=1')
            );
        }
    }
}

// The strip matches ContentToken::PREFIX, so every name hostinfo.php sends
// must start with it, or a new name would reach the kernel line. Read from
// the source, since ContentToken needs the FOG runtime to load.
$tokenSrc = (string)file_get_contents($root . '/packages/web/src/Net/ContentToken.php');
preg_match("/const PREFIX = '([^']+)';/", $tokenSrc, $prefix);
preg_match('/const NAMES = \[([^\]]*)\];/', $tokenSrc, $names);
preg_match_all("/'([^']+)'/", $names[1] ?? '', $each);
$t->check('ContentToken declares PREFIX and NAMES', !empty($prefix[1]) && !empty($each[1]));
foreach ($each[1] as $name) {
    $t->check("$name starts with ContentToken::PREFIX", 0 === strpos($name, $prefix[1] ?? "\0"));
}

$t->finish();
