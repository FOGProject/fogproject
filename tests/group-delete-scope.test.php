<?php
/**
 * A site-bounded user cannot delete a group that holds a member outside their
 * sites (#2713).
 *
 * Deleting a group removes the grants it carried from every member, which
 * undoes the #2384 grant refusal and the bundle lock. The check lives in
 * Route::deletemass() at depth 0 (REST single and mass delete, the page mass
 * delete) and, deliberately repeated, in Group::destroy().
 *
 * Rules pinned, each through the real caller with only the database faked:
 *
 *   - REST DELETE /group/{id} on a mixed group: 403 with the message, no
 *     DELETE statement;
 *   - a group fully inside the sites deletes; so does a '*' holder and a
 *     site-less install, on the mixed group;
 *   - a mass delete naming one mixed group among clean ones: 403, nothing
 *     deleted, not even the clean groups;
 *   - Group::destroy() (the page path) refuses a mixed group before any write;
 *   - deleting a HOST (the cascade removes its groupMembers row at depth > 0)
 *     still works for a bounded caller on their own host;
 *   - a caller with no principal (a machine request, no user) deletes as
 *     before.
 *
 * The scope is the real one: a user in site 7, answered by the fake database
 * to SiteScope's own queries. 'members' is the set of hosts the site holds.
 *
 * Usage: php tests/group-delete-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\Group;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const DELETE_SCOPE_MSG = 'This group has hosts outside your sites. Deleting it '
    . 'removes its grants from every member, so you cannot delete this group. '
    . 'Ask an administrator.';

/**
 * Installs the fake database's responder for one process.
 *
 * Group 9 holds hosts 1 to 4, group 10 holds hosts 1 and 2 (per
 * $world['groupHostsBy']).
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
        $sql1 = preg_replace('/\s+/', ' ', trim($sql));
        $calls[] = [$sql1, $params];
        if (0 === strpos($sql, 'SELECT * FROM `hosts`') && false !== strpos($sql, 'FOR UPDATE')) {
            $rows = [];
            foreach ($params as $key => $value) {
                if (0 === strpos(ltrim((string)$key, ':'), 'where_0') && is_numeric($value)) {
                    $rows[] = ['hostID' => (int)$value, 'hostName' => 'host-' . $value];
                }
            }
            return $rows;
        }
        // A group delete goes to Recently Deleted (#3158, unit 3), which
        // locks the whole rows it copies; the check judges those ids.
        if (0 === strpos($sql, 'SELECT * FROM `groups`') && false !== strpos($sql, 'FOR UPDATE')) {
            $rows = [];
            foreach ($params as $key => $value) {
                if (0 === strpos(ltrim((string)$key, ':'), 'where_0') && is_numeric($value)) {
                    $rows[] = ['groupID' => (int)$value, 'groupName' => 'group-' . $value];
                }
            }
            return $rows;
        }
        // The membership read the delete check makes: one query, all ids.
        if (0 === strpos($sql1, 'SELECT `gmHostID` FROM `groupMembers`')) {
            preg_match('/IN \(([\d,]+)\)/', $sql1, $m);
            $out = [];
            foreach (explode(',', $m[1]) as $gid) {
                $hosts = $world['groupHostsBy'][(int)$gid] ?? [];
                foreach ($hosts as $hostID) {
                    $out[] = ['gmHostID' => $hostID];
                }
            }
            return $out;
        }
        // The ids a delete resolves: the group ids bound to the filter. Before
        // the scope answers: the query carries the group scope's own subquery.
        if (0 === strpos($sql1, 'SELECT `groupID` FROM `groups`')) {
            $out = [];
            foreach ($params as $name => $value) {
                if (0 === strpos(ltrim((string)$name, ':'), 'where_0')
                    && is_numeric($value)
                ) {
                    $out[] = ['groupID' => (int)$value];
                }
            }
            return $out;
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
        $scopeIDs = false !== strpos($sql, 'siteGroupMembers')
            ? [1, 2, 3, 9, 10, 11]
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
        // A COUNT(*) answers one row, so the target exists.
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            return ['cnt' => 1, 0 => 1];
        }
        return null;
    };
}

/**
 * The fixture every process starts from, with overrides.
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
        'groupHostsBy' => [9 => [1, 2, 3, 4], 10 => [1, 2], 11 => [1]]
    ];
}

// --- child mode: one Route call --------------------------------------------

// Route reads its body from php://input, which the CLI does not fill, so the
// calls run in a php-cgi child. The child prints one marker line and one line
// per DELETE statement it ran.
if (isset($_GET['case'])) {
    FogTestHarness::boot('group-delete-scope-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $calls = [];
    $world = worldWith((array)json_decode((string)$_GET['world'], true));
    installResponder($db, $world, $calls);
    $perms = ['host.view', 'group.view', 'group.delete', 'host.delete'];
    if (!empty($_GET['star'])) {
        $perms = ['*'];
    }
    $user = (new User())->set('id', 3)->set('name', 'scoped');
    if (empty($_GET['noprincipal'])) {
        foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
            FogTestHarness::setStatic($cls, 'FOGUser', $user);
        }
    } else {
        // A machine request: FOG_MACHINE_REQUEST set, no user.
        define('FOG_MACHINE_REQUEST', true);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $line = 'ALLOWED';
    $call = (string)$_GET['case'];
    $cls = (string)$_GET['cls'];
    $rid = (int)($_GET['id'] ?? 0);
    try {
        \FOG\Router\Route::asValue(
            function () use ($call, $cls, $rid) {
                if ('delete' === $call) {
                    \FOG\Router\Route::delete($cls, $rid);
                } else {
                    \FOG\Router\Route::deletemass($cls);
                }
            }
        );
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    foreach ($calls as $c) {
        if (preg_match('/^DELETE/', $c[0])) {
            echo 'WRITE ' . substr($c[0], 0, 90) . "\n";
        }
    }
    exit(0);
}

/**
 * Runs one Route call in a php-cgi child.
 *
 * @param string $call   delete or deletemass
 * @param string $cls    the class
 * @param int    $id     the id for a single delete
 * @param string $method the request method
 * @param array  $body   the request body
 * @param array  $world  fixture overrides
 * @param array  $flags  extra query flags (star, noprincipal)
 *
 * @return array [marker line, list of WRITE lines, raw output]
 */
function restCall($call, $cls, $id, $method, array $body, array $world = [], array $flags = [])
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
            ] + $flags
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'gds-err-');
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
 * How many DELETE lines touch a table.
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
        if (false !== strpos($w, 'DELETE FROM `' . $table . '`')) {
            ++$n;
        }
    }
    return $n;
}

/**
 * True when a child answered 403 with exactly the delete refusal message.
 *
 * @param string $line the child's marker line
 *
 * @return bool
 */
function refusedDelete($line)
{
    if (1 !== preg_match('/^STATUS (\d+) (.*)$/', $line, $m)) {
        return false;
    }
    $body = json_decode($m[2], true);
    return 403 === (int)$m[1] && is_array($body)
        && isset($body['error']) && DELETE_SCOPE_MSG === $body['error'];
}

FogTestHarness::boot('group-delete-scope');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$calls = [];
$world = worldWith();
installResponder($db, $world, $calls);
$db->pdo->countValue = 1;
$user = new User();
$user->set('id', 3)->set('name', 'scoped');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [3 => ['host.view', 'group.view', 'group.delete']]
);

// --- REST single delete ----------------------------------------------------

list($line, $writes, $raw) = restCall('delete', 'group', 9, 'DELETE', []);
$t->check(
    'DELETE /group/9 with a member outside the sites: 403 + message, no DELETE',
    refusedDelete($line) && 0 === count($writes)
);
if (!refusedDelete($line)) {
    fwrite(STDERR, "single mixed answered: $line | " . $raw . "\n");
}

list($line, $writes, $raw) = restCall('delete', 'group', 10, 'DELETE', []);
$t->check(
    'DELETE /group/10 fully inside the sites deletes the group',
    !refusedDelete($line) && 1 === deletesFrom($writes, 'groups')
);
if (1 !== deletesFrom($writes, 'groups')) {
    fwrite(STDERR, "single clean answered: $line | " . $raw . "\n");
}

list($line, $writes) = restCall(
    'delete',
    'group',
    9,
    'DELETE',
    [],
    [],
    ['star' => 1]
);
$t->check(
    "DELETE /group/9 by a '*' holder deletes the mixed group",
    !refusedDelete($line) && 1 === deletesFrom($writes, 'groups')
);

list($line, $writes) = restCall(
    'delete',
    'group',
    9,
    'DELETE',
    [],
    ['siteCount' => 0]
);
$t->check(
    'DELETE /group/9 on an install with no sites deletes the mixed group',
    !refusedDelete($line) && 1 === deletesFrom($writes, 'groups')
);

list($line, $writes) = restCall(
    'delete',
    'group',
    9,
    'DELETE',
    [],
    [],
    ['noprincipal' => 1]
);
$t->check(
    'DELETE /group/9 by a caller with no principal deletes as before',
    !refusedDelete($line) && 1 === deletesFrom($writes, 'groups')
);

// --- REST mass delete ------------------------------------------------------

list($line, $writes, $raw) = restCall(
    'deletemass',
    'group',
    0,
    'DELETE',
    ['id' => [10, 11, 9]]
);
$t->check(
    'mass delete of 10, 11 and mixed 9: 403 + message, nothing deleted',
    refusedDelete($line) && 0 === count($writes)
);
if (!refusedDelete($line)) {
    fwrite(STDERR, "mass mixed answered: $line | " . $raw . "\n");
}

list($line, $writes) = restCall(
    'deletemass',
    'group',
    0,
    'DELETE',
    ['id' => [10, 11]]
);
$t->check(
    'mass delete of two clean groups deletes them',
    !refusedDelete($line) && 1 <= deletesFrom($writes, 'groups')
);

// --- bulk: one membership query -------------------------------------------

FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
SiteScope::forgetCaches();
$mark = count($calls);
$msg = '';
try {
    Group::assertDeleteInScope([9, 10, 11]);
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
$memberQueries = 0;
foreach (array_slice($calls, $mark) as $c) {
    if (0 === strpos($c[0], 'SELECT `gmHostID` FROM `groupMembers`')) {
        ++$memberQueries;
    }
}
$t->check(
    'the bulk check asks for the members of all ids in one query',
    DELETE_SCOPE_MSG === $msg && 1 === $memberQueries
);

// --- page path: Group::destroy() -------------------------------------------

/**
 * Runs Group::destroy() on a group and reports what it did.
 *
 * @param int $id the group id
 *
 * @return array [refusal message or '', DELETE count, code]
 */
function destroyGroup($id)
{
    global $calls;
    $mark = count($calls);
    $msg = '';
    $code = 0;
    $group = new Group();
    $group->set('id', $id)->set('name', 'lab');
    try {
        $group->destroy();
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $code = $e->getCode();
    }
    $deletes = 0;
    foreach (array_slice($calls, $mark) as $c) {
        if (0 === strpos($c[0], 'DELETE')) {
            ++$deletes;
        }
    }
    return [$msg, $deletes, $code];
}

SiteScope::forgetCaches();
list($msg, $deletes, $code) = destroyGroup(9);
$t->check(
    'Group::destroy() on a mixed group is refused (403), nothing deleted',
    DELETE_SCOPE_MSG === $msg && 403 === $code && 0 === $deletes
);
list($msg, $deletes) = destroyGroup(10);
$t->check(
    'Group::destroy() on a group inside the sites deletes',
    '' === $msg && 1 <= $deletes
);

// --- host delete: the cascade is not affected ------------------------------

list($line, $writes, $raw) = restCall('delete', 'host', 1, 'DELETE', []);
$t->check(
    'deleting a host the caller owns still deletes it and its groupMembers row',
    !refusedDelete($line) && 1 === deletesFrom($writes, 'hosts')
    && 1 <= deletesFrom($writes, 'groupMembers')
);
if (1 !== deletesFrom($writes, 'hosts')) {
    fwrite(STDERR, "host delete answered: $line | " . substr($raw, 0, 400) . "\n");
}

$t->finish();
