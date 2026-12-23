<?php
/**
 * A multicast join by name takes only a session with this whole name, in any
 * case, and with the image of the host (#3431).
 *
 * Two running sessions of different images can share a name in one storage
 * group. The join compared the name, the state and the group only, so a host
 * could receive the image of the other session. A `%` in the name was a
 * wildcard. Accents and trailing spaces do not matter, as before.
 *
 * Two entry points, both on a real database:
 *
 *  - POST /host/{id}/task with `sessionjoin`, through the real router. The
 *    scope check of that route judges the same sessions as the join. API v2
 *    (POST /hosts/{id}/tasks) reaches the same check.
 *  - the boot menu: IpxeBootMenu::multijoin(), which the typed name and the
 *    session PIN both end in, and sesscheck(), which reads the typed name.
 *    The menu gives the host the image of the session, so the user joins the
 *    session they chose.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/multicast-join-by-name-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast join by name: FOG_TEST_DSN not set\n";
    exit(0);
}

/** The master node lookup asks whether the node answers: yes. */
class JoinNameOnline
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

/** A plugin that limits every account to image 950. */
class JoinNameImageScope
{
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_WHERE' === $event && 'image' === $arguments['classname']) {
            $arguments['where'] = '`images`.`imageID` = 950';
        }
        return $this;
    }

    public function listenerCount($event)
    {
        return 0;
    }
}

// Child: one boot menu step for host 911. argv is --menu, the database, the
// method, its argument (a session id, or the typed name), and the account:
// '' for none, 'limited' for one that may use image 950 only, 'pending' for
// that account at a pending host.
if ('--menu' === ($argv[1] ?? '')) {
    FogTestHarness::boot('multicast-join-by-name');
    apiRouteBindRealDb($argv[2]);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new JoinNameOnline());
    FogTestHarness::setStatic('FOGBase', 'Host', new FOG\Items\Host(911));
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new FOG\Items\User(1));
    $account = null;
    if ('' !== ($argv[5] ?? '')) {
        $account = 1;
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['task.task', 'tasktype.8', 'host.view']]);
        FogTestHarness::setStatic('FOGBase', 'HookManager', new JoinNameImageScope());
        // Nobody is signed in at the menu; the account comes as an argument.
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new FOG\Items\User(0));
        FogTestHarness::setStatic(
            'FOGBase',
            'Host',
            (new FOG\Items\Host(911))->set('pending', 'pending' === $argv[5] ? 1 : 0)
        );
    }
    $menu = (new \ReflectionClass(FOG\Boot\IpxeBootMenu::class))->newInstanceWithoutConstructor();
    if ('multijoin' === $argv[3]) {
        $menu->multijoin((int)$argv[4], 'tester', $account);
    } else {
        $body = (string)tempnam(sys_get_temp_dir(), 'fog-join-name-');
        file_put_contents($body, 'sessname=' . rawurlencode($argv[4]));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        FOG\Boot\IpxeForm::$source = $body;
        if ('sesscreate' === $argv[3]) {
            $_POST['sessclients'] = '2';
            $_POST['sessminutes'] = '1';
        }
        $menu->sesscheck($account);
        unlink($body);
    }
    FogTestHarness::verdict(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the join reads.
$pdo->exec("SET SESSION sql_mode = ''");
// Host 911 has image 950. Images 950 and 951 are in storage group 960. Group
// 962 is another group. Host 902 is on another site.
foreach ([
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (911, 'own', 950), (912, 'in-site', 950), (902, 'off-site', 950)",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1')",
    "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one')",
    'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)',
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 911), (901, 912)',
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n'), (2, 'Multiple', 'mps')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES '
        . "(950, 'mine', 'mine', 1, 1, 1, '1'), (951, 'other', 'other', 1, 2, 1, '1')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g'), (962, 'h')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1'), (951, 960, '1')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)",
    "INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (8, 'Multi-Cast', 'share-alt', 'type=down mc=yes', 'fog', 'both')",
] as $sql) {
    $pdo->exec($sql);
}

/**
 * Puts the sessions of one case in place, all queued, and removes the tasks.
 *
 * @param \PDO  $pdo      the connection
 * @param array $sessions id => [name, image, group, started, id of a host in
 *                        it, archived generation or null for Current]
 *
 * @return void
 */
function joinSessions(\PDO $pdo, array $sessions)
{
    $pdo->exec('DELETE FROM `multicastSessionsAssoc`');
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `multicastSessions`');
    $add = $pdo->prepare(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msSessClients`, `msInterface`,'
        . ' `msState`, `msNFSGroupID`, `msSenderPID`, `msTransferStart`,'
        . ' `msArchiveGeneration`) '
        . "VALUES (?, ?, ?, ?, 2, 'lo', 1, ?, ?, ?, ?)"
    );
    foreach ($sessions as $id => $row) {
        list($name, $image, $group, $started, $hostID, $generation) = $row + ['', 0, 960, false, 0, null];
        $add->execute([
            $id, $name, 51000 + 2 * ($id - 900), $image, $group,
            $started ? 7 : 0, $started ? date('Y-m-d H:i:s') : null,
            $generation
        ]);
        if ($hostID > 0) {
            $pdo->exec(
                'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`)'
                . " VALUES ('x', $hostID, 8, 1, $id)"
            );
        }
    }
}

/**
 * What host 911 joined: the session id, 'new <name> <image> <image path>
 * <image type>' for a session the join made, or 'none'.
 *
 * @param \PDO $pdo the connection
 *
 * @return int|string
 */
function joinedSession(\PDO $pdo)
{
    $row = $pdo->query(
        'SELECT `msID`, `msName`, `msImage`, `msLogPath`, `msIsDD` FROM `tasks`'
        . ' JOIN `multicastSessions` ON `msID` = `taskMulticastSessionID` WHERE `taskHostID` = 911'
    )->fetch(\PDO::FETCH_NUM);
    if (!$row) {
        return 'none';
    }

    return (int)$row[0] > 930 ? "new $row[1] $row[2] $row[3] $row[4]" : (int)$row[0];
}

// ------------------------------------------------------------ the REST route
$scoped = ['SNAP_PERMS' => 'host.view,host.task,tasktype.8,task.view,task.create,task.edit,image.view'];
// Session 930 is over; it makes every new id larger than 930.
$over = [930 => ['over', 0]];
// what => [sessions, the name, the environment, the status, what it joined]
$cases = [
    'the session of the host image, not its namesake' => [
        [920 => ['dup', 951], 921 => ['dup', 950]], 'dup', [], 200, 921
    ],
    'a namesake of another image alone: a new session' => [
        [920 => ['dup', 951]], 'dup', [], 200, 'new dup 950 mine 1'
    ],
    'a started namesake of another image: a new session' => [
        [920 => ['dup', 951, 960, true]], 'dup', [], 200, 'new dup 950 mine 1'
    ],
    'a session of another storage group: a new session' => [
        [920 => ['dup', 950, 962]], 'dup', [], 200, 'new dup 950 mine 1'
    ],
    '% is no wildcard' => [[920 => ['lab', 950]], '%', [], 200, 'new % 950 mine 1'],
    'a name with % takes its own session' => [
        [920 => ['lab 50', 950], 921 => ['lab 5%', 950]], 'lab 5%', [], 200, 921
    ],
    '_ is no wildcard' => [[920 => ['lab', 950]], 'l_b%', [], 200, 'new l_b% 950 mine 1'],
    '* is no wildcard' => [[920 => ['lab', 950]], '*', [], 200, 'new * 950 mine 1'],
    'the case of the name does not matter, as before' => [
        [920 => ['Lab', 950]], 'lab', [], 200, 920
    ],
    'the first session has started, the second is open: the open one' => [
        [920 => ['dup', 950, 960, true], 921 => ['dup', 950]], 'dup', [], 200, 921
    ],
    // The scope check of a site user judges the started ones too.
    'scope: the started session is off-site, the open one is not' => [
        [920 => ['dup', 950, 960, true, 902], 921 => ['dup', 950, 960, false, 912]], 'dup', $scoped, 404, 'none'
    ],
    'scope: the open session is off-site, the started one is not' => [
        [920 => ['dup', 950, 960, true, 912], 921 => ['dup', 950, 960, false, 902]], 'dup', $scoped, 404, 'none'
    ],
    // The scope check of a site user.
    'scope: the session of the host image is off-site' => [
        [920 => ['dup', 950, 960, false, 902]], 'dup', $scoped, 404, 'none'
    ],
    'scope: a namesake of another image is not the one joined' => [
        [920 => ['dup', 951, 960, false, 902], 921 => ['dup', 950, 960, false, 912]], 'dup', $scoped, 200, 921
    ],
    'scope: % does not name an off-site session' => [
        [920 => ['lab', 950, 960, false, 902]], '%', $scoped, 200, 'new % 950 mine 1'
    ],
    'scope: a name with % is judged by its own session' => [
        [920 => ['lab 5%', 950, 960, false, 902]], 'lab 5%', $scoped, 404, 'none'
    ],
];
foreach ($cases as $what => list($sessions, $name, $env, $status, $joins)) {
    joinSessions($pdo, $sessions + $over);
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 5 WHERE `msID` = 930');
    $body = ['taskTypeID' => 8, 'wol' => 0, 'taskName' => $name, 'sessionjoin' => true];
    $r = wsafeRequest(__FILE__, $db, 'POST', '/fog/host/911/task', (string)json_encode($body), $env);
    $got = joinedSession($pdo);
    $t->check(
        "REST, $what: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 200),
        $status === $r['status'] && $joins === $got
    );
}
joinSessions($pdo, [920 => ['dup', 950, 960, true]] + $over);
$body = ['taskTypeID' => 8, 'wol' => 0, 'taskName' => 'dup', 'sessionjoin' => true];
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/host/911/task', (string)json_encode($body));
$t->check(
    "REST, a started session of the host image still refuses the join: {$r['status']}",
    $r['status'] >= 400 && 'none' === joinedSession($pdo)
);
// A name that is no text is refused before a task is written.
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    foreach ([['dup'], ['like' => 'd%'], []] as $name) {
        joinSessions($pdo, [920 => ['dup', 950]] + $over);
        $body = ['taskTypeID' => 8, 'wol' => 0, 'taskName' => $name, 'sessionjoin' => true];
        $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/host/911/task", (string)json_encode($body));
        $t->check(
            "REST, $prefix, a join with the name " . json_encode($name) . " is a 400: {$r['status']} " . substr($r['body'], 0, 300),
            400 === $r['status'] && false !== strpos($r['body'], 'Invalid value for taskName')
            && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn()
        );
    }
}

// API v2 reaches the same rule through V2Handler.
$v2 = $scoped + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
// what => [the host in the session, the name, the status, what it joined]
$cases = [
    'the session has a host of another site' => [902, 'dup', 404, 'none'],
    'the session is of the own site' => [912, 'dup', 201, 920],
    'the name is no text' => [912, ['dup'], 422, 'none'],
];
foreach ($cases as $what => list($hostID, $name, $status, $joins)) {
    joinSessions($pdo, [920 => ['dup', 950, 960, false, $hostID]] + $over);
    $body = ['taskTypeId' => 8, 'wol' => false, 'taskName' => $name, 'sessionJoin' => true];
    $r = wsafeRequest(__FILE__, $db, 'POST', '/fog/api/v2/hosts/911/tasks', (string)json_encode($body), $v2, false);
    $got = joinedSession($pdo);
    $t->check(
        "API v2, $what: {$r['status']} " . json_encode($got) . ' ' . substr($r['body'], 0, 300),
        $status === $r['status'] && $joins === $got
    );
}

// ------------------------------------------------------------- the boot menu
$menu = static function ($method, $argument, $account = '') use ($db, $pdo) {
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog-join-name-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--menu', $db, $method, (string)$argument, $account],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    unlink($errFile);

    return [joinedSession($pdo), $out];
};
// what => [sessions, method, argument, what it joined]
$cases = [
    'the chosen session, of another image than the host' => [
        [920 => ['dup', 950], 921 => ['dup', 951]], 'multijoin', 921, 921
    ],
    'the chosen session, of the host image' => [
        [920 => ['dup', 951], 921 => ['dup', 950]], 'multijoin', 921, 921
    ],
    'the first of two with one name and one image' => [
        [920 => ['dup', 951], 921 => ['dup', 951]], 'multijoin', 920, 920
    ],
    'the second of two with one name and one image' => [
        [920 => ['dup', 951], 921 => ['dup', 951]], 'multijoin', 921, 921
    ],
    'the chosen session is in another group: the namesake with its image' => [
        [919 => ['dup', 950], 920 => ['dup', 951, 962], 921 => ['dup', 951]], 'multijoin', 920, 921
    ],
    'the chosen session is in another group, no namesake with its image: a new session' => [
        [919 => ['dup', 950], 920 => ['dup', 951, 962]], 'multijoin', 920, 'new dup 951 other 2'
    ],
    'the chosen session is in another group, its first namesake has started: the open one' => [
        [919 => ['dup', 951, 960, true], 920 => ['dup', 951, 962], 921 => ['dup', 951]], 'multijoin', 920, 921
    ],
    'the chosen session has started: refused, never its open namesake' => [
        [920 => ['dup', 951, 960, true], 921 => ['dup', 951]], 'multijoin', 920, 'none',
        'already started'
    ],
    'a typed name' => [[920 => ['lab', 951]], 'sesscheck', 'lab', 920],
    'a typed % names no session' => [[920 => ['lab', 951]], 'sesscheck', '%', 'none'],
    'a typed name no session has: 0 goes back to the name without the wait' => [
        [920 => ['lab', 951]], 'sesscheck', 'nowhere', 'none',
        'iseq ${sessclients} 0 || read sessminutes'
    ],
    'a typed name with % finds its own session' => [
        [920 => ['lab 50', 950], 921 => ['lab 5%', 951]], 'sesscheck', 'LAB 5%', 921
    ],
    'a stored name with % and a trailing space' => [[920 => ['lab 5% ', 951]], 'sesscheck', 'lab 5%', 920],
    'a typed name with % and an accent, in another case' => [
        [920 => ['LÉB 5%', 951]], 'sesscheck', 'léb 5%', 920
    ],
    'a typed name, the first session has started: the open one' => [
        [920 => ['dup', 951, 960, true], 921 => ['dup', 951]], 'sesscheck', 'dup', 921
    ],
    'a typed name, the second session has started: the open one' => [
        [920 => ['dup', 951], 921 => ['dup', 951, 960, true]], 'sesscheck', 'dup', 920
    ],
    'a typed name, first with another image: the one with the image of the host' => [
        [920 => ['dup', 951], 921 => ['dup', 950]], 'sesscheck', 'dup', 921
    ],
    'a typed name, started with the image of the host, open with another: refused' => [
        [920 => ['dup', 951], 921 => ['dup', 950, 960, true]], 'sesscheck', 'dup', 'none',
        'echo That session has already started'
    ],
    'a typed name, only with another image: that session' => [
        [920 => ['dup', 951]], 'sesscheck', 'dup', 920
    ],
    'a typed name, open in the group of the host and first in another: its own group' => [
        [920 => ['dup', 951, 962], 921 => ['dup', 951]], 'sesscheck', 'dup', 921
    ],
    'a typed name, the image of the host only in another group: never the other image' => [
        [920 => ['dup', 950, 962], 921 => ['dup', 951]], 'sesscheck', 'dup', 'new dup 950 mine 1'
    ],
    'a typed name, started in the group of the host and open in another: refused' => [
        [920 => ['dup', 951, 960, true], 921 => ['dup', 951, 962]], 'sesscheck', 'dup', 'none',
        'echo That session has already started'
    ],
    'the chosen session is in another group, its namesake has started: refused on the screen' => [
        [920 => ['dup', 951, 962], 921 => ['dup', 951, 960, true]], 'multijoin', 920, 'none',
        'echo That session has already started'
    ],
    'a typed name, one started, one open, one archived in another group: the open one' => [
        [919 => ['dup', 950, 960, true], 920 => ['dup', 950], 921 => ['dup', 950, 962, false, 0, 1]],
        'sesscheck', 'dup', 920
    ],
    'a typed name, every session has started: refused' => [
        [920 => ['dup', 951, 960, true], 921 => ['dup', 951, 960, true]], 'sesscheck', 'dup', 'none',
        'That session has already started'
    ],
];
foreach ($cases as $what => $case) {
    list($sessions, $method, $argument, $joins) = $case;
    $says = $case[4] ?? 'No session found with that name';
    joinSessions($pdo, $sessions + $over);
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 5 WHERE `msID` = 930');
    list($got, $out) = $menu($method, $argument);
    $t->check(
        "menu, $what: " . json_encode($got) . ' [' . substr($out, -500) . ']',
        $joins === $got && ('none' !== $joins || false !== strpos($out, $says))
    );
}

// An account that may use image 950 only. The image the host would receive
// decides, whatever the name is. what => [sessions, method, argument,
// account, what it joined]; 'none' is a refusal for the image.
$refusal = "session's image is not in a site this account manages";
$cases = [];
foreach (['lab', 'lab 5%', 'lab\\%5', 'A\\b 100%', 'A\\b', 'lab% '] as $name) {
    $what = json_encode($name);
    $cases["$what, chosen"] = [[920 => [$name, 951]], 'multijoin', 920, 'limited', 'none'];
    $cases["$what, chosen, image in scope"] = [[920 => [$name, 950]], 'multijoin', 920, 'limited', 920];
    $cases["$what, chosen in another group"] = [[920 => [$name, 951, 962]], 'multijoin', 920, 'limited', 'none'];
    $cases["$what, pending host"] = [[920 => [$name, 951]], 'multijoin', 920, 'pending', 'none'];
    $cases["$what, typed"] = [[920 => [$name, 951]], 'sesscheck', $name, 'limited', 'none'];
    $cases["$what, typed, image in scope"] = [[920 => [$name, 950]], 'sesscheck', $name, 'limited', 920];
}
foreach ($cases as $what => list($sessions, $method, $argument, $account, $joins)) {
    joinSessions($pdo, $sessions + $over);
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 5 WHERE `msID` = 930');
    list($got, $out) = $menu($method, $argument, $account);
    $refused = false !== strpos($out, $refusal);
    $t->check(
        "image scope, $what: " . json_encode($got) . ' [' . substr($out, -300) . ']',
        $joins === $got && $refused === ('none' === $joins) && false === strpos($out, 'img=')
    );
}
// A session of another site does not take the host, so its image does not
// refuse the name (#3535).
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (902, 'two')");
foreach ([
    'a name that only another site uses, created' => [[], 'sesscreate', 'lab', 'new lab 950 mine 1'],
    'a name that another site uses too, chosen' => [[920 => ['lab', 950]], 'multijoin', 920, 920],
] as $what => list($sessions, $method, $argument, $joins)) {
    joinSessions($pdo, $sessions + [921 => ['lab', 951, 962]] + $over);
    $pdo->exec('UPDATE `multicastSessions` SET `msState` = 5 WHERE `msID` = 930');
    $pdo->exec('UPDATE `multicastSessions` SET `msSiteID` = 902 WHERE `msID` = 921');
    list($got, $out) = $menu($method, $argument, 'limited');
    $t->check(
        "image scope, $what: " . json_encode($got) . ' [' . substr($out, -300) . ']',
        $joins === $got && false === strpos($out, $refusal)
    );
}

$t->finish();
