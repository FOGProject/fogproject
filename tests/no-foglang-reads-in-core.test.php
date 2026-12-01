<?php
/**
 * Gate: core code does not read translatable text out of $foglang.
 *
 * commons/text.php used to be a central translation table: `$foglang['Home']
 * = _('Home')`, read back as `self::$foglang['Home']`. Gettext already
 * deduplicates identical msgids, so the table added a layer and nothing
 * else. Worse, a key built with sprintf() from fragments cannot be translated
 * as a sentence, and a key looked up with a name that had already been
 * translated missed in every locale but English (the Export / Import menu
 * entries, which vanished).
 *
 * Core code now calls _() with the literal string where it is used. This test
 * keeps it that way. It tokenizes every PHP file under the web application
 * and the service daemons and fails on any use of the variable $foglang
 * except two:
 *
 * - a read of the `Language` map (`$foglang['Language']`), which holds native
 *   language names. That is data, not a translation, and it is what is left
 *   in text.php besides three keys kept for plugins built before they
 *   stopped reading the table;
 * - the wiring in FOGBase.php that publishes the table as self::$foglang,
 *   which plugins still reach.
 *
 * Tokens, not text: a text match on `foglang[` misses `$foglang ['X']`,
 * `array_key_exists('X', self::$foglang)` and `$l = self::$foglang;`, and it
 * trips on a comment that mentions the table. The tokenizer sees the variable
 * however it is spelled and never sees a comment.
 *
 * packages/web/lib/plugins is not scanned: it holds installed plugin
 * artifacts, not repo source (ADR 0009).
 *
 * Usage: php tests/no-foglang-reads-in-core.test.php
 * Exit 0 = clean, 1 = at least one failure.
 */

$root = dirname(__DIR__);
$dirs = [
    $root . '/packages/web/src',
    $root . '/packages/web/management',
    $root . '/packages/web/commons',
    $root . '/packages/service',
];
$skip = realpath($root . '/packages/web/commons/text.php');
// The one file allowed to name the table without a key: it declares the
// static, pulls in the global and assigns it.
$wiring = realpath($root . '/packages/web/src/Base/FOGBase.php');
$fails = [];
$scanned = 0;

foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        $fails[] = "cannot find $dir -- did the tree move?";
        continue;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ('php' !== $file->getExtension()) {
            continue;
        }
        if (realpath($file->getPathname()) === $skip) {
            continue;
        }
        $scanned++;
        $path = realpath($file->getPathname());
        // Drop whitespace and comments so the token after $foglang is the
        // one that decides what kind of use it is.
        $tokens = array_values(array_filter(
            token_get_all(file_get_contents($path)),
            function ($t) {
                return !is_array($t)
                    || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }
        ));
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || T_VARIABLE !== $t[0] || '$foglang' !== $t[1]) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            $key = $tokens[$i + 2] ?? null;
            $close = $tokens[$i + 3] ?? null;
            $isLanguageRead = '[' === $next
                && is_array($key)
                && T_CONSTANT_ENCAPSED_STRING === $key[0]
                && 'Language' === trim($key[1], '\'"')
                && ']' === $close;
            if ($isLanguageRead) {
                continue;
            }
            if ($path === $wiring && '[' !== $next) {
                continue;
            }
            $rel = substr($path, strlen(realpath($root)) + 1);
            $fails[] = $rel . ':' . $t[2] . ': $foglang used outside the Language map';
        }
    }
}

if (0 === $scanned) {
    $fails[] = 'scanned no files -- the scan is broken, not the tree';
}

if (count($fails)) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " failure(s): call _() with the literal instead\n";
    exit(1);
}

echo "OK: no \$foglang reads in core ($scanned files scanned)\n";
exit(0);
