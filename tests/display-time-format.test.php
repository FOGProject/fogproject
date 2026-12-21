<?php
/**
 * One date and time format, a global default and a per-user override (#3154).
 *
 * Every display site writes a date through FOGBase::displayFormat(), so the
 * viewer's choice reaches them all. Inputs, log files, filters, and values
 * written to the database keep their machine format: this test pins the
 * display sites it knows about, and the preset table that feeds them.
 *
 * Standalone, no database. The sources are read as text.
 *
 * Usage: php tests/display-time-format.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/route-source.php';

$root = dirname(__DIR__);
$web = $root . '/packages/web';
$fails = [];

/**
 * A source file with its comments removed, so a needle can only be satisfied
 * by code: PHP through the tokenizer, JS by a plain comment strip.
 *
 * @param string $path the file
 *
 * @return string
 */
function tfRead($path)
{
    $src = file_get_contents($path);
    if (false === $src) {
        fwrite(STDERR, "cannot read $path\n");
        exit(1);
    }
    if ('php' === pathinfo($path, PATHINFO_EXTENSION)) {
        $out = '';
        foreach (token_get_all($src) as $tok) {
            if (is_array($tok)) {
                if (T_COMMENT === $tok[0] || T_DOC_COMMENT === $tok[0]) {
                    continue;
                }
                $out .= $tok[1];
            } else {
                $out .= $tok;
            }
        }

        return $out;
    }

    return preg_replace(
        ['#/\*.*?\*/#s', '#(?<![:\'"])//[^\n]*#'],
        '',
        $src
    );
}

/**
 * Every PHP file under a directory.
 *
 * @param string $dir the directory
 *
 * @return array paths
 */
function tfPhpFiles($dir)
{
    $out = [];
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if ('php' === $f->getExtension()
            && false === strpos($f->getPathname(), '/languages/')
            && false === strpos($f->getPathname(), '/lib/plugins/')
        ) {
            $out[] = $f->getPathname();
        }
    }
    sort($out);

    return $out;
}

$base = tfRead($web . '/src/Base/FOGBase.php');

// ---- the preset table, parsed out of FOGBase::TIME_FORMATS -----------------
$presets = [];
if (preg_match('#const TIME_FORMATS = \[(.*?)\n    \];#s', $base, $m)) {
    preg_match_all(
        "#'([a-z0-9-]+)' => \['([^']+)', '([^']+)', '([^']+)'\]#",
        $m[1],
        $rows,
        PREG_SET_ORDER
    );
    foreach ($rows as $r) {
        $presets[$r[1]] = [$r[2], $r[3], $r[4]];
    }
}
$presetKeys = array_keys($presets);
sort($presetKeys);
$expectedKeys = ['dmy', 'dmy-dot', 'iso', 'iso12', 'mdy12'];
if ($presetKeys !== $expectedKeys) {
    $fails[] = 'TIME_FORMATS keys are ' . implode(',', $presetKeys)
        . ', expected ' . implode(',', $expectedKeys);
}

// Each preset formats a fixed instant to its documented example.
$when = new \DateTime('2026-12-19 17:44:16', new \DateTimeZone('America/Chicago'));
$examples = [
    'iso' => '2026-12-19 17:44:16 CST',
    'iso12' => '2026-12-19 5:44:16 PM CST',
    'dmy' => '19/12/2026 17:44:16 CST',
    'dmy-dot' => '19.12.2026 17:44:16 CST',
    'mdy12' => '12/19/2026 5:44:16 PM CST',
];
foreach ($examples as $key => $want) {
    if (!isset($presets[$key])) {
        continue;
    }
    $got = $when->format($presets[$key][0] . ' ' . $presets[$key][1] . ' T');
    if ($got !== $want) {
        $fails[] = "preset $key formats to '$got', expected '$want'";
    }
}

// ---- auto: English -> iso12 pieces, any other language -> iso pieces -------
if (!preg_match(
    '#function resolveTimeFormat\(\$key\)(.*?)\n    \}\n#s',
    $base,
    $m
)) {
    $fails[] = 'resolveTimeFormat() not found';
} else {
    $body = $m[1];
    // The language goes through Initiator::language()'s own mapping, so an
    // empty or unknown FOG_DEFAULT_LOCALE is English here as in the UI.
    if (false === strpos($body, "'en' === \\Initiator::languageCode(\$lang) ? 'iso12' : 'iso'")) {
        $fails[] = 'resolveTimeFormat() must map English to iso12 and the rest to iso';
    }
    if (false === strpos($body, "\$_SESSION['FOG_LANG']")
        || false === strpos($body, "getSetting('FOG_DEFAULT_LOCALE')")
    ) {
        $fails[] = 'resolveTimeFormat() must follow FOG_LANG, then FOG_DEFAULT_LOCALE';
    }
}
// languageCode() is the mapping language() applies: itself when offered, else en.
$init = tfRead($web . '/commons/init.php');
if (!preg_match('#function languageCode\(string \$lang\): string\s*\{\s*return array_key_exists\(\$lang, self::LANGUAGES\) \? \$lang : \'en\';#', $init)
    || false === strpos($init, '$lang = self::languageCode($lang);')
) {
    $fails[] = 'Initiator::language() must apply languageCode()';
}
if (!preg_match("#function defaultTimeFormat\(\)(.*?)\n    \}\n#s", $base, $m)
    || false === strpos($m[1], "return self::TIME_FORMAT_AUTO;")
) {
    $fails[] = 'defaultTimeFormat() must fall back to auto';
}

// ---- keys agree across the table, the save check and the schema step -------
$schema = tfRead($web . '/commons/schema-named.php');
if (!preg_match("#'id' => 'gh3154-time-format'#", $schema)) {
    $fails[] = "schema step gh3154-time-format is missing";
} else {
    $step = substr($schema, strpos($schema, "'id' => 'gh3154-time-format'"));
    if (!preg_match("#'FOG_TIME_FORMAT'#", $step)
        || !preg_match("#'auto','General Settings'#", $step)
    ) {
        $fails[] = 'schema step must insert FOG_TIME_FORMAT, default auto, in General Settings';
    }
    // The description names every key as "<key> is" or "auto picks".
    preg_match("#VALUES \"\s*\. \"\('FOG_TIME_FORMAT'(.*?)Default auto#s", $step, $d);
    $desc = isset($d[1]) ? preg_replace('#"\s*\.\s*"#', '', $d[1]) : '';
    foreach (array_merge($expectedKeys, ['auto']) as $key) {
        if (!preg_match('#(^|[ ;:])' . preg_quote($key, '#') . ' (is|picks)#', $desc)) {
            $fails[] = "schema description does not name key $key";
        }
    }
}
$config = tfRead($web . '/src/Pages/FOGConfigurationPage.php');
if (!preg_match("#case 'FOG_TIME_FORMAT':\s+if \((.*?)break;#s", $config, $m)
    || false === strpos($m[1], 'self::TIME_FORMAT_AUTO !==')
    || false === strpos($m[1], 'self::TIME_FORMATS[')
) {
    $fails[] = 'FOGConfigurationPage save check must accept only TIME_FORMATS keys and auto';
}
if (!preg_match("#case 'FOG_TIME_FORMAT':\s+\\\$vals = .*?foreach \(array_keys\(self::TIME_FORMATS\)#s", $config)) {
    $fails[] = 'FOGConfigurationPage select must list every TIME_FORMATS key';
}
if (false === strpos($config, "'FOG_TIME_FORMAT' => true")) {
    $fails[] = 'FOG_TIME_FORMAT must be in the page-refresh map of FOGConfigurationPage';
}
$route = implode('', array_map('tfRead', fogRouteFiles()));
if (false === strpos($route, "'dt' => 'starttime__display'")) {
    $fails[] = 'the scheduled tasks grid must emit starttime__display';
}
if (false === strpos($route, 'self::TIME_FORMAT_PREF === $key')
    || false === strpos($route, 'self::TIME_FORMAT_AUTO !== $value')
) {
    $fails[] = 'the userpref route must refuse an unknown display.timeformat value';
}

// ---- display sites go through displayFormat() ------------------------------
$sites = [
    'src/Base/FOGBase.php' => ["displayFormat('time-short')"],
    'src/Base/FOGPageRender.php' => ["displayFormat('datetime')", "toDisplay('now')->format('Y-m-d H:i:s')"],
    'src/Base/FOGManagerController.php' => ['DISPLAY_SUFFIX', "displayFormat('datetime')"],
    'management/other/index.php' => ["displayFormat('datetime-short')", 'timeFormatSelect', 'data-fog-hour-cycle'],
    'status/logtoview.php' => ["displayFormat('datetime')"],
    'src/Boot/Registration.php' => ["displayFormat('datetime-short')"],
    'management/js/fog/datetimepicker-shim.js' => ['hourCycle', 'data-fog-hour-cycle'],
    'management/js/fog/fog.common.js' => ['fogApplyDisplayDates(', 'responsive-display', 'display.timeformat'],
];
foreach ($sites as $file => $needles) {
    $src = tfRead($web . '/' . $file);
    foreach ($needles as $needle) {
        if (false === strpos($src, $needle)) {
            $fails[] = "$file lost `$needle`";
        }
    }
}

// The scheduled-task seed is read back by viewerDate(), so it must be built in
// the viewer's zone, not the storage zone.
$render = tfRead($web . '/src/Base/FOGPageRender.php');
if (preg_match("#'scheduleSingleTime',\s*self::niceDate\(\)#", $render)) {
    $fails[] = 'scheduleSingleTime is seeded in the storage zone but read in the viewer zone';
}

// No 12-hour token literal is left in a display site: the 12-hour pieces live
// in TIME_FORMATS only. The log viewer's PARSE of the log file keeps its own.
$twelve = '#[\'"][^\'"\n]*\b[gGhH]:i(:s)? ?[aA][^\'"\n]*[\'"]#';
// The three files that may name one: the preset table, the service log file's
// own line format (a file, not a display), and the log viewer's parse of it.
$twelveAllowed = [
    'src/Base/FOGBase.php',
    'src/Service/FOGService.php',
    'status/logtoview.php',
];
foreach (['src', 'status', 'management'] as $dir) {
    foreach (tfPhpFiles($web . '/' . $dir) as $path) {
        $rel = substr($path, strlen($web) + 1);
        if (in_array($rel, $twelveAllowed, true)) {
            continue;
        }
        if (preg_match($twelve, tfRead($path), $mm)) {
            $fails[] = "$rel holds a 12-hour format literal: " . $mm[0];
        }
    }
}
$logview = tfRead($web . '/status/logtoview.php');
// Only the parse (createFromFormat) may name the log file's 12-hour format.
if (preg_match("#->format\('[^']*g:i#", $logview)) {
    $fails[] = 'status/logtoview.php formats its output with a literal 12-hour pattern';
}

// ---- the grid cell DATA stays the machine string ---------------------------
$manager = tfRead($web . '/src/Base/FOGManagerController.php');
if (!preg_match("#\\\$row\[\\\$key\] = self::toDisplayStored\(\s*\(string\)\\\$row\[\\\$key\],\s*\\\$isDatetime\s*\)->format\('Y-m-d H:i:s'\);#", $manager)) {
    $fails[] = 'displayDates() must keep the cell data as Y-m-d H:i:s (sort, filter, export)';
}

if ($fails) {
    echo "FAIL\n - " . implode("\n - ", $fails) . "\n";
    exit(1);
}
echo "PASS display-time-format\n";
exit(0);
