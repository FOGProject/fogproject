<?php
/**
 * A site-bound account cannot cancel, approve or delete another site's
 * tasks, sessions, schedules, pending hosts or pending MACs.
 *
 * THE RISK. The bulk actions on the task pages, Image > Multicast and the
 * pending host and MAC pages take ids from the request and wrote them with no
 * site-scope check, and the REST cancel route did the same for four classes.
 * A user bound to one site could act on every other site's rows. And
 * ?node=image&sub=sessionCancel ran with no CSRF check.
 *
 * THE WORLD. Site 10 holds hosts 1, 2 and 4. Site 11 holds hosts 3 and 5.
 * User 2 reaches site 10 only. User 1 is the unbound caller. Each case
 * reseeds, then runs one real page handler or Route::cancel() in a child
 * process, because a refusal ends the process with exit. Rows of host 1 or 2
 * are in scope, rows of host 3 are not:
 *  - tasks 1 (host 1) and 2 (host 3); sessions 1 (task 3, host 1) and 2
 *    (task 4, host 3);
 *  - snapin tasks 1 and 2, in snapin jobs 1 (host 1) and 2 (host 3);
 *  - scheduled tasks 1 (host 1), 2 (host 3), 3 (group 1, hosts 1 and 2) and
 *    4 (group 2, hosts 1 and 3: mixed);
 *  - pending hosts 4 (site 10) and 5 (site 11); pending MACs 1 (host 1) and
 *    2 (host 3); agent enrollments 1 (host 1) and 2 (host 3).
 *
 * Each refused case holds two things: the response is the refusal, and no
 * row of the request changed, the in-scope ones included. Each bounded
 * in-scope case and each unbound case holds that the rows did change.
 *
 * A session with a site (msSiteID, #3535) is managed by the users of that
 * site, with or without hosts, and a host in no site does not refuse them. A
 * host of another site still does. Users 2 and 3 reach site 10, user 4 reaches
 * site 11. Host 6 is in no site. The join rule of a session's site is in
 * multicast-session-site-db.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_bulkcancel_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/bulk-cancel-site-scope-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP bulk cancel site scope DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

if (false === getenv('BCS_CHILD_DB')) {
    $pdo = efdBoot('bulkcancel');
} else {
    $pdo = null;
    FogTestHarness::boot('bulkcancel-child');
}

/**
 * The page stub: the terminal response is captured, as EfdPageStub does. The
 * handlers call self::checkAuthAndCSRF(), which a subclass cannot replace, so
 * the real gate runs. Under the CLI it enforces nothing (a GET), and a case
 * that sets REQUEST_METHOD=POST with no token meets the real CSRF refusal.
 */
trait BcsPageStub
{
    protected static function jsonSend($code, $body)
    {
        $sent = new EfdSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}
/** The real pages. */
class BcsTaskPage extends TaskManagement
{
    use BcsPageStub;
}
/** @see BcsTaskPage */
class BcsHostPage extends HostManagement
{
    use BcsPageStub;
}
/** @see BcsTaskPage */
class BcsImagePage extends ImageManagement
{
    use BcsPageStub;
}

define('BCS_MARKER', 'BCS-RESULT:');
define('BCS_STATE_QUEUED', 1);

/**
 * The state of one row, read straight from the table. null = no such row.
 *
 * @param \PDO   $pdo  the connection
 * @param string $kind the row kind
 * @param int    $id   the row id
 *
 * @return string|null
 */
function bcsProbe(\PDO $pdo, $kind, $id)
{
    $sql = [
        'task' => 'SELECT `taskStateID` FROM `tasks` WHERE `taskID` = ?',
        'session' => 'SELECT `msState` FROM `multicastSessions` WHERE `msID` = ?',
        'sessionsite' => 'SELECT `msSiteID` FROM `multicastSessions` WHERE `msID` = ?',
        'snapintask' => 'SELECT `stState` FROM `snapinTasks` WHERE `stID` = ?',
        'snapinjob' => 'SELECT `sjStateID` FROM `snapinJobs` WHERE `sjID` = ?',
        'scheduled' => 'SELECT `stActive` FROM `scheduledTasks` WHERE `stID` = ?',
        'host' => 'SELECT `hostPending` FROM `hosts` WHERE `hostID` = ?',
        'mac' => 'SELECT `hmPending` FROM `hostMAC` WHERE `hmID` = ?',
        'agent' => 'SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = ?',
    ][$kind];
    $st = $pdo->prepare($sql);
    $st->execute([(int)$id]);
    $v = $st->fetchColumn();
    return false === $v ? null : (string)$v;
}

/**
 * Put the whole world back, so each case starts the same.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function bcsSeed(\PDO $pdo)
{
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs',
        'snapinTasks', 'scheduledTasks', 'hostMAC', 'agentEnrollment', 'hosts',
        'groups', 'groupMembers', 'sites', 'siteUserMembers', 'siteHostMembers',
        'siteGroupMembers', 'users', 'images', 'taskLog', 'webhookEvents',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // The page constructors load the object efdRequest() names (id 1).
    $pdo->exec('INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) '
        . "VALUES (1, 'bcs-img', 'bcs', 1, 1, 1)");
    $q = BCS_STATE_QUEUED;
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'admin', 'x'), (2, 'scoped', 'x'), (3, 'scoped2', 'x'), (4, 'scoped-b', 'x')");
    $pdo->exec(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES '
        . "(1, 'bcs-h1', 0), (2, 'bcs-h2', 0), (3, 'bcs-h3', 0), (4, 'bcs-p4', 1), (5, 'bcs-p5', 1)"
    );
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'bcs-a'), (11, 'bcs-b')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2), (10, 3), (11, 4)');
    $pdo->exec(
        'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES '
        . '(10, 1), (10, 2), (10, 4), (11, 3), (11, 5)'
    );
    // Group 1 belongs to site 10, so group 2 is hidden from the bound user.
    $pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (10, 1)');
    // Group 3 has no member, group 99 does not exist.
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'bcs-g1'), (2, 'bcs-g2'), (3, 'bcs-g3')");
    $pdo->exec(
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1), (1, 2), (3, 2)'
    );
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES '
        . "(1, 1, $q, 1), (2, 3, $q, 1), (3, 1, $q, 8), (4, 3, $q, 8)"
    );
    $pdo->exec(
        'INSERT INTO `multicastSessions` (`msID`, `msState`, `msNFSGroupID`) VALUES '
        . "(1, $q, 1), (2, $q, 1), (3, $q, 1)"
    );
    $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 3), (2, 4)');
    $pdo->exec("INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (1, 1, $q), (2, 3, $q)");
    $pdo->exec(
        'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES '
        . "(1, 1, $q, 1), (2, 2, $q, 1)"
    );
    $pdo->exec(
        'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) '
        . "VALUES (1, 'bcs-s1', 'C', 1, '0', 1), (2, 'bcs-s2', 'C', 1, '0', 3), "
        . "(3, 'bcs-s3', 'C', 1, '1', 1), (4, 'bcs-s4', 'C', 1, '1', 2), "
        . "(5, 'bcs-s5', 'C', 1, '1', 3), (6, 'bcs-s6', 'C', 1, '1', 99)"
    );
    // The tasks on an empty and a deleted group are inactive, so isActive 1
    // reactivates them.
    $pdo->exec('UPDATE `scheduledTasks` SET `stActive` = 0 WHERE `stID` IN (5, 6)');
    $pdo->exec(
        'INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`) VALUES '
        . "(1, 1, 'aa:bb:cc:00:00:01', 1), (2, 3, 'aa:bb:cc:00:00:02', 1)"
    );
    $pdo->exec(
        'INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeState`) VALUES '
        . "(1, 1, 'bcs-fp-1', 'csr', 'pending'), (2, 3, 'bcs-fp-2', 'csr', 'pending')"
    );
    SiteScope::forgetCaches();
}

/**
 * Sign in a user in this process.
 *
 * @param int $uid 1 = unbound admin, 2 and 3 = bound to site 10, 4 = to site 11
 *
 * @return void
 */
function bcsSignIn($uid)
{
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    $bound = [
        'host.view', 'host.edit', 'host.delete', 'task.view', 'task.task', 'image.view', 'image.task',
        'snapin.view', 'scheduledtask.view', 'scheduledtask.delete', 'macaddressassociation.delete',
    ];
    FogTestHarness::setStatic('Authorization', '_permCache', [
        1 => ['*'], 2 => $bound, 3 => $bound, 4 => $bound,
    ]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User((int)$uid));
}

// Child: bind to the parent's database, run one handler, print the answer.
// A child with no marker ended the process with exit: the refusal.
if (false !== getenv('BCS_CHILD_DB')) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $conn = new \PDO(
        $dsn . ';dbname=' . getenv('BCS_CHILD_DB'),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
    efdBind($conn, (string)getenv('BCS_CHILD_DB'));
    $spec = json_decode((string)getenv('BCS_CASE'), true);
    bcsSignIn((int)$spec['user']);
    // A listener that denies one host, as a plugin that scopes hosts does.
    if (isset($spec['denyhost'])) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function ($arguments) use ($spec) {
                if ('host' === $arguments['node'] && (int)$spec['denyhost'] === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    // A listener that limits images, as a plugin that scopes them does.
    if (isset($spec['imagescope'])) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'API_SCOPE_WHERE',
            static function ($arguments) use ($spec) {
                if ('image' === $arguments['classname']) {
                    $arguments['where'] = sprintf($spec['imagescope'], $arguments['idExpr']);
                }
            }
        );
    }
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $result = ['status' => 0, 'error' => ''];
    if (0 === strpos($spec['kind'], 'rest')) {
        // The seam that turns the router's own exit into an exception.
        FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
        try {
            if ('restdelete' === $spec['kind']) {
                Route::delete($spec['class'], (int)$spec['id']);
            } elseif ('restput' === $spec['kind']) {
                // The PUT route's own scope check, with the body it would read.
                FogTestHarness::callStatic(
                    'RouteEntityWrite',
                    '_assertEditReferences',
                    [
                        FogTestHarness::callStatic('RouteRead', '_newEntity', [$spec['class'], (int)$spec['id']]),
                        $spec['class'],
                        FogTestHarness::callStatic('RouteRead', '_classVars', [$spec['class']]),
                        (object)$spec['body'],
                    ]
                );
            } elseif ('restapply' === $spec['kind']) {
                // The body as PUT applies it.
                $row = FogTestHarness::callStatic('RouteRead', '_newEntity', [$spec['class'], (int)$spec['id']]);
                $vars = FogTestHarness::callStatic('RouteRead', '_classVars', [$spec['class']]);
                FogTestHarness::callStatic('RouteEntityWrite', '_applyEditFields', [$row, $spec['class'], $vars, (object)$spec['body']]);
                $row->save();
            } elseif ('restschedput' === $spec['kind']) {
                // A scheduled task PUT: apply the body, then the group-task
                // edit rule, as Route::edit() does.
                $row = FogTestHarness::callStatic('RouteRead', '_newEntity', ['scheduledtask', (int)$spec['id']]);
                $vars = FogTestHarness::callStatic('RouteRead', '_classVars', ['scheduledtask']);
                $before = FogTestHarness::callStatic('RouteEntityWrite', '_scheduledKey', [$row, 'scheduledtask', $vars]);
                FogTestHarness::callStatic('RouteEntityWrite', '_applyEditFields', [$row, 'scheduledtask', $vars, (object)$spec['body']]);
                FogTestHarness::callStatic('RouteEntityWrite', '_assertScheduledEditInScope', [$row, 'scheduledtask', $vars, $before]);
            } elseif ('restdecide' === $spec['kind']) {
                Route::agentEnrollmentDecide((int)$spec['id'], $spec['action']);
            } else {
                Route::cancel($spec['class'], (int)$spec['id']);
            }
        } catch (\Exception $e) {
            $result = ['status' => (int)$e->getCode(), 'error' => $e->getMessage()];
        }
    } else {
        $classes = ['task' => BcsTaskPage::class, 'host' => BcsHostPage::class, 'image' => BcsImagePage::class];
        efdRequest($spec['node'], '', (array)$spec['post']);
        // A list-level sub: the page loads no object.
        $GLOBALS['sub'] = 'list';
        unset($GLOBALS['id']);
        $GLOBALS['filter_input_array_fixture'] = (array)$spec['fixture'];
        $page = new $classes[$spec['page']]();
        if (isset($spec['http'])) {
            $_SERVER['REQUEST_METHOD'] = $spec['http'];
        }
        try {
            $page->{$spec['method']}();
        } catch (EfdSent $sent) {
            $result = ['status' => (int)$sent->status, 'error' => (string)($sent->body['error'] ?? '')];
        }
    }
    echo BCS_MARKER . json_encode($result) . "\n";
    FogTestHarness::verdict(0);
}
$t = new FogChecks();

if (!$pdo instanceof \PDO) {
    fwrite(STDERR, "FAIL: the parent did not boot a database\n");
    exit(1);
}

/**
 * Run one case in a child process.
 *
 * @param string $database the scratch database
 * @param array  $spec     the case
 *
 * @return array result (array|null, the marker's answer), out (string)
 */
function bcsRun($database, array $spec)
{
    $env = array_merge(getenv(), ['BCS_CHILD_DB' => $database, 'BCS_CASE' => json_encode($spec)]);
    $errFile = (string)tempnam(sys_get_temp_dir(), 'bcs-err-');
    $command = [PHP_BINARY, __FILE__];
    // Route adds no site scope to getIds() under the CLI, so a case that
    // depends on it runs in php-cgi, as a web request does.
    if (!empty($spec['web'])) {
        $command = ['php-cgi', '-q'];
        $env += [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'GET',
        ];
    }
    $proc = proc_open(
        $command,
        // stderr goes to a file, not a pipe: reading stdout to the end first
        // deadlocks once the child's stderr fills a small pipe.
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    @unlink($errFile);
    $result = null;
    foreach (preg_split('/\R/', $out) as $line) {
        if (0 === strpos($line, BCS_MARKER)) {
            $result = json_decode(substr($line, strlen(BCS_MARKER)), true);
        }
    }
    return ['result' => $result, 'out' => $out];
}

/**
 * A page case.
 *
 * @param int    $user    1 or 2
 * @param string $page    task, host or image
 * @param string $method  the handler
 * @param array  $post    the POST fields
 * @param array  $fixture the array fields filter_input_array() answers
 *
 * @return array
 */
function bcsPage($user, $page, $method, array $post, array $fixture)
{
    return [
        'user' => $user, 'kind' => 'page', 'page' => $page, 'node' => $page,
        'method' => $method, 'post' => $post, 'fixture' => $fixture,
    ];
}

$cancel = ['cancelconfirm' => 1];
$all = static function ($kind, array $ids) {
    return array_map(static function ($id) use ($kind) {
        return [$kind, $id];
    }, $ids);
};

// name => [spec, refused, rows that must change (when not refused), rows that must not]
$cases = [];
// Each page entry point, bounded, with an out-of-scope id among in-scope ones.
$entries = [
    'activePost' => ['task', 'activePost', $cancel, 'tasks', 'task', [1], [2]],
    'activemulticastPost' => ['task', 'activemulticastPost', $cancel, 'tasks', 'session', [1], [2]],
    'activesnapinsPost' => ['task', 'activesnapinsPost', $cancel, 'tasks', 'snapintask', [1], [2]],
    'activescheduledPost (host task)' => ['task', 'activescheduledPost', $cancel, 'tasks', 'scheduled', [1], [2]],
    'sessionCancel' => ['image', 'sessionCancel', $cancel, 'tasks', 'session', [1], [2]],
];
foreach ($entries as $name => $e) {
    list($page, $method, $post, $field, $kind, $in, $out) = $e;
    $ids = array_merge($in, $out);
    $cases["$name: bounded, one id out of scope, refused whole"] = [
        bcsPage(2, $page, $method, $post, [$field => $ids]), true, [], $all($kind, $ids),
    ];
    $cases["$name: bounded, in-scope id works"] = [
        bcsPage(2, $page, $method, $post, [$field => $in]), false, $all($kind, $in), $all($kind, $out),
    ];
    $cases["$name: unbound caller cancels both"] = [
        bcsPage(1, $page, $method, $post, [$field => $ids]), false, $all($kind, $ids), [],
    ];
}
// A group scheduled task: in scope only when every member is.
$cases['activescheduledPost (group task, mixed members): bounded, refused'] = [
    bcsPage(2, 'task', 'activescheduledPost', $cancel, ['tasks' => [3, 4]]), true, [], $all('scheduled', [3, 4]),
];
$cases['activescheduledPost (group task, all members in scope): bounded, works'] = [
    bcsPage(2, 'task', 'activescheduledPost', $cancel, ['tasks' => [3]]), false, $all('scheduled', [3]), $all('scheduled', [4]),
];
$cases['activescheduledPost (group task, mixed members): unbound caller works'] = [
    bcsPage(1, 'task', 'activescheduledPost', $cancel, ['tasks' => [3, 4]]), false, $all('scheduled', [3, 4]), [],
];
// Pending hosts.
$cases['pendingAjax approve: bounded, one host out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingAjax', ['approvepending' => 1], ['pending' => [4, 5]]), true, [], $all('host', [4, 5]),
];
$cases['pendingAjax approve: bounded, in-scope host works'] = [
    bcsPage(2, 'host', 'pendingAjax', ['approvepending' => 1], ['pending' => [4]]), false, $all('host', [4]), $all('host', [5]),
];
$cases['pendingAjax approve: unbound caller approves both'] = [
    bcsPage(1, 'host', 'pendingAjax', ['approvepending' => 1], ['pending' => [4, 5]]), false, $all('host', [4, 5]), [],
];
$cases['pendingAjax delete: bounded, one host out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingAjax', ['confirmdel' => 1], ['remitems' => [4, 5]]), true, [], $all('host', [4, 5]),
];
$cases['pendingAjax delete: unbound caller deletes both'] = [
    bcsPage(1, 'host', 'pendingAjax', ['confirmdel' => 1], ['remitems' => [4, 5]]), false, $all('host', [4, 5]), [],
];
// Pending MACs.
$cases['pendingMacsAjax approve: bounded, one MAC out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingMacsAjax', ['approvepending' => 1], ['pending' => [1, 2]]), true, [], $all('mac', [1, 2]),
];
$cases['pendingMacsAjax approve: bounded, in-scope MAC works'] = [
    bcsPage(2, 'host', 'pendingMacsAjax', ['approvepending' => 1], ['pending' => [1]]), false, $all('mac', [1]), $all('mac', [2]),
];
$cases['pendingMacsAjax approve: unbound caller approves both'] = [
    bcsPage(1, 'host', 'pendingMacsAjax', ['approvepending' => 1], ['pending' => [1, 2]]), false, $all('mac', [1, 2]), [],
];
$cases['pendingMacsAjax delete: bounded, one MAC out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingMacsAjax', ['confirmdel' => 1], ['remitems' => [1, 2]]), true, [], $all('mac', [1, 2]),
];
$cases['pendingMacsAjax delete: unbound caller deletes both'] = [
    bcsPage(1, 'host', 'pendingMacsAjax', ['confirmdel' => 1], ['remitems' => [1, 2]]), false, $all('mac', [1, 2]), [],
];
// Pending agent enrollments (same class of bug, found while grepping).
$cases['pendingAgentsAjax deny: bounded, one enrollment out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingAgentsAjax', [], ['pending' => [1, 2]]), true, [], $all('agent', [1, 2]),
];
$cases['pendingAgentsAjax deny: unbound caller denies both'] = [
    bcsPage(1, 'host', 'pendingAgentsAjax', [], ['pending' => [1, 2]]), false, $all('agent', [1, 2]), [],
];
// The REST cancel route: 404 for an out-of-scope row, nothing written.
$rest = [
    'task' => ['task', 1, 2],
    'scheduledtask' => ['scheduled', 1, 2],
    'snapintask' => ['snapintask', 1, 2],
    'snapinjob' => ['snapinjob', 1, 2],
    'multicastsession' => ['session', 1, 2],
];
foreach ($rest as $class => list($kind, $in, $out)) {
    $cases["REST cancel $class: bounded, out-of-scope row is 404"] = [
        ['user' => 2, 'kind' => 'rest', 'class' => $class, 'id' => $out], 404, [], [[$kind, $out]],
    ];
    $cases["REST cancel $class: bounded, in-scope row works"] = [
        ['user' => 2, 'kind' => 'rest', 'class' => $class, 'id' => $in], false, [[$kind, $in]], [[$kind, $out]],
    ];
    $cases["REST cancel $class: unbound caller cancels the other site's row"] = [
        ['user' => 1, 'kind' => 'rest', 'class' => $class, 'id' => $out], false, [[$kind, $out]], [],
    ];
}
$cases['REST cancel scheduledtask: bounded, group task with a member out of scope is 404'] = [
    ['user' => 2, 'kind' => 'rest', 'class' => 'scheduledtask', 'id' => 4], 404, [], [['scheduled', 4]],
];
$cases['REST cancel scheduledtask: bounded, group task with every member in scope works'] = [
    ['user' => 2, 'kind' => 'rest', 'class' => 'scheduledtask', 'id' => 3], false, [['scheduled', 3]], [],
];
// The REST delete and PUT of a group scheduled task: every member must be in
// scope. The delete and the PUT used to leave a group task alone.
$restRow = static function ($user, $kind, $class, $id, array $extra = []) {
    return array_merge(['user' => $user, 'kind' => $kind, 'class' => $class, 'id' => $id], $extra);
};
$cases['REST delete scheduledtask: bounded, group task with a member out of scope is 404'] = [
    $restRow(2, 'restdelete', 'scheduledtask', 4), 404, [], $all('scheduled', [4]),
];
$cases['REST delete scheduledtask: bounded, group task with every member in scope works'] = [
    $restRow(2, 'restdelete', 'scheduledtask', 3), false, $all('scheduled', [3]), $all('scheduled', [4]),
];
$cases['REST delete scheduledtask: unbound caller deletes the mixed group task'] = [
    $restRow(1, 'restdelete', 'scheduledtask', 4), false, $all('scheduled', [4]), [],
];
// A PUT on a group task whose group has a member out of scope changes only the
// name and the description; anything else is 403 with the group refusal
// message, as POST scheduledtask answers. A field
// re-sent with its stored value is not a change. The full REST path is pinned
// in tests/group-schedule-grant-refusal.test.php.
$sched = static function ($user, $id, array $body) use ($restRow) {
    return $restRow($user, 'restschedput', 'scheduledtask', $id, ['body' => $body]);
};
$cases['REST PUT scheduledtask: mixed group, name alone is allowed'] = [
    $sched(2, 4, ['name' => 'renamed']), false, [], [],
];
$cases['REST PUT scheduledtask: mixed group, description alone is allowed'] = [
    $sched(2, 4, ['description' => 'a new description']), false, [], [],
];
$cases['REST PUT scheduledtask: mixed group, name plus an unchanged isActive is allowed'] = [
    $sched(2, 4, ['name' => 'renamed', 'isActive' => 1]), false, [], [],
];
// The caller can see the task and the group: 403 with the #2384 message.
$cases['REST PUT scheduledtask: mixed group, name plus isActive 0 is 403'] = [
    $sched(2, 4, ['name' => 'renamed', 'isActive' => 0]), 403, [], [],
];
$cases['REST PUT scheduledtask: mixed group, isActive 0 alone is 403'] = [
    $sched(2, 4, ['isActive' => 0]), 403, [], [],
];
$cases['REST PUT scheduledtask: mixed group, a schedule field is 403'] = [
    $sched(2, 4, ['minute' => '5']), 403, [], [],
];
// Group 2 is hidden and mixed; group 1 is in scope. The stored group decides.
$cases['REST PUT scheduledtask: mixed group, pointing it at an in-scope group is 403'] = [
    $sched(2, 4, ['hostID' => 1]), 403, [], [],
];
// A group with no member (task 5) or no row (task 6) cannot be shown to be in
// scope: refused for a bounded caller, allowed for an unbound one.
foreach ([5 => 'an empty group', 6 => 'a deleted group'] as $taskID => $what) {
    foreach (['isActive' => 1, 'minute' => '5'] as $field => $value) {
        $cases["REST PUT scheduledtask: bounded, $field on $what is 403"] = [
            $sched(2, $taskID, [$field => $value]), 403, [], [],
        ];
        $cases["REST PUT scheduledtask: unbound, $field on $what is allowed"] = [
            $sched(1, $taskID, [$field => $value]), false, [], [],
        ];
    }
}
$cases['REST PUT scheduledtask: group fully in scope, isActive 0 is allowed'] = [
    $sched(2, 3, ['isActive' => 0]), false, [], [],
];
$cases['REST PUT scheduledtask: unbound caller, isActive 0 on a mixed group is allowed'] = [
    $sched(1, 4, ['isActive' => 0]), false, [], [],
];
$cases['REST PUT scheduledtask: bounded, host task of another site is 404'] = [
    $restRow(2, 'restput', 'scheduledtask', 2, ['body' => ['name' => 'renamed']]), 404, [], [],
];
$cases['REST PUT scheduledtask: bounded, group task with every member in scope works'] = [
    $restRow(2, 'restput', 'scheduledtask', 3, ['body' => ['name' => 'renamed']]), false, [], [],
];
$cases['REST PUT scheduledtask: unbound caller edits the mixed group task'] = [
    $restRow(1, 'restput', 'scheduledtask', 4, ['body' => ['name' => 'renamed']]), false, [], [],
];
// The REST delete and PUT of a multicast session: judged by every task host.
$cases['REST delete multicastsession: bounded, session with an out-of-scope task host is 404'] = [
    $restRow(2, 'restdelete', 'multicastsession', 2), 404, [], $all('session', [2]),
];
$cases['REST delete multicastsession: bounded, in-scope session works'] = [
    $restRow(2, 'restdelete', 'multicastsession', 1), false, $all('session', [1]), $all('session', [2]),
];
$cases['REST delete multicastsession: unbound caller deletes the other site\'s session'] = [
    $restRow(1, 'restdelete', 'multicastsession', 2), false, $all('session', [2]), [],
];
$cases['REST PUT multicastsession stateID: bounded, session with an out-of-scope task host is 404'] = [
    $restRow(2, 'restput', 'multicastsession', 2, ['body' => ['stateID' => 5]]), 404, [], [],
];
$cases['REST PUT multicastsession stateID: bounded, in-scope session works'] = [
    $restRow(2, 'restput', 'multicastsession', 1, ['body' => ['stateID' => 5]]), false, [], [],
];
$cases['REST PUT multicastsession stateID: unbound caller works'] = [
    $restRow(1, 'restput', 'multicastsession', 2, ['body' => ['stateID' => 5]]), false, [], [],
];
// Fail closed: a row that cannot be traced to a host is refused for a bounded
// caller and unchanged for an unbound one.
$cases['empty session 3: bounded page cancel is refused'] = [
    bcsPage(2, 'task', 'activemulticastPost', $cancel, ['tasks' => [3]]), true, [], $all('session', [3]),
];
$cases['empty session 3: bounded REST cancel is 404'] = [
    $restRow(2, 'rest', 'multicastsession', 3), 404, [], $all('session', [3]),
];
$cases['empty session 3: bounded REST delete is 404'] = [
    $restRow(2, 'restdelete', 'multicastsession', 3), 404, [], $all('session', [3]),
];
$cases['empty session 3: unbound page cancel works'] = [
    bcsPage(1, 'task', 'activemulticastPost', $cancel, ['tasks' => [3]]), false, $all('session', [3]), [],
];
$cases['group task 5 (empty group): bounded page cancel is refused'] = [
    bcsPage(2, 'task', 'activescheduledPost', $cancel, ['tasks' => [5]]), true, [], $all('scheduled', [5]),
];
$cases['group task 5 (empty group): bounded REST cancel is 404'] = [
    $restRow(2, 'rest', 'scheduledtask', 5), 404, [], $all('scheduled', [5]),
];
$cases['group task 6 (deleted group): bounded page cancel is refused'] = [
    bcsPage(2, 'task', 'activescheduledPost', $cancel, ['tasks' => [6]]), true, [], $all('scheduled', [6]),
];
$cases['group task 6 (deleted group): bounded REST delete is 404'] = [
    $restRow(2, 'restdelete', 'scheduledtask', 6), 404, [], $all('scheduled', [6]),
];
$cases['group tasks 5 and 6: unbound page cancel works'] = [
    bcsPage(1, 'task', 'activescheduledPost', $cancel, ['tasks' => [5, 6]]), false, $all('scheduled', [5, 6]), [],
];
// The agent enrollment decision, on the page and on the REST route. Approve
// needs a CA to sign, so an approve in scope is only shown to get past the
// scope check ('past'); a refused approve leaves the row pending.
$cases['pendingAgentsAjax approve: bounded, one enrollment out of scope, refused whole'] = [
    bcsPage(2, 'host', 'pendingAgentsAjax', ['approvepending' => 1], ['pending' => [1, 2]]), true, [], $all('agent', [1, 2]),
];
$cases['pendingAgentsAjax approve: bounded, in-scope enrollment gets past the scope check'] = [
    bcsPage(2, 'host', 'pendingAgentsAjax', ['approvepending' => 1], ['pending' => [1], 'hosts' => [1 => 1]]), 'past', [], $all('agent', [2]),
];
$cases['pendingAgentsAjax deny: bounded, in-scope enrollment is denied'] = [
    bcsPage(2, 'host', 'pendingAgentsAjax', [], ['pending' => [1]]), false, $all('agent', [1]), $all('agent', [2]),
];
$cases['REST agent enrollment approve: bounded, out-of-scope enrollment is 404'] = [
    $restRow(2, 'restdecide', '', 2, ['action' => 'approve']), 404, [], $all('agent', [2]),
];
$cases['REST agent enrollment approve: bounded, in-scope enrollment gets past the scope check'] = [
    $restRow(2, 'restdecide', '', 1, ['action' => 'approve']), 'past', [], $all('agent', [2]),
];
$cases['REST agent enrollment deny: bounded, out-of-scope enrollment is 404'] = [
    $restRow(2, 'restdecide', '', 2, ['action' => 'deny']), 404, [], $all('agent', [2]),
];
$cases['REST agent enrollment deny: bounded, in-scope enrollment is denied'] = [
    $restRow(2, 'restdecide', '', 1, ['action' => 'deny']), false, $all('agent', [1]), $all('agent', [2]),
];
$cases['REST agent enrollment deny: unbound caller denies the other site\'s enrollment'] = [
    $restRow(1, 'restdecide', '', 2, ['action' => 'deny']), false, $all('agent', [2]), [],
];

// A session of a site (#3535). The statements run after the seed.
$atSite = static function ($site, $session, array $spec, array $more = []) {
    $spec['sql'] = array_merge(
        ["UPDATE `multicastSessions` SET `msSiteID` = $site WHERE `msID` = $session"],
        $more
    );
    return $spec;
};
$emptyCancels = static function ($user) use ($cancel, $restRow) {
    return [
        'page cancel' => bcsPage($user, 'task', 'activemulticastPost', $cancel, ['tasks' => [3]]),
        'sessionCancel' => bcsPage($user, 'image', 'sessionCancel', $cancel, ['tasks' => [3]]),
        'REST cancel' => $restRow($user, 'rest', 'multicastsession', 3),
        'REST delete' => $restRow($user, 'restdelete', 'multicastsession', 3),
    ];
};
foreach ([2 => true, 3 => true, 4 => false] as $user => $mine) {
    foreach ($emptyCancels($user) as $what => $spec) {
        $rest = 0 === strpos($spec['kind'], 'rest');
        $cases["empty session 3 of site 10: user $user $what " . ($mine ? 'works' : 'is refused')] = $mine
            ? [$atSite(10, 3, $spec), false, $all('session', [3]), $all('session', [1, 2])]
            : [$atSite(10, 3, $spec), $rest ? 404 : true, [], $all('session', [3])];
    }
}
// No site: as before, an empty session is refused to a bound user. Guard.
foreach ($emptyCancels(2) as $what => $spec) {
    $cases["empty session 3 of no site: bounded $what is refused"] = [
        $spec, 0 === strpos($spec['kind'], 'rest') ? 404 : true, [], $all('session', [3]),
    ];
}
$cases['empty session 3 of site 10: bounded REST PUT passes the scope check'] = [
    $atSite(10, 3, $restRow(2, 'restput', 'multicastsession', 3, ['body' => ['stateID' => 5]])), false, [], [],
];
// A PUT never changes the site.
$cases['PUT siteID is refused, to the unbound caller too'] = [
    $atSite(10, 3, $restRow(1, 'restapply', 'multicastsession', 3, ['body' => ['siteID' => 11]])),
    400, [], $all('sessionsite', [3]),
];
$cases['PUT that sends the stored siteID back is no change. Guard.'] = [
    $atSite(10, 3, $restRow(2, 'restapply', 'multicastsession', 3, ['body' => ['siteID' => 10]])),
    false, [], $all('sessionsite', [3]),
];
// Session 1 of site 10 holds host 1 and host 6, which is in no site.
$siteless = [
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (6, 'bcs-h6', 0)",
    'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (5, 6, 1, 8)',
    'INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 5)',
];
$moved = array_merge($siteless, ['INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (11, 6)']);
$one = [
    'page cancel' => bcsPage(2, 'task', 'activemulticastPost', $cancel, ['tasks' => [1]]),
    'sessionCancel' => bcsPage(2, 'image', 'sessionCancel', $cancel, ['tasks' => [1]]),
    'REST cancel' => $restRow(2, 'rest', 'multicastsession', 1),
];
foreach ($one as $what => $spec) {
    $refusal = 0 === strpos($spec['kind'], 'rest') ? 404 : true;
    $cases["host of the session moved to site 11: $what is refused"] = [
        $atSite(10, 1, $spec, $moved), $refusal, [], array_merge($all('session', [1]), $all('task', [3, 5])),
    ];
    $cases["no site, a host in no site: $what is refused as before. Guard."] = [
        $atSite('NULL', 1, $spec, $siteless), $refusal, [], array_merge($all('session', [1]), $all('task', [3, 5])),
    ];
    // A plugin may refuse the host with no site, so it is not left out.
    $cases["a plugin limits hosts, a host in no site: $what is refused"] = [
        $atSite(10, 1, $spec, $siteless) + ['denyhost' => 99], $refusal, [],
        array_merge($all('session', [1]), $all('task', [3, 5])),
    ];
    // In php-cgi, as a web request: the router then applies the site scope
    // to the task rows too.
    if ('' !== trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
        $cases["a host of the site and a host in no site: $what cancels both"] = [
            $atSite(10, 1, $spec, $siteless) + ['web' => true], false,
            array_merge($all('session', [1]), $all('task', [3, 5])), $all('session', [2]),
        ];
    }
}

$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
// An action that is not there: the answer must not tell a hidden enrollment
// from a missing one.
bcsSeed($pdo);
$enrollments = $pdo->query('SELECT * FROM `agentEnrollment` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC);
foreach (['hidden' => 2, 'missing' => 99, 'visible' => 1] as $which => $id) {
    $run = bcsRun($database, $restRow(2, 'restdecide', '', $id, ['action' => 'nosuchaction']));
    $t->check(
        "REST agent enrollment, made-up action, $which: 404 unknown action [" . substr($run['out'], 0, 200) . ']',
        404 === ($run['result']['status'] ?? 0) && false !== strpos((string)$run['result']['error'], 'unknown action')
    );
}
$t->check(
    'REST agent enrollment: a made-up action changes no row',
    $enrollments === $pdo->query('SELECT * FROM `agentEnrollment` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC)
);
foreach ($cases as $name => list($spec, $refused, $changes, $keeps)) {
    bcsSeed($pdo);
    foreach ($spec['sql'] ?? [] as $sql) {
        $pdo->exec($sql);
    }
    $snap = static function (array $rows) use ($pdo) {
        $out = [];
        foreach ($rows as list($kind, $id)) {
            $out["$kind:$id"] = bcsProbe($pdo, $kind, $id);
        }
        return $out;
    };
    $before = $snap(array_merge($changes, $keeps));
    $run = bcsRun($database, $spec);
    $after = $snap(array_merge($changes, $keeps));
    $result = $run['result'];
    $why = ' [' . trim(preg_replace('/\s+/', ' ', substr($run['out'], 0, 200))) . ']';
    if ('past' === $refused) {
        // Past the scope check: the handler ran on to its own work (approve
        // then fails at signing, which needs a CA this rig does not have).
        $t->check(
            "$name: not refused by the scope check" . $why,
            null !== $result && 404 !== $result['status']
                && false === strpos($run['out'], 'You do not have permission')
        );
    } elseif (false !== $refused && 0 === strpos($spec['kind'], 'rest')) {
        $t->check("$name: answers $refused" . $why, null !== $result && $refused === $result['status']);
    } elseif (true === $refused) {
        // The page refusal ends the process: no marker, and the 403 body. The
        // pending pages answer 404 (Route::assertRowsVisible(), #3414).
        $says = 'host' === $spec['page'] ? '"status":404' : 'You do not have permission';
        $t->check(
            "$name: refused with $says" . $why,
            null === $result && false !== strpos($run['out'], $says)
        );
    } else {
        $t->check("$name: not refused" . $why, null !== $result && $result['status'] < 400);
    }
    foreach ($keeps as list($kind, $id)) {
        $t->check("$name: $kind $id is unchanged", $before["$kind:$id"] === $after["$kind:$id"]);
    }
    foreach ($changes as list($kind, $id)) {
        $t->check("$name: $kind $id changed", $before["$kind:$id"] !== $after["$kind:$id"]);
    }
}

// sessionCancel carries its own auth and CSRF gate: it is a public method, so
// sub=sessionCancel dispatches to it directly, and the page manager checks CSRF
// only for *Post, *Ajax and delete.
bcsSeed($pdo);
$spec = bcsPage(1, 'image', 'sessionCancel', $cancel, ['tasks' => [1]]);
$spec['http'] = 'POST';
$before = bcsProbe($pdo, 'session', 1);
$run = bcsRun($database, $spec);
$t->check(
    'sessionCancel: a POST with no CSRF token is refused [' . trim(substr($run['out'], 0, 160)) . ']',
    null === $run['result'] && false !== strpos($run['out'], 'Forbidden (invalid CSRF token)')
);
$t->check('sessionCancel: a POST with no CSRF token cancels nothing', $before === bcsProbe($pdo, 'session', 1));

// The same actions on a session of a site (#3535). Session 1 holds host 1 and
// host 6, in no site; session 3 has no host. Both are of site 10.
$siteActions = [
    'requestpinPost' => [], 'startnowPost' => [],
    'sessionshutdownPost' => ['shutdown' => 1], 'retryhostsPost' => ['hostids' => [1]],
];
foreach ($siteActions as $method => $post) {
    foreach (
        [
            'an empty session of the site' => [3, 3, [], false],
            'an empty session of another site' => [4, 3, [], true],
            'a session of the site with a host in no site' => [2, 1, $siteless, false],
            'a session of the site whose host moved away' => [2, 1, $moved, true],
        ] as $what => list($user, $id, $sql, $refused)
    ) {
        bcsSeed($pdo);
        $pdo->exec('UPDATE `multicastSessions` SET `msSiteID` = 10 WHERE `msID` IN (1, 3)');
        foreach ($sql as $statement) {
            $pdo->exec($statement);
        }
        $run = bcsRun($database, bcsPage($user, 'task', $method, ['sessionid' => $id] + $post, []));
        $status = $run['result']['status'] ?? null;
        $t->check(
            "$method: $what " . ($refused ? 'is not found' : 'passes the site check') . " ($status) ["
                . trim(substr($run['out'], 0, 200)) . ']',
            $refused ? 404 === $status : !in_array($status, [null, 404], true)
        );
    }
}

// The actions on one multicast session. Session 1 also gets the task of host 3
// here, so it is mixed; session 2 is of host 3 only; session 3 has no host.
$actions = [
    'requestpinPost' => [], 'startnowPost' => [],
    'sessionshutdownPost' => ['shutdown' => 1], 'retryhostsPost' => ['hostids' => [1]],
];
foreach ($actions as $method => $post) {
    foreach (
        [
            'a mixed session' => [2, 1, true, true], 'a session of another site' => [2, 2, false, true],
            'a session of the site' => [2, 1, false, false], 'a session with no host' => [2, 3, false, false],
            'a mixed session, unbound caller' => [1, 1, true, false],
        ] as $what => list($user, $id, $mixed, $refused)
    ) {
        bcsSeed($pdo);
        if ($mixed) {
            $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 4)');
        }
        $run = bcsRun($database, bcsPage($user, 'task', $method, ['sessionid' => $id] + $post, []));
        $status = $run['result']['status'] ?? null;
        // An allowed one can still meet a later rule, such as a session that
        // is not open. That is not a 404.
        $t->check(
            "$method: $what " . ($refused ? 'is not found' : 'passes the site check') . " ($status) ["
                . trim(substr($run['out'], 0, 200)) . ']',
            $refused ? 404 === $status : !in_array($status, [null, 404], true)
        );
        if ($refused) {
            $t->check(
                "$method: $what is unchanged",
                ['1', '1', '0'] === [
                    bcsProbe($pdo, 'task', 3), bcsProbe($pdo, 'task', 4),
                    (string)$pdo->query('SELECT COUNT(*) FROM `bootPins`')->fetchColumn(),
                ]
            );
        }
    }
}

// A session with a host of the site and a hostless task (#3406). A site scope
// never matches the hostless one, and the cancel must still reach it.
$mixed = [
    'REST cancel' => $restRow(2, 'rest', 'multicastsession', 1),
    'activemulticastPost' => bcsPage(2, 'task', 'activemulticastPost', $cancel, ['tasks' => [1]]),
    'sessionCancel' => bcsPage(2, 'image', 'sessionCancel', $cancel, ['tasks' => [1]]),
];
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the hostless session cancel cases did not run');
    echo "note: no php-cgi binary, the hostless session cancel cases did not run\n";
    $mixed = [];
}
foreach ($mixed as $name => $spec) {
    $spec['web'] = true;
    bcsSeed($pdo);
    $pdo->exec('INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (5, NULL, 1, 8)');
    $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 5)');
    $run = bcsRun($database, $spec);
    foreach ([3 => 'the host task', 5 => 'the hostless task'] as $id => $what) {
        $got = [
            bcsProbe($pdo, 'task', $id),
            (int)$pdo->query("SELECT COUNT(*) FROM `webhookEvents` WHERE `wevTaskID` = $id AND `wevWireName` = 'task.canceled'")->fetchColumn(),
            (int)$pdo->query("SELECT COUNT(*) FROM `taskLog` WHERE `taskID` = $id")->fetchColumn(),
        ];
        $t->check(
            "$name, site-bound, host and hostless session: $what is Canceled with one event and one log row "
                . json_encode($got) . ' [' . trim(substr($run['out'], 0, 160)) . ']',
            ['5', 1, 1] === $got
        );
    }
}

// The session list of Image > Multicast (#3527). It was always empty. It holds
// the active sessions of every image. A bound user sees only a session that
// sessionCancel() lets them cancel: it has a host of the site, and none of
// another. Session 2 is of another site. Sessions 3 and 6 have no task.
// Session 4 has ended. Session 5 has a hostless task only. Session 7 has a
// host of the site, and a canceled task of another site that only the lasting
// link names. Session 8 has a host of the site and a hostless task.
// Sites of sessions (#3535): sessions 3, 9 and 10 are of site 10, session 6 is
// of site 11. Session 9 has only host 6, in no site. Session 10 has only host
// 3, of site 11.
foreach ([
    'the unbound caller' => [1, [1, 2, 3, 5, 6, 7, 8, 9, 10], []],
    'the bound user' => [2, [1, 3, 8, 9], []],
    'the second user of the site' => [3, [1, 3, 8, 9], []],
    'the user of the other site' => [4, [2, 6, 10], []],
    'the bound user, with a plugin that limits images by an OR' => [2, [8], ['imagescope' => '%1$s = 2 OR %1$s = 99']],
    'the bound user, with a plugin that limits hosts' => [2, [1, 3, 8], ['denyhost' => 99]],
] as $who => list($user, $want, $extra)) {
    bcsSeed($pdo);
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (2, 'bcs-two', 'bcs2', 1, 1, 1)");
    $pdo->exec('UPDATE `multicastSessions` SET `msImage` = 1');
    $pdo->exec(
        'INSERT INTO `multicastSessions` (`msID`, `msState`, `msNFSGroupID`, `msImage`) VALUES '
        . '(4, 4, 1, 2), (5, 3, 1, 1), (6, 1, 1, 2), (7, 1, 1, 1), (8, 1, 1, 2)'
    );
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskMulticastSessionID`) VALUES '
        . '(5, NULL, 1, 8, 5), (6, 1, 1, 8, 7), (7, 3, 5, 8, 7), (8, 2, 1, 8, 8), (9, NULL, 1, 8, 8)'
    );
    $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (5, 5), (7, 6), (8, 8), (8, 9)');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (6, 'bcs-h6', 0)");
    $pdo->exec('INSERT INTO `multicastSessions` (`msID`, `msState`, `msNFSGroupID`, `msImage`) VALUES (9, 1, 1, 1), (10, 1, 1, 1)');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskMulticastSessionID`) VALUES '
        . '(10, 6, 1, 8, 9), (11, 3, 1, 8, 10)'
    );
    $pdo->exec('UPDATE `multicastSessions` SET `msSiteID` = 10 WHERE `msID` IN (3, 9, 10)');
    $pdo->exec('UPDATE `multicastSessions` SET `msSiteID` = 11 WHERE `msID` = 6');
    $run = bcsRun($database, $extra + bcsPage($user, 'image', 'getSessionsList', [], []));
    // The list ends the process, so the harness adds its own text after it.
    preg_match('/\{"draw":.*\}/s', $run['out'], $found);
    $list = json_decode($found[0] ?? '', true);
    $ids = array_map('intval', array_column((array)($list['data'] ?? []), 'id'));
    sort($ids);
    $t->check(
        "getSessionsList: $who sees the active sessions " . implode(',', $want) . ', got '
            . implode(',', $ids) . ' [' . trim(substr($run['out'], 0, 300)) . ']',
        $want === $ids
            && count($want) === (int)($list['recordsTotal'] ?? -1)
            && count($want) === (int)($list['recordsFiltered'] ?? -1)
            && in_array('bcs-two', array_column((array)$list['data'], 'imagename'), true)
    );
    // #3548: the list names the site, and never a site that is not the user's.
    $sites = array_column((array)($list['data'] ?? []), 'sitename', 'id');
    $name10 = (string)$pdo->query('SELECT `siteName` FROM `sites` WHERE `siteID` = 10')->fetchColumn();
    $name11 = (string)$pdo->query('SELECT `siteName` FROM `sites` WHERE `siteID` = 11')->fetchColumn();
    $expect = [];
    foreach ($want as $id) {
        $site = [3 => 10, 9 => 10, 10 => 10, 6 => 11][$id] ?? 0;
        $expect[$id] = $site ? ($site === 10 ? $name10 : $name11) : 'All sites';
        if (4 === $user && 10 === $site) {
            $expect[$id] = '';
        }
    }
    ksort($sites);
    $t->check("getSessionsList: $who reads the site names " . json_encode($sites), '' !== $name10 && $expect == $sites);
}

// A plugin can deny a host with no site in use.
foreach ([1 => true, 2 => false] as $deny => $refused) {
    bcsSeed($pdo);
    $pdo->exec('DELETE FROM `sites`');
    $run = bcsRun(
        $database,
        ['denyhost' => $deny] + bcsPage(2, 'task', 'requestpinPost', ['sessionid' => 1], [])
    );
    $got = $run['result']['status'] ?? null;
    $t->check("a plugin denies host $deny, the session holds host 1: " . json_encode($run['result']), null !== $got && $refused === (404 === $got));
}

$t->finish();
