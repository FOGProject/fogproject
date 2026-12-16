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
 *    cancelled or failed task, a deleted task or a deploy;
 *  - pushAllowed() follows the pending set and the source;
 *  - revert() puts the flag back, and only while the flag is what promote()
 *    left;
 *  - promote() into a group the image lacks changes nothing;
 *  - activeCapture() names another host's capture, and skips the asking host.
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

use FOG\Items\Image;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Util\ImageSource;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The tables of the manifest, as they ship.
$manifest = require $web . '/commons/schema-expected.php';
// hookEvents: the state getters register their hook events there.
foreach (['hookEvents', 'os', 'imagePartitionTypes', 'imageTypes', 'architectures', 'nfsGroups', 'nfsGroupMembers', 'images', 'hosts', 'tasks', 'imageGroupAssoc'] as $table) {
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

$t->check('2: promote(2) returns 0 (nothing was flagged)', 0 === ImageSource::promote(1, 2));
$t->check('2b: group 2 is the only flagged row, and it is 2 (landing)', [1 => 0, 2 => 2, 3 => 0] === array_map('intval', $flags(1)));
$t->check(
    '2c: the source is group 2, and not the primary group',
    2 === ImageSource::sourceGroupID(1) && ImageSource::isSource(2, 1) && !ImageSource::isSource(1, 1)
);
$t->check(
    '2d: Image::isReplicationSource() follows it',
    Image::isReplicationSource(2, 1) && !Image::isReplicationSource(1, 1)
);
$t->check('3: promote(3) returns the group that held the flag (2)', 2 === ImageSource::promote(1, 3));
$t->check('3b: the flag moved: group 3 only', [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1)));
$t->check('4: promote(primary) returns 3 and clears every flag', 3 === ImageSource::promote(1, 1));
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
$t->check('7b: promote(3) is now the primary group: it clears the flag', 2 === ImageSource::promote(1, 3)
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
$t->check('10: revert puts back the flag that promote replaced (none)', true === ImageSource::revert(1, (int)$prev, 2)
    && [1 => 0, 2 => 0, 3 => 0] === array_map('intval', $flags(1)));
ImageSource::promote(1, 3);
$prev = ImageSource::promote(1, 2);
$t->check('10b: promote returned 3', 3 === $prev);
$t->check('10c: revert puts the flag back on 3 as landing (2), never as landed (1)', true === ImageSource::revert(1, 3, 2)
    && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1)));
// Another capture landed since: the flag is not ours any more.
ImageSource::promote(1, 2);
ImageSource::promote(1, 3);
$t->check(
    '10d: revert is conditional: a later capture keeps its flag',
    false === ImageSource::revert(1, 0, 2) && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1))
);
// A promote into the primary group left no flag. Revert restores the old one.
$prev = ImageSource::promote(1, 1);
$t->check('10e: promote(primary) returned 3', 3 === $prev);
$t->check('10f: revert of a primary promote restores the flag on 3 as landing (2)', true === ImageSource::revert(1, 3, 1)
    && [1 => 0, 2 => 0, 3 => 2] === array_map('intval', $flags(1)));
ImageSource::promote(1, 1);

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
        'cancelled' => TaskState::getCancelledState(),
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
$t->check('16f: a cancelled capture is not a conflict', null === ImageSource::activeCapture(1, 2));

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
    '17-landing b: a landing flag still holds the newest copy (source, flagged list)',
    ImageSource::isSource(2, 8) && [8] === ImageSource::flaggedImageIDs(2)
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
$t->check('17h: a deploy and a cancelled capture do not hold it', true === ImageSource::handBack(8, 2, 4));

ImageSource::promote(8, 3);
ImageSource::landed(8, 3);
$t->check('17i: the flag moved to group 3: a handBack from group 2 changes nothing', false === ImageSource::handBack(8, 2, 4) && 3 === ImageSource::sourceGroupID(8));
$t->check(
    '17j: flaggedImageIDs lists the images whose newest copy is in the group',
    [8] === ImageSource::flaggedImageIDs(3) && [] === ImageSource::flaggedImageIDs(2)
);

$t->finish();
