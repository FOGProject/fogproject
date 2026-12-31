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
 * A limited user never makes a session of all sites by naming none, a failed
 * read of the sites refuses and cancels nothing, and a session of another
 * site in another storage group does not take a name from the boot menu.
 *
 * Under the deploy policy Require Verified (#4643), the form, an API create, an
 * API edit and a bulk edit refuse a session whose image is not verified on the
 * node that sends it. A user who may not see that node or that image gets no
 * names.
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

/**
 * Hides one object from a limited user, as a plugin can. SITE_HIDE is
 * <node>:<id>, such as storagenode:961.
 *
 * @return void
 */
function siteHide()
{
    $hide = (string)getenv('SITE_HIDE');
    if ('' === $hide) {
        return;
    }
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use ($hide) {
            if ($hide === $arguments['node'] . ':' . $arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

/** The API child calls this before the request runs. */
function apiRouteRigHook()
{
    siteHide();
}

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
    siteHide();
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

// Retry incomplete hosts. argv: --retry, database, session, host ids.
if ('--retry' === ($argv[1] ?? '')) {
    siteChildBoot($argv[2], '*');
    try {
        $made = (new FOG\Items\MulticastSession((int)$argv[3]))
            ->retryHosts(array_map('intval', explode(',', $argv[4])), 'tester');
        echo 'retried=', (int)$made['sessionID'], "\n";
    } catch (\Exception $e) {
        echo 'refused=', $e->getMessage(), "\n";
    }
    FogTestHarness::verdict(0);
}

// The PIN list of a user. argv: --pins, database, permissions.
if ('--pins' === ($argv[1] ?? '')) {
    siteChildBoot($argv[2], $argv[3]);
    $mgr = new FOG\Managers\BootPinManager();
    $ids = array_column($mgr->listing(), 'id');
    sort($ids);
    echo 'SITE-RESULT:' . json_encode([$ids, array_values(array_filter([971, 972, 973, 974, 975, 976], [$mgr, 'canSee']))]) . "\n";
    FogTestHarness::verdict(0);
}

// The site reads of MulticastSession. argv: --reads, database.
if ('--reads' === ($argv[1] ?? '')) {
    siteChildBoot($argv[2], '*');
    $class = 'FOG\Items\MulticastSession';
    $tryFor = static function (callable $call) {
        try {
            return ['value' => $call()];
        } catch (\Exception $e) {
            return ['threw' => $e->getMessage()];
        }
    };
    echo 'SITE-RESULT:' . json_encode([
        'siteOf' => $tryFor(static function () use ($class) {
            return $class::siteOf(920);
        }),
        'acceptsHost' => $tryFor(static function () use ($class) {
            return $class::acceptsHost(920, 911);
        }),
        'sitesOfHosts' => $tryFor(static function () {
            return FOG\Auth\SiteScope::sitesOfHosts([911]);
        }),
        'siteForHosts' => $tryFor(static function () use ($class) {
            return $class::siteForHosts([911]);
        }),
    ]) . "\n";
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
    "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (970, 'a-and-none'), (971, 'a-and-b'), (972, 'a-and-both'), (973, 'none'), (974, 'both')",
    'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (912, 970), (914, 970), (912, 971), (913, 971), (912, 972), (915, 972), (914, 973), (915, 974)',
    'INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 974)',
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
    $pdo->exec("UPDATE `hosts` SET `hostPending` = '0' WHERE `hostID` = 911");
    $pdo->exec('DELETE FROM `snapinTasks`');
    $pdo->exec('DELETE FROM `snapinJobs`');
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
$rest = static function ($method, $uri, array $body, $perms = '*', array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($body), ['SNAP_PERMS' => $perms] + $more);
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

// A user who is limited to sites gets their own of two shared sites.
foreach (['a single deploy' => [911, '/fog/host/911/task', 'host.view,host.task'], 'a group deploy' => [915, '/fog/group/974/task', 'group.view,group.task,host.view,host.task']] as $what => list($member, $uri, $perms)) {
    siteWorld($pdo, [], [901, 902], [901]);
    $r = $rest('POST', $uri, ['taskTypeID' => 8, 'wol' => 0, 'taskName' => 'mine'], SITE_LIMITED . ",$perms");
    $got = siteJoined($pdo, $member);
    $t->check("$what by a user of one of the two shared sites: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 200), 'new 901' === $got);
}

// ------------------------------------------------------------------ the retry
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (916, 'no-site-too', 950)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (916, '00:11:22:33:44:06', '1')");
/** A session of $site whose tasks for $hosts were canceled. */
$retryWorld = static function ($site, array $hosts) use ($pdo) {
    siteWorld($pdo, [920 => ['lab', $site]]);
    foreach ($hosts as $hostID) {
        $pdo->exec(
            'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`)'
            . " VALUES ('x', $hostID, 8, 5, 920)"
        );
        $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (920, LAST_INSERT_ID())');
    }
};
$retried = static function (array $hosts) use ($pdo, $child, $db) {
    $out = $child(['--retry', $db, 920, implode(',', $hosts)]);
    preg_match('/retried=(\d+)/', $out, $found);
    $site = isset($found[1])
        ? $pdo->query('SELECT `msSiteID` FROM `multicastSessions` WHERE `msID` = ' . (int)$found[1])->fetchColumn()
        : false;
    return [false === $site ? 'none' : ($site ?? 'all'), substr($out, -300)];
};
foreach ([
    'the site of the parent, when each host may join it' => [901, [915, 914], 901],
    'the site of the hosts, when one is of another site' => [901, [913, 914], 902],
    'the site of the hosts, when the parent is for all sites' => [null, [912, 914], 901],
    'all sites, when the hosts share none' => [null, [912, 913], 'all'],
] as $what => list($site, $hosts, $want)) {
    $retryWorld($site, $hosts);
    list($got, $out) = $retried($hosts);
    $t->check("retry, $what: " . json_encode($got) . " [$out]", (string)$want === (string)$got);
}

// ------------------------------------------------------------- a failed read
/** Runs $run while a table is missing. */
$without = static function ($table, callable $run) use ($pdo) {
    $pdo->exec("RENAME TABLE `$table` TO `{$table}_gone`");
    try {
        return $run();
    } finally {
        $pdo->exec("RENAME TABLE `{$table}_gone` TO `$table`");
    }
};
$reads = static function () use ($child, $db) {
    preg_match('/SITE-RESULT:(.*)$/m', $child(['--reads', $db]), $found);
    return json_decode($found[1] ?? '', true) ?: [];
};
siteWorld($pdo, [920 => ['lab', 901]], [901]);
$got = $without('multicastSessions', $reads);
$t->check(
    'a failed read of the session: no site is known, and the host is refused ' . json_encode($got),
    ['value' => null] === ($got['siteOf'] ?? null) && ['value' => false] === ($got['acceptsHost'] ?? null)
);
siteWorld($pdo, [920 => ['lab', 901]], [901]);
$got = $without('siteHostMembers', $reads);
$t->check(
    'a failed read of the host sites: the host is refused, and no site is made up ' . json_encode($got),
    ['value' => null] === ($got['sitesOfHosts'] ?? null) && ['value' => false] === ($got['acceptsHost'] ?? null)
    && false !== strpos((string)($got['siteForHosts']['threw'] ?? ''), 'could not be read')
);
/** A queued snapin of a host, which a deploy and a retry cancel. */
$snapin = static function ($hostID) use ($pdo) {
    $pdo->exec("INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (990, $hostID, 1)");
};
$snapinState = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `sjStateID` FROM `snapinJobs` WHERE `sjID` = 990')->fetchColumn();
};
siteWorld($pdo, []);
$snapin(912);
$before = siteRows($pdo);
$r = $without('siteHostMembers', static function () use ($rest) {
    return $rest('POST', '/fog/group/970/task', ['taskTypeID' => 8, 'wol' => 0, 'taskName' => 'g']);
});
$t->check(
    "group deploy, a failed read cancels and creates nothing: {$r['status']} {$snapinState()} " . substr($r['body'], 0, 200),
    $r['status'] >= 400 && 1 === $snapinState() && $before === siteRows($pdo)
);
$retryWorld(901, [912, 914]);
$snapin(912);
$before = siteRows($pdo);
$out = $without('siteHostMembers', static function () use ($child, $db) {
    return $child(['--retry', $db, 920, '912,914']);
});
$t->check(
    "retry, a failed read cancels and creates nothing: {$snapinState()} [" . substr($out, -300) . ']',
    false !== strpos($out, 'refused=') && 1 === $snapinState() && $before === siteRows($pdo)
);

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

// A pending host takes the session itself, not one it joins by name.
siteWorld($pdo, [920 => ['lab', 901]], [902]);
$pdo->exec("UPDATE `hosts` SET `hostPending` = '1' WHERE `hostID` = 911");
$before = siteRows($pdo);
$out = $child(['--menu', $db, 'multijoin', 920]);
$t->check(
    'menu, a pending host of another site is refused [' . substr($out, -300) . ']',
    false !== strpos($out, $other) && $before === siteRows($pdo)
);

// A pending host and archived sessions of one name (#3407): it gets the
// session of its own site, and a refusal only when no session takes it. The
// archived one has no archive rows here, so the menu names the archive.
foreach ([
    'the site archived, another site archived' => [$both, [920 => 0, 921 => 0], 'rchived'],
    'the site Current, another site archived' => [$both, [920 => 0], 'port=51042 '],
    'another site archived only' => [[920 => ['lab', 901]], [920 => 0], ''],
] as $what => list($sessions, $archived, $says)) {
    $refused = '' === $says;
    siteWorld($pdo, $sessions, [902]);
    $pdo->exec("UPDATE `hosts` SET `hostPending` = '1' WHERE `hostID` = 911");
    foreach ($archived as $id => $generation) {
        $pdo->exec("UPDATE `multicastSessions` SET `msArchiveGeneration` = $generation WHERE `msID` = $id");
    }
    $before = siteRows($pdo);
    $out = $child(['--menu', $db, 'sesscheck', 'lab']);
    $t->check(
        "menu, a pending host types a name, $what [" . substr($out, -400) . ']',
        $refused === (false !== strpos($out, $other))
        && ($refused || false !== strpos($out, $says))
        && false === strpos($out, 'More than one multicast session')
        && (!$refused || $before === siteRows($pdo))
    );
}

// Another site's session in another storage group does not hold the name.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (962, 'h')");
foreach ([
    'a typed name' => ['sesscheck', 'lab', 'none'],
    'a session created by name' => ['sesscreate', 'lab', 'new 902'],
    'the chosen session' => ['multijoin', 922, 'new 902'],
] as $what => list($method, $argument, $want)) {
    siteWorld($pdo, [922 => ['lab', 901]], [902]);
    $pdo->exec('UPDATE `multicastSessions` SET `msNFSGroupID` = 962 WHERE `msID` = 922');
    $out = $child(['--menu', $db, $method, $argument]);
    $got = siteJoined($pdo);
    $t->check(
        "menu, $what, another site's session in another group: " . json_encode($got) . ' [' . substr($out, -300) . ']',
        $want === $got && false === strpos($out, $other)
        && ('sesscheck' !== $method || false !== strpos($out, 'No session found'))
    );
}

// --------------------------------------------- a site that is deleted
// The scratch tables carry no foreign keys: add the declared one.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('multicastSessions' === $fk['child'] && 'msSiteID' === $fk['column']) {
        $pdo->exec(
            'ALTER TABLE `multicastSessions` ADD CONSTRAINT `fk_test_site` FOREIGN KEY (`msSiteID`) '
            . "REFERENCES `{$fk['parent']}` (`{$fk['pcolumn']}`) ON DELETE {$fk['action']}"
        );
    }
}
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (904, 'gone')");
siteWorld($pdo, [920 => ['lab', 904, 912]], [902]);
$r = $rest('DELETE', '/fog/site/904/delete', []);
$left = $pdo->query('SELECT `msSiteID`, `msState` FROM `multicastSessions` WHERE `msID` = 920')->fetch(\PDO::FETCH_NUM);
$join('lab');
$t->check(
    "a deleted site leaves its live session, for all sites: {$r['status']} " . json_encode($left) . ' ' . json_encode(siteJoined($pdo)),
    $r['status'] < 300 && null === $left[0] && 1 === (int)$left[1] && 920 === siteJoined($pdo)
);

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
    'two sites, none named' => [[901, 902], SITE_LIMITED, false, 400, 'none'],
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
    if (400 === $status) {
        $t->check("API create, $what, says why: " . substr($r['body'], 0, 200), false !== strpos($r['body'], 'Choose a site for the session.'));
    }
}
// A limited user with no site, and one whose sites cannot be read.
$make = static function () use ($rest) {
    return $rest('POST', '/fog/multicastsession/create', ['name' => 'made', 'stateID' => 1, 'storagegroupID' => 960], SITE_LIMITED);
};
siteWorld($pdo, []);
$r = $make();
$t->check(
    "API create, a limited user with no site: {$r['status']} " . substr($r['body'], 0, 200),
    400 === $r['status'] && false !== strpos($r['body'], 'no site') && 'none' === $newSite()
);
siteWorld($pdo, [], [], [901]);
$r = $without('siteUserMembers', $make);
$t->check(
    "API create, the user's sites cannot be read: {$r['status']} " . substr($r['body'], 0, 200),
    $r['status'] >= 400 && false !== stripos($r['body'], 'try again') && 'none' === $newSite()
);
$stored = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `msSiteID` FROM `multicastSessions` WHERE `msID` = 920')->fetchColumn();
};
siteWorld($pdo, [920 => ['lab', 901]]);
$r = $rest('PUT', '/fog/multicastsession/920/edit', ['siteID' => 902]);
$t->check("API edit cannot change the site: {$r['status']}", 400 === $r['status'] && 901 === $stored());
$r = $rest('PUT', '/fog/multicastsession/920/edit', ['siteID' => 901, 'sessclients' => 3]);
$t->check("API edit that sends the stored site back: {$r['status']} " . substr($r['body'], 0, 200), $r['status'] < 300 && 901 === $stored());
siteWorld($pdo, [920 => ['lab', null]]);
$r = $rest('PUT', '/fog/multicastsession/920/edit', ['siteID' => 903, 'sessclients' => 3]);
$t->check("API edit that sends the catch-all again: {$r['status']} " . substr($r['body'], 0, 200), $r['status'] < 300 && 0 === $stored());

// ------------------------------------------------------------- the PIN list
// Of user 2: 971 on another site, 972 on the own site, 973 on all sites with no
// host, 974 on the own site with a host of another site, 976 on all sites with
// a host of another site. 975 is the caller's own, on the session of 976.
$pdo->exec("INSERT IGNORE INTO `users` (`uId`, `uName`) VALUES (2, 'someone')");
siteWorld($pdo, [920 => ['b', 902], 921 => ['a', 901, 914], 922 => ['all', null], 923 => ['moved', 901, 913], 924 => ['mixed', null, 913]], [], [901]);
foreach ([971 => [920, 2], 972 => [921, 2], 973 => [922, 2], 974 => [923, 2], 975 => [924, 1], 976 => [924, 2]] as $pin => list($session, $by)) {
    $pdo->exec(
        'INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`, `bpExpires`)'
        . " VALUES ($pin, 'h$pin', 'session', $session, $by, '2099-01-01 00:00:00')"
    );
}
foreach (['a user of one site' => [SITE_LIMITED, [972, 973, 975]], 'an administrator' => ['*', [971, 972, 973, 974, 975, 976]]] as $what => list($perms, $want)) {
    $out = $child(['--pins', $db, $perms]);
    preg_match('/SITE-RESULT:(.*)$/m', $out, $found);
    $got = json_decode($found[1] ?? '', true);
    $t->check("PIN list and single read, $what: " . json_encode($got) . ('' === ($found[1] ?? '') ? substr($out, -300) : ''), [$want, $want] === $got);
}
$codes = [];
foreach ([971, 974, 976, 972, 975] as $pin) {
    $codes[$pin] = $rest('DELETE', "/fog/bootpin/$pin", [], SITE_LIMITED)['status'];
}
$left = $pdo->query('SELECT `bpID` FROM `bootPins` WHERE `bpRevoked` = 0 ORDER BY `bpID`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'PIN revoke, a user of one site: ' . json_encode($codes) . ' active ' . json_encode($left),
    [404, 404, 404] === [$codes[971], $codes[974], $codes[976]]
        && $codes[972] < 300 && $codes[975] < 300 && [971, 973, 974, 976] === array_map('intval', $left)
);

// -------------------------------------------------------------- the page form
$form = static function ($posted, $perms, array $more = []) use ($db) {
    $body = http_build_query(
        ['sessionname' => 'paged', 'image' => 950, 'sessioncount' => 2, 'sessiontimeout' => 5]
        + (null === $posted ? [] : ['sessionsite' => $posted])
    );
    $env = wsafeEnv($db, $more + [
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
$haveCgi = '' !== trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if (!$haveCgi) {
    FogTestHarness::failIfCiLacksCgi('the create form cases did not run');
    echo "note: no php-cgi binary, the create form cases did not run\n";
} else {
    // what => [the user's sites, perms, posted, saved, the site]
    foreach ([
        'one site, none posted' => [[901], SITE_LIMITED, null, true, 901],
        'one site, another posted' => [[901], SITE_LIMITED, 902, false, 'none'],
        'two sites, none posted' => [[901, 902], SITE_LIMITED, '', false, 'none'],
        'two sites, one of them' => [[901, 902], SITE_LIMITED, 902, true, 902],
        'no site' => [[], SITE_LIMITED, null, false, 'none'],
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
        } elseif ('no site' === $what) {
            $t->check('the form says the account has no site: ' . $answer['error'], false !== strpos($answer['error'], 'no site'));
        } elseif ('two sites, none posted' === $what) {
            $t->check('the form asks for a site: ' . $answer['error'], 'Choose a site for the session.' === $answer['error']);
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
    // The form does not offer a disabled image. A posted id is refused too.
    $pdo->exec("UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 950");
    siteWorld($pdo, []);
    $answer = $form('', '*');
    $pdo->exec("UPDATE `images` SET `imageEnabled` = '1' WHERE `imageID` = 950");
    $t->check(
        'create form, a disabled image: ' . $answer['error'],
        false === $answer['saved'] && 'Image is not enabled' === $answer['error'] && 'none' === $newSite()
    );
}

// ----------------------------------------- the policy Require Verified (#4643)
// Groups 960 and 963 have one master each, 961 and 964. Group 965 has no node.
foreach ([
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (963, 'g2'), (965, 'empty')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (964, 'node2', '1', 963, '127.0.0.2', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "UPDATE `nfsGroupMembers` SET `ngmMemberName` = 'node1' WHERE `ngmID` = 961",
    "UPDATE `images` SET `imageName` = 'win11', `imageGeneration` = 1 WHERE `imageID` = 950",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`, `imageGeneration`) VALUES (951, 'win10', 'win10', 1, 1, 1, '1', 1)",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 963, '0'), (951, 960, '1'), (951, 963, '0')",
] as $sql) {
    $pdo->exec($sql);
}
// The scratch tables carry no foreign keys: add the declared one.
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('multicastSessions' === $fk['child'] && 'msNFSGroupID' === $fk['column']) {
        $pdo->exec(
            'ALTER TABLE `multicastSessions` ADD CONSTRAINT `fk_test_group` FOREIGN KEY (`msNFSGroupID`) '
            . "REFERENCES `{$fk['parent']}` (`{$fk['pcolumn']}`) ON DELETE {$fk['action']}"
        );
    }
}
$policy = static function ($mode) use ($pdo) {
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYDEPLOYPOLICY'");
    $pdo->exec(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
        . "VALUES ('IMAGEVERIFYDEPLOYPOLICY', '', '$mode', 'x')"
    );
};
/** The only copies: [image, node, state] each. */
$copies = static function (array $rows) use ($pdo) {
    $pdo->exec('DELETE FROM `imageVerifications`');
    foreach ($rows as list($image, $node, $state)) {
        $pdo->exec(
            'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`) '
            . "VALUES ($image, $node, 1, '$state')"
        );
    }
};
/** Moves the master of group 963. */
$moveMaster = static function ($group) use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmGroupID` = $group WHERE `ngmID` = 964");
};
$rowOf = static function ($id) use ($pdo) {
    return $pdo->query("SELECT * FROM `multicastSessions` WHERE `msID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$refused = static function ($label, $image = 'win11', $node = 'node1') {
    return "Image $image on master node $node is not verified ($label); the multicast session is refused (policy Require Verified)";
};
$noNames = 'The image is not verified on the master node of the storage group; the multicast session is refused (policy Require Verified)';
$twoMasters = '. FOG does not check this image, because the storage group has more than one master node. Keep only one master node.';
/** The refusal text of an API answer, when the answer has the given shape. */
$textOf = static function (array $r, $v1) {
    $body = json_decode($r['body'], true) ?: [];
    if ($v1) {
        return 422 === $r['status'] && 'request.refused' === ($body['code'] ?? '') ? ($body['detail'] ?? '') : null;
    }
    return 406 === $r['status'] ? ($body['error'] ?? '') : null;
};
$createUris = ['/fog/multicastsession/create', '/fog/api/v1/multicastsession'];
$new = ['name' => 'made', 'stateID' => 1, 'storagegroupID' => 960, 'image' => 950];

// what => [policy, copies, the group of node 964, the refusal or null]
foreach ([
    'no copy is verified' => ['require', [], 963, $refused('Not Verified')],
    'the copy on the master is Failed' => ['require', [[950, 961, 'failed']], 963, $refused('Failed')],
    'verified only in another storage group' => ['require', [[950, 964, 'verified']], 963, $refused('Not Verified')],
    'two masters and a new capture' => ['require', [], 960, $refused('Not Verified') . $twoMasters],
    'verified on the master' => ['require', [[950, 961, 'verified']], 963, null],
    'not verified, with Off' => ['off', [], 963, null],
    'not verified, with Warn' => ['warn', [], 963, null],
] as $what => list($mode, $rows, $group, $want)) {
    $policy($mode);
    $copies($rows);
    $moveMaster($group);
    foreach ($createUris as $v1 => $uri) {
        siteWorld($pdo, []);
        $r = $rest('POST', $uri, $new);
        $t->check(
            'policy, API create' . ($v1 ? ' v1' : '') . ", $what: {$r['status']} {$newSite()} " . substr($r['body'], 0, 400),
            null === $want
                ? $r['status'] < 300 && 'all' === $newSite()
                : $want === $textOf($r, $v1) && 'none' === $newSite()
        );
    }
    if ($haveCgi) {
        siteWorld($pdo, []);
        $answer = $form('', '*');
        $t->check(
            "policy, create form, $what: {$newSite()} " . $answer['error'],
            null === $want
                ? $answer['saved'] && 'all' === $newSite()
                : !$answer['saved'] && $want === $answer['error'] && 'none' === $newSite()
        );
    }
}
$policy('require');
$moveMaster(963);

// The master of the group that the session names sends, not the image's.
$copies([[950, 964, 'verified']]);
siteWorld($pdo, []);
$r = $rest('POST', $createUris[0], ['storagegroupID' => 963] + $new);
$t->check(
    "policy, API create in a second group with a verified copy: {$r['status']} " . substr($r['body'], 0, 200),
    $r['status'] < 300 && 'all' === $newSite()
);
$copies([]);
foreach (['no image' => array_diff_key($new, ['image' => 1]), 'an image that does not exist' => ['image' => 999] + $new] as $what => $body) {
    siteWorld($pdo, []);
    $r = $rest('POST', $createUris[0], $body);
    $t->check("policy, API create, $what: {$r['status']} " . substr($r['body'], 0, 200), $r['status'] < 300 && 'all' === $newSite());
}

// A storage group with no node, and one that does not exist.
foreach ($createUris as $v1 => $uri) {
    $what = 'API create' . ($v1 ? ' v1' : '');
    siteWorld($pdo, []);
    $r = $rest('POST', $uri, ['storagegroupID' => 965] + $new);
    $t->check(
        "policy, $what, a storage group with no node: {$r['status']} " . substr($r['body'], 0, 300),
        'No master nodes available' === $textOf($r, $v1) && 'none' === $newSite()
    );
    $answers = [];
    foreach (['off', 'require'] as $mode) {
        $policy($mode);
        siteWorld($pdo, [920 => ['lab', null]]);
        $r = $rest('POST', $uri, ['storagegroupID' => 999] + $new);
        $edit = $rest('PUT', $v1 ? '/fog/api/v1/multicastsession/920' : '/fog/multicastsession/920/edit', ['storagegroupID' => 999]);
        $answers[$mode] = [$r['status'], $r['body'], $edit['status'], $edit['body'], $newSite(), $rowOf(920)['msNFSGroupID']];
    }
    $t->check(
        "policy, $what and edit, a storage group that does not exist, as with Off: " . json_encode($answers),
        $answers['off'] === $answers['require']
            && $answers['off'][0] >= 400 && false !== strpos($answers['off'][1], 'storagegroupID')
            && $answers['off'][2] >= 400 && false !== strpos($answers['off'][3], 'storagegroupID')
            && 'none' === $answers['off'][4] && 960 === (int)$answers['off'][5]
    );
}
$policy('off');
siteWorld($pdo, []);
$r = $rest('POST', $createUris[0], ['storagegroupID' => 965] + $new);
$t->check("policy Off, API create, a storage group with no node: {$r['status']}", $r['status'] < 300 && 'all' === $newSite());
$policy('require');

// An edit: another image, or another storage group.
foreach ([
    'an image that is not verified' => [[[950, 961, 'verified']], ['image' => 951], $refused('Not Verified', 'win10')],
    'a storage group with no verified copy' => [[[950, 961, 'verified']], ['storagegroupID' => 963], $refused('Not Verified', 'win11', 'node2')],
    'an image that is verified' => [[[951, 961, 'verified']], ['image' => 951], null],
    'the same image and group, another client count' => [[], ['image' => 950, 'storagegroupID' => 960, 'sessclients' => 7], null],
    'the canceled state' => [[], ['stateID' => 5], null],
] as $what => list($rows, $body, $want)) {
    $copies($rows);
    foreach (['/fog/multicastsession/920/edit', '/fog/api/v1/multicastsession/920'] as $v1 => $uri) {
        siteWorld($pdo, [920 => ['lab', null]]);
        $before = $rowOf(920);
        $r = $rest('PUT', $uri, $body);
        $t->check(
            'policy, API edit' . ($v1 ? ' v1' : '') . ", $what: {$r['status']} " . substr($r['body'], 0, 400),
            null === $want
                ? $r['status'] < 300 && $before !== $rowOf(920)
                : $want === $textOf($r, $v1) && $before === $rowOf(920)
        );
    }
}
// An object, as a read embeds it, is no id. It is not read as id 1.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`, `imageGeneration`) VALUES (1, 'first', 'first', 1, 1, 1, '1', 1)");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'first')");
$copies([]);
foreach (['image' => 950, 'storagegroupID' => 960] as $field => $id) {
    $answers = [];
    foreach (['off', 'require'] as $mode) {
        $policy($mode);
        siteWorld($pdo, [920 => ['lab', null]]);
        $r = $rest('PUT', '/fog/multicastsession/920/edit', [$field => ['id' => $id]]);
        $answers[$mode] = [$r['status'], $r['body']];
    }
    $t->check("policy, API edit with an object as $field, as with Off: " . json_encode($answers), $answers['off'] === $answers['require']);
}
// Other spellings that the save stores as an id are checked as that id.
foreach (['a list' => [[951, 2], 'win10'], 'a NUL' => ["951\0", 'win10'], 'a space' => ['951 ', 'win10'], 'true' => [true, 'first']] as $what => list($value, $name)) {
    siteWorld($pdo, [920 => ['lab', null]]);
    $before = $rowOf(920);
    $r = $rest('PUT', '/fog/multicastsession/920/edit', ['image' => $value]);
    $t->check(
        "policy, API edit, an image sent as $what: {$r['status']} " . substr($r['body'], 0, 300),
        $refused('Not Verified', $name) === $textOf($r, false) && $before === $rowOf(920)
    );
}
// The site node of a session sends it, not the master of its group.
foreach ([964 => null, 961 => $refused('Not Verified', 'win10', 'node2')] as $node => $want) {
    $copies([[951, $node, 'verified']]);
    siteWorld($pdo, [920 => ['lab', null]]);
    $pdo->exec('UPDATE `multicastSessions` SET `msNodeID` = 964 WHERE `msID` = 920');
    $r = $rest('PUT', '/fog/multicastsession/920/edit', ['image' => 951]);
    $t->check(
        "policy, API edit of a session of a site node, verified on $node: {$r['status']} " . substr($r['body'], 0, 300),
        null === $want
            ? $r['status'] < 300 && 951 === (int)$rowOf(920)['msImage']
            : $want === $textOf($r, false) && 950 === (int)$rowOf(920)['msImage']
    );
}

// A bulk edit: 920 in group 960, 921 in group 963.
foreach (['/fog/multicastsession/join', '/fog/api/v1/multicastsession/join'] as $v1 => $uri) {
    foreach ([
        'another image, verified for the first session only' => [[[951, 961, 'verified']], ['image' => 951], $refused('Not Verified', 'win10', 'node2')],
        'another image, verified for both' => [[[951, 961, 'verified'], [951, 964, 'verified']], ['image' => 951], null],
        'an image that is not verified, another client count' => [[], ['sessclients' => 7], null],
    ] as $what => list($rows, $body, $want)) {
        $copies($rows);
        siteWorld($pdo, [920 => ['one', null], 921 => ['two', null]]);
        $pdo->exec('UPDATE `multicastSessions` SET `msNFSGroupID` = 963 WHERE `msID` = 921');
        $before = [$rowOf(920), $rowOf(921)];
        $r = $rest('PUT', $uri, ['ids' => [920, 921]] + $body);
        $after = [$rowOf(920), $rowOf(921)];
        $t->check(
            'policy, bulk edit' . ($v1 ? ' v1' : '') . ", $what: {$r['status']} " . substr($r['body'], 0, 400),
            null === $want
                ? $r['status'] < 300 && $before[0] !== $after[0] && $before[1] !== $after[1]
                : $want === $textOf($r, $v1) && $before === $after
        );
    }
}

// A user who may not see the node or the image gets no names, and with two
// masters no reason.
$copies([]);
$moveMaster(960);
$hidden = ['SITE_HIDE' => 'storagenode:961'];
foreach ($createUris as $v1 => $uri) {
    siteWorld($pdo, [], [], [901]);
    $r = $rest('POST', $uri, $new, SITE_LIMITED, $hidden);
    $t->check(
        'policy, API create' . ($v1 ? ' v1' : '') . ", the node is hidden: {$r['status']} " . substr($r['body'], 0, 400),
        $noNames === $textOf($r, $v1) && 'none' === $newSite()
            && false === strpos($r['body'], 'node1') && false === strpos($r['body'], 'win11')
    );
}
if ($haveCgi) {
    siteWorld($pdo, [], [], [901]);
    $answer = $form(null, SITE_LIMITED, $hidden);
    $t->check('policy, create form, the node is hidden: ' . $answer['error'], $noNames === $answer['error'] && 'none' === $newSite());
}
$moveMaster(963);
siteWorld($pdo, [920 => ['lab', 901]], [], [901]);
foreach (['image:950' => $noNames, 'image:951' => $refused('Not Verified', 'win11', 'node2')] as $hide => $want) {
    $before = $rowOf(920);
    $r = $rest('PUT', '/fog/multicastsession/920/edit', ['storagegroupID' => 963], SITE_LIMITED, ['SITE_HIDE' => $hide]);
    $t->check(
        "policy, API edit of the storage group, $hide is hidden: {$r['status']} " . substr($r['body'], 0, 400),
        $want === $textOf($r, false) && $before === $rowOf(920)
    );
}

// v2 writes a session by the same path. Another image, and a new session.
$copies([]);
foreach ([950 => 'win11', 951 => 'win10'] as $image => $name) {
    siteWorld($pdo, [920 => ['lab', null]]);
    $before = $rowOf(920);
    $r = 950 === $image
        ? $rest('POST', '/fog/api/v2/multicast-sessions', ['name' => 'made', 'image' => '950', 'storageGroupId' => 960], '*', ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER])
        : $rest('PATCH', '/fog/api/v2/multicast-sessions/920', ['image' => '951'], '*', ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER]);
    $t->check(
        "policy, v2, image $image: {$r['status']} " . substr($r['body'], 0, 400),
        422 === $r['status'] && $refused('Not Verified', $name) === (json_decode($r['body'], true)['detail'] ?? '')
            && 'none' === $newSite() && $before === $rowOf(920)
    );
}
// The policy does not cover a session of an archived generation.
foreach (['/fog/multicastsession/920/edit' => [], '/fog/multicastsession/join' => ['ids' => [920]]] as $uri => $body) {
    siteWorld($pdo, [920 => ['lab', null]]);
    $pdo->exec('UPDATE `multicastSessions` SET `msArchiveGeneration` = 0, `msNodeID` = 961 WHERE `msID` = 920');
    $r = $rest('PUT', $uri, $body + ['storagegroupID' => 963]);
    $t->check(
        "policy, $uri, a session of an archived generation: {$r['status']} " . substr($r['body'], 0, 300),
        $r['status'] < 300 && 963 === (int)$rowOf(920)['msNFSGroupID']
    );
}
$policy('off');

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
