<?php
/**
 * A task log row is stamped when the transition happened.
 *
 * TaskingElement::taskLog() built its row with
 * `->set('createdTime', $this->Task->get('createdTime'))`, and TaskLog's field
 * map is `'createdTime' => 'createTime'` -- ONE column, not two. So every row a
 * task ever wrote carried the instant the TASK was created, not the instant the
 * state changed.
 *
 * The symptom is a Task Management log pane that cannot be read: In-Progress and
 * Complete come out sharing a timestamp to the second, nothing can be ordered
 * within a task, and a task that transitioned twice looks like it has duplicate
 * rows. It also quietly mis-buckets everything downstream, because `createTime`
 * is the column both the retention window and the dashboard's per-event count
 * read.
 *
 * Two halves, failing differently:
 *
 *   the WRITER stamps the transition        (TaskLog::recordState, driven)
 *   the CALLER no longer supplies its own   (TaskingElement::taskLog, source)
 *
 * The writer half is driven for real against a fake connection: the values
 * arrive as bound parameters, so what is asserted is the INSERT that comes out
 * rather than a copy of the code that builds it.
 *
 * Usage: php tests/tasklog-stamps-transition-time.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Items\Image;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('tasklog-transition-time');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * A Task whose relationships resolve without a database.
 *
 * recordState() reaches the host, the image and the task type through
 * relationships a fake connection cannot populate. Overridden so this stays
 * about what recordState() DOES with them. Same technique, and the same
 * reason, as RetentionTask in tests/tasklog-report-retention.test.php.
 */
class TransitionTask extends \FOG\Items\Task
{
    public $stubHost;
    public $stubImage;
    public $stubImaging = true;

    public function getHost()
    {
        return $this->stubHost;
    }

    public function getImage()
    {
        return $this->stubImage;
    }

    public function getTaskTypeText()
    {
        return 'Capture';
    }

    public function isImagingTask()
    {
        return $this->stubImaging;
    }
}

$host = (new Host())
    ->set('id', 42)
    ->set('name', 'lab-07');
// Image declares name/path/imageTypeID/osID required, and recordState() only
// takes the name off an image that isValid() -- so all four are set here.
$image = (new Image())
    ->set('id', 9)
    ->set('name', 'win11-base')
    ->set('path', 'win11-base')
    ->set('imageTypeID', 1)
    ->set('osID', 5);

// Deliberately old and unmistakable: if this value reaches the row, the bug is
// back. A task created in 2000 that transitions today must not be logged as
// having transitioned in 2000.
$taskCreated = '2000-01-01 00:00:00';

$task = new TransitionTask();
$task->stubHost = $host;
$task->stubImage = $image;
// typeID and hostID as well as id: Task declares all three required, and
// recordState() refuses an invalid task on purpose -- TaskManager::cancel()
// reloads each id after the update, and an id that no longer resolves must not
// produce a row claiming a transition.
$task
    ->set('id', 7)
    ->set('typeID', 2)
    ->set('hostID', 42)
    ->set('stateID', 3)
    ->set('createdTime', $taskCreated)
    ->set('createdBy', 'fog')
    // Distinct from every other id in the row, so a bound 31 or 32 can only
    // be the storage group and node (schema 516).
    ->set('storagegroupID', 31)
    ->set('storagenodeID', 32);

$insert = '';
$bound = [];
// Checked rather than assumed, so a tree without the method reports a failure
// instead of dying with a fatal halfway through the file.
if (!method_exists('FOG\Items\TaskLog', 'recordState')) {
    $t->check('TaskLog::recordState() exists', false);
    $t->finish();
}
$db->responder = function ($sql, $params) use (&$insert, &$bound) {
    if (false !== stripos($sql, 'INSERT INTO `taskLog`')) {
        $insert = $sql;
        $bound = (array)$params;
    }
    return null;
};
\FOG\Items\TaskLog::recordState($task);
$db->responder = null;

if ($t->check('recordState() issues an INSERT against taskLog', '' !== $insert)) {
    $t->check(
        'the INSERT names `createTime`',
        false !== strpos($insert, '`createTime`')
    );
    $t->check(
        "the task's own createdTime ($taskCreated) is NOT written",
        !in_array($taskCreated, $bound, true)
    );

    // Find the value that WAS written: a timestamp in the row that is not the
    // task's. Matched by shape rather than by an exact clock reading, which no
    // test can predict.
    $stamps = [];
    foreach ($bound as $value) {
        if (is_string($value)
            && preg_match('#^(\d{4})-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$#', $value, $m)
            && (int)$m[1] >= 2025
        ) {
            $stamps[] = $value;
        }
    }
    $t->check(
        'a present-day timestamp is written instead',
        count($stamps) > 0
    );

    // The rest of the row, so a change that fixed the timestamp by dropping
    // the identity columns cannot pass this file.
    $expected = [
        'logHostID' => 42,
        'logHostName' => 'lab-07',
        'logTaskTypeName' => 'Capture',
        'logImageName' => 'win11-base',
        // The image by id (#2402), so a renamed image keeps its runs.
        'logImageID' => 9,
        // The storage group and node (schema 516), for the storage charts.
        'logStorageGroupID' => 31,
        'logStorageNodeID' => 32,
    ];
    foreach ($expected as $column => $value) {
        $t->check(
            "the INSERT names `$column`",
            false !== strpos($insert, '`' . $column . '`')
        );
        $t->check(
            "`$column` is written as " . var_export($value, true),
            in_array($value, $bound, true)
        );
    }
}

/*
 * A non-imaging task records no storage group or node (schema 516), even
 * when the task row holds them.
 */
$plainTask = new TransitionTask();
$plainTask->stubHost = $host;
$plainTask->stubImage = $image;
$plainTask->stubImaging = false;
$plainTask
    ->set('id', 9)
    ->set('typeID', 12)
    ->set('hostID', 42)
    ->set('stateID', 3)
    ->set('createdBy', 'fog')
    ->set('storagegroupID', 31)
    ->set('storagenodeID', 32);
$plainBound = [];
$db->responder = function ($sql, $params) use (&$plainBound) {
    if (false !== stripos($sql, 'INSERT INTO `taskLog`')) {
        $plainBound = (array)$params;
    }
    return null;
};
\FOG\Items\TaskLog::recordState($plainTask);
$db->responder = null;
$t->check(
    "a non-imaging task's storage group and node are NOT recorded",
    count($plainBound) > 0
    && !in_array(31, $plainBound, true)
    && !in_array(32, $plainBound, true)
);

/*
 * A multicast task made before tasks carried the image has no image of its
 * own (taskImageID 0). The id and name come from its session's image, never
 * 0 (#2402). The session and the image are read through the fake database.
 */
$mcTask = new TransitionTask();
$mcTask->stubHost = $host;
$mcTask->stubImage = new Image();
$mcTask
    ->set('id', 8)
    ->set('typeID', 8)
    ->set('hostID', 42)
    ->set('stateID', 3)
    ->set('createdBy', 'fog')
    ->set('multicastSessionID', 4);
$mcInsert = '';
$mcBound = [];
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$mcColumns = array_fill_keys(
    array_merge(
        array_keys($manifest['tables']['multicastSessions']['columns']),
        array_keys($manifest['tables']['images']['columns']),
        [
            'imageTypeName',
            'imageTypeValue',
            'imagePartitionTypeName',
            'imagePartitionTypeValue'
        ]
    ),
    ''
);
$msImage = '9';
// Every taskLog INSERT, in order, so the second call below is read from its
// own entry rather than by resetting the variables the closure writes.
$mcWrites = [];
$db->responder = function ($sql, $params) use (&$mcInsert, &$mcBound, &$mcWrites, $mcColumns, &$msImage) {
    if (false !== stripos($sql, 'INSERT INTO `taskLog`')) {
        $mcInsert = $sql;
        $mcBound = (array)$params;
        $mcWrites[] = $mcBound;
        return null;
    }
    if (false !== strpos($sql, 'FROM `multicastSessions`')) {
        // A load() takes one flat row. Every column of the joined tables is
        // named, so the model reads no missing key.
        return array_merge(
            $mcColumns,
            ['msID' => 4, 'msName' => 'lab', 'msImage' => $msImage]
        );
    }
    if (false !== strpos($sql, 'FROM `images`')) {
        return array_merge(
            $mcColumns,
            [
                'imageID' => 9,
                'imageName' => 'win11-base',
                'imagePath' => 'win11-base',
                'imageTypeID' => 1,
                'imageOSID' => 5,
            ]
        );
    }
    return null;
};
\FOG\Items\TaskLog::recordState($mcTask);
$t->check(
    "a multicast task with no image of its own records its session's image id",
    '' !== $mcInsert && false !== strpos($mcInsert, '`logImageID`')
    && in_array(9, $mcBound, true)
);
$t->check(
    "a multicast task with no image of its own records its session's image name",
    in_array('win11-base', $mcBound, true)
);
// The same session holding '9.0': is_numeric() accepts it, and the server
// would coerce it to image 9. Schema step 513 and recordStates() refuse it,
// so recordState() records no image either. (Not '9\n': a model load trims
// every string column, FOGBase::arrayChangeKey(), so that one arrives as '9'.)
$msImage = '9.0';
\FOG\Items\TaskLog::recordState($mcTask);
$db->responder = null;
$secondWrite = $mcWrites[1] ?? null;
$t->check(
    "a session image that is not digits only ('9.0') records no image",
    is_array($secondWrite)
    && !in_array(9, $secondWrite, true)
    && !in_array('win11-base', $secondWrite, true)
);

/*
 * The caller half. TaskingElement::taskLog() must not build a row of its own
 * any more -- one definition of a state row, in TaskLog::recordState(), is what
 * lets the cancel paths write one at all. Asserted on the source because the
 * class' constructor IS the request (it resolves the host from $_REQUEST and
 * dies if there is no tasking), so the method cannot be reached by building it.
 */
$element = file_get_contents(
    dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskingElement.php'
);

$body = '';
if (preg_match(
    '#protected function taskLog\(\).*?\n    \}\n#s',
    $element,
    $m
)) {
    $body = $m[0];
}

if ($t->check('TaskingElement::taskLog() is found', '' !== $body)) {
    $t->check(
        'taskLog() delegates to TaskLog::recordState()',
        false !== strpos($body, 'TaskLog::recordState(')
    );
    $t->check(
        'taskLog() no longer passes the task createdTime',
        false === strpos($body, "get('createdTime')")
    );
    $t->check(
        'taskLog() no longer builds a row of its own',
        false === strpos($body, "->set('taskStateID'")
    );
}

$t->finish();
