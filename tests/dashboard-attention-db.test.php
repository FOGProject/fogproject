<?php
/**
 * The counts of the Dashboard card "Needs attention" (#4370).
 *
 * THE RULE. FOG\Util\Attention answers one item for each kind of problem that
 * exists now, in a fixed order, of the rows that the signed-in user may see.
 * A user without the permission of a line does not get its key. A count that
 * cannot be read is null, and the others are still answered. The number of
 * queries does not depend on the number of rows. The storage nodes are asked
 * after the session is closed, and for a limited time.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/dashboard-attention-db.test.php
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

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\User;
use FOG\Pages\DashboardPage;
use FOG\Pages\TaskManagement;
use FOG\Reports\Disk_Health;
use FOG\Util\Attention;
use FOG\Util\ImageIntegrity;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP dashboard attention: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('attention');
$t = new FogChecks();

/**
 * The page. EfdPageStub captures the answer in place of the exit.
 */
class AttentionPage extends DashboardPage
{
    use EfdPageStub;
}
/**
 * Counts the statements, and keeps the most rows that one brought back.
 */
class AttentionDb extends PDODB
{
    /** @var int */
    private static $_queries = 0;
    /** @var int */
    private static $_mostRows = 0;
    /** @var string a statement that starts so fails while its rows are fetched */
    public static $broken = '';

    /**
     * What the work cost.
     *
     * @return int[] the statements, and the most rows of one of them
     */
    public static function cost(callable $work): array
    {
        self::$_queries = self::$_mostRows = 0;
        $work();

        return [self::$_queries, self::$_mostRows];
    }

    public function query($sql, $data = [], $paramvals = [])
    {
        $result = parent::query($sql, $data, $paramvals);
        self::$_queries++;
        self::$_mostRows = max(self::$_mostRows, (int)$this->affectedRows());

        return $result;
    }

    public function fetch($type = \PDO::FETCH_ASSOC, $fetchType = 'fetch_assoc', $params = false)
    {
        $result = parent::fetch($type, $fetchType, $params);
        if ('' !== self::$broken && 0 === strpos((string)$this->lastSql, self::$broken)) {
            $this->error = 'the rows were lost';
        }

        return $result;
    }
}
/**
 * The network: each knock takes a second of the test clock.
 */
class AttentionNetwork
{
    /** @var string[] the addresses that answer */
    public static $up = [];
    /** @var array each knock: address, port, and if the session was open */
    public static $knocks = [];
    /** @var float */
    public static $clock = 0.0;

    public function isAvailable($ip, $timeout = 30, $port = -1)
    {
        self::$knocks[] = [$ip, $port, PHP_SESSION_ACTIVE === session_status()];
        self::$clock += 1.0;

        return [in_array($ip, self::$up, true)];
    }
}

const DEPLOY = 1;
const CAPTURE = 2;
const MULTICAST = 8;
const COMPLETE = 4;
const FAILED = 6;

FogTestHarness::setStatic('FOGBase', 'DB', new AttentionDb());
// The object that it replaces closed the shared connection on its way out.
FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
$pdo->exec("SET sql_mode = ''");

/**
 * Signs in a user and forgets what the last one could see.
 */
$everything = ['task.view', 'host.view', 'image.view', 'storagenode.view'];
$as = static function ($id, ?array $permissions = null) use ($everything) {
    foreach ([
        '_sitesInUse' => null,
        '_userSites' => [],
        '_unreadableSites' => [],
        '_unreadableBoundary' => [],
        '_catchAll' => []
    ] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_unreadablePerms', []);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [$id => $permissions ?? (1 === $id ? ['*'] : $everything)]
    );
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
/**
 * What a sub of the page sends.
 */
$send = static function ($sub) {
    $page = (new \ReflectionClass(AttentionPage::class))->newInstanceWithoutConstructor();
    try {
        $page->$sub();
    } catch (EfdSent $sent) {
        return $sent->body;
    }

    return ['items' => 'nothing was sent'];
};
/**
 * The answer of sub=attention as key => count.
 */
$counts = static function () use ($send) {
    return array_column($send('attention')['items'], 'count', 'key');
};
/**
 * Empties and fills the task table. A row is [host, type, state, hours ago].
 */
$tasks = static function (array $rows) use ($pdo) {
    $pdo->exec('DELETE FROM `tasks`');
    $add = $pdo->prepare(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskStateChangedTime`)'
        . " VALUES (?, 't', ?, ?, ?, ?)"
    );
    foreach ($rows as $at => list($host, $type, $state, $hours)) {
        $add->execute([
            $at + 1, $host, $type, $state,
            FOGBase::niceDate('-' . $hours . ' hours')->format('Y-m-d H:i:s')
        ]);
    }
};

// ------------------------------------------------------------ nothing is wrong

foreach (['attention', 'attentionnodes'] as $sub) {
    $t->check("the page has sub=$sub", method_exists(DashboardPage::class, $sub));
}
$as(1);
$t->check('an empty server has no line', ['items' => []] === $send('attention'));
$t->check('and no storage node line', ['items' => []] === $send('attentionnodes'));

// ------------------------------------------------------------------- the rows

// Site 10 is north, site 11 is south. User 2 is in north, user 3 in a site
// that has no host.
foreach ([
    "INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'north', 'x'), (3, 'nowhere', 'x')",
    "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'north'), (11, 'south'), (12, 'empty')",
    'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2), (12, 3)',
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostMaintenanceOnly`) VALUES '
        . "(1, 'north-1', 0, 0), (2, 'south-1', 0, 0), (3, 'north-2', 0, 0), (4, 'south-2', 0, 0), "
        . "(5, 'north-wait', 1, 0), (6, 'south-wait-1', 1, 0), (7, 'south-wait-2', 1, 0), "
        . "(8, 'north-3', 0, 0), (9, 'north-temporary', 0, 1)",
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES '
        . '(10, 1), (11, 2), (10, 3), (11, 4), (10, 5), (11, 6), (11, 7), (10, 8), (10, 9)',
    'INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES '
        . "(1, 1, '02:00:00:00:00:01', '0', '1'), (2, 1, '02:00:00:00:00:02', '1', '0'), "
        . "(3, 2, '02:00:00:00:00:03', '1', '0'), (4, 4, '02:00:00:00:00:04', '1', '0')",
    'INSERT INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeHostname`, '
        . '`aeReason`, `aeState`, `aeCreated`, `aeUpdated`) VALUES '
        . "(1, 'f1', 'c', '{}', 'north-1', 'new', 'pending', NOW(), NOW()), "
        . "(2, 'f2', 'c', '{}', 'south-1', 'new', 'pending', NOW(), NOW()), "
        . "(3, 'f3', 'c', '{}', 'north-2', 'new', 'approved', NOW(), NOW())",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`, `ngDesc`) VALUES (1, 'one', ''), (2, 'left', '')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmHostname`) VALUES '
        . "(1, 'n1', 1, '1', '192.0.2.1'), (2, 'n2', 1, '1', '192.0.2.2'), "
        . "(3, 'off', 1, '0', '192.0.2.3'), (4, 'other', 2, '1', '192.0.2.4')",
] as $sql) {
    $pdo->exec($sql);
}

// ------------------------------------------------------------------ the tasks

foreach ([
    'a task that failed an hour ago counts' => [1, [[1, DEPLOY, FAILED, 1]]],
    'one that failed 25 hours ago does not' => [0, [[1, DEPLOY, FAILED, 25]]],
    'a complete task does not' => [0, [[1, DEPLOY, COMPLETE, 1]]],
    'a newer Complete task of the same type clears it'
        => [0, [[1, CAPTURE, FAILED, 2], [1, CAPTURE, COMPLETE, 1]]],
    'an older Complete task does not' => [1, [[1, CAPTURE, COMPLETE, 2], [1, CAPTURE, FAILED, 1]]],
    'a Complete task of another type does not'
        => [1, [[1, CAPTURE, FAILED, 2], [1, DEPLOY, COMPLETE, 1]]],
    'a Complete task of another host does not'
        => [1, [[1, DEPLOY, FAILED, 2], [2, DEPLOY, COMPLETE, 1]]],
    'a newer Complete Deploy clears a failed multicast'
        => [0, [[1, MULTICAST, FAILED, 2], [1, DEPLOY, COMPLETE, 1]]],
    'a newer failed task clears nothing' => [2, [[1, DEPLOY, FAILED, 2], [1, DEPLOY, FAILED, 1]]],
    'a failed task with no host counts' => [1, [[null, DEPLOY, FAILED, 1]]],
    'and a Complete task with no host is not of the same host'
        => [2, [[0, DEPLOY, FAILED, 2], [null, DEPLOY, FAILED, 2], [0, DEPLOY, COMPLETE, 1], [null, DEPLOY, COMPLETE, 1]]],
] as $label => list($want, $rows)) {
    $tasks($rows);
    $got = $counts()['tasks'] ?? 0;
    $t->check("$label, got $got", $want === $got);
}
// Two in north, one in south, one with no host.
$tasks([[1, DEPLOY, FAILED, 1], [3, CAPTURE, FAILED, 1], [2, DEPLOY, FAILED, 1], [null, DEPLOY, FAILED, 1]]);
$t->check('with no site limit each failed task counts', 4 === $counts()['tasks']);
$as(2);
$t->check('a north user gets the two of north, not the one with no host', 2 === $counts()['tasks']);
$as(3);
$t->check('a user of an empty site gets none', !array_key_exists('tasks', $counts()));

// ------------------------------------------------------------------ the disks

$disk = $pdo->prepare(
    'INSERT INTO `hostDiskHealth` (`hdhHostID`, `hdhTaskID`, `hdhDate`, `hdhDisk`, `hdhResult`)'
    . ' VALUES (?, ?, NOW(), ?, ?)'
);
foreach ([
    // Host 1: a failing and a hot disk in the current report. One host.
    [1, 10, '/dev/sda', 'passed'], [1, 20, '/dev/sda', 'failing'], [1, 20, '/dev/sdb', 'hot'],
    // Host 2, south: hot.
    [2, 21, '/dev/sda', 'passed'], [2, 21, '/dev/sdb', 'hot'],
    // Host 3: the failing disk is in an older report only.
    [3, 11, '/dev/sda', 'failing'], [3, 22, '/dev/sda', 'passed'], [3, 22, '/dev/sdb', 'unknown'],
    // Host 5 is pending.
    [5, 23, '/dev/sda', 'failing'],
    // Host 9 is temporary. The report shows it.
    [9, 24, '/dev/sda', 'failing'],
    // The same disk twice in one report.
    [8, 25, '/dev/sda', 'failing'], [8, 25, '/dev/sda', 'passed']
] as $row) {
    $disk->execute($row);
}
$reported = static function () {
    $report = (new \ReflectionClass(Disk_Health::class))->newInstanceWithoutConstructor();
    $rows = new \ReflectionMethod(Disk_Health::class, 'reportRows');
    if (PHP_VERSION_ID < 80100) {
        $rows->setAccessible(true);
    }

    return count($rows->invoke($report)['data']);
};
foreach ([1 => 4, 2 => 3, 3 => 0] as $user => $want) {
    $as($user);
    $got = $counts()['disks'] ?? 0;
    $t->check("user $user: $want computers with a bad disk, got $got", $want === $got);
    $t->check("user $user: as many as the Disk Health report lists", $got === $reported());
}

// ----------------------------------------------------------------- the images

/**
 * Puts one image, in group 1, with these copies: [node, state, generation].
 * The image is at generation 5.
 */
$damaged = static function (array $copies) use ($pdo, $counts) {
    foreach ([
        'DELETE FROM `images`',
        'DELETE FROM `imageGroupAssoc`',
        'DELETE FROM `imageVerifications`',
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageGeneration`) VALUES (1, 'i', 'i', 5)",
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)',
    ] as $sql) {
        $pdo->exec($sql);
    }
    $add = $pdo->prepare(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`) VALUES (1, ?, ?, ?)'
    );
    foreach ($copies as $copy) {
        $add->execute($copy);
    }

    return $counts()['images'] ?? 0;
};
$as(1);
foreach ([
    'an image with no check does not count' => [0, []],
    'a verified copy does not count' => [0, [[1, 'verified', 5]]],
    'a failed copy counts' => [1, [[1, 'verified', 5], [2, 'failed', 5]]],
    'two failed copies are one image' => [1, [[1, 'failed', 5], [2, 'failed', 5]]],
    'an unavailable copy counts' => [1, [[1, 'unavailable', 5]]],
    'also one of an older generation' => [1, [[1, 'unavailable', 4]]],
    'a failed copy of an older generation is stale' => [0, [[1, 'failed', 4]]],
    'a copy on a disabled node does not count' => [0, [[3, 'failed', 5]]],
    'a copy in a storage group that the image left does not count' => [0, [[4, 'failed', 5]]],
] as $label => list($want, $copies)) {
    $got = $damaged($copies);
    $t->check("$label, got $got", $want === $got);
    // The report derives each state in PHP (ImageIntegrity::derive()).
    $shown = array_filter(ImageIntegrity::reportRows(100)['rows'], static function ($row) {
        return $row['enabled']
            && in_array($row['state'], [ImageIntegrity::FAILED, ImageIntegrity::UNAVAILABLE], true);
    });
    $t->check("$label: as the Image Integrity report", $got === count(array_unique(array_column($shown, 'imageID'))));
}
$damaged([[1, 'failed', 5]]);

// ------------------------------------------------------- the pending, the keys

$as(1);
$items = $send('attention')['items'];
$got = array_column($items, 'count', 'key');
$t->check(
    'an administrator gets each line, in order, got ' . json_encode($got),
    ['tasks' => 4, 'disks' => 4, 'images' => 1, 'hosts' => 3, 'macs' => 3, 'agents' => 2] === $got
);
$t->check('each with its text', [
    '4 tasks failed in the last 24 hours',
    '4 computers have a failing or hot disk',
    '1 image has a copy that failed its check or cannot be read',
    '3 pending hosts',
    '3 pending MACs',
    '2 pending agents'
] === array_column($items, 'text'));
$t->check('and its link', [
    'tasks' => '?node=task&sub=recent&state=failed',
    'disks' => '?node=report&sub=file&f=' . urlencode(base64_encode('disk health')),
    'images' => '?node=report&sub=file&f=' . urlencode(base64_encode('image integrity')),
    'hosts' => '?node=host&sub=pending',
    'macs' => '?node=host&sub=pendingMacs',
    'agents' => '?node=host&sub=pendingAgents'
] === array_column($items, 'url', 'key'));
$as(2);
$got = $counts();
$t->check(
    'a north user gets the rows of north, got ' . json_encode($got),
    ['tasks' => 2, 'disks' => 3, 'images' => 1, 'hosts' => 1, 'macs' => 1, 'agents' => 1] === $got
);
foreach ([
    'task.view' => ['tasks'],
    'image.view' => ['images'],
    'host.view' => ['disks', 'hosts', 'macs', 'agents']
] as $permission => $keys) {
    $as(2, array_values(array_diff($everything, [$permission])));
    $left = array_values(array_diff(['tasks', 'disks', 'images', 'hosts', 'macs', 'agents'], $keys));
    $t->check(
        "without $permission there is no " . implode(', ', $keys),
        $left === array_keys($counts())
    );
}

// ------------------------------------------------------------ the query count

$cost = static function ($user) use ($as, $counts) {
    $as($user);

    return AttentionDb::cost($counts);
};
$few = [$cost(1), $cost(2)];
$host = $pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (?, ?, ?)');
$site = $pdo->prepare('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, ?)');
$task = $pdo->prepare(
    'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskStateChangedTime`)'
    . " VALUES ('t', ?, 1, 6, ?)"
);
$hourAgo = FOGBase::niceDate('-1 hours')->format('Y-m-d H:i:s');
for ($id = 101; $id <= 300; $id++) {
    $host->execute([$id, 'many-' . $id, $id % 2]);
    $site->execute([$id]);
    $task->execute([$id, $hourAgo]);
    $disk->execute([$id, 500 + $id, '/dev/sda', 'failing']);
}
$many = [$cost(1), $cost(2)];
$got = $counts();
$t->check(
    '200 more hosts are in the counts, got ' . json_encode($got),
    202 === $got['tasks'] && 103 === $got['disks'] && 101 === $got['hosts']
);
$t->check(
    'and cost no more queries, and no row for each host: ' . json_encode([$few, $many]),
    $few[0][0] > 0 && $few === $many && $many[0][1] < 50 && $many[1][1] < 50
);

// ------------------------------------------------------ a count that is unread

$unread = static function ($user, $table) use ($pdo, $as, $send) {
    $as($user);
    $pdo->exec("RENAME TABLE `$table` TO `gone`");
    try {
        $items = [];
        FogTestHarness::errorLogOf(static function () use ($send, &$items) {
            $items = $send('attention')['items'];
        });
    } finally {
        $pdo->exec("RENAME TABLE `gone` TO `$table`");
    }

    return $items;
};
foreach ([
    'hostDiskHealth' => 'disks',
    'agentEnrollment' => 'agents',
    'imageVerifications' => 'images',
    // The deploy types cannot be read, so nobody knows what clears a failure.
    'taskTypes' => 'tasks'
] as $table => $key) {
    $items = $unread(1, $table);
    $null = array_values(array_filter($items, static function ($item) {
        return null === $item['count'];
    }));
    $t->check("$table is missing: $key is null, got " . json_encode($null), [['key' => $key, 'count' => null]] === $null);
    $t->check("$table is missing: the others are answered", 6 === count($items));
}
// Without the site rows FOG shows nothing. That is "not known", never "none".
$got = array_column($unread(2, 'siteHostMembers'), 'count', 'key');
$t->check(
    'the sites cannot be read: null, got ' . json_encode($got),
    ['tasks' => null, 'disks' => null, 'images' => 1, 'hosts' => null, 'macs' => null, 'agents' => null] === $got
);

// query() works here and fetch() fails: PDODB counts no failed query.
$as(2);
AttentionDb::$broken = 'SELECT `sumSiteID` AS `siteID`';
$got = $counts();
AttentionDb::$broken = '';
$t->check(
    'the sites of the user are lost at the fetch: null, got ' . json_encode($got),
    array_key_exists('hosts', $got) && null === $got['hosts'] && array_key_exists('disks', $got) && null === $got['disks']
);
// Nobody knows what the user may see: no key, and no "all is well".
$pdo->exec('RENAME TABLE `rolePermissions` TO `gone`');
FogTestHarness::errorLogOf(static function () use ($as, $t) {
    foreach (['attention', 'attentionnodes'] as $sub) {
        $as(2);
        FogTestHarness::setStatic('Authorization', '_permCache', []);
        $sent = null;
        try {
            (new \ReflectionClass(AttentionPage::class))->newInstanceWithoutConstructor()->$sub();
        } catch (EfdSent $e) {
            $sent = $e;
        }
        $t->check(
            "sub=$sub: the permissions cannot be read: a 500 with no item",
            null !== $sent && 500 === (int)$sent->status && ['error'] === array_keys($sent->body)
        );
    }
});
$pdo->exec('RENAME TABLE `gone` TO `rolePermissions`');

// ----------------------------------------------------------- the storage nodes

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new AttentionNetwork());
Attention::$now = static function () {
    return AttentionNetwork::$clock;
};
ini_set('session.save_path', sys_get_temp_dir());
/**
 * sub=attentionnodes, with these addresses up. The session is open.
 */
$ask = static function (array $up) use ($send, $t) {
    AttentionNetwork::$up = $up;
    AttentionNetwork::$knocks = [];
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    @session_start(['use_cookies' => 0, 'cache_limiter' => '']);
    if (PHP_SESSION_ACTIVE !== session_status()) {
        $t->check('the session is open before the request', false);
    }
    $answer = $send('attentionnodes');

    return [$answer, array_values(array_unique(array_column(AttentionNetwork::$knocks, 0)))];
};
$as(2);
list($answer, $asked) = $ask(['192.0.2.1']);
sort($asked);
$t->check(
    'the session is closed before the first knock',
    [] !== AttentionNetwork::$knocks && !in_array(true, array_column(AttentionNetwork::$knocks, 2), true)
);
$t->check(
    'a disabled node is not asked, got ' . json_encode($asked),
    ['192.0.2.1', '192.0.2.2', '192.0.2.4'] === $asked
);
$t->check('two nodes do not answer: ' . json_encode($answer), ['items' => [[
    'key' => 'nodes',
    'count' => 2,
    'text' => '2 storage nodes do not answer',
    'url' => '?node=storagenode&sub=list'
]]] === $answer);
$t->check('one node: the link is the node', ['items' => [[
    'key' => 'nodes',
    'count' => 1,
    'text' => '1 storage node does not answer',
    'url' => '?node=storagenode&sub=edit&id=2'
]]] === $ask(['192.0.2.1', '192.0.2.4'])[0]);
$t->check('every node answers: no line', ['items' => []] === $ask(['192.0.2.1', '192.0.2.2', '192.0.2.4'])[0]);

$as(2, ['task.view', 'host.view', 'image.view']);
list($answer, $asked) = $ask([]);
$t->check('without storagenode.view there is no nodes key', ['items' => []] === $answer);
$t->check('and no node is asked', [] === $asked);

// Twenty more nodes, all dead: two knocks each, so ten seconds are five nodes.
for ($id = 11; $id <= 30; $id++) {
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmHostname`)'
        . " VALUES ($id, 'n$id', 1, '1', '192.0.2.$id')"
    );
}
$as(2);
list($answer, $asked) = $ask([]);
$t->check('after 10 seconds no more node is asked, got ' . count($asked), 5 === count($asked));
$t->check(
    'and the answer says that it is partial',
    true === ($answer['partial'] ?? null) && 5 === $answer['items'][0]['count']
);
$orders = [json_encode($asked)];
for ($again = 0; $again < 5; $again++) {
    $orders[] = json_encode($ask([])[1]);
}
$t->check('the nodes are asked in a random order', count(array_unique($orders)) > 1);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 10');

$items = [];
$pdo->exec('RENAME TABLE `nfsGroupMembers` TO `gone`');
FogTestHarness::errorLogOf(static function () use ($ask, &$items) {
    $items = $ask([])[0]['items'];
});
$pdo->exec('RENAME TABLE `gone` TO `nfsGroupMembers`');
$t->check('the nodes cannot be read: null, got ' . json_encode($items), [['key' => 'nodes', 'count' => null]] === $items);

// A plugin that hides node 2 from this user.
FogTestHarness::setStatic(
    'HookManager',
    'knownEvents',
    ['OBJECT_SCOPE_CHECK' => true, 'DASHBOARD_SYSTEM_FIELDS' => true]
);
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('OBJECT_SCOPE_CHECK', static function (array $args) {
    if ('storagenode' === $args['node'] && 2 === (int)$args['id']) {
        $args['allowed'] = false;
    }
});
$as(2);
list($answer, $asked) = $ask(['192.0.2.1', '192.0.2.4']);
$t->check('a node that the user may not see is not asked', [] !== $asked && !in_array('192.0.2.2', $asked, true));
$t->check('and does not count', ['items' => []] === $answer);

// ------------------------------------------------------------------ the pages

$as(1);
$index = static function () {
    $page = (new \ReflectionClass(AttentionPage::class))->newInstanceWithoutConstructor();
    ob_start();
    $page->index();

    return (string)ob_get_clean();
};
$html = $index();
$card = substr($html, 0, (int)strpos($html, 'Storage Group Activity'));
$t->check('the first card is Needs attention', false !== strpos($card, '>Needs attention<'));
$t->check('no card is System Overview', false === strpos($html, 'System Overview'));
$t->check('no notice about a pending host, MAC or agent', 0 === preg_match('/Pending (host|mac|agent)/i', $html));
$t->check('with no plugin nothing is below the lines', false === strpos($card, '<dt>'));
$hooks->register('DASHBOARD_SYSTEM_FIELDS', static function (array $args) {
    $args['fields']['Rack'] = 'B12';
});
$t->check(
    'a field of a plugin is on the card, below the lines',
    1 === preg_match('~id="dashboard-attention"[^>]*></ul><div[^>]*><dt>Rack</dt><dd>B12</dd></div>~', $index())
);

$recent = static function ($state) {
    $GLOBALS['filter_input_fixture'][INPUT_GET] = null === $state ? [] : ['state' => $state];
    $page = (new \ReflectionClass(TaskManagement::class))->newInstanceWithoutConstructor();
    ob_start();
    $page->recent();
    $doc = new \DOMXPath(efdParse((string)ob_get_clean()));
    $found = [];
    foreach ([
        '//input[@id="task-initial-tab"]',
        '//input[@name="recent-state-filter"][@checked]',
        '//select[@id="recent-type-filter"]/option[@selected]'
    ] as $query) {
        $values = [];
        foreach ($doc->query($query) as $node) {
            $values[] = $node instanceof \DOMElement ? $node->getAttribute('value') : null;
        }
        $found[] = implode(',', $values);
    }

    return $found;
};
$got = $recent('failed');
$t->check(
    'state=failed: the Recent tab with Failed and All Types, got ' . json_encode($got),
    ['recent', 'failed', 'all'] === $got
);
foreach ([null, '', 'complete', 'FAILED', '"><script>'] as $state) {
    $got = $recent($state);
    $t->check(
        'state ' . json_encode($state) . ' is ignored, got ' . json_encode($got),
        ['recent', 'all', 'imaging'] === $got
    );
}

$t->finish();
