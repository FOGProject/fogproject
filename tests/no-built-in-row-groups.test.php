<?php
/**
 * No list of FOG has a built-in row group (#4302).
 *
 * registerTable() gives a table with the option `rowGroup` pages always, so
 * such a list does not follow FOG_TABLE_SCROLL_MODE. The one exception is
 * Agent Activity: the groups that open and close are that page.
 *
 * This reads every page script, takes the comments out, and refuses the
 * option anywhere else.
 *
 * Usage: php tests/no-built-in-row-groups.test.php [path/to/repo]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$scripts = $root . '/packages/web/management/js/fog';
$grouped = 'agentactivity/fog.agentactivity.list.js';

/**
 * The lines of a script that pass the option `rowGroup`.
 *
 * Strings and regular expressions are matched first, so that a `//` or a
 * `/*` inside one does not start a comment.
 *
 * @param string $source the script
 *
 * @return array the line numbers
 */
function rowGroupLines(string $source): array
{
    $code = preg_replace_callback(
        '~"(?:\\\\.|[^"\\\\\n])*"'
        . "|'(?:\\\\.|[^'\\\\\n])*'"
        . '|`(?:\\\\.|[^`\\\\])*`'
        . '|(?<=[(,=:\[!&|?{};])[ \t]*/(?![*/])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*\]|[^/\\\\\[\n])+/'
        . '|//[^\n]*'
        . '|/\*.*?\*/~s',
        static function (array $match): string {
            return in_array(substr($match[0], 0, 2), ['//', '/*'], true)
                ? str_repeat("\n", substr_count($match[0], "\n"))
                : $match[0];
        },
        $source
    );
    if (null === $code) {
        throw new \RuntimeException('cannot read the script: ' . preg_last_error());
    }
    preg_match_all('/\browGroup\b[\'"]?\s*:/', $code, $matches, PREG_OFFSET_CAPTURE);
    return array_map(
        static function (array $match) use ($code): int {
            return substr_count($code, "\n", 0, $match[1]) + 1;
        },
        $matches[0]
    );
}

$failures = [];

// The reader itself: [script, lines].
$samples = [
    'an option' => ["a({\n  rowGroup: {dataSrc: 'x'}\n});", [2]],
    'a quoted option' => ['a({"rowGroup" : 1});', [1]],
    'a line comment' => ["// rowGroup: no\na();", []],
    'a block comment' => ["/*\n * - rowGroup: no\n */\na();", []],
    'a read of the option' => ['if (!opts.rowGroup && b) {}', []],
    'an option after a URL' => ["a({url: 'https://x', rowGroup: 1});", [1]],
    'an option after a regular expression' => ["b = a.replace(/\\/*\$/, '');\nc({rowGroup: 1}); /* */", [2]]
];
foreach ($samples as $name => [$source, $want]) {
    $got = rowGroupLines($source);
    if ($want !== $got) {
        $failures[] = sprintf('%s: want lines %s, got %s', $name, json_encode($want), json_encode($got));
    }
}

$scanned = 0;
$found = [];
$files = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($scripts, \FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    $path = $file->getPathname();
    if (!$file->isFile() || '.js' !== substr($path, -3) || '.min.js' === substr($path, -7)) {
        continue;
    }
    $scanned++;
    $name = substr($path, strlen($scripts) + 1);
    foreach (rowGroupLines((string)file_get_contents($path)) as $line) {
        $found[$name][] = $line;
    }
}

// The exception also proves that the scan reaches the scripts.
if (!isset($found[$grouped])) {
    $failures[] = "$grouped passes no rowGroup: the scan does not see it, or the page lost its groups";
}
unset($found[$grouped]);
ksort($found);
foreach ($found as $name => $lines) {
    $failures[] = sprintf(
        '%s passes rowGroup on line %s: the list gets pages always, whatever FOG_TABLE_SCROLL_MODE says',
        $name,
        implode(', ', $lines)
    );
}

foreach ($failures as $failure) {
    echo "FAIL: $failure\n";
}
if ($failures) {
    exit(1);
}
echo "PASS: $scanned scripts, and only $grouped has a row group\n";
