<?php
/**
 * The Dashboard warns about a storage group with two enabled master nodes
 * (#4634).
 *
 * THE RULE. The banner shows to a user who may open the page of a storage
 * group, and it counts and names only the groups that this user may see. It
 * never names a storage node.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/dashboard-two-masters-notice-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\User;
use FOG\Pages\DashboardPage;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP the two-masters notice of the dashboard: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('twomasters');
$t = new FogChecks();
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'north', 'x'), (3, 'no-storage', 'x')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2)');

/**
 * Seeds groups, by ID and name, and nodes, each [group, master, enabled].
 */
$seed = static function (array $groups, array $nodes) use ($pdo) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec('DELETE FROM `nfsGroups`');
    $add = $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)');
    foreach ($groups as $id => $name) {
        $add->execute([$id, $name]);
    }
    foreach ($nodes as $i => list($group, $master, $enabled)) {
        $id = $i + 1;
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES ($id, 'secretnode$id', $group, '$master', '$enabled', '/images', '/images', '127.0.0.$id', 'u', 'p', 10)"
        );
    }
};
/**
 * Seeds groups that each have two enabled masters.
 */
$pairs = static function (array $groups) use ($seed) {
    $nodes = [];
    foreach (array_keys($groups) as $id) {
        $nodes[] = [$id, 1, 1];
        $nodes[] = [$id, 1, 1];
    }
    $seed($groups, $nodes);
};
/**
 * Signs in a user and forgets what the last one could see.
 */
$as = static function ($id) {
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => ['storagegroup.view'], 3 => ['host.view']]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$all = '';
$notice = static function () use (&$all) {
    ob_start();
    try {
        FogTestHarness::callStatic(DashboardPage::class, '_twoMastersNotice');
    } finally {
        $html = (string)ob_get_clean();
        $all .= $html;
    }
    return $html;
};
$has = static function ($html, $text) {
    return false !== strpos($html, $text);
};
$list = '<a href="?node=storagegroup&sub=list"><b>Open Storage Groups</b></a>';
// Not hexadecimal: the ID of a banner is random hexadecimal text.
$seven = [1 => 'gg', 2 => 'gf', 3 => 'ge', 4 => 'gd', 5 => 'gc', 6 => 'gb', 7 => 'ga'];

// One group.
$as(1);
$seed([4 => 'lab', 5 => 'other'], [[4, 1, 1], [4, 1, 1], [4, 0, 1], [5, 1, 1]]);
$html = $notice();
$t->check("one group: one warning banner: $html", 1 === substr_count($html, 'callout callout-warning alert-dismissible'));
$t->check('one group: the title names it', $has($html, '<h4>Storage group lab has more than one master node</h4>'));
$t->check(
    'one group: the text and the link to its page',
    $has($html, '</h4>New captures do not replace older copies in this storage group, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. The storage group needs one master node. Its page says what to check first. <a href="?node=storagegroup&sub=edit&id=4"><b>Open the storage group</b></a>')
);
$t->check('one group: a group with one master is not named', !$has($html, 'other'));

// Two groups, in the order of the name and not of the ID.
$pairs([1 => 'zeta', 2 => 'alpha']);
$html = $notice();
$t->check("two groups: one banner: $html", 1 === substr_count($html, 'callout callout-warning'));
$t->check('two groups: the title counts them', $has($html, '<h4>2 storage groups have more than one master node</h4>'));
$t->check(
    'two groups: the text names both, and links to the list',
    $has($html, '</h4>Storage groups: alpha, zeta. New captures do not replace older copies in these storage groups, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. Each storage group needs one master node. The page of each one says what to check first. ' . $list)
);

// Five, six and seven groups.
$pairs(array_slice($seven, 2, null, true));
$t->check('five groups: all are named', $has($notice(), 'Storage groups: ga, gb, gc, gd, ge. New'));
$pairs(array_slice($seven, 1, null, true));
$html = $notice();
$t->check("six groups: five names and 1 more: $html", $has($html, '<h4>6 storage groups have') && $has($html, 'Storage groups: ga, gb, gc, gd, ge and 1 more. New'));
$pairs($seven);
$html = $notice();
$t->check("seven groups: five names and 2 more: $html", $has($html, '<h4>7 storage groups have') && $has($html, 'Storage groups: ga, gb, gc, gd, ge and 2 more. New'));
$t->check('seven groups: the other two are not named', !$has($html, 'gf') && !$has($html, 'gg'));

// No group with two enabled masters.
$seed([1 => 'one', 2 => 'two'], [[1, 1, 1], [1, 1, 0]]);
$t->check('a master that is not enabled does not count', '' === $notice());
$seed([1 => 'one', 2 => 'two'], [[1, 1, 1], [2, 1, 1]]);
$t->check('one master in each of two groups: no banner', '' === $notice());

// A name with markup shows as text.
$pairs([1 => '<b>x</b>']);
$html = $notice();
$t->check("one group: the title escapes the name: $html", $has($html, '<h4>Storage group &lt;b&gt;x&lt;/b&gt; has') && !$has($html, '<b>x</b>'));
$pairs([1 => '<b>x</b>', 2 => 'y']);
$html = $notice();
$t->check("two groups: the text escapes the name: $html", $has($html, 'Storage groups: &lt;b&gt;x&lt;/b&gt;, y.') && !$has($html, '<b>x</b>'));

// Who sees it. Sites do not limit storage groups.
$pairs([1 => 'lab']);
$as(3);
$t->check('a user without storagegroup.view: no banner', '' === $notice());
$as(2);
$t->check('a user of one site with storagegroup.view: the banner', $has($notice(), 'Storage group lab has'));

// The read fails. The user without the permission gets no fault line, so the
// permission is asked before the read.
// A process of root writes to root-faults (FOGBase::_writableLogSubdir()).
foreach (['/faults', '/root-faults'] as $dir) {
    if (!is_dir(FOG_LOG_DIR . $dir)) {
        mkdir(FOG_LOG_DIR . $dir, 0755, true);
    }
}
$lines = static function () {
    return array_merge([], ...array_map('file', glob(FOG_LOG_DIR . '/*faults/faults-service.log')));
};
$faults = static function ($user) use ($as, $notice, $pdo, $lines) {
    $as($user);
    $before = count($lines());
    $html = 'not run';
    $pdo->exec('RENAME TABLE `nfsGroupMembers` TO `nfsGroupMembersAway`');
    try {
        $html = $notice();
    } catch (\Throwable $e) {
        $html = 'threw ' . $e->getMessage();
    } finally {
        $pdo->exec('RENAME TABLE `nfsGroupMembersAway` TO `nfsGroupMembers`');
    }
    return [$html, array_slice($lines(), $before)];
};
list($html, $new) = $faults(2);
$t->check("a read that fails: no banner and no exception: $html", '' === $html);
$t->check(
    'a read that fails: one line in the fault log: ' . json_encode($new),
    1 === count($new) && $has($new[0], 'Storage groups with two master nodes not read: ')
);
list($html, $new) = $faults(3);
$t->check('without the permission the query does not run: ' . json_encode([$html, $new]), ['', []] === [$html, $new]);

// A plugin hides groups from the user.
/** @var int[] $hidden */
$hidden = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$hidden) {
        if ('storagegroup' === $arguments['node'] && in_array($arguments['id'], $hidden, true)) {
            $arguments['allowed'] = false;
        }
    }
);
$as(2);
$pairs([1 => 'zeta', 2 => 'alpha']);
$hidden = [2];
$html = $notice();
$t->check(
    "a hidden group of two: the banner is the one for one group: $html",
    $has($html, '<h4>Storage group zeta has') && $has($html, '&sub=edit&id=1"') && !$has($html, 'alpha')
);
$hidden = [1, 2];
$t->check('every group is hidden: no banner', '' === $notice());
$pairs($seven);
$hidden = [7];
$html = $notice();
$t->check(
    "a hidden group of seven: 6 groups and 1 more: $html",
    $has($html, '<h4>6 storage groups have') && $has($html, 'Storage groups: gb, gc, gd, ge, gf and 1 more.') && !$has($html, 'ga')
);

$t->check('no banner names a storage node', '' !== $all && !$has($all, 'secretnode'));

$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/DashboardPage.php');
$t->check(
    'index() calls the notice directly after the certificate notice',
    1 === preg_match('/function index\(.*?self::_certExpiryNotice\(\);\s+self::_twoMastersNotice\(\);.*?\n    }\n/s', $source)
);

$t->finish();
