<?php
/**
 * FOGURLRequests must verify TLS, and must not leak the session off-site.
 *
 * This class makes every outbound HTTP request the web tier makes: the
 * GitHub kernel and init listings, the kernel download itself, the
 * fogproject.org version check, and the storage-node status endpoints. It
 * used to treat all of those the same way, with two consequences that were
 * written for the last of them and silently applied to the rest:
 *
 *   1. CURLOPT_SSL_VERIFYPEER and VERIFYHOST were false for everything. A
 *      storage node is addressed by bare IP and presents a self-signed
 *      certificate, so verification genuinely cannot work there -- but
 *      api.github.com and fogproject.org present ordinary publicly-signed
 *      certificates, and there the setting bought nothing and cost the
 *      ability to notice a substituted response. Downloading a kernel is
 *      the sharpest case: the file lands on disk and is booted by every
 *      machine that images afterward.
 *   2. The signed-in administrator's PHP session id (and the CSRF token)
 *      were attached to every request. No request carries them now: a node
 *      gets a signature (#4294).
 *
 * The first is decided by the URL's host rather than by the caller, so a
 * new caller cannot inherit it by not thinking about it. That decision
 * is the thing under test.
 *
 * The host matcher runs for real: it is a pure static, so it needs no
 * database. The wiring around it is pinned by source inspection, because
 * observing it needs a live curl handle and a populated storage node table.
 *
 * Usage: php tests/url-requests-tls.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
chdir($root);

$fails = [];
$file = 'packages/web/src/Net/FOGURLRequests.php';
$src = (string)file_get_contents($file);

/*
 * 1. The host matcher, for real.
 *
 * The cases that matter are the ones that must NOT match. The previous
 * implementation was an unanchored regex of unescaped IPs matched against
 * the whole URL, so a URL merely CONTAINING a node's address matched it --
 * harmless while the answer only chose whether to use a proxy, and not
 * harmless now that it decides whether a certificate is checked.
 */
preg_match('#public static function isFogHost.*?\n    \}#s', $src, $m);
if (empty($m)) {
    $fails[] = 'FOGURLRequests::isFogHost() is gone; the TLS exemption and'
        . ' the session-forwarding decision both key off it';
} else {
    eval(
        'function fogHostProbe($url, array $hosts) '
        . substr($m[0], strpos($m[0], '{'))
    );
    $hosts = [
        '10.0.0.5',
        'node.example.lan',
        '127.0.0.1',
        '::1',
        'fogserver.example.lan'
    ];
    $cases = [
        // Ours: exempt from verification, and allowed the session cookie.
        ['https://10.0.0.5/fog/status/getsize.php', true],
        ['http://10.0.0.5/fog/status/getfiles.php?path=/images', true],
        ['https://NODE.EXAMPLE.LAN/fog/', true],
        ['https://[::1]/fog/', true],
        // Not ours.
        ['https://api.github.com/repos/FOGProject/fos/releases', false],
        ['https://fogproject.org/version/index.php', false],
        // The substring cases the old regex got wrong.
        ['https://example.com/?ref=10.0.0.5', false],
        ['https://10.0.0.5.evil.com/', false],
        ['https://node.example.lan.evil.com/', false],
        ['https://10.0.0.50/', false],
        // Nothing to match on must not match.
        ['not a url', false],
        ['', false]
    ];
    foreach ($cases as $case) {
        list($url, $want) = $case;
        $got = fogHostProbe($url, $hosts);
        if ($got !== $want) {
            $fails[] = sprintf(
                'isFogHost(%s) returned %s, expected %s',
                var_export($url, true),
                var_export($got, true),
                var_export($want, true)
            );
        }
    }
}

/*
 * 2. Verification is the default. Both places that build the shared option
 *    set have to say so -- the property and _baseOptions() -- because the
 *    constructor replaces one with the other and a disagreement between
 *    them would be invisible.
 */
$verifyOff = preg_match_all(
    '#CURLOPT_SSL_VERIFYPEER\s*=>\s*(false|0)\b#',
    $src,
    $offs
);
$exemption = '';
// Either array syntax: working-1.6 writes [], dev-branch writes array().
if (preg_match('#const NODE_TLS_OPTIONS = (?:\[|array\().*?;#s', $src, $m)) {
    $exemption = $m[0];
}
if ('' === $exemption) {
    $fails[] = 'FOGURLRequests::NODE_TLS_OPTIONS is gone; the exemption for'
        . " FOG's own nodes has to be one named thing, not a value repeated"
        . ' wherever somebody needed it';
} else {
    $offInExemption = preg_match_all(
        '#CURLOPT_SSL_VERIFYPEER\s*=>\s*(false|0)\b#',
        $exemption
    );
    if ($verifyOff !== $offInExemption) {
        $fails[] = sprintf(
            'CURLOPT_SSL_VERIFYPEER is disabled in %d place(s) outside'
            . ' NODE_TLS_OPTIONS; verification must be off only for a host'
            . ' this install owns',
            $verifyOff - $offInExemption
        );
    }
}
if (2 !== preg_match_all('#CURLOPT_SSL_VERIFYPEER\s*=>\s*true#', $src)) {
    $fails[] = 'the shared option set no longer defaults'
        . ' CURLOPT_SSL_VERIFYPEER to true in both the property and'
        . ' _baseOptions()';
}

/*
 * 3. The exemption is conditioned on the host. Checked by shape.
 */
if (!preg_match(
    '#if \(\$isFogHost\s*\n\s*&& !isset\(\$request->options\[CURLOPT_SSL_VERIFYPEER\]\)#',
    $src
)) {
    $fails[] = 'the TLS exemption is no longer gated on $isFogHost, or no'
        . ' longer yields to a caller that named CURLOPT_SSL_VERIFYPEER'
        . ' itself';
}
// A node does not have the session, so it could only keep the cookie (#4294).
foreach (['CURLOPT_COOKIE', 'CSRF::token', 'X-CSRF-Token'] as $credential) {
    if (false !== strpos($src, $credential)) {
        $fails[] = "$credential is back: a request sends the session or the"
            . ' CSRF token of the signed-in user to another machine';
    }
}

/*
 * 4. Nothing may go back to matching the URL with a regex. The proxy bypass
 *    and the TLS exemption now share one answer, so a pattern loose enough
 *    for the first is a hole in the second.
 */
if (preg_match('#preg_match\(\$this->_proxy#', $src)) {
    $fails[] = 'the proxy bypass matches the URL against a pattern again;'
        . ' it shares its answer with the TLS exemption, so the comparison'
        . ' has to be a whole-host one';
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}

echo "ok: outbound requests verify TLS and keep the session at home\n";
exit(0);
