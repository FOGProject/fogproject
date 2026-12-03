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
 * What this pins, driving Route::_joiningUpdate() on the fake database of
 * tests/lib/two-group-fixture.php (storage groups 3 and 4, and the
 * HOST_NEW_SETTINGS listener standing in for the Location plugin):
 *
 *   1. ids [A, B], A in one storage group, B in two, body isActive 1: the
 *      answer is a 400 and NO write reaches scheduledTasks, for A or for B.
 *   2. The same rows with isActive 0: both are saved. Deactivating a schedule
 *      stays possible.
 *   3. A host schedule (not a group task) is never checked, even beside a
 *      group schedule that is refused nowhere.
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
function scheduleRow($id, $owner, $isGroup)
{
    return row('ScheduledTask', [
        'stID' => $id, 'stName' => 'sched' . $id, 'stType' => 'S',
        'stTaskTypeID' => 8, 'stIsGroup' => $isGroup,
        'stGroupHostID' => $owner, 'stActive' => 0, 'stImageID' => 7,
        'stDateTime' => 4102444800
    ]);
}
$fixture['scheduledTasks'] = [
    scheduleRow(1, 10, 1),
    scheduleRow(2, 11, 1),
    scheduleRow(3, 3, 0),
];

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$classVars = FogTestHarness::callStatic('Route', '_classVars', ['ScheduledTask']);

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
                    'Route',
                    '_joiningUpdate',
                    ['scheduledtask', $classVars, (object)$body]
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
$err = $join(['ids' => [1, 2], 'isActive' => 0]);
$t->check("join with isActive 0 completes (got: '$err')", '' === $err);
$t->check('and saves both schedules', 2 === count($scheduleWrites()));

// 3. A host schedule is never checked.
$err = $join(['ids' => [3, 1], 'isActive' => 1]);
$t->check("a host schedule and a one-group schedule join (got: '$err')", '' === $err);
$t->check('and both are saved', 2 === count($scheduleWrites()));

$GLOBALS['reported'] = true;
$t->finish();
