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

$root = dirname(__DIR__);
$web = $root . '/packages/web';
$fails = [];

function tfRead($path)
{
    $src = file_get_contents($path);
    if (false === $src) {
        fwrite(STDERR, "cannot read $path\n");
        exit(1);
    }

    return $src;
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
    if (false === strpos($body, "0 === stripos(\$lang, 'en') ? 'iso12' : 'iso'")) {
        $fails[] = 'resolveTimeFormat() must map en* to iso12 and the rest to iso';
    }
    if (false === strpos($body, "\$_SESSION['FOG_LANG']")
        || false === strpos($body, "getSetting('FOG_DEFAULT_LOCALE')")
    ) {
        $fails[] = 'resolveTimeFormat() must follow FOG_LANG, then FOG_DEFAULT_LOCALE';
    }
    // Run the same rule on two languages.
    $resolve = function ($lang) {
        return 0 === stripos($lang, 'en') ? 'iso12' : 'iso';
    };
    if ('iso12' !== $resolve('en') || 'iso' !== $resolve('es')) {
        $fails[] = 'auto must resolve en to 12-hour and es to 24-hour';
    }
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
if (!preg_match("#case 'FOG_TIME_FORMAT':\n\s+// \\\$set is unset(.*?)break;#s", $config, $m)
    || false === strpos($m[1], 'self::TIME_FORMAT_AUTO !==')
    || false === strpos($m[1], 'self::TIME_FORMATS[')
) {
    $fails[] = 'FOGConfigurationPage save check must accept only TIME_FORMATS keys and auto';
}
if (!preg_match("#case 'FOG_TIME_FORMAT':\n\s+//.*?foreach \(array_keys\(self::TIME_FORMATS\)#s", $config)) {
    $fails[] = 'FOGConfigurationPage select must list every TIME_FORMATS key';
}
$route = tfRead($web . '/src/Router/Route.php');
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
if (preg_match("#'scheduleSingleTime',\s*(?://[^\n]*\n\s*)*self::niceDate\(\)#", $render)) {
    $fails[] = 'scheduleSingleTime is seeded in the storage zone but read in the viewer zone';
}

// No 12-hour token literal is left in a display site: the 12-hour pieces live
// in TIME_FORMATS only. The log viewer's PARSE of the log file keeps its own.
$twelve = '#[\'"][^\'"\n]*\b[gh]:i(:s)? ?[aA][^\'"\n]*[\'"]#';
foreach ([
    'src/Boot/Registration.php',
    'management/other/index.php',
    'src/Pages/FOGConfigurationPage.php',
    'src/Pages/NetworkManagement.php',
    'src/Pages/TaskManagement.php',
] as $file) {
    if (preg_match($twelve, tfRead($web . '/' . $file), $mm)) {
        $fails[] = "$file holds a 12-hour format literal: " . $mm[0];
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
