<?php
/**
 * Task::save() on an existing task leaves taskReadTokenHash alone (#2551).
 *
 * ContentToken::forTask() replaces a task's read token with its own narrow
 * UPDATE. service/progress.php saves a Task it loaded earlier. Before the
 * fix, that save wrote every mapped field, so a hash loaded before the
 * replacement went back into the row: the old token worked again and the
 * new one was refused.
 *
 * So the statement save() sends for an existing task must not name the
 * column. A new row is the other half: BootToken::issue() INSERTs a task,
 * and that INSERT must still write the boot token hash. A new task that
 * carries a read token hash must still write that one too, so the field is
 * insert-only, not dropped.
 *
 * The report token hash (#2549) follows the same rule: a mint through
 * ReportToken::forTask() on one Task object, then a save() of another object
 * loaded before it, leaves the new hash in the row.
 *
 * DB-free: runs the real save() and BootToken::issue() against the fake
 * database of tests/lib/fog-test-harness.php and reads the SQL they send.
 *
 * Usage: php tests/task-save-keeps-token-hashes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Net\ReportToken;
use FOG\Net\TaskBootArm;
use FOG\TaskHandling\BootToken;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-save-token-hashes');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * The task type, the image and the node, resolved without a database.
 */
class KeepHashType extends TaskType
{
    public function get($key = '')
    {
        return 'name' === $key ? 'Deploy' : parent::get($key);
    }
}
class KeepHashImage extends Image
{
    // The real isValid() wants every required column of an image.
    public function isValid()
    {
        return true;
    }
}
class KeepHashNode extends StorageNode
{
    public function isValid()
    {
        return true;
    }
}

/**
 * Runs $work and returns every statement it sent that writes `tasks`.
 *
 * @param callable $work the code under test
 *
 * @return list<array{sql: string, params: array<string, mixed>}>
 */
function taskWrites(callable $work)
{
    global $db;
    $writes = [];
    $db->responder = function ($sql, $params) use (&$writes) {
        if (preg_match('#^\s*(INSERT\s+INTO|UPDATE)\s+`tasks`#i', $sql)) {
            $writes[] = ['sql' => $sql, 'params' => (array)$params];
        }
        return null;
    };
    $work();
    $db->responder = null;
    return $writes;
}

/**
 * The column list of an INSERT, mapped to the bound values by position.
 *
 * @param array{sql: string, params: array<string, mixed>} $write the statement
 *
 * @return array<string, mixed> empty when it cannot be parsed
 */
function insertedRow(array $write)
{
    if (!preg_match('#\(([^)]*)\)\s*VALUES#is', $write['sql'], $m)) {
        return [];
    }
    preg_match_all('#`([^`]+)`#', $m[1], $names);
    $values = array_values($write['params']);
    if (count($names[1]) !== count($values)) {
        return [];
    }
    return array_combine($names[1], $values);
}

$stale = str_repeat('a', 64);
$boot = str_repeat('b', 64);

// ---------------------------------------------------------------------
// 1. An existing task, saved the way service/progress.php saves it: loaded
//    with a read token hash, then given new progress fields.
// ---------------------------------------------------------------------
$writes = taskWrites(
    function () use ($stale, $boot) {
        (new Task())
            ->set('id', 42)
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 3)
            ->set('tokenHash', $boot)
            ->set('readTokenHash', $stale)
            ->set('bpm', '13.11 GB')
            ->set('pct', 40)
            ->save();
    }
);
if ($t->check('save() on an existing task writes the tasks row', 1 === count($writes))) {
    $sql = $writes[0]['sql'];
    $t->check(
        'the statement for an existing task does not name taskReadTokenHash',
        false === stripos($sql, 'taskReadTokenHash')
    );
    $t->check(
        'the stale read token hash is not bound',
        !in_array($stale, $writes[0]['params'], true)
    );
    // Only the listed field is left out: the rest still save.
    $t->check(
        'the progress fields of an existing task still save',
        false !== strpos($sql, '`taskBPM`=VALUES(`taskBPM`)')
        && false !== strpos($sql, '`taskPCT`=VALUES(`taskPCT`)')
    );
    $t->check(
        'taskTokenHash is not insert-only: an existing task still writes it',
        false !== strpos($sql, '`taskTokenHash`=VALUES(`taskTokenHash`)')
    );
}

// ---------------------------------------------------------------------
// 2. A new task carrying a read token hash still INSERTs it.
// ---------------------------------------------------------------------
$writes = taskWrites(
    function () use ($stale) {
        (new Task())
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 1)
            ->set('readTokenHash', $stale)
            ->save();
    }
);
$row = $writes ? insertedRow($writes[0]) : [];
$t->check(
    'a new task INSERTs taskReadTokenHash',
    $stale === ($row['taskReadTokenHash'] ?? null)
);

// ---------------------------------------------------------------------
// 3. BootToken::issue() INSERTs a hostless task with its boot token hash.
// ---------------------------------------------------------------------
$raw = null;
$writes = taskWrites(
    function () use (&$raw) {
        $raw = BootToken::issue(
            (new KeepHashType())->set('id', 1),
            (new KeepHashImage())->set('id', 5),
            (new KeepHashNode())->set('id', 3)->set('storagegroupID', 2),
            'AA:BB:CC:DD:EE:FF',
            'menuuser'
        );
    }
);
$t->check('BootToken::issue() returns a token', is_string($raw) && '' !== $raw);
$row = $writes ? insertedRow($writes[0]) : [];
$t->check(
    'BootToken::issue() INSERTs taskTokenHash, the sha256 of its token',
    is_string($raw) && hash('sha256', $raw) === ($row['taskTokenHash'] ?? null)
);

// ---------------------------------------------------------------------
// 4. The report token (#2549). A task is loaded with the hash of an earlier
//    boot. hostinfo.php mints a new report token on a second object of the
//    same task. Then the first object is saved, as progress.php saves it.
// ---------------------------------------------------------------------
$report = null;
$writes = taskWrites(
    function () use ($stale, $boot, &$report) {
        $loaded = (new Task())
            ->set('id', 42)
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 3)
            ->set('tokenHash', $boot)
            ->set('reportTokenHash', $stale);
        $report = ReportToken::forTask(
            (new Task())->set('id', 42)->set('reportTokenHash', $stale),
            true
        );
        $loaded->set('pct', 50)->save();
    }
);
$minted = is_string($report) && '' !== $report ? hash('sha256', $report) : '';
if ($t->check('the mint and the save each write the tasks row', 2 === count($writes))) {
    $t->check(
        'the mint is the narrow UPDATE of taskReportTokenHash with the new hash',
        false !== strpos($writes[0]['sql'], 'SET `taskReportTokenHash` = :hash')
        && $minted === ($writes[0]['params'][':hash'] ?? null)
        && 42 === ($writes[0]['params'][':id'] ?? null)
    );
    $t->check(
        'the save of the earlier object does not name taskReportTokenHash',
        false === stripos($writes[1]['sql'], 'taskReportTokenHash')
    );
    $t->check(
        'the stale report token hash is not bound',
        !in_array($stale, $writes[1]['params'], true)
    );
}

// A new task carrying a report token hash still INSERTs it.
$writes = taskWrites(
    function () use ($stale) {
        (new Task())
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 1)
            ->set('reportTokenHash', $stale)
            ->save();
    }
);
$row = $writes ? insertedRow($writes[0]) : [];
$t->check(
    'a new task INSERTs taskReportTokenHash',
    $stale === ($row['taskReportTokenHash'] ?? null)
);

// ---------------------------------------------------------------------
// 5. The boot arm (#2607). A task is loaded while its secrets are unserved.
//    The secrets then go out (secretsServed = 1, by a narrow UPDATE). The
//    loaded object is saved, as progress.php and hostinfo.php save it. The
//    save must not write secretsServed = 0 back: that would release the
//    secrets a second time. The same holds for bootIP and bootTime.
// ---------------------------------------------------------------------
$writes = taskWrites(
    function () {
        $loaded = (new Task())
            ->set('id', 42)
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 3)
            ->set('bootIP', '')
            ->set('bootTime', 0)
            ->set('secretsServed', 0);
        TaskBootArm::release(42, '10.0.0.5');
        $loaded->set('pct', 50)->save();
    }
);
if ($t->check('the release and the save each write the tasks row', 2 === count($writes))) {
    $t->check(
        'the release is the narrow UPDATE of taskSecretsServed',
        false !== strpos($writes[0]['sql'], 'SET `taskSecretsServed` = 1')
    );
    $save = $writes[1]['sql'];
    $t->check(
        'the save of the earlier object names none of taskBootIP, taskBootTime, taskSecretsServed',
        false === stripos($save, 'taskBootIP')
        && false === stripos($save, 'taskBootTime')
        && false === stripos($save, 'taskSecretsServed')
    );
}

// A new task INSERTs the three columns (the INSERT, unlike an UPDATE, may).
$writes = taskWrites(
    function () {
        (new Task())
            ->set('hostID', 7)
            ->set('typeID', 1)
            ->set('stateID', 1)
            ->set('bootIP', '10.0.0.5')
            ->save();
    }
);
$row = $writes ? insertedRow($writes[0]) : [];
$t->check(
    'a new task INSERTs taskBootIP, so the field is insert-only and not dropped',
    '10.0.0.5' === ($row['taskBootIP'] ?? null)
);

// ---------------------------------------------------------------------
// 6. BootToken::issue() arms the hostless task for the IP that booted it.
// ---------------------------------------------------------------------
$writes = taskWrites(
    function () {
        BootToken::issue(
            (new KeepHashType())->set('id', 1),
            (new KeepHashImage())->set('id', 5),
            (new KeepHashNode())->set('id', 3)->set('storagegroupID', 2),
            'AA:BB:CC:DD:EE:FF',
            'menuuser',
            null,
            '10.0.0.5'
        );
    }
);
$armed = null;
foreach ($writes as $write) {
    if (false !== strpos($write['sql'], 'SET `taskBootIP` = :ip')) {
        $armed = $write;
    }
}
$t->check(
    'issue() with an IP sends the arm UPDATE for that IP, after the INSERT',
    null !== $armed && '10.0.0.5' === ($armed['params'][':ip'] ?? null)
    && 0 === stripos(ltrim($writes[0]['sql']), 'INSERT')
);
$writes = taskWrites(
    function () {
        BootToken::issue(
            (new KeepHashType())->set('id', 1),
            (new KeepHashImage())->set('id', 5),
            (new KeepHashNode())->set('id', 3)->set('storagegroupID', 2),
            'AA:BB:CC:DD:EE:FF',
            'menuuser'
        );
    }
);
$armed = false;
foreach ($writes as $write) {
    $armed = $armed || false !== strpos($write['sql'], 'taskBootIP` = :ip');
}
$t->check('issue() with no IP arms nothing', !$armed);

$t->finish();
