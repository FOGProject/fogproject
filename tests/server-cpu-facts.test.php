<?php
/**
 * The CPU facts of a server are read by key, not by line number (#4386).
 *
 * FOGCore::getHWInfo() read lines 2, 5, 8 and 9 of /proc/cpuinfo. Those are
 * the vendor, model, speed and cache on x86 only: an arm64 server showed its
 * feature list as the CPU model.
 *
 * Usage: php tests/server-cpu-facts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('server-cpu-facts');

$t = new FogChecks();

$x86 = <<<'TXT'
processor	: 0
vendor_id	: GenuineIntel
cpu family	: 6
model		: 85
model name	: Intel(R) Xeon(R) Gold 6130 CPU @ 2.10GHz
stepping	: 4
microcode	: 0x2006e05
cpu MHz		: 2095.078
cache size	: 22528 KB
physical id	: 0
flags		: fpu vme de pse

processor	: 1
vendor_id	: SecondVendor
model name	: Second model
cpu MHz		: 1.000
cache size	: 1 KB

TXT;
$x86Facts = [
    'cputype' => 'GenuineIntel',
    'cpumodel' => 'Intel(R) Xeon(R) Gold 6130 CPU @ 2.10GHz',
    'cpuspeed' => '2095.078',
    'cpucache' => '22528 KB'
];

$arm = <<<'TXT'
processor	: 0
BogoMIPS	: 243.75
Features	: fp asimd evtstrm aes pmull sha1 sha2 crc32 atomics
CPU implementer	: 0x41
CPU architecture: 8
CPU variant	: 0x3
CPU part	: 0xd0c
CPU revision	: 1

TXT;
$armLscpu = <<<'TXT'
Architecture:                         aarch64
  CPU op-mode(s):                     32-bit, 64-bit
CPU(s):                               4
Vendor ID:                            ARM
  BIOS Vendor ID:                     QEMU
  BIOS Model name:                    virt-8.2  CPU @ 2.0GHz
  Model name:                         Neoverse-N1
    Model:                            1

TXT;

$same = static function ($label, array $want, array $got) use ($t) {
    $t->check($label . ' (got ' . json_encode($got) . ')', $want === $got);
};
$same('x86 with no lscpu', $x86Facts, FOGCore::cpuFacts($x86, ''));
$same('x86 does not take the values of lscpu', $x86Facts, FOGCore::cpuFacts($x86, $armLscpu));
$same(
    'arm64 takes the vendor and the model of lscpu',
    ['cputype' => 'ARM', 'cpumodel' => 'Neoverse-N1', 'cpuspeed' => '', 'cpucache' => ''],
    FOGCore::cpuFacts($arm, $armLscpu)
);
$none = ['cputype' => '', 'cpumodel' => '', 'cpuspeed' => '', 'cpucache' => ''];
$same('arm64 with no lscpu', $none, FOGCore::cpuFacts($arm, ''));
$same('nothing to read', $none, FOGCore::cpuFacts('', ''));

// The caller: getHWInfo() prints its answer and ends, so it runs in a child.
if (is_readable('/proc/cpuinfo')) {
    $child = 'require ' . var_export(__DIR__ . '/lib/fog-test-harness.php', true) . ';'
        . "FogTestHarness::boot('server-cpu-facts-child');"
        . "foreach (['FOG_VERSION', 'FOG_CHANNEL', 'FOG_COMMIT', 'FOG_COMMIT_TIME'] as \$name) {"
        . "defined(\$name) || define(\$name, '');}"
        . 'FogTestHarness::markVerdict();'
        . 'FOG\Base\FOGCore::getHWInfo();';
    $answer = json_decode(
        (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>/dev/null'),
        true
    );
    $general = array_intersect_key((array)($answer['general'] ?? []), $none);
    $same(
        'getHWInfo() sends the facts of this server',
        FOGCore::cpuFacts(
            // The speed changes from one read to the next.
            (string)preg_replace('/^cpu MHz.*$/m', '', (string)file_get_contents('/proc/cpuinfo')),
            (string)shell_exec('LC_ALL=C lscpu 2>/dev/null')
        ),
        array_merge($general, ['cpuspeed' => ''])
    );
}

$t->finish();
