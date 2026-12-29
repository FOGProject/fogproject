<?php
/**
 * The fogpin= argument the boot menus hand FOS, against real TLS servers.
 *
 * FOS verifies this server's TLS key against fogpin= (fos#102, fos ADR-0020)
 * with curl --pinnedpubkey. A wrong pin stops every task the host runs, so
 * the pin is checked here three ways: against a value computed independently
 * by the openssl CLI, against curl itself, and against the cases where no pin
 * must be sent at all.
 *
 * FosTlsPin::arg() pins only when the web= host resolves to an address on
 * this machine, and reads the key at that address. Case 4 is the shape the
 * installer's nginx vhost has -- a listener on one specific address and
 * nothing on 127.0.0.1:443 -- which an earlier loopback read never pinned.
 * Cases 5 and 7 cover addresses and names that are not this machine.
 *
 * Needs openssl, curl, php and bash on the PATH. Binds only loopback sockets.
 *
 * Usage: php tests/fos-tls-pin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace {
    $root = dirname(__DIR__);
    require_once $root . '/packages/web/src/Boot/FosTlsPin.php';

    // The one seam remotePin() calls: what urlAllowed() answered. Its own
    // rules are pinned in tests/remote-pull-request.test.php; here it says
    // "refused" (null) or names the checked address, so remotePin()'s own part
    // is under test: refuse on null, connect to the CHECKED address, read the
    // served key, with no "is it this machine" rule. Declared in eval() so
    // that PHPStan, which reads the real class, does not see two.
    $remoteStub = 'FOG\Service\RemotePull';
    eval(
        'namespace FOG\Service; class RemotePull {'
        . ' public static $answer = null;'
        . ' public static function urlAllowed(string $url): ?array { return self::$answer; } }'
    );

    foreach (['openssl', 'curl', 'php', 'bash'] as $tool) {
        if ('' === trim((string)shell_exec('command -v ' . $tool))) {
            fwrite(STDERR, "FAIL: $tool is required\n");
            exit(1);
        }
    }

    $dir = sys_get_temp_dir() . '/fos-tls-pin-' . getmypid();
    mkdir($dir);
    /** @var resource[] $servers the s_server processes, filled by $serve */
    $servers = [];
    register_shutdown_function(
        function () use (&$servers, $dir) {
            foreach ($servers as $proc) {
                proc_terminate($proc);
                proc_close($proc);
            }
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    );

    /**
     * Issue a fixture certificate and return its independently computed pin.
     * Pass $reuseKey to issue a fresh certificate with an existing key.
     */
    $makeCert = function ($name, $reuseKey = null) use ($dir) {
        $key = null === $reuseKey
            ? '-newkey rsa:2048 -nodes -keyout ' . escapeshellarg("$dir/$name.key")
            : '-key ' . escapeshellarg("$dir/$reuseKey.key");
        exec(
            sprintf(
                'openssl req -new -x509 -days 1 %s -subj %s -out %s 2>/dev/null',
                $key,
                escapeshellarg("/CN=$name"),
                escapeshellarg("$dir/$name.pem")
            ),
            $out,
            $rc
        );
        if (0 !== $rc) {
            fwrite(STDERR, "FAIL: could not generate a certificate\n");
            exit(1);
        }
        return trim(
            (string)shell_exec(
                sprintf(
                    'openssl x509 -in %s/%s.pem -pubkey -noout'
                    . ' | openssl pkey -pubin -outform der'
                    . ' | openssl dgst -sha256 -binary | base64',
                    $dir,
                    $name
                )
            )
        );
    };

    /**
     * A free port on 127.0.0.1. 127.0.0.2 shares the loopback device, so
     * the same number is used on both where a case needs a pair.
     */
    $freePort = function () {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    };

    /**
     * Start openssl s_server with certificate $name on $addr:$port and wait
     * until it accepts.
     */
    $serve = function ($name, $addr, $port, $key = null) use ($dir, &$servers) {
        $key = $key ?? $name;
        $proc = proc_open(
            [
                'openssl', 's_server', '-quiet', '-www',
                '-accept', "$addr:$port",
                '-cert', "$dir/$name.pem", '-key', "$dir/$key.key",
            ],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        $servers[] = $proc;
        for ($i = 0; $i < 50; $i++) {
            $s = @stream_socket_client("tcp://$addr:$port", $e, $m, 0.2);
            if ($s) {
                fclose($s);
                return;
            }
            usleep(100000);
        }
        fwrite(STDERR, "FAIL: s_server did not start on $addr:$port\n");
        exit(1);
    };

    $pin = function ($web) {
        return \FOG\Boot\FosTlsPin::arg($web);
    };

    $failures = 0;
    $checks = 0;
    $check = function ($name, $ok, $detail = '') use (&$failures, &$checks) {
        $checks++;
        if ($ok) {
            echo "PASS: $name\n";
            return;
        }
        $failures++;
        echo "FAIL: $name" . ('' === $detail ? '' : " ($detail)") . "\n";
    };

    $pinA = $makeCert('a');
    $pinB = $makeCert('b');

    // 1. One server, reached the same way over loopback and at web=.
    $p1 = $freePort();
    $serve('a', '127.0.0.1', $p1);
    $got = $pin("https://127.0.0.1:$p1/fog/");
    $check(
        '1. the pin is the served key, as the openssl CLI computes it',
        " fogpin=$pinA" === $got,
        "got '$got', want ' fogpin=$pinA'"
    );

    // 1b. localPin() is the same read without the kernel argument prefix.
    $check(
        '1b. localPin() returns the bare pin',
        $pinA === \FOG\Boot\FosTlsPin::localPin("https://127.0.0.1:$p1/fog/"),
        "got '" . \FOG\Boot\FosTlsPin::localPin("https://127.0.0.1:$p1/fog/") . "'"
    );

    $check(
        '1c. Agent format is the same SHA-256 digest in lowercase hex',
        bin2hex(base64_decode($pinA))
            === \FOG\Boot\FosTlsPin::pinHex(substr($got, strlen(' fogpin=')))
    );
    $check(
        '1d. No digest is displayed for a missing or malformed pin',
        '' === \FOG\Boot\FosTlsPin::pinHex('')
            && '' === \FOG\Boot\FosTlsPin::pinHex('invalid')
    );

    // Exercise the same installer report used after a fresh install and an
    // update. Loading its function definitions leaves the installer idle.
    $report = function ($port, $address = '127.0.0.1') use ($root, $dir) {
        $script = 'source "$1/lib/common/functions.sh"; workingdir="$1/bin"; '
            . 'error_log="$2"; _reportWebCertificateSpki "$3"';
        return trim((string)shell_exec(
            'bash -c ' . escapeshellarg($script) . ' bash '
                . escapeshellarg($root) . ' ' . escapeshellarg("$dir/report.log") . ' '
                . escapeshellarg("$address:$port")
        ));
    };
    $prefix = 'Web certificate SPKI (SHA-256): ';
    $hexA = bin2hex(base64_decode($pinA));
    $check(
        '1e. Installer reports the served leaf while a different key is on disk',
        $prefix . $hexA === $report($p1)
    );
    $makeCert('renewed', 'a');
    $renewedPort = $freePort();
    $serve('renewed', '127.0.0.1', $renewedPort, 'a');
    $check(
        '1f. A reissued certificate with the same key keeps the installer SPKI',
        $prefix . $hexA === $report($renewedPort)
    );
    $check(
        '1g. Installer reports unavailability when HTTPS cannot be reached',
        0 === strpos($report($freePort()), $prefix . 'unavailable')
    );

    // 2. The consumer agrees: curl accepts the pin the way FOS passes it.
    exec(
        sprintf(
            'curl -sk -o /dev/null --pinnedpubkey %s https://127.0.0.1:%d/',
            escapeshellarg('sha256//' . substr($got, strlen(' fogpin='))),
            $p1
        ),
        $out,
        $rc
    );
    $check('2. curl --pinnedpubkey accepts the pin', 0 === $rc, "curl exit $rc");

    // 3. Plain http: no key, no pin, and no connection attempted.
    $got = $pin("http://127.0.0.1:$p1/fog/");
    $check('3. http gets no pin', '' === $got, "got '$got'");

    // 4. The installer's nginx shape: TLS on one specific local address,
    //    nothing on 127.0.0.1 at that port. It is this machine, so it pins.
    $p4 = $freePort();
    $serve('b', '127.0.0.2', $p4);
    $got = $pin("https://127.0.0.2:$p4/fog/");
    $check(
        '4. a listener bound to one local address is pinned',
        " fogpin=$pinB" === $got,
        "got '$got', want ' fogpin=$pinB'"
    );
    $check(
        '4b. The installer reports the replacement key in lowercase hex',
        $pinA !== $pinB && $prefix . bin2hex(base64_decode($pinB)) === $report($p4, '127.0.0.2')
    );

    // 5. An address that is not this machine is refused before any
    //    connection. 192.0.2.0/24 is TEST-NET-1, never assigned to a host.
    $check(
        '5. a non-local address is not local',
        false === \FOG\Boot\FosTlsPin::isLocalAddress('192.0.2.10')
    );
    $check(
        '5b. a loopback address is local',
        true === \FOG\Boot\FosTlsPin::isLocalAddress('127.0.0.2')
    );
    // The installer sets ip_nonlocal_bind for nginx with IPv6. A bind then
    // says yes to every address, so the interfaces answer (#3882).
    $owns = [\FOG\Boot\FosTlsPin::class, 'ownsAddress'];
    $first = array_filter(explode(' ', trim((string)shell_exec('hostname -I 2>/dev/null'))));
    $check(
        '5d. an address on an interface and loopback are own, another is not',
        $owns('127.0.1.1') && $owns('::1') && (!$first || $owns(reset($first)))
        && !$owns('192.0.2.10') && !$owns('2001:db8::1') && !$owns('no-address')
    );
    $child = tempnam($dir, 'owns');
    file_put_contents(
        $child,
        '<?php require ' . var_export($root . '/packages/web/src/Boot/FosTlsPin.php', true) . ';'
        . ' $bind = @stream_socket_server("tcp://[2001:db8::1]:0");'
        . ' echo json_encode([is_resource($bind), \FOG\Boot\FosTlsPin::isLocalAddress("192.0.2.10"),'
        . ' \FOG\Boot\FosTlsPin::isLocalAddress("2001:db8::1"), \FOG\Boot\FosTlsPin::isLocalHost("2001:db8::1"),'
        . ' \FOG\Boot\FosTlsPin::ownsAddress("2001:db8::1"), \FOG\Boot\FosTlsPin::isLocalAddress("::1")]);'
    );
    foreach (['' => '5e', '-d disable_functions=net_get_interfaces ' => '5f'] as $options => $n) {
        $got = trim((string)shell_exec(
            'unshare -rn sh -c ' . escapeshellarg(
                'echo 1 > /proc/sys/net/ipv4/ip_nonlocal_bind && echo 1 > /proc/sys/net/ipv6/ip_nonlocal_bind && exec '
                . escapeshellarg(PHP_BINARY) . ' ' . $options . escapeshellarg($child)
            ) . ' 2>/dev/null'
        ));
        if ('' === $got) {
            echo "SKIP: $n needs a user and network namespace\n";
            continue;
        }
        $check(
            "$n. with ip_nonlocal_bind an address of another machine is not own"
            . ('' === $options ? '' : ', also when PHP cannot list the interfaces'),
            '[true,false,false,false,false,true]' === $got,
            "got '$got'"
        );
    }
    $got = trim((string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' -d disable_functions=net_get_interfaces -r ' . escapeshellarg(
            'require ' . var_export($root . '/packages/web/src/Boot/FosTlsPin.php', true) . ';'
            . ' echo json_encode(array_map(["FOG\\Boot\\FosTlsPin", "ownsAddress"], array_slice($argv, 1)));'
        ) . ' 127.0.0.1 192.0.2.10 ' . escapeshellarg((string)($first ? reset($first) : '127.0.0.1')) . ' 2>/dev/null'
    ));
    $bindTells = !@stream_socket_server('tcp://' . (false !== strpos((string)reset($first), ':') ? '[2001:db8::1]' : '192.0.2.1') . ':0');
    $check(
        '5g. without the list of the interfaces a server still knows its own address',
        '[true,false,' . json_encode($bindTells) . ']' === $got,
        "got '$got'"
    );
    // Timed, because the answer alone cannot tell "refused as non-local"
    // from "tried, and nothing answered": with a default route, a connect to
    // TEST-NET hangs until _servedKeyPin()'s 2s timeout. Without one it fails at
    // once, and this check cannot fail -- it never fails wrongly.
    $t = microtime(true);
    $got = $pin('https://192.0.2.10/fog/');
    $took = microtime(true) - $t;
    $check(
        '5c. a non-local web= host gets no pin, and no connection is tried',
        '' === $got && $took < 0.5,
        sprintf("got '%s' in %.2fs", $got, $took)
    );

    // 6. Nothing listening on a local port. No pin, and no error.
    $got = $pin('https://127.0.0.1:' . $freePort() . '/fog/');
    $check('6. an unreachable server sends no pin', '' === $got, "got '$got'");

    // 7. A name is resolved first: localhost is this machine and pins; a
    //    name that does not resolve does not.
    $got = $pin("https://localhost:$p1/fog/");
    $check(
        '7. a name that resolves to this machine is pinned',
        " fogpin=$pinA" === $got,
        "got '$got', want ' fogpin=$pinA'"
    );
    $got = $pin('https://no-such-host.invalid/fog/');
    $check('7b. a name that does not resolve gets no pin', '' === $got, "got '$got'");

    // 8. remotePin() (ADR 0055): the pin of a remote source, read for the
    //    confirm-the-new-pin screen. A URL urlAllowed() refuses gets no
    //    connection even when a TLS server listens there.
    $remoteStub::$answer = null;
    $check(
        '8. remotePin() refuses a URL that urlAllowed() refuses, though a TLS server answers there',
        '' === \FOG\Boot\FosTlsPin::remotePin("https://127.0.0.1:$p1/fog")
    );
    // The checked address is the one it connects to, and the name is the
    // SNI/host only: the URL's own host is not looked up again. No
    // isLocalAddress() rule applies (the source is another machine), so the
    // pin comes back for a checked address whatever it is.
    $remoteStub::$answer = ['host' => 'no-such-host.invalid', 'port' => $p1, 'ip' => '127.0.0.1', 'path' => '/fog'];
    $got = \FOG\Boot\FosTlsPin::remotePin('https://no-such-host.invalid/fog');
    $check(
        '8b. remotePin() connects to the checked address, not to a second lookup of the name, and returns the served key',
        $pinA === $got,
        "got '$got', want '$pinA'"
    );
    $remoteStub::$answer = ['host' => 'localhost', 'port' => $freePort(), 'ip' => '127.0.0.1', 'path' => ''];
    $check(
        '8c. remotePin() on a port nothing listens on gives no pin',
        '' === \FOG\Boot\FosTlsPin::remotePin('https://localhost/fog', 2)
    );

    echo "\nfos-tls-pin: $checks checks, $failures failed\n";
    exit($failures ? 1 : 0);
}
