<?php
/**
 * A site-bounded user cannot add a new item to a bundle, or link a bundle to
 * a group, when that reaches a host outside their sites (#2707).
 *
 * A bundle item reaches every member of every group that grants the bundle
 * and every host that grants it, later and with no user, so the write is
 * refused now: Bundle::assertNewItemInScope() and
 * Group::assertNewGrantInScope() throw, code 403, before any write.
 *
 * Rules pinned, each through the real caller with only the database faked:
 *
 *   - Bundle::addItems() refuses a new key when a granting group has a member
 *     outside the user's sites, and when a granting host is outside them,
 *     and writes nothing. It writes when every grantor is in scope, for a
 *     '*' holder, with no boundary, and for a key the bundle already holds;
 *   - Bundle::removeItems() and destroy() are refused the same way;
 *   - unlinking a grantor (DELETE and mass DELETE of groupbundleassociation
 *     and bundleassociation, a PUT or join that re-points groupID or hostID,
 *     Group::removeBundles(), Host::removeBundles()) is judged by the STORED
 *     owner, so the lock cannot be shed by unlinking an outside grantor;
 *   - a granting group outside the group scope locks, even with no member;
 *   - Group::addBundles() refuses a new bundle on a mixed group;
 *   - REST POST /bundleitem, PUT /bundleitem/{id} (a re-point of itemID, of
 *     type, and of bundleID), PUT /bundleitem/join, POST and PUT of
 *     /groupbundleassociation (groupID, bundleID) and PUT
 *     /groupbundleassociation/join answer 403 with a message and write no
 *     row. A join refuses on the second row before the first is saved;
 *   - a state or sequence change on a held item passes;
 *   - POST /bundleassociation naming a host outside the sites is refused by
 *     Route::REFERENCE_SCOPE_FIELDS, and writes no row.
 *
 * The scope is the real one: a user in site 7, answered by the fake database
 * to SiteScope's own queries. $world['members'] is the set of hosts the site
 * holds. The tables a query reads are $world['t'], filtered by the query's
 * own WHERE.
 *
 * Usage: php tests/bundle-grant-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\Bundle;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\Software;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/fake-table-filter.php';

const BUNDLE_REFUSAL_MSG = 'A group or host that grants this bundle is outside '
    . 'your sites. A change to a bundle\'s items reaches every one that '
    . 'grants it, so you cannot change this bundle\'s items or delete it. '
    . 'Ask an administrator.';
const BUNDLE_GROUP_REFUSAL_MSG = 'This group has hosts outside your sites. A '
    . 'printer, snapin, software, module or bundle added to a group reaches '
    . 'every member, so you cannot add one to this group. Ask an '
    . 'administrator.';
const BUNDLE_GROUP_UNLINK_MSG = 'This group has hosts outside your sites. '
    . 'Removing a bundle from it reaches every member, so you cannot remove '
    . 'one from this group. Ask an administrator.';

/**
 * The fixture every process starts from, with overrides.
 *
 * The site holds hosts 1 and 2 and groups 1, 2, 3, 9, 10 (a REST body that
 * names them must pass the reference check, which is not under test).
 * Group 9 holds hosts 1 to 4, so it is mixed; group 1 holds host 1 only.
 * Bundle 4 holds software 5 and snapin 6 and is granted to group 9. Bundle
 * 10 and bundle 11 exist; bundle 10 is granted to group 9, bundle 11 to
 * nobody.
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
        't' => [
            'bundles' => [
                ['bID' => 4, 'bName' => 'four', 'bDescription' => '',
                    'bCreatedBy' => 'x', 'bCreatedTime' => '2026-01-01 00:00:00'],
                ['bID' => 10, 'bName' => 'ten', 'bDescription' => '',
                    'bCreatedBy' => 'x', 'bCreatedTime' => '2026-01-01 00:00:00'],
                ['bID' => 11, 'bName' => 'eleven', 'bDescription' => '',
                    'bCreatedBy' => 'x', 'bCreatedTime' => '2026-01-01 00:00:00']
            ],
            'bundleItems' => [
                ['biID' => 1, 'biBundleID' => 11, 'biType' => 'software',
                    'biItemID' => 5, 'biSequence' => 1, 'biState' => null],
                ['biID' => 2, 'biBundleID' => 4, 'biType' => 'software',
                    'biItemID' => 5, 'biSequence' => 1, 'biState' => 'present'],
                ['biID' => 3, 'biBundleID' => 4, 'biType' => 'snapin',
                    'biItemID' => 6, 'biSequence' => 2, 'biState' => null]
            ],
            'groupBundleAssoc' => [
                ['gbaID' => 1, 'gbaGroupID' => 1, 'gbaBundleID' => 4,
                    'gbaSequence' => 1],
                ['gbaID' => 2, 'gbaGroupID' => 9, 'gbaBundleID' => 4,
                    'gbaSequence' => 1],
                ['gbaID' => 3, 'gbaGroupID' => 9, 'gbaBundleID' => 10,
                    'gbaSequence' => 2],
                // Bundle 12 is granted to group 20: no member, and outside
                // the group scope (an "empty" out-of-scope grantor).
                ['gbaID' => 4, 'gbaGroupID' => 20, 'gbaBundleID' => 12,
                    'gbaSequence' => 1]
            ],
            'bundleAssoc' => [],
            // Snapin 6, unprotected: Snapin::destroy() deletes through
            // Route::deletemass(), which reads the row first (#3158).
            'snapins' => [
                ['sID' => 6, 'sName' => 'six', 'snapinProtect' => 0]
            ],
            // Software 5: its delete goes to Recently Deleted, which locks
            // and copies the row first (#3158, unit 2).
            'software' => [
                ['swID' => 5, 'swName' => 'five', 'swPackage' => 'five']
            ],
            'groupMembers' => [
                ['gmID' => 1, 'gmHostID' => 1, 'gmGroupID' => 1],
                ['gmID' => 2, 'gmHostID' => 1, 'gmGroupID' => 9],
                ['gmID' => 3, 'gmHostID' => 2, 'gmGroupID' => 9],
                ['gmID' => 4, 'gmHostID' => 3, 'gmGroupID' => 9],
                ['gmID' => 5, 'gmHostID' => 4, 'gmGroupID' => 9],
                ['gmID' => 6, 'gmHostID' => 1, 'gmGroupID' => 2],
                ['gmID' => 7, 'gmHostID' => 3, 'gmGroupID' => 2]
            ]
        ]
    ];
}

/**
 * Installs the fake database's responder for one process.
 *
 * @param object $db    the fake database
 * @param array  $world the fixture, read at each query
 * @param array  $calls the statement log, appended to
 *
 * @return void
 */
function installResponder($db, array &$world, array &$calls)
{
    // A listing (getList()) reads through the PDO, which
    // answers rows by the columns it was asked for. Serve the fixture's own
    // rows, in table order, to the table those columns belong to.
    $db->pdo->rowCount = 50;
    $db->pdo->rowFactory = function ($columns, $n) use (&$world) {
        if ($n > 50) {
            return null;
        }
        // selectedColumns() leaves the last name's closing quote and the
        // newline before FROM on it.
        $columns = array_values(array_unique(array_map(
            function ($col) {
                return trim($col, "` \n");
            },
            $columns
        )));
        foreach ($world['t'] as $rows) {
            if (!isset($rows[0])
                || count(array_diff($columns, array_keys($rows[0]))) > 0
            ) {
                continue;
            }
            if (!isset($rows[$n - 1])) {
                return null;
            }
            $out = [];
            foreach ($columns as $col) {
                $out[$col] = $rows[$n - 1][$col];
            }
            return $out;
        }
        return FogFakePdo::defaultRow($columns, $n);
    };
    $db->responder = function ($sql, $params) use (&$calls, &$world) {
        $calls[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
        $bare = [];
        foreach ($params as $name => $value) {
            $bare[ltrim((string)$name, ':')] = $value;
        }
        if (0 === strpos($sql, 'SELECT `pID` FROM `printers`')) {
            return in_array((int)($bare['id'] ?? 0), [3, 5], true)
                ? ['pID' => (int)$bare['id']]
                : [];
        }
        // A bulk update's row query: the fixture rows with an id it names.
        // The site clause is not applied, so the per-row refusals are what
        // these cases test.
        foreach ($world['t'] as $table => $rows) {
            $column = isset($rows[0]) ? array_key_first($rows[0]) : '';
            $asked = fogFakeJoinIds($sql, $params, $table, $column);
            if (null === $asked) {
                continue;
            }
            $out = [];
            foreach ($rows as $row) {
                if (in_array((int)$row[$column], $asked, true)) {
                    $out[] = [$column => $row[$column]];
                }
            }
            return $out;
        }
        // The scope: SiteScope's own queries.
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => (int)$world['siteCount']];
        }
        if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
            return [['siteID' => 7]];
        }
        if (false !== strpos($sql, 'siteGroupMembers')
            || false !== strpos($sql, 'siteHostMembers')
        ) {
            $scopeIDs = false !== strpos($sql, 'siteGroupMembers')
                ? ($world['groupScope'] ?? [1, 2, 3, 9, 10])
                : $world['members'];
            if (isset($bare['oid'])) {
                return [
                    'cnt' => in_array((int)$bare['oid'], $scopeIDs, true)
                        ? 1 : 0
                ];
            }
            $out = [];
            foreach ($scopeIDs as $oid) {
                $out[] = ['oid' => $oid];
            }
            return $out;
        }
        // The groups a query loads: one row per id.
        if (false !== strpos($sql, 'FROM `groups`')) {
            $ids = [];
            foreach ($bare as $name => $value) {
                if (is_numeric($value)
                    && (0 === strpos($name, 'where_0') || 'id' === $name)
                ) {
                    $ids[] = (int)$value;
                }
            }
            $ids = $ids ?: [9];
            // A group delete goes to Recently Deleted (#3158, unit 3). Its
            // locking read wants a list of rows, even for one id.
            $locking = false !== strpos($sql, 'FOR UPDATE');
            $out = [];
            foreach ($ids as $id) {
                $out[] = [
                    'groupID' => $id, 'groupName' => 'lab' . $id,
                    'groupBuilding' => 0, 'groupCreateBy' => '',
                    'groupDateTime' => '', 'groupDesc' => '',
                    'groupExpectedHosts' => 0, 'groupAutoSpeedSplit' => 0,
                    'groupInit' => '', 'groupKernel' => '',
                    'groupKernelArgs' => '', 'groupOrder' => '',
                    'groupPrimaryDisk' => ''
                ];
            }
            return count($out) > 1 || $locking ? $out : $out[0];
        }
        // A table of the fixture: the rows its own WHERE keeps.
        if (0 === strpos(ltrim($sql), 'SELECT')
            && preg_match('/FROM `(\w+)`/', $sql, $tm)
            && isset($world['t'][$tm[1]])
        ) {
            $rows = fakeTableFilter($world['t'][$tm[1]], $sql, $bare);
            // An entity load (`t`.*) reads one row; a list reads them all.
            if (false !== strpos($sql, '`.* FROM')) {
                return count($rows) ? $rows[0] : null;
            }
            return $rows;
        }
        return null;
    };
}

// --- child mode: one Route call --------------------------------------------

// Route reads its body from php://input, which the CLI does not fill, so the
// call runs in a php-cgi child (as group-schedule-grant-refusal does). The
// child prints one marker line and every write the call ran.
if (isset($_GET['case'])) {
    FogTestHarness::boot('bundle-grant-scope-child');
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
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => $world['perms'] ?? ['host.view', 'group.view', 'bundle.view',
            'bundle.create', 'bundle.edit']]
    );
    $line = 'ALLOWED';
    $call = (string)$_GET['case'];
    $cls = (string)$_GET['cls'];
    $rid = (int)($_GET['id'] ?? 0);
    try {
        \FOG\Router\Route::asValue(
            function () use ($call, $cls, $rid) {
                if ('create' === $call) {
                    \FOG\Router\Route::create($cls);
                } elseif ('edit' === $call) {
                    \FOG\Router\Route::edit($cls, $rid);
                } elseif ('delete' === $call) {
                    \FOG\Router\Route::delete($cls, $rid);
                } elseif ('deletemass' === $call) {
                    \FOG\Router\Route::deletemass($cls);
                } else {
                    \FOG\Router\Route::joining($cls);
                }
            }
        );
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    foreach ($calls as $c) {
        if (preg_match('/^(INSERT|UPDATE|DELETE)/', $c[0])) {
            echo 'WRITE ' . substr($c[0], 0, 90) . "\n";
        }
    }
    exit(0);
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
    // deadlocks once the child's warnings fill the stderr pipe, and under
    // pipe-user-pages-soft pressure a new pipe holds only 4 KB.
    $errFile = tempnam(sys_get_temp_dir(), 'bgs-err-');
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
 * How many writes touch a table: an INSERT INTO it, or save()'s UPDATE.
 *
 * @param array  $writes restCall()'s write lines
 * @param string $table  the table name
 *
 * @return int
 */
function writesTo(array $writes, $table)
{
    $n = 0;
    foreach ($writes as $w) {
        if (false !== strpos($w, 'INTO `' . $table . '`')
            || false !== strpos($w, 'UPDATE `' . $table . '`')
        ) {
            ++$n;
        }
    }
    return $n;
}

/**
 * How many DELETE statements a REST child ran against a table.
 *
 * @param array  $writes restCall()'s write lines
 * @param string $table  the table name
 *
 * @return int
 */
function deletesFrom(array $writes, $table)
{
    $n = 0;
    foreach ($writes as $w) {
        if (0 === strpos($w, 'DELETE FROM `' . $table . '`')) {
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
 * @param string $line the child's marker line
 * @param string $msg  the refusal text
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
 * True when a REST child answered this status with exactly this message.
 *
 * @param string $line   the child's marker line
 * @param int    $status the HTTP status
 * @param string $msg    the message text
 *
 * @return bool
 */
function refusedStatus($line, $status, $msg)
{
    if (1 !== preg_match('/^STATUS (\d+) (.*)$/', $line, $m)) {
        return false;
    }
    $body = json_decode($m[2], true);
    return $status === (int)$m[1] && is_array($body)
        && isset($body['error']) && $msg === $body['error'];
}

const WHOLE_ID_MSG = 'A referenced id must be a whole number.';
const REFERENCE_MSG = 'A referenced object does not exist.';

FogTestHarness::boot('bundle-grant-scope');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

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
FogTestHarness::setStatic('Authorization', '_registry', null);

/**
 * Sets the acting user's permissions.
 *
 * @param array $perms the permission names
 *
 * @return void
 */
function perms(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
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
 * Runs one model call and reports what it did.
 *
 * @param callable $fn    the call
 * @param string   $table the table whose INSERTs are counted
 *
 * @return array [refusal message or '', code, INSERT count]
 */
function modelCall(callable $fn, $table)
{
    global $calls;
    $mark = count($calls);
    $msg = '';
    $code = 0;
    try {
        $fn();
    } catch (\Exception $e) {
        $msg = $e->getMessage();
        $code = $e->getCode();
    }
    $inserts = 0;
    foreach (array_slice($calls, $mark) as $c) {
        if (0 === strpos($c[0], 'INSERT INTO `' . $table . '`')) {
            ++$inserts;
        }
    }
    return [$msg, $code, $inserts];
}

/**
 * Counts the statements after a mark whose SQL starts with a prefix.
 *
 * @param int    $from   a mark taken from count($calls)
 * @param string $prefix the start of the SQL
 *
 * @return int
 */
function statementCount($from, $prefix)
{
    global $calls;
    $n = 0;
    foreach (array_slice($calls, $from) as $c) {
        if (0 === strpos($c[0], $prefix)) {
            ++$n;
        }
    }
    return $n;
}

perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);

// --- page path: Bundle::addItems() -----------------------------------------

sites(true);
// (i) bundle 4 is granted to group 9, which holds hosts 3 and 4 outside.
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [7]);
    },
    'bundleItems'
);
$t->check(
    'addItems of a new key on a bundle granted to a mixed group: 403, no row',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code && 0 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [5, 7]);
    },
    'bundleItems'
);
$t->check(
    'one new key among held ones still refuses the whole add',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code && 0 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [5]);
    },
    'bundleItems'
);
$t->check(
    'addItems of a key the bundle already holds passes',
    '' === $msg && 1 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('printer', [5]);
    },
    'bundleItems'
);
$t->check(
    'the same item id under another type is a new key: refused',
    BUNDLE_REFUSAL_MSG === $msg && 0 === $ins
);
$mark = count($calls);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->removeItems('snapin', [6]);
    },
    'bundleItems'
);
$t->check(
    'removeItems on a bundle granted to a mixed group: 403, nothing deleted',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code
    && 0 === statementCount($mark, 'DELETE FROM')
);
// Bundle 11 has no grantor.
$mark = count($calls);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 11)->removeItems('software', [5]);
    },
    'bundleItems'
);
$t->check(
    'removeItems on a bundle nobody grants is allowed',
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `bundleItems`')
);
$mark = count($calls);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->destroy();
    },
    'bundleItems'
);
$t->check(
    'destroy of a bundle granted to a mixed group: 403, nothing deleted',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code
    && 0 === statementCount($mark, 'DELETE FROM')
);
// A name or description edit never reaches the check.
$mark = count($calls);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->set('name', 'renamed')
            ->set('description', 'd')->save();
    },
    'bundleItems'
);
$t->check(
    'a name and description edit on that bundle is allowed',
    '' === $msg && 1 <= statementCount($mark, 'INSERT INTO `bundles`')
);

// The group's members are all in the site.
$world['members'] = [1, 2, 3, 4];
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [7]);
    },
    'bundleItems'
);
$t->check(
    'addItems with every granting group member in scope writes the row',
    '' === $msg && 1 === $ins
);

// (ii) a host grants bundle 11, and the host is outside the site.
$world['members'] = [1, 2];
$world['t']['bundleAssoc'] = [
    ['baID' => 1, 'baHostID' => 3, 'baBundleID' => 11, 'baSequence' => 1]
];
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 11)->addItems('software', [7]);
    },
    'bundleItems'
);
$t->check(
    'addItems on a bundle granted to a host outside the site: 403, no row',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code && 0 === $ins
);
$world['members'] = [1, 2, 3];
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 11)->addItems('software', [7]);
    },
    'bundleItems'
);
$t->check(
    'addItems on a bundle granted to a host in the site writes the row',
    '' === $msg && 1 === $ins
);
$world['members'] = [1, 2];

// A '*' holder is never bounded; a user with no boundary neither.
perms(['*']);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 11)->addItems('software', [8]);
    },
    'bundleItems'
);
$t->check(
    "a '*' holder adds to a bundle granted to a host outside the site",
    '' === $msg && 1 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [8]);
    },
    'bundleItems'
);
$t->check(
    "a '*' holder adds to a bundle granted to a mixed group",
    '' === $msg && 1 === $ins
);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->removeItems('snapin', [6]);
    },
    'bundleItems'
);
$t->check(
    "a '*' holder removes an item of a bundle granted to a mixed group",
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `bundleItems`')
);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->destroy();
    },
    'bundleItems'
);
$t->check(
    "a '*' holder deletes a bundle granted to a mixed group",
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `bundles`')
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);
$world['t']['bundleAssoc'] = [];
sites(false);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', [8]);
    },
    'bundleItems'
);
$t->check(
    'with no site boundary a mixed group does not refuse',
    '' === $msg && 1 === $ins
);
sites(true);

// The new row is numbered after the held ones, and a held row is not
// renumbered: the sweep updates only the rows at sequence 0.
$world['t']['bundleItems'][] = [
    'biID' => 9, 'biBundleID' => 4, 'biType' => 'printer', 'biItemID' => 3,
    'biSequence' => 0, 'biState' => null
];
$mark = count($calls);
$world['members'] = [1, 2, 3, 4];
(new Bundle())->set('id', 4)->addItems('printer', [3]);
$updates = [];
foreach (array_slice($calls, $mark) as $c) {
    if (0 === strpos($c[0], 'UPDATE `bundleItems` SET')) {
        $updates[] = $c[1];
    }
}
$t->check(
    'the sweep numbers only the new row, after the highest held sequence',
    1 === count($updates)
    && 3 === (int)($updates[0]['update_sequence'] ?? 0)
    && 'printer' === ($updates[0]['type'] ?? '')
);
array_pop($world['t']['bundleItems']);
$world['members'] = [1, 2];

// --- page path: Group::addBundles() ----------------------------------------

list($msg, $code, $ins) = modelCall(
    function () {
        (new Group())->set('id', 9)->addBundles([11]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::addBundles of a new bundle on a mixed group: 403, no row',
    BUNDLE_GROUP_REFUSAL_MSG === $msg && 403 === $code && 0 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Group())->set('id', 9)->addBundles([4]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::addBundles of a bundle the group holds passes',
    '' === $msg && 1 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Group())->set('id', 1)->addBundles([11]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::addBundles of a new bundle on an in-scope group writes the row',
    '' === $msg && 1 === $ins
);

// --- REST: POST /bundleitem ------------------------------------------------

list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => 4, 'type' => 'software', 'itemID' => 7]
);
$t->check(
    'POST bundleitem on a bundle granted to a mixed group: 403, no row',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => 4, 'type' => 'software', 'itemID' => 7],
    ['members' => [1, 2, 3, 4]]
);
$t->check(
    'POST bundleitem with every grantor in scope writes the row (control)',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => 11, 'type' => 'software', 'itemID' => 7],
    [
        't' => ['bundleAssoc' => [
            ['baID' => 1, 'baHostID' => 3, 'baBundleID' => 11,
                'baSequence' => 1]
        ]] + worldWith()['t']
    ]
);
$t->check(
    'POST bundleitem on a bundle granted to a host outside the site: 403',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);

// --- REST: PUT /bundleitem/{id} --------------------------------------------

// Row 2 is (bundle 4, software 5, present); bundle 4 is granted to group 9.
foreach (
    [
        'a re-point of itemID' => ['itemID' => 8],
        'a re-point of type' => ['type' => 'printer'],
        'a re-point of bundleID' => ['bundleID' => 10]
    ] as $what => $body
) {
    list($line, $writes) = restCall('edit', 'bundleitem', 2, 'PUT', $body);
    $t->check(
        "PUT bundleitem: $what is a new item: 403, row unchanged",
        refusedWith($line, BUNDLE_REFUSAL_MSG)
        && 0 === writesTo($writes, 'bundleItems')
    );
}
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    2,
    'PUT',
    ['state' => 'absent', 'sequence' => 4]
);
$t->check(
    'PUT bundleitem: a state and sequence change on a held item is refused',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    1,
    'PUT',
    ['state' => 'absent', 'sequence' => 4]
);
$t->check(
    'PUT bundleitem: a state and sequence change on a bundle nobody grants passes',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    2,
    'PUT',
    ['state' => 'absent'],
    ['members' => [1, 2, 3, 4]]
);
$t->check(
    'PUT bundleitem: a state change with every grantor in scope passes',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    2,
    'PUT',
    ['state' => 'absent'],
    ['perms' => ['*']]
);
$t->check(
    "PUT bundleitem: a '*' holder changes a state on any bundle",
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleItems')
);

// --- REST: DELETE bundleitem/{id}, bundleitem mass, bundle/{id}, bundle mass -

// Row 3 is (bundle 4, snapin 6); bundle 4 is granted to group 9.
list($line, $writes) = restCall('delete', 'bundleitem', 3, 'DELETE', []);
$t->check(
    'DELETE bundleitem/{id} on a bundle with an outside grantor: 403, no delete',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall('delete', 'bundleitem', 1, 'DELETE', []);
$t->check(
    'DELETE bundleitem/{id} on a bundle nobody grants deletes the row',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'delete',
    'bundleitem',
    3,
    'DELETE',
    [],
    ['members' => [1, 2, 3, 4]]
);
$t->check(
    'DELETE bundleitem/{id} with every grantor in scope deletes the row',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'delete',
    'bundleitem',
    3,
    'DELETE',
    [],
    ['perms' => ['*']]
);
$t->check(
    "DELETE bundleitem/{id}: a '*' holder deletes the row",
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'deletemass',
    'bundleitem',
    0,
    'DELETE',
    ['bundleID' => 4]
);
$t->check(
    'deletemass(bundleitem) on a shared bundle is not judged (in-process)',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'deletemass',
    'bundleitem',
    0,
    'DELETE',
    ['bundleID' => 11]
);
$t->check(
    'mass DELETE bundleitem on a bundle nobody grants deletes (control)',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall('delete', 'bundle', 4, 'DELETE', []);
$t->check(
    'DELETE bundle/{id} with an outside grantor: 403, nothing deleted',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === deletesFrom($writes, 'bundleItems')
    && 0 === deletesFrom($writes, 'bundles')
    && 0 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall('delete', 'bundle', 11, 'DELETE', []);
$t->check(
    'DELETE bundle/{id} on a bundle nobody grants deletes it (control)',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundles')
);
list($line, $writes) = restCall(
    'delete',
    'bundle',
    4,
    'DELETE',
    [],
    ['perms' => ['*']]
);
$t->check(
    "DELETE bundle/{id}: a '*' holder deletes it",
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundles')
);
list($line, $writes) = restCall(
    'deletemass',
    'bundle',
    0,
    'DELETE',
    ['id' => 4]
);
$t->check(
    'mass DELETE bundle with an outside grantor: 403, nothing deleted',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === deletesFrom($writes, 'bundles')
    && 0 === deletesFrom($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    2,
    'PUT',
    ['itemID' => 8],
    ['members' => [1, 2, 3, 4]]
);
$t->check(
    'PUT bundleitem: a re-point with every grantor in scope writes (control)',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleItems')
);

// --- REST: PUT /bundleitem/join --------------------------------------------

// Row 1 sits in bundle 11 (no grantor), row 2 in bundle 4 (mixed group).
// Only the second row is refused, and the first must not be saved.
list($line, $writes) = restCall(
    'joining',
    'bundleitem',
    0,
    'PUT',
    ['ids' => [1, 2], 'itemID' => 9]
);
$t->check(
    'PUT bundleitem/join refused on the second row: neither is saved',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'joining',
    'bundleitem',
    0,
    'PUT',
    ['ids' => [1, 2], 'sequence' => 5]
);
$t->check(
    'PUT bundleitem/join of a sequence on a mixed bundle: refused, neither saved',
    refusedWith($line, BUNDLE_REFUSAL_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'joining',
    'bundleitem',
    0,
    'PUT',
    ['ids' => [1, 2], 'sequence' => 5],
    ['members' => [1, 2, 3, 4]]
);
$t->check(
    'PUT bundleitem/join of a sequence with every grantor in scope saves both (control)',
    403 !== markerStatus($line) && 2 === writesTo($writes, 'bundleItems')
);

// --- REST: /groupbundleassociation -----------------------------------------

list($line, $writes) = restCall(
    'create',
    'groupbundleassociation',
    0,
    'POST',
    ['groupID' => 9, 'bundleID' => 11]
);
$t->check(
    'POST groupbundleassociation on a mixed group: 403, no row',
    refusedWith($line, BUNDLE_GROUP_REFUSAL_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'create',
    'groupbundleassociation',
    0,
    'POST',
    ['groupID' => 1, 'bundleID' => 11]
);
$t->check(
    'POST groupbundleassociation on an in-scope group writes the row',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'groupBundleAssoc')
);
// Row 1 is (group 1, bundle 4); row 2 is (group 9, bundle 4).
list($line, $writes) = restCall(
    'edit',
    'groupbundleassociation',
    1,
    'PUT',
    ['groupID' => 2]
);
$t->check(
    'PUT groupbundleassociation: re-pointing groupID to a mixed group: 403',
    refusedWith($line, BUNDLE_GROUP_REFUSAL_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'groupbundleassociation',
    2,
    'PUT',
    ['bundleID' => 11]
);
$t->check(
    'PUT groupbundleassociation: re-pointing bundleID on a mixed group: 403',
    refusedWith($line, BUNDLE_GROUP_UNLINK_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'groupbundleassociation',
    2,
    'PUT',
    ['sequence' => 6]
);
$t->check(
    'PUT groupbundleassociation: a sequence change on a held grant passes',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'joining',
    'groupbundleassociation',
    0,
    'PUT',
    ['ids' => [1, 2], 'bundleID' => 11]
);
$t->check(
    'PUT groupbundleassociation/join refused on the second row: none saved',
    refusedWith($line, BUNDLE_GROUP_UNLINK_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'joining',
    'groupbundleassociation',
    0,
    'PUT',
    ['ids' => [1, 2], 'sequence' => 7]
);
$t->check(
    'PUT groupbundleassociation/join of a sequence saves both (control)',
    403 !== markerStatus($line) && 2 === writesTo($writes, 'groupBundleAssoc')
);

// --- REST: POST /bundleassociation (REFERENCE_SCOPE_FIELDS) ----------------

list($line, $writes) = restCall(
    'create',
    'bundleassociation',
    0,
    'POST',
    ['hostID' => 3, 'bundleID' => 4]
);
$t->check(
    'POST bundleassociation naming a host outside the site: refused, no row',
    // 404, not 403: REFERENCE_SCOPE_FIELDS hides an object the user may not
    // open, as it does for every other reference field.
    404 === markerStatus($line)
    && false !== strpos($line, 'A referenced object does not exist.')
    && 0 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'create',
    'bundleassociation',
    0,
    'POST',
    ['hostID' => 1, 'bundleID' => 4]
);
$t->check(
    'POST bundleassociation naming a host in the site writes the row',
    // The status is the reload of the new row, which the fixture does not
    // hold; what is pinned is that nothing refused the write.
    403 !== markerStatus($line) && 1 === writesTo($writes, 'bundleAssoc')
);

// --- S1: a bounded caller sends whole-number ids only ----------------------

// Bundle 4 holds software 5 and is granted to a mixed group. "5.6" would be
// checked as held item 5 and stored by MySQL as 6.
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', ['5.6']);
    },
    'bundleItems'
);
$t->check(
    'addItems of "5.6" for a bounded caller: 400, no row',
    WHOLE_ID_MSG === $msg && 400 === $code && 0 === $ins
);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->assertNewItemInScope('software', '5.6');
    },
    'bundleItems'
);
$t->check(
    'assertNewItemInScope of "5.6" for a bounded caller: 400',
    WHOLE_ID_MSG === $msg && 400 === $code
);
perms(['*']);
list($msg, $code, $ins) = modelCall(
    function () {
        (new Bundle())->set('id', 4)->addItems('software', ['5.6']);
    },
    'bundleItems'
);
$t->check(
    "addItems of \"5.6\" for a '*' holder keeps today's behavior",
    '' === $msg && 1 === $ins
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);

list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => 4, 'type' => 'software', 'itemID' => '5.6']
);
$t->check(
    'POST bundleitem itemID "5.6" (held 5) for a bounded caller: 400, no row',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => '0.6', 'type' => 'software', 'itemID' => 7]
);
$t->check(
    'POST bundleitem bundleID "0.6" for a bounded caller: 400, no row',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'create',
    'bundleitem',
    0,
    'POST',
    ['bundleID' => 4, 'type' => 'software', 'itemID' => '5.6'],
    ['perms' => ['*']]
);
// Today's behavior for a caller with no bound: the ORM's own save() refuses a
// required *ID that is not an integer (500), so no row is written and the 400
// is not sent.
$t->check(
    "POST bundleitem itemID \"5.6\" for a '*' holder keeps today's behavior",
    500 === markerStatus($line) && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'edit',
    'bundleitem',
    2,
    'PUT',
    ['itemID' => '5.6']
);
$t->check(
    'PUT bundleitem itemID "5.6" for a bounded caller: 400, row unchanged',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'joining',
    'bundleitem',
    0,
    'PUT',
    ['ids' => [1, 2], 'itemID' => '5.6']
);
$t->check(
    'PUT bundleitem/join itemID "5.6" for a bounded caller: 400, none saved',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'bundleItems')
);
list($line, $writes) = restCall(
    'create',
    'groupbundleassociation',
    0,
    'POST',
    ['groupID' => 1, 'bundleID' => '2.5']
);
$t->check(
    'POST groupbundleassociation bundleID "2.5" for a bounded caller: 400',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'create',
    'groupbundleassociation',
    0,
    'POST',
    ['groupID' => 1, 'bundleID' => '2.5'],
    ['perms' => ['*']]
);
// The scope rule does not refuse it: save() does, and the API answers that as
// a bad reference (#3392).
$t->check(
    "POST groupbundleassociation bundleID \"2.5\" for a '*' holder: no whole-number refusal",
    400 === markerStatus($line)
    && !refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'joining',
    'groupbundleassociation',
    0,
    'PUT',
    ['ids' => [1, 2], 'bundleID' => '2.5']
);
$t->check(
    'PUT groupbundleassociation/join bundleID "2.5" for a bounded caller: 400',
    refusedStatus($line, 400, WHOLE_ID_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);

// --- S2: a bundle grant on a host outside the sites -------------------------

// Row 1 grants bundle 4 to host 3 (outside the site); row 2 grants bundle 4
// to host 1 (inside). Only the bundle changes: hostID is unchanged, so the
// host reference check skips it.
$assocWorld = [
    't' => [
        'bundleAssoc' => [
            ['baID' => 1, 'baHostID' => 3, 'baBundleID' => 4,
                'baSequence' => 1],
            ['baID' => 2, 'baHostID' => 1, 'baBundleID' => 4,
                'baSequence' => 1]
        ]
    ] + worldWith()['t']
];
// #2722: both bundle join classes refuse a non-whole owner or bundle id with
// a 400 and write nothing. bundleassociation gets it from GRANT_CLASS_FIELDS
// (_assertGrantIdsWhole); groupbundleassociation already answered 400 from
// Bundle::assertWholeIds() and the group reference check, and this pins it.
foreach ([
    ['groupbundleassociation', 'groupID', 'groupBundleAssoc', []],
    ['bundleassociation', 'hostID', 'bundleAssoc', $assocWorld]
] as list($cls, $ownerField, $table, $world)) {
    foreach (['bundleID', $ownerField] as $field) {
        $post = ['groupID' => 1, 'hostID' => 1, 'bundleID' => 4];
        $post[$field] = '5.6';
        list($line, $writes) = restCall(
            'create',
            $cls,
            0,
            'POST',
            $post,
            $world
        );
        $t->check(
            "POST $cls {{$field}: \"5.6\"}: 400, no row",
            refusedStatus($line, 400, WHOLE_ID_MSG)
            && 0 === writesTo($writes, $table)
        );
        list($line, $writes) = restCall(
            'edit',
            $cls,
            1,
            'PUT',
            [$field => '5.6'],
            $world
        );
        $t->check(
            "PUT $cls/1 {{$field}: \"5.6\"}: 400, no row",
            refusedStatus($line, 400, WHOLE_ID_MSG)
            && 0 === writesTo($writes, $table)
        );
    }
}
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    1,
    'PUT',
    ['bundleID' => 11],
    $assocWorld
);
$t->check(
    'PUT bundleassociation re-pointing bundleID on an out-of-site host: 404',
    refusedStatus($line, 404, REFERENCE_MSG)
    && 0 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'joining',
    'bundleassociation',
    0,
    'PUT',
    ['ids' => [1, 2], 'bundleID' => 11],
    $assocWorld
);
$t->check(
    'PUT bundleassociation/join on an out-of-site host row: 404, none saved',
    refusedStatus($line, 404, REFERENCE_MSG)
    && 0 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    2,
    'PUT',
    ['bundleID' => 11],
    $assocWorld
);
$t->check(
    'PUT bundleassociation re-pointing bundleID on an in-site host passes',
    404 !== markerStatus($line) && 1 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    1,
    'PUT',
    ['bundleID' => 11],
    ['perms' => ['*']] + $assocWorld
);
$t->check(
    "PUT bundleassociation re-pointing bundleID for a '*' holder passes",
    404 !== markerStatus($line) && 1 === writesTo($writes, 'bundleAssoc')
);

// A software or snapin destroy() deletes bundle items through the cascade
// map of its deletemass(). Bundle 4 is shared with a mixed group; the caller's own
// delete permission governs, so every row must still go (no partial delete).
perms(['software.view', 'software.delete', 'snapin.view', 'snapin.delete']);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Software())->set('id', 5)->destroy();
    },
    'bundleItems'
);
$t->check(
    'Software::destroy of an item in a shared bundle deletes fully (' . $msg . ')',
    '' === $msg
    && 1 <= statementCount($mark, 'DELETE FROM `softwareAssoc`')
    && 1 <= statementCount($mark, 'DELETE FROM `bundleItems`')
);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Snapin())->set('id', 6)->destroy();
    },
    'bundleItems'
);
$t->check(
    'Snapin::destroy of an item in a shared bundle deletes fully',
    '' === $msg
    && 1 <= statementCount($mark, 'DELETE FROM `snapinAssoc`')
    && 1 <= statementCount($mark, 'DELETE FROM `bundleItems`')
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);

// --- S3: Bundle::hasGrantorsOutsideScope() ----------------------------------

sites(true);
$world['members'] = [1, 2];
$t->check(
    'hasGrantorsOutsideScope: a group with outside members: true',
    true === (new Bundle())->set('id', 4)->hasGrantorsOutsideScope()
);
$t->check(
    'hasGrantorsOutsideScope: a bundle nobody grants: false',
    false === (new Bundle())->set('id', 11)->hasGrantorsOutsideScope()
);
$world['t']['bundleAssoc'] = [
    ['baID' => 1, 'baHostID' => 3, 'baBundleID' => 11, 'baSequence' => 1]
];
$t->check(
    'hasGrantorsOutsideScope: a granting host outside the sites: true',
    true === (new Bundle())->set('id', 11)->hasGrantorsOutsideScope()
);
$world['members'] = [1, 2, 3, 4];
$t->check(
    'hasGrantorsOutsideScope: every grantor in scope: false',
    false === (new Bundle())->set('id', 4)->hasGrantorsOutsideScope()
    && false === (new Bundle())->set('id', 11)->hasGrantorsOutsideScope()
);
$world['members'] = [1, 2];
perms(['*']);
$t->check(
    "hasGrantorsOutsideScope: a '*' holder: false",
    false === (new Bundle())->set('id', 4)->hasGrantorsOutsideScope()
    && false === (new Bundle())->set('id', 11)->hasGrantorsOutsideScope()
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);
sites(false);
$t->check(
    'hasGrantorsOutsideScope: no site boundary: false',
    false === (new Bundle())->set('id', 4)->hasGrantorsOutsideScope()
);
$world['t']['bundleAssoc'] = [];
sites(true);

// --- S4: unlinking a grantor is judged by the STORED owner -------------------

// Unlinking an out-of-scope grantor would defeat the bundle lock (unlink the
// other site, then edit). Row 2 of groupBundleAssoc is (group 9, bundle 4):
// group 9 holds hosts 3 and 4 outside the site. Row 1 is (group 1, bundle 4):
// group 1 holds host 1 only.
list($line, $writes) = restCall('delete', 'groupbundleassociation', 2, 'DELETE', []);
$t->check(
    'DELETE groupbundleassociation/{id} of a mixed group: 403, no row deleted',
    refusedWith($line, BUNDLE_GROUP_UNLINK_MSG)
    && 0 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall('delete', 'groupbundleassociation', 1, 'DELETE', []);
$t->check(
    'DELETE groupbundleassociation/{id} of an in-scope group deletes the row',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'delete',
    'groupbundleassociation',
    1,
    'DELETE',
    [],
    ['groupScope' => [2, 3, 9, 10]]
);
$t->check(
    'DELETE groupbundleassociation/{id} of a group outside the group scope: 404',
    // The class's own not-found body: a hidden row reads as a missing one.
    refusedStatus($line, 404, 'No such groupbundleassociation.')
    && 0 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'delete',
    'groupbundleassociation',
    2,
    'DELETE',
    [],
    ['perms' => ['*']]
);
$t->check(
    "DELETE groupbundleassociation/{id}: a '*' holder deletes any row",
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'deletemass',
    'groupbundleassociation',
    0,
    'DELETE',
    ['bundleID' => 4]
);
$t->check(
    'deletemass(groupbundleassociation) on a mixed group is not judged (in-process)',
    403 !== markerStatus($line) && 1 <= deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'deletemass',
    'groupbundleassociation',
    0,
    'DELETE',
    ['groupID' => 1]
);
$t->check(
    'mass DELETE groupbundleassociation of an in-scope group deletes (control)',
    403 !== markerStatus($line) && 1 === deletesFrom($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall('delete', 'bundleassociation', 1, 'DELETE', [], $assocWorld);
$t->check(
    'DELETE bundleassociation/{id} of a host outside the site: 404, no row deleted',
    refusedStatus($line, 404, 'No such bundleassociation.')
    && 0 === deletesFrom($writes, 'bundleAssoc')
);
list($line, $writes) = restCall('delete', 'bundleassociation', 2, 'DELETE', [], $assocWorld);
$t->check(
    'DELETE bundleassociation/{id} of an in-site host deletes the row',
    404 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'delete',
    'bundleassociation',
    1,
    'DELETE',
    [],
    ['perms' => ['*']] + $assocWorld
);
$t->check(
    "DELETE bundleassociation/{id}: a '*' holder deletes any row",
    404 !== markerStatus($line) && 1 === deletesFrom($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'deletemass',
    'bundleassociation',
    0,
    'DELETE',
    ['bundleID' => 4],
    $assocWorld
);
$t->check(
    'deletemass(bundleassociation) on an out-of-site host is not judged (in-process)',
    404 !== markerStatus($line) && 1 <= deletesFrom($writes, 'bundleAssoc')
);
// A re-point moves the grant OFF the stored owner: that is an unlink.
list($line, $writes) = restCall(
    'edit',
    'groupbundleassociation',
    2,
    'PUT',
    ['groupID' => 1]
);
$t->check(
    'PUT groupbundleassociation re-pointing groupID off a mixed group: 403',
    refusedWith($line, BUNDLE_GROUP_UNLINK_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'groupbundleassociation',
    1,
    'PUT',
    ['groupID' => 3]
);
$t->check(
    'PUT groupbundleassociation re-pointing groupID off an in-scope group passes',
    403 !== markerStatus($line) && 1 === writesTo($writes, 'groupBundleAssoc')
);
list($line, $writes) = restCall(
    'joining',
    'groupbundleassociation',
    0,
    'PUT',
    ['ids' => [1, 2], 'groupID' => 3]
);
$t->check(
    'PUT groupbundleassociation/join re-pointing groupID off a mixed group: none saved',
    refusedWith($line, BUNDLE_GROUP_UNLINK_MSG)
    && 0 === writesTo($writes, 'groupBundleAssoc')
);
// Host 3 is the stored host of row 1; the NEW host 1 is in scope, so only
// the stored owner can refuse this.
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    1,
    'PUT',
    ['hostID' => 1],
    $assocWorld
);
$t->check(
    'PUT bundleassociation re-pointing hostID off an out-of-site host: 404',
    refusedStatus($line, 404, REFERENCE_MSG)
    && 0 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    2,
    'PUT',
    ['hostID' => 2],
    $assocWorld
);
$t->check(
    'PUT bundleassociation re-pointing hostID off an in-site host passes',
    404 !== markerStatus($line) && 1 === writesTo($writes, 'bundleAssoc')
);
list($line, $writes) = restCall(
    'edit',
    'bundleassociation',
    1,
    'PUT',
    ['hostID' => 1],
    ['perms' => ['*']] + $assocWorld
);
$t->check(
    "PUT bundleassociation re-pointing hostID for a '*' holder passes",
    404 !== markerStatus($line) && 1 === writesTo($writes, 'bundleAssoc')
);

// Page path: Group::removeBundles() and Host::removeBundles().
$mark = count($calls);
list($msg, $code) = modelCall(
    function () {
        (new Group())->set('id', 9)->removeBundles([4]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::removeBundles on a mixed group: 403, nothing deleted',
    BUNDLE_GROUP_UNLINK_MSG === $msg && 403 === $code
    && 0 === statementCount($mark, 'DELETE FROM')
);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Group())->set('id', 1)->removeBundles([4]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::removeBundles on an in-scope group deletes the grant',
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `groupBundleAssoc`')
);
perms(['*']);
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Group())->set('id', 9)->removeBundles([4]);
    },
    'groupBundleAssoc'
);
$t->check(
    "Group::removeBundles for a '*' holder on a mixed group deletes the grant",
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `groupBundleAssoc`')
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);
list($msg, $code) = modelCall(
    function () {
        (new Host())->set('id', 3)->removeBundles([4]);
    },
    'bundleAssoc'
);
$t->check(
    'Host::removeBundles on a host outside the site: 404',
    REFERENCE_MSG === $msg && 404 === $code
);
list($msg) = modelCall(
    function () {
        (new Host())->set('id', 1)->removeBundles([4]);
    },
    'bundleAssoc'
);
$t->check(
    'Host::removeBundles on an in-site host is not refused',
    '' === $msg
);

// An out-of-group-scope granting group with NO member still locks the items.
$world['members'] = [1, 2, 3, 4];
$t->check(
    'hasGrantorsOutsideScope: an empty granting group outside the group scope: true',
    true === (new Bundle())->set('id', 12)->hasGrantorsOutsideScope()
);
$mark = count($calls);
list($msg, $code) = modelCall(
    function () {
        (new Bundle())->set('id', 12)->removeItems('software', [5]);
    },
    'bundleItems'
);
$t->check(
    'removeItems on a bundle granted to an out-of-scope empty group: 403, no delete',
    BUNDLE_REFUSAL_MSG === $msg && 403 === $code
    && 0 === statementCount($mark, 'DELETE FROM')
);
$world['groupScope'] = [1, 2, 3, 9, 10, 20];
$mark = count($calls);
list($msg) = modelCall(
    function () {
        (new Bundle())->set('id', 12)->removeItems('software', [5]);
    },
    'bundleItems'
);
$t->check(
    'removeItems on that bundle with the group in scope is allowed',
    '' === $msg && 1 <= statementCount($mark, 'DELETE FROM `bundleItems`')
        && false === (new Bundle())->set('id', 12)->hasGrantorsOutsideScope()
);
unset($world['groupScope']);
perms(['*']);
$t->check(
    "hasGrantorsOutsideScope: a '*' holder with an out-of-scope empty group: false",
    false === (new Bundle())->set('id', 12)->hasGrantorsOutsideScope()
);
perms(['host.view', 'group.view', 'bundle.view', 'bundle.edit']);
$world['members'] = [1, 2];

// A group outside the group scope is a 404 on the page path too: the 403
// text would confirm a hidden group exists.
$mark = count($calls);
list($msg, $code) = modelCall(
    function () {
        (new Group())->set('id', 20)->removeBundles([12]);
    },
    'groupBundleAssoc'
);
$t->check(
    'Group::removeBundles on a group outside the group scope: 404, nothing deleted',
    REFERENCE_MSG === $msg && 404 === $code
    && 0 === statementCount($mark, 'DELETE FROM')
);
// A deny-all group scope (an empty list) puts every granting group outside.
$world['groupScope'] = [];
$t->check(
    'hasGrantorsOutsideScope: a deny-all group scope with a granting group: true',
    true === (new Bundle())->set('id', 4)->hasGrantorsOutsideScope()
);
unset($world['groupScope']);

// Collateral: a scoped caller's own deletes still cascade through the grants.
// The unlink guard runs at the outermost deletemass() only, so a host, a
// group or a bundle that is wholly in the caller's sites still deletes.
$ownWorld = [
    'perms' => ['host.view', 'host.delete', 'group.view', 'group.delete',
        'bundle.view', 'bundle.edit', 'bundle.delete'],
    'members' => [1, 2, 3, 4],
    't' => [
        'hosts' => [['hostID' => 1, 'hostName' => 'h1']],
        'groups' => [['groupID' => 1, 'groupName' => 'g1'],
            ['groupID' => 9, 'groupName' => 'g9']],
        'bundleAssoc' => [
            ['baID' => 1, 'baHostID' => 1, 'baBundleID' => 11,
                'baSequence' => 1]
        ]
    ] + worldWith()['t']
];
list($line, $writes) = restCall('delete', 'host', 1, 'DELETE', [], $ownWorld);
$t->check(
    'DELETE host/{id} of an in-scope host linked to a bundle deletes the grant (' . $line . ')',
    403 !== markerStatus($line) && 404 !== markerStatus($line)
    && 1 <= deletesFrom($writes, 'bundleAssoc')
    && 1 <= deletesFrom($writes, 'hosts')
);
list($line, $writes) = restCall('delete', 'group', 1, 'DELETE', [], $ownWorld);
$t->check(
    'DELETE group/{id} of a group wholly in the sites deletes the bundle grant (' . $line . ')',
    403 !== markerStatus($line) && 404 !== markerStatus($line)
    && 1 <= deletesFrom($writes, 'groupBundleAssoc')
    && 1 <= deletesFrom($writes, 'groups')
);
list($line, $writes) = restCall('delete', 'bundle', 4, 'DELETE', [], $ownWorld);
$t->check(
    'DELETE bundle/{id} with only in-scope grantors deletes it and its grants',
    403 !== markerStatus($line) && 404 !== markerStatus($line)
    && 1 <= deletesFrom($writes, 'bundles')
    && 1 <= deletesFrom($writes, 'groupBundleAssoc')
);

$t->finish();
