<?php
/**
 * A group action acts only on the members the user can reach (#2384).
 *
 * Group::targetHostIDs() is get('hosts') intersected with
 * Authorization::scopedObjectIDs('host'). Membership itself is unchanged:
 * get('hosts') is never scoped, because save() syncs it to groupMembers.
 *
 * Rules pinned:
 *
 *   - null scope (no sites in use) returns every member;
 *   - an array scope returns the members inside it;
 *   - an EMPTY array scope returns [], never "no filter";
 *   - get('hosts') itself still lists every member.
 *
 * Then the REAL callers are driven, with only the database faked. Each one
 * must write to or act on the in-scope members and none other:
 *
 *   - GroupManagement::groupPowermanagementPost(), immediate (pmaddod) and
 *     the pmdelete sweep;
 *   - Route::cancel() on a group;
 *   - Group::addImage();
 *   - FOGPage::clearAES() on a group, in a child process (it exits);
 *   - Group::createImagePackage()'s non-imaging arm, which tasks every
 *     reachable member, busy ones included, as Host does.
 *
 * Each caller also runs for a user who reaches no member of the group (a
 * site that holds only non-members): it writes nothing. The cancel reads
 * no task and answers 409; the task is refused with "No hosts to task".
 * clearAES() and addImage() also run with a scope that really is the
 * empty array (a site that holds no host at all).
 *
 * A group delete that fails after its hosts were deleted says how many hosts
 * are gone (#4520). A failure with no deleted host answers as before.
 *
 * The scope is the real one: a user in site 7, answered by the fake
 * database to SiteScope's own queries. Each section sets which hosts the
 * site holds in $world['members'] (hosts 1 and 2 unless it says otherwise).
 *
 * Usage: php tests/group-target-hosts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('group-target-hosts');
$db = FogTestHarness::fakeDb();

/** Every statement the fake database saw, with its bound values. */
$calls = [];
/** The fixture the responder reads. */
$world = [
    'siteCount' => 0,
    'members' => [1, 2],
    'groupMembers' => [1, 2, 3, 4],
];

$db->responder = function ($sql, $params) use (&$calls, &$world) {
    $calls[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
    if (0 === strpos($sql, 'SELECT * FROM `hosts`') && false !== strpos($sql, 'FOR UPDATE')) {
        $rows = [];
        foreach ($params as $key => $value) {
            if (0 === strpos(ltrim((string)$key, ':'), 'where_0') && is_numeric($value)) {
                $rows[] = ['hostID' => (int)$value, 'hostName' => 'host-' . $value];
            }
        }
        return $rows;
    }
    // A group delete goes to Recently Deleted (#3158, unit 3), which locks
    // the whole rows it copies, as a host delete does.
    if (0 === strpos($sql, 'SELECT * FROM `groups`') && false !== strpos($sql, 'FOR UPDATE')) {
        $rows = [];
        foreach ($params as $key => $value) {
            if (0 === strpos(ltrim((string)$key, ':'), 'where_0') && is_numeric($value)) {
                $rows[] = ['groupID' => (int)$value, 'groupName' => 'group-' . $value];
            }
        }
        return $rows;
    }
    if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
        return ['cnt' => 0];
    }
    if (false !== strpos($sql, 'FROM `sites`')) {
        return ['cnt' => (int)$world['siteCount']];
    }
    if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
        return [['siteID' => 7]];
    }
    if (isset($params['oid'])) {
        return [
            'cnt' => in_array((int)$params['oid'], $world['members'], true)
                ? 1 : 0
        ];
    }
    // SiteScope::allInScopeIDs().
    if (false !== strpos($sql, 'AS `oid`')) {
        $out = [];
        foreach ($world['members'] as $oid) {
            $out[] = ['oid' => $oid];
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `images`')) {
        return [
            'imageID' => 5, 'imageName' => 'img', 'imagePath' => 'img',
            'imageEnabled' => 1, 'imageCompress' => 6,
            'imageReplicate' => 1, 'imageServerSize' => 0,
            'imageArchID' => 1, 'imageSectorSize' => 512,
            'imageTypeID' => 1, 'imageOSID' => 1, 'imagePartitionTypeID' => 1,
            'imageBuilding' => 0, 'imageCreateBy' => '', 'imageDateTime' => '',
            'imageDesc' => '', 'imageFormat' => 0, 'imageLastDeploy' => '',
            'imageMagnetUri' => '', 'imagePartitionTypeName' => '',
            'imagePartitionTypeValue' => '', 'imageProtect' => 0,
            'imageSize' => '', 'imageTypeName' => '', 'imageTypeValue' => ''
        ];
    }
    // A saved group, for Route::cancel() and the clearaes child: its row,
    // its four members, and one active task (7) for the cancel lookup.
    // Set once and left on, so later sections see it too.
    if (!empty($GLOBALS['saved_group'])) {
        if (false !== strpos($sql, 'FROM `groups`')) {
            return [
                'groupID' => 9, 'groupName' => 'lab', 'groupBuilding' => 0,
                'groupCreateBy' => '', 'groupDateTime' => '',
                'groupDesc' => '', 'groupExpectedHosts' => 0,
                'groupAutoSpeedSplit' => 0,
                'groupInit' => '', 'groupKernel' => '',
                'groupKernelArgs' => '', 'groupOrder' => '',
                'groupPrimaryDisk' => ''
            ];
        }
        if (false !== strpos($sql, 'FROM `groupMembers`')) {
            return array_map(static function ($id) {
                return ['gmHostID' => $id];
            }, $world['groupMembers']);
        }
        if (false !== strpos($sql, 'FROM `tasks`')
            && false !== strpos($sql, '`taskHostID` IN')
        ) {
            return [['taskID' => 7]];
        }
    }
    return null;
};
// No active task in a COUNT, so addImage() reaches its write.
$db->pdo->countValue = 0;

// The acting user: id 3, no '*', so the boundary applies.
$user = new User();
$user->set('id', 3)->set('name', 'scoped');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
$GLOBALS['currentUser'] = $user;
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['host.view']]);

/**
 * A group that is not saved, holding the given members.
 *
 * @param array $members the member host ids
 *
 * @return Group
 */
function carrier(array $members)
{
    $g = new Group();
    $g->set('id', 9)->set('name', 'lab')->set('hosts', $members);
    return $g;
}

/**
 * Switches the site boundary on or off.
 *
 * @param bool $on true puts the user in site 7
 *
 * @return void
 */
function sites($on)
{
    global $world;
    $world['siteCount'] = $on ? 2 : 0;
    SiteScope::forgetCaches();
}

/**
 * The statements after a mark whose SQL contains a substring.
 *
 * @param int    $from  a mark taken from count($calls)
 * @param string $match a substring of the SQL
 *
 * @return array a list of [sql, params]
 */
function statements($from, $match)
{
    global $calls;
    $out = [];
    foreach (array_slice($calls, $from) as $c) {
        if (false !== strpos($c[0], $match)) {
            $out[] = $c;
        }
    }
    return $out;
}

/**
 * The host ids one statement binds into one clause or insert.
 *
 * Reads the placeholders off the SQL, then looks each up in the values the
 * fake database saw. Two shapes: `` `col` IN (:a,:b) `` for a filter, and
 * `(:hostID_0,...)` rows for an insert.
 *
 * @param array  $stmt   [sql, params]
 * @param string $column the filter column, or '' for an insert
 *
 * @return array sorted host ids
 */
function boundHostIDs(array $stmt, $column)
{
    list($sql, $params) = $stmt;
    $names = [];
    if ('' === $column) {
        preg_match_all('/:(hostID_\d+)/', $sql, $m);
        $names = $m[1];
    } elseif (preg_match(
        '/`' . preg_quote($column, '/') . '` IN \(([^)]*)\)/',
        $sql,
        $m
    )) {
        preg_match_all('/:(\w+)/', $m[1], $n);
        $names = $n[1];
    }
    $ids = [];
    foreach ($names as $name) {
        $ids[] = (int)($params[$name] ?? $params[':' . $name] ?? -1);
    }
    sort($ids);
    return $ids;
}

// --- child mode: FOGPage::clearAES() ----------------------------------------

// clearAES() ends in jsonSend(), which exits, so it runs in a child process
// (as disk-health-history.test.php does). argv[2] is the comma list of host
// ids the user can reach. The child prints the reply and, at shutdown, the
// status code and the number of UPDATE `hosts` statements it ran. argv[3] is
// one host id, for the reset of a host and not of the group.
if ('clearaes' === ($argv[1] ?? '')) {
    $GLOBALS['saved_group'] = true;
    // clearAES() refuses a non-POST request (#2627), as the button's POST is.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['_csrf_token'] = 'test-token';
    $_POST = ['_csrf' => 'test-token'];
    $world['members'] = array_values(array_filter(
        array_map('intval', explode(',', (string)($argv[2] ?? '')))
    ));
    sites(true);
    // Built before the globals are set: the constructor redirects when the
    // page names a group the request did not load.
    $page = new GroupManagement();
    $GLOBALS['id'] = (string)($argv[3] ?? '0');
    $GLOBALS['groupid'] = '0' === $GLOBALS['id'] ? 9 : 0;
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    register_shutdown_function(function () use (&$calls) {
        $updates = 0;
        foreach ($calls as $c) {
            if (0 === strpos($c[0], 'UPDATE `hosts`')) {
                ++$updates;
            }
        }
        echo "\nCODE=" . http_response_code() . "\nUPDATES=" . $updates . "\n";
    });
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->clearAES();
    FogTestHarness::verdict(0);
}

/**
 * Prints what a delete child did, at its shutdown.
 *
 * The status code, then one HOSTS= line per DELETE FROM `hosts` with the
 * host ids it bound, and GROUPS= with the number of DELETE FROM `groups`
 * statements.
 *
 * @return void
 */
function printDeleteCalls()
{
    global $calls;
    echo "\nCODE=" . http_response_code() . "\n";
    $groups = 0;
    // The DENIED host.delete audit rows the refusal wrote (#2559).
    $denied = 0;
    foreach ($calls as $c) {
        if (0 === strpos($c[0], 'DELETE FROM `hosts`')) {
            echo 'HOSTS=' . implode(',', boundHostIDs($c, 'hostID')) . "\n";
        }
        if (0 === strpos($c[0], 'DELETE FROM `groups`')) {
            ++$groups;
        }
        $values = array_values((array)$c[1]);
        if (0 === strpos($c[0], 'INSERT INTO `auditLog`')
            && in_array('denied', $values, true)
            && in_array('host.delete', $values, true)
        ) {
            ++$denied;
        }
    }
    echo 'GROUPS=' . $groups . "\n";
    echo 'DENIED=' . $denied . "\n";
}

/**
 * Runs one delete child on a saved group, in a child process.
 *
 * @param string $mode      'deletemulti' or 'deletegroup'
 * @param string $reachable comma list of the host ids the user can reach
 * @param string $andHosts  the posted andHosts value
 * @param string $perms     comma list of the user's permissions
 * @param array  $fail      see failDelete(); [] when nothing fails
 *
 * @return array [body, status code, host id lists deleted, group deletes]
 */
function runDeleteChild($mode, $reachable, $andHosts, $perms, array $fail = [])
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg($reachable)
        . ' ' . escapeshellarg($andHosts)
        . ' ' . escapeshellarg($perms)
        . ' ' . escapeshellarg((string)json_encode($fail)) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/GROUPS=(\d+)/', $out, $grp);
    preg_match_all('/^HOSTS=(.*)$/m', $out, $hosts);
    return [
        $out,
        isset($code[1]) ? (int)$code[1] : -1,
        $hosts[1],
        isset($grp[1]) ? (int)$grp[1] : -1
    ];
}

/**
 * Makes the database refuse one DELETE of a delete child (#4520).
 *
 * argv[5] is JSON: 'table' names the table whose DELETE is refused, 'groups'
 * the posted group ids and 'members' the hosts of each group.
 *
 * @return int[] the posted group ids
 */
function failDelete()
{
    global $argv, $db, $world;
    $fail = (array)json_decode((string)($argv[5] ?? ''), true);
    $world['groupMembers'] = $fail['members'] ?? $world['groupMembers'];
    $groups = $fail['groups'] ?? [9];
    $table = $fail['table'] ?? null;
    $inner = $db->responder;
    $db->responder = static function ($sql, $params) use ($inner, $db, $groups, $table) {
        // PDODB clears the last error at each statement; the fake does not.
        $db->error = null !== $table && 0 === strpos($sql, 'DELETE FROM `' . $table . '`')
            ? 'synthetic refusal'
            : false;
        // Route::ids() lists the group ids it is about to delete: that read
        // wants a list of rows, where the saved-group responder gives one row.
        if (0 === strpos($sql, 'SELECT `groupID` FROM `groups`')) {
            return array_map(static function ($id) {
                return ['groupID' => $id];
            }, $groups);
        }
        $answer = $inner($sql, $params);
        // The saved group is 9. A second one has its own id.
        if (isset($answer['groupID']) && in_array((int)reset($params), $groups, true)) {
            $answer['groupID'] = (int)reset($params);
        }
        return $answer;
    };
    return $groups;
}

/**
 * The JSON answer of a delete child.
 *
 * @param string $out all it printed
 *
 * @return array the decoded answer, empty when there is none
 */
function deleteAnswer($out)
{
    preg_match('/^\{.*\}$/m', $out, $json);
    return (array)json_decode($json[0] ?? '', true);
}

// --- child mode: FOGPage::deletemulti() on groups ----------------------------

// deletemulti() ends in jsonSend(), which exits, so it runs in a child too.
// argv[2] is the comma list of host ids the user can reach, argv[3] the
// posted andHosts value, argv[4] the comma list of the user's permissions.
// argv[5] says what fails: see failDelete().
// The child prints through printDeleteCalls().
if ('deletemulti' === ($argv[1] ?? '')) {
    $GLOBALS['saved_group'] = true;
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => explode(',', (string)($argv[4] ?? ''))]
    );
    $posted = failDelete();
    // The groups are in the user's site too: deletemulti() gates the group ids
    // first. None is a host member of a group, so none becomes a target.
    $world['members'] = array_merge(
        array_values(array_filter(
            array_map('intval', explode(',', (string)($argv[2] ?? '')))
        )),
        $posted
    );
    sites(true);
    // filter_input_array() reads the SAPI request, which is empty under the
    // CLI. FOGPage lives in FOG\Base, so the stand-in is declared there.
    eval(
        'namespace FOG\Base;'
        . 'function filter_input_array($type, $def = 0, $add = true) {'
        . ' return ["remitems" => $_POST["remitems"]]; }'
    );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['remitems' => $posted, 'andHosts' => (string)($argv[3] ?? '0')];
    $page = new GroupManagement();
    register_shutdown_function('printDeleteCalls');
    FogTestHarness::markVerdict();
    $page->deletemulti();
    FogTestHarness::verdict(0);
}

// --- child mode: FOGPage::delete() on a group --------------------------------

// The single delete (deletePost) ends in jsonHookResponse(), which exits.
// The arguments and the output are the ones of the deletemulti child above.
if ('deletegroup' === ($argv[1] ?? '')) {
    $GLOBALS['saved_group'] = true;
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => explode(',', (string)($argv[4] ?? ''))]
    );
    $world['members'] = array_values(array_filter(
        array_map('intval', explode(',', (string)($argv[2] ?? '')))
    ));
    sites(true);
    failDelete();
    // delete() refuses anything but a POST, and a POST needs a CSRF token.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['_csrf_token'] = 'test-token';
    $_POST = [
        '_csrf' => 'test-token',
        'andHosts' => (string)($argv[3] ?? '0')
    ];
    $GLOBALS['node'] = 'group';
    $page = new GroupManagement();
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $p->setValue($page, new Group(9));
    register_shutdown_function('printDeleteCalls');
    FogTestHarness::markVerdict();
    $page->delete();
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

/**
 * Runs the real FOGPage::clearAES() on a saved group in a child process.
 *
 * @param string $reachable comma list of the host ids the user can reach
 * @param string $hostID    a host to reset instead of the group, '0' for none
 *
 * @return array [body, status code, UPDATE `hosts` count]
 */
function runClearAES($reachable, $hostID = '0')
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' clearaes ' . escapeshellarg($reachable) . ' ' . escapeshellarg($hostID) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/UPDATES=(\d+)/', $out, $upd);
    return [
        $out,
        isset($code[1]) ? (int)$code[1] : -1,
        isset($upd[1]) ? (int)$upd[1] : -1
    ];
}

// --- the helper ------------------------------------------------------------

$members = [1, 2, 3, 4];

sites(false);
$g = carrier($members);
$t->check(
    'no boundary: every member is a target',
    $g->targetHostIDs() === [1, 2, 3, 4]
);

sites(true);
$world['members'] = [1, 2];
$t->check(
    'a boundary: only the members inside it are targets',
    $g->targetHostIDs() === [1, 2]
);
$t->check(
    'membership is unchanged: get(hosts) still lists every member',
    $g->get('hosts') === [1, 2, 3, 4]
);

$world['members'] = [8, 9];
$t->check(
    'a boundary that holds no member: no target, never "no filter"',
    $g->targetHostIDs() === []
);

$world['members'] = [2, 4, 99];
$t->check(
    'a scope id that is not a member is not added',
    $g->targetHostIDs() === [2, 4]
);

// --- caller: the immediate power action ------------------------------------

/**
 * Runs one POST of the group power tab through the real page method.
 *
 * @param Group $group the group
 * @param array $post  the posted fields
 *
 * @return void
 */
function powerPost(Group $group, array $post)
{
    // 'GET', not 'POST': the method opens with checkAuthAndCSRF(), and
    // CSRF::requireForStateChanging() enforces a token only for POST, PUT,
    // PATCH and DELETE. The method reads its fields from $_POST and
    // filter_input(), not from the verb, so GET reaches the same code
    // without a token the CLI cannot supply.
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = $post;
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $post];
    $page = new GroupManagement();
    $p = new \ReflectionProperty(
        \FOG\Base\FOGPage::class,
        'obj'
    );
    $p->setAccessible(true);
    $p->setValue($page, $group);
    $page->groupPowermanagementPost();
}

sites(true);
$world['members'] = [1, 2];
$mark = count($calls);
powerPost(
    carrier($members),
    ['pmaddod' => '1', 'action' => 'reboot']
);
$insert = statements($mark, 'INSERT INTO `powerManagement`');
$t->check(
    'pmaddod writes the in-scope hosts only, not 3 or 4',
    1 === count($insert) && [1, 2] === boundHostIDs($insert[0], '')
);

$mark = count($calls);
powerPost(carrier($members), ['pmdelete' => '1']);
$delete = statements($mark, 'DELETE FROM `powerManagement`');
$t->check(
    'pmdelete clears the in-scope hosts only, not 3 or 4',
    1 === count($delete) && [1, 2] === boundHostIDs($delete[0], 'pmHostID')
);

$world['members'] = [8, 9];
$mark = count($calls);
powerPost(
    carrier($members),
    ['pmaddod' => '1', 'action' => 'reboot']
);
powerPost(carrier($members), ['pmdelete' => '1']);
$t->check(
    'a user who reaches no member writes and deletes nothing',
    [] === statements($mark, 'powerManagement')
);

// --- caller: Group::addImage() ---------------------------------------------

sites(true);
$world['members'] = [1, 2];
$mark = count($calls);
carrier($members)->addImage(5);
$update = statements($mark, 'UPDATE `hosts`');
$t->check(
    'addImage() sets the image on the in-scope hosts only, not 3 or 4',
    1 === count($update) && [1, 2] === boundHostIDs($update[0], 'hostID')
);

$world['members'] = [8, 9];
$mark = count($calls);
carrier($members)->addImage(5);
$t->check(
    'addImage() with no reachable member writes no host',
    [] === statements($mark, 'UPDATE `hosts`')
);

// --- caller: FOGPage::clearAES() on a group --------------------------------

list($body, $code, $updates) = runClearAES('1,2');
$t->check(
    'clearAES() resets the reachable members (control: one UPDATE, 202)',
    202 === $code && 1 === $updates
);
// A site that holds only non-members of the group.
list($body, $code, $updates) = runClearAES('8,9');
$t->check(
    'clearAES() for a site of non-members runs no UPDATE hosts, answers 202',
    0 === $updates && 202 === $code
);
// A site that holds no host at all: the scope is the empty array.
list($body, $code, $updates) = runClearAES('');
$t->check(
    'clearAES() for a user who reaches no member runs no UPDATE hosts',
    0 === $updates
);
$t->check(
    'clearAES() for a user who reaches no member still answers 202 + JSON',
    202 === $code && false !== strpos($body, 'Encryption Data Reset')
);

// --- caller: FOGPage::clearAES() on one host -------------------------------

list($body, $code, $updates) = runClearAES('1,2', '2');
$t->check('clearAES() resets a host inside the boundary', 202 === $code && 1 === $updates);
list($body, $code, $updates) = runClearAES('1,2', '5');
$t->check('clearAES() refuses a host outside the boundary', 403 === $code && 0 === $updates);
foreach (['2%', '_%', '%', '2e1'] as $notID) {
    list($body, $code, $updates) = runClearAES('1,2', $notID);
    $t->check("clearAES() writes nothing for the id $notID", 0 === $updates);
}

// --- caller: Route::cancel() on a group ------------------------------------

/**
 * Cancels a saved group's tasks and returns the tasks lookup.
 *
 * The refusal the route raises is kept in $GLOBALS['cancel_refusal'] (null
 * when there was none), so a check can assert WHICH refusal it was. Any other
 * exception is not caught: it fails the run.
 *
 * @return array [sql, params] of the state-filtered tasks lookup, or []
 */
function cancelGroup()
{
    global $calls;
    $mark = count($calls);
    $GLOBALS['cancel_refusal'] = null;
    FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
    try {
        Route::cancel('group', 9);
    } catch (\RuntimeException $e) {
        // The route refuses with a 409 and its "no active tasks" message.
        $GLOBALS['cancel_refusal'] = $e;
    }
    $GLOBALS['cancel_task_reads'] = count(statements($mark, 'FROM `tasks`'));
    foreach (statements($mark, 'FROM `tasks`') as $stmt) {
        if (false !== strpos($stmt[0], '`taskHostID` IN')) {
            return $stmt;
        }
    }
    return [];
}

// A saved group: its row, and its four members from groupMembers.
$GLOBALS['saved_group'] = true;
sites(true);
$world['members'] = [1, 2];
$lookup = cancelGroup();
$t->check(
    'cancel looks up the tasks of the in-scope members only, not 3 or 4',
    [] !== $lookup && [1, 2] === boundHostIDs($lookup, 'taskHostID')
);

$world['members'] = [8, 9];
$lookup = cancelGroup();
$refusal = $GLOBALS['cancel_refusal'];
// No statement reading `tasks` at all, not just no `taskHostID IN` one: an
// unfiltered lookup would be every active task.
$t->check(
    'cancel with no reachable member reads no task (never every task)',
    [] === $lookup && 0 === $GLOBALS['cancel_task_reads']
);
$t->check(
    'cancel with no reachable member is refused as "no active tasks" (409)',
    $refusal instanceof \RuntimeException
    && 409 === $refusal->getCode()
    && false !== strpos(
        $refusal->getMessage(),
        'No active tasks to cancel for this group'
    )
);

// --- caller: Group::createImagePackage(), non-imaging arm ------------------

/**
 * A task type that is none of imaging, snapin tasking or wake-up, so the
 * non-imaging arm runs. A plain object stands in for the tasktype getter's
 * result, which is what the real callers hand the method.
 *
 * @return object
 */
function inventoryType()
{
    $type = new \stdClass();
    $type->id = 99;
    $type->name = 'Hardware inventory';
    $type->initIDs = [99];
    $type->isImagingTask = false;
    $type->isSnapinTasking = false;
    $type->isDeploy = false;
    $type->isCapture = false;
    $type->isMulticast = false;
    $type->isSnapinTask = false;
    return $type;
}

// Member 2 holds an active task of this type. Only the busy-host lookup
// names a task type, so only it gets the row.
$world['busy'] = [2];
$inner = $db->responder;
$db->responder = function ($sql, $params) use ($inner, &$world) {
    if (false !== strpos($sql, 'FROM `tasks`')
        && false !== strpos($sql, '`taskTypeID` IN')
    ) {
        $rows = [];
        foreach ($world['busy'] as $id) {
            $rows[] = ['taskID' => 50 + $id, 'taskHostID' => $id];
        }
        return $rows;
    }
    // The wake/task sync after the batch reads back which hosts hold a
    // task; none does here.
    if (0 === strpos($sql, 'SELECT `taskHostID` FROM `tasks`')) {
        return [];
    }
    return $inner($sql, $params);
};

sites(false);
$mark = count($calls);
carrier([1, 2, 3])->createImagePackage(inventoryType(), 'inv');
$insert = statements($mark, 'INSERT INTO `tasks`');
$t->check(
    'a non-imaging group task never skips a busy member (as Host does)',
    1 === count($insert) && [1, 2, 3] === boundHostIDs($insert[0], '')
);

// The same task under a boundary: the user's sites hold hosts 1 and 3, so
// members 2 and 4 are not tasked even though they are in the group.
sites(true);
$world['members'] = [1, 3];
$mark = count($calls);
carrier([1, 2, 3, 4])->createImagePackage(inventoryType(), 'inv');
$insert = statements($mark, 'INSERT INTO `tasks`');
$t->check(
    'a group task under a boundary tasks only the members inside it',
    1 === count($insert) && [1, 3] === boundHostIDs($insert[0], '')
);

// A boundary that holds no member: the task is refused and nothing is
// written.
$world['members'] = [8, 9];
$mark = count($calls);
$refused = '';
try {
    carrier([1, 2, 3, 4])->createImagePackage(inventoryType(), 'inv');
} catch (\Exception $e) {
    $refused = $e->getMessage();
}
$t->check(
    'a group task with no reachable member is refused, nothing written',
    'No hosts to task' === $refused
        && [] === statements($mark, 'INSERT INTO `tasks`')
);

// --- caller: FOGPage::deletemulti() on groups ("and hosts") ----------------

$both = 'group.delete,host.delete';
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '1,2',
    '1',
    $both
);
// Group 9 holds hosts 1 to 4. A user who reaches only some of them cannot
// delete it (#2713): 403, no host and no group is deleted. A user who reaches
// all four deletes the group and the four hosts.
$t->check(
    'multi-delete with andHosts on a group with a member outside the sites'
    . ' deletes nothing and answers 403 (' . json_encode($hostDeletes) . ')',
    [] === $hostDeletes && 0 === $groupDeletes && 403 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '1,2,3,4',
    '1',
    $both
);
$t->check(
    'multi-delete with andHosts on a group fully in the sites deletes its'
    . ' members and the group, 200 (' . json_encode($hostDeletes) . ')',
    ['1,2,3,4'] === $hostDeletes && 1 === $groupDeletes && 200 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '1,2',
    '0',
    $both
);
$t->check(
    'multi-delete with andHosts=0 on a group with a member outside the sites'
    . ' deletes nothing and answers 403',
    [] === $hostDeletes && 0 === $groupDeletes && 403 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '1,2,3,4',
    '0',
    $both
);
$t->check(
    'multi-delete with andHosts=0 on a group fully in the sites deletes no'
    . ' host, only the group',
    [] === $hostDeletes && 1 === $groupDeletes && 200 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '8,9',
    '1',
    $both
);
$t->check(
    'multi-delete with andHosts for a user who reaches no member deletes'
    . ' nothing and answers 403',
    [] === $hostDeletes && 0 === $groupDeletes && 403 === $code
);

// --- "and hosts" needs host.delete as well (#2550) -------------------------

// group.delete alone: the whole request is refused in both paths. No host
// and no group is deleted, and the answer is the 403 refusal. '8,9' is a
// user who reaches no member: the refusal must not wait for a target.
$refusal = 'You do not have permission to delete hosts.';
$paths = ['deletemulti' => 'multi-delete', 'deletegroup' => 'delete'];
foreach ($paths as $mode => $label) {
    foreach (['1,2' => '', '8,9' => ', no member in reach'] as $reach => $note) {
        list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
            $mode,
            $reach,
            '1',
            'group.delete'
        );
        $t->check(
            $label . ' with andHosts and no host.delete' . $note
            . ' deletes nothing (' . json_encode($hostDeletes)
            . ', groups ' . $groupDeletes . ')',
            [] === $hostDeletes && 0 === $groupDeletes
        );
        $t->check(
            $label . ' with andHosts and no host.delete' . $note
            . ' answers 403 with the refusal (' . $code . ')',
            403 === $code && false !== strpos($body, $refusal)
        );
        // The refusal is in the audit log (#2559).
        $t->check(
            $label . ' with andHosts and no host.delete' . $note
            . ' writes one DENIED host.delete audit row',
            1 === preg_match('/^DENIED=1$/m', $body)
        );
    }
}
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletemulti',
    '1,2,3,4',
    '0',
    'group.delete'
);
$t->check(
    'multi-delete with andHosts=0 needs no host.delete: the group goes',
    [] === $hostDeletes && 1 === $groupDeletes && 200 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletegroup',
    '1,2,3,4',
    '1',
    $both
);
$t->check(
    'delete with andHosts and both permissions deletes the members and the'
    . ' group (' . json_encode($hostDeletes) . ', ' . $code . ')',
    // Group::destroy() runs deletemass() and then its parent's own DELETE,
    // so the group row sees two statements here.
    ['1,2,3,4'] === $hostDeletes && $groupDeletes > 0 && 200 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletegroup',
    '1,2',
    '1',
    $both
);
$t->check(
    'delete with andHosts on a group with a member outside the sites deletes'
    . ' nothing and answers 403 (#2713)',
    [] === $hostDeletes && 0 === $groupDeletes && 403 === $code
);
list($body, $code, $hostDeletes, $groupDeletes) = runDeleteChild(
    'deletegroup',
    '1,2,3,4',
    '1',
    $both
);
$t->check(
    'delete with andHosts and both permissions writes no DENIED row',
    1 === preg_match('/^DENIED=0$/m', $body)
);

// --- a group delete that fails after its hosts were deleted (#4520) --------

$noGroup = ['table' => 'groups'];
$generic = 'An internal error occurred. Give the reference to your administrator.';
$today = [
    'deletemulti' => [406, ['error' => $generic, 'title' => 'Internal error', 'code' => 'server.database']],
    'deletegroup' => [500, ['error' => 'Failed to remove: lab', 'title' => 'Delete Fail']]
];
$cases = [
    ['deletemulti', '1', $noGroup, ['1,2,3,4'], '4 hosts were deleted, but the group was not. '],
    ['deletemulti', '1', $noGroup + ['members' => [1]], ['1'], '1 host was deleted, but the group was not. '],
    ['deletemulti', '1', $noGroup + ['groups' => [9, 10]], ['1,2,3,4'], '4 hosts were deleted, but the groups were not. '],
    ['deletemulti', '1', $noGroup + ['groups' => [9, 10], 'members' => [1]], ['1'],
        '1 host was deleted, but the groups were not. '],
    // One group that is posted twice is one group.
    ['deletemulti', '1', $noGroup + ['groups' => [9, 9]], ['1,2,3,4'], '4 hosts were deleted, but the group was not. '],
    ['deletegroup', '1', $noGroup, ['1,2,3,4'], '4 hosts were deleted, but the group was not. '],
    ['deletegroup', '1', $noGroup + ['members' => [1]], ['1'], '1 host was deleted, but the group was not. '],
    // No host was deleted, so the answer is the one of any failed delete.
    ['deletemulti', '0', $noGroup, [], ''],
    ['deletegroup', '0', $noGroup, [], ''],
    ['deletemulti', '1', $noGroup + ['members' => []], [], ''],
    ['deletegroup', '1', $noGroup + ['members' => []], [], '']
];
foreach ($cases as list($mode, $andHosts, $fail, $hosts, $note)) {
    list($body, $code, $hostDeletes) = runDeleteChild($mode, '1,2,3,4', $andHosts, $both, $fail);
    list($wantedCode, $wanted) = $today[$mode];
    $answer = deleteAnswer($body);
    $wanted['error'] = $note . $wanted['error'];
    if ('deletemulti' === $mode) {
        // The problem members that Problem::build() adds.
        $wanted += [
            'type' => \FOG\Router\Problem::TYPE_BASE . 'server.database', 'status' => 406,
            'detail' => $wanted['error'], 'instance' => $answer['instance'] ?? 'none'
        ];
    } else {
        // The cause is in the log, so the text has its reference (#4627).
        $wanted += ['code' => 'server.internal', 'instance' => $answer['instance'] ?? 'none'];
    }
    ksort($answer);
    ksort($wanted);
    $t->check(
        $mode . ' with andHosts=' . $andHosts . ' and ' . json_encode($fail) . ' answers "' . $note . '" and the rest as before ('
        . $code . ' ' . json_encode($answer) . ')',
        $wantedCode === $code && $wanted === $answer && $hosts === $hostDeletes
    );
}
// The host delete itself fails: no host is gone, and no group is touched.
foreach (['deletemulti', 'deletegroup'] as $mode) {
    list($body, $code, , $groupDeletes) = runDeleteChild($mode, '1,2,3,4', '1', $both, ['table' => 'hosts']);
    $t->check(
        $mode . ': a failed host delete does not say that hosts were deleted (' . $code . ')',
        406 === $code && 0 === $groupDeletes && $generic === (deleteAnswer($body)['error'] ?? null)
    );
}

// --- a scope that really is empty ------------------------------------------

// A bounded user whose sites hold no host: scopedObjectIDs() answers [],
// which is not null (no boundary).
sites(true);
$world['members'] = [];
$t->check(
    'scopedObjectIDs(host) answers [] for a site that holds no host',
    [] === Authorization::scopedObjectIDs('host')
);
$t->check(
    'an empty scope: targetHostIDs() is []',
    [] === carrier($members)->targetHostIDs()
);
$mark = count($calls);
carrier($members)->addImage(5);
$t->check(
    'an empty scope: addImage() writes nothing',
    [] === statements($mark, 'UPDATE `hosts`')
);

$t->finish();
