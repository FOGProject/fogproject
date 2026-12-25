<?php
/**
 * An ended file deletion does not stop the delete of its storage group, and
 * one that must still run does (#3727), against a real scratch database.
 *
 * THE RISK. fileDeleteQueue.fdqStorageGroupID is a RESTRICT key. A completed
 * or a canceled row stays in the table, so the group could never be deleted
 * in the UI. The UI deletes through StorageGroup::destroy(), and the REST and
 * mass delete go through Route::deletemass().
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/storage-group-delete-ended-queue-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage group delete ended queue db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('storage-group-delete-ended-queue-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$done = (int)TaskState::getCompleteState();
$gone = (int)TaskState::getCancelledState();
$busy = (int)TaskState::getProgressState();
$wait = (int)TaskState::getQueuedState();
$t->check('the four states differ', 4 === count(array_unique([$done, $gone, $busy, $wait])));

// Group => the states of its file deletions. Group 27 also has a node.
$groups = [21 => [$done, $gone], 22 => [$done, $gone], 23 => [$done, $wait], 24 => [$busy], 25 => [$done], 26 => [$gone], 27 => [$done]];
$addGroup = $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)');
$addRow = $pdo->prepare(
    "INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`) VALUES ('p', 'image', ?, ?)"
);
foreach ($groups as $id => $states) {
    $addGroup->execute([$id, "group-$id"]);
    foreach ($states as $state) {
        $addRow->execute([$id, $state]);
    }
}
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`)'
    . " VALUES (71, 'node-71', 27, '/images', '/images', 'node', '', '')"
);
// The two keys, by the name and action that the shipped map gives them.
foreach (\FOG\Db\SchemaReconciler::constraints() as $rel) {
    if ('nfsGroups' === $rel['parent'] && in_array($rel['child'], ['fileDeleteQueue', 'nfsGroupMembers'], true)) {
        $pdo->exec("DELETE FROM `{$rel['child']}` WHERE `{$rel['column']}` NOT IN (SELECT `ngID` FROM `nfsGroups`)");
        $pdo->exec(
            "ALTER TABLE `{$rel['child']}` ADD CONSTRAINT `" . \FOG\Db\SchemaReconciler::constraintName($rel) . '`'
            . " FOREIGN KEY (`{$rel['column']}`) REFERENCES `nfsGroups` (`ngID`) ON DELETE {$rel['action']}"
        );
    }
}

$rows = static function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqStorageGroupID` = $id")->fetchColumn();
};
$exists = static function (int $id) use ($pdo): bool {
    return 1 === (int)$pdo->query("SELECT COUNT(*) FROM `nfsGroups` WHERE `ngID` = $id")->fetchColumn();
};
// By a variable name: phpstan takes StorageGroup for the stub of another test.
$class = 'StorageGroup';
$ui = static function (int $id) use ($class): void {
    try {
        \FOG\Base\FOGBase::getClass($class, $id)->destroy();
    } catch (\Throwable $e) {
        // A refused delete. The checks read the tables.
    }
};
$ui(21);
$t->check('UI: a group with only ended file deletions is deleted', !$exists(21) && 0 === $rows(21));
$t->check('and the rows of other groups stay', 2 === $rows(22) && 1 === $rows(25) && 1 === $rows(26));

Route::deletemass('storagegroup', ['id' => [25, 26]]);
$t->check('mass delete: two such groups are deleted', !$exists(25) && !$exists(26));

$ui(23);
$t->check('UI: a group with a queued deletion stays, with all its rows', $exists(23) && 2 === $rows(23));
$ui(24);
$t->check('a group with a running deletion stays', $exists(24) && 1 === $rows(24));
$ui(27);
$t->check('a group with a storage node stays, and keeps its ended row', $exists(27) && 1 === $rows(27));
$t->check('a group that nobody deleted stays', $exists(22) && 2 === $rows(22));

$t->finish();
