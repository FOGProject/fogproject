<?php
/**
 * A failed database operation must leave a trace even when nobody is signed in.
 *
 * FOGController::save() records a failure by calling FOGBase::logHistory(),
 * and logHistory() returns without doing anything unless self::$FOGUser is a
 * valid User (fogbase.class.php:2507). Nothing in packages/web/service/,
 * packages/web/lib/reg-task/ or the eight daemons ever sets one -- they are
 * matched to a HOST by MAC or token, not to a user -- so on every one of
 * those paths the failure branch runs and writes nowhere. The other two
 * candidates are no better: debug() and error() only reach a file when
 * FOG_LOG_DEBUG / FOG_LOG_ERROR are non-zero, and schema step 280 ships both
 * at '0'.
 *
 * There are two distinct defects here and this test pins both, on the write
 * path and on the read path.
 *
 * 1. NOT REPORTED. PDODB::$throwOnQueryError defaults false, so query()
 *    catches the PDOException and returns normally (pdodb.class.php:509).
 *    save() therefore never enters its own catch. For a NEW row the missing
 *    insertId() is caught by the "no valid ID was assigned" throw; for an
 *    EXISTING row -- every progress update, every task state change, every
 *    inventory write against a known host -- there is nothing to catch on,
 *    so save() logs the SUCCESS message and returns $this. `if (!$x->save())`
 *    is not merely unrecorded there, it is answered "fine".
 *
 * 2. NOT RECORDED. Even on the path that does return false, nothing is
 *    written anywhere a human can read.
 *
 * The read path has only the second defect, and it is quieter for it. There
 * is no return value to get wrong -- load() answers $this whether or not the
 * row was read, and must, or `new Host(42)` would become fatal on a database
 * blip -- so an object that could NOT be read is indistinguishable from a row
 * that genuinely holds no data. The log line is the entire fix there, which
 * is why assertion 5 matters as much as assertion 4: load()'s catch also
 * handles its ordinary control flow, and a fault log full of "Operation field
 * not set" would bury the one line worth having.
 *
 * The third assertion is TaskError::_logRow(), which discards save()'s
 * return by design -- it is the sink FOS failures land in, and there is
 * nothing above it to report to. It is driven here at its real call site
 * rather than asserted about in the abstract, so a fix that covers only the
 * callers which check a return value does not pass.
 *
 * Asserts the OUTCOME, not a spelling: "a durable record naming the failed
 * write exists" -- any file under FOG_LOG_DIR satisfies it. A fix is free to
 * choose the file.
 *
 * DB-free: uses tests/lib/fog-test-harness.php with a database that fails
 * writes exactly the way PDODB does when a statement is rejected.
 *
 * Usage: php tests/db-failure-is-recorded.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\TaskLogManager;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('db-failure');

/**
 * A database whose writes fail the way a real one does.
 *
 * PDODB::query() catches PDOException, calls debug()/error(), records the
 * message on ->error and returns $this. It rethrows only when
 * $throwOnQueryError is true, which nothing sets. insertId() then answers 0
 * because no row was inserted. That is all this reproduces.
 */
class FogWriteRejectingDb extends FogFakeDb
{
    const REJECTION = "SQLSTATE[22007]: Invalid datetime format: 1292 "
        . "Incorrect datetime value: '' for column 'taskLogCreated'";

    /** @var int how many writes were attempted */
    public $writes = 0;

    /**
     * @var bool reject SELECTs too. Off by default so the write assertions
     *           are not perturbed by the lazy loads FOGController does on
     *           the way to a save.
     */
    public $rejectReads = false;

    /** @var bool reject the information_schema column-type lookup */
    public $rejectCatalog = false;

    public function query($sql, $a = [], $params = [])
    {
        if (preg_match('/^\s*(INSERT|UPDATE|REPLACE|DELETE)\b/i', $sql)) {
            $this->writes++;
            $this->log[] = $sql;
            $this->error = self::REJECTION;
            return $this;
        }
        // Reset FIRST, the way the real PDODB::query() does: it sets
        // ->error to false at the end of every successful statement. Without
        // this the fake leaves an error set from a previous rejected query,
        // and every later assertion passes on that stale value rather than on
        // what it meant to test -- which is precisely how the check-position
        // mutations survived the first time round.
        $this->error = false;
        $isCatalog = false !== stripos($sql, 'information_schema');
        if (preg_match('/^\s*SELECT\b/i', $sql)
            // The catalog lookup is switched separately: leaving it alone
            // keeps the row-read assertions about the read they name, and
            // lets its own assertion drive it on its own.
            && ($isCatalog ? $this->rejectCatalog : $this->rejectReads)
        ) {
            $this->log[] = $sql;
            $this->error = self::REJECTION;
            return $this;
        }
        return parent::query($sql, $a, $params);
    }

    /**
     * @var bool let SELECTs through but fail the FETCH, the way PDODB does
     *           when the statement ran and reading the rows did not.
     */
    public $rejectFetch = false;

    public function fetch($mode = null, $type = '')
    {
        if ($this->rejectFetch) {
            // What PDODB::fetch() does: result false, message onto ->error
            // if nothing is there already, no exception.
            if (!$this->error) {
                $this->error = self::REJECTION;
            }
            return $this;
        }
        return parent::fetch($mode, $type);
    }

    public function insertId()
    {
        return 0;
    }
}

$db = new FogWriteRejectingDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

// The condition every machine-facing request boots into: LoadGlobals builds
// `new User(0)` because there is no session to read FOG_USER from.
$anon = new User();
$GLOBALS['currentUser'] = $anon;
FogTestHarness::setStatic('FOGBase', 'FOGUser', $anon);
if ($anon->isValid()) {
    fwrite(STDERR, "FAIL: the anonymous user is valid; this test would "
        . "pass vacuously because logHistory() would record after all\n");
    exit(1);
}

// What the installer creates (lib/common/functions.sh, "Creating FOG fault
// log directory"). Made here rather than by the harness because its ABSENCE
// is also a supported state -- a web tree updated ahead of its installer --
// and the fallback that covers it is asserted below.
$faultDir = FOG_LOG_DIR . DIRECTORY_SEPARATOR . FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faultDir, 0700, true);

// PHP's own channel is logFault()'s fallback. Pointed inside FOG_LOG_DIR so
// that a fallback still satisfies "a durable record exists" -- the assertions
// below pin the outcome, not which file -- and so the fallback does not spray
// the suite's output onto stderr.
ini_set('error_log', FOG_LOG_DIR . DIRECTORY_SEPARATOR . 'php-fallback.log');

/**
 * Every file under FOG_LOG_DIR, flattened to one string.
 *
 * @return string
 */
function fogLogContents()
{
    if (!is_dir(FOG_LOG_DIR)) {
        return '';
    }
    $out = '';
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator(
            FOG_LOG_DIR,
            \FilesystemIterator::SKIP_DOTS
        )
    );
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out .= (string) @file_get_contents($f->getPathname());
        }
    }
    return $out;
}

$failures = [];

// ---------------------------------------------------------------------
// 1. An existing row whose write was rejected must not report success.
// ---------------------------------------------------------------------
$existing = new TaskLog();
$existing->set('id', 4242)
    ->set('taskID', 7)
    ->set('text', 'save-failure existing row');
$result = $existing->save();
if (false !== $result) {
    $failures[] = 'save() on an EXISTING row answered '
        . (is_object($result) ? get_class($result) : var_export($result, true))
        . ' after the write was rejected -- a truthy answer, so every '
        . '`if (!$obj->save())` on a machine path treats a lost write as a '
        . 'completed one';
}

// ---------------------------------------------------------------------
// 2. A failed write must leave a record with no user signed in.
// ---------------------------------------------------------------------
$before = fogLogContents();
$newRow = new TaskLog();
$newRow->set('taskID', 9)->set('text', 'save-failure new row');
$newRow->save();
$after = fogLogContents();
if ($after === $before) {
    $failures[] = 'a rejected write left nothing under FOG_LOG_DIR with no '
        . 'user signed in -- logHistory() returned early, and debug()/'
        . 'error() are gated on FOG_LOG_DEBUG/FOG_LOG_ERROR, which ship at 0';
}

// ---------------------------------------------------------------------
// 3. The sink itself: TaskError::_logRow() discards save()'s return, so
//    only a fix inside the framework can cover it.
// ---------------------------------------------------------------------
$host = new Host();
$host->set('id', 11);
FogTestHarness::setStatic('FOGBase', 'Host', $host);

$task = new Task();
$task->set('id', 33)->set('stateID', 3);
// getTaskTypeText() dereferences the loaded TaskType object; the fake
// database answers lazy loads with marker strings, so it is seeded directly.
$task->set('type', (new TaskType())->set('id', 1)->set('name', 'Deploy'));

$before = fogLogContents();
$writesBefore = $db->writes;
try {
    FogTestHarness::callStatic(
        'FOG\TaskHandling\TaskError',
        '_logRow',
        [$task, TaskLog::TYPE_ERROR, 'save-failure fos report']
    );
} catch (\Throwable $e) {
    $failures[] = 'TaskError::_logRow() could not be driven: '
        . $e->getMessage();
}
if ($db->writes === $writesBefore) {
    $failures[] = 'TaskError::_logRow() attempted no write, so this '
        . 'assertion proves nothing -- has the call site changed?';
} elseif (fogLogContents() === $before) {
    $failures[] = "TaskError::_logRow()'s rejected write left no record. "
        . 'It discards save()\'s return by design -- it IS the failure sink '
        . '-- so a report of a FOS failure that cannot be stored is lost '
        . 'entirely, which is the one thing that path exists to prevent';
}

// ---------------------------------------------------------------------
// 4. A rejected SELECT must be recorded too.
//
//    The read half of the same defect, and the quieter one: a swallowed
//    SELECT hands back nothing, so an object that could not be READ is
//    indistinguishable from a row that genuinely holds no data. There is no
//    return value to get wrong here -- load() returns $this either way, and
//    must, or `new Host(42)` would become fatal -- so the log line is the
//    entire fix.
// ---------------------------------------------------------------------
$db->rejectReads = true;
$before = fogLogContents();
$reader = new TaskLog();
$reader->set('id', 8080)->load('id');
if (fogLogContents() === $before) {
    $failures[] = 'a rejected SELECT in load() left no record -- an object '
        . 'that could not be read is reported to its caller as a row with no '
        . 'data in it';
}

// loadMany() is the bulk counterpart and fails more quietly still: a
// rejected read returns an EMPTY set, which the caller reads as "none of
// those ids exist" rather than "the question was not asked".
$before = fogLogContents();
(new TaskLog())->loadMany([1, 2, 3], 'id');
if (fogLogContents() === $before) {
    $failures[] = 'a rejected SELECT in loadMany() left no record -- the '
        . 'caller cannot tell an empty result from an unasked question';
}

// The column-type lookup is the third read, and the one whose silence
// re-opens GH-1245: an unreadable catalog caches an empty type map, so
// every column on the table goes back to being untyped.
$db->rejectReads = false;
$db->rejectCatalog = true;
$before = fogLogContents();
FogTestHarness::callStatic(
    'FOG\Base\FOGController',
    '_loadPluginColumnTypes',
    ['a_plugin_table_not_in_the_manifest']
);
if (fogLogContents() === $before) {
    $failures[] = 'an unreadable information_schema left no record, so every '
        . 'column on that table is silently treated as untyped -- the GH-1245 '
        . 'bug reappearing with nothing said';
}
$db->rejectCatalog = false;
$db->rejectReads = true;

// A fetch that fails after the QUERY succeeded is the case the first cut of
// this fix missed entirely: PDODB::fetch() built an error message and
// dropped it on the floor, so the read came back empty with ->error still
// false. The checks sit after the fetch precisely so this lands.
$db->rejectReads = false;
$db->rejectFetch = true;
$before = fogLogContents();
$fetchReader = new TaskLog();
$fetchReader->set('id', 9090)->load('id');
if (fogLogContents() === $before) {
    $failures[] = 'a SELECT that ran but could not be FETCHED left no record '
        . '-- the caller sees an empty result and cannot tell it from "no '
        . 'rows", which is the same defect one layer down';
}
// loadMany() has its own fetch, with its own arguments, so it needs its own
// assertion -- driving load() alone leaves the bulk read's check position
// unpinned.
$before = fogLogContents();
(new TaskLog())->loadMany([4, 5, 6], 'id');
if (fogLogContents() === $before) {
    $failures[] = 'a bulk SELECT that ran but could not be FETCHED left no '
        . 'record -- the caller reads the empty set as "none of those ids '
        . 'exist"';
}
$db->rejectFetch = false;
$db->rejectReads = true;

// ...and the REAL PDODB::fetch(), driven directly.
//
// The fake above models a fetch() that behaves; it cannot prove the real one
// does. Pinning a symbol's USE rather than its DEFINITION is how a gate
// passes the mutation that guts the definition, so this drives the actual
// method: with no query result to read, fetch() raises internally, catches,
// and must leave the message on ->error rather than dropping it.
$realDb = (new \ReflectionClass('FOG\Db\PDODB'))->newInstanceWithoutConstructor();
$qr = new \ReflectionProperty('FOG\Db\PDODB', '_queryResult');
$qr->setAccessible(true);
$qr->setValue(null, null);
$realDb->error = false;
$realDb->fetch();
if (!$realDb->error) {
    $failures[] = 'PDODB::fetch() failed and left ->error false -- it builds '
        . 'the message and drops it, so every caller sees an empty result set '
        . 'with nothing to distinguish it from "no rows"';
}
// ...and it must not overwrite a cause already recorded. query() runs
// immediately before every fetch(), so when a fetch fails BECAUSE the query
// did, the query's message is the one worth keeping -- not "No query result,
// use query() first", which is the symptom.
$qr->setValue(null, null);
$realDb->error = 'the original cause';
$realDb->fetch();
if ('the original cause' !== $realDb->error) {
    $failures[] = 'PDODB::fetch() overwrote an error already on ->error with '
        . 'its own, so a read that failed because the QUERY failed reports '
        . 'the symptom instead of the cause';
}

// ---------------------------------------------------------------------
// 5. ...and load()'s ORDINARY control flow must stay quiet.
//
//    "Operation field not set" fires on every object built without an id,
//    which is constant traffic. If that reached the fault log, the line
//    assertion 4 pins would be buried under thousands that mean nothing.
//    This is why the fault is recorded at the error check and not in the
//    catch that handles both.
// ---------------------------------------------------------------------
$before = fogLogContents();
(new TaskLog())->load('id');
if (fogLogContents() !== $before) {
    $failures[] = 'loading an object with no id wrote a fault line -- that is '
        . "load()'s normal control flow, not a database failure, and at that "
        . 'volume it would bury the failures that matter';
}
$db->rejectReads = false;

// ---------------------------------------------------------------------
// 6. FOGManagerController::update() answered `(bool) $DB->query(...)`,
//    which is an OBJECT cast to bool -- true however the server answered.
//    The API's bulk edit is its busiest caller.
// ---------------------------------------------------------------------
$before = fogLogContents();
$mass = (new TaskLogManager())->update(
    ['id' => 1],
    'AND',
    ['text' => 'save-failure mass update']
);
if (false !== $mass) {
    $failures[] = 'FOGManagerController::update() answered ' . var_export($mass, true)
        . ' after the server rejected the UPDATE -- it returned the PDODB '
        . 'object cast to bool, so it could never report anything but true';
}
if (fogLogContents() === $before) {
    $failures[] = 'a rejected mass update left no record';
}

// exists() and distinct() are the manager's reads, and exists() gives the
// most expensive wrong answer in the class: callers use it to decide
// whether to CREATE, so an unreadable database becomes a duplicate row
// rather than an error.
$db->rejectReads = true;
$manager = new TaskLogManager();
$before = fogLogContents();
// idField is 'name' by default and taskLog has no such column; hostName is
// a real one, so the probe fails on the DATABASE rather than on the model.
$manager->exists('anything', 0, 'hostName');
if (fogLogContents() === $before) {
    $failures[] = 'a rejected existence check left no record -- it answers '
        . '"does not exist" for a read that never ran, and callers create on '
        . 'the strength of that';
}
$before = fogLogContents();
$manager->distinct('hostName');
if (fogLogContents() === $before) {
    $failures[] = 'a rejected distinct() count left no record -- it answers '
        . '0 for a read that never ran';
}
$db->rejectReads = false;

// ---------------------------------------------------------------------
// 7. With the directory the installer creates present, the fault line must
//    land THERE rather than falling back. The fallback is a safety net for
//    a web tree updated ahead of its installer, not the normal destination:
//    if it became the normal one, "what writes are failing" would stop being
//    one file the Log Viewer offers by name.
// ---------------------------------------------------------------------
$landed = glob($faultDir . DIRECTORY_SEPARATOR . '*.log');
if (!$landed) {
    $failures[] = 'nothing was written into ' . FOGBase::FAULT_LOG_SUBDIR
        . '/ even though the directory exists and is writable, so every '
        . 'fault is taking the error_log() fallback';
}

// ---------------------------------------------------------------------
// 8. A fault line must not carry the failed statement's BOUND VALUES.
//    PDODB's error text appends "\nSQL: ...\nParams: ...\nDebug: ...", and
//    Params/Debug print every bound value -- on `users` the password hash,
//    on `hosts` the client token, on `nfsGroupMembers` the storage node's
//    FTP password. That text was harmless while it only reached the
//    user-gated logHistory() and the off-by-default debug(); writing it to a
//    file on every failure turned a debugging aid into a credential leak.
//
//    Driven through the REAL FOGBase::logFault(), not a fake: the point is
//    to pin that method's DEFINITION, so gutting the redaction fails here.
// ---------------------------------------------------------------------
$secret = 'sup3rs3cr3t-ftp-p4ssw0rd';
$before = strlen(fogLogContents());
FOGBase::logFault(
    'Database save failed: Class: StorageNode, Table: nfsGroupMembers, '
    . "ID: 1, Error: Failed to query: SQLSTATE[23000]: Integrity "
    . "constraint violation\nSQL: INSERT INTO `nfsGroupMembers` "
    . "(`ngmPass`) VALUES (:ngmPass_insert)\nParams: Array ( "
    . "[:ngmPass_insert] => $secret )\nErrorInfo: Array ( )\nDebug: SQL: "
    . "[1] INSERT INTO `nfsGroupMembers` Params: 1 Key: Name: [13] "
    . ":ngmPass_insert $secret"
);
$after = fogLogContents();

if (strlen($after) <= $before) {
    $failures[] = 'logFault() recorded nothing for a PDODB-shaped message';
}
if (false !== strpos($after, $secret)) {
    $failures[] = 'the fault log contains the failed statement\'s bound '
        . 'value -- a storage node password reached a file on disk';
}
foreach (['StorageNode', 'nfsGroupMembers', 'Integrity constraint violation'] as $needle) {
    if (false === strpos($after, $needle)) {
        $failures[] = "redaction removed the cause too: '$needle' is not in "
            . 'the fault line, leaving an operator nothing to act on';
    }
}

// ---------------------------------------------------------------------
// 9. The length backstop, for a message carrying no tail to cut.
// ---------------------------------------------------------------------
$before = strlen(fogLogContents());
FOGBase::logFault('LONGFAULT ' . str_repeat('x', 10000));
$added = substr(fogLogContents(), $before);
if (strlen($added) > FOGBase::FAULT_LINE_MAX + 128) {
    $failures[] = 'a fault line of ' . strlen($added) . ' bytes was written; '
        . 'FAULT_LINE_MAX is ' . FOGBase::FAULT_LINE_MAX;
}
if (false === strpos($added, '[truncated]')) {
    $failures[] = 'an over-long fault line was cut without saying so';
}

// ---------------------------------------------------------------------
// 10. logFaultOnce() finds the line that logFault() wrote, also when a
//     value is hidden in it (#4377).
// ---------------------------------------------------------------------
$before = strlen(fogLogContents());
$repeated = "Copy waits: Duplicate entry 'TEST-ONLY' for key 'icwID'";
FOGBase::logFaultOnce($repeated);
FOGBase::logFaultOnce($repeated);
$added = substr(fogLogContents(), $before);
if (1 !== substr_count($added, "Duplicate entry '...' for key 'icwID'")) {
    $failures[] = 'logFaultOnce() must write a line with a hidden value once';
}

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . "):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}

echo "ok  rejected reads and writes are reported and recorded with no user "
    . "signed in\n";
FogTestHarness::verdict(0);
