<?php
/**
 * FOGBase::decodeStoredText() reads every stored shape of an AD password or
 * product key (#2831).
 *
 * THE BUG THIS GUARDS. Five copies of one idiom decoded a stored value with a
 * lenient base64_decode(). Non-strict base64_decode skips characters outside
 * the alphabet, so a plain password such as "admin" or a dashed product key
 * decoded to bytes the admin never typed, and a sealed plain key kept its
 * raw ciphertext. The one decoder tests the base64 round trip instead.
 *
 * Gates, each broken once to see it fail:
 *   - plain, base64, sealed and sealed base64 all give the plain text;
 *   - a plain "admin" stays "admin";
 *   - "QUJD" decodes to "ABC": valid base64 is ambiguous by design, pinned;
 *   - a typed password with a `|` in it stays as it is, and no part of it
 *     reaches the PHP error log;
 *   - a sealed value that is damaged gives '' and never exits;
 *   - the only core code that calls aesdecrypt() is the decoder and
 *     PkiSecret. Installed plugins (lib/plugins) and blank lines are skipped.
 *
 * Usage: php tests/decode-stored-text.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/seal-text.php';

FogTestHarness::boot('decode-stored-text');

$t = new FogChecks();

$decode = ['FOG\\Base\\FOGBase', 'decodeStoredText'];
$plain = 'BCDFG-HJKMN-PQRTV-WXY23-46789';

foreach ([$plain, 'P@ssw0rd!', 'admin'] as $text) {
    $t->check("plain: $text", $text === $decode($text));
    $t->check("base64: $text", $text === $decode(base64_encode($text)));
    $t->check("sealed: $text", $text === $decode(sealText($text)));
    $t->check(
        "sealed base64: $text",
        $text === $decode(sealText(base64_encode($text)))
    );
}
$t->check('QUJD reads as base64 and gives ABC', 'ABC' === $decode('QUJD'));
$t->check('an empty value stays empty', '' === $decode(''));
$t->check('null gives an empty string', '' === $decode(null));

// A `|` is a character that people use in a password. The old code took each
// such text for a sealed one, gave '', and the client joined with no password.
$warnings = [];
set_error_handler(static function ($no, $message) use (&$warnings) {
    $warnings[] = $message;
    return true;
});
foreach (['zyxw|tail', 'a|b|c', '|', 'P@ss|', '|word', 'ab|cd', '00|01|02', str_repeat('z', 32) . '|x'] as $text) {
    $t->check("a typed $text stays as it is", $text === $decode($text));
    $t->check("base64: $text", $text === $decode(base64_encode($text)));
    $t->check("sealed: $text", $text === $decode(sealText($text)));
}
// The IV shape makes it a sealed value. A damaged one is no password.
$iv = str_repeat('0a', 16);
foreach (["$iv|zz|" . $iv, "$iv|01|$iv", "$iv|", "$iv|abc|$iv", "$iv|$iv|zz"] as $text) {
    $t->check("a damaged sealed value gives an empty string: $text", '' === $decode($text));
}
$t->check(
    'a value that FOG 1.9 sealed is not sent as a password',
    '' === $decode("fogsec1:$iv|" . str_repeat('1b', 16))
);
$t->check('a typed fogsec1:a|b stays as it is', 'fogsec1:a|b' === $decode('fogsec1:a|b'));
foreach (['zyxw|tail', 'zz|zz|zz'] as $text) {
    $t->check("aesdecrypt() refuses $text", '' === \FOG\Base\FOGBase::aesdecrypt($text));
}
restore_error_handler();
$t->check('no PHP warning names a character of a value: ' . implode('; ', $warnings), [] === $warnings);

// The only callers of aesdecrypt() in the web tree. A caller that decodes by
// hand again is a second copy of the idiom.
$root = dirname(__DIR__) . '/packages/web';
$callers = [];
$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    // lib/plugins holds installed plugins (ADR 0009, gitignored), not core:
    // a checkout with plugins installed must not fail this gate.
    $rel = substr($file->getPathname(), strlen($root) + 1);
    if ('php' !== $file->getExtension() || 0 === strpos($rel, 'lib/plugins/')) {
        continue;
    }
    foreach (file($file->getPathname()) as $line) {
        $code = ltrim($line);
        if ('' === $code || '*' === $code[0] || '//' === substr($code, 0, 2)) {
            continue;
        }
        if (false !== strpos($line, 'aesdecrypt(')
            && false === strpos($line, 'function aesdecrypt')
        ) {
            $callers[$rel] = true;
        }
    }
}
$callers = array_keys($callers);
sort($callers);
$t->check(
    'only FOGBase::decodeStoredText and PkiSecret call aesdecrypt()',
    ['src/Base/FOGBase.php', 'src/Util/PkiSecret.php'] === $callers
);

$t->finish();
