<?php
/**
 * The notice about a storage group with two enabled master nodes (#4639), on
 * a scratch database.
 *
 * It checks:
 *  - which storage groups count, and the title, the names, the text and the
 *    link for one, two, five, six and seven of them;
 *  - the stamp, so that a hidden notice stays hidden after an update of FOG;
 *  - that a user learns no more than the page of the storage group gives: the
 *    permission, a user of one site, and a plugin that hides a group;
 *  - that the session keeps nothing of it;
 *  - which answer deletes the choice to hide it, and what shows it again.
 *
 * The warning on the page of the storage group is in
 * tests/storage-group-one-master-pages-db.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/notices-two-masters-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\StorageGroup;
use FOG\Items\User;
use FOG\Managers\UserPrefManager;
use FOG\Util\Notices;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP notice about two master nodes: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('twomasters');
$t = new FogChecks();
$log = FOG_LOG_DIR . '/two-masters.log';
ini_set('error_log', $log);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'viewer', 'x')");
// Another notice, for the user who holds audit.manage.
$pdo->exec("INSERT INTO `userTracking` (`utHostID`, `utUserName`) VALUES (1, 'someone')");

/**
 * Makes these storage groups. Each has its name and its nodes, and a node is
 * [master, enabled].
 */
$seed = static function (array $groups) use ($pdo): void {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec('DELETE FROM `nfsGroups`');
    $add = $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)');
    $id = 0;
    foreach ($groups as $group => list($name, $nodes)) {
        $add->execute([$group, $name]);
        foreach ($nodes as list($master, $enabled)) {
            $id++;
            $pdo->exec(
                'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
                . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
                . " VALUES ($id, 'stnode$id', $group, '$master', '$enabled', '/images', '/images', '127.0.0.$id', 'u', 'p', 10)"
            );
        }
    }
};
$two = [[1, 1], [1, 1], [0, 1]];
$one = [[1, 1], [0, 1]];
/**
 * Groups 1 to $count, each with two masters. The order of the names is not
 * the order of the IDs: group 1 has the last name.
 */
$many = static function (int $count) use ($two): array {
    $groups = [];
    for ($id = 1; $id <= $count; $id++) {
        $groups[$id] = ['pool-' . chr(ord('a') + $count - $id), $two];
    }
    return $groups;
};

/** @var int[] $hiddenGroups the groups that a plugin hides */
$hiddenGroups = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$hiddenGroups) {
        if ('storagegroup' === $arguments['node'] && in_array($arguments['id'], $hiddenGroups, true)) {
            $arguments['allowed'] = false;
        }
    }
);
$as = static function (int $id, array $perms = ['storagegroup.view']): void {
    $user = new User($id);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], $id => $perms]);
};

// No check of this test opens a connection to read a certificate.
$session = ['cert_expiry' => ['ts' => time(), 'validTo' => null]];
/** @var string $everything all that any load answered */
$everything = '';
$load = static function (bool $fresh = false) use (&$session, &$everything): array {
    $notices = Notices::visible($fresh, time(), $session);
    $everything .= json_encode($notices);
    return array_column($notices, null, 'key');
};
$notice = static function () use ($load): ?array {
    return $load()['two-masters'] ?? null;
};
$faults = static function () use ($log): int {
    return substr_count((string)@file_get_contents($log), 'Notice two-masters:');
};

$oneText = 'New captures do not replace older copies in this storage group, so a computer can get an old image.'
    . ' With Require Verified, FOG refuses to deploy a new capture.'
    . ' The storage group needs one master node. Its page says what to check first.';
$moreText = 'New captures do not replace older copies in these storage groups, so a computer can get an old image.'
    . ' With Require Verified, FOG refuses to deploy a new capture.'
    . ' Each storage group needs one master node. The page of each one says what to check first.';
$listLink = ['url' => '?node=storagegroup&sub=list', 'text' => 'Open Storage Groups'];
$oneTitle = 'A storage group has more than one master node';
$name = static function (string $text, int $id): array {
    return ['text' => $text, 'url' => '?node=storagegroup&sub=edit&id=' . $id];
};
$stamp = static function (array $sortedIDs): string {
    return hash('sha256', (string)json_encode($sortedIDs));
};

// ---- which groups, and what the notice says ----------------------------------
$t->check('the notice has a name for the list of hidden ones', $oneTitle === (Notices::names()['two-masters'] ?? null));
$keys = Notices::KEYS;
$t->check('it is the last one of the core notices', 'two-masters' === end($keys));

$as(2);
$seed([4 => ['lab', $two], 5 => ['office', $one]]);
$seen = $notice();
$t->check(
    'one group: the fixed title, its name as the link to its page, and no link at the end: ' . json_encode($seen),
    [
        'key' => 'two-masters',
        'stamp' => $stamp([4]),
        'level' => 'warning',
        'title' => $oneTitle,
        'names' => [$name('lab', 4)],
        'more' => '',
        'text' => $oneText,
        'link' => null
    ] === $seen
);

// The group with the last ID has the first name.
$letters = static function (int $count) use ($name): array {
    $names = [];
    for ($at = 0; $at < min($count, 5); $at++) {
        $names[] = $name('pool-' . chr(ord('a') + $at), $count - $at);
    }
    return $names;
};
foreach ([2 => '', 5 => '', 6 => 'and 1 more', 7 => 'and 2 more'] as $count => $more) {
    $seed($many($count));
    $seen = $notice();
    $t->check(
        "$count groups: the number, each name in its order with its page, and the link to the list: " . json_encode($seen),
        [
            'key' => 'two-masters',
            'stamp' => $stamp(range(1, $count)),
            'level' => 'warning',
            'title' => "$count storage groups have more than one master node",
            'names' => $letters($count),
            'more' => $more,
            'text' => $moreText,
            'link' => $listLink
        ] === $seen
    );
}

$seed([1 => ['<b>x</b>', $two], 2 => ['100% %s', $two]]);
$seen = (array)$notice();
$urls = array_column($seen['names'] ?? [], 'url', 'text');
ksort($urls);
$t->check(
    'a name with markup or a percent sign is as it is stored, for the page to show as text',
    ['100% %s' => $name('', 2)['url'], '<b>x</b>' => $name('', 1)['url']] === $urls && $moreText === $seen['text']
);

$seed([1 => ['lab', [[1, 1], [1, 0]]]]);
$t->check('a second master that is not enabled: no notice', null === $notice());
$seed([1 => ['lab', $one], 2 => ['office', $one]]);
$t->check('two masters in two groups: no notice', null === $notice());

// ---- who sees it -------------------------------------------------------------
$seed([1 => ['lab', $two]]);
$as(2, ['host.view', 'storagenode.view']);
$t->check('a user without storagegroup.view: no notice', null === $notice());
$pdo->exec('RENAME TABLE `nfsGroupMembers` TO `ngmGone`');
$t->check('and nothing is read for that user', null === $notice() && 0 === $faults());
$as(2);
$t->check('a user with it: the read fails, and the fault log gets one line', null === $notice() && 1 === $faults());
$as(2, ['storagegroup.view', 'audit.manage']);
$t->check('a read that fails takes no other notice away', ['login-retention'] === array_keys($load(true)));
$pdo->exec('RENAME TABLE `ngmGone` TO `nfsGroupMembers`');
$t->check('and when it reads, both show', ['login-retention', 'two-masters'] === array_keys($load(true)));

// A user of one site. The page of the group shows its warning to that user.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one'), (902, 'two')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 2)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 11), (902, 12)');
SiteScope::forgetCaches();
$as(2);
$t->check(
    'the test user is one of a single site',
    Authorization::objectInScope('host', 11) && !Authorization::objectInScope('host', 12)
);
$page = new \FOG\Pages\StorageGroupManagement();
$obj = new \ReflectionProperty($page, 'obj');
$obj->setAccessible(true);
$obj->setValue($page, new StorageGroup(1));
$warning = new \ReflectionMethod($page, '_twoMastersWarning');
$warning->setAccessible(true);
$t->check(
    'a user of one site sees the notice, as the page of the group shows its warning',
    '' !== $warning->invoke($page) && [$name('lab', 1)] === ($notice()['names'] ?? null)
);
$pdo->exec('DELETE FROM `siteHostMembers`');
$pdo->exec('DELETE FROM `siteUserMembers`');
$pdo->exec('DELETE FROM `sites`');
SiteScope::forgetCaches();

// A plugin hides a group.
$seed([1 => ['lab', $two], 2 => ['office', $two]]);
$hiddenGroups = [1];
$seen = (array)$notice();
$t->check(
    'a plugin hides one of two: the notice for one, without the other name: ' . json_encode($seen),
    [$oneTitle, [$name('office', 2)], '', $oneText, null]
        === [$seen['title'] ?? null, $seen['names'] ?? null, $seen['more'] ?? null, $seen['text'] ?? null, $seen['link'] ?? null]
);
$seed($many(7));
// Group 7 has the first name, pool-a.
$hiddenGroups = [7];
$seen = (array)$notice();
$t->check(
    'it hides one of seven: six count: ' . json_encode($seen),
    '6 storage groups have more than one master node' === ($seen['title'] ?? null)
        && [$name('pool-b', 6), $name('pool-c', 5), $name('pool-d', 4), $name('pool-e', 3), $name('pool-f', 2)] === ($seen['names'] ?? null)
        && 'and 1 more' === $seen['more']
);
$hiddenGroups = [];
$seed([1 => ['lab', $two]]);
$shown = null !== $notice();
$hiddenGroups = [1];
$t->check('a group that a plugin hides later is gone on the next load', $shown && null === $notice());
$hiddenGroups = [];
$t->check(
    'the session keeps nothing of it',
    null !== $notice() && isset($session[Notices::SESSION_KEY][2]) && !isset($session[Notices::SESSION_KEY][2]['two-masters'])
        && false === strpos((string)json_encode($session), 'two-masters') && false === strpos((string)json_encode($session), 'lab')
);

// ---- the choice to hide it ---------------------------------------------------
$prefs = new UserPrefManager();
$hide = static function () use ($prefs, $notice): void {
    $prefs->store(2, 'notice.two-masters', (string)json_encode(['stamp' => $notice()['stamp'] ?? '', 'until' => null]));
};
$hidden = static function () use ($prefs): bool {
    return '' !== $prefs->fetch(2, 'notice.two-masters');
};
$hide();
$t->check('a hidden notice stays hidden', null === $notice() && $hidden());
$pdo->exec("UPDATE `nfsGroups` SET `ngName` = 'renamed' WHERE `ngID` = 1");
$t->check('also after the group gets a new name', null === $notice() && $hidden());
$hiddenGroups = [2];
$seed([1 => ['lab', $two], 2 => ['office', $two]]);
$t->check('a second group that the user may not see does not show it again', null === $notice() && $hidden());
$hiddenGroups = [];
$t->check('it shows again when a second group has two masters', '2 storage groups' === substr($notice()['title'] ?? '', 0, 16));
$hide();
$pdo->exec("UPDATE `nfsGroups` SET `ngName` = 'zebra' WHERE `ngID` = 1");
$t->check('a new name that changes the order of the groups does not show it', null === $notice() && $hidden());
$hiddenGroups = [1, 2];
$t->check('groups that the user may not see show nothing, and keep the choice', null === $notice() && $hidden());
$hiddenGroups = [];
$pdo->exec('RENAME TABLE `nfsGroupMembers` TO `ngmGone`');
$t->check('a table that does not read shows nothing, and keeps the choice', null === $notice() && $hidden());
$pdo->exec('RENAME TABLE `ngmGone` TO `nfsGroupMembers`');
$t->check('the choice still hides it', null === $notice() && $hidden());
$seed([1 => ['lab', $one], 2 => ['office', $one]]);
$t->check('when no group has two enabled masters, the choice goes', null === $notice() && !$hidden());

$t->check(
    'no notice of this test has the name of a storage node',
    false !== strpos($everything, 'two-masters') && false === strpos($everything, 'stnode')
);

$t->finish();
