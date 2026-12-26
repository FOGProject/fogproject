<?php
/**
 * sudo's host name warning does not hide what a root helper said (#3972).
 *
 * THE BUG. On a server that cannot resolve its own name, sudo first prints
 * "sudo: unable to resolve host <name>: ...". The web tier runs the helpers
 * with 2>&1, so the warning came before the JSON of `fog-pki-admin status`.
 * That is not valid JSON, and the Certificates page showed no status.
 *
 * WHAT THIS RUNS. The real FOGConfigurationPage::_pkiRun() and _pkiStatus(),
 * and the real FOGPage::secureBootSign(), with FOG_BASE_DIR on a scratch tree
 * and a fake `sudo` first in PATH. The fake prints the case's text and exits
 * with the case's status. _pkiStatus() keeps its answer for the request, so
 * each of its cases runs in a child process.
 *
 * DB-free. Usage: php tests/pki-status-sudo-warning.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

$isChild = '1' === getenv('PKI_CHILD');
$base = $isChild
    ? (string)getenv('PKI_BASE')
    : sys_get_temp_dir() . '/fog-pki-sudo-' . getmypid() . '-' . bin2hex(random_bytes(3));
define('FOG_BASE_DIR', $base);

require __DIR__ . '/lib/fog-test-harness.php';

/**
 * A static method of a class, callable from here.
 *
 * @param string $class  the class
 * @param string $method the method
 *
 * @return \ReflectionMethod
 */
function pkiMethod(string $class, string $method): \ReflectionMethod
{
    $found = new \ReflectionMethod($class, $method);
    if (PHP_VERSION_ID < 80100) {
        $found->setAccessible(true);
    }
    return $found;
}

FogTestHarness::boot('pki-status-sudo-warning');

if ($isChild) {
    echo 'MARKER ' . json_encode(
        pkiMethod('FOG\\Pages\\FOGConfigurationPage', '_pkiStatus')->invoke(null)
    ) . "\n";
    exit(0);
}

$t = new FogChecks();

$scripts = [
    'bin/fog-pki-admin' => "#!/bin/sh\nexit 0\n",
    'bin/fog-sign-kernel' => "#!/bin/sh\nexit 0\n",
    'path/sudo' => "#!/bin/sh\ncat \"\$PKI_BASE/said\"\nexit \"\$(cat \"\$PKI_BASE/status\")\"\n",
];
foreach (['bin', 'path', 'secureboot-staging'] as $dir) {
    mkdir("$base/$dir", 0700, true);
}
foreach ($scripts as $name => $text) {
    file_put_contents("$base/$name", $text);
    chmod("$base/$name", 0700);
}
register_shutdown_function(static function () use ($base) {
    // The boot makes its own folders in FOG_BASE_DIR, so the whole tree goes.
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $path => $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
    }
    rmdir($base);
});
putenv("PKI_BASE=$base");
putenv("PATH=$base/path:" . getenv('PATH'));

$says = static function (string $text, int $status) use ($base): void {
    file_put_contents("$base/said", $text);
    file_put_contents("$base/status", (string)$status);
};
$run = static function (string $text, int $status) use ($says): array {
    $says($text, $status);
    return pkiMethod('FOG\\Pages\\FOGConfigurationPage', '_pkiRun')->invoke(null, ['status']);
};
$status = static function (string $text, int $exit) use ($says) {
    $says($text, $exit);
    $out = (string)shell_exec(
        'PKI_CHILD=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1'
    );
    return preg_match('/^MARKER (.*)$/m', $out, $m) ? json_decode($m[1], true) : "NO MARKER: $out";
};

$warning = 'sudo: unable to resolve host fog: Name or service not known';
$other = 'sudo: unable to resolve host fog: Temporary failure in name resolution';
$report = ['certificates' => [['slot' => 'web', 'subject' => 'CN=fog']], 'preferences' => []];
$json = json_encode($report, JSON_PRETTY_PRINT);

// 1. The status.
foreach (
    [
        'no warning' => "$json\n",
        'one warning before the JSON' => "$warning\n$json\n",
        'two warnings before the JSON' => "$warning\n$other\n$json\n",
    ] as $what => $text
) {
    $got = $status($text, 0);
    $t->check("_pkiStatus(), $what: the decoded status, got " . json_encode($got), $report === $got);
}
foreach (
    [
        'only the warning' => ["$warning\n", 0],
        'no output' => ['', 0],
        'a helper that fails' => ["$warning\n$json\n", 1],
    ] as $what => list($text, $exit)
) {
    $got = $status($text, $exit);
    $t->check("_pkiStatus(), $what: null, got " . json_encode($got), null === $got);
}

// 2. What _pkiRun() hands back.
$reason = 'refused: that certificate has expired';
foreach (
    [
        'a helper that fails after the warning gives its reason' => ["$warning\n$reason\n", 1, $reason],
        'a helper that fails after two warnings gives its reason' => ["$warning\n$other\n$reason\n", 1, $reason],
        'a helper that fails with no warning gives its reason' => ["$reason\n", 1, $reason],
        'a warning that is all there is stays' => ["$warning\n", 1, $warning],
        'two warnings that are all there is stay' => ["$warning\n$other\n", 1, "$warning\n$other"],
        'an empty output is empty' => ['', 1, ''],
        'an answer after the warning is the answer' => ["$warning\nOK fog 2 hostname:true\n", 0, 'OK fog 2 hostname:true'],
    ] as $what => list($text, $exit, $want)
) {
    $got = $run($text, $exit);
    $t->check("_pkiRun(), $what, got " . json_encode($got), ['ok' => 0 === $exit, 'out' => $want] === $got);
}

// 3. The kernel signer. Its output is one line of the error text.
$kernel = "$base/secureboot-staging/kernel-probe";
$sign = static function (string $text, int $exit) use ($says, $kernel): string {
    $says($text, $exit);
    file_put_contents($kernel, 'kernel');
    try {
        $signed = pkiMethod('FOG\\Base\\FOGPage', 'secureBootSign')->invoke(null, $kernel);
        return $signed ? 'signed' : 'not signed';
    } catch (\Exception $e) {
        return $e->getMessage();
    }
};
$prefix = 'Error: Failed to sign the kernel for Secure Boot: ';
foreach (
    [
        'the warning is left out' => ["$warning\nno key\nin /etc/fog\n", $prefix . 'no key in /etc/fog'],
        'two warnings are left out' => ["$warning\n$other\nno key\n", $prefix . 'no key'],
        'the lines are joined with spaces' => ["no key\nin /etc/fog\n", $prefix . 'no key in /etc/fog'],
        'a warning that is all there is stays' => ["$warning\n", $prefix . $warning],
        'an empty output adds nothing' => ['', $prefix],
    ] as $what => list($text, $want)
) {
    $got = $sign($text, 1);
    $t->check("secureBootSign(), $what, got " . json_encode($got), $want === $got);
}
$got = $sign("$warning\nSigned\n", 0);
$t->check("secureBootSign(), the warning does not stop a signature, got $got", 'signed' === $got);

$t->finish();
