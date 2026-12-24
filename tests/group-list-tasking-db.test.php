<?php
/**
 * Deploy, Multi-Cast and Queue Task on the groups ticked on the group list.
 *
 * The set may do only what each group's own form may do. This drives the real
 * GroupManagement deployMulti()/deployMultiPost() against a real database:
 *
 * - the hosts are the union of the groups' members, each host once: one task
 *   for a host in two groups, and one multicast session for the set;
 * - a group outside the user's sites refuses the whole request, and a member
 *   outside them is not tasked;
 * - a task type the user may not start is refused;
 * - an empty list, a non-numeric id and a missing group refuse; a repeated id
 *   and a group with no hosts do not; groups that are all empty refuse;
 * - a host tasked meanwhile is reported with the 409 and can be left out;
 * - a set cannot be scheduled.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_grouplist_<pid>.
 * FOG_TEST_SERIAL: the multicast case takes the server-wide port lock.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/group-list-tasking-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Pages\GroupManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP group list tasking DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

// The child binds to the parent's database further down.
$pdo = null;
if (false === getenv('GLT_CHILD_DB')) {
    $pdo = efdBoot('grouplist');
} else {
    FogTestHarness::boot('grouplist-child');
}

/**
 * The real page, with the auth gate off and the answer captured.
 *
 * The real jsonSend() ends the request. The 409 is sent from inside
 * deployPost()'s try, so the first answer is kept: the catch there answers
 * again after the throw, which a browser never sees.
 */
class GltPage extends GroupManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        if (null === ($GLOBALS['glt_sent'] ?? null)) {
            $GLOBALS['glt_sent'] = [(int)$code, (array)json_decode($body, true)];
        }
        throw new EfdSent('sent');
    }
}

/** The master node lookup asks whether the node answers: yes. */
class GltAlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

define('GLT_MARKER', 'GLT-RESULT:');

/**
 * Signs in a user with exactly these permissions.
 *
 * @param int   $id    the user id
 * @param array $perms the permissions
 *
 * @return void
 */
function gltUser($id, array $perms)
{
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User($id));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [$id => $perms]);
    SiteScope::forgetCaches();
}

/**
 * Posts, or gets, the set form through the real page.
 *
 * @param string $method deployMultiPost, deployMulti or deployPost
 * @param int    $type   the task type
 * @param array  $fields the request fields
 *
 * @return array [status, decoded body]
 */
function gltSend($method, $type, array $fields)
{
    efdRequest('group', '', 'deployMulti' === $method ? [] : $fields);
    $_GET = 'deployMulti' === $method ? $fields : [];
    $GLOBALS['sub'] = 'deploymulti';
    $GLOBALS['type'] = $type;
    unset($GLOBALS['id']);
    $GLOBALS['glt_sent'] = null;
    try {
        (new GltPage())->{$method}();
    } catch (EfdSent $sent) {
        // Read below: the first answer is the one the browser gets.
    }
    return $GLOBALS['glt_sent'] ?? [0, []];
}

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new GltAlwaysOnline());
FogTestHarness::setStatic('FOGBase', 'ajax', true);
@mkdir(FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);

// Child: a site refusal ends the process, so it runs in one of its own.
if (false !== getenv('GLT_CHILD_DB')) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $pdo = new \PDO(
        $dsn . ';dbname=' . getenv('GLT_CHILD_DB'),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
    efdBind($pdo, (string)getenv('GLT_CHILD_DB'));
    $pdo->exec("SET SESSION sql_mode = ''");
    gltUser(2, ['group.task', 'tasktype.1']);
    $answer = gltSend(
        'deployMultiPost',
        1,
        json_decode((string)getenv('GLT_CHILD_POST'), true)
    );
    echo GLT_MARKER . json_encode($answer) . "\n";
    FogTestHarness::verdict(0);
}

$t = new FogChecks();
if (!$pdo instanceof \PDO) {
    fwrite(STDERR, "FAIL: the parent did not boot a database\n");
    exit(1);
}
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");

/**
 * Groups 1 (hosts 1, 2), 2 (hosts 2, 3) and 3 (no host). Site 2 holds user 2,
 * group 1 and hosts 1 and 2. Group 2 and host 3 are outside it.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function gltSeed(\PDO $pdo)
{
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs',
        'snapinTasks', 'scheduledTasks', 'hosts', 'groups', 'groupMembers',
        'images', 'taskLog', 'webhookEvents', 'taskTypes', 'imageGroupAssoc',
        'nfsGroups', 'nfsGroupMembers', 'imageTypes', 'sites',
        'siteUserMembers', 'siteHostMembers', 'siteGroupMembers'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("DELETE FROM `users` WHERE `uId` = 2");
    $rows = [
        'users (uId, uName, uPass)' => "(2, 'limited', 'x')",
        'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
        'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)'
            => "(1, 'glt-img', 'glt', 1, 1, 9, '1')",
        'nfsGroups (ngID, ngName)' => "(1, 'glt')",
        'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => "(1, 1, '1')",
        'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
            => "(1, 'glt', 1, '1', '1', '192.0.2.1', '/images', '/images', 'fog', 'x', 10)",
        'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced)'
            => "(1, 'Deploy', 'i', 'down', 'both', '', 'type=down', '', '0'),"
            . " (2, 'Capture', 'i', 'up', 'host', '', 'type=up', '', '0'),"
            . " (8, 'Multi-Cast', 'i', 'down', 'group', '', 'type=down mc=yes', '', '0')",
        'hosts (hostID, hostName, hostImage, hostPending)'
            => "(1, 'glt-1', 1, '0'), (2, 'glt-2', 1, '0'), (3, 'glt-3', 1, '0')",
        '`groups` (groupID, groupName)' => "(1, 'glt-a'), (2, 'glt-b'), (3, 'glt-empty')",
        'groupMembers (gmHostID, gmGroupID)' => '(1, 1), (2, 1), (2, 2), (3, 2)',
        'sites (siteID, siteName)' => "(1, 'glt-other'), (2, 'glt-mine')",
        'siteUserMembers (sumSiteID, sumUserID)' => '(2, 2)',
        'siteHostMembers (shmSiteID, shmHostID)' => '(2, 1), (2, 2), (1, 3)',
        'siteGroupMembers (sgmSiteID, sgmGroupID)' => '(2, 1), (1, 2), (2, 3)',
    ];
    foreach ($rows as $into => $values) {
        $pdo->exec("INSERT INTO $into VALUES $values");
    }
    gltUser(1, ['*']);
}

/**
 * Signs in user 1 with only these permissions, on a server with no sites, so
 * the permission is the only thing that can refuse.
 *
 * @param \PDO  $pdo   the connection
 * @param array $perms the permissions
 *
 * @return void
 */
function gltRestrict(\PDO $pdo, array $perms)
{
    foreach (['sites', 'siteUserMembers', 'siteHostMembers', 'siteGroupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    gltUser(1, $perms);
}

/** The host of every task, sorted. */
function gltTasked(\PDO $pdo)
{
    return array_map(
        'intval',
        $pdo->query('SELECT `taskHostID` FROM `tasks` ORDER BY `taskHostID`')
            ->fetchAll(\PDO::FETCH_COLUMN)
    );
}

/** A post naming these groups. */
function gltPost(array $groups, array $more = [])
{
    return $more + [
        'groups' => $groups,
        'scheduleType' => 'instant',
        'image' => '1'
    ];
}

// --- The union: one task for each host. ---
gltSeed($pdo);
list($status, $body) = gltSend('deployMultiPost', 1, gltPost(['1', '2', '3']));
$answer = (string)json_encode($body);
$t->check("union: 201 (got $status $answer)", 201 === $status);
$t->check(
    'union: hosts 1, 2 and 3 get one task each [' . implode(',', gltTasked($pdo)) . ']',
    [1, 2, 3] === gltTasked($pdo)
);

// --- One multicast session for the set. ---
gltSeed($pdo);
list($status, $body) = gltSend('deployMultiPost', 8, gltPost(['1', '2']));
$answer = (string)json_encode($body);
$t->check("multicast: 201 (got $status $answer)", 201 === $status);
$sessions = $pdo->query('SELECT `msName` FROM `multicastSessions`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('multicast: one session [' . count($sessions) . ']', 1 === count($sessions));
$t->check(
    'multicast: named for the set [' . ($sessions[0] ?? '') . ']',
    false !== strpos((string)($sessions[0] ?? ''), '2 selected groups')
);
$t->check(
    'multicast: three hosts, one task each',
    [1, 2, 3] === gltTasked($pdo)
    && 3 === (int)$pdo->query('SELECT COUNT(*) FROM `multicastSessionsAssoc`')->fetchColumn()
);

// --- Edge input. ---
$refused = [
    'empty list' => [[], 'No groups are selected'],
    'a non-numeric id' => [['1', 'x'], 'Invalid group selected'],
    'a zero id' => [['1', '0'], 'Invalid group selected'],
    'a nested array' => [['1', ['2']], 'Invalid group selected'],
    'a missing group' => [['1', '99'], 'A selected group does not exist'],
    'all groups empty' => [['3'], 'No hosts available to be tasked'],
];
foreach ($refused as $name => list($groups, $message)) {
    gltSeed($pdo);
    list($status, $body) = gltSend('deployMultiPost', 1, gltPost($groups));
    $answer = (string)json_encode($body);
    $t->check("$name: 400 (got $status $answer)", 400 === $status);
    $t->check("$name: says why (got $answer)", ($body['error'] ?? null) === $message);
    $t->check("$name: nothing is created", [] === gltTasked($pdo));
}

gltSeed($pdo);
list($status) = gltSend('deployMultiPost', 1, gltPost(['1', '1', '3']));
$t->check("a repeated id and an empty group: 201 (got $status)", 201 === $status);
$t->check('a repeated id tasks each host once', [1, 2] === gltTasked($pdo));

// --- A set cannot be scheduled. ---
gltSeed($pdo);
list($status, $body) = gltSend(
    'deployMultiPost',
    1,
    gltPost(['1', '2'], ['scheduleType' => 'cron', 'scheduleCronMin' => '0',
        'scheduleCronHour' => '1', 'scheduleCronDOM' => '*',
        'scheduleCronMonth' => '*', 'scheduleCronDOW' => '*'])
);
$answer = (string)json_encode($body);
$t->check("scheduled: 400 (got $status $answer)", 400 === $status);
$t->check(
    "scheduled: says why (got $answer)",
    ($body['error'] ?? null) === 'A task for several groups cannot be scheduled'
);
$t->check(
    'scheduled: no task and no scheduled task',
    [] === gltTasked($pdo)
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `scheduledTasks`')->fetchColumn()
);

// --- A host tasked meanwhile: the 409 and createImagePackage(). ---
gltSeed($pdo);
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (50, 2, 1, 1)');
list($status, $body) = gltSend('deployMultiPost', 1, gltPost(['1', '2']));
$answer = (string)json_encode($body);
$t->check("conflict: 409 (got $status $answer)", 409 === $status);
$t->check(
    "conflict: host 2 is listed once (got $answer)",
    [2] === array_column((array)($body['conflicts'] ?? []), 'hostID')
);
$t->check(
    "conflict: the message names a set (got $answer)",
    ($body['error'] ?? null) === '1 hosts in these groups already have a task'
);
$t->check('conflict: nothing new is created', [2] === gltTasked($pdo));
list($status, $body) = gltSend('deployMultiPost', 1, gltPost(['1', '2'], ['conflicts' => 'exclude']));
$answer = (string)json_encode($body);
$t->check("conflict, left out: 201 (got $status $answer)", 201 === $status);
$t->check('conflict, left out: hosts 1 and 3 are tasked', [1, 2, 3] === gltTasked($pdo));

// --- The task type permission. ---
gltSeed($pdo);
gltRestrict($pdo, ['group.task', 'tasktype.8']);
list($status, $body) = gltSend('deployMultiPost', 1, gltPost(['1', '2']));
$answer = (string)json_encode($body);
$t->check("task type not held: 403 (got $status $answer)", 403 === $status);
$t->check('task type not held: nothing is created', [] === gltTasked($pdo));
list($status) = gltSend('deployMulti', 1, ['groups' => ['1', '2']]);
$t->check("task type not held: no form either (got $status)", 400 === $status);
gltSeed($pdo);
gltRestrict($pdo, ['group.task', 'tasktype.1']);
list($status, $body) = gltSend('deployMultiPost', 1, gltPost(['1', '2'], ['firmwarefirst' => '1']));
$t->check("firmware first not held: 403 (got $status " . json_encode($body) . ')', 403 === $status);
$t->check('firmware first not held: nothing is created', [] === gltTasked($pdo));

// --- Site scope. ---
/**
 * Posts as the site-limited user 2, in a child process.
 *
 * @param \PDO  $pdo  the connection
 * @param array $post the POST fields
 *
 * @return string the child's stdout
 */
function gltChild(\PDO $pdo, array $post)
{
    $env = getenv();
    $env['GLT_CHILD_DB'] = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $env['GLT_CHILD_POST'] = (string)json_encode($post);
    $errFile = tmpfile();
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errFile],
        $pipes,
        null,
        $env
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    fclose($errFile);
    return $out;
}

gltSeed($pdo);
$out = gltChild($pdo, gltPost(['1', '2']));
$t->check(
    "one group out of scope: refused [$out]",
    false === strpos($out, GLT_MARKER)
    && false !== strpos($out, 'You do not have permission')
);
$t->check('one group out of scope: nothing is created', [] === gltTasked($pdo));
// The same user may task a group inside the site, so the refusal above is the
// scope and not the fixture. A member outside the site is left out (#2384).
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (3, 1)');
$out = gltChild($pdo, gltPost(['1', '3']));
$t->check("groups in scope: 201 [$out]", false !== strpos($out, GLT_MARKER . '[201,'));
$t->check(
    'a member outside the site is not tasked [' . implode(',', gltTasked($pdo)) . ']',
    [1, 2] === gltTasked($pdo)
);

// --- The form for a set. ---
gltSeed($pdo);
list($status, $body) = gltSend('deployMulti', 1, ['groups' => ['1', '2']]);
$form = (string)($body['msg'] ?? '');
$t->check("form: 200 (got $status " . json_encode($body) . ')', 200 === $status);
foreach ([
    'sub=deploymulti',
    'name="groups[]" value="1"',
    'name="groups[]" value="2"',
    'name="scheduleType" value="instant"',
    'name="image"',
    'Every host in these groups receives this image.'
] as $needle) {
    $t->check("form holds $needle", false !== stripos($form, $needle));
}
$t->check('form offers no schedule choice', false === strpos($form, 'scheduleSingleTime') && false === strpos($form, 'type="radio"'));

// --- The buttons on the list, and the permission of the new sub. ---
foreach ([true, false] as $post) {
    $t->check(
        'deployMulti is group.task (' . ($post ? 'POST' : 'GET') . ')',
        'group.task' === Authorization::resolvePagePermission('group', 'deployMulti', $post)
    );
}
$actions = static function (array $perms) use ($pdo) {
    gltSeed($pdo);
    gltRestrict($pdo, $perms);
    efdRequest('group', '', []);
    $GLOBALS['sub'] = 'list';
    unset($GLOBALS['id']);
    return (new GltPage())->queueTaskActions();
};
$all = $actions(['*']);
$t->check(
    'buttons: Deploy then Multi-Cast, disabled',
    1 === preg_match('/id="quicktask-1".*id="quicktask-8"/s', $all['quick'])
    && 2 === substr_count($all['quick'], 'disabled="disabled"')
);
$t->check('buttons: Queue Task starts disabled', false !== strpos($all['button'], 'disabled'));
$t->check(
    'picker: no Capture',
    false === strpos($all['modal'], 'data-type="2"')
    && false !== strpos($all['modal'], 'data-type="1"')
    && false !== strpos($all['modal'], 'data-type="8"')
);
$t->check('the task modal is printed', false !== strpos($all['modal'], 'id="task-modal"'));
$some = $actions(['group.task', 'tasktype.1']);
$t->check(
    'a type not held is not offered',
    false !== strpos($some['quick'], 'quicktask-1')
    && false === strpos($some['quick'], 'quicktask-8')
    && false === strpos($some['modal'], 'data-type="8"')
);
$none = $actions(['group.view', 'tasktype.1', 'tasktype.8']);
$t->check('without group.task there is no quick button', '' === $none['quick']);

$t->finish();
