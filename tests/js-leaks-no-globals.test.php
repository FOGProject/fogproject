<?php
/**
 * No FOG script assigns a name that it does not declare.
 *
 * FOG changes pages without a reload, so such a name stays in the tab. The
 * Versions & Updates page did it with URL, which replaced the browser's own
 * URL. After that no link of the menu worked until a reload, and a DataTables
 * export failed too.
 *
 * It reads the scripts as text: a line that starts with "name = " needs a
 * "var name", a ", name" or a parameter "name" somewhere in the same file.
 *
 * Usage: php tests/js-leaks-no-globals.test.php
 */
$leaks = function (string $js): array {
    // Comments and texts hold no code.
    $js = (string)preg_replace('#/\*.*?\*/|(?<![:\'"\\\\])//[^\n]*#s', '', $js);
    $found = [];
    preg_match_all('/^[ \t]*([A-Za-z_$][\w$]*)[ \t]*=(?![=>])/m', $js, $m);
    foreach (array_unique($m[1]) as $name) {
        $n = preg_quote($name, '/');
        if (!preg_match(
            '/\b(?:var|let|const|function|class)\s+' . $n . '(?![\w$])'
            . '|,\s*' . $n . '\s*(?:=(?!=)|[,;)]|\n)'
            . '|function\b[^(]*\(\s*' . $n . '\s*[,)]/',
            $js
        )) {
            $found[] = $name;
        }
    }
    return $found;
};

$fail = 0;
$check = function (string $what, bool $ok) use (&$fail) {
    if (!$ok) {
        $fail++;
        echo "FAIL $what\n";
    }
};
$check('a bare assignment is found', ['URL'] === $leaks("f(function() {\n  URL = 1;\n});\n"));
$check(
    'declared names are not',
    [] === $leaks("var a = 1,\n  b = 2;\na = 3;\nb = 4;\nfunction f(c, d) {\n  c = 1;\n  d = 2;\n}\n")
);

$dir = dirname(__DIR__) . '/packages/web/management/js/fog';
$read = 0;
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
    if ('js' !== $file->getExtension() || '.min.js' === substr($file->getFilename(), -7)) {
        continue;
    }
    $read++;
    $names = $leaks((string)file_get_contents($file->getPathname()));
    $check(
        substr($file->getPathname(), strlen($dir) + 1) . ' assigns without a declaration: ' . implode(', ', $names),
        [] === $names
    );
}
$check("only $read scripts were read", $read > 50);
echo $fail ? "$fail failed\n" : "ok  $read scripts leak no global\n";
exit($fail ? 1 : 0);
