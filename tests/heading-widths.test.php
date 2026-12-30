<?php
/**
 * No list heading has a fixed width in pixels (#4401).
 *
 * A width that is narrower than the heading makes the column as wide as the
 * text only, with no room for the sort arrow, and the arrow covers the last
 * letters. The heading is translated, so no number is safe. An empty entry
 * lets the browser choose. A percentage in quotes passes.
 *
 * Usage: php tests/heading-widths.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$src = dirname(__DIR__) . '/packages/web/src/';

/**
 * The lines of PHP source that give a width as an integer.
 *
 * @param string $code the source
 *
 * @return int[]
 */
function integerWidths($code)
{
    $plain = '';
    foreach (token_get_all($code) as $token) {
        [$id, $text] = is_array($token) ? $token : [0, $token];
        // A comment goes, and its line breaks stay for the line number.
        $plain .= T_COMMENT === $id || T_DOC_COMMENT === $id
            ? str_repeat("\n", substr_count($text, "\n"))
            : $text;
    }
    preg_match_all(
        '/([\'"])width\1\s*=>\s*\d/',
        $plain,
        $found,
        PREG_OFFSET_CAPTURE
    );
    $lines = [];
    foreach ($found[0] as [, $offset]) {
        $lines[] = 1 + substr_count($plain, "\n", 0, $offset);
    }

    return $lines;
}

$t->check(
    'an integer is found on its line, a percentage and a comment are not',
    [5] === integerWidths(
        "<?php\n/*\n ['width' => 5]\n*/\n\$a = [['width' => 16],"
        . "\n['width' => '25%']]; // 'width' => 5\n"
    )
);

foreach (['Pages', 'Base', 'Reports'] as $folder) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator(
            $src . $folder,
            \FilesystemIterator::SKIP_DOTS
        )
    );
    $read = 0;
    foreach ($files as $file) {
        if ('php' !== $file->getExtension()) {
            continue;
        }
        $read++;
        $path = $file->getPathname();
        foreach (integerWidths((string)file_get_contents($path)) as $line) {
            $t->check(
                substr($path, strlen($src)) . ":$line has a fixed width",
                false
            );
        }
    }
    $t->check("src/$folder has PHP files", $read > 0);
}

$t->finish();
