<?php
/**
 * The names of this server: PHP and the installer must agree (#2267, DNS Records).
 *
 * NetworkDnsRecords::ownNames() keeps a record off a name the server's own
 * dnsmasq host-record holds. The installer builds that host-record from
 * _dnsRecOwnNames() in lib/common/functions.sh, which starts at _certLeafName().
 * If the two sets differ, a record the page accepts is skipped at install time,
 * or the reverse. This feeds the same inputs to both and compares the sets. The
 * cases fix the names the machine reports; the last checks run the real
 * detection on both sides, with `hostname` and `hostnamectl` shims on PATH.
 *
 * Usage: php tests/network-dnsrecords-ownnames.test.php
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

use FOG\Net\NetworkDnsRecords as N;

require_once dirname(__DIR__) . '/packages/web/vendor/autoload.php';
require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$funcs = dirname(__DIR__) . '/lib/common/functions.sh';

// The shell side: _detectedHostname is what "hostname -f", "hostname" and
// hostnamectl give. It is replaced by the two names the case lists.
$shell = function (string $host, string $domain, array $detected) use ($funcs): array {
    $script = '. "$FUNCS" >/dev/null 2>&1; '
        . '_detectedHostname() { _usableHostname "$DET1" "$DET2"; }; '
        . '_dnsRecOwnNames';
    // stderr goes to a file, not a pipe: nothing here reads it, and a full
    // pipe would block the child.
    $errFile = tempnam(sys_get_temp_dir(), 'ndo-err-');
    $proc = proc_open(
        ['bash', '-c', $script],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'PATH' => (string)getenv('PATH'), 'FUNCS' => $funcs,
            'NET_hostname' => $host, 'DHCP_dnsmasq_domain' => $domain,
            'DET1' => $detected[0] ?? '', 'DET2' => $detected[1] ?? '',
        ]
    );
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    @unlink($errFile);
    $names = array_map('strtolower', array_filter(explode("\n", (string)$out), function ($l) {
        return '' !== $l;
    }));
    $names = array_values(array_unique($names));
    sort($names);
    return $names;
};
$php = function (string $host, string $domain, array $detected): array {
    $names = N::ownNames(['NET_hostname' => $host, 'DHCP_dnsmasq_domain' => $domain], $detected);
    $names = array_values(array_unique(array_map('strtolower', $names)));
    sort($names);
    return $names;
};

$cases = [
    'a short name with a domain'                   => ['fog', 'lab.test', []],
    'a full name with a domain'                    => ['fog.lab.test', 'lab.test', []],
    'a name with a trailing dot'                   => ['fog.lab.', 'lab', []],
    'a name with a trailing dot, short'            => ['fog.', 'lab.test', []],
    'an upper case name and domain'                => ['FOG', 'Lab.Test', []],
    'no domain'                                    => ['fog', '', []],
    'the name is the domain'                       => ['fog.test', 'fog.test', []],
    'a single label name and the same domain'      => ['lab', 'lab', []],
    'no name: the machine name'                    => ['', 'lab.test', ['box.lab.test', 'box']],
    'no name: the second machine name'             => ['', 'lab.test', ['', 'box']],
    'no name and nothing detected'                 => ['', 'lab.test', []],
    'no name and nothing detected, no domain'      => ['', '', []],
    '(none) is not a name'                         => ['(none)', 'lab.test', ['box']],
    'an address is not a name'                     => ['192.168.1.1', 'lab.test', ['box']],
    'localhost is not a name'                      => ['localhost', 'lab.test', ['box']],
    'localhost.localdomain is not a name'          => ['localhost.localdomain', 'lab.test', ['real.host']],
    'a name with an underscore is not a name'      => ['bad_name', 'lab.test', ['box']],
    'a name with a leading hyphen is not a name'   => ['-bad', 'lab.test', ['box']],
    'a detected name with a trailing dot'          => ['', 'lab.test', ['box.lab.test.']],
    'a detected address is not a name'             => ['', 'lab.test', ['10.0.0.1', 'box']],
];
foreach ($cases as $label => [$host, $domain, $detected]) {
    $s = $shell($host, $domain, $detected);
    $p = $php($host, $domain, $detected);
    $t->check(
        "same own names: $label (shell " . implode(',', $s) . '; php ' . implode(',', $p) . ')',
        [] !== $s && $s === $p
    );
}
$t->check(
    "NET_hostname='fog.lab.' gives fog.lab and fog.lab under no second domain",
    ['fog.lab', 'lab.test'] === $php('fog.lab.', 'lab.test', [])
);
$t->check('the floor is fogserver', ['fogserver'] === $php('', '', []));

// The real detection on this machine, both sides unreplaced: with no usable
// NET_hostname, the shell's _detectedHostname (hostname -f, hostname,
// hostnamectl --static) and NetworkDnsRecords::detectedNames() must pick the
// same name. Reading gethostname() alone misses `hostname -f`. Shims on PATH
// make `hostname -f` differ from `hostname` whatever this machine is called;
// both sides run the commands by name, so both see the shims.
// Each shim also appends to a marker file, so a check can see whether any
// command ran at all.
$shim = sys_get_temp_dir() . '/fog-ownnames-' . getmypid();
mkdir($shim);
$marker = $shim . '/ran';
file_put_contents($shim . '/hostname', "#!/bin/sh\necho hostname >> '$marker'\n[ \"\$1\" = -f ] && echo box.corp.example || echo box\n");
file_put_contents($shim . '/hostnamectl', "#!/bin/sh\necho hostnamectl >> '$marker'\necho box\n");
chmod($shim . '/hostname', 0755);
chmod($shim . '/hostnamectl', 0755);
$path = $shim . ':' . (string)getenv('PATH');
putenv('PATH=' . $path);
register_shutdown_function(function () use ($shim, $marker) {
    @unlink($marker);
    @unlink($shim . '/hostname');
    @unlink($shim . '/hostnamectl');
    @rmdir($shim);
});
$real = function (string $domain) use ($funcs, $path): array {
    // stderr goes to a file, not a pipe: nothing here reads it, and a full
    // pipe would block the child.
    $errFile = tempnam(sys_get_temp_dir(), 'ndo-err-');
    $proc = proc_open(
        ['bash', '-c', '. "$FUNCS" >/dev/null 2>&1; _dnsRecOwnNames'],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        ['PATH' => $path, 'FUNCS' => $funcs, 'NET_hostname' => '', 'DHCP_dnsmasq_domain' => $domain]
    );
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    @unlink($errFile);
    $names = array_values(array_unique(array_map('strtolower', array_filter(explode("\n", (string)$out), function ($l) {
        return '' !== $l;
    }))));
    sort($names);
    return $names;
};
// The web server runs no command: from any interface but the command line,
// detectedNames() gives gethostname() alone, and no shim is called. This runs
// before any command-line call on purpose: if the web path ever ran the
// commands again, names cached by an earlier command-line call would hide it.
@unlink($marker);
$web = N::detectedNames('fpm-fcgi');
$t->check(
    'the web server runs no command: no shim was called',
    !file_exists($marker)
);
$t->check(
    'the web server reads gethostname() only',
    ['', (string)gethostname(), ''] === $web
);
@unlink($marker);
$detectedPhp = N::ownNames(['NET_hostname' => '', 'DHCP_dnsmasq_domain' => 'lab.test']);
// This is the first uncached call, so the command line runs the commands.
// It also proves the marker sees a call, so the web check above means
// something.
$t->check('the command line runs the commands', file_exists($marker));
$detectedPhp = array_values(array_unique(array_map('strtolower', $detectedPhp)));
sort($detectedPhp);
$detectedShell = $real('lab.test');
$t->check(
    'the real machine names: the same own names (shell ' . implode(',', $detectedShell)
    . '; php ' . implode(',', $detectedPhp) . ')',
    [] !== $detectedShell && $detectedShell === $detectedPhp
);
$t->check(
    'the real machine names: the fully qualified name wins, as in the shell',
    in_array('box.corp.example', $detectedPhp, true)
);

$t->finish();
