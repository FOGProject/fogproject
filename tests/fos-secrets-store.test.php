<?php
/**
 * The FOS secret store keeps a value write-only (#2607).
 *
 * THE RISK. A saved secret that any page, list, export or API route returns
 * is a secret that every holder of that read permission can take. The value
 * has one reader, service/fossecrets.php, and the tests in
 * tests/fos-secrets-endpoint-cgi.test.php pin that endpoint.
 *
 * WHAT THIS PINS:
 *
 *   - the model: the name pattern; seal() and open() round-trip every byte
 *     (NUL, newline, white space at both ends); the stored text is not the
 *     value and not its base64; with no key nothing is sealed; a wrong key
 *     opens nothing;
 *   - the REST decision: fossecret is not in Route::$validClasses, so no
 *     generic CRUD route and no OpenAPI path exists for it, and its value
 *     field is in the always-stripped set the audit trail reads too;
 *   - the page, each method run in a child process (a handler ends with
 *     exit) against a fake database that holds a saved value:
 *       the list JSON holds the name, who and when, and no value, and its
 *       query never selects the value column;
 *       the index page holds no value;
 *       the generic subs of FOGPage that reach an ORM page (export, the
 *       export list, the export download, import, delete, bulk delete) are
 *       declared by this page, answer 404, and send no query on the table;
 *       the page has no edit form to hold a value.
 *
 * Usage: php tests/fos-secrets-store.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Redaction;
use FOG\Items\FosSecret;
use FOG\Pages\FosSecretManagement;
use FOG\Router\OpenAPI;
use FOG\Router\Route;

// The key file lives in a directory this test owns. Before boot, so init.php's
// own default does not take the name. A child reads the directory from argv.
if (isset($argv[1]) && 'child' === $argv[1]) {
    define('FOG_PKI_DIR', (string)$argv[2]);
} else {
    $keyRoot = sys_get_temp_dir() . '/fog-fossecret-store-' . getmypid();
    mkdir($keyRoot . '/secrets', 0700, true);
    file_put_contents(
        $keyRoot . '/secrets/bootpin.key',
        str_repeat('0123456789abcdef', 4) . "\n"
    );
    register_shutdown_function(function () use ($keyRoot) {
        @unlink($keyRoot . '/secrets/bootpin.key');
        @rmdir($keyRoot . '/secrets');
        @rmdir($keyRoot);
    });
    define('FOG_PKI_DIR', $keyRoot);
}

require __DIR__ . '/lib/fog-test-harness.php';

const FSS_MARK = "\n@@FSS ";
const FSS_PLAIN = 'hunter2-PLAIN-VALUE';

// ---------------------------------------------------------------- child mode

if (isset($argv[1]) && 'child' === $argv[1]) {
    FogTestHarness::boot('fos-secrets-store-child');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $sealed = FosSecret::seal(FSS_PLAIN);
    $queries = [];
    $db->responder = function ($sql, $params) use ($sealed, &$queries) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (false === strpos($sql, 'fosSecrets')) {
            return null;
        }
        $queries[] = $sql;
        return [
            [
                'fsID' => 1,
                'fsName' => 'SMB_PASS',
                'fsValue' => $sealed,
                'fsUser' => 'admin',
                'fsDate' => '2026-12-09 10:00:00',
            ],
        ];
    };
    // A handler ends with exit, so the marker goes out from a shutdown
    // function, after the body.
    register_shutdown_function(function () use (&$queries, $sealed) {
        $body = (string)ob_get_clean();
        echo $body . FSS_MARK . json_encode(
            [
                'status' => http_response_code(),
                'queries' => $queries,
                'sealed' => $sealed,
            ]
        ) . "\n";
    });
    ob_start();
    // The allowed sources the page reads, for the warning callout.
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        ['FOG_HOSTKEY_ALLOWED_SOURCES' => ['value' => (string)($argv[4] ?? '')]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    // The page draws its form for a user who may add or replace a secret.
    $admin = (new \FOG\Items\User())->set('id', 3)->set('name', 'admin');
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
    // A handler may end the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page = new FosSecretManagement();
    $method = (string)$argv[3];
    $page->{$method}();
    FogTestHarness::verdict(0);
}

/**
 * Runs one page method in a child process.
 *
 * @param string $method  the page method
 * @param string $sources the FOG_HOSTKEY_ALLOWED_SOURCES setting value
 *
 * @return array body, status, queries and the sealed text the child used
 */
function fssRun($method, $sources = '')
{
    $cmd = [PHP_BINARY, __FILE__, 'child', FOG_PKI_DIR, $method, $sources];
    $pipes = [];
    $proc = proc_open(
        $cmd,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, FSS_MARK);
    if (false === $at) {
        return ['body' => $out, 'status' => 0, 'queries' => [], 'sealed' => ''];
    }
    $meta = (array)json_decode(trim(substr($out, $at + strlen(FSS_MARK))), true);
    return [
        'body' => substr($out, 0, $at),
        'status' => (int)($meta['status'] ?? 0),
        'queries' => (array)($meta['queries'] ?? []),
        'sealed' => (string)($meta['sealed'] ?? ''),
    ];
}

FogTestHarness::boot('fos-secrets-store');
FogTestHarness::fakeDb();
$t = new FogChecks();

// --- the model ------------------------------------------------------------------
foreach (['A', 'SMB_PASS', 'A1_B2', 'A' . str_repeat('Z', 63)] as $name) {
    $t->check("the name $name is valid", FosSecret::validName($name));
}
foreach (
    [
        '', 'a', 'smb', '1A', '_A', 'A-B', 'A B', 'A.B', "A\n", "SMB\nX",
        'A' . str_repeat('Z', 64), 'É', null, 5,
    ] as $name
) {
    $t->check(
        'the name ' . json_encode($name) . ' is refused',
        !FosSecret::validName($name)
    );
}
$awkward = " lead\n\"q\" =eq\0nul trail \t\n";
foreach (
    [
        'plain text' => 'hunter2',
        'every awkward byte' => $awkward,
        'one byte' => 'x',
        'the longest value' => str_repeat('k', FosSecret::MAX_BYTES),
        'every byte value' => implode('', array_map('chr', range(0, 255))),
    ] as $what => $value
) {
    $sealed = FosSecret::seal($value);
    $t->check("seal() seals $what", is_string($sealed));
    $t->check(
        "the stored text of $what is not the value and not its base64",
        is_string($sealed)
        && false === strpos($sealed, $value)
        && false === strpos($sealed, base64_encode($value))
    );
    $t->check(
        "open() returns the exact bytes of $what",
        is_string($sealed) && $value === FosSecret::open($sealed)
    );
}
$t->check(
    'an empty value is not sealed',
    null === FosSecret::seal('')
);
$t->check(
    'a value over the cap is not sealed',
    null === FosSecret::seal(str_repeat('k', FosSecret::MAX_BYTES + 1))
);
$t->check(
    'open() refuses text that is not a sealed value',
    null === FosSecret::open('') && null === FosSecret::open('plain')
    && null === FosSecret::open('zz|zz') && null === FosSecret::open(null)
);
// A wrong key: the same ciphertext under another key file opens nothing.
$sealed = FosSecret::seal('hunter2');
file_put_contents(
    FOG_PKI_DIR . '/secrets/bootpin.key',
    str_repeat('fedcba9876543210', 4) . "\n"
);
$t->check(
    'a wrong key opens nothing',
    null === FosSecret::open($sealed)
);
// No key: nothing is sealed, so nothing is stored in the clear.
unlink(FOG_PKI_DIR . '/secrets/bootpin.key');
$t->check(
    'with no key file seal() answers null',
    null === FosSecret::seal('hunter2')
);
file_put_contents(
    FOG_PKI_DIR . '/secrets/bootpin.key',
    str_repeat('0123456789abcdef', 4) . "\n"
);
$t->check(
    'the wire line is NAME=BASE64 and one line',
    "SMB_PASS=" . base64_encode("a\nb") . "\n"
    === FosSecret::wireLine('SMB_PASS', "a\nb")
);

// --- the REST decision ----------------------------------------------------------
$t->check(
    'fossecret is not a REST class',
    !in_array('fossecret', Route::$validClasses, true)
);
$doc = json_encode(OpenAPI::document());
$t->check(
    'the OpenAPI document has no path or schema for the store',
    false === stripos((string)$doc, 'fossecret')
);
$map = Route::sensitiveFieldMap();
$t->check(
    'the value field is in the always-stripped set',
    in_array('secretValue', (array)($map['always']['fossecret'] ?? []), true)
);
$t->check(
    'the audit trail redacts the value field',
    Redaction::isSensitive('fossecret', 'secretValue')
);

// --- the page -------------------------------------------------------------------
$run = fssRun('getSecretList');
$data = (array)(json_decode($run['body'], true)['data'] ?? []);
$t->check(
    'the list JSON holds the name, the variable, who and when',
    1 === count($data)
    && 'SMB_PASS' === ($data[0]['name'] ?? '')
    && '$FOGSECRET_SMB_PASS' === ($data[0]['variable'] ?? '')
    && 'admin' === ($data[0]['user'] ?? '')
    && '2026-12-09 10:00:00' === ($data[0]['date'] ?? '')
);
$t->check(
    'the list JSON holds no value, sealed or plain',
    '' !== $run['sealed']
    && false === strpos($run['body'], FSS_PLAIN)
    && false === strpos($run['body'], $run['sealed'])
    && false === strpos($run['body'], base64_encode(FSS_PLAIN))
);
$t->check(
    'the list query never selects the value column',
    [] !== $run['queries'] && [] === array_filter(
        $run['queries'],
        function ($sql) {
            return false !== strpos($sql, 'fsValue');
        }
    )
);
$run = fssRun('index');
$t->check(
    'the index page renders the form and holds no value',
    false !== strpos($run['body'], 'id="fossecret-value"')
    && false !== strpos($run['body'], 'type="password"')
    && false === strpos($run['body'], FSS_PLAIN)
    && false === strpos($run['body'], $run['sealed'])
);
$t->check(
    'the index page value box starts empty',
    1 === preg_match('/id="fossecret-value" value=""/', $run['body'])
);
$t->check(
    'the index page has one Delete selected button, the standard one',
    1 === substr_count($run['body'], 'Delete selected')
    && 1 === substr_count($run['body'], 'id="deleteSelected"')
    && false === strpos($run['body'], 'fossecret-delete')
);
$t->check(
    'the index page carries the standard confirm modal',
    1 === substr_count($run['body'], 'id="deleteModal"')
    && 1 === substr_count($run['body'], 'id="confirmDeleteModal"')
);
$t->check(
    'with no allowed source the index page warns, linking the setting',
    false !== strpos($run['body'], 'id="fossecret-no-sources"')
    && false !== strpos($run['body'], 'alert alert-warning')
    && false !== strpos($run['body'], 'node=about&sub=settings')
    && false !== strpos($run['body'], 'FOG_HOSTKEY_ALLOWED_SOURCES</b></a> lists your imaging networks')
);
$blank = fssRun('index', '   ');
$t->check(
    'a blank allowed-source setting still warns',
    false !== strpos($blank['body'], 'id="fossecret-no-sources"')
);
$set = fssRun('index', '10.0.0.0/8');
$t->check(
    'with an allowed source set the index page shows no warning',
    false === strpos($set['body'], 'fossecret-no-sources')
    && false !== strpos($set['body'], 'id="fossecret-value"')
);
// The sidebar: one list entry named for the page, no create entry.
$menu = new \ReflectionMethod(\FOG\Base\FOGPage::class, '_buildSubMenuItems');
$menu->setAccessible(true);
$user = (new \FOG\Items\User())->set('id', 7)->set('name', 'tester');
$GLOBALS['currentUser'] = $user;
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [7 => ['fossecret.view', 'fossecret.create', 'fossecret.edit', 'fossecret.delete']]
);
$items = (array)$menu->invoke(null, 'fossecret');
// A lone list entry collapses: the node is a direct link, with no sub-entries
// such as "List All Fossecrets" or "Create New Fossecret".
$t->check(
    'the sidebar has no sub-entries, so no generated label and no create entry',
    [] === $items
);
$t->check(
    'the sidebar node is labeled FOS Secrets',
    false !== strpos(
        (string)file_get_contents(__DIR__ . '/../packages/web/src/Base/FOGPage.php'),
        "'fossecret' => [\n                _('FOS Secrets'),"
    )
    && false !== strpos(
        (string)file_get_contents(__DIR__ . '/../packages/web/src/Base/FOGPage.php'),
        "case 'fossecret':"
    )
);
$t->check(
    'the page has no edit form to hold a value',
    !method_exists(FosSecretManagement::class, 'edit')
    && !method_exists(FosSecretManagement::class, 'editPost')
);
// The generic subs of an ORM page. Each must be this page's own refusal.
foreach (
    [
        'export', 'getExportList', 'exportAll', 'import', 'importPost',
        'delete', 'deletemulti', 'adInfo', 'kernelfetch', 'initrdfetch',
        'configure', 'authorize', 'requestClientInfo', 'clearAES',
        'clearPMTasks', 'wakeEmUp', 'newPMDisplay', 'unisearch',
    ] as $method
) {
    $declared = (new \ReflectionMethod(FosSecretManagement::class, $method))
        ->getDeclaringClass()->getName();
    $t->check(
        "$method is declared by the page, not inherited",
        FosSecretManagement::class === $declared
    );
    $run = fssRun($method);
    $t->check(
        "$method answers 404, with no value and no query on the table",
        404 === $run['status']
        && false === strpos($run['body'], FSS_PLAIN)
        && false === strpos($run['body'], $run['sealed'])
        && [] === $run['queries']
    );
}

// Every other public FOGPage method is a sub a request can name. Each must be
// declared by this page, except the plain rendering helpers listed here.
$harmless = [
    '__construct', 'index', 'set', 'get', '__toString', 'render', 'process',
    'buildHeaderRow', 'buildRow', 'indexDivDisplay', 'getSpecialCrons',
    'getKernels', 'getInitrds', 'adFieldsToDisplay', 'orderBy',
];
$inherited = [];
foreach ((new \ReflectionClass(FosSecretManagement::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
    $owner = $m->getDeclaringClass()->getName();
    if ($m->isStatic() || in_array($m->getName(), $harmless, true)) {
        continue;
    }
    if (0 === strpos($owner, 'FOG\\Base\\FOGPage') || 'FOG\\Base\\FOGBase' === $owner) {
        $inherited[] = $m->getName();
    }
}
$t->check(
    'no public FOGPage sub is inherited unrefused: ' . implode(',', $inherited),
    [] === $inherited
);

$t->finish();
