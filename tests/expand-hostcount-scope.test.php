<?php
/**
 * A dispatched REST read of a site-scoped admin does not report related rows
 * outside the admin's sites (#2725).
 *
 * #2719 narrowed the association classes. Two more places told the same
 * fact through another door:
 *
 *   - E1. GET /host/<id>?expand=groups lists only the groups in scope, and
 *     groups_total does not count the others. A '*' holder and an install
 *     with no sites see every group.
 *   - E2. A group payload has no host list for ?expand=hosts to fill, so no
 *     out-of-site host id can appear in it.
 *   - E3. `hostcount` on GET /group/<id> counts only the hosts in scope. It
 *     did so before #2725: Group::getHostCount() counts through
 *     Route::getCount(), which carries the host scope. The check pins it.
 *   - E4. `members` on the GET /group list counts only the hosts in scope.
 *     A '*' holder and an install with no sites see every member.
 *   - E5. A nested, in-process Group::get('hosts'), hasMembersOutsideScope()
 *     and targetHostIDs() still see every member, before, during and after
 *     the dispatched read, because the site checks depend on them.
 *   - E6. A read with no dispatched route behind it is not narrowed.
 *   - E7. The web UI's group grid (Route::listemGrid()) counts `members`
 *     only in scope. A '*' holder and an install with no sites see all.
 *
 * The user is in site 7, which holds hosts 1 and 2 and groups 1, 2, 3, 9 and
 * 10. Host 5 and group 11 are in another site. Group 10 holds hosts 1, 2 and
 * 5. Host 1 is in groups 10 and 11. Each read runs in a php-cgi child against
 * a fake database, as association-read-scope does, and the child reports the
 * payload it built.
 *
 * Usage: php tests/expand-hostcount-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * The stored rows, table => id => columns.
 *
 * @return array
 */
function ehsStoredRows()
{
    $rows = [
        'hosts' => [
            1 => ['hostID' => 1, 'hostName' => 'h1'],
            2 => ['hostID' => 2, 'hostName' => 'h2'],
            5 => ['hostID' => 5, 'hostName' => 'h5'],
        ],
        'groups' => [
            10 => ['groupID' => 10, 'groupName' => 'g10'],
            11 => ['groupID' => 11, 'groupName' => 'g11'],
        ],
        'groupMembers' => [
            21 => ['gmID' => 21, 'gmHostID' => 1, 'gmGroupID' => 10],
            22 => ['gmID' => 22, 'gmHostID' => 1, 'gmGroupID' => 11],
            23 => ['gmID' => 23, 'gmHostID' => 2, 'gmGroupID' => 10],
            24 => ['gmID' => 24, 'gmHostID' => 5, 'gmGroupID' => 10],
        ],
    ];
    // Every column of the model, so a load reads no missing key.
    foreach (['hosts' => 'Host', 'groups' => 'Group',
        'groupMembers' => 'GroupAssociation'] as $table => $model) {
        $cols = (new \ReflectionClass('FOG\\Items\\' . $model))
            ->getDefaultProperties()['databaseFields'];
        foreach ($rows[$table] as $id => $row) {
            $rows[$table][$id] = $row + array_fill_keys(array_values($cols), '');
        }
    }
    return $rows;
}

/**
 * Installs the fake database's responder for one process.
 *
 * @param object $db  the fake database
 * @param array  $log the statement log, appended to
 * @param string $who scoped, star or nosites
 *
 * @return void
 */
function ehsInstallResponder($db, array &$log, $who)
{
    $rows = ehsStoredRows();
    $db->responder = function ($sql, $params) use (&$log, $rows, $who) {
        $text = preg_replace('/\s+/', ' ', trim($sql));
        $log[] = $text;
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => 'nosites' === $who ? 0 : 2];
        }
        if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
            return [['siteID' => 7]];
        }
        $scopeIDs = false !== strpos($sql, 'siteGroupMembers')
            ? [1, 2, 3, 9, 10]
            : [1, 2];
        if (isset($params['oid'])) {
            return [
                'cnt' => in_array((int)$params['oid'], $scopeIDs, true) ? 1 : 0
            ];
        }
        // The list's member-count correction carries the scope subquery,
        // so it must be answered before the scope-id lookup below.
        if (0 === strpos($text, 'SELECT `gmGroupID`,COUNT(')) {
            return ehsAnswer($rows, $text, $params);
        }
        if (false !== strpos($sql, 'AS `oid`')) {
            $out = [];
            foreach ($scopeIDs as $oid) {
                $out[] = ['oid' => $oid];
            }
            return $out;
        }
        return ehsAnswer($rows, $text, $params);
    };
}

/**
 * Answers a read of the three stored tables, or null.
 *
 * @param array  $rows   ehsStoredRows()
 * @param string $text   the statement, one line
 * @param array  $params the bound values
 *
 * @return array|null
 */
function ehsAnswer(array $rows, $text, array $params)
{
    // The count of the members of one group, in scope: the list's
    // correction query.
    if (1 === preg_match(
        '/^SELECT `gmGroupID`,COUNT\(`gmHostID`\) AS `n` FROM `groupMembers`'
        . ' WHERE `gmGroupID` IN \(([\d,]+)\) AND (.*) GROUP BY/',
        $text,
        $m
    )) {
        $in = array_map('intval', explode(',', $m[1]));
        // The host scope, only when the statement carries it.
        $scopeIDs = false !== strpos($m[2], 'siteHostMembers')
            ? [1, 2]
            : [1, 2, 5];
        $out = [];
        foreach ($in as $gid) {
            $n = 0;
            foreach ($rows['groupMembers'] as $r) {
                if ((int)$r['gmGroupID'] === $gid
                    && in_array((int)$r['gmHostID'], $scopeIDs, true)
                ) {
                    ++$n;
                }
            }
            if ($n > 0) {
                $out[] = ['gmGroupID' => $gid, 'n' => $n];
            }
        }
        return $out;
    }
    // A count of hosts or groups, narrowed only when the statement carries
    // the scope subquery, as the database would.
    if (1 === preg_match(
        '/^SELECT COUNT\(`(hostID|groupID)`\) FROM `(hosts|groups)`/',
        $text,
        $m
    )) {
        $ids = array_keys($rows[$m[2]]);
        if (1 === preg_match('/WHERE `\w+` IN \(([\d\',]+)\)/', $text, $w)) {
            $ids = array_intersect(
                $ids,
                array_map('intval', explode(',', str_replace("'", '', $w[1])))
            );
        }
        if ('hosts' === $m[2] && false !== strpos($text, 'siteHostMembers')) {
            $ids = array_intersect($ids, [1, 2]);
        }
        if ('groups' === $m[2] && false !== strpos($text, 'siteGroupMembers')) {
            $ids = array_intersect($ids, [1, 2, 3, 9, 10]);
        }
        return [[count($ids)]];
    }
    // The group list's row query, with its unscoped member count.
    if (false !== strpos($text, 'COUNT(`gmHostID`) AS `gmMembers` FROM `groups`')) {
        $out = [];
        foreach ($rows['groups'] as $gid => $row) {
            if (false !== strpos($text, 'siteGroupMembers')
                && !in_array($gid, [1, 2, 3, 9, 10], true)
            ) {
                continue;
            }
            $n = 0;
            foreach ($rows['groupMembers'] as $r) {
                $n += (int)$r['gmGroupID'] === $gid ? 1 : 0;
            }
            $out[] = ['gmMembers' => $n] + $row;
        }
        return $out;
    }
    // A membership read by one side: Host::loadGroups(), Group::loadHosts().
    if (1 === preg_match(
        '/^SELECT `(gmGroupID|gmHostID)` FROM `groupMembers` WHERE `(\w+)` = '
        . ':where_0/',
        $text,
        $m
    )) {
        $out = [];
        foreach ($rows['groupMembers'] as $r) {
            if ((int)$r[$m[2]] === (int)reset($params)) {
                $out[] = [$m[1] => $r[$m[1]]];
            }
        }
        return $out;
    }
    // A stored row: the one whose id the statement binds.
    foreach (['hosts' => 'hostID', 'groups' => 'groupID'] as $table => $idCol) {
        if (0 !== strpos($text, 'SELECT `' . $table . '`.*')) {
            continue;
        }
        // primeRel(): several rows by one IN list.
        if (false !== strpos($text, ' WHERE `' . $idCol . '` IN (:loadmany')) {
            $out = [];
            foreach ($params as $value) {
                if (isset($rows[$table][(int)$value])) {
                    $out[] = $rows[$table][(int)$value];
                }
            }
            return $out;
        }
        if (false === strpos($text, ' WHERE `' . $idCol . '`=:id')) {
            continue;
        }
        return $rows[$table][(int)($params[':id'] ?? $params['id'] ?? 0)] ?? [];
    }
    return null;
}

// --- child mode: one read ---------------------------------------------------

if (isset($_GET['mode'])) {
    FogTestHarness::boot('expand-hostcount-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $log = [];
    $who = (string)($_GET['who'] ?? 'scoped');
    ehsInstallResponder($db, $log, $who);
    // The row, filter and total queries of a list are prepared on the raw
    // handle, not sent through query(): answer the ones this test models.
    $db->pdo = new class (ehsStoredRows()) extends FogFakePdo {
        private $_rows;
        public function __construct(array $rows)
        {
            $this->_rows = $rows;
        }
        public function prepare($sql)
        {
            $answer = ehsAnswer(
                $this->_rows,
                preg_replace('/\s+/', ' ', trim($sql)),
                []
            );
            if (null === $answer) {
                return parent::prepare($sql);
            }
            $this->log[] = $sql;
            return new FogFakeStatement($answer);
        }
    };
    $user = (new User())->set('id', 3)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    $perms = 'star' === $who
        ? ['*']
        : ['host.view', 'group.view'];
    $mode = (string)$_GET['mode'];
    $uri = (string)($_GET['uri'] ?? '');
    if ('dispatch' === $mode) {
        // The dispatcher asks for the route's own permission first.
        foreach (['indiv', 'list'] as $route) {
            $perms[] = (string)\FOG\Auth\Authorization::resolveApiPermission(
                $route,
                (string)$_GET['cls']
            );
        }
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $line = 'ALLOWED';
    $payload = null;
    $extra = [];
    try {
        if ('dispatch' === $mode) {
            // The real path: router -> setMatches() -> runMatches(), which
            // is where the dispatcher captures the read.
            $define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
            $define->setAccessible(true);
            $router = Route::newDispatcher(
                function (\FastRoute\RouteCollector $r) use ($define) {
                    $define->invoke(null, $r);
                }
            );
            FogTestHarness::setStatic('Route', 'router', $router);
            FogTestHarness::setStatic('Route', '_logicalRequestPath', $uri);
            FogTestHarness::setStatic('Route', '_webrootbase', '');
            $payload = Route::asValue(function () {
                Route::setMatches();
                Route::runMatches();
            });
        } elseif ('grid' === $mode) {
            // The web UI grid: an in-process list, as FOGPage::index() reads
            // it, once plain and once with the scope id filter.
            $payload = Route::asValue(function () {
                Route::listemGrid(
                    'group',
                    isset($_GET['ids']) ? ['id' => [10]] : false
                );
            });
        } elseif ('uncaptured' === $mode) {
            // An in-process read of the same class, with no dispatched
            // route behind it (the web tier's getItem()).
            $payload = Route::asValue(function () {
                Route::indiv('host', (int)$_GET['id']);
            });
        } elseif ('inprocess' === $mode) {
            // What a group's own checks do while serving the request: the
            // capture is set for the route, and the nested calls come first.
            $probe = function ($tag) use (&$extra) {
                $group = new Group((int)$_GET['id']);
                $extra[$tag] = [
                    'members' => count((array)$group->get('hosts')),
                    'outside' => $group->hasMembersOutsideScope(),
                    'targets' => count($group->targetHostIDs()),
                ];
            };
            // The listener runs inside indiv(), after the group's payload
            // is built and before the read ends.
            FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
                'API_INDIVDATA_MAPPING',
                function () use ($probe) {
                    $probe('during');
                }
            );
            $payload = Route::asValue(function () use ($probe) {
                $probe('before');
                Route::captureOwnerScopeRead('indiv', 'group');
                Route::indiv('group', (int)$_GET['id']);
                $probe('after');
            });
        }
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    echo 'JSON ' . json_encode($payload) . "\n";
    echo 'EXTRA ' . json_encode($extra) . "\n";
    foreach (array_merge($log, $db->pdo->log) as $sql) {
        echo 'SQL ' . preg_replace('/\s+/', ' ', trim($sql)) . "\n";
    }
    exit(0);
}

/**
 * Runs one read in a php-cgi child.
 *
 * stderr goes to a file, never a pipe read after stdout (#2721).
 *
 * @param string $mode  dispatch, inprocess, uncaptured or grid
 * @param string $cls   the class
 * @param int    $id    the id
 * @param string $who   scoped, star or nosites
 * @param array  $extra more query values: uri, expand
 *
 * @return array [marker line, payload, extra, sql list, raw output]
 */
function ehsCall($mode, $cls, $id, $who, array $extra = [])
{
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => http_build_query(
            ['mode' => $mode, 'cls' => $cls, 'id' => $id, 'who' => $who]
            + $extra
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $errFile = tempnam(sys_get_temp_dir(), 'ehsread');
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['SPAWN FAILED', null, [], [], ''];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)@file_get_contents($errFile);
    @unlink($errFile);
    $line = 'NO MARKER';
    $payload = null;
    $more = [];
    $sql = [];
    foreach (preg_split('/\r?\n/', $out) as $row) {
        if (1 === preg_match('/^(STATUS|ALLOWED|CRASH)/', $row)) {
            $line = $row;
        } elseif (0 === strpos($row, 'JSON ')) {
            $payload = json_decode(substr($row, 5), true);
        } elseif (0 === strpos($row, 'EXTRA ')) {
            $more = (array)json_decode(substr($row, 6), true);
        } elseif (0 === strpos($row, 'SQL ')) {
            $sql[] = substr($row, 4);
        }
    }
    return [$line, $payload, $more, $sql, $out . ' ' . $err];
}

/**
 * One dispatched GET, through the real router.
 *
 * @param string $cls    the class
 * @param string $uri    the path
 * @param string $who    scoped, star or nosites
 * @param string $expand the ?expand= value
 *
 * @return array [marker line, payload, sql list, raw output]
 */
function ehsGet($cls, $uri, $who, $expand = '')
{
    list($line, $payload, , $sql, $raw) = ehsCall(
        'dispatch',
        $cls,
        0,
        $who,
        ['uri' => $uri, 'expand' => $expand]
    );
    return [$line, $payload, $sql, $raw];
}

/**
 * The ids of an expanded relation, sorted.
 *
 * @param mixed  $payload the decoded payload
 * @param string $token   the relation token
 *
 * @return array
 */
function ehsIds($payload, $token)
{
    $ids = array_map('intval', array_column((array)($payload[$token] ?? []), 'id'));
    sort($ids);
    return $ids;
}

$checks = new FogChecks();
// Only when php-cgi is missing: CI fails, a local box without it skips.
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('expand-hostcount-scope');
    $checks->skip("no php-cgi binary");
}

// --- E1. host ?expand=groups -----------------------------------------------

list($line, $p, , $raw) = ehsGet('host', '/host/1', 'scoped', 'groups');
$checks->check("E1. scoped GET /host/1?expand=groups runs ($line)", 0 === strpos($line, 'ALLOWED'));
$checks->check(
    'E1. scoped: only the group in scope (10) is listed, not 11',
    [10] === ehsIds($p, 'groups')
);
$checks->check(
    'E1. scoped: groups_total does not count the group left out',
    1 === ($p['groups_total'] ?? null)
);
foreach (['star', 'nosites'] as $who) {
    list(, $p) = ehsGet('host', '/host/1', $who, 'groups');
    $checks->check(
        "E1. $who: both groups (10, 11) are listed",
        [10, 11] === ehsIds($p, 'groups') && 2 === ($p['groups_total'] ?? null)
    );
}
// A relation to a node that is not site-scoped is untouched by the filter.
list(, $p) = ehsGet('host', '/host/1', 'scoped', '');
$checks->check(
    'E1. no expand: no groups key is added',
    !array_key_exists('groups', (array)$p)
);

// --- E2. the reverse relation: a group never lists its hosts ---------------

list($line, $p) = ehsGet('group', '/group/10', 'scoped', 'hosts,all');
$checks->check("E2. scoped GET /group/10?expand=hosts,all runs ($line)", 0 === strpos($line, 'ALLOWED'));
$checks->check(
    'E2. a group payload carries no host list, so none outside the sites',
    !array_key_exists('hosts', (array)$p)
);

// --- E3. hostcount, single read --------------------------------------------

list(, $p) = ehsGet('group', '/group/10', 'scoped');
$checks->check(
    'E3. scoped: hostcount of the mixed group counts hosts 1 and 2 only (got '
    . json_encode($p['hostcount'] ?? null) . ')',
    2 === ($p['hostcount'] ?? null)
);
foreach (['star', 'nosites'] as $who) {
    list(, $p) = ehsGet('group', '/group/10', $who);
    $checks->check(
        "E3. $who: hostcount counts all three members (got "
        . json_encode($p['hostcount'] ?? null) . ')',
        3 === ($p['hostcount'] ?? null)
    );
}

// --- E4. members, list read ------------------------------------------------

list($line, $p, $sql) = ehsGet('group', '/group', 'scoped');
$byId = [];
foreach ((array)($p['data'] ?? []) as $row) {
    $byId[(int)($row['id'] ?? 0)] = $row['members'] ?? null;
}
$checks->check("E4. scoped GET /group runs ($line)", 0 === strpos($line, 'ALLOWED'));
$checks->check(
    'E4. scoped: the mixed group lists 2 members, and group 11 is not listed ('
    . json_encode($byId) . ')',
    [10 => 2] === $byId
);
foreach (['star', 'nosites'] as $who) {
    list(, $p) = ehsGet('group', '/group', $who);
    $byId = [];
    foreach ((array)($p['data'] ?? []) as $row) {
        $byId[(int)($row['id'] ?? 0)] = $row['members'] ?? null;
    }
    $checks->check(
        "E4. $who: group 10 lists 3 members and group 11 lists 1 ("
        . json_encode($byId) . ')',
        [10 => 3, 11 => 1] === $byId
    );
}

// --- E5. in-process reads during the request still see every member --------

foreach ([
    'scoped' => ['outside' => true, 'targets' => 2],
    'star' => ['outside' => false, 'targets' => 3],
] as $who => $want) {
    list($line, , $more) = ehsCall('inprocess', 'group', 10, $who);
    $checks->check("E5. $who in-process probe runs ($line)", 0 === strpos($line, 'ALLOWED'));
    foreach (['before', 'during', 'after'] as $phase) {
        $got = (array)($more[$phase] ?? []);
        $checks->check(
            "E5. $who $phase: get('hosts') still lists all 3 members",
            3 === ($got['members'] ?? null)
        );
        $checks->check(
            "E5. $who $phase: hasMembersOutsideScope() is "
            . json_encode($want['outside']),
            $want['outside'] === ($got['outside'] ?? null)
        );
        $checks->check(
            "E5. $who $phase: targetHostIDs() holds {$want['targets']}",
            $want['targets'] === ($got['targets'] ?? null)
        );
    }
}

// --- E7. the web UI grid's in-process list ---------------------------------

foreach ([
    'scoped' => [10 => 2],
    'star' => [10 => 3, 11 => 1],
    'nosites' => [10 => 3, 11 => 1],
] as $who => $want) {
    foreach (['plain' => [], 'with ids' => ['ids' => 1]] as $label => $more) {
        list($line, $p) = ehsCall('grid', 'group', 0, $who, $more);
        $byId = [];
        foreach ((array)($p['data'] ?? []) as $row) {
            $byId[(int)($row['id'] ?? 0)] = $row['members'] ?? null;
        }
        // The fake database does not apply the id filter, so with it only
        // group 10's count is compared.
        $got = 'with ids' === $label ? [10 => $byId[10] ?? null] : $byId;
        $expect = 'with ids' === $label ? [10 => $want[10]] : $want;
        $checks->check(
            "E7. $who grid ($label): members are " . json_encode($expect)
            . ' (got ' . json_encode($byId) . ", $line)",
            $expect === $got
        );
    }
}

// --- E6. a read with no dispatched route behind it is not narrowed ---------

list($line, $p) = ehsCall('uncaptured', 'host', 1, 'scoped', ['expand' => 'groups']);
$checks->check(
    "E6. uncaptured indiv('host', 1) with ?expand=groups runs ($line)",
    0 === strpos($line, 'ALLOWED')
);
$checks->check(
    'E6. uncaptured read: both groups (10, 11) are listed',
    [10, 11] === ehsIds($p, 'groups') && 2 === ($p['groups_total'] ?? null)
);

$checks->finish();
