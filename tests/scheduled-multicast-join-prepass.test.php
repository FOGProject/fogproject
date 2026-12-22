<?php
/**
 * PUT /scheduledtask/join checks every schedule before it saves any (#2313).
 *
 * THE FAILURE. A scheduled group multicast whose hosts use two or more storage
 * groups is refused when it is saved. _joiningUpdate() ran that check inside
 * its save loop. A join of ids [A, B] with `isActive: 1`, where only B spans
 * storage groups, saved A and then answered 400 on B. The caller got an error
 * and a half-applied join.
 *
 * THE RULE. The check reads the values after the body is applied, so a
 * pre-pass applies the body to an unsaved copy of each schedule and checks the
 * copy, before the save loop starts. A refusal on any row writes nothing.
 *
 * What this pins, driving RouteJoining::_joiningUpdate() on the fake database of
 * tests/lib/two-group-fixture.php (storage groups 3 and 4, and the
 * HOST_NEW_SETTINGS listener standing in for the Location plugin):
 *
 *   1. ids [A, B], A in one storage group, B in two, body isActive 1: the
 *      answer is a 400 and NO write reaches scheduledTasks, for A or for B.
 *   2. The same rows with isActive 0: both are saved. Deactivating a schedule
 *      stays possible.
 *   3. A host schedule (not a group task) is never checked, even when its
 *      owner column holds the id of a group that spans.
 *   4. A caller who may not start B's stored task type gets a 403 with a
 *      denied audit row, and A is not saved first.
 *   5. B spans storage groups and its type is refused: the answer is the 403,
 *      not the storage-group 400.
 *
 * DB-free.
 *
 * Usage: php tests/scheduled-multicast-join-prepass.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('scheduled-multicast-join-prepass');
$db = FogTestHarness::fakeDb();
require __DIR__ . '/lib/two-group-fixture.php';
$t = new FogChecks();

// Group 10 holds hosts 1 and 2, group 11 holds hosts 3 and 4. The listener
// sends host 3 to storage group 4, so group 11 spans two groups and group 10
// does not.
$fixture['groups'] = [
    row('Group', ['groupID' => 10, 'groupName' => 'ones']),
    row('Group', ['groupID' => 11, 'groupName' => 'twos']),
];
$fixture['groupMembers'] = [
    row('GroupAssociation', ['gmID' => 1, 'gmHostID' => 1, 'gmGroupID' => 10]),
    row('GroupAssociation', ['gmID' => 2, 'gmHostID' => 2, 'gmGroupID' => 10]),
    row('GroupAssociation', ['gmID' => 3, 'gmHostID' => 3, 'gmGroupID' => 11]),
    row('GroupAssociation', ['gmID' => 4, 'gmHostID' => 4, 'gmGroupID' => 11]),
];
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [3 => ['group' => 4]];

/**
 * A scheduled multicast row.
 *
 * @param int $id      The schedule id.
 * @param int $owner   The group id, or the host id for a host schedule.
 * @param int $isGroup 1 for a group task.
 *
 * @return array
 */
function scheduleRow($id, $owner, $isGroup, $typeID = 8)
{
    return row('ScheduledTask', [
        'stID' => $id, 'stName' => 'sched' . $id, 'stType' => 'S',
        'stTaskTypeID' => $typeID, 'stIsGroup' => $isGroup,
        'stGroupHostID' => $owner, 'stActive' => 0, 'stImageID' => 7,
        'stDateTime' => 4102444800
    ]);
}
$fixture['scheduledTasks'] = [
    scheduleRow(1, 10, 1),
    scheduleRow(2, 11, 1),
    // A host schedule. Its owner column holds 11, the id of the group that
    // spans: were it read as a group, the check would refuse it.
    scheduleRow(3, 11, 0),
    // A deploy of group 10, a task type the limited caller below may start.
    scheduleRow(4, 10, 1, 1),
    // A multicast of group 10, one storage group, with the higher id: the
    // join loads rows in id order, so it is saved after row 4.
    scheduleRow(5, 10, 1, 8),
];

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$classVars = FogTestHarness::callStatic('RouteRead', '_classVars', ['ScheduledTask']);

/**
 * Run one join body. Returns the error text, or '' when it completed.
 *
 * @param array $body The join body.
 *
 * @return string
 */
$join = function ($body) use ($classVars, &$updates, &$inserts) {
    $updates = [];
    $inserts = [];
    try {
        Route::asValue(
            function () use ($classVars, $body) {
                FogTestHarness::callStatic(
                    'RouteJoining',
                    '_joiningUpdate',
                    [new \FOG\Router\ReadScope(), 'scheduledtask', $classVars, (object)$body]
                );
            }
        );
    } catch (\Throwable $e) {
        $GLOBALS['lastCode'] = (int)$e->getCode();
        return (string)$e->getMessage() . ' ' . (string)Route::getData();
    }
    return '';
};

/**
 * The statements that wrote to scheduledTasks.
 *
 * @return array
 */
$scheduleWrites = function () use (&$updates, &$inserts) {
    $writes = [];
    foreach (array_merge($updates, $inserts) as $w) {
        if (false !== strpos($w['sql'], '`scheduledTasks`')) {
            $writes[] = $w;
        }
    }
    return $writes;
};

/**
 * How many inserts in the last join were an audit row for a denied task type.
 *
 * @return int
 */
$deniedAudits = function () {
    $n = 0;
    foreach ((array)$GLOBALS['inserts'] as $w) {
        if (false !== stripos($w['sql'], 'audit')
            && in_array('tasktype.8', array_map('strval', $w['params']), true)
        ) {
            $n++;
        }
    }
    return $n;
};

// The listener really splits group 11 and not group 10: the same rule the
// refusal is built on.
$one = (new \FOG\Items\Group(10));
$two = (new \FOG\Items\Group(11));
$tt = twoGroupTaskType(8);
$refused = function ($g) use ($tt) {
    try {
        $g->assertScheduledMulticastUsesOneGroup($tt, 7);
        return false;
    } catch (\FOG\Exception\MulticastSplitRequired $e) {
        return true;
    }
};
$t->check('fixture: group 10 uses one storage group', !$refused($one));
$t->check('fixture: group 11 uses two', $refused($two));

// 1. Active, A fine and B spanning: refused, and A is not saved either.
$err = $join(['ids' => [1, 2], 'isActive' => 1]);
$t->check("join of [A, B] with isActive 1 is refused (got: '$err')", false !== strpos($err, 'A scheduled multicast must use one storage group'));
$t->check('the refusal is a 400 (code ' . ($GLOBALS['lastCode'] ?? 'none') . ')', 400 === ($GLOBALS['lastCode'] ?? 0));
$writes = $scheduleWrites();
$t->check('no write reaches scheduledTasks, for A or for B (' . count($writes) . ' did)', [] === $writes);

// The same join in the other order refuses too.
$err = $join(['ids' => [2, 1], 'isActive' => 1]);
$t->check('ids [B, A] is refused as well', false !== strpos($err, 'must use one storage group'));
$t->check('and writes nothing', [] === $scheduleWrites());

// 2. Inactive: both are saved.
// The rows are inactive already, so isActive 0 alone changes nothing and
// save() writes nothing. A name makes the save real.
$err = $join(['ids' => [1, 2], 'isActive' => 0, 'name' => 'renamed']);
$t->check("join with isActive 0 and a name completes (got: '$err')", '' === $err);
$t->check(
    'and saves both schedules, driven by the name change (isActive 0 is no change)',
    2 === count($scheduleWrites())
);

// 3. A host schedule is never checked, even when its owner column holds the
// id of a group that spans.
$err = $join(['ids' => [3], 'isActive' => 1]);
$t->check("a host schedule is not refused (got: '$err')", '' === $err);
$t->check('and it is saved', 1 === count($scheduleWrites()));

// 4 and 5. The caller may start deploys (type 1) and not multicasts (type 8).
// The task-type gate runs in the pre-pass too: a refusal on the second row
// is a 403 that saves nothing, and it outranks the storage-group 400.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['tasktype.1']]);
// 4. A is a permitted deploy, B is a multicast the caller may not start.
$err = $join(['ids' => [4, 5], 'isActive' => 1]);
$t->check('a type the caller may not start is a 403 (code ' . ($GLOBALS['lastCode'] ?? 'none') . ")", 403 === ($GLOBALS['lastCode'] ?? 0) && false !== strpos($err, 'do not have permission'));
$t->check('and A is not saved first (' . count($scheduleWrites()) . ' writes)', [] === $scheduleWrites());
$t->check('and the refusal is audited as denied exactly once (' . $deniedAudits() . ')', 1 === $deniedAudits());
// An empty name is refused first, as edit() refuses it, with no denied row.
$err = $join(['ids' => [4, 5], 'isActive' => 1, 'name' => '']);
$t->check(
    'an empty name is the name 400 before the task-type 403, with no denied audit (code ' . ($GLOBALS['lastCode'] ?? 'none') . ')',
    400 === ($GLOBALS['lastCode'] ?? 0) && 0 === $deniedAudits() && [] === $scheduleWrites()
);
// 5. B also spans storage groups: the 403 comes first.
$err = $join(['ids' => [4, 2], 'isActive' => 1]);
$t->check('a spanning schedule of a refused type is a 403, not the storage-group 400 (code ' . ($GLOBALS['lastCode'] ?? 'none') . ")", 403 === ($GLOBALS['lastCode'] ?? 0) && false === strpos($err, 'must use one storage group'));
$t->check('and nothing is saved', [] === $scheduleWrites());
// Once the type is permitted, the storage-group 400 returns.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['tasktype.1', 'tasktype.8']]);
$err = $join(['ids' => [4, 2], 'isActive' => 1]);
$t->check('with the type permitted, the same join is the storage-group 400', 400 === ($GLOBALS['lastCode'] ?? 0) && [] === $scheduleWrites());
$t->check('and an allowed type writes no denied audit', 0 === $deniedAudits());

$GLOBALS['reported'] = true;
$t->finish();
