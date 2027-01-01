<?php
/**
 * The images whose newest copy waits for a storage node (#4190): the table
 * imageCopyWaits, the notice above every page and the Integrity tab, on a
 * scratch database.
 *
 * It checks:
 *  - the named step makes the table and its two foreign keys, and a second run
 *    changes nothing. A deleted image or storage node takes its rows with it;
 *  - store() and clear(): one row for an image and a node. The time the wait
 *    began stays while the row stays, and a report is written once an hour;
 *  - the notice shows from 4 hours on, and not when the last report is 24
 *    hours old. The time comes from the test;
 *  - it counts images, names the one that waits longest, and covers only what
 *    the user may see. The session keeps none of it;
 *  - which answer deletes the choice to hide it, and what shows it again;
 *  - the tab shows the wait from the first report on, and
 *    ImageIntegrity::rows() does not change.
 *
 * Which pass of the replicator stores or removes a row is in
 * tests/replicator-newest-copy.test.php. The writes of a storage node are in
 * tests/node-report-writes-ownership.test.php and
 * tests/node-writes-route-through-master.test.php.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_copywait_<pid>.
 *
 * Usage: php tests/image-copy-wait-db.test.php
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

if (!is_file(dirname(__DIR__) . '/packages/web/src/Managers/ImageCopyWaitManager.php')) {
    echo "FAIL src/Managers/ImageCopyWaitManager.php does not exist\n";
    exit(1);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image copy waits: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Items\User;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\UserPrefManager;
use FOG\Service\NodeWrites;
use FOG\Util\ImageIntegrity;
use FOG\Util\Notices;

$pdo = nodeReportRigOpen('copywait');
$t = new FogChecks();
ini_set('error_log', FOG_LOG_DIR . '/copywait.log');
NodeWrites::useForTest(null, false);

// ---- the table ---------------------------------------------------------------
$pdo->exec('DROP TABLE `imageCopyWaits`');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4190-image-copy-waits.php';
foreach ([1, 2] as $run) {
    foreach (($step['run'])() as $part) {
        $done = is_callable($part) ? $part() : false !== $pdo->exec($part);
        $t->check("run $run of the step works", true === $done);
    }
}
$keys = $pdo->query(
    "SELECT CONCAT(k.COLUMN_NAME, '>', k.REFERENCED_TABLE_NAME, '.', k.REFERENCED_COLUMN_NAME, ' ', r.DELETE_RULE)"
    . ' FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r'
    . ' ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME'
    . " WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'imageCopyWaits' ORDER BY k.COLUMN_NAME"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'the table has its two foreign keys: ' . implode(', ', $keys),
    ['icwimageid>images.imageid cascade', 'icwnodeid>nfsgroupmembers.ngmid cascade'] === array_map('strtolower', $keys)
);

// ---- one row for an image and a node -----------------------------------------
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
nodeReportRigNode($pdo, 1, 1, true);
nodeReportRigNode($pdo, 2, 1, false);
nodeReportRigNode($pdo, 3, 2, true);
foreach ([10, 11, 12] as $id) {
    nodeReportRigImage($pdo, $id);
}
$pdo->exec("UPDATE `images` SET `imageName` = '<b>Lab</b> & 100%' WHERE `imageID` = 10");
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMemberName` = '<i>two</i>' WHERE `ngmID` = 2");
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`)'
    . ' VALUES (10, 1, 1), (11, 1, 1), (12, 1, 1), (12, 2, 0)'
);
$now = 1800000000;
$hour = 3600;
$at = static function (int $time): string {
    return gmdate('Y-m-d H:i:s', $time);
};
$rows = static function () use ($pdo): array {
    return array_map('array_values', $pdo->query(
        'SELECT `icwImageID`, `icwNodeID`, `icwReason`, `icwSince`, `icwLastReport` FROM `imageCopyWaits` ORDER BY `icwID`'
    )->fetchAll(\PDO::FETCH_ASSOC));
};
$waits = new ImageCopyWaitManager();
$t->check(
    'the first report stores one row',
    1 === $waits->store(10, 2, 'reading', $now) && [[10, 2, 'reading', $at($now), $at($now)]] === $rows()
);
$t->check(
    'a report in the same hour writes nothing, also with another reason',
    0 === $waits->store(10, 2, 'silent', $now + $hour - 1) && [[10, 2, 'reading', $at($now), $at($now)]] === $rows()
);
$t->check(
    'an hour later the reason and the last report change, and the time it began stays',
    0 < $waits->store(10, 2, 'silent', $now + $hour) && [[10, 2, 'silent', $at($now), $at($now + $hour)]] === $rows()
);
$waits->store(10, 2, 'silent', $now + 90 * 86400);
$t->check('and stays after months', $at($now) === $rows()[0][3] && $at($now + 90 * 86400) === $rows()[0][4]);
$waits->store(10, 2, 'silent', $now);
$t->check('a last report in the future is replaced: the clock was set back', $at($now) === $rows()[0][4]);
try {
    $waits->store(10, 3, 'the target did not answer', $now);
    $unknown = false;
} catch (\InvalidArgumentException $e) {
    $unknown = true;
}
$t->check('a reason that is no code is an error, and stores nothing', $unknown && 1 === count($rows()));
$waits->store(10, 1, 'pin', $now);
$t->check('a removal takes the row of that node only', 1 === $waits->clear(10, 2) && [[10, 1]] === array_map(static function (array $row): array {
    return array_slice($row, 0, 2);
}, $rows()));
$t->check('a removal with no row changes nothing', 0 === $waits->clear(10, 2));
$waits->store(11, 1, 'pin', $now);
$waits->store(11, 3, 'pin', $now);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 10');
$t->check('a deleted image takes its rows with it', [11, 11] === array_column($rows(), 0));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
$t->check('a deleted storage node takes its rows with it', [1] === array_column($rows(), 1));
$pdo->exec('DELETE FROM `imageCopyWaits`');
nodeReportRigNode($pdo, 3, 2, true);
nodeReportRigImage($pdo, 10);
$pdo->exec("UPDATE `images` SET `imageName` = '<b>Lab</b> & 100%' WHERE `imageID` = 10");
$t->check('each code has a text, and no text has an HTTP number', [] === array_filter(
    ['pin', 'address', 'name', 'key', 'older', 'refused', 'unable', 'silent', 'reading', 'source'],
    static function (string $code): bool {
        $text = (string)ImageCopyWaitManager::reasonText($code);
        return '' === $text || false !== strpos($text, 'HTTP') || false !== strpos($text, '%');
    }
));

// ---- the notice --------------------------------------------------------------
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'admin', 'x'), (2, 'viewer', 'x'), (3, 'other', 'x')");
/** What each user may see: the ID of what is left out, for each class. */
class CopyWaitScope
{
    /** @var array<string, string> class => the IDs that the user may see */
    public static $only = [];

    public function processEvent($event, $args = [])
    {
        if ('API_SCOPE_WHERE' === $event && isset(self::$only[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' IN (' . self::$only[$args['classname']] . ')';
        }
    }
}
FogTestHarness::setStatic('FOGBase', 'HookManager', new CopyWaitScope());
$as = static function (int $id, array $only = [], array $perms = ['image.view']): void {
    CopyWaitScope::$only = $only;
    $user = new User($id);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], $id => $perms]);
};
// No check of this test opens a connection to read a certificate.
$session = ['cert_expiry' => ['ts' => time(), 'validTo' => null]];
$notice = static function (int $time, bool $fresh = false) use (&$session): ?array {
    return array_column(Notices::visible($fresh, $time, $session), null, 'key')['pool-copy-wait'] ?? null;
};
// The replicator reported it again until $last.
$wait = static function (int $image, int $node, int $since, int $last, string $reason = 'silent') use ($pdo, $at): void {
    $pdo->prepare(
        'REPLACE INTO `imageCopyWaits` (`icwImageID`, `icwNodeID`, `icwReason`, `icwSince`, `icwLastReport`) VALUES (?, ?, ?, ?, ?)'
    )->execute([$image, $node, $reason, $at($since), $at($last)]);
};
$as(2);
$t->check('no wait: no notice', null === $notice($now));
$wait(10, 2, $now - 3 * $hour, $now, 'reading');
$t->check('a wait of 3 hours shows no notice', null === $notice($now));
$t->check('nor does one second less than 4 hours', null === $notice($now + $hour - 1));
$seen = $notice($now + $hour);
$t->check('a wait of 4 hours does, one page later', null !== $seen);
$t->check(
    'the notice has the image with its page, the storage node and the reason as plain text, for the page to escape: ' . json_encode($seen),
    [
        'key' => 'pool-copy-wait',
        'level' => 'warning',
        'title' => '1 image has no newest copy in a storage pool',
        'names' => [['text' => '<b>Lab</b> & 100%', 'url' => '?node=image&sub=edit&id=10']],
        'more' => '',
        'text' => 'On storage node <i>two</i>: the target is still reading its files.'
            . ' Computers can still get the older copy from there.'
            . ' Check that the FOGImageVerify service runs on that storage node.',
        'link' => ['url' => '?node=image&sub=edit&id=10', 'text' => 'Open the image']
    ] === array_diff_key((array)$seen, ['stamp' => 1])
);
$t->check('a last report one second younger than 24 hours still shows', null !== $notice($now + 24 * $hour - 1));
$t->check('one of 24 hours ago does not', null === $notice($now + 24 * $hour));

$wait(12, 1, $now - 9 * $hour, $now, 'silent');
$wait(12, 3, $now - 5 * $hour, $now, 'silent');
$wait(10, 2, $now - 8 * $hour, $now, 'reading');
$seen = (array)$notice($now);
$t->check(
    'it counts images and not copies, and names the one that waits longest: ' . json_encode($seen),
    '2 images have no newest copy in a storage pool' === $seen['title']
        && [['text' => 'image12', 'url' => '?node=image&sub=edit&id=12']] === ($seen['names'] ?? null) && '' === $seen['more']
        && 'On storage node node1: the target did not answer. Computers can still get the older copy from there.' === $seen['text']
        && '?node=image&sub=edit&id=12' === $seen['link']['url']
);

$t->check('the stamp is that of the images and their storage nodes', hash('sha256', '[[10,2],[12,1],[12,3]]') === $seen['stamp']);

// ---- what the user may see -----------------------------------------------------
$as(2, ['image' => '10,11']);
$seen = (array)$notice($now);
$t->check(
    'a user who loses the right to an image sees no name of it on the next page, and it does not count',
    '1 image has no newest copy in a storage pool' === $seen['title'] && false === strpos((string)json_encode($seen), 'image12')
);
$as(2, ['storagenode' => '3']);
$seen = (array)$notice($now);
$t->check(
    'a storage node that the user may not see: not counted and not named',
    '1 image has no newest copy in a storage pool' === $seen['title'] && ['image12'] === array_column($seen['names'] ?? [], 'text')
        && 0 === strpos($seen['text'], 'On storage node node3: ')
);
$as(2, ['storagegroup' => '2']);
$t->check('the same for a storage group', 0 === strpos((string)($notice($now)['text'] ?? ''), 'On storage node node3: '));
$as(2, [], ['host.view']);
$t->check('a user without image.view gets no notice', null === $notice($now));
$as(2);
$t->check(
    'the session keeps nothing of it',
    null !== $notice($now) && !isset($session[Notices::SESSION_KEY][2]['pool-copy-wait'])
        && false === strpos((string)json_encode($session), 'image12') && false === strpos((string)json_encode($session), 'Lab')
);

// ---- the choice to hide it -----------------------------------------------------
$prefs = new UserPrefManager();
$hide = static function (int $user, array $seen) use ($prefs): void {
    $prefs->store($user, 'notice.pool-copy-wait', (string)json_encode(['stamp' => $seen['stamp'], 'until' => null]));
};
$hidden = static function (int $user) use ($prefs): bool {
    return '' !== $prefs->fetch($user, 'notice.pool-copy-wait');
};
$hide(2, (array)$notice($now));
$t->check('a hidden notice stays hidden', null === $notice($now) && $hidden(2));
$wait(12, 1, $now - 9 * $hour, $now, 'pin');
$t->check('also when a reason changes', null === $notice($now));
$wait(11, 1, $now - 5 * $hour, $now);
$t->check('it comes back when another image waits', null !== $notice($now) && '3 images' === substr($notice($now)['title'], 0, 8));
$hide(2, (array)$notice($now));
$as(2, ['image' => '99']);
$t->check('waits that the user may not see show nothing, and keep the choice', null === $notice($now, true) && $hidden(2));
$as(2);
$pdo->exec('RENAME TABLE `imageCopyWaits` TO `icwGone`');
$t->check('a table that does not read shows nothing, and keeps the choice', null === $notice($now) && $hidden(2));
$pdo->exec('RENAME TABLE `icwGone` TO `imageCopyWaits`');
$pdo->exec('UPDATE `imageCopyWaits` SET `icwSince` = `icwLastReport`');
$t->check('when no wait is due, the choice goes', null === $notice($now) && !$hidden(2));
$t->check('the notice has a name for the list of hidden ones', isset(Notices::names()['pool-copy-wait']));

// ---- the Integrity tab ---------------------------------------------------------
$pdo->exec('DELETE FROM `imageCopyWaits`');
$tab = static function (int $image): array {
    // What getIntegrityList() sends. It ends the request itself.
    $rows = new \ReflectionMethod(\FOG\Pages\ImageManagement::class, '_integrityRows');
    $rows->setAccessible(true);
    return $rows->invoke(null, $image);
};
$plain = $tab(10);
$t->check('no wait: the rows of the tab are those of ImageIntegrity::rows()', 2 === count($plain) && $plain == ImageIntegrity::rows(10));
$waits->store(10, 2, 'reading');
$waits->store(11, 1, 'pin');
$with = $tab(10);
$since = (string)$pdo->query('SELECT `icwSince` FROM `imageCopyWaits` WHERE `icwImageID` = 10')->fetchColumn();
$t->check(
    'the row of the storage node shows the wait from the first report on: ' . json_encode(array_column($with, 'wait', 'nodeID')),
    [2 => 'Waits for the newest copy since ' . ImageIntegrity::timeDisplay($since) . ': the target is still reading its files']
        === array_column($with, 'wait', 'nodeID')
        && '' !== ImageIntegrity::timeDisplay($since)
);
$t->check('and the rest of each row is as before', $plain == array_map(static function (array $row): array {
    unset($row['wait']);
    return $row;
}, $with));
$t->check('the rows that the API returns have no wait', $plain == ImageIntegrity::rows(10));
$pdo->exec("UPDATE `imageCopyWaits` SET `icwLastReport` = '" . $at(time() - 24 * $hour) . "'");
$t->check('a last report of 24 hours ago shows no wait', $plain == $tab(10));

// ---- a refusal in the place of a wait (#4338) ----------------------------------
$codes = \FOG\Items\Image::refusalCodes();
$t->check(
    'no code of a refusal is one of a wait, and each fits the column',
    [] !== $codes && [] === array_filter($codes, static function (string $code): bool {
        return null !== ImageCopyWaitManager::reasonText($code) || strlen($code) > 16
            || null === \FOG\Items\Image::refusalText($code, 'x');
    })
);
$pdo->exec('DELETE FROM `imageCopyWaits`');
$waits->store(10, 2, 'reading', $now);
$t->check(
    'a refusal replaces a wait at once, and its time begins then',
    0 < $waits->store(10, 2, 'deleted', $now + 60) && [[10, 2, 'deleted', $at($now + 60), $at($now + 60)]] === $rows()
        && $waits->hasRefusal(10, 2)
);
$t->check('the same refusal in the same hour writes nothing', 0 === $waits->store(10, 2, 'deleted', $now + 120));
$t->check(
    'another reason of it is written at once, and the time it began stays',
    0 < $waits->store(10, 2, 'live', $now + 180) && [[10, 2, 'live', $at($now + 60), $at($now + 180)]] === $rows()
);
$t->check(
    'a wait replaces a refusal at once too',
    0 < $waits->store(10, 2, 'pin', $now + 240) && [[10, 2, 'pin', $at($now + 240), $at($now + 240)]] === $rows()
        && !$waits->hasRefusal(10, 2)
);
$pdo->exec('DELETE FROM `imageCopyWaits`');
$wait(10, 2, $now - 9 * $hour, $now, 'deleted');
$t->check('a refusal is no notice about a storage pool', [] === $waits->due($now) && null === $notice($now));
$pdo->exec('DELETE FROM `imageCopyWaits`');
$waits->store(10, 2, 'deleted');
$t->check('the tab shows no refusal of a copy without problems', $plain == $tab(10));
$pdo->exec(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`, `ivFailures`, `ivMessage`)'
    . " SELECT 10, 2, 'failed', `imageGeneration`, '{\"count\":1,\"items\":[{\"path\":\"a\",\"problem\":\"size\"}]}', '' FROM `images` WHERE `imageID` = 10"
);
$with = array_column($tab(10), null, 'nodeID')[2];
$since = (string)$pdo->query('SELECT `icwSince` FROM `imageCopyWaits`')->fetchColumn();
$path = (string)$pdo->query('SELECT `imagePath` FROM `images` WHERE `imageID` = 10')->fetchColumn();
$t->check(
    'and beside the problems of a check it does: ' . json_encode($with),
    'Not copied to this storage node since ' . ImageIntegrity::timeDisplay($since) . ': '
        . \FOG\Items\Image::refusalText('deleted', $path) === ($with['wait'] ?? '')
        && 'failed' === $with['state'] && 1 === $with['failureCount']
);

$t->finish();
