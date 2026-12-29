<?php
/**
 * A task has the kind of its task type (#3759).
 *
 * THE BUG. Task extends TaskType, and isCapture() and the other methods test
 * the type id and the Kernel Arguments. A task has no Kernel Arguments of its
 * own, so on a Task only the id counted. A type that an administrator made
 * with `type=up` was a capture as a TaskType, and nothing as a Task.
 *
 *  1. Every method gives a Task and its TaskType the same answer, for each
 *     shipped type and for custom types.
 *  2. The answers for the shipped types are the ones in the table below, and
 *     the answers with $nums = true did not change.
 *  3. The type is read once for each task, and not at all for a loaded one.
 *  4. A task whose type is gone answers from the id. One whose type id
 *     changed answers for the new type.
 *  5. The lists that the SQL filters use (TaskType::captureIDs() and the
 *     others) hold the custom types that the methods say yes to, and the
 *     types that take a slot are FOG_USED_TASKS with the custom ones.
 *
 * Usage: php tests/task-kind-follows-its-type.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Task;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';

FogTestHarness::boot('task-kind');
// The fixture rows hold only some columns, and each missing one is a warning.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

// The Kernel Arguments of each type a server has after every schema step.
$shipped = [
    1 => 'type=down',
    2 => 'type=up',
    3 => 'mode=onlydebug',
    4 => '',
    5 => 'mode=checkdisk',
    6 => 'mode=badblocks',
    7 => 'mode=photorec',
    8 => 'type=down mc=yes',
    10 => 'mode=inventory deployed=1',
    11 => 'mode=winpassreset',
    12 => '',
    13 => '',
    14 => '',
    15 => 'type=down mode=debug',
    16 => 'type=up mode=debug',
    17 => 'type=down',
    18 => 'mode=wipe wipemode=fast',
    19 => 'mode=wipe wipemode=normal',
    20 => 'mode=wipe wipemode=full',
    25 => 'mode=enrollsb',
    26 => 'mode=enrollsbforce',
    27 => 'mode=perftest',
    28 => 'mode=diskdiag',
    29 => 'mode=firmware',
    30 => 'mode=fwupdate',
    31 => 'mode=netdiscovery',
    32 => 'mode=fwdbx'
];
// Types an administrator made, and the methods that say yes to each.
// isInitNeededTasking() goes by the id alone, so it says yes to all of them.
$custom = [
    101 => ['type=up', ['isImagingTask', 'isCapture']],
    102 => ['type=down', ['isImagingTask', 'isDeploy', 'isSnapinTask']],
    103 => ['type=down mc=yes', ['isImagingTask', 'isDeploy', 'isMulticast', 'isSnapinTask']],
    104 => ['mc=yes', ['isMulticast']],
    105 => ['mode=debug', ['isDebug']],
    106 => ['type=up mode=debug', ['isImagingTask', 'isCapture', 'isDebug']],
    107 => ['mode=onlydebug', ['isDebug']],
    108 => ['TYPE=UP', ['isImagingTask', 'isCapture']],
    109 => ['mode=custom foo=bar', []],
    110 => ['', []],
    // An argument that only ends in "type=1" or "type=2" says nothing.
    111 => ['type=up imgPartitionType=1', ['isImagingTask', 'isCapture']],
    112 => ['imgPartitionType=2 type=down', ['isImagingTask', 'isDeploy', 'isSnapinTask']],
    113 => ['imgPartitionType=1 type=upload', []]
];
$types = $shipped + array_map(static function ($one) {
    return $one[0];
}, $custom);

$typeRow = static function ($id) use (&$types) {
    return isset($types[$id])
        ? ['ttID' => $id, 'ttName' => "type $id", 'ttIcon' => 'bug', 'ttKernelArgs' => $types[$id]]
        : null;
};
$taskRow = [];
$usedTasks = '1,15,17';
$db->responder = static function ($sql, $params) use (&$types, &$taskRow, &$usedTasks, $typeRow) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => 'FOG_USED_TASKS', 'settingValue' => $usedTasks]];
    }
    if (0 === strpos($sql, 'SELECT `tasks`.*')) {
        return $taskRow;
    }
    if (false !== strpos($sql, 'FROM `taskTypes`')) {
        return false !== strpos($sql, 'WHERE `ttID`=:id')
            ? ($typeRow((int)$params[':id']) ?: [])
            : array_map($typeRow, array_keys($types));
    }
    return null;
};
// A task of a type. Its row holds the type too, as the join of load() gives
// it, or not: then the task must read the type.
$load = static function ($typeID, $withType = true) use (&$taskRow, $typeRow) {
    $taskRow = hostlessRow(['taskTypeID' => $typeID])
        + (($withType ? $typeRow($typeID) : null) ?: ['ttID' => null, 'ttKernelArgs' => null]);
    return new Task(7);
};
// How many statements read taskTypes since $from.
$typeReads = static function ($from) use ($db) {
    return count(array_filter(array_slice($db->log, $from), static function ($sql) {
        return false !== strpos($sql, 'FROM `taskTypes`');
    }));
};

$methods = [
    'isImagingTask', 'isCapture', 'isInitNeededTasking', 'isSnapinTasking',
    'isSnapinTask', 'isDeploy', 'isMulticast', 'isDebug'
];
$found = [];
foreach ((new \ReflectionClass(TaskType::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
    if (TaskType::class === $method->class && 0 === strpos($method->name, 'is')) {
        $found[] = $method->name;
    }
}
sort($found);
$known = $methods;
sort($known);
$t->check('this test covers each kind method: ' . implode(' ', $found), $known === $found);

$answers = static function ($object) use ($methods) {
    $all = [];
    foreach ($methods as $method) {
        $all[$method] = $object->$method();
    }
    return $all;
};

// ------------------------------------------------ 1. A Task and its TaskType

foreach ($types as $id => $args) {
    $of = $answers(new TaskType($id));
    foreach (['joined' => $load($id), 'read' => $load($id, false)] as $how => $Task) {
        foreach ($answers($Task) as $method => $answer) {
            $t->check(
                sprintf('%s() is the same on a Task of type %d "%s" (%s)', $method, $id, $args, $how),
                $of[$method] === $answer && is_bool($answer)
            );
        }
    }
}
foreach ($custom as $id => list($args, $yes)) {
    $want = array_merge($yes, ['isInitNeededTasking']);
    $got = array_keys(array_filter($answers($load($id))));
    sort($want);
    sort($got);
    $t->check(sprintf('a task of custom type "%s" is: %s', $args, implode(' ', $got)), $want === $got);
}

// ------------------------------------------------------ 2. The shipped types

// Only one answer on a Task moved with #3759: Debug (3) is a debug task now,
// as it always was on its TaskType.
$yes = [
    'isImagingTask' => [1, 2, 8, 15, 16, 17],
    'isCapture' => [2, 16],
    'isInitNeededTasking' => array_values(array_diff(array_keys($shipped), [4, 12, 13, 14, 25])),
    'isSnapinTasking' => [12, 13],
    'isSnapinTask' => [1, 8, 12, 13, 15],
    'isDeploy' => [1, 8, 15, 17],
    'isMulticast' => [8],
    'isDebug' => [3, 15, 16]
];
foreach ($yes as $method => $ids) {
    $got = array_values(array_filter(array_keys($shipped), static function ($id) use ($load, $method) {
        return $load($id)->$method();
    }));
    $t->check(sprintf('%s() on a Task says yes to: %s', $method, implode(' ', $got)), $ids === $got);
}
$nums = [
    'isCapture' => [2, 16],
    'isDeploy' => [1, 8, 15, 17],
    'isMulticast' => [8],
    'isSnapinTasking' => [12, 13],
    'isInitNeededTasking' => array_values(array_diff(range(1, 25), [4, 12, 13, 14, 25]))
];
foreach ($nums as $method => $ids) {
    $t->check(
        "$method(true) gives the shipped ids",
        $ids === $load(102)->$method(true) && $ids === (new TaskType(102))->$method(true)
    );
}

// ------------------------------------------------------- 3. One read, or none

$Task = $load(102);
$from = count($db->log);
$answers($Task);
$t->check('a loaded task reads no type row', 0 === $typeReads($from));
$Task = $load(102, false);
$from = count($db->log);
$answers($Task);
$answers($Task);
$t->check('a task without its type reads it once: ' . $typeReads($from), 1 === $typeReads($from));

// ------------------------------------- 4. A type that is gone, or another one

$types = [];
$t->check('a task of a custom type that is gone is no imaging task', !$load(101)->isImagingTask());
$gone = $load(2);
$t->check('a capture whose type is gone is a capture', $gone->isCapture() && !$gone->isDeploy());
$gone = $load(8);
$from = count($db->log);
$t->check('a multicast whose type is gone is one', $gone->isMulticast() && $gone->isDeploy());
$answers($gone);
$answers($gone);
$t->check('a row that is gone is asked for once: ' . $typeReads($from), 1 === $typeReads($from));
$types = [1 => 'type=down', 101 => 'type=up', 102 => 'type=down'];
$Task = $load(101);
$t->check('before a change of its type the task is a capture', $Task->isCapture());
$Task->set('typeID', 102);
$t->check('after it the task is a deploy', $Task->isDeploy() && !$Task->isCapture());
$new = (new Task())->set('id', 7)->set('stateID', 1)->set('hostID', 1)->set('typeID', 101);
$t->check('a task that is not stored yet has the kind of its type', $new->isCapture());

// -------------------------------------------- 5. The lists for a SQL filter

$types = $shipped + array_map(static function ($one) {
    return $one[0];
}, $custom);
$lists = [
    'captureIDs' => [2, 16, 101, 106, 108, 111],
    'deployIDs' => [1, 8, 15, 17, 102, 103, 112],
    'multicastIDs' => [8, 103, 104],
    'unicastDeployIDs' => [1, 15, 17, 102, 112],
    'imagingIDs' => [1, 2, 8, 15, 16, 17, 101, 102, 103, 106, 108, 111, 112]
];
$sorted = static function (array $ids) {
    sort($ids);
    return $ids;
};
foreach ($lists as $list => $ids) {
    $got = $sorted(TaskType::$list());
    $t->check("TaskType::$list() is: " . implode(' ', $got), $ids === $got);
}
// A custom type takes a slot when the shipped type of its kind does.
$slots = static function ($setting) use (&$usedTasks, $sorted) {
    $usedTasks = $setting;
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    return $sorted(TaskType::slotIDs());
};
foreach ([
    '1,15,17' => [1, 15, 17, 102, 112],
    ' 1, 2 ,' => [1, 2, 101, 102, 106, 108, 111, 112],
    '2' => [2, 101, 106, 108, 111],
    '15,17' => [15, 17],
    '1,8,109' => [1, 8, 102, 103, 104, 109, 112],
    '103' => [103],
    '' => [1, 15, 17, 102, 112]
] as $setting => $ids) {
    $got = $slots((string)$setting);
    $t->check("FOG_USED_TASKS \"$setting\" gives a slot to: " . implode(' ', $got), $ids === $got);
}
// No type rows: a database in the middle of an install.
$types = [];
$t->check('with no type rows captureIDs() is the shipped ids', [2, 16] === $sorted(TaskType::captureIDs()));
$t->check('and deployIDs()', [1, 8, 15, 17] === $sorted(TaskType::deployIDs()));
$t->check('and unicastDeployIDs()', [1, 15, 17] === $sorted(TaskType::unicastDeployIDs()));
$t->check('and slotIDs()', [1, 15, 17] === $slots('1,15,17'));
$db->responder = static function ($sql) {
    return false !== strpos($sql, 'FROM `taskTypes`') ? false : null;
};
$warned = [];
set_error_handler(static function ($level, $text) use (&$warned) {
    $warned[] = $text;
    return true;
});
$got = $sorted(TaskType::captureIDs());
restore_error_handler();
$t->check(
    'a read that failed gives the shipped ids too, with no warning: ' . json_encode($warned),
    [2, 16] === $got && [] === $warned
);
// A caller that must not act on half an answer passes OR_THROW (#3854). The
// read can fail in query(), or in fetch(), which then gives no rows.
$orThrow = static function (callable $list) {
    try {
        $list(TaskType::OR_THROW);
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
    return 'an answer';
};
foreach (['captureIDs', 'deployIDs', 'imagingIDs'] as $list) {
    $got = $orThrow([TaskType::class, $list]);
    $t->check("$list(OR_THROW) refuses a query that failed: $got", 'task_types_unreadable' === $got);
}
$db->responder = null;
$db->fetchError = 'the connection was lost';
foreach (['captureIDs', 'deployIDs', 'imagingIDs'] as $list) {
    $got = $orThrow([TaskType::class, $list]);
    $t->check("$list(OR_THROW) refuses a fetch that failed: $got", 'task_types_unreadable' === $got);
}
$t->check('and without it the answer is the shipped ids', [1, 8, 15, 17] === $sorted(TaskType::deployIDs()));

$t->finish();
