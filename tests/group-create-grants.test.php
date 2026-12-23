<?php
/**
 * REST POST /group/create applies snapins, printers and modules (#2395).
 *
 * Group::addSnapin/addPrinter/addModule write their join rows at once, keyed
 * on the group id, and return early when the id is below 1. The create
 * handler used to call them before save(), so a new group had no id and the
 * grants were dropped while the create answered 200. Route::create() now
 * calls them after save().
 *
 * Pinned, each through the real Route::create() with only the database
 * faked (a php-cgi child: Route reads its body from php://input):
 *
 *   - POST /group/create with printers, snapins and modules INSERTs the
 *     join rows, and they carry the id the group INSERT returned, not 0;
 *   - a create with none of those keys writes no join row (control).
 *
 * Usage: php tests/group-create-grants.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

/** The id the fake database hands back for the group INSERT. */
const NEW_GROUP_ID = 42;

// --- child mode: one Route call --------------------------------------------

// Route reads its body from php://input, which the CLI does not fill, so the
// call runs in a php-cgi child (as group-schedule-grant-refusal does). The
// child prints one marker line and every write it ran, with its bound values.
if (isset($_GET['case'])) {
    FogTestHarness::boot('group-create-grants-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $db->nextInsertId = NEW_GROUP_ID;
    // The create's duplicate-name COUNT answers 0: no such group exists.
    $db->pdo->countValue = 0;
    $calls = [];
    $db->responder = function ($sql, $params) use (&$calls) {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        $calls[] = [$sql, $params];
        // The check that each id a body names has a row (#3392): every one
        // does here.
        if (false !== strpos($sql, 'IN (:ref_0')) {
            return array_values($params);
        }
        // The create's duplicate-name check: no group of that name exists.
        // The fake's get() turns any non-empty answer into "exists", so the
        // answer is no rows at all.
        if (false !== strpos($sql, 'AS `total`')) {
            return [];
        }
        if (false !== strpos($sql, 'FROM `groups`')) {
            return [
                'groupID' => NEW_GROUP_ID,
                'groupName' => 'lab', 'groupBuilding' => 0,
                'groupCreateBy' => '', 'groupDateTime' => '',
                'groupDesc' => '', 'groupExpectedHosts' => 0,
                'groupAutoSpeedSplit' => 0,
                'groupInit' => '', 'groupKernel' => '',
                'groupKernelArgs' => '', 'groupOrder' => '',
                'groupPrimaryDisk' => ''
            ];
        }
        return null;
    };
    // An unscoped user: the grants are not what a scope check is about here.
    $user = (new User())->set('id', 3)->set('name', 'admin');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => ['*']]
    );
    $line = 'ALLOWED';
    try {
        Route::asValue(
            function () {
                Route::create('group');
            }
        );
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    foreach ($calls as $c) {
        if (preg_match('/^(INSERT|UPDATE|DELETE)/', $c[0])) {
            echo 'WRITE ' . substr($c[0], 0, 120) . ' ' . json_encode($c[1]) . "\n";
        }
    }
    exit(0);
}

/**
 * Runs one POST /group/create in a php-cgi child.
 *
 * @param array $body the request body
 *
 * @return array [marker line, list of WRITE lines, raw output]
 */
function createGroupCall(array $body)
{
    $body = json_encode($body);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=create',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'gcg-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['SPAWN FAILED', [], ''];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $line = 'NO MARKER';
    $writes = [];
    foreach (preg_split('/\r?\n/', $out) as $row) {
        $row = trim($row);
        if (preg_match('/^(STATUS|ALLOWED|CRASH)/', $row)) {
            $line = $row;
        } elseif (0 === strpos($row, 'WRITE ')) {
            $writes[] = substr($row, 6);
        }
    }
    return [$line, $writes, $out . ' ' . $err];
}

/**
 * The writes in a list whose text contains a substring.
 *
 * @param array  $writes createGroupCall()'s write lines
 * @param string $match  a substring
 *
 * @return array the matching lines
 */
function createGroupWrites(array $writes, $match)
{
    return array_values(
        array_filter(
            $writes,
            function ($w) use ($match) {
                return false !== strpos($w, $match);
            }
        )
    );
}

/**
 * True when there is at least one write and every group id it binds is the
 * new group's.
 *
 * The bound values are the JSON tail of the write line. A grant keyed on the
 * unsaved group would bind 0 as the group id.
 *
 * @param array $rows write lines for one join table
 *
 * @return bool
 */
function carriesNewId(array $rows)
{
    if (count($rows) < 1) {
        return false;
    }
    foreach ($rows as $row) {
        $bound = json_decode(substr($row, (int)strrpos($row, ' {') + 1), true);
        if (!is_array($bound)) {
            return false;
        }
        $seen = 0;
        foreach ($bound as $name => $value) {
            if (0 === strpos((string)$name, 'groupID')) {
                ++$seen;
                if (NEW_GROUP_ID !== (int)$value) {
                    return false;
                }
            }
        }
        if (1 > $seen) {
            return false;
        }
    }
    return true;
}

FogTestHarness::boot('group-create-grants');
$t = new FogChecks();

// --- check 1: a create with grants -----------------------------------------

list($line, $writes) = createGroupCall(
    ['name' => 'lab', 'printers' => [5], 'snapins' => [6], 'modules' => [7]]
);
$t->check(
    'POST /group/create with grants is not refused',
    0 === strpos($line, 'ALLOWED')
);
$groupInsert = createGroupWrites($writes, 'INTO `groups`');
$t->check(
    'POST /group/create inserts the group',
    1 === count($groupInsert)
);
foreach ([
    'printer' => 'INTO `groupPrinterAssoc`',
    'snapin' => 'INTO `groupSnapinAssoc`',
    'module' => 'INTO `groupModuleAssoc`'
] as $what => $table) {
    $rows = createGroupWrites($writes, $table);
    $t->check(
        "POST /group/create inserts the $what join row with the new group id",
        carriesNewId($rows)
    );
}

// --- check 2: control, a create without grants ------------------------------

list(, $writes) = createGroupCall(['name' => 'lab']);
$t->check(
    'POST /group/create without grants inserts the group',
    1 === count(createGroupWrites($writes, 'INTO `groups`'))
);
$t->check(
    'POST /group/create without grants writes no printer, snapin or module row',
    0 === count(createGroupWrites($writes, 'INTO `groupPrinterAssoc`'))
    && 0 === count(createGroupWrites($writes, 'INTO `groupSnapinAssoc`'))
    && 0 === count(createGroupWrites($writes, 'INTO `groupModuleAssoc`'))
);

$t->finish();
