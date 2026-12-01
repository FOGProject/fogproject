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
 * - any use of the `Language` map (`$foglang['Language']`), which holds
 *   native language names. That is data, not a translation. The test does
 *   not guard it. It is what is left in text.php besides the keys kept for
 *   plugins built before they stopped reading the table;
 * - the three wiring statements in FOGBase.php that publish the table as
 *   self::$foglang, which plugins still reach.
 *
 * Tokens, not text: a text match on `foglang[` misses `$foglang ['X']`,
 * `array_key_exists('X', self::$foglang)` and `$l = self::$foglang;`, and it
 * trips on a comment that mentions the table. The tokenizer never sees a
 * comment. The name as a string, as in `$GLOBALS['foglang']` or
 * `${'foglang'}`, fails too.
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
// The one file allowed to wire the table up. Only these three statements
// pass there, token for token; any other use in FOGBase.php fails like
// anywhere else.
$wiring = realpath($root . '/packages/web/src/Base/FOGBase.php');
$wiringShapes = [
    ['public', 'static', '$foglang', ';'],
    ['global', '$foglang', ';'],
    ['self', '::', '$foglang', '=', '&', '$foglang', ';'],
];
$fails = [];
$scanned = 0;

/**
 * Whether the $foglang token at $i sits inside one of the wiring statements.
 *
 * Tokens compare by their text. PHP 7.4 returns `&` as a bare string. PHP
 * 8.1+ returns it as an array token whose text is '&'.
 *
 * A closure, not a named function, so it cannot collide with a helper of
 * the same name if tests ever share one process.
 *
 * @param array $tokens tokens without whitespace or comments
 * @param int   $i      index of the $foglang token
 * @param array $shapes the allowed statements, as token texts
 *
 * @return bool
 */
$isWiring = function ($tokens, $i, $shapes) {
    foreach ($shapes as $shape) {
        foreach (array_keys($shape, '$foglang', true) as $at) {
            $start = $i - $at;
            if ($start < 0) {
                continue;
            }
            $match = true;
            foreach ($shape as $k => $want) {
                $tok = $tokens[$start + $k] ?? null;
                $text = is_array($tok) ? $tok[1] : $tok;
                if (0 !== strcasecmp((string)$text, $want)) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                return true;
            }
        }
    }
    return false;
};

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
        $rel = substr($path, strlen(realpath($root)) + 1);
        foreach ($tokens as $i => $t) {
            if (!is_array($t)) {
                continue;
            }
            // The name as a string reaches the same table by another door.
            if (T_CONSTANT_ENCAPSED_STRING === $t[0]
                && 'foglang' === trim($t[1], '\'"')
            ) {
                $fails[] = $rel . ':' . $t[2] . ': $foglang reached by name';
                continue;
            }
            if (T_VARIABLE !== $t[0] || '$foglang' !== $t[1]) {
                continue;
            }
            $key = $tokens[$i + 2] ?? null;
            $isLanguageMap = '[' === ($tokens[$i + 1] ?? null)
                && is_array($key)
                && T_CONSTANT_ENCAPSED_STRING === $key[0]
                && 'Language' === trim($key[1], '\'"')
                && ']' === ($tokens[$i + 3] ?? null);
            if ($isLanguageMap) {
                continue;
            }
            if ($path === $wiring && $isWiring($tokens, $i, $wiringShapes)) {
                continue;
            }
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
