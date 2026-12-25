<?php
/**
 * ContentSender: PHP hands a file under the image store to the web server
 * (#2504, ADR 0046 step 1).
 *
 * THE RISK. send() is the gate between a path a caller computed and a header
 * that makes the web server send that file. A path that escapes the store,
 * by `..` or by a symlink, must emit nothing. With no send path, send() must
 * refuse rather than stream the file through PHP.
 *
 * WHAT THIS PINS, by driving the real class with a temp store, the two
 * server values per engine, and a header sink:
 *   - nginx: X-Accel-Redirect to /fog-internal-images/<relative path>, each
 *     segment rawurlencode()d, plus Content-Type and Content-Length.
 *   - Apache: X-Sendfile with the absolute path under the configured root.
 *   - refusals, each with no header: a path outside the root, `..` out of
 *     the root, a symlink in the store that escapes it, a missing or an
 *     unknown header name, a missing root, a root of "/", a directory, a
 *     missing file, and a name with a control character.
 *   - the class holds no call that reads a file's bytes.
 *
 * Usage: php tests/content-sender.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\ContentSender;

$repo = dirname(__DIR__);
require_once $repo . '/packages/web/src/Util/ImageChunker.php';
require_once $repo . '/packages/web/src/Util/SyncPathRules.php';
require_once $repo . '/packages/web/src/Net/ContentSender.php';

$failures = [];
$count = 0;
$check = function ($label, $cond) use (&$failures, &$count) {
    $count++;
    if (!$cond) {
        $failures[] = $label;
    }
};

$base = sys_get_temp_dir() . '/fog-content-sender-' . getmypid();
$store = $base . '/images';
$outside = $base . '/outside';
mkdir($store . '/win11', 0700, true);
mkdir($store . '/my image', 0700, true);
mkdir($store . '/.fog-pools-42', 0700, true);
mkdir($outside, 0700, true);
file_put_contents($store . '/.fog-pools-42/image', 'pool data');
file_put_contents($store . '/win11/d1p2.img', str_repeat('x', 1234));
file_put_contents($store . '/my image/d1#1.img', 'abc');
file_put_contents($outside . '/secret', 'secret');
symlink($outside, $store . '/escape');
symlink($store . '/win11', $store . '/inside');
// A newline in a name cannot travel in a header line.
@file_put_contents($store . "/win11/bad\nname.img", 'x');

register_shutdown_function(function () use ($base) {
    exec('rm -rf ' . escapeshellarg($base));
});

/**
 * The header lines the sink received. An object with a declared type, not an
 * array by reference: PHPStan cannot see a closure write through a reference
 * and would type every captured list as empty.
 */
final class ContentSenderHeaderLog
{
    /** @var list<string> */
    private $lines = [];

    public function add(string $line): void
    {
        $this->lines[] = $line;
    }

    /** @return list<string> the lines since the last take(), then clears */
    public function take(): array
    {
        $lines = $this->lines;
        $this->lines = [];
        return $lines;
    }
}
$headers = new ContentSenderHeaderLog();
ContentSender::setHeaderSink(function ($line) use ($headers) {
    $headers->add($line);
});

// Sets the two server values; null removes one.
$engine = function ($header, $root) {
    unset($_SERVER['FOG_SEND_HEADER'], $_SERVER['FOG_SEND_ROOT']);
    if ($header !== null) {
        $_SERVER['FOG_SEND_HEADER'] = $header;
    }
    if ($root !== null) {
        $_SERVER['FOG_SEND_ROOT'] = $root;
    }
};
// Runs send() with a fresh header list; returns [result, headers].
$send = function ($path) use ($headers) {
    $headers->take();
    $ok = ContentSender::send($path);
    return [$ok, $headers->take()];
};
$refuses = function ($label, $path) use ($send, $check) {
    [$ok, $h] = $send($path);
    $check("$label: returns false", $ok === false);
    $check("$label: emits no header", $h === []);
};

// --- nginx ---------------------------------------------------------------
$engine('X-Accel-Redirect', $store);
$check('nginx: available()', ContentSender::available() === true);
$check('nginx: root() is FOG_SEND_ROOT', ContentSender::root() === $store);
[$ok, $h] = $send($store . '/win11/d1p2.img');
$check('nginx: send() returns true', $ok === true);
$check('nginx: the headers, in order', $h === [
    'Content-Type: application/octet-stream',
    'Content-Length: 1234',
    'X-Accel-Redirect: /fog-internal-images/win11/d1p2.img',
]);
[$ok, $h] = $send($store . '/my image/d1#1.img');
$check('nginx: each segment is rawurlencoded', $ok === true
    && in_array('X-Accel-Redirect: /fog-internal-images/my%20image/d1%231.img', $h, true));
[$ok, $h] = $send($store . '/inside/d1p2.img');
$check('nginx: a symlink that stays in the store sends the real path', $ok === true
    && in_array('X-Accel-Redirect: /fog-internal-images/win11/d1p2.img', $h, true));
$engine('X-Accel-Redirect', $store . '/');
[$ok, $h] = $send($store . '/win11/d1p2.img');
$check('nginx: a trailing slash on the root changes nothing', $ok === true
    && in_array('X-Accel-Redirect: /fog-internal-images/win11/d1p2.img', $h, true));

$second = $base . '/second pool';
mkdir($second);
file_put_contents($second . '/image.img', 'fixture');
$_SERVER['FOG_SEND_POOLS'] = '42:' . base64_encode($second);
$check('nginx: the configured pool is available for a pinned source', ContentSender::available($second));
$check('nginx: a pool absent from the vhost is unavailable', !ContentSender::available($outside));
$check('nginx: an installed extra pool has its own internal location', ContentSender::send($second . '/image.img', $second)
    && in_array('X-Accel-Redirect: /fog-internal-images-42/image.img', $headers->take(), true));
$check('extra pool cannot send an image from the legacy root', !ContentSender::send($store . '/win11/d1p2.img', $second));
$check('an uninstalled pool refuses the request', !ContentSender::send($outside . '/secret', $outside));
$engine('X-Sendfile', $store);
$check('Apache: an installed extra pool supplies its own root', ContentSender::send($second . '/image.img', $second)
    && in_array('X-Sendfile: ' . $second . '/image.img', $headers->take(), true));
unset($_SERVER['FOG_SEND_POOLS']);

// --- Apache --------------------------------------------------------------
$engine('X-Sendfile', $store);
$check('apache: available()', ContentSender::available() === true);
[$ok, $h] = $send($store . '/win11/d1p2.img');
$check('apache: send() returns true', $ok === true);
$check('apache: the headers, in order', $h === [
    'Content-Type: application/octet-stream',
    'Content-Length: 1234',
    'X-Sendfile: ' . $store . '/win11/d1p2.img',
]);
// XSendFilePath names the configured root, so the header must too, even
// when the configured root is itself a symlink to the real store.
symlink($store, $base . '/linked');
$engine('X-Sendfile', $base . '/linked');
[$ok, $h] = $send($base . '/linked/win11/d1p2.img');
$check('apache: the header names the configured root, not its target', $ok === true
    && in_array('X-Sendfile: ' . $base . '/linked/win11/d1p2.img', $h, true));

// --- refusals, on both engines -------------------------------------------
foreach (['X-Accel-Redirect', 'X-Sendfile'] as $name) {
    $engine($name, $store);
    $refuses("$name: a path outside the root", $outside . '/secret');
    $refuses("$name: an NFSv4 alias is outside the FOG send contract", $store . '/.fog-pools-42/image');
    $refuses("$name: .. out of the root", $store . '/../outside/secret');
    $refuses("$name: .. to /etc/passwd", $store . '/../../../../../../etc/passwd');
    $refuses("$name: a symlink in the store that escapes it", $store . '/escape/secret');
    $refuses("$name: a directory", $store . '/win11');
    $refuses("$name: the root itself", $store);
    $refuses("$name: a missing file", $store . '/win11/nope.img');
    if (is_file($store . "/win11/bad\nname.img")) {
        $refuses("$name: a control character in the name", $store . "/win11/bad\nname.img");
    }
}
$engine(null, $store);
$check('no header name: available() is false', ContentSender::available() === false);
$refuses('no header name', $store . '/win11/d1p2.img');
$engine('X-Lighttpd-Send-File', $store);
$check('unknown header name: available() is false', ContentSender::available() === false);
$refuses('unknown header name', $store . '/win11/d1p2.img');
$engine('X-Accel-Redirect', null);
$check('no root: available() is false', ContentSender::available() === false);
$check('no root: root() is empty', ContentSender::root() === '');
$refuses('no root', $store . '/win11/d1p2.img');
$engine('X-Accel-Redirect', '');
$refuses('an empty root', $store . '/win11/d1p2.img');
$engine('X-Accel-Redirect', '/');
$refuses('a root of /', $store . '/win11/d1p2.img');
$engine('X-Accel-Redirect', $base . '/no-such-store');
$refuses('a root that does not exist', $store . '/win11/d1p2.img');

// --- the class never reads the file --------------------------------------
$src = file_get_contents($repo . '/packages/web/src/Net/ContentSender.php');
foreach (['readfile', 'fpassthru', 'fread', 'file_get_contents', 'stream_copy_to_stream', 'fopen'] as $fn) {
    $check("the class holds no $fn", !preg_match('/\b' . $fn . '\s*\(/', $src));
}

ContentSender::setHeaderSink(null);
unset($_SERVER['FOG_SEND_HEADER'], $_SERVER['FOG_SEND_ROOT']);

if ($failures) {
    fwrite(STDERR, 'FAIL (' . count($failures) . ' of ' . $count . "):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo 'ok  ' . $count . " checks passed\n";
exit(0);
