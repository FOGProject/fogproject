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

// A refused delete answers 409 and exits, so each delete runs in a child of
// this script: <file> <database> <ui|mass> <ids>.
$child = isset($argv[1]);
$db = $child ? $argv[1] : wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('storage-group-delete-ended-queue-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

if ($child) {
    $ids = array_map('intval', explode(',', $argv[3]));
    try {
        if ('mass' === $argv[2]) {
            Route::deletemass('storagegroup', ['id' => $ids]);
        } else {
            // By a variable name: phpstan takes StorageGroup for the stub of
            // another test.
            $class = 'StorageGroup';
            \FOG\Base\FOGBase::getClass($class, $ids[0])->destroy();
        }
        // No refusal and no exception.
        echo 'RETURNED';
    } catch (\Throwable $e) {
        // What the delete page shows.
        echo $e->getMessage();
    }
    exit(0);
}

$t = new FogChecks();
$done = (int)TaskState::getCompleteState();
$gone = (int)TaskState::getCancelledState();
$busy = (int)TaskState::getProgressState();
$wait = (int)TaskState::getQueuedState();
$t->check('the four states differ', 4 === count(array_unique([$done, $gone, $busy, $wait])));

// Group => the states of its file deletions. Group 27 also has a node.
$groups = [21 => [$done, $gone], 22 => [$done, $gone], 23 => [$done, $wait], 24 => [$busy], 25 => [$done], 26 => [(int)TaskState::getFailedState()], 27 => [$done]];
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

$addGroup = $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)');
$addRow = $pdo->prepare(
    "INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`) VALUES ('p', 'image', ?, ?)"
);
$seed = static function () use ($pdo, $groups, $addGroup, $addRow): void {
    $pdo->exec('DELETE FROM `fileDeleteQueue`');
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 71');
    $pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` BETWEEN 21 AND 27');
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
};

$rows = static function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqStorageGroupID` = $id")->fetchColumn();
};
$exists = static function (int $id) use ($pdo): bool {
    return 1 === (int)$pdo->query("SELECT COUNT(*) FROM `nfsGroups` WHERE `ngID` = $id")->fetchColumn();
};
/**
 * Deletes storage groups in a child process.
 *
 * @param string $db  the database
 * @param string $how ui or mass
 * @param string $ids the groups, with commas
 *
 * @return string what the child answered
 */
function sgdDelete(string $db, string $how, string $ids): string
{
    $pipes = [];
    $run = proc_open(
        [PHP_BINARY, __FILE__, $db, $how, $ids],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $said = (string)stream_get_contents($pipes[1]);
    proc_close($run);

    return $said;
}

foreach (['ui', 'mass'] as $how) {
    $seed();
    $said = sgdDelete($db, $how, '21');
    $t->check("$how: a group with only ended file deletions is deleted: $said", false !== strpos($said, 'RETURNED') && !$exists(21) && 0 === $rows(21));
    $t->check("$how: the rows of another group stay", $exists(22) && 2 === $rows(22));

    $said = sgdDelete($db, $how, '23');
    $t->check("$how: a group with a queued deletion stays, with all its rows", $exists(23) && 2 === $rows(23));
    $t->check(
        "$how: the message names the file deletion and its page: $said",
        false !== strpos($said, 'queued file deletion') && false !== strpos($said, 'Queued Path Deletions')
    );
    sgdDelete($db, $how, '24');
    $t->check("$how: a group with a running deletion stays", $exists(24) && 1 === $rows(24));

    $said = sgdDelete($db, $how, '27');
    $t->check("$how: a group with a node stays, and its ended row comes back", $exists(27) && 1 === $rows(27));
    $t->check(
        "$how: the message names the node, not the ended file deletion: $said",
        false !== strpos($said, 'storage node') && false === strpos($said, 'file deletion')
    );
}

$seed();
$said = sgdDelete($db, 'mass', '25,26');
$t->check("mass: two groups at once: $said", !$exists(25) && !$exists(26));
$said = sgdDelete($db, 'mass', '21,23');
$t->check("mass: one refused group keeps the rows of both: $said", $exists(21) && 2 === $rows(21) && 2 === $rows(23));

$t->finish();
