<?php
/**
 * The 16 iPXE menu settings are edited on FOG Settings, and the seven that
 * hold more than one line keep their line breaks (#3040).
 *
 * The iPXE Menu Configuration page was retired. Its 16 settings are now only
 * on FOG Settings. Seven of them (FOG_PXE_ADVANCED and the six FOG_IPXE_*
 * color and cpair keys) hold one iPXE command or color pair per line. The
 * default input on FOG Settings is a one-line text box, and a browser strips
 * the line breaks from a text box on a post, so the next save would have joined
 * the lines into one broken command. These seven render as a <textarea>.
 *
 * What this pins:
 *
 *  - all 16 former menu keys render on FOG Settings, each as the control the
 *    old page used: a textarea for the seven, a checkbox slider or input for
 *    the three flags, a number input for the two timeouts;
 *  - the REAL settingsPost(), driven in a php-cgi child, keeps an inner "\n"
 *    in FOG_IPXE_MAIN_COLOURS, turns a checkbox value into 0 or 1, refuses a
 *    non-numeric timeout, and fires PXEMENU_POST once when a save includes
 *    one of the 16 keys;
 *  - the old URL still answers: pxemenu() redirects to FOG Settings, opened
 *    on the FOG Boot Settings category.
 *
 * The request is a GET with a body, which CSRF::requireForStateChanging() does
 * not gate: the CSRF check is not what is under test. DB-free: the harness
 * fake database answers every statement.
 *
 * Usage: php tests/settings-ipxe-multiline.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// id => [key, value] for the 16 keys the retired page held.
$ipxeRows = [
    1 => ['FOG_ADVANCED_MENU_LOGIN', '0'],
    2 => ['FOG_BOOT_EXIT_TYPE', 'sanboot'],
    3 => ['FOG_EFI_BOOT_EXIT_TYPE', 'exit'],
    4 => ['FOG_IPXE_BG_FILE', ''],
    5 => ['FOG_IPXE_HOST_CPAIRS', "0 0xff0000 0x00ff00\n1 0x0000ff"],
    6 => ['FOG_IPXE_INVALID_HOST_COLOURS', "colour --rgb 0xff0000 6\ncolour 6"],
    7 => ['FOG_IPXE_MAIN_COLOURS', ''],
    8 => ['FOG_IPXE_MAIN_CPAIRS', "cpair --foreground 7 1\ncpair 2"],
    9 => ['FOG_IPXE_MAIN_FALLBACK_CPAIRS', "cpair --foreground 7 2\ncpair 3"],
    10 => ['FOG_IPXE_VALID_HOST_COLOURS', "colour --rgb 0x00ff00 6\ncolour 7"],
    11 => ['FOG_KEY_SEQUENCE', '1'],
    12 => ['FOG_NO_MENU', '0'],
    13 => ['FOG_PXE_ADVANCED', "set a 1\nset b 2"],
    14 => ['FOG_PXE_HIDDENMENU_TIMEOUT', '3'],
    15 => ['FOG_PXE_MENU_HIDDEN', '0'],
    16 => ['FOG_PXE_MENU_TIMEOUT', '3'],
    // A setting the retired page never owned. The settings page does own it.
    17 => ['FOG_DEBUG_SSH_KEYS', ''],
];
$multiline = [
    'FOG_PXE_ADVANCED',
    'FOG_IPXE_MAIN_COLOURS',
    'FOG_IPXE_MAIN_CPAIRS',
    'FOG_IPXE_MAIN_FALLBACK_CPAIRS',
    'FOG_IPXE_VALID_HOST_COLOURS',
    'FOG_IPXE_INVALID_HOST_COLOURS',
    'FOG_IPXE_HOST_CPAIRS',
];

foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if ('--child' === $arg) {
        $_GET['child'] = '1';
    }
}
if (isset($_GET['child'])) {
    FogTestHarness::boot('settings-ipxe-multiline-child');
    $db = FogTestHarness::fakeDb();
    $admin = (new User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    // Records each event settingsPost() fires, so the parent can see whether
    // PXEMENU_POST still reaches a plugin.
    $events = new class extends \FOG\Base\HookManager {
        public $seen = [];
        public function __construct()
        {
        }
        public function processEvent($event, $arguments = [])
        {
            $this->seen[] = $event;
        }
    };
    FogTestHarness::setStatic('FOGBase', 'HookManager', $events);
    $writes = [];
    $db->responder = function ($sql, $params) use ($ipxeRows, &$writes) {
        $flat = preg_replace('/\s+/', ' ', trim($sql));
        if (preg_match('/^(INSERT|UPDATE|REPLACE)/i', $flat)
            && false !== strpos($flat, '`globalSettings`')
        ) {
            $writes[] = json_encode($params);
            return null;
        }
        if (0 !== stripos($flat, 'SELECT') || false === strpos($flat, '`globalSettings`')) {
            return null;
        }
        // A lookup by name or id, whichever the caller asked.
        $want = [];
        foreach ((array)$params as $p) {
            foreach ((array)$p as $v) {
                $want[] = (string)$v;
            }
        }
        $hits = [];
        foreach ($ipxeRows as $id => $row) {
            if (in_array((string)$id, $want, true) || in_array($row[0], $want, true)) {
                $hits[] = [
                    'settingID' => $id,
                    'settingKey' => $row[0],
                    'settingDesc' => 'd',
                    'settingValue' => $row[1],
                    'settingCategory' => 'c',
                ];
            }
        }
        if (false !== stripos($flat, '`globalSettings`.*')) {
            return $hits ? $hits[0] : null;
        }
        if (0 === stripos($flat, 'SELECT `settingID` FROM')) {
            return array_map(function ($r) {
                return ['settingID' => $r['settingID']];
            }, $hits);
        }
        return $hits;
    };
    register_shutdown_function(function () use (&$writes, $events) {
        // A leading newline: the handler's JSON body has none.
        echo "\nEVENTS " . implode(',', $events->seen) . "\n";
        echo "WRITES " . count($writes) . ' ' . implode(' ;; ', $writes) . "\n";
    });
    $page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
        ->newInstanceWithoutConstructor();
    $page->settingsPost();
    exit;
}

/**
 * The php-cgi binary, or false when there is not one.
 *
 * @return string|false
 */
function ipxeCgiBinary()
{
    $found = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    return ('' !== $found && is_executable($found)) ? $found : false;
}

/**
 * Run settingsPost() in a child with a request body.
 *
 * @param string $body the form-encoded body
 *
 * @return string the child's output: the WRITES line and the JSON body
 */
function ipxeChild($body)
{
    $bin = ipxeCgiBinary();
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'child=1',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ipxeml-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (false === strpos($out, 'WRITES ')) {
        return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
    }
    return $out;
}

/**
 * How many times the child's settingsPost() fired PXEMENU_POST, read from
 * its EVENTS line; -1 when there is no EVENTS line.
 *
 * @param string $out the child's output
 *
 * @return int
 */
function pxemenuEvents($out)
{
    if (!preg_match('/^EVENTS (.*)$/m', $out, $m)) {
        return -1;
    }
    return count(array_keys(explode(',', $m[1]), 'PXEMENU_POST', true));
}

FogTestHarness::boot('settings-ipxe-multiline');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

// ---- Render: the real FOG Settings renderer -------------------------------
$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$db->responder = function ($sql) use ($ipxeRows) {
    if (false === strpos($sql, 'settingCategory')) {
        return null;
    }
    $out = [];
    foreach ($ipxeRows as $id => $row) {
        $out[] = [
            'settingID' => $id,
            'settingKey' => $row[0],
            'settingDesc' => 'test',
            'settingValue' => $row[1],
            'settingCategory' => 'iPXE',
        ];
    }
    return $out;
};
$page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
    ->newInstanceWithoutConstructor();
$render = new \ReflectionMethod($page, '_renderSettings');
$render->setAccessible(true);
$html = (string)$render->invoke($page);
$db->responder = null;

foreach ($ipxeRows as $id => $row) {
    $key = $row[0];
    if ('FOG_DEBUG_SSH_KEYS' === $key) {
        continue;
    }
    $t->check(
        "FOG Settings renders $key",
        1 === preg_match('#<(input|textarea|select)[^>]*\bid="' . preg_quote($key, '#') . '"#', $html)
    );
}
foreach ($multiline as $key) {
    $t->check(
        "$key renders as a <textarea>",
        1 === preg_match('#<textarea[^>]*\bid="' . preg_quote($key, '#') . '"#', $html)
    );
}
// The value of a textarea keeps its line breaks.
$t->check(
    'FOG_PXE_ADVANCED shows both of its lines in the textarea',
    1 === preg_match('#<textarea[^>]*\bid="FOG_PXE_ADVANCED"[^>]*>([^<]*)</textarea>#', $html, $m)
        && 2 === count(explode("\n", trim(html_entity_decode($m[1]))))
);
foreach (['FOG_ADVANCED_MENU_LOGIN', 'FOG_NO_MENU', 'FOG_PXE_MENU_HIDDEN'] as $key) {
    $t->check(
        "$key is not a textarea",
        1 !== preg_match('#<textarea[^>]*\bid="' . preg_quote($key, '#') . '"#', $html)
    );
}
foreach (['FOG_PXE_MENU_TIMEOUT', 'FOG_PXE_HIDDENMENU_TIMEOUT'] as $key) {
    $t->check(
        "$key is a number input",
        1 === preg_match('#<input[^>]*type="number"[^>]*\bid="' . preg_quote($key, '#') . '"#', $html)
            || 1 === preg_match('#<input[^>]*\bid="' . preg_quote($key, '#') . '"[^>]*type="number"#', $html)
    );
}

// ---- The old URL is a redirect --------------------------------------------
$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php'
);
$body = substr($src, (int)strpos($src, 'public function pxemenu()'));
$body = substr($body, 0, (int)strpos($body, "\n    }\n") + 7);
$t->check(
    'pxemenu() redirects to FOG Settings',
    false !== strpos($body, "self::redirect('?node=about&sub=settings&cat=FOG+Boot+Settings');")
);
$t->check(
    'the pxemenuPost and getIpxeList handlers are gone',
    false === strpos($src, 'function pxemenuPost(')
        && false === strpos($src, 'function getIpxeList(')
);
// The redirect's ?cat= is read by the settings page script.
$settingsJs = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/management/js/fog/about/fog.about.settings.js'
);
$t->check(
    'fog.about.settings.js opens the category named by ?cat=',
    false !== strpos($settingsJs, "showCategory(\$_GET['cat'] || null);")
);

// ---- The real settingsPost() ----------------------------------------------
if (false === ipxeCgiBinary()) {
    // run-all.sh prints "ok" for any exit 0, so a skip in CI would read as a
    // pass. CI must have php-cgi; only a local box without it may skip.
    if (false !== getenv('GITHUB_ACTIONS')) {
        fwrite(STDERR, "FAIL: no php-cgi binary in CI; settingsPost() cannot be driven\n");
        exit(1);
    }
    echo "SKIP: no php-cgi binary; settingsPost() cannot be driven\n";
    $t->finish();
    exit(0);
}

// An inner newline survives: the posted value is "cpair 1", a newline,
// "cpair 2".
$out = ipxeChild('7=' . rawurlencode("cpair 1\ncpair 2"));
$t->check(
    "settingsPost keeps an inner newline in FOG_IPXE_MAIN_COLOURS (got: $out)",
    false !== strpos($out, 'cpair 1\ncpair 2')
);
// A flag is stored as 0 or 1.
$out = ipxeChild('12=7');
$t->check("a checkbox value 7 is stored as 1 (got: $out)", false !== strpos($out, '"name_0":"FOG_NO_MENU","value_0":1,'));
// A timeout must be numeric.
$out = ipxeChild('16=abc');
$t->check(
    "a non-numeric menu timeout is refused and writes nothing (got: $out)",
    false !== strpos($out, 'FOG_PXE_MENU_TIMEOUT value must be numeric') && false !== strpos($out, 'WRITES 0')
);
// A numeric timeout is stored.
$out = ipxeChild('16=5');
$t->check("a numeric menu timeout is stored (got: $out)", false !== strpos($out, '"name_0":"FOG_PXE_MENU_TIMEOUT","value_0":"5"'));
// A save that includes a former menu setting fires PXEMENU_POST once, so a
// plugin that listened for the retired page's save still hears it.
$t->check("a menu setting's save fires PXEMENU_POST once (got: $out)", 1 === pxemenuEvents($out));
// A save of only other settings does not.
$out = ipxeChild('17=');
$t->check("a save without a menu setting does not fire PXEMENU_POST (got: $out)", 0 === pxemenuEvents($out));
// Two menu settings in one save still fire it once.
$out = ipxeChild('12=1&16=4');
$t->check("two menu settings in one save fire PXEMENU_POST once (got: $out)", 1 === pxemenuEvents($out));

$t->finish();
