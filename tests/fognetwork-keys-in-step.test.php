<?php
/**
 * The .fognetwork.pub writer and NetworkServices must name the same keys.
 *
 * #2267. The installer publishes the non-secret network settings in
 * .fognetwork.pub, and the Network Services page reads them through
 * NetworkServices::config(). The two live in different languages (a shell
 * `for` loop in lib/common/functions.sh, a PHP class) and nothing else binds
 * them. If the class reads a key the installer does not write, the page
 * reports "Not managed by FOG" for a service FOG does manage, and nothing
 * errors: config() answers '' for a missing key.
 *
 * Static source check, modeled on whoami-keys-in-step.test.php: the shell
 * side is bash and cannot be executed here.
 *
 * Usage: php tests/fognetwork-keys-in-step.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$repo = dirname(__DIR__);
$classFile = $repo . '/packages/web/src/Net/NetworkServices.php';
$funcsFile = $repo . '/lib/common/functions.sh';

foreach ([$classFile, $funcsFile] as $f) {
    if (!is_readable($f)) {
        fwrite(STDERR, "FAIL: cannot read $f\n");
        exit(1);
    }
}
$class = file_get_contents($classFile);
$funcs = file_get_contents($funcsFile);

$expected = [
    'NET_interface', 'DHCP_enabled', 'DHCP_engine', 'DHCP_proxy',
    'DHCP_dnsmasq_dns', 'DHCP6_range_start', 'DHCP6_range_end',
    'DHCP6_stateless', 'DHCP6_ra',
];
$fails = [];

if (!preg_match('/for netkey in ([^;]+); do/', $funcs, $m)) {
    fwrite(STDERR, "FAIL: could not find the .fognetwork.pub loop in functions.sh\n");
    exit(1);
}
$shellKeys = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);

if ($shellKeys !== $expected) {
    $fails[] = 'the .fognetwork.pub loop is not the agreed key list.'
        . ' shell: [' . implode(', ', $shellKeys) . ']'
        . ' expected: [' . implode(', ', $expected) . ']';
}

// Every key the class reads: a quoted NET_/DHCP_/DHCP6_ literal.
preg_match_all("/'((?:NET|DHCP6?)_[A-Za-z0-9_]+)'/", $class, $cm);
$read = array_values(array_unique($cm[1]));
if (count($read) < 1) {
    $fails[] = 'NetworkServices names no config keys; this test has stopped'
        . ' testing anything and needs its pattern checked';
}
foreach ($read as $k) {
    if (!in_array($k, $shellKeys, true)) {
        $fails[] = "NetworkServices reads '$k', which the installer does not"
            . ' publish into .fognetwork.pub';
    }
}

// The other direction: a key the installer publishes and nothing reads is a
// value in a world-readable file for no reason.
foreach ($shellKeys as $k) {
    if (!in_array($k, $read, true)) {
        $fails[] = "the installer publishes '$k' into .fognetwork.pub, but"
            . ' NetworkServices never reads it';
    }
}

// The file is world-readable on purpose, so it must not widen to a secret.
foreach ($shellKeys as $k) {
    if (preg_match('/pass|secret|token|key$/i', $k)) {
        $fails[] = "'$k' looks like a secret and must not be in a 0644 file";
    }
}

// Every published key must also be a managed key, or it is published empty.
if (preg_match('/local -a managedKeys=\((.*?)\n    \)/s', $funcs, $m3)) {
    $managed = preg_split(
        '/\s+/',
        trim(preg_replace('/#[^\n]*/', '', $m3[1])),
        -1,
        PREG_SPLIT_NO_EMPTY
    );
    foreach ($shellKeys as $k) {
        if (!in_array($k, $managed, true)) {
            $fails[] = "the pub file publishes '$k', which is not in managedKeys";
        }
    }
} else {
    $fails[] = 'could not parse managedKeys out of functions.sh';
}

if ($fails) {
    echo 'FAIL fognetwork-keys-in-step (' . count($fails) . " problem(s))\n";
    foreach ($fails as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo 'ok fognetwork-keys-in-step: ' . count($shellKeys)
    . ' keys agree; the class reads ' . count($read) . " of them\n";
exit(0);
