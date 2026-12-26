<?php
/**
 * The hostless "Deploy Image" kernel line carries diskselect=multi when
 * FOG_DISKSELECT_CONSOLE is on, and only then (#2640).
 *
 * IpxeBootMenu::falseTasking() builds the line for a host that has no task
 * row. FOS asks for the target disk when several qualify. The line never
 * carries it for a multicast join, an mpa image, an unattended Boot PIN, or
 * when FOG_NONREG_DEVICE names the disk (fdrive= is the explicit choice).
 *
 * WinPE has no kernel line, so a WIM image puts the same answer in its task
 * (#3576): diskselect 2 or 0.
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php), as tests/disk-health-kernel-arg.test.php
 * does. Requires no database.
 *
 * Usage: php tests/console-diskselect-falsetasking.test.php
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

FogTestHarness::boot('console-diskselect-falsetasking');

$t = new \FogChecks();

$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'falseTasking' => [
        'id' => 1,
        'osID' => 50,
        'path' => 'testimage',
        'format' => 5,
        'imagetype' => 'mps',
        'partitiontype' => 'all',
    ],
];
$session = ['falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5]];

// name => [scenario extras, settings, want diskselect=multi, want fdrive=]
$cases = [
    'setting on' => [[], ['FOG_DISKSELECT_CONSOLE' => '1'], true, false],
    'setting off' => [[], ['FOG_DISKSELECT_CONSOLE' => '0'], false, false],
    'setting on, FOG_NONREG_DEVICE set' => [
        [],
        ['FOG_DISKSELECT_CONSOLE' => '1', 'FOG_NONREG_DEVICE' => '/dev/sdb'],
        false,
        true,
    ],
    'setting on, unattended Boot PIN' => [
        ['falseTaskingNoAsk' => true],
        ['FOG_DISKSELECT_CONSOLE' => '1'],
        false,
        false,
    ],
    'setting on, multicast join' => [
        $session,
        ['FOG_DISKSELECT_CONSOLE' => '1'],
        false,
        false,
    ],
];

foreach ($cases as $name => list($extra, $settings, $wantSel, $wantFdrive)) {
    list(, , $out) = renderParity(
        ['settings' => $settings] + $extra + $false
    );
    $kernel = preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
    $vars = kernelVars($kernel);
    $t->check("$name: the kernel line rendered", '' !== $kernel);
    $t->check(
        "$name: diskselect=multi is " . ($wantSel ? 'sent' : 'not sent'),
        $wantSel
            ? 'multi' === ($vars['diskselect'] ?? null)
            : !array_key_exists('diskselect', $vars)
    );
    $t->check(
        "$name: fdrive= is " . ($wantFdrive ? 'sent' : 'not sent'),
        $wantFdrive
            ? '/dev/sdb' === ($vars['fdrive'] ?? null)
            : !array_key_exists('fdrive', $vars)
    );
}

// A multiple-disk (mpa) image never asks.
$mpa = $false;
$mpa['falseTasking']['imagetype'] = 'mpa';
list(, , $out) = renderParity(
    ['settings' => ['FOG_DISKSELECT_CONSOLE' => '1']] + $mpa
);
$kernel = preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
$vars = kernelVars($kernel);
$t->check('setting on, mpa image: the kernel line rendered', '' !== $kernel);
$t->check(
    'setting on, mpa image: imgType=mpa is on the line',
    'mpa' === ($vars['imgType'] ?? null)
);
$t->check(
    'setting on, mpa image: diskselect is not sent',
    !array_key_exists('diskselect', $vars)
);

// A WIM image: the same cases, read from the task.
$wim = [
    'request' => ['arch' => 'x86_64', 'platform' => 'efi', 'macboot' => 'aa:bb:cc:dd:ee:ff'],
    'httpproto' => 'https',
    'storageNodeIp' => '192.0.2.7',
    'storageNodeFields' => ['tlsPin' => str_repeat('A', 43) . '=', 'serveHttps' => 1, 'ftppath' => '/images', 'webroot' => 'fog'],
    'verifiedNodes' => [1],
    'winpeMedia' => [5 => ['pe-wim', true, true]],
    'printBootTokenTask' => true,
] + $false;
$wim['falseTasking'] = ['engine' => 'wim', 'imagetype' => 'n', 'isEnabled' => 1] + $false['falseTasking'];
$mpaWim = $wim;
$mpaWim['falseTasking']['imagetype'] = 'mpa';
$cases = [
    'setting on' => [$wim, ['FOG_DISKSELECT_CONSOLE' => '1'], 2],
    'setting off' => [$wim, ['FOG_DISKSELECT_CONSOLE' => '0'], 0],
    'setting on, FOG_NONREG_DEVICE set' => [$wim, ['FOG_DISKSELECT_CONSOLE' => '1', 'FOG_NONREG_DEVICE' => '/dev/sdb'], 0],
    'setting on, unattended Boot PIN' => [['falseTaskingNoAsk' => true] + $wim, ['FOG_DISKSELECT_CONSOLE' => '1'], 0],
    'setting on, mpa image' => [$mpaWim, ['FOG_DISKSELECT_CONSOLE' => '1'], 0],
];
foreach ($cases as $name => list($scenario, $settings, $want)) {
    list(, , $out) = renderParity(['settings' => $settings + ['FOG_WEB_HOST' => '192.0.2.7']] + $scenario);
    $task = preg_match('/^#boottoken-task (.*)$/m', $out, $m) ? json_decode($m[1], true) : [];
    $t->check(
        "WIM image, $name: diskselect of the task is $want, and WinPE boots " . json_encode($task),
        1 === count($task) && $want === $task[0]['wim']['diskselect'] && false !== strpos($out, '/ipxe/wimboot')
    );
}

$t->finish();
