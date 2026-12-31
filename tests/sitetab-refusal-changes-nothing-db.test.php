<?php
/**
 * A refused Site post changes nothing (#2791).
 *
 * FOGPagePost::siteTabPost() serves the Site tab of host, user, group and
 * usergroup. It used to delete every membership of the object and only then
 * check that the posted site exists, so a post naming a deleted site removed
 * the memberships and then threw. For a USER that also dropped their scope.
 * The create forms had the same shape: siteAddPost() ran after the insert,
 * so a create post naming a deleted site answered 400 and left the object.
 *
 * This drives the real page posts against a real database, at the router's
 * normal depth (the exit a failed router call ends the response with is real):
 *
 * - a post naming a deleted site is refused and the membership is still
 *   exactly [A]; for a user, SiteScope::userSiteIDs() answers the same ids
 *   before and after;
 * - a valid change A to B ends with [B]; clearing to none ends with [];
 * - a failed delete or a failed insert (a trigger on the member table
 *   refuses the statement) rolls the whole replace back, the post is answered
 *   by an exception and not by the router's exit, the toast text is the
 *   error text and not the router's encoded body, the status is 500, and the
 *   request's audit row reads failed. Those cases run in a child process, as
 *   tests/agent-gate-path.test.php runs its requests, because the unfixed
 *   code ends the process with exit;
 * - the answer of a failed insert, on the Site tab and on a create form, is
 *   sent by the real jsonSend() and carries code server.internal and the
 *   `instance` of the request id that its log line has (#4543);
 * - a group that the host list cannot write answers 500, not 400 (#4543);
 * - a create post naming a deleted site (user, group, usergroup) creates
 *   nothing and leaves no membership row, and a retry with a real site works.
 *   The host create form has no Site field, so it has no such path.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_sitetab_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/sitetab-refusal-changes-nothing-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Auth\SiteScope;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\UserGroupManagement;
use FOG\Pages\UserManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP site tab refusal DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
// siteTabPost() reads its request in FOG\Base, the page classes in FOG\Pages.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
// The framework is booted before the page classes below extend its classes.
// The child binds to the parent's database further down.
$pdo = null;
if (false === getenv('STP_CHILD_DB')) {
    $pdo = efdBoot('sitetab');
} else {
    FogTestHarness::boot('sitetab-child');
}

/** The real pages, with the auth gate stubbed and the response captured. */
class StpHostPage extends HostManagement
{
    use EfdPageStub;
}
/** @see StpHostPage */
class StpUserPage extends UserManagement
{
    use EfdPageStub;
}
/** @see StpHostPage */
class StpGroupPage extends GroupManagement
{
    use EfdPageStub;
}
/** @see StpHostPage */
class StpUserGroupPage extends UserGroupManagement
{
    use EfdPageStub;
}

/** Only the auth gate is stubbed: the real jsonSend() answers and exits. */
class StpRealGroupPage extends GroupManagement
{
    public static function checkAuthAndCSRF()
    {
    }
}

define('STP_DELETED_SITE', 99);
define('STP_MARKER', 'STP-RESULT:');

// node => [page class, post method, member table, site column, object column, object id]
$cases = [
    'host' => [StpHostPage::class, 'hostSitePost', 'siteHostMembers', 'shmSiteID', 'shmHostID', 1],
    'user' => [StpUserPage::class, 'userSitePost', 'siteUserMembers', 'sumSiteID', 'sumUserID', 2],
    'group' => [StpGroupPage::class, 'groupSitePost', 'siteGroupMembers', 'sgmSiteID', 'sgmGroupID', 1],
    'usergroup' => [
        StpUserGroupPage::class, 'usergroupSitePost', 'siteUserGroupMembers', 'sugmSiteID', 'sugmUserGroupID', 1
    ],
];

/**
 * The sites an object belongs to, read straight from the table.
 *
 * @param \PDO  $pdo  the connection
 * @param array $case the row of $cases
 *
 * @return array int site ids, sorted
 */
function stpMembers(\PDO $pdo, array $case)
{
    list(, , $table, $siteCol, $objCol, $id) = $case;
    $rows = $pdo->query(
        "SELECT `$siteCol` FROM `$table` WHERE `$objCol` = " . (int)$id . " ORDER BY `$siteCol`"
    )->fetchAll(\PDO::FETCH_COLUMN);
    return array_map('intval', $rows);
}

/**
 * Put the object in exactly the named sites, by hand.
 *
 * @param \PDO  $pdo   the connection
 * @param array $case  the row of $cases
 * @param array $sites the site ids
 *
 * @return void
 */
function stpSeed(\PDO $pdo, array $case, array $sites)
{
    list(, , $table, $siteCol, $objCol, $id) = $case;
    $pdo->exec("DELETE FROM `$table` WHERE `$objCol` = " . (int)$id);
    foreach ($sites as $site) {
        $pdo->exec("INSERT INTO `$table` (`$siteCol`, `$objCol`) VALUES (" . (int)$site . ', ' . (int)$id . ')');
    }
    SiteScope::forgetCaches();
}

/**
 * Post the Site tab through the real page.
 *
 * @param string $node the node
 * @param array  $case the row of $cases
 * @param string $site the posted `site` value
 *
 * @return string '' when the post was accepted, else the refusal message
 */
function stpPost($node, array $case, $site)
{
    list($class, $method, , , , $id) = $case;
    efdRequest($node, '', ['site' => $site]);
    $GLOBALS['id'] = $id;
    $page = new $class();
    try {
        $page->{$method}();
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
}

/**
 * Post the Site tab through the page's editPost(), as the browser does.
 *
 * @param string $node the node
 * @param array  $case the row of $cases
 * @param string $site the posted `site` value
 *
 * @return array status (int, the HTTP status sent), msg (string, the
 *               toast text: `error` of the body, or `msg` on success)
 */
function stpEditPost($node, array $case, $site)
{
    list($class, , , , , $id) = $case;
    efdRequest($node, $node . '-site', ['site' => $site]);
    $GLOBALS['id'] = $id;
    $page = new $class();
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        return [
            'status' => (int)$sent->status,
            'msg' => (string)($sent->body['error'] ?? $sent->body['msg'] ?? ''),
        ];
    }
    return ['status' => 0, 'msg' => ''];
}

/**
 * Post the host list's "add to a new group" window.
 *
 * @param string $name the new group's name
 *
 * @return array as stpEditPost()
 */
function stpHostGroupPost($name)
{
    efdRequest('host', 'saveGroup', []);
    $GLOBALS['filter_input_array_fixture'] = ['groups' => [], 'hosts' => ['1'], 'groups_new' => [$name]];
    try {
        (new StpHostPage())->saveGroup();
    } catch (EfdSent $sent) {
        return [
            'status' => (int)$sent->status,
            'msg' => (string)($sent->body['error'] ?? $sent->body['msg'] ?? ''),
        ];
    }
    return ['status' => 0, 'msg' => ''];
}

// Child: bind to the parent's scratch database, open an audit row for the
// "request", post the Site tab and print the answer. A child that prints no
// marker ended the process with exit, which is the router answering inside
// the open transaction.
if (false !== getenv('STP_CHILD_DB')) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $pdo = new \PDO(
        $dsn . ';dbname=' . getenv('STP_CHILD_DB'),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
    efdBind($pdo, (string)getenv('STP_CHILD_DB'));
    Audit::record(['type' => 'test.sitetab']);
    $node = (string)getenv('STP_CHILD_NODE');
    // The real jsonSend(): the body is stdout, and the log goes to a file.
    $real = (string)getenv('STP_CHILD_REAL');
    if ('' !== $real) {
        ini_set('log_errors', '1');
        ini_set('error_log', (string)getenv('STP_CHILD_LOG'));
        if ('create' === $real) {
            efdRequest($node, '', ['group' => 'stpnewgroup', 'description' => 'd', 'site' => '2']);
        } else {
            efdRequest($node, $node . '-site', ['site' => '2']);
            $GLOBALS['id'] = 1;
        }
        $page = new StpRealGroupPage();
        'create' === $real ? $page->addPost() : $page->editPost();
        exit(1);
    }
    // Through editPost(), so the answer is the one the browser gets.
    $answer = 'hostgroup' === $node
        ? stpHostGroupPost('stpfromhost')
        : stpEditPost($node, $cases[$node], (string)getenv('STP_CHILD_SITE'));
    echo STP_MARKER . json_encode($answer) . "\n";
    FogTestHarness::verdict(0);
}
$t = new FogChecks();

// Only the parent gets here, and it booted above.
if (!$pdo instanceof \PDO) {
    fwrite(STDERR, "FAIL: the parent did not boot a database\n");
    exit(1);
}

/**
 * Post the Site tab in a child process while a trigger on the member table
 * refuses every statement of one kind. The trigger is dropped in a finally.
 *
 * @param \PDO   $pdo   the parent's connection to the scratch database
 * @param string $node  the node
 * @param array  $case  the row of $cases
 * @param string $site  the posted `site` value
 * @param string $event DELETE or INSERT: the statement the trigger refuses
 * @param array  $more  more environment for the child
 *
 * @return array exited (bool, the child printed no answer and the router's
 *               JSON body is on its stdout), crashed (bool, no answer and no
 *               body), status (int, the HTTP status the page sent), msg
 *               (string, the toast text or ''), audit (string, the
 *               alOutcome of the child's request row), out (string, the
 *               child's stdout)
 */
/**
 * Whether a child's stdout holds the router's answer: a JSON object with an
 * 'error' key, decoded, not a substring match.
 *
 * @param string $out the child's stdout
 *
 * @return bool
 */
function stpRouterBody($out)
{
    foreach (preg_split('/\R/', (string)$out) as $line) {
        $body = json_decode(trim($line), true);
        if (is_array($body) && array_key_exists('error', $body)) {
            return true;
        }
    }
    return false;
}

function stpPostWithTrigger(\PDO $pdo, $node, array $case, $site, $event, array $more = [])
{
    list(, , $table) = $case;
    $name = 'stp_refuse_' . strtolower($event);
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec("DROP TRIGGER IF EXISTS `$name`");
    $pdo->exec(
        "CREATE TRIGGER `$name` BEFORE $event ON `$table` FOR EACH ROW "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stp: " . strtolower($event) . " refused'"
    );
    try {
        $env = $more + getenv();
        $env['STP_CHILD_DB'] = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $env['STP_CHILD_NODE'] = $node;
        $env['STP_CHILD_SITE'] = (string)$site;
        // Stderr goes to a temp file, not a pipe, so a chatty child cannot
        // block on a full pipe while this reads stdout.
        $errFile = tmpfile();
        $proc = proc_open(
            [PHP_BINARY, __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errFile],
            $pipes,
            null,
            $env
        );
        if (!is_resource($proc)) {
            fwrite(STDERR, "FAIL: could not start the $node child\n");
            exit(1);
        }
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        rewind($errFile);
        $err = (string)stream_get_contents($errFile);
        fclose($errFile);
    } finally {
        $pdo->exec("DROP TRIGGER IF EXISTS `$name`");
    }
    $pos = strpos($out, STP_MARKER);
    $answer = false === $pos
        ? null
        : json_decode(trim(substr($out, $pos + strlen(STP_MARKER))), true);
    $missed = !is_array($answer);
    // On a miss the child's own output is the evidence: print it. A child
    // with $more runs the real jsonSend(), which exits before the marker, so
    // for it no marker is not a miss.
    if ($missed && !$more) {
        fwrite(
            STDERR,
            "  child $node/$event printed no answer.\n  stdout: " . substr($out, 0, 500)
            . "\n  stderr: " . substr($err, 0, 1500) . "\n"
        );
    }
    return [
        // The router answered and ended the process: its JSON body is on
        // stdout. A child with no answer and no body crashed instead.
        'exited' => $missed && stpRouterBody($out),
        'crashed' => $missed && !stpRouterBody($out),
        'status' => is_array($answer) ? (int)$answer['status'] : 0,
        'msg' => is_array($answer) ? (string)$answer['msg'] : '',
        'audit' => (string)$pdo->query(
            "SELECT `alOutcome` FROM `auditLog` WHERE `alType` = 'test.sitetab' ORDER BY `alID` DESC LIMIT 1"
        )->fetchColumn(),
        'out' => $out,
    ];
}

/**
 * Post a create form through the real page.
 *
 * @param string $class the stubbed page class
 * @param string $node  the node
 * @param array  $post  the POST fields
 *
 * @return int the HTTP status the page answered with
 */
function stpCreate($class, $node, array $post)
{
    efdRequest($node, '', $post);
    $page = new $class();
    try {
        $page->addPost();
    } catch (EfdSent $sent) {
        return (int)$sent->status;
    }
    return 0;
}

// Site 1 (A) and 2 (B) exist. Site 99 does not: it stands for a site that
// was deleted after the tab was drawn.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A'), (2, 'B')");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'member', 'x')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'stphost01')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'stpgroup')");
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (1, 'stpusergroup')");

foreach ($cases as $node => $case) {
    // --- A post naming a deleted site is refused and changes nothing. ---
    stpSeed($pdo, $case, [1]);
    $scopeBefore = $node === 'user' ? SiteScope::userSiteIDs(2) : null;
    $msg = stpPost($node, $case, (string)STP_DELETED_SITE);
    SiteScope::forgetCaches();
    $t->check("$node: a deleted site is refused [$msg]", false !== strpos($msg, 'no longer exists'));
    $t->check(
        "$node: membership is still exactly [A] after the refused post [" . implode(',', stpMembers($pdo, $case)) . ']',
        [1] === stpMembers($pdo, $case)
    );
    if ('user' === $node) {
        $t->check(
            'user: the scoped site ids are the same before and after the refused post',
            $scopeBefore === SiteScope::userSiteIDs(2) && in_array(1, $scopeBefore, true)
        );
    }

    // --- No write is attempted by a refused post. ---
    // The transaction alone would undo a delete that ran first, so this
    // proves the ORDER: a trigger refuses any DELETE on the member table,
    // and a refused post must be answered by the site check, never by the
    // trigger (#2791: every check runs before the first write).
    stpSeed($pdo, $case, [1]);
    $r = stpPostWithTrigger($pdo, $node, $case, (string)STP_DELETED_SITE, 'DELETE');
    $t->check(
        "$node: the refusal comes from the site check, no delete was attempted [{$r['msg']}]",
        !$r['exited'] && !$r['crashed'] && false !== strpos($r['msg'], 'no longer exists')
    );
    $t->check("$node: the check-first refusal answers 400 [{$r['status']}]", 400 === $r['status']);
    $t->check(
        "$node: membership is [A] after the check-first refusal [" . implode(',', stpMembers($pdo, $case)) . ']',
        [1] === stpMembers($pdo, $case)
    );

    // --- A valid change A to B. ---
    stpSeed($pdo, $case, [1]);
    $msg = stpPost($node, $case, '2');
    SiteScope::forgetCaches();
    $t->check("$node: A to B is accepted [$msg]", '' === $msg);
    $t->check(
        "$node: membership is [B] [" . implode(',', stpMembers($pdo, $case)) . ']',
        [2] === stpMembers($pdo, $case)
    );
    if ('user' === $node) {
        $t->check('user: scope follows the change to [B]', in_array(2, SiteScope::userSiteIDs(2), true)
            && !in_array(1, SiteScope::userSiteIDs(2), true));
    }

    // --- Clearing to none. ---
    $msg = stpPost($node, $case, '');
    SiteScope::forgetCaches();
    $t->check("$node: clearing to none is accepted [$msg]", '' === $msg);
    $t->check(
        "$node: membership is empty after clearing [" . implode(',', stpMembers($pdo, $case)) . ']',
        [] === stpMembers($pdo, $case)
    );

    // --- A write fails inside the transaction: the replace rolls back. ---
    // The delete fails first (the router would end the process with exit
    // unless the call rethrows), or the insert fails after a good delete.
    // Either way the server's own refusal is the failure, in the place a real
    // one would be, and the old membership must stand, the post must be
    // answered by an exception, and the audit row must read failed.
    foreach (['DELETE', 'INSERT'] as $event) {
        stpSeed($pdo, $case, [1]);
        $r = stpPostWithTrigger($pdo, $node, $case, '2', $event);
        $t->check("$node: a failed $event is answered by an exception, not an exit", !$r['exited']);
        $t->check("$node: a failed $event did not crash the child", !$r['crashed']);
        $t->check("$node: a failed $event is reported [{$r['msg']}]", '' !== $r['msg']);
        // The toast shows the message as text: not the router's encoded body.
        $t->check(
            "$node: a failed $event toast is text, not a JSON body [{$r['msg']}]",
            '' !== $r['msg'] && '{' !== $r['msg'][0]
        );
        // The driver's text (SQLSTATE..., the trigger's message) stays in
        // the log; the toast gets the generic server-fault text.
        $t->check(
            "$node: a failed $event toast is the generic text, not the driver's [{$r['msg']}]",
            \FOG\Router\Problem::genericText() === $r['msg']
        );
        // A database failure is the server's fault, as the router answered it.
        $t->check("$node: a failed $event answers 500 [{$r['status']}]", 500 === $r['status']);
        $t->check(
            "$node: a failed $event leaves membership [A] [" . implode(',', stpMembers($pdo, $case)) . ']',
            [1] === stpMembers($pdo, $case)
        );
        $t->check("$node: a failed $event leaves the audit row failed [{$r['audit']}]", 'failed' === $r['audit']);
    }
}

// --- The generic text comes with the reference of its log line (#4543). ---
foreach (['edit' => 'Site tab', 'create' => 'create form'] as $mode => $what) {
    stpSeed($pdo, $cases['group'], [1]);
    $log = tempnam(sys_get_temp_dir(), 'stp-log-');
    $r = stpPostWithTrigger(
        $pdo,
        'group',
        $cases['group'],
        '2',
        'INSERT',
        ['STP_CHILD_REAL' => $mode, 'STP_CHILD_LOG' => $log]
    );
    $body = json_decode(trim($r['out']), true) ?: [];
    $logged = preg_match('/FOG API ([0-9a-f]{32}) .*siteTabPost: /', (string)file_get_contents($log), $m);
    unlink($log);
    $t->check(
        "$what: a failed insert answers the generic text [{$r['out']}]",
        \FOG\Router\Problem::genericText() === ($body['error'] ?? null)
    );
    $t->check("$what: with the code server.internal", 'server.internal' === ($body['code'] ?? null));
    $t->check("$what: the log has the line of the failure", 1 === $logged);
    $t->check(
        "$what: instance names the request id of that line",
        $logged && 'urn:fog:request:' . $m[1] === ($body['instance'] ?? null)
    );
}

// --- A group the host list cannot write is the server's fault (#4543). ---
$r = stpPostWithTrigger($pdo, 'hostgroup', ['', '', 'groups'], '', 'INSERT');
$t->check(
    "host list: a failed group insert answers its failure text [{$r['msg']}]",
    false !== strpos($r['msg'], 'stpfromhost')
);
$t->check("host list: a failed group insert answers 500 [{$r['status']}]", 500 === $r['status']);

// --- A create post naming a deleted site creates nothing. ---
// node => [page class, member table, member object column, object table, id column, name column, post fields]
$creates = [
    'user' => [
        StpUserPage::class, 'siteUserMembers', 'sumUserID', 'users', 'uId', 'uName',
        ['user' => 'stpnewuser', 'password' => 'Zz9!qwertyuiopASDF', 'password_name' => 'Zz9!qwertyuiopASDF', 'display' => 'New']
    ],
    'group' => [
        StpGroupPage::class, 'siteGroupMembers', 'sgmGroupID', 'groups', 'groupID', 'groupName',
        ['group' => 'stpnewgroup', 'description' => 'd']
    ],
    'usergroup' => [
        StpUserGroupPage::class, 'siteUserGroupMembers', 'sugmUserGroupID', 'userGroups', 'ugID', 'ugName',
        ['usergroup' => 'stpnewug', 'description' => 'd']
    ],
];
foreach ($creates as $node => $create) {
    list($class, $memberTable, $memberCol, $table, $idCol, $nameCol, $post) = $create;
    $name = reset($post);
    $count = function () use ($pdo, $table, $nameCol, $name) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE `$nameCol` = ?");
        $stmt->execute([$name]);
        return (int)$stmt->fetchColumn();
    };
    $members = function () use ($pdo, $memberTable, $memberCol, $table, $idCol, $nameCol, $name) {
        $stmt = $pdo->prepare(
            "SELECT `m`.`$memberCol` FROM `$memberTable` `m` "
            . "JOIN `$table` `o` ON `o`.`$idCol` = `m`.`$memberCol` WHERE `o`.`$nameCol` = ?"
        );
        $stmt->execute([$name]);
        return count($stmt->fetchAll());
    };
    $status = stpCreate($class, $node, $post + ['site' => (string)STP_DELETED_SITE]);
    $t->check("$node create: a deleted site is refused with 400 [$status]", 400 === $status);
    $t->check("$node create: the refused post created nothing", 0 === $count());
    $t->check("$node create: the refused post left no membership row", 0 === $members());
    // The retry a refused post invites: the name is not taken.
    $status = stpCreate($class, $node, $post + ['site' => '2']);
    $t->check("$node create: the retry with a real site is created [$status]", 201 === $status);
    $t->check("$node create: the retry created exactly one object", 1 === $count());
    $t->check("$node create: the retry put the object in [B]", 1 === $members());
}

$t->finish();
