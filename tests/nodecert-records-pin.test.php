<?php
/**
 * service/nodecert.php records the pin of the key it certifies (ADR 0046).
 *
 * A node that gets its web certificate from nodecert.php has no local server
 * to read the key from, so the master saves the pin of the CSR's public key to
 * the node's tlsPin when it issues the certificate. FOS then pins that node
 * with curl --pinnedpubkey, and a wrong pin stops every deploy on the node. So
 * the pin is checked against the openssl CLI pipeline that the brief names,
 * run over a certificate made from the same CSR:
 *
 *   openssl x509 -pubkey -noout | openssl pkey -pubin -outform der
 *     | openssl dgst -sha256 -binary | base64
 *
 * Two key types, because the SubjectPublicKeyInfo differs. The write itself
 * is in nodecert.php, which needs the whole runtime and a signing helper, so
 * its shape is pinned as text: the pin is saved after a web certificate is
 * issued, from the CSR, and never for a code-signing certificate.
 *
 * Needs openssl on the PATH. Needs no database.
 *
 * Usage: php tests/nodecert-records-pin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
require_once $root . '/packages/web/src/Boot/FosTlsPin.php';

if ('' === trim((string)shell_exec('command -v openssl'))) {
    fwrite(STDERR, "FAIL: openssl is required\n");
    exit(1);
}

$dir = sys_get_temp_dir() . '/nodecert-pin-' . getmypid();
mkdir($dir);
register_shutdown_function(
    function () use ($dir) {
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);
    }
);

$failures = 0;
$check = function ($name, $ok, $detail = '') use (&$failures) {
    if ($ok) {
        echo "PASS: $name\n";
        return;
    }
    $failures++;
    echo "FAIL: $name" . ('' === $detail ? '' : " ($detail)") . "\n";
};

// A key, its CSR, and a certificate made from that CSR. Returns the CSR text
// and the pin of the certificate by the CLI pipeline.
$make = function ($name, $keyArgs) use ($dir) {
    $key = "$dir/$name.key";
    $csr = "$dir/$name.csr";
    $crt = "$dir/$name.pem";
    $run = function ($cmd) {
        exec($cmd . ' 2>/dev/null', $out, $rc);
        if (0 !== $rc) {
            fwrite(STDERR, "FAIL: $cmd\n");
            exit(1);
        }
    };
    $run("openssl genpkey $keyArgs -out " . escapeshellarg($key));
    $run(
        'openssl req -new -key ' . escapeshellarg($key)
        . ' -subj /CN=node.test -out ' . escapeshellarg($csr)
    );
    $run(
        'openssl x509 -req -in ' . escapeshellarg($csr)
        . ' -signkey ' . escapeshellarg($key)
        . ' -days 1 -out ' . escapeshellarg($crt)
    );
    $pin = trim(
        (string)shell_exec(
            'openssl x509 -in ' . escapeshellarg($crt) . ' -pubkey -noout'
            . ' | openssl pkey -pubin -outform der'
            . ' | openssl dgst -sha256 -binary | base64'
        )
    );
    return [(string)file_get_contents($csr), $pin];
};

$cases = [
    'rsa' => '-algorithm RSA -pkeyopt rsa_keygen_bits:2048',
    'ec' => '-algorithm EC -pkeyopt ec_paramgen_curve:prime256v1',
];
foreach ($cases as $name => $args) {
    list($csr, $want) = $make($name, $args);
    $got = \FOG\Boot\FosTlsPin::pinOfCsr($csr);
    $check(
        "$name: the pin of the CSR key equals the CLI pin of its certificate",
        '' !== $want && $want === $got,
        "got '$got', want '$want'"
    );
}

$check(
    'text that is not a CSR gives no pin',
    '' === \FOG\Boot\FosTlsPin::pinOfCsr('not a request')
);

// The write, as text.
$src = (string)file_get_contents($root . '/packages/web/service/nodecert.php');
$issued = strpos($src, "'FOG nodecert: issued a %s certificate");
$write = strpos($src, 'FosTlsPin::saveForNodes(');
$check(
    'nodecert.php saves the CSR pin to every record at the requester address',
    false !== $write
        && 1 === preg_match('/\$allNodeIds\s*=\s*\$nodeIds;\s*\n\$node = /', $src)
        && 1 === preg_match('/saveForNodes\(.*?\$allNodeIds.*?\$csr\s*\)/s', $src)
);
$check(
    'the pin is saved only after the certificate was issued',
    false !== $issued && false !== $write && $write > strpos($src, "if (!\$leaf || !\$chain)")
);
$check(
    'the pin is saved only for a web certificate',
    1 === preg_match("/'web'\s*===\s*\\\$type[^{]*\{[^}]*saveForNodes/s", $src)
);

// Two records at one machine: both get the pin. A record that is not passed
// is not touched, and a request with no usable key saves nothing.
class NodePinFakeRecord
{
    public $f = [];
    public $saves = 0;

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }

    public function save()
    {
        $this->saves++;
        return $this;
    }
}
list($csr, $want) = $make('two', $cases['rsa']);
$a = new NodePinFakeRecord();
$b = new NodePinFakeRecord();
$other = new NodePinFakeRecord();
$n = \FOG\Boot\FosTlsPin::saveForNodes([$a, $b], $csr);
$check(
    'two records at one address both get the pin',
    2 === $n && $want === ($a->f['tlsPin'] ?? '') && $want === ($b->f['tlsPin'] ?? '')
        && 1 === $a->saves && 1 === $b->saves
);
$check('a record at another address is not touched', [] === $other->f && 0 === $other->saves);
$c = new NodePinFakeRecord();
$check(
    'a request with no usable key saves nothing',
    0 === \FOG\Boot\FosTlsPin::saveForNodes([$c], 'not a request') && 0 === $c->saves
);
$check(
    'a pin has the shape of a base64 SHA-256',
    \FOG\Boot\FosTlsPin::isPin($want)
        && !\FOG\Boot\FosTlsPin::isPin('')
        && !\FOG\Boot\FosTlsPin::isPin(substr($want, 1))
        // FOS refuses a pin with a trailing newline, so the server must too.
        && !\FOG\Boot\FosTlsPin::isPin($want . "\n")
);

echo $failures ? "FAIL ($failures)\n" : "PASS\n";
exit($failures ? 1 : 0);
