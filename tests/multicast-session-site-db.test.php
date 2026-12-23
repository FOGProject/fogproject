<?php
/**
 * A multicast session belongs to one site or to all sites (#3535).
 *
 * Only a host of the session's site, or of no site, may join it. A new session
 * takes the one site its hosts share, and the create form and the API let a
 * user who is limited to sites name only one of their own. The session list,
 * cancel and the task page actions are in bulk-cancel-site-scope-db.test.php.
 *
 * The world: sites 901 and 902, and 903 the catch-all. Host 911 is the one
 * that joins; each case sets its sites. Host 912 is in 901, 913 in 902, 914 in
 * no site, 915 in 901 and 902. User 1 is the API user; it is limited when it
 * holds named permissions and a site, and unbound when it holds '*'.
 *
 * Every case is a child process: the real router, the real boot menu, the real
 * create form, on a real database.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/multicast-session-site-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast session site: FOG_TEST_DSN not set\n";
    exit(0);
}

/** The master node lookup asks whether the node answers: yes. */
class SessionSiteOnline
{
    public function process($urls, $method = 'GET', $data = null)
    {
        return [];
    }

    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

const SITE_LIMITED = 'host.view,host.task,tasktype.8,task.view,task.task,task.create,task.edit,image.view,image.task';

/**
 * Binds a child to the scratch database and signs user 1 in.
 *
 * @param string $database the scratch database
 * @param string $perms    '*' or a comma list
 *
 * @return void
 */
function siteChildBoot($database, $perms)
{
    FogTestHarness::boot('multicast-session-site');
    apiRouteBindRealDb($database);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new SessionSiteOnline());
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new FOG\Items\User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
}

// The boot menu for host 911. argv: --menu, database, method, argument.
if ('--menu' === ($argv[1] ?? '')) {
    siteChildBoot($argv[2], '*');
    FogTestHarness::setStatic('FOGBase', 'Host', new FOG\Items\Host(911));
    $menu = (new \ReflectionClass(FOG\Boot\IpxeBootMenu::class))->newInstanceWithoutConstructor();
    if ('multijoin' === $argv[3]) {
        $menu->multijoin((int)$argv[4], 'tester');
    } elseif ('pin' === $argv[3]) {
        // argv 4 = session, argv 5 = 1 for the confirmed post.
        $issued = FOG\Items\BootPin::issueForSession((int)$argv[4], 1);
        $_POST['bootpin'] = $issued['pin'];
        $_POST['mac0'] = '00:11:22:33:44:01';
        if ('1' === ($argv[5] ?? '')) {
            $_POST['sessionPinConfirm'] = '1';
        }
        $menu->bootPin();
    } else {
        $body = (string)tempnam(sys_get_temp_dir(), 'fog-session-site-');
        file_put_contents($body, 'sessname=' . rawurlencode($argv[4]));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        FOG\Boot\IpxeForm::$source = $body;
        if ('sesscreate' === $argv[3]) {
            $_POST['sessclients'] = '2';
            $_POST['sessminutes'] = '1';
        }
        $menu->sesscheck();
        unlink($body);
    }
    FogTestHarness::verdict(0);
}

// The site child of a session, as MulticastSession::childFor() inserts it.
if ('--child' === ($argv[1] ?? '')) {
    siteChildBoot($argv[2], '*');
    $Child = FogTestHarness::callStatic(
        'MulticastSession',
        '_childInsert',
        [
            new FOG\Items\MulticastSession((int)$argv[3]),
            new FOG\Items\StorageNode(961),
            new FOG\Items\StorageGroup(960),
            52000,
        ]
    );
    echo $Child ? 'child=' . (int)$Child->get('id') : 'no child';
    echo "\n";
    FogTestHarness::verdict(0);
}

// The create form of Images > Multicast Image, under php-cgi so that
// filter_input() reads the post.
if ('1' === (string)getenv('SITE_PAGE')) {
    siteChildBoot((string)getenv('SITE_DB'), (string)getenv('SITE_PERMS'));
    $page = (new \ReflectionClass(FOG\Pages\ImageManagement::class))->newInstanceWithoutConstructor();
    $field = new \ReflectionMethod(FOG\Pages\ImageManagement::class, '_sessionSiteField');
    $field->setAccessible(true);
    $answer = ['field' => $field->invoke(null, ''), 'saved' => false, 'error' => ''];
    try {
        $answer['saved'] = (bool)$page->sessionCreate()->save();
    } catch (\Exception $e) {
        $answer['error'] = $e->getMessage();
    }
    echo 'SITE-RESULT:' . json_encode($answer) . "\n";
    FogTestHarness::verdict(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the join reads.
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (911, 'own', 950), (912, 'in-a', 950), (913, 'in-b', 950), (914, 'no-site', 950), (915, 'both', 950)",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1'), (912, '00:11:22:33:44:02', '1'), (913, '00:11:22:33:44:03', '1'), (914, '00:11:22:33:44:04', '1'), (915, '00:11:22:33:44:05', '1')",
    "INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (901, 'alpha', NULL), (902, 'beta', NULL), (903, 'all', 1)",
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 912), (902, 913), (901, 915), (902, 915)',
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'mine', 'mine', 1, 1, 1, '1')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)",
    "INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (8, 'Multi-Cast', 'share-alt', 'type=down mc=yes', 'fog', 'both')",
    "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (970, 'a-and-none'), (971, 'a-and-b'), (972, 'a-and-both'), (973, 'none')",
    'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (912, 970), (914, 970), (912, 971), (913, 971), (912, 972), (915, 972), (914, 973)',
] as $sql) {
    $pdo->exec($sql);
}

/**
 * Resets the sessions and tasks, the sites of host 911 and of user 1.
 *
 * @param \PDO  $pdo      the connection
 * @param array $sessions id => [name, site or null, id of a host in it]
 * @param int[] $host     the sites of host 911
 * @param int[] $user     the sites of user 1
 *
 * @return void
 */
function siteWorld(\PDO $pdo, array $sessions, array $host = [], array $user = [])
{
    foreach (['multicastSessionsAssoc', 'tasks', 'multicastSessions', 'siteUserMembers', 'bootPins'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DELETE FROM `siteHostMembers` WHERE `shmHostID` = 911');
    foreach ($host as $site) {
        $pdo->exec("INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($site, 911)");
    }
    foreach ($user as $site) {
        $pdo->exec("INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES ($site, 1)");
    }
    $add = $pdo->prepare(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msSessClients`, `msInterface`,'
        . " `msState`, `msNFSGroupID`, `msSiteID`) VALUES (?, ?, ?, 950, 2, 'lo', 1, 960, ?)"
    );
    foreach ($sessions as $id => $row) {
        list($name, $site, $hostID) = $row + ['', null, 0];
        $add->execute([$id, $name, 51000 + 2 * ($id - 900), $site]);
        if ($hostID > 0) {
            $pdo->exec(
                'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`)'
                . " VALUES ('x', $hostID, 8, 1, $id)"
            );
            $pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES ($id, LAST_INSERT_ID())");
        }
    }
    // Session 930 is over; it makes every new id larger than 930.
    $pdo->exec(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`, `msState`) VALUES (930, \'over\', 960, 5)'
    );
}

/**
 * What a host joined: the session id, 'new <site>' for a session made for it,
 * or 'none'.
 *
 * @param \PDO $pdo    the connection
 * @param int  $hostID the host
 *
 * @return int|string
 */
function siteJoined(\PDO $pdo, $hostID = 911)
{
    $row = $pdo->query(
        'SELECT `msID`, `msSiteID` FROM `tasks`'
        . ' JOIN `multicastSessions` ON `msID` = `taskMulticastSessionID`'
        . " WHERE `taskHostID` = $hostID ORDER BY `taskID` DESC"
    )->fetch(\PDO::FETCH_NUM);
    if (!$row) {
        return 'none';
    }
    return (int)$row[0] > 930 ? 'new ' . ($row[1] ?? 'all') : (int)$row[0];
}

/** Rows that a refused join must not add. */
function siteRows(\PDO $pdo)
{
    return $pdo->query(
        'SELECT (SELECT COUNT(*) FROM `tasks`), (SELECT COUNT(*) FROM `multicastSessions`),'
        . ' (SELECT COUNT(*) FROM `multicastSessionsAssoc`)'
    )->fetch(\PDO::FETCH_NUM);
}

$other = 'That session belongs to another site';
$rest = static function ($method, $uri, array $body, $perms = '*') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($body), ['SNAP_PERMS' => $perms]);
};
$child = static function (array $args) {
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog-session-site-err-');
    $proc = proc_open(
        array_merge([PHP_BINARY, __FILE__], array_map('strval', $args)),
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    unlink($errFile);
    return $out;
};
$join = static function ($name) use ($rest) {
    return $rest('POST', '/fog/host/911/task', ['taskTypeID' => 8, 'wol' => 0, 'taskName' => $name, 'sessionjoin' => true]);
};

// ---------------------------------------------------------- join by name, API
$both = [920 => ['lab', 901], 921 => ['lab', 902]];
foreach ([
    'a host of the site' => [[920 => ['lab', 901]], [901], 920],
    'a host with no site' => [[920 => ['lab', 901]], [], 920],
    'a host in sites 901 and 902' => [[920 => ['lab', 901]], [901, 902], 920],
    'a host only in the catch-all' => [[920 => ['lab', 901]], [903], 920],
    'a host of another site' => [[920 => ['lab', 901]], [902], 'none'],
    'a session of all sites' => [[920 => ['lab', null]], [902], 920],
    'two of one name: the one of the host site' => [$both, [902], 921],
] as $what => list($sessions, $host, $want)) {
    siteWorld($pdo, $sessions, $host);
    $before = siteRows($pdo);
    $r = $join('lab');
    $got = siteJoined($pdo);
    $t->check("API join, $what: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 200), $want === $got);
    if ('none' === $want) {
        $t->check(
            "API join, $what, says why and creates nothing: " . substr($r['body'], 0, 200),
            400 === $r['status'] && false !== strpos($r['body'], $other) && $before === siteRows($pdo)
        );
    }
}

// --------------------------------------------------------- the automatic join
$auto = static function () use ($rest) {
    return $rest('POST', '/fog/host/911/task', ['taskTypeID' => 8, 'wol' => 0, 'taskName' => 'auto']);
};
siteWorld($pdo, [920 => ['auto', 901, 912]], [901]);
$r = $auto();
$t->check("automatic join, the session of the site: {$r['status']} " . json_encode(siteJoined($pdo)), 920 === siteJoined($pdo));
// The session's own site refuses, whatever sites its hosts are in now.
siteWorld($pdo, [920 => ['auto', 902, 912]], [901]);
$r = $auto();
$t->check("automatic join, a session of another site: {$r['status']} " . json_encode(siteJoined($pdo)), 'new 901' === siteJoined($pdo));

// ------------------------------------------------ the site of a single deploy
foreach (['one site' => [[901], 'new 901'], 'no site' => [[], 'new all'], 'two sites' => [[901, 902], 'new all']] as $what => list($host, $want)) {
    siteWorld($pdo, [], $host);
    $r = $auto();
    $t->check("single deploy, a host in $what: {$r['status']} " . json_encode(siteJoined($pdo)), $want === siteJoined($pdo));
}

// ------------------------------------------------- the site of a group deploy
foreach ([970 => 'new 901', 971 => 'new all', 972 => 'new 901', 973 => 'new all'] as $group => $want) {
    siteWorld($pdo, []);
    $r = $rest('POST', "/fog/group/$group/task", ['taskTypeID' => 8, 'wol' => 0, 'taskName' => "g$group"]);
    $member = (int)$pdo->query("SELECT MIN(`gmHostID`) FROM `groupMembers` WHERE `gmGroupID` = $group")->fetchColumn();
    $got = siteJoined($pdo, $member);
    $t->check("group deploy $group: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 200), $want === $got);
}

// ----------------------------------------------------------- the site's child
siteWorld($pdo, [920 => ['lab', 901]]);
$out = $child(['--child', $db, 920]);
$site = $pdo->query('SELECT `msSiteID` FROM `multicastSessions` WHERE `msParentID` = 920')->fetchColumn();
$t->check('a site child has the site of its parent [' . trim(substr($out, -200)) . ']', 901 === (int)$site);

// -------------------------------------------------------------- the boot menu
foreach ([
    'the chosen session' => ['multijoin', 920],
    'a typed name' => ['sesscheck', 'lab'],
    'a session created by name' => ['sesscreate', 'lab'],
] as $what => list($method, $argument)) {
    foreach (['another site' => [[902], 'none'], 'the site' => [[901], 920]] as $whose => list($host, $want)) {
        siteWorld($pdo, [920 => ['lab', 901]], $host);
        $before = siteRows($pdo);
        $out = $child(['--menu', $db, $method, $argument]);
        $got = siteJoined($pdo);
        $t->check("menu, $what, a host of $whose: " . json_encode($got) . ' [' . substr($out, -300) . ']', $want === $got);
        if ('none' === $want) {
            $t->check(
                "menu, $what, says why and creates nothing [" . substr($out, -300) . ']',
                false !== strpos($out, $other) && $before === siteRows($pdo)
            );
        }
    }
}
siteWorld($pdo, $both, [902]);
$out = $child(['--menu', $db, 'sesscheck', 'lab']);
$t->check('menu, two of one name: the one of the host site ' . json_encode(siteJoined($pdo)), 921 === siteJoined($pdo));
foreach (['the first post' => '', 'the confirmed post' => '1'] as $what => $confirm) {
    siteWorld($pdo, [920 => ['lab', 901]], [902]);
    $before = siteRows($pdo);
    $out = $child(['--menu', $db, 'pin', 920, $confirm]);
    $t->check(
        "PIN, $what, a host of another site is refused [" . substr($out, -300) . ']',
        false !== strpos($out, $other) && $before === siteRows($pdo)
    );
}
siteWorld($pdo, [920 => ['lab', 901]], [901]);
$out = $child(['--menu', $db, 'pin', 920, '1']);
$t->check('PIN, a host of the site joins [' . substr($out, -300) . ']', 920 === siteJoined($pdo));

// ------------------------------------------------------- the other API writes
$task = static function ($hostID) use ($pdo) {
    $pdo->exec(
        'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) '
        . "VALUES ('x', $hostID, 8, 1)"
    );
    return (int)$pdo->lastInsertId();
};
$inSession = static function () use ($pdo) {
    return [
        (int)$pdo->query('SELECT COUNT(*) FROM `multicastSessionsAssoc` WHERE `msID` = 920')->fetchColumn(),
        (int)$pdo->query('SELECT COUNT(*) FROM `tasks` WHERE `taskMulticastSessionID` = 920')->fetchColumn(),
    ];
};
foreach ([913 => false, 912 => true] as $hostID => $allowed) {
    $whose = $allowed ? 'the site' : 'another site';
    $writes = [
        'an association create' => static function () use ($rest, $task, $hostID) {
            return $rest('POST', '/fog/multicastsessionassociation/create', ['msID' => 920, 'taskID' => $task($hostID)]);
        },
        'an association edit' => static function () use ($rest, $task, $hostID, $pdo) {
            $id = $task($hostID);
            $pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (930, $id)");
            $row = (int)$pdo->lastInsertId();
            return $rest('PUT', "/fog/multicastsessionassociation/$row/edit", ['msID' => 920]);
        },
        'a task create' => static function () use ($rest, $hostID) {
            return $rest(
                'POST',
                '/fog/task/create',
                ['name' => 'y', 'hostID' => $hostID, 'typeID' => 8, 'stateID' => 1, 'multicastSessionID' => 920]
            );
        },
        'a task edit' => static function () use ($rest, $task, $hostID) {
            $id = $task($hostID);
            return $rest('PUT', "/fog/task/$id/edit", ['multicastSessionID' => 920]);
        },
    ];
    foreach ($writes as $what => $write) {
        siteWorld($pdo, [920 => ['lab', 901]]);
        $r = $write();
        $rows = $inSession();
        $joined = 0 < array_sum($rows);
        // A task create over REST always answers 400, because the model
        // requires `id`. Only the refusal of the site can be seen there.
        if ($allowed && 'a task create' === $what) {
            continue;
        }
        $t->check(
            "$what, a host of $whose: {$r['status']} " . json_encode($rows) . ' ' . substr($r['body'], 0, 200),
            $allowed
                ? $r['status'] < 300 && $joined
                : 400 === $r['status'] && !$joined && false !== strpos($r['body'], $other)
        );
    }
}

// ------------------------------------------------- the site of an API create
$newSite = static function () use ($pdo) {
    $row = $pdo->query('SELECT `msID`, `msSiteID` FROM `multicastSessions` ORDER BY `msID` DESC LIMIT 1')->fetch(\PDO::FETCH_NUM);
    return (int)$row[0] > 930 ? ($row[1] ?? 'all') : 'none';
};
// what => [the user's sites, perms, the body's siteID or false, status class, the site]
/** @var array<string, array{0: list<int>, 1: string, 2: int|false, 3: int, 4: int|string}> $creates */
$creates = [
    'one site, none named' => [[901], SITE_LIMITED, false, 2, 901],
    'one site, their own' => [[901], SITE_LIMITED, 901, 2, 901],
    'one site, another' => [[901], SITE_LIMITED, 902, 404, 'none'],
    'one site, one that does not exist' => [[901], SITE_LIMITED, 999, 404, 'none'],
    'one site, the catch-all' => [[901], SITE_LIMITED, 903, 404, 'none'],
    'two sites, none named' => [[901, 902], SITE_LIMITED, false, 2, 'all'],
    'two sites, one of them' => [[901, 902], SITE_LIMITED, 902, 2, 902],
    'unbound, none named' => [[], '*', false, 2, 'all'],
    'unbound, a site' => [[], '*', 902, 2, 902],
    'unbound, the catch-all' => [[], '*', 903, 2, 'all'],
];
foreach ($creates as $what => list($sites, $perms, $siteID, $status, $want)) {
    siteWorld($pdo, [], [], $sites);
    $body = ['name' => 'made', 'stateID' => 1, 'storagegroupID' => 960];
    if (false !== $siteID) {
        $body['siteID'] = $siteID;
    }
    $r = $rest('POST', '/fog/multicastsession/create', $body, $perms);
    $got = $newSite();
    $ok = 2 === $status ? $r['status'] < 300 : $status === $r['status'];
    $t->check(
        "API create, $what: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 200),
        $ok && (string)$want === (string)$got
    );
}
$stored = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `msSiteID` FROM `multicastSessions` WHERE `msID` = 920')->fetchColumn();
};
siteWorld($pdo, [920 => ['lab', 901]]);
$r = $rest('PUT', '/fog/multicastsession/920/edit', ['siteID' => 902]);
$t->check("API edit cannot change the site: {$r['status']}", 400 === $r['status'] && 901 === $stored());
$r = $rest('PUT', '/fog/multicastsession/920/edit', ['siteID' => 901, 'sessclients' => 3]);
$t->check("API edit that sends the stored site back: {$r['status']} " . substr($r['body'], 0, 200), $r['status'] < 300 && 901 === $stored());

// -------------------------------------------------------------- the page form
$form = static function ($posted, $perms) use ($db) {
    $body = http_build_query(
        ['sessionname' => 'paged', 'image' => 950, 'sessioncount' => 2, 'sessiontimeout' => 5]
        + (null === $posted ? [] : ['sessionsite' => $posted])
    );
    $env = wsafeEnv($db, [
        'SITE_PAGE' => '1', 'SITE_DB' => $db, 'SITE_PERMS' => $perms,
        'REDIRECT_STATUS' => '200', 'SCRIPT_FILENAME' => __FILE__, 'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => (string)strlen($body),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ]);
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog-session-site-err-');
    $proc = proc_open(
        [problemCgiBinary(), '-q'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    unlink($errFile);
    preg_match('/SITE-RESULT:(.*)$/m', $out, $found);
    return (json_decode($found[1] ?? '', true) ?: []) + ['field' => '', 'saved' => false, 'error' => substr($out, 0, 400)];
};
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the create form cases did not run');
    echo "note: no php-cgi binary, the create form cases did not run\n";
} else {
    // what => [the user's sites, perms, posted, saved, the site]
    foreach ([
        'one site, none posted' => [[901], SITE_LIMITED, null, true, 901],
        'one site, another posted' => [[901], SITE_LIMITED, 902, false, 'none'],
        'two sites, none posted' => [[901, 902], SITE_LIMITED, '', false, 'none'],
        'two sites, one of them' => [[901, 902], SITE_LIMITED, 902, true, 902],
        'unbound, all sites' => [[], '*', '', true, 'all'],
        'unbound, a site' => [[], '*', 902, true, 902],
        'unbound, a site that does not exist' => [[], '*', 999, false, 'none'],
    ] as $what => list($sites, $perms, $posted, $saved, $want)) {
        siteWorld($pdo, [], [], $sites);
        $answer = $form($posted, $perms);
        $got = $newSite();
        $t->check(
            "create form, $what: " . json_encode($got) . ' ' . $answer['error'],
            $saved === $answer['saved'] && (string)$want === (string)$got
        );
        if ('one site, none posted' === $what) {
            $t->check('the form shows the only site as text: ' . $answer['field'], false !== strpos($answer['field'], 'alpha') && false === strpos($answer['field'], '<select'));
        } elseif ('two sites, none posted' === $what) {
            $t->check(
                'the form makes a user of two sites pick: ' . $answer['field'],
                false !== strpos($answer['field'], 'required') && false === strpos($answer['field'], 'All sites')
                && false !== strpos($answer['field'], 'beta')
            );
        } elseif ('unbound, all sites' === $what) {
            $t->check(
                'the form offers all sites first, and no catch-all: ' . $answer['field'],
                false !== strpos($answer['field'], '<option value="">All sites</option><option value="901"')
                && false === strpos($answer['field'], 'value="903"')
            );
        }
    }
}

// ----------------------------------------------------------- no sites in use
$pdo->exec('DELETE FROM `siteHostMembers`');
$pdo->exec('DELETE FROM `sites` WHERE `siteCatchAll` IS NULL');
siteWorld($pdo, [920 => ['lab', null]]);
$r = $join('lab');
$t->check("no sites in use, the join works as before: {$r['status']}", 920 === siteJoined($pdo));
siteWorld($pdo, []);
$r = $auto();
$t->check("no sites in use, a new session has no site: {$r['status']}", 'new all' === siteJoined($pdo));

$t->finish();
