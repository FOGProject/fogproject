<?php
/**
 * A site-bounded user cannot schedule a task for, or grant to, a group that
 * holds a member outside their sites (#2384, slice 2).
 *
 * A scheduled group task, a group power schedule and a group grant (printer,
 * snapin, software, module) run or apply later with no user, on every
 * member. The acting user's scope is gone by then, so the write is refused
 * now: Group::assertNoMembersOutsideScope() throws, code 403, before any
 * write.
 *
 * Rules pinned, each through the real caller with only the database faked:
 *
 *   - Group::addPrinter/addSnapin/addSoftware/addModule refuse on a mixed
 *     group and write nothing; they write when every member is in scope, when
 *     there is no boundary (null scope), and on a group with no members; an
 *     empty id list never refuses;
 *   - GroupManagement::groupPowermanagementPost(): pmadd (a schedule) is
 *     refused; pmaddod (immediate, scoped to the reachable members) and
 *     pmremove are not;
 *   - GroupManagement::deployPost(): a scheduled (non-instant) task is
 *     refused with 403 and the message, an instant one is not;
 *   - Route::create('scheduledtask') with isGroupTask=1 answers 403 with the
 *     message and writes no row (php-cgi child: Route reads php://input);
 *   - only a grant that ADDS reach is refused: re-sending a held grant (the
 *     printer tab's "set default") passes. A REST edit of a group task whose
 *     group has a member outside the user's sites passes only when it changes
 *     the name or the description (site scope). Any
 *     other change is refused 403 and writes nothing: isActive in either
 *     direction, the schedule fields, the type, the image, the task
 *     parameters, a host task turned into a group task, a task pointed at a
 *     mixed group. A field re-sent with its stored value is not a change;
 *   - REST PUT /group/{id}, PUT /group/join, PUT /scheduledtask/join and
 *     POST /groupsoftwareassociation refuse with 403 and the message, and
 *     write nothing. A join refuses before the first object is saved. A
 *     repeated host id in a body cannot hide a member outside the scope. A body that adds a host from
 *     outside the user's sites is a 404 at the reference check, before any
 *     grant, so a scoped user cannot make a group mixed within one request.
 *
 * The scope is the real one: a user in site 7, answered by the fake database
 * to SiteScope's own queries. $world['members'] is the set of hosts the site
 * holds.
 *
 * Usage: php tests/group-schedule-grant-refusal.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

const REFUSAL_GROUP_MSG = 'This group has hosts outside your sites. A printer, '
    . 'snapin, software, module or bundle added to a group reaches every '
    . 'member, so you cannot add one to this group. Ask an administrator.';
const REFUSAL_POWER_MSG = 'This group has hosts outside your sites. A power '
    . 'schedule runs on every member, so you cannot add one to this group. '
    . 'Ask an administrator.';
const REFUSAL_TASK_MSG = 'This group has hosts outside your sites. A '
    . 'scheduled task runs on every member, so you cannot schedule one for '
    . 'this group. Run the task now, or ask an administrator.';

/**
 * Installs the fake database's responder for one process.
 *
 * Group 9 holds hosts 1 to 4. The site holds the hosts in $world['members']
 * and, in this fixture, groups 1, 2, 3, 9 and 10 (a REST body or a join
 * that names them must pass the reference check, which is not what is
 * under test).
 *
 * @param object $db    the fake database
 * @param array  $world the fixture, read at each query
 * @param array  $calls the statement log, appended to
 *
 * @return void
 */
function installResponder($db, array &$world, array &$calls)
{
    $db->responder = function ($sql, $params) use (&$calls, &$world) {
        $calls[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
        // The check that each id a body names has a row (#3392): every one
        // does here.
        if (false !== strpos($sql, 'IN (:ref_0')) {
            return array_values($params);
        }
        // A bulk update's row query: every scheduled task it names, and every
        // named group the site holds that is not deleted.
        $ids = fogFakeJoinIds($sql, $params, 'scheduledTasks', 'stID');
        if (null !== $ids) {
            return array_map(function ($id) {
                return ['stID' => $id];
            }, $ids);
        }
        $ids = fogFakeJoinIds($sql, $params, 'groups', 'groupID');
        if (null !== $ids) {
            $held = array_diff(
                array_intersect($ids, [1, 2, 3, 9, 10]),
                $world['groupMissing'] ?? []
            );
            $out = [];
            foreach ($held as $id) {
                $out[] = ['groupID' => $id];
            }
            return $out;
        }
        // The host list's group names (not the group itself). Before the
        // scope answers: its own scope clause carries AS `oid`.
        if (0 === strpos($sql, 'SELECT `groupID`,`groupName` FROM `groups`')) {
            return [['groupID' => 9, 'groupName' => 'lab']];
        }
        // The grants a group already holds, one column per table.
        foreach ($world['heldColumns'] as $table => $spec) {
            if (0 === strpos($sql, 'SELECT') && false !== strpos($sql, 'FROM `' . $table . '`')) {
                $out = [];
                foreach ((array)$world['held'][$spec[0]] as $id) {
                    $out[] = [$spec[1] => $id];
                }
                return $out;
            }
        }
        // The stored scheduled task an edit loads.
        if (false !== strpos($sql, 'FROM `scheduledTasks`')
            && isset($world['st'])
        ) {
            return $world['st'];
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
        // The site's groups are 1, 2, 3, 9 and 10 (a join body names groups
        // 1 to 3); its hosts are $world[members].
        $scopeIDs = false !== strpos($sql, 'siteGroupMembers')
            ? [1, 2, 3, 9, 10]
            : $world['members'];
        if (isset($params['oid'])) {
            return [
                'cnt' => in_array((int)$params['oid'], $scopeIDs, true) ? 1 : 0
            ];
        }
        if (false !== strpos($sql, 'AS `oid`')) {
            $out = [];
            foreach ($scopeIDs as $oid) {
                $out[] = ['oid' => $oid];
            }
            return $out;
        }
        // deployPost() asks which of the reachable hosts exist and are not
        // pending: the ids bound to the host filter, each with an image.
        if (false !== strpos($sql, 'FROM `hosts`')) {
            $out = [];
            foreach ($params as $name => $value) {
                if (0 === strpos(ltrim((string)$name, ':'), 'where_0_')) {
                    $out[] = [
                        'hostID' => (int)$value, 'hostName' => 'h' . $value,
                        'hostImage' => 5
                    ];
                }
            }
            return $out;
        }
        // Task type 4: a plain non-imaging type (Hardware inventory).
        if (0 === strpos($sql, 'SELECT `ttID` FROM `taskTypes`')) {
            return [['ttID' => 4]];
        }
        if (false !== strpos($sql, 'FROM `taskTypes`')) {
            return [
                'ttID' => 4, 'ttName' => 'Hardware inventory',
                'ttDescription' => '', 'ttIcon' => 'list',
                'ttKernel' => '', 'ttKernelArgs' => '', 'ttType' => 'fog',
                'ttIsAdvanced' => 0, 'ttIsAccess' => 'both', 'ttInitrd' => ''
            ];
        }
        // The group a query names: its first numeric bound value, else 9.
        $gid = 9;
        $bare = [];
        foreach ($params as $name => $value) {
            $bare[ltrim((string)$name, ':')] = $value;
        }
        foreach (['where_0', 'id', 'where_0_0'] as $key) {
            if (isset($bare[$key]) && is_numeric($bare[$key])) {
                $gid = (int)$bare[$key];
                break;
            }
        }
        if (false !== strpos($sql, 'FROM `groups`')) {
            // A deleted group: the table has no row for it.
            if (in_array($gid, $world['groupMissing'] ?? [], true)) {
                return [];
            }
            $groupRow = function ($id) {
                return [
                    'groupID' => $id, 'groupName' => 'lab' . $id,
                    'groupBuilding' => 0,
                    'groupCreateBy' => '', 'groupDateTime' => '',
                    'groupDesc' => '', 'groupExpectedHosts' => 0,
                    'groupAutoSpeedSplit' => 0,
                    'groupInit' => '', 'groupKernel' => '',
                    'groupKernelArgs' => '', 'groupOrder' => '',
                    'groupPrimaryDisk' => ''
                ];
            };
            // A list query (IN of several ids): one row per id.
            $listed = [];
            foreach ($params as $name => $value) {
                if (0 === strpos(ltrim((string)$name, ':'), 'where_0_')
                    && is_numeric($value)
                ) {
                    $listed[] = $groupRow((int)$value);
                }
            }
            if (count($listed) > 1) {
                return $listed;
            }
            return $groupRow($gid);
        }
        if (false !== strpos($sql, 'FROM `groupMembers`')) {
            $out = [];
            $hosts = $world['groupHostsBy'][$gid] ?? $world['groupHosts'];
            foreach ($hosts as $hostID) {
                $out[] = ['gmHostID' => $hostID, 'gmGroupID' => $gid];
            }
            return $out;
        }
        return null;
    };
}

// --- child mode: Route::create('scheduledtask') -----------------------------

// Route reads its body from php://input, which the CLI does not fill, so the
// create runs in a php-cgi child (as api-bad-request-statuses.test.php does).
// The child prints one marker line and the number of INSERTs it ran.
if (isset($_GET['case'])) {
    FogTestHarness::boot('group-schedule-grant-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $calls = [];
    $world = worldWith((array)json_decode((string)$_GET['world'], true));
    installResponder($db, $world, $calls);
    $user = (new User())->set('id', 3)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic(
        'Authorization',
        '_taskTypes',
        [4 => 'Inventory', 5 => 'Other']
    );
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => ['host.view', 'group.view', 'scheduledtask.create', 'tasktype.4',
            'tasktype.5']]
    );
    $line = 'ALLOWED';
    $call = (string)$_GET['case'];
    $cls = (string)$_GET['cls'];
    $rid = (int)($_GET['id'] ?? 0);
    try {
        Route::asValue(
            function () use ($call, $cls, $rid) {
                if ('create' === $call) {
                    Route::create($cls);
                } elseif ('edit' === $call) {
                    Route::edit($cls, $rid);
                } else {
                    Route::joining($cls);
                }
            }
        );
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    // Every write the call ran, one line each.
    foreach ($calls as $c) {
        if (preg_match('/^(INSERT|UPDATE|DELETE)/', $c[0])) {
            echo 'WRITE ' . substr($c[0], 0, 90) . "\n";
        }
    }
    exit(0);
}

/**
 * The fixture every process starts from, with overrides.
 *
 * Group 9 holds hosts 1 to 4. The site holds the hosts in 'members' and,
 * in this fixture, groups 1, 2, 3, 9 and 10 (a REST body or a join that
 * names them must pass the reference check, which is not what is under
 * test).
 *
 * @param array $over keys to replace
 *
 * @return array
 */
function worldWith(array $over = [])
{
    return $over + [
        'siteCount' => 2,
        'members' => [1, 2],
        'groupHosts' => [1, 2, 3, 4],
        'groupHostsBy' => [],
        'held' => ['printer' => [], 'snapin' => [], 'software' => [],
            'module' => []],
        'heldColumns' => [
            'groupPrinterAssoc' => ['printer', 'gpaPrinterID'],
            'groupSnapinAssoc' => ['snapin', 'gsaSnapinID'],
            'groupSoftwareAssoc' => ['software', 'gswaSoftwareID'],
            'groupModuleAssoc' => ['module', 'gmaModuleID']
        ]
    ];
}

/**
 * Runs one Route call in a php-cgi child.
 *
 * @param string $call   create, edit or joining
 * @param string $cls    the class
 * @param int    $id     the id for an edit
 * @param string $method the request method
 * @param array  $body   the request body
 * @param array  $world  fixture overrides
 *
 * @return array [marker line, list of WRITE lines, raw output]
 */
function restCall($call, $cls, $id, $method, array $body, array $world = [])
{
    $body = json_encode($body);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => http_build_query(
            [
                'case' => $call, 'cls' => $cls, 'id' => $id,
                'world' => json_encode($world)
            ]
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'gsgr-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['SPAWN FAILED', [], ''];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $line = 'NO MARKER';
    $writes = [];
    foreach (preg_split('/\r?\n/', $out) as $row) {
        $row = trim($row);
        if (preg_match('/^(STATUS|ALLOWED|CRASH)/', $row)) {
            $line = $row;
        } elseif (0 === strpos($row, 'WRITE ')) {
            $writes[] = substr($row, 6);
        }
    }
    return [$line, $writes, $out . ' ' . $err];
}

/**
 * The writes in a list whose SQL contains a substring.
 *
 * @param array  $writes restCall()'s write lines
 * @param string $match  a substring
 *
 * @return int how many
 */
function writesMatching(array $writes, $match)
{
    $n = 0;
    // A row of an `INTO `t`` match is written either by INSERT (a new row) or
    // by save()'s UPDATE of the changed columns (a loaded one).
    $alt = null;
    if (preg_match('#INTO (`\w+`)$#', $match, $m)) {
        $alt = 'UPDATE ' . $m[1] . ' SET';
    }
    foreach ($writes as $w) {
        if (false !== strpos($w, $match)
            || (null !== $alt && false !== strpos($w, $alt))
        ) {
            ++$n;
        }
    }
    return $n;
}

/**
 * The HTTP status a restCall() marker line carries, or -1.
 *
 * @param string $line the marker line
 *
 * @return int
 */
function markerStatus($line)
{
    return 1 === preg_match('/^STATUS (\d+)/', $line, $m) ? (int)$m[1] : -1;
}

/**
 * True when a REST child answered 403 with exactly this refusal message.
 *
 * The status alone is not enough: any other gate that answers 403 would
 * pass, and the check would prove nothing about the #2384 refusal.
 *
 * @param string $line the child's marker line
 * @param string $msg  one of the REFUSAL_*_MSG texts
 *
 * @return bool
 */
function refusedWith($line, $msg)
{
    if (1 !== preg_match('/^STATUS (\d+) (.*)$/', $line, $m)) {
        return false;
    }
    $body = json_decode($m[2], true);
    return 403 === (int)$m[1] && is_array($body)
        && isset($body['error']) && $msg === $body['error'];
}

/**
 * True when a REST child refused a scheduled task edit: 403 with the #2384
 * message, for a field other than name or description on a task whose group
 * has a member outside the user's sites.
 *
 * @param string $line the child's marker line
 *
 * @return bool
 */
function refusedTaskEdit($line)
{
    return refusedWith($line, REFUSAL_TASK_MSG);
}

FogTestHarness::boot('group-schedule-grant-refusal');
$db = FogTestHarness::fakeDb();

/** Every statement the fake database saw, with its bound values. */
$calls = [];
/** The fixture the responder reads. */
$world = worldWith();
installResponder($db, $world, $calls);
$db->pdo->countValue = 0;

// The acting user: id 3, no '*', so the boundary applies.
$user = new User();
$user->set('id', 3)->set('name', 'scoped');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
$GLOBALS['currentUser'] = $user;
// Task type 4 is declared, so the registry holds 'tasktype.4' and the user
// may start it.
FogTestHarness::setStatic('Authorization', '_taskTypes', [4 => 'Inventory']);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [3 => ['host.view', 'tasktype.4']]
);

// --- child mode: GroupManagement::deployPost() -----------------------------

// deployPost() answers through jsonSend(), which exits, so it runs in a child
// process. argv[2] is the comma list of host ids the site holds, argv[3] the
// scheduleType. The child prints the status code, the body and the number of
// INSERTs into scheduledTasks at shutdown.
if ('deploy' === ($argv[1] ?? '')) {
    $world['members'] = array_values(array_filter(
        array_map('intval', explode(',', (string)($argv[2] ?? '')))
    ));
    sites(true);
    global $type;
    $type = 4;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $post = [
        'scheduleType' => (string)$argv[3],
        'scheduleSingleTime' => date('Y-m-d H:i', time() + 86400)
    ];
    $_POST = $post;
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $post];
    $page = new GroupManagement();
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $p->setValue($page, carrier([1, 2, 3, 4]));
    register_shutdown_function(function () use (&$calls) {
        $inserts = 0;
        foreach ($calls as $c) {
            if (0 === strpos($c[0], 'INSERT INTO `scheduledTasks`')) {
                ++$inserts;
            }
        }
        echo "\nCODE=" . http_response_code() . "\nINSERTS=" . $inserts . "\n";
    });
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->deployPost();
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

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
 * The statements after a mark whose SQL starts with a prefix.
 *
 * @param int    $from   a mark taken from count($calls)
 * @param string $prefix the start of the SQL
 *
 * @return array a list of [sql, params]
 */
function statementsStarting($from, $prefix)
{
    global $calls;
    $out = [];
    foreach (array_slice($calls, $from) as $c) {
        if (0 === strpos($c[0], $prefix)) {
            $out[] = $c;
        }
    }
    return $out;
}

/**
 * Runs one grant method and reports what it did.
 *
 * @param Group  $group  the group
 * @param string $method addPrinter, addSnapin, addSoftware or addModule
 * @param array  $ids    the ids to grant
 * @param string $table  the grant table
 *
 * @return array [refused message or '', INSERT count, code]
 */
function refusalGrant(Group $group, $method, array $ids, $table)
{
    global $calls;
    $mark = count($calls);
    $refused = '';
    $code = 0;
    try {
        $group->{$method}($ids);
    } catch (\Exception $e) {
        $refused = $e->getMessage();
        $code = $e->getCode();
    }
    return [
        $refused,
        count(statementsStarting($mark, 'INSERT INTO `' . $table . '`')),
        $code
    ];
}

$grants = [
    'addPrinter' => 'groupPrinterAssoc',
    'addSnapin' => 'groupSnapinAssoc',
    'addSoftware' => 'groupSoftwareAssoc',
    'addModule' => 'groupModuleAssoc'
];

$heldKinds = [
    'addPrinter' => 'printer',
    'addSnapin' => 'snapin',
    'addSoftware' => 'software',
    'addModule' => 'module'
];

// --- the helper ------------------------------------------------------------

sites(true);
$world['members'] = [1, 2];
$t->check(
    'a mixed group has members outside the scope',
    carrier([1, 2, 3, 4])->hasMembersOutsideScope()
);
$world['members'] = [1, 2, 3, 4];
$t->check(
    'a group whose members are all in scope has none outside',
    !carrier([1, 2, 3, 4])->hasMembersOutsideScope()
);
$world['members'] = [8, 9];
$t->check(
    'a boundary that holds no member: every member is outside',
    carrier([1, 2])->hasMembersOutsideScope()
);
$t->check(
    'a group with no members has none outside',
    !carrier([])->hasMembersOutsideScope()
);
sites(false);
$t->check(
    'no boundary (null scope) never refuses',
    !carrier([1, 2, 3, 4])->hasMembersOutsideScope()
);

// A duplicate member must not hide a member outside the scope: addHost()
// appends without a dedupe, so [5, 2, 2] is two ids inside a scope of [2]
// and one outside it.
sites(true);
$world['members'] = [2];
$t->check(
    'a duplicate in-scope member does not hide an outside member',
    carrier([5, 2, 2])->hasMembersOutsideScope()
);
$world['members'] = [1, 2];
$t->check(
    'targetHostIDs() lists a duplicate member once',
    [1, 2] === carrier([1, 1, 2])->targetHostIDs()
);
sites(false);
$t->check(
    'targetHostIDs() with no boundary lists a duplicate member once',
    [1, 2] === carrier([1, 1, 2])->targetHostIDs()
);

// --- caller: the four grants -----------------------------------------------

foreach ($grants as $method => $table) {
    sites(true);
    $world['members'] = [1, 2];
    list($msg, $inserts, $code) = refusalGrant(
        carrier([1, 2, 3, 4]),
        $method,
        [5],
        $table
    );
    $t->check(
        "$method on a mixed group is refused (403), nothing written",
        REFUSAL_GROUP_MSG === $msg && 403 === $code && 0 === $inserts
    );

    $world['members'] = [1, 2, 3, 4];
    list($msg, $inserts) = refusalGrant(carrier([1, 2, 3, 4]), $method, [5], $table);
    $t->check(
        "$method when every member is in scope writes the grant",
        '' === $msg && 1 === $inserts
    );

    sites(false);
    list($msg, $inserts) = refusalGrant(carrier([1, 2, 3, 4]), $method, [5], $table);
    $t->check(
        "$method with no boundary writes the grant",
        '' === $msg && 1 === $inserts
    );

    sites(true);
    $world['members'] = [8];
    list($msg, $inserts) = refusalGrant(carrier([]), $method, [5], $table);
    $t->check(
        "$method on an empty group writes the grant",
        '' === $msg && 1 === $inserts
    );

    $world['members'] = [1, 2];
    list($msg, $inserts) = refusalGrant(carrier([1, 2, 3, 4]), $method, [], $table);
    $t->check(
        "$method with an empty list is never refused",
        '' === $msg && 0 === $inserts
    );
    list($msg) = refusalGrant(carrier([1, 2, 3, 4]), $method, [0, ''], $table);
    $t->check(
        "$method with only blank ids is never refused",
        '' === $msg
    );

    // A grant the group already holds adds no reach: re-sending it (the
    // printer tab's "set default" does) passes. A new id is still refused.
    $world['held'][$heldKinds[$method]] = [5];
    list($msg, $inserts) = refusalGrant(
        carrier([1, 2, 3, 4]),
        $method,
        [5],
        $table
    );
    $t->check(
        "$method re-adding a held grant on a mixed group is allowed",
        '' === $msg && 1 === $inserts
    );
    list($msg, $inserts) = refusalGrant(
        carrier([1, 2, 3, 4]),
        $method,
        [5, 6],
        $table
    );
    $t->check(
        "$method with one new id among held ones is refused",
        REFUSAL_GROUP_MSG === $msg && 0 === $inserts
    );
    $world['held'][$heldKinds[$method]] = [];
}

// --- caller: the group power tab -------------------------------------------

/**
 * Runs one POST of the group power tab through the real page method.
 *
 * @param Group $group the group
 * @param array $post  the posted fields
 *
 * @return string the refusal message, or ''
 */
function refusalPowerPost(Group $group, array $post)
{
    // 'GET': the method opens with checkAuthAndCSRF(), which enforces a
    // token only for POST, PUT, PATCH and DELETE. The method reads $_POST and
    // filter_input(), not the verb.
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = $post;
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $post];
    $page = new GroupManagement();
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $p->setValue($page, $group);
    try {
        $page->groupPowermanagementPost();
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
}

$cron = [
    'action' => 'reboot', 'scheduleCronMin' => '0', 'scheduleCronHour' => '2',
    'scheduleCronDOM' => '*', 'scheduleCronMonth' => '*',
    'scheduleCronDOW' => '*'
];

sites(true);
$world['members'] = [1, 2];
$mark = count($calls);
$msg = refusalPowerPost(carrier([1, 2, 3, 4]), ['pmadd' => '1'] + $cron);
$t->check(
    'pmadd on a mixed group is refused, no INSERT into groupPowerManagement',
    REFUSAL_POWER_MSG === $msg
    && [] === statementsStarting($mark, 'INSERT INTO `groupPowerManagement`')
);

$mark = count($calls);
$msg = refusalPowerPost(carrier([1, 2, 3, 4]), ['pmaddod' => '1', 'action' => 'reboot']);
$insert = statementsStarting($mark, 'INSERT INTO `powerManagement`');
$t->check(
    'pmaddod on a mixed group is still allowed, scoped to hosts 1 and 2',
    '' === $msg && 1 === count($insert)
    && isset($insert[0][1]['hostID_0'], $insert[0][1]['hostID_1'])
    && !isset($insert[0][1]['hostID_2'])
);

$mark = count($calls);
$msg = refusalPowerPost(
    carrier([1, 2, 3, 4]),
    ['pmremove' => '1', 'remgrants' => ['4']]
);
$t->check(
    'pmremove on a mixed group is still allowed',
    '' === $msg
);

$world['members'] = [1, 2, 3, 4];
$mark = count($calls);
$msg = refusalPowerPost(carrier([1, 2, 3, 4]), ['pmadd' => '1'] + $cron);
$t->check(
    'pmadd when every member is in scope writes the schedule',
    '' === $msg
    && 1 === count(statementsStarting($mark, 'INSERT INTO `groupPowerManagement`'))
);

sites(false);
$mark = count($calls);
$msg = refusalPowerPost(carrier([1, 2, 3, 4]), ['pmadd' => '1'] + $cron);
$t->check(
    'pmadd with no boundary writes the schedule',
    '' === $msg
    && 1 === count(statementsStarting($mark, 'INSERT INTO `groupPowerManagement`'))
);

// --- caller: GroupManagement::deployPost() ---------------------------------

/**
 * Runs the real deployPost() on a four-member group in a child process.
 *
 * @param string $reachable comma list of the host ids the site holds
 * @param string $kind      the scheduleType: instant or single
 *
 * @return array [HTTP status, decoded body, INSERT scheduledTasks count, raw]
 */
function refusalDeploy($reachable, $kind)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' deploy ' . escapeshellarg($reachable) . ' '
        . escapeshellarg($kind) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    preg_match('/INSERTS=(\d+)/', $out, $ins);
    preg_match('/(\{.*\})/', $out, $json);
    return [
        isset($code[1]) ? (int)$code[1] : -1,
        isset($json[1]) ? json_decode($json[1], true) : null,
        isset($ins[1]) ? (int)$ins[1] : -1,
        $out
    ];
}

list($status, $body, $inserts, $raw) = refusalDeploy('1,2', 'single');
$t->check(
    'deployPost scheduled on a mixed group: 403 + message, no scheduledTasks row',
    403 === $status && isset($body['error'])
    && REFUSAL_TASK_MSG === $body['error'] && 0 === $inserts
);
if (403 !== $status) {
    fwrite(STDERR, "deployPost answered $status: " . substr($raw, 0, 400) . "\n");
}

list($status, $body, $inserts, $raw) = refusalDeploy('1,2,3,4', 'single');
$t->check(
    'deployPost scheduled when every member is in scope writes the task (201)',
    201 === $status && 1 === $inserts
);
if (201 !== $status) {
    fwrite(STDERR, "deployPost answered $status: " . substr($raw, 0, 400) . "\n");
}

// --- caller: Route::create('scheduledtask') --------------------------------

$body = json_encode(
    [
        'name' => 'nightly', 'type' => 'S', 'taskTypeID' => 4,
        'isGroupTask' => 1, 'hostID' => 9, 'isActive' => 1,
        'scheduleTime' => time() + 86400
    ]
);
list($line, $writes, $raw) = restCall(
    'create',
    'scheduledtask',
    0,
    'POST',
    json_decode($body, true)
);
$ok = 1 === preg_match('/^STATUS (\d+) (.*)$/', $line, $m);
$decoded = $ok ? json_decode($m[2], true) : null;
$t->check(
    'POST scheduledtask isGroupTask=1 on a mixed group: 403 + message, no row',
    $ok && 403 === (int)$m[1] && isset($decoded['error'])
    && REFUSAL_TASK_MSG === $decoded['error']
    && 0 === writesMatching($writes, 'INSERT INTO `scheduledTasks`')
);
if (!$ok || 403 !== (int)$m[1]) {
    fwrite(STDERR, "create answered: $line | " . substr($raw, 0, 400) . "\n");
}

// --- caller: Route::edit('scheduledtask') ----------------------------------

// The stored row: an active group task on group 9. Only the edit's own
// fields are posted, as a client would.
$stRow = [
    'stID' => 20, 'stName' => 'nightly', 'stDesc' => '', 'stType' => 'S',
    'stTaskTypeID' => 4, 'stMinute' => '', 'stHour' => '', 'stDOM' => '',
    'stMonth' => '', 'stDOW' => '', 'stIsGroup' => 1, 'stGroupHostID' => 9,
    'stShutDown' => 0, 'stOther1' => '', 'stOther2' => '', 'stOther3' => '',
    'stOther4' => '', 'stOther5' => '', 'stDateTime' => time() + 86400,
    'stActive' => 1, 'stImageID' => null, 'stCancelSnapins' => 0
];
$editTask = function (array $row, array $body) use ($stRow) {
    return restCall(
        'edit',
        'scheduledtask',
        20,
        'PUT',
        $body,
        ['st' => $row + $stRow]
    );
};
list($line, $writes) = $editTask(['stActive' => 1], ['isActive' => 0]);
$t->check(
    'edit: deactivating a group task on a mixed group is refused 403, no row',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(['stActive' => 1], ['name' => 'renamed']);
$t->check(
    'edit: renaming a group task on a mixed group is allowed (row written)',
    1 === writesMatching($writes, 'INTO `scheduledTasks`')
    && 403 !== markerStatus($line)
);
list($line, $writes) = $editTask(['stActive' => 1], ['name' => 'renamed', 'isActive' => 0]);
$t->check(
    'edit: a rename plus an isActive change on a mixed group is refused 403, nothing written',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(['stActive' => 1], ['description' => 'a new description']);
$t->check(
    'edit: describing a group task on a mixed group is allowed (row written)',
    1 === writesMatching($writes, 'INTO `scheduledTasks`')
    && 404 !== markerStatus($line) && 403 !== markerStatus($line)
);
list($line, $writes) = $editTask(['stActive' => 1], ['name' => 'renamed', 'isActive' => 1]);
$t->check(
    'edit: re-sending an unchanged isActive beside a rename is not a change (row written)',
    1 === writesMatching($writes, 'INTO `scheduledTasks`')
    && 404 !== markerStatus($line) && 403 !== markerStatus($line)
);
list($line, $writes) = $editTask(['stActive' => 1], ['taskTypeID' => 5]);
$t->check(
    'edit: changing the task type of an active mixed-group task is refused 403',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(['stActive' => 1], ['shutdown' => 1]);
$t->check(
    'edit: changing a task parameter (shutdown) on a mixed-group task is refused 403',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(
    ['stActive' => 1],
    ['type' => 'C', 'minute' => '5', 'hour' => '3', 'description' => 'd']
);
$t->check(
    'edit: rescheduling a mixed-group task is refused 403, nothing written',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(['stActive' => 0], ['isActive' => 1]);
$t->check(
    'edit: reactivating a group task on a mixed group is refused 403, no row',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(
    ['stIsGroup' => 0, 'stGroupHostID' => 1],
    ['isGroupTask' => 1, 'hostID' => 9]
);
$t->check(
    'edit: turning a host task into a task for a mixed group is refused 403',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = $editTask(
    ['stGroupHostID' => 10],
    ['hostID' => 9]
);
$t->check(
    'edit: pointing a group task at a mixed group is refused 403',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);

// A group that is empty or deleted cannot be shown to be in scope: a bounded
// caller may not reactivate or reschedule its task. An unbound one may.
foreach (
    [
        'an empty group' => ['groupHostsBy' => [9 => []]],
        'a deleted group' => ['groupMissing' => [9]],
    ] as $what => $shape
) {
    foreach (
        [
            'reactivating' => [['stActive' => 0], ['isActive' => 1]],
            'rescheduling' => [['stActive' => 1], ['minute' => '5']],
        ] as $act => $spec
    ) {
        list($line, $writes) = restCall(
            'edit',
            'scheduledtask',
            20,
            'PUT',
            $spec[1],
            ['st' => $spec[0] + $stRow] + $shape
        );
        $t->check(
            "edit: $act a task on $what is refused 403 when bounded, no row",
            refusedTaskEdit($line)
            && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
        );
        list($line, $writes) = restCall(
            'edit',
            'scheduledtask',
            20,
            'PUT',
            $spec[1],
            ['st' => $spec[0] + $stRow, 'siteCount' => 0] + $shape
        );
        $t->check(
            "edit: $act a task on $what is allowed when unbound (row written)",
            1 === writesMatching($writes, 'INTO `scheduledTasks`')
            && 403 !== markerStatus($line)
        );
    }
}

// --- caller: REST PUT /group/{id} ------------------------------------------

/**
 * Whether any write touched a grant or membership table.
 *
 * @param array $writes restCall()'s write lines
 *
 * @return int how many
 */
function groupWrites(array $writes)
{
    return writesMatching($writes, '`groupPrinterAssoc`')
        + writesMatching($writes, '`groupMembers`');
}

list($line, $writes, $raw) = restCall(
    'edit',
    'group',
    9,
    'PUT',
    ['printers' => [5]],
    ['groupHosts' => [1, 2]]
);
$t->check(
    'PUT /group/9 granting a printer on an all-in-scope group writes it',
    403 !== markerStatus($line)
    && 1 <= writesMatching($writes, 'INTO `groupPrinterAssoc`')
);

list($line, $writes) = restCall(
    'edit',
    'group',
    9,
    'PUT',
    ['printers' => [5]],
    ['groupHosts' => [1, 2, 3, 4]]
);
$t->check(
    'PUT /group/9 granting a new printer on a mixed group: 403, nothing written',
    refusedWith($line, REFUSAL_GROUP_MSG) && 0 === groupWrites($writes)
);

// A body that adds a host from outside the user's sites is refused by the
// reference check (404) before any association is applied, so a scoped user
// cannot make a group mixed in the same request as a grant. Pinned: that
// refusal writes nothing.
list($line, $writes) = restCall(
    'edit',
    'group',
    9,
    'PUT',
    ['hosts' => [1, 2, 3], 'printers' => [5]],
    ['groupHosts' => [1, 2]]
);
$t->check(
    'PUT /group/9 adding an outside host and a printer: refused, nothing written',
    404 === markerStatus($line) && 0 === groupWrites($writes)
);

// --- caller: REST PUT /group/join ------------------------------------------

// The body names three groups (1 to 3). Group 1 is all in
// scope, group 2 is mixed. The grant is refused for group 2 and must not
// have been written for group 1 first.
list($line, $writes) = restCall(
    'joining',
    'group',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'printers' => [5]],
    ['groupHosts' => [1, 2], 'groupHostsBy' => [2 => [1, 2, 3, 4]]]
);
$t->check(
    'PUT /group/join refused on the second group leaves the first unchanged',
    refusedWith($line, REFUSAL_GROUP_MSG) && 0 === groupWrites($writes)
);
list($line, $writes) = restCall(
    'joining',
    'group',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'printers' => [5]],
    ['groupHosts' => [1, 2]]
);
$t->check(
    'PUT /group/join with every group in scope grants on all three (control)',
    403 !== markerStatus($line)
    && 3 === writesMatching($writes, 'INTO `groupPrinterAssoc`')
);

// --- caller: REST PUT /scheduledtask/join ----------------------------------

list($line, $writes) = restCall(
    'joining',
    'scheduledtask',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'taskTypeID' => 5],
    ['st' => $stRow]
);
$t->check(
    'PUT /scheduledtask/join changing the task type on a mixed group: 403, none saved',
    refusedTaskEdit($line)
    && 0 === writesMatching($writes, 'INTO `scheduledTasks`')
);
list($line, $writes) = restCall(
    'joining',
    'scheduledtask',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'name' => 'renamed'],
    ['st' => $stRow]
);
$t->check(
    'PUT /scheduledtask/join renaming on a mixed group is allowed',
    403 !== markerStatus($line)
    && 3 === writesMatching($writes, 'INTO `scheduledTasks`')
);

// --- duplicate host ids in a body ------------------------------------------

// The site holds host 2 only. Group 1 holds 5 (outside) and 2; the body adds
// host 2 again, so the in-memory list is [5, 2, 2].
list($line, $writes) = restCall(
    'joining',
    'group',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'hosts' => [2], 'printers' => [6]],
    ['members' => [2], 'groupHosts' => [2], 'groupHostsBy' => [1 => [5, 2]]]
);
$t->check(
    'PUT /group/join re-adding a held host does not hide an outside member',
    refusedWith($line, REFUSAL_GROUP_MSG) && 0 === groupWrites($writes)
);

// Group 9 holds host 5 (outside); the body names host 2 twice.
list($line, $writes) = restCall(
    'edit',
    'group',
    9,
    'PUT',
    ['hosts' => [2, 2], 'printers' => [6]],
    ['members' => [2], 'groupHosts' => [5]]
);
$t->check(
    'PUT /group/9 with a repeated host does not hide an outside member',
    refusedWith($line, REFUSAL_GROUP_MSG) && 0 === groupWrites($writes)
);

// --- caller: REST POST /groupsoftwareassociation ---------------------------

list($line, $writes) = restCall(
    'create',
    'groupsoftwareassociation',
    0,
    'POST',
    ['groupID' => 9, 'softwareID' => 5]
);
$t->check(
    'POST groupsoftwareassociation on a mixed group: 403, no row',
    refusedWith($line, REFUSAL_GROUP_MSG)
    && 0 === writesMatching($writes, 'INTO `groupSoftwareAssoc`')
);
list($line, $writes) = restCall(
    'create',
    'groupsoftwareassociation',
    0,
    'POST',
    ['groupID' => 9, 'softwareID' => 5],
    ['groupHosts' => [1, 2]]
);
$t->check(
    'POST groupsoftwareassociation on an all-in-scope group writes the row',
    403 !== markerStatus($line)
    && 1 === writesMatching($writes, 'INTO `groupSoftwareAssoc`')
);

$t->finish();
