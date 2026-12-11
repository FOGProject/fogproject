<?php
/**
 * FOGConfigurationPage::pxemenuPost() writes only the settings its form owns.
 *
 * The iPXE menu form posts each field under its SETTING ID, not its name, and
 * the handler used to save whatever setting the id named. A post of
 * `<id of FOG_DEBUG_SSH_KEYS>=x` therefore wrote the root SSH keys with no
 * validation and no audit row (#2193). The handler now skips any setting that
 * is not in its own list.
 *
 * This drives the REAL pxemenuPost() in a php-cgi child, because the handler
 * reads php://input and ends in exit. The child reports the globalSettings
 * writes it saw (as the fake database's responder logs them); the parent owns
 * the verdict. The request is a GET with a body, which CSRF::requireForStateChanging()
 * does not gate: the CSRF check is not what is under test.
 *
 * DB-free: the harness fake database answers every statement.
 *
 * Usage: php tests/pxemenu-post-owns-its-settings.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

// The settings the child's fake table holds: id => [name, value].
$pxeRows = [
    7 => ['FOG_DEBUG_SSH_KEYS', ''],
    9 => ['FOG_PXE_MENU_TIMEOUT', '3'],
];

foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if ('--child' === $arg) {
        $_GET['child'] = '1';
    }
}
if (isset($_GET['child'])) {
    FogTestHarness::boot('pxemenu-post-child');
    $db = FogTestHarness::fakeDb();
    $admin = (new User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $writes = [];
    $db->responder = function ($sql, $params) use ($pxeRows, &$writes) {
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
        foreach ($pxeRows as $id => $row) {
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
    register_shutdown_function(function () use (&$writes) {
        // A leading newline: the handler's JSON body has none.
        echo "\nWRITES " . count($writes) . ' ' . implode(' ;; ', $writes) . "\n";
    });
    $page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
        ->newInstanceWithoutConstructor();
    $page->pxemenuPost();
    exit;
}

/**
 * The php-cgi binary, or false when there is not one.
 *
 * @return string|false
 */
function pxeCgiBinary()
{
    $found = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    return ('' !== $found && is_executable($found)) ? $found : false;
}

/**
 * Run pxemenuPost() in a child with a request body.
 *
 * @param string $body the form-encoded body
 *
 * @return string the child's WRITES line, or the output when there is none
 */
function pxeChild($body)
{
    $bin = pxeCgiBinary();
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
    $errFile = tempnam(sys_get_temp_dir(), 'pmpos-err-');
    $proc = proc_open(
        [$bin, '-q'],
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
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (0 === strpos($line, 'WRITES ')) {
            return $line;
        }
    }
    return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
}

FogTestHarness::boot('pxemenu-post');
FogTestHarness::fakeDb();
$t = new FogChecks();

if (false === pxeCgiBinary()) {
    // run-all.sh prints "ok" for any exit 0, so a skip in CI would read as a
    // pass. CI must have php-cgi; only a local box without it may skip.
    if (false !== getenv('GITHUB_ACTIONS')) {
        fwrite(STDERR, "FAIL: no php-cgi binary in CI; pxemenuPost() cannot be driven\n");
        exit(1);
    }
    echo "SKIP: no php-cgi binary; pxemenuPost() cannot be driven\n";
    exit(0);
}

// The form's own shape: field name = setting id.
$line = pxeChild('7=x&9=5');
$t->check("a post by id writes the listed setting (got: $line)", false !== strpos($line, 'FOG_PXE_MENU_TIMEOUT'));
$t->check("a post by id does NOT write FOG_DEBUG_SSH_KEYS (got: $line)", false === strpos($line, 'FOG_DEBUG_SSH_KEYS'));
$t->check("only one row is written (got: $line)", 0 === strpos($line, 'WRITES 1 '));

$line = pxeChild('7=x');
$t->check("a post of only the key row writes nothing (got: $line)", 0 === strpos($line, 'WRITES 0'));

// A name-keyed post still works for a listed setting: _settingIdFor() maps it.
$line = pxeChild('FOG_PXE_MENU_TIMEOUT=5');
$t->check("a post by name writes the listed setting (got: $line)", 0 === strpos($line, 'WRITES 1 ') && false !== strpos($line, 'FOG_PXE_MENU_TIMEOUT'));
$line = pxeChild('FOG_DEBUG_SSH_KEYS=x');
$t->check("a post by name of the key setting writes nothing (got: $line)", 0 === strpos($line, 'WRITES 0'));

$t->finish();
