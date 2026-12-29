<?php
/**
 * Each list follows the view mode of the server, FOG_TABLE_SCROLL_MODE (#4299).
 *
 * registerTable() gives a list pages in every mode when its options have
 * `paging: true`, or `scroller: false` with `serverSide: true`. This reads
 * every script under management/js/fog, and each object of options in it that
 * has `paging: true` or `scroller: false`. No such object may do either.
 *
 * Not covered: options that a script puts together from more than one object,
 * and a grouped list (rowGroup), which always has pages.
 *
 * Usage: php tests/lists-follow-the-view-mode.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */
$dir = dirname(__DIR__) . '/packages/web/management/js/fog';
$failures = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures) {
    echo ($ok ? 'ok: ' : 'FAIL: ') . $name . ($ok || '' === $detail ? '' : "\n      " . $detail) . "\n";
    $failures += $ok ? 0 : 1;
};

/**
 * The script with each comment, text and regular expression blanked out. The
 * length and the lines stay, so a position is also a position in the script.
 */
$blank = static function (string $js): string {
    $pattern = '~
        /\*.*?\*/ | //[^\n]*
        | "(?:\\\\.|[^"\\\\\n])*" | \'(?:\\\\.|[^\'\\\\\n])*\' | `(?:\\\\.|[^`\\\\])*`
        # A slash starts a regular expression only where no value ends.
        | (?:(?<=[(,=:\[!&|?{};+\n]) | (?<=[(,=:\[!&|?{};+]\ ) | (?<=return\ ))
          /(?![*/])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*\]|[^/\\\\\[\n])+/[a-z]*
    ~xs';
    $out = preg_replace_callback($pattern, static function (array $m): string {
        return (string)preg_replace('/[^\n]/', ' ', $m[0]);
    }, $js);
    if (null === $out) {
        throw new \RuntimeException('The pattern failed: ' . preg_last_error());
    }
    return $out;
};

/**
 * Each object that has `paging: true` or `scroller: false` as a key of its
 * own: its line, its own keys as text, and the code before it on its line.
 */
$objects = static function (string $js) use ($blank): array {
    $code = $blank($js);
    preg_match_all('/\b(?:paging\s*:\s*true|scroller\s*:\s*false)\b/', $code, $found, PREG_OFFSET_CAPTURE);
    $out = [];
    foreach ($found[0] as $match) {
        for ($start = $match[1], $depth = 1; $start > 0 && $depth > 0;) {
            $char = $code[--$start];
            $depth += '}' === $char ? 1 : ('{' === $char ? -1 : 0);
        }
        if (isset($out[$start])) {
            continue;
        }
        $own = '';
        for ($i = $start + 1, $depth = 1, $end = strlen($code); $i < $end && $depth > 0; $i++) {
            $depth += '{' === $code[$i] ? 1 : ('}' === $code[$i] ? -1 : 0);
            $own .= 1 === $depth ? $code[$i] : ' ';
        }
        $lineStart = (int)strrpos(substr($code, 0, $start), "\n");
        $out[$start] = [
            'line' => substr_count($code, "\n", 0, $start) + 1,
            'own' => $own,
            'before' => trim(substr($code, $lineStart, $start - $lineStart))
        ];
    }
    return array_values($out);
};

/** Whether a list with these options has pages in every mode. */
$alwaysPaged = static function (array $object): bool {
    return 1 === preg_match('/\bpaging\s*:\s*true\b/', $object['own'])
        || (1 === preg_match('/\bscroller\s*:\s*false\b/', $object['own'])
            && 1 === preg_match('/\bserverSide\s*:\s*true\b/', $object['own']));
};

// ------------------------------------------------------- the reader by itself
$verdicts = static function (string $js) use ($objects, $alwaysPaged): array {
    return array_map($alwaysPaged, $objects($js));
};
$check('paging: true is found', [true] === $verdicts('t.registerTable(null, {order: [], paging: true});'));
$check(
    'scroller: false counts only with serverSide: true',
    [true, false, false] === $verdicts(
        "a({scroller: false,\n ajax: {url: 'x}'}, serverSide: true});\n"
        . 'b({scroller: false, serverSide: false}); c({scroller: false});'
    )
);
$check(
    'a key of an object inside the options does not count',
    [false] === $verdicts('a({scroller: false, ajax: {serverSide: true}});')
);
$check(
    'a comment and a text do not count',
    [] === $verdicts("// {paging: true}\n/* {paging: true} */ a('{paging: true}'); b(/[/'\"{]/); c(/\\/{/);")
);
$check(
    'an address in a text does not start a comment',
    [true] === $verdicts("a({url: 'https://fog.example/', paging: true});")
);

// --------------------------------------------------------------- the scripts
$bad = [];
$defaults = 0;
$grid = false;
$read = 0;
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $name = substr($file->getPathname(), strlen($dir) + 1);
    if ('.js' !== substr($name, -3) || '.min.js' === substr($name, -7)) {
        continue;
    }
    $js = (string)file_get_contents($file->getPathname());
    foreach ($objects($js) as $object) {
        // The defaults of registerTable() itself.
        if ('fog.common.js' === $name && 'var defaults =' === $object['before']) {
            $defaults++;
            continue;
        }
        $read++;
        if ($alwaysPaged($object)) {
            $bad[] = $name . ':' . $object['line'];
        }
    }
    // The lists of the Overview panes. Their options may have neither key, so
    // the reader above lists them only when they break the rule.
    if ('fog.overview.js' === $name) {
        $grid = 1 === preg_match('/registerGrid = function\([^)]*\) \{(.*?)\n    \};/s', $blank($js), $body)
            && 1 === preg_match('/\bserverSide\s*:\s*true\b/', $body[1])
            && 0 === preg_match('/\bpaging\s*:\s*true\b|\bscroller\s*:\s*false\b/', $body[1]);
    }
}
sort($bad);
$check('the defaults object of registerTable() is found, one time', 1 === $defaults, (string)$defaults);
$check('the reader finds lists with scroller: false', $read > 5, (string)$read);
$check('$.fogOverview.registerGrid() follows the view mode', $grid);
$check('no list has pages in every mode', [] === $bad, implode(', ', $bad));

exit($failures > 0 ? 1 : 0);
