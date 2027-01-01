<?php
/**
 * ImageSource, on a real database (#2961).
 *
 * THE RISK. Replication copies an image from its source group. A capture can
 * land on the master of a group that is not the primary group, and the next
 * pass would overwrite it with the old copy from the primary group. The flag
 * imageGroupAssoc.igaNewest names the group that holds the newest copy. The
 * flag must name the source, must clear itself when the row goes, and must
 * never come back when a group is added again. A capture "pending into" a
 * group is derived from the task rows, so it must follow the task's state and
 * the node's group, and nothing else.
 *
 * Runs against the tables of the manifest, with the two foreign keys of
 * imageGroupAssoc added from commons/schema-constraints.php:
 *  - the source is the primary group with no flag, the flagged group after
 *    promote(), and the primary group again after promote(primary);
 *  - deleting the association, or the group, returns the source to the
 *    primary group, and adding the group again does not bring the flag back;
 *  - changing the primary group keeps the flag;
 *  - a capture pending into a group lists that group for queued, checked-in
 *    and in-progress tasks of both capture types, and not for a complete,
 *    canceled or failed task, a deleted task or a deploy;
 *  - pushAllowed() follows the pending set and the source;
 *  - pushAllowed() refuses an image in data state 1 or 2, and one with no
 *    row (#3690);
 *  - revert() puts the flag back, and only while the flag is what promote()
 *    left;
 *  - promote() into a group the image lacks changes nothing;
 *  - activeCapture() names another host's capture, and skips the asking host;
 *  - handBackVerified() clears the flag only when the masters of the branch
 *    group and of the primary group are verified at the current generation.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/image-source-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image source: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';

FogTestHarness::boot('image-source-db');
$pdo = namedDbOpen();

use FOG\Db\NodeReadSchema;
use FOG\Items\Image;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Util\ImageSource;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The tables of the manifest, as they ship.
$manifest = require $web . '/commons/schema-expected.php';
// hookEvents: the state getters register their hook events there.
foreach (['hookEvents', 'os', 'imagePartitionTypes', 'imageTypes', 'architectures', 'nfsGroups', 'nfsGroupMembers', 'images', 'hosts', 'tasks', 'imageGroupAssoc', 'imageVerifications'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}
// The two keys that make a row leave with its image or its group.
$pdo->exec(
    'ALTER TABLE `imageGroupAssoc` ADD CONSTRAINT `fk_iga_image` FOREIGN KEY (`igaImageID`) '
    . 'REFERENCES `images` (`imageID`) ON DELETE CASCADE'
);
$pdo->exec(
    'ALTER TABLE `imageGroupAssoc` ADD CONSTRAINT `fk_iga_group` FOREIGN KEY (`igaStorageGroupID`) '
    . 'REFERENCES `nfsGroups` (`ngID`) ON DELETE CASCADE'
);
$pdo->exec('SET SESSION sql_mode = ""');

foreach ([1, 2, 3] as $g) {
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($g, 'group$g')");
}
// Node 11 and 12 in group 1 (11 is the master), node 21 in group 2, 31 in 3.
foreach ([[11, 1, 1], [12, 1, 0], [21, 2, 1], [31, 3, 1]] as [$id, $g, $m]) {
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, '
        . "`ngmIsEnabled`, `ngmHostname`) VALUES ($id, 'node$id', $g, $m, 1, '10.0.0.$id')"
    );
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'hosta'), (2, 'hostb')");

$newImage = static function (int $id, array $groups, int $primary) use ($pdo): void {
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES ($id, 'img$id', 'img$id')");
    foreach ($groups as $g) {
        $p = $g === $primary ? 1 : 0;
        $pdo->exec(
            'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
            . "VALUES ($id, $g, $p)"
        );
    }
};
$flags = static function (int $id) use ($pdo): array {
    return $pdo->query(
        "SELECT `igaStorageGroupID`, `igaNewest` FROM `imageGroupAssoc` WHERE `igaImageID` = $id "
        . 'ORDER BY `igaStorageGroupID`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$newTask = static function (int $image, int $node, int $type, int $state, int $host = 1) use ($pdo): int {
    $pdo->exec(
        'INSERT INTO `tasks` (`taskImageID`, `taskNFSMemberID`, `taskTypeID`, `taskStateID`, `taskHostID`) '
        . "VALUES ($image, $node, $type, $state, $host)"
    );
    return (int)$pdo->lastInsertId();
};

// --- the source ------------------------------------------------------------
$newImage(1, [1, 2, 3], 1);
$t->check('1: no flag: the source is the primary group', 1 === ImageSource::sourceGroupID(1));
$t->check(
    '1b: no flag: only the primary group is the source',
    ImageSource::isSource(1, 1) && !ImageSource::isSource(2, 1) && !ImageSource::isSource(3, 1)
);
$t->check('1c: an image with no id: every group is a source', ImageSource::isSource(2, 0));
$t->check('1d: an image with no group has source 0', 0 === ImageSource::sourceGroupID(99));

$t->check('2: promote(2) returns group 0, flag 0 (nothing was flagged)', ['group' => 0, 'flag' => 0] === ImageSource::promote(1, 2));
$t->check('2b: group 2 is the only flagged row, and it is 2 (landing)', [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(1)));
$t->check(
    '2c: the source is group 2, and not the primary group',
    2 === ImageSource::sourceGroupID(1) && ImageSource::isSource(2, 1) && !ImageSource::isSource(1, 1)
);
$t->check(
    '2d: Image::isReplicationSource() follows it',
    Image::isReplicationSource(2, 1) && !Image::isReplicationSource(1, 1)
);
$t->check('3: promote(3) returns the group that held the flag (2), at flag 2', ['group' => 2, 'flag' => 2] === ImageSource::promote(1, 3));
$t->check('3b: the flag moved: group 3 only', [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1)));
$t->check('4: promote(primary) returns group 3 and clears every flag', 3 === (ImageSource::promote(1, 1)['group'] ?? null));
$t->check(
    '4b: the source is the primary group again, with no flag set',
    [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(1)) && 1 === ImageSource::sourceGroupID(1)
);

// The association goes: the flag goes with it.
ImageSource::promote(1, 2);
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2');
$t->check('5: the flagged association is deleted: the source is the primary group', 1 === ImageSource::sourceGroupID(1));
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 2, 0)'
);
$t->check(
    '5b: the group is added again: the flag does not come back',
    1 === ImageSource::sourceGroupID(1) && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(1))
);

// The group is deleted: CASCADE removes the row.
ImageSource::promote(1, 3);
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 3');
$t->check(
    '6: the flagged group is deleted: the source is the primary group',
    1 === ImageSource::sourceGroupID(1) && [1 => 0, 2 => 0] === array_map('intval', $flags(1))
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (3, 'group3')");
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 3, 0)'
);

// The primary group changes: the flag stays where it is.
ImageSource::promote(1, 2);
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = (`igaStorageGroupID` = 3) WHERE `igaImageID` = 1');
$t->check(
    '7: the primary group changes to 3: the flag stays on group 2 and the source is still 2',
    2 === ImageSource::sourceGroupID(1) && [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(1))
);
$t->check('7b: promote(3) is now the primary group: it clears the flag', 2 === (ImageSource::promote(1, 3)['group'] ?? null)
    && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(1)));
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = (`igaStorageGroupID` = 1) WHERE `igaImageID` = 1');

// promote() into a group the image lacks.
$newImage(2, [1], 1);
$t->check('8: promote into a group the image lacks returns null', null === ImageSource::promote(2, 2));
$t->check('8b: it changed nothing', [1 => 0] === array_map('intval', $flags(2)));
$t->check('8c: an image with no row returns null', null === ImageSource::promote(98, 1));

// One image, one flag: a second promote moves it.
ImageSource::promote(1, 2);
ImageSource::promote(1, 3);
$t->check('9: one image holds one flag', 2 === array_sum($flags(1)) && 1 === count(array_filter($flags(1))));
ImageSource::promote(1, 1);

// --- revert ----------------------------------------------------------------
$prev = ImageSource::promote(1, 2);
$t->check('10: revert puts back the flag that promote replaced (none)', true === ImageSource::revert(1, (int)$prev['group'], 2, (int)$prev['flag'])
    && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(1)));
ImageSource::promote(1, 3);
ImageSource::landed(1, 3);
$prev = ImageSource::promote(1, 2);
$t->check('10b: promote returned 3, and its previous flag 1 (landed)', ['group' => 3, 'flag' => 1] === $prev);
$t->check('10c (*): revert puts a landed flag back on 3 as landed (1)', true === ImageSource::revert(1, 3, 2, $prev['flag'])
    && [1 => 0, 2 => 0, 3 => 1] === array_map('intval', $flags(1)));
$since = $pdo->query('SELECT `igaNewestSince` FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 3')->fetchColumn();
$t->check('10c2: a restored 1 has no igaNewestSince', null === $since || false === $since);
// A previous 2 stays 2, and its clock restarts.
ImageSource::promote(1, 3);
$prev = ImageSource::promote(1, 2);
$t->check('10c3: promote reports the previous flag 2 (landing)', ['group' => 3, 'flag' => 2] === $prev);
$t->check('10c4 (*): revert puts a landing flag back on 3 as landing (2), with a time', true === ImageSource::revert(1, 3, 2, $prev['flag'])
    && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1))
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaNewest` = 2 AND `igaNewestSince` IS NOT NULL')->fetchColumn());
$t->check('10c5: revert with previous flag 0 writes 2, the safe side', (function () use ($flags) {
    ImageSource::landed(1, 3);
    ImageSource::promote(1, 2);
    return true === ImageSource::revert(1, 3, 2, 0) && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1));
})());
// Another capture landed since: the flag is not ours any more.
ImageSource::promote(1, 2);
ImageSource::promote(1, 3);
$t->check(
    '10d: revert is conditional: a later capture keeps its flag',
    false === ImageSource::revert(1, 0, 2, 0) && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1))
);
// A promote into the primary group left no flag. Revert restores the old one.
ImageSource::landed(1, 3);
$prev = ImageSource::promote(1, 1);
$t->check('10e: promote(primary) returned 3 with flag 1', ['group' => 3, 'flag' => 1] === $prev);
$t->check('10f (*): revert of a primary promote restores the flag on 3 as landed (1)', true === ImageSource::revert(1, 3, 1, $prev['flag'])
    && [1 => 0, 2 => 0, 3 => 1] === array_map('intval', $flags(1)));
ImageSource::promote(1, 1);
$t->check('10g: promote(primary) clears the time of every row', 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaNewestSince` IS NOT NULL')->fetchColumn());

// --- a capture pending into a group ---------------------------------------
$queued = TaskState::getQueuedState();
$checked = TaskState::getCheckedInState();
$progress = TaskState::getProgressState();
$states = [
    'queued' => $queued, 'checked-in' => $checked, 'in progress' => $progress,
    'queued (state 0)' => 0,
];
foreach ($states as $label => $state) {
    $pdo->exec('DELETE FROM `tasks`');
    $newTask(1, 21, TaskType::CAPTURE, $state);
    $t->check("11: a $label capture on a node of group 2 lists group 2", [2] === ImageSource::pendingCaptureGroupIDs(1));
}
$pdo->exec('DELETE FROM `tasks`');
$newTask(1, 21, TaskType::CAPTURE_DEBUG, $progress);
$t->check('11b: a CAPTURE_DEBUG task counts', [2] === ImageSource::pendingCaptureGroupIDs(1));
$pdo->exec('DELETE FROM `tasks`');
$newTask(1, 12, TaskType::CAPTURE, $queued);
$newTask(1, 21, TaskType::CAPTURE, $queued, 2);
$t->check(
    '11c: two captures list both groups, by the node, lowest first',
    [1, 2] === ImageSource::pendingCaptureGroupIDs(1)
);
foreach (
    [
        'complete' => TaskState::getCompleteState(),
        'canceled' => TaskState::getCancelledState(),
        'failed' => TaskState::getFailedState(),
    ] as $label => $state
) {
    $pdo->exec('DELETE FROM `tasks`');
    $newTask(1, 21, TaskType::CAPTURE, $state);
    $t->check("12: a $label capture is not pending", [] === ImageSource::pendingCaptureGroupIDs(1));
}
$pdo->exec('DELETE FROM `tasks`');
$id = $newTask(1, 21, TaskType::CAPTURE, $queued);
$pdo->exec("DELETE FROM `tasks` WHERE `taskID` = $id");
$t->check('12b: a deleted task is not pending', [] === ImageSource::pendingCaptureGroupIDs(1));
$newTask(1, 21, TaskType::DEPLOY, $progress);
$t->check('12c: a deploy is not a capture', [] === ImageSource::pendingCaptureGroupIDs(1));
$pdo->exec('DELETE FROM `tasks`');
$newTask(5, 21, TaskType::CAPTURE, $progress);
$t->check('12d: another image\'s capture is not pending for this one', [] === ImageSource::pendingCaptureGroupIDs(1));

// Keys on the node: the task's group column is not the answer.
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec(
    'INSERT INTO `tasks` (`taskImageID`, `taskNFSMemberID`, `taskNFSGroupID`, `taskTypeID`, `taskStateID`, `taskHostID`) '
    . 'VALUES (1, 21, 1, ' . TaskType::CAPTURE . ", $queued, 1)"
);
$t->check('13: the node decides, not task.storagegroupID', [2] === ImageSource::pendingCaptureGroupIDs(1));

// --- pushAllowed -----------------------------------------------------------
$pdo->exec('DELETE FROM `tasks`');
$t->check('14: no capture pending: a push from the source (group 1) into group 2 is allowed', ImageSource::pushAllowed(1, 2, 1));
$t->check(
    '14b: a group pass from the source (group 1) is allowed, from group 2 is not',
    ImageSource::pushAllowed(1, 2, 1) && !ImageSource::pushAllowed(1, 3, 2)
);
$newTask(1, 21, TaskType::CAPTURE, $progress);
$t->check(
    '14c: a capture pending into group 2 refuses a push into group 2, and only that one',
    !ImageSource::pushAllowed(1, 2, 1) && ImageSource::pushAllowed(1, 3, 1)
);
$t->check('14d: another image is not held', ImageSource::pushAllowed(2, 2, 1));
$pdo->exec('DELETE FROM `tasks`');
ImageSource::promote(1, 2);
$t->check(
    '14e: after promote(2) the old primary group is no longer a source to push from',
    !ImageSource::pushAllowed(1, 3, 1) && ImageSource::pushAllowed(1, 1, 2)
);
$t->check(
    '14f: the branch sender (group 2) may push into the primary group only, not into group 3',
    ImageSource::pushAllowed(1, 1, 2) && !ImageSource::pushAllowed(1, 3, 2)
);
$t->check(
    '14g: isBranchSender: group 2 yes; the primary group and group 3 no',
    ImageSource::isBranchSender(1, 2) && !ImageSource::isBranchSender(1, 1) && !ImageSource::isBranchSender(1, 3)
);
$t->check(
    '14h: sendsToHubOnly: from group 2 to group 3 yes, to group 1 no; from group 3 no',
    ImageSource::sendsToHubOnly(1, 2, 3) && !ImageSource::sendsToHubOnly(1, 2, 1) && !ImageSource::sendsToHubOnly(1, 3, 1)
);
ImageSource::promote(1, 1);
$t->check(
    '14i: no flag: nobody is a branch sender and the primary group sends to every group',
    !ImageSource::isBranchSender(1, 2) && !ImageSource::sendsToHubOnly(1, 1, 3) && ImageSource::pushAllowed(1, 3, 1)
);

// --- pushAllowed and the data state (#3690) --------------------------------
$pdo->exec('DELETE FROM `tasks`');
$state = static function (int $value) use ($pdo): void {
    $pdo->exec("UPDATE `images` SET `imageDataState` = $value WHERE `imageID` = 1");
};
$state(0);
$t->check('14j: state 0: the source pushes as before', ImageSource::pushAllowed(1, 3, 1));
foreach ([1, 2] as $value) {
    $state($value);
    $t->check("14k: state $value: no push into group 3", !ImageSource::pushAllowed(1, 3, 1));
    $t->check("14k2: state $value: no push into group 2", !ImageSource::pushAllowed(1, 2, 1));
    $t->check("14k3: state $value: another image is not held", ImageSource::pushAllowed(2, 2, 1));
}
$state(0);
$t->check('14l: back at state 0: the push is allowed again', ImageSource::pushAllowed(1, 3, 1));
// The id 98 has no image row. From group 0, its source, no other rule refuses
// it, so only the missing row can.
$t->check(
    '14m: the control: no source, hub or capture rule refuses image 98',
    ImageSource::isSource(0, 98) && !ImageSource::sendsToHubOnly(98, 0, 3)
        && [] === ImageSource::pendingCaptureGroupIDs(98)
);
$t->check('14m2: an image with no row: no push', !ImageSource::pushAllowed(98, 3, 0));

// --- two masters in the source group (#4582) -------------------------------
$pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1');
$to = static function (int $group) {
    return (object)['storagegroupID' => $group, 'ip' => "10.0.0.$group", 'ftppath' => '/images'];
};
$t->check('15: no capture since the compare began: the copy starts', ImageSource::fillAllowed(1, $to(1), 'img1', 5));
$t->check('15b: a capture landed since then, or the image is gone', !ImageSource::fillAllowed(1, $to(1), 'img1', 4) && !ImageSource::fillAllowed(99, $to(1), 'img99', 0));
$newTask(1, 11, TaskType::CAPTURE, $queued);
$t->check('15c: a capture is pending into group 1: only that group waits', !ImageSource::fillAllowed(1, $to(1), 'img1', 5) && ImageSource::fillAllowed(1, $to(2), 'img1', 5));
$pdo->exec('DELETE FROM `tasks`');
// The checkout holds the lock from before the task is Complete until the new
// generation is saved. In between nothing is pending and the generation is old.
$checkout = new \PDO(getenv('FOG_TEST_DSN') . ';dbname=' . $pdo->query('SELECT DATABASE()')->fetchColumn(), (string)getenv('FOG_TEST_USER'), (string)getenv('FOG_TEST_PASS'));
$name = $checkout->quote('fog_landing_' . md5($pdo->query('SELECT DATABASE()')->fetchColumn() . '|image|1'));
$held = $checkout->query("SELECT GET_LOCK($name, 0)")->fetchColumn();
$t->check('15g: a capture lands now: the copy does not start', '1' === (string)$held && !ImageSource::fillAllowed(1, $to(1), 'img1', 5));
$checkout->query("SELECT RELEASE_LOCK($name)")->fetchColumn();
$t->check('15h: the lock is free again, also for the next checkout', ImageSource::fillAllowed(1, $to(1), 'img1', 5) && '1' === (string)$checkout->query("SELECT GET_LOCK($name, 0)")->fetchColumn());
// The replicator of a storage node is on the node database (ADR 0063). It asks
// for the lock of the checkout, which is on the main database.
$main = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$nodeDb = NodeReadSchema::nodeDb($main);
$pdo->exec("CREATE DATABASE `$nodeDb`");
register_shutdown_function(static function () use ($pdo, $nodeDb) {
    $pdo->exec("DROP DATABASE IF EXISTS `$nodeDb`");
});
foreach (['tasks', 'nfsGroupMembers', 'images'] as $table) {
    $pdo->exec("CREATE VIEW `$nodeDb`.`$table` AS SELECT * FROM `$main`.`$table`");
}
$pdo->exec("USE `$nodeDb`");
$refused = !ImageSource::fillAllowed(1, $to(1), 'img1', 5);
$checkout->query("SELECT RELEASE_LOCK($name)")->fetchColumn();
$allowed = ImageSource::fillAllowed(1, $to(1), 'img1', 5);
$pdo->exec("USE `$main`");
$t->check('15j: from a storage node: the copy waits while a capture lands, and then starts', $refused && $allowed);
unset($checkout);
// A read that fails is not "none pending".
$pdo->exec('RENAME TABLE `tasks` TO `tasks_gone`');
foreach (['pendingCaptureGroupIDs' => [1], 'pushAllowed' => [1, 2, 1], 'fillAllowed' => [1, $to(1), 'img1', 5]] as $method => $args) {
    $got = 'answered';
    try {
        call_user_func_array([ImageSource::class, $method], $args);
    } catch (\Throwable $e) {
        $got = 'threw';
    }
    $t->check("15i: $method() throws when the tasks cannot be read", 'threw' === $got);
}
$pdo->exec('RENAME TABLE `tasks_gone` TO `tasks`');
$many = static function (int $image) {
    try {
        return ImageSource::hasManyMasters($image);
    } catch (\RuntimeException $e) {
        return 'not known';
    }
};
$t->check('15d: one enabled master', false === $many(1));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 12");
$t->check('15e: two enabled masters', true === $many(1));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` IN (11, 12)");
$t->check('15f: no enabled master, or no group: not known, so not "one"', 'not known' === $many(1) && 'not known' === $many(99));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 11");

// --- assertLandable --------------------------------------------------------
// A node as StorageNode answers get(), read from the table. A real
// StorageNode load joins tables this test does not build.
$node = static function (int $id) use ($pdo) {
    $row = $pdo->query(
        "SELECT `ngmIsEnabled`, `ngmIsMasterNode` FROM `nfsGroupMembers` WHERE `ngmID` = $id"
    )->fetch(\PDO::FETCH_ASSOC);
    return new class ($row) {
        private $row;
        public function __construct($row)
        {
            $this->row = $row;
        }
        public function isValid()
        {
            return is_array($this->row);
        }
        public function get($key)
        {
            return 'isEnabled' === $key ? ($this->row['ngmIsEnabled'] ?? 0) : ($this->row['ngmIsMasterNode'] ?? 0);
        }
    };
};
$ok = true;
try {
    ImageSource::assertLandable($node(21));
} catch (\Throwable $e) {
    $ok = false;
}
$t->check('15: an enabled master node can take a capture', $ok);
foreach ([12 => 'a node that is not a master', 99 => 'a node that does not exist'] as $nid => $label) {
    $threw = false;
    try {
        ImageSource::assertLandable($node($nid));
    } catch (\Exception $e) {
        $threw = true;
    }
    $t->check("15b: $label is refused", $threw);
}
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = 0 WHERE `ngmID` = 31');
$threw = false;
try {
    ImageSource::assertLandable($node(31));
} catch (\Exception $e) {
    $threw = true;
}
$t->check('15c: a disabled master is refused', $threw);

// --- activeCapture ---------------------------------------------------------
$pdo->exec('DELETE FROM `tasks`');
$t->check('16: no capture: null', null === ImageSource::activeCapture(1, 2));
$newTask(1, 21, TaskType::CAPTURE, $queued, 1);
$active = ImageSource::activeCapture(1, 2);
$t->check('16b: host 1 has a capture: host 2 is told its name', 'hosta' === $active);
$refusal = '';
try {
    ImageSource::assertNoOtherCapture(1, 'img1', 2);
} catch (\Exception $e) {
    $refusal = $e->getMessage();
}
$t->check(
    '16b2: the refusal names the image and the host',
    'Image img1 already has a capture task (host hosta). Cancel it first.' === $refusal
);
$refusal = '';
try {
    ImageSource::assertNoOtherCapture(1, 'img1', 1);
} catch (\Exception $e) {
    $refusal = $e->getMessage();
}
$t->check('16b3: the asking host\'s own capture does not refuse', '' === $refusal);
$t->check('16c: the asking host\'s own task is not a conflict', null === ImageSource::activeCapture(1, 1));
$pdo->exec('DELETE FROM `tasks`');
$newTask(1, 21, TaskType::DEPLOY, $progress, 1);
$t->check('16d: a deploy is not a conflict', null === ImageSource::activeCapture(1, 2));
$pdo->exec('DELETE FROM `tasks`');
$newTask(1, 21, TaskType::CAPTURE_DEBUG, $progress, 1);
$t->check('16e: a debug capture is a conflict', null !== ImageSource::activeCapture(1, 2));
$pdo->exec('DELETE FROM `tasks`');
$newTask(1, 21, TaskType::CAPTURE, TaskState::getCancelledState(), 1);
$t->check('16f: a canceled capture is not a conflict', null === ImageSource::activeCapture(1, 2));

// --- handBack (D6): the branch gives the source back to the primary ---------
$newImage(8, [1, 2, 3], 1);
$pdo->exec('UPDATE `images` SET `imageGeneration` = 4 WHERE `imageID` = 8');
$pdo->exec('DELETE FROM `tasks`');
ImageSource::promote(8, 2);
// The window of a capture that has committed (the task is Complete, nothing
// is pending, the generation is what the compare saw) but whose upload has
// not moved yet: the flag is 2, and only a 1 may be handed back.
$t->check(
    '17-landing: handBack refuses while the flag is 2 (landing), though no capture is pending and the generation matches',
    false === ImageSource::handBack(8, 2, 4) && 2 === ImageSource::sourceGroupID(8)
        && [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(8))
);
$t->check(
    '17-landing b: a landing flag still holds the newest copy (source, image list)',
    ImageSource::isSource(2, 8) && in_array(8, ImageSource::sourceImageIDs(2), true)
);
$t->check('17-landing c: landed() turns the 2 into a 1', true === ImageSource::landed(8, 2) && [1 => 0, 2 => 1, 3 => 0] === array_map('intval', $flags(8)));
$t->check('17-landing d: landed() is conditional: a second call changes nothing', false === ImageSource::landed(8, 2) && false === ImageSource::landed(8, 3));
$t->check('17: handBack with the flag landed, the generation and no capture clears it', true === ImageSource::handBack(8, 2, 4));
$t->check(
    '17b: the source is the primary group again, and no row is flagged',
    1 === ImageSource::sourceGroupID(8) && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(8))
);
$t->check('17c: a second handBack changes nothing and says so', false === ImageSource::handBack(8, 2, 4));

ImageSource::promote(8, 2);
ImageSource::landed(8, 2);
$t->check('17d: the generation moved since the compare: not cleared', false === ImageSource::handBack(8, 2, 3));
$t->check('17e: the flag is still on group 2', 2 === ImageSource::sourceGroupID(8));

$newTask(8, 21, TaskType::CAPTURE, $queued, 1);
$t->check('17f: a capture is queued for the image: not cleared', false === ImageSource::handBack(8, 2, 4));
$pdo->exec('DELETE FROM `tasks`');
$newTask(8, 11, TaskType::CAPTURE_DEBUG, $progress, 1);
$t->check('17g: a debug capture in progress, even into the primary group: not cleared', false === ImageSource::handBack(8, 2, 4));
$pdo->exec('DELETE FROM `tasks`');
$newTask(8, 21, TaskType::DEPLOY, $progress, 1);
$newTask(8, 21, TaskType::CAPTURE, TaskState::getCancelledState(), 1);
$t->check('17h: a deploy and a canceled capture do not hold it', true === ImageSource::handBack(8, 2, 4));

ImageSource::promote(8, 3);
ImageSource::landed(8, 3);
$t->check('17i: the flag moved to group 3: a handBack from group 2 changes nothing', false === ImageSource::handBack(8, 2, 4) && 3 === ImageSource::sourceGroupID(8));
$t->check(
    '17j: sourceImageIDs lists the images whose newest copy is in the group',
    in_array(8, ImageSource::sourceImageIDs(3), true)
        && !in_array(8, ImageSource::sourceImageIDs(1), true) && !in_array(8, ImageSource::sourceImageIDs(2), true)
);

// --- a stuck landing (#2961) -------------------------------------------------
$newImage(9, [1, 2, 3], 1);
$pdo->exec('DELETE FROM `tasks`');
$age = static function (int $image, int $group, int $minutes) use ($pdo): void {
    $pdo->exec(
        "UPDATE `imageGroupAssoc` SET `igaNewestSince` = NOW() - INTERVAL $minutes MINUTE "
        . "WHERE `igaImageID` = $image AND `igaStorageGroupID` = $group"
    );
};
ImageSource::promote(9, 2);
$t->check('18: promote sets the time on the flagged row only', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 9 AND `igaNewestSince` IS NOT NULL AND `igaStorageGroupID` = 2')->fetchColumn()
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 9 AND `igaNewestSince` IS NOT NULL')->fetchColumn());
$t->check('18b: a fresh 2 is not stuck', null === ImageSource::stuckLanding(9) && [] === ImageSource::stuckLandingImageIDs());
$age(9, 2, 14);
$t->check('18c: a 2 of 14 minutes is not stuck', null === ImageSource::stuckLanding(9));
$age(9, 2, 16);
$stuck = ImageSource::stuckLanding(9);
$t->check(
    '18d (*): a 2 of 16 minutes with no capture is stuck, with the group, its name and its master',
    is_array($stuck) && 2 === $stuck['group'] && 'group2' === $stuck['name'] && 'node21' === $stuck['node']
        && !array_key_exists('ip', $stuck) && '' !== $stuck['since'] && [9] === ImageSource::stuckLandingImageIDs()
);
$newTask(9, 21, TaskType::CAPTURE, $queued, 1);
$t->check('18e (*): a capture pending for the image lifts it', null === ImageSource::stuckLanding(9) && [] === ImageSource::stuckLandingImageIDs());
$t->check('18f (*): confirmLanding refuses while a capture is pending', false === ImageSource::confirmLanding(9, 2)
    && false === ImageSource::usePrimaryCopy(9, 2) && [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(9)));
$pdo->exec('DELETE FROM `tasks`');
$t->check('18g (*): confirmLanding for another group changes nothing', false === ImageSource::confirmLanding(9, 3)
    && false === ImageSource::usePrimaryCopy(9, 3) && [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(9)));
$t->check('18h (*): confirmLanding on the stuck row turns 2 into 1', true === ImageSource::confirmLanding(9, 2)
    && [1 => 0, 2 => 1, 3 => 0] === array_map('intval', $flags(9)));
$t->check('18i (*): a 1 is not stuck: both actions refuse', false === ImageSource::confirmLanding(9, 2)
    && false === ImageSource::usePrimaryCopy(9, 2) && null === ImageSource::stuckLanding(9));
$t->check('18i2 (*): the confirmed copy is a new generation', 1 === (int)$pdo->query('SELECT `imageGeneration` FROM `images` WHERE `imageID` = 9')->fetchColumn());
$t->check('18j: the confirmed copy hands back like any landed one', true === ImageSource::handBack(9, 2, 1)
    && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(9)));
ImageSource::promote(9, 3);
$t->check('18k (*): a fresh 2 refuses both actions', false === ImageSource::confirmLanding(9, 3) && false === ImageSource::usePrimaryCopy(9, 3));
$age(9, 3, 30);
$t->check('18l (*): usePrimaryCopy on the stuck row clears the flag and the time, the primary group is the source',
    true === ImageSource::usePrimaryCopy(9, 3) && 1 === ImageSource::sourceGroupID(9)
    && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(9))
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 9 AND `igaNewestSince` IS NOT NULL')->fetchColumn());
$t->check('18m: a second usePrimaryCopy changes nothing', false === ImageSource::usePrimaryCopy(9, 3));

// --- handBackVerified (D6): the main server decides for a storage node -------
// Image 10: primary group 1 (master 11), branch group 2 (master 21), group 3.
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaNewest` = 0');
$newImage(10, [1, 2, 3], 1);
$row = static function (int $node, array $set = []) use ($pdo): void {
    $set += ['ivGeneration' => 5, 'ivState' => 'verified', 'ivRequested' => 0, 'ivLastSuccessGeneration' => 5];
    // After the landing unless the check says otherwise.
    $time = $set['at'] ?? 'NOW() + INTERVAL 1 MINUTE';
    unset($set['at']);
    $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = 10 AND `ivNodeID` = $node");
    $pdo->prepare(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivLastSuccess`, `' . implode('`, `', array_keys($set)) . '`) '
        . "VALUES (10, $node, $time, " . implode(', ', array_fill(0, count($set), '?')) . ')'
    )->execute(array_values($set));
};
// Both copies verified after the landing: the state each case then changes.
$ready = static function () use ($pdo, $row): void {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `imageVerifications`');
    $pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 10');
    $pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = IF(`igaStorageGroupID` = 1, 1, 0) WHERE `igaImageID` = 10');
    ImageSource::promote(10, 2);
    ImageSource::landed(10, 2);
    $row(11);
    $row(21);
};
$kept = static function () use ($flags): bool {
    return [] === ImageSource::handBackVerified()
        && [1 => 0, 2 => 1, 3 => 0] === array_map('intval', $flags(10));
};
$ready();
$t->check(
    '19 (*): both masters verified at the current generation: the image is handed back, by name',
    [10 => 'img10'] === ImageSource::handBackVerified()
        && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(10)) && 1 === ImageSource::sourceGroupID(10)
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` = 10 AND `igaNewestSince` IS NOT NULL')->fetchColumn()
);
$t->check('19b: a second call changes nothing', [] === ImageSource::handBackVerified());
foreach ([11 => 'primary', 21 => 'branch'] as $node => $which) {
    foreach ([
        'has no row' => null,
        'failed' => ['ivState' => 'failed'],
        'is pending (a repair or a request)' => ['ivState' => 'pending', 'ivRequested' => 2],
        'is verified and a check is due' => ['ivRequested' => 2],
        'is verified for the old generation' => ['ivGeneration' => 4, 'ivLastSuccessGeneration' => 4],
        'was verified before the copy landed' => ['at' => 'NOW() - INTERVAL 1 DAY'],
    ] as $why => $set) {
        $ready();
        null === $set
            ? $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivNodeID` = $node")
            : $row($node, $set);
        $t->check("19c: the copy of the $which master $why: the branch stays the source", $kept());
    }
}
$ready();
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaNewest` = 2 WHERE `igaImageID` = 10 AND `igaStorageGroupID` = 2');
$t->check('19d: the copy is landing: kept', [] === ImageSource::handBackVerified() && [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(10)));
$ready();
$newTask(10, 21, TaskType::CAPTURE, $queued, 1);
$t->check('19e: a capture is pending: kept', $kept());
$ready();
$pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 10');
$row(11, ['ivGeneration' => 0, 'ivLastSuccessGeneration' => 0]);
$row(21, ['ivGeneration' => 0, 'ivLastSuccessGeneration' => 0]);
$t->check('19f: generation 0: kept', $kept());
$ready();
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 11");
$t->check('19g: the primary group has no enabled master: kept', $kept());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 11");
$ready();
$row(12);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 12");
$t->check('19h: two enabled masters in the primary group, each copy verified: kept (#4582)', $kept());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 12");
$t->check('19i: one of them is a normal node now: handed back', [10 => 'img10'] === ImageSource::handBackVerified());
$ready();
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 12");
$t->check('19h: a second enabled master of the primary group is not verified: kept', $kept());
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 12");
$ready();
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = IF(`igaStorageGroupID` = 3, 1, 0) WHERE `igaImageID` = 10');
$t->check('19i: the primary group changed to one that is not verified: kept', $kept());
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = 0 WHERE `igaImageID` = 10');
$t->check('19j: no row is marked primary: kept', $kept());

$t->finish();
