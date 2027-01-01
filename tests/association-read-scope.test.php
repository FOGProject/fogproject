<?php
/**
 * A REST read of a row that names another site's host or group is narrowed
 * to the caller's sites (#2719).
 *
 * The write paths already refuse such a row (#2708). The read paths did not:
 * GET /snapinassociation listed every host's rows, and GET
 * /snapinassociation/<id> served one. The rules below close that:
 *
 *   - R1. The routes list, count, names, ids, active and search of a class
 *     whose row names a
 *     host, group, user, user group or task carry a WHERE fragment on that
 *     column: `(col IS NULL OR col = 0 OR <the scope of the node>)`.
 *   - R2. GET /<class>/<id> answers 404, with the body of a missing row, when
 *     any stored owner is out of scope. An unset owner (0 or NULL) names
 *     nothing and does not hide the row.
 *   - R3. A snapin task and a multicast session association are judged by
 *     the host of the job or task they store. A scheduled task keeps a
 *     group's id in its host column when isGroupTask is 1, so that column is
 *     judged as a group then and as a host otherwise.
 *   - R4. A caller with no bound ('*' holder, or an install with no sites)
 *     sees no fragment and no 404.
 *   - R5. Each listem() a signed-in person reaches is narrowed (#3414). A
 *     nested, in-process read of the same class through getIds() or
 *     getNames() sees every row, and the capture is spent by the first
 *     handler that consumes it.
 *   - R6. A class that is itself a site-scoped node gets no extra fragment.
 *
 * The user is in site 7, which holds hosts 1 and 2 and groups 1, 2, 3, 9 and
 * 10. Host 5 and group 11 are in another site. Each REST read runs in a
 * php-cgi child against a fake database, as grant-scope-ids-and-repoint does,
 * and the child reports the verdict and the SQL it ran.
 *
 * Usage: php tests/association-read-scope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/read-scope.php';

/**
 * The stored rows, table => id => columns.
 *
 * snapinAssoc: 11 on host 1 (in scope), 12 on host 5 (out), 13 on host 0
 * (unset). groupMembers: 21 host 1 + group 10 (in), 22 host 1 + group 11 (the
 * group is out), 23 host 5 + group 10 (the host is out). snapinTasks: 31 on
 * job 51 (host 1), 32 on job 50 (host 5). multicastSessionsAssoc: 41 on task
 * 61 (host 1), 42 on task 60 (host 5). scheduledTasks: 51 a group task on
 * group 11 (out), 52 a group task on group 10 (in), 53 a host task on host 1
 * (in), 54 a host task on host 5 (out).
 *
 * @return array
 */
function readStoredRows()
{
    $rows = [
        'snapinAssoc' => [
            11 => ['saID' => 11, 'saHostID' => 1, 'saSnapinID' => 5],
            12 => ['saID' => 12, 'saHostID' => 5, 'saSnapinID' => 5],
            13 => ['saID' => 13, 'saHostID' => 0, 'saSnapinID' => 5],
        ],
        'groupMembers' => [
            21 => ['gmID' => 21, 'gmHostID' => 1, 'gmGroupID' => 10],
            22 => ['gmID' => 22, 'gmHostID' => 1, 'gmGroupID' => 11],
            23 => ['gmID' => 23, 'gmHostID' => 5, 'gmGroupID' => 10],
        ],
        'snapinJobs' => [
            50 => ['sjID' => 50, 'sjHostID' => 5],
            51 => ['sjID' => 51, 'sjHostID' => 1],
        ],
        'tasks' => [
            60 => ['taskID' => 60, 'taskHostID' => 5],
            61 => ['taskID' => 61, 'taskHostID' => 1],
        ],
        'snapinTasks' => [
            // Real dates: the active route renders them.
            31 => [
                'stID' => 31, 'stJobID' => 51, 'stSnapinID' => 5,
                'stCheckinDate' => '2026-01-01 00:00:00',
                'stCompleteDate' => '2026-01-01 00:00:00',
            ],
            32 => [
                'stID' => 32, 'stJobID' => 50, 'stSnapinID' => 5,
                'stCheckinDate' => '2026-01-01 00:00:00',
                'stCompleteDate' => '2026-01-01 00:00:00',
            ],
        ],
        'multicastSessionsAssoc' => [
            41 => ['msaID' => 41, 'msID' => 1, 'tID' => 61],
            42 => ['msaID' => 42, 'msID' => 1, 'tID' => 60],
        ],
        'scheduledTasks' => [
            51 => ['stID' => 51, 'stIsGroup' => 1, 'stGroupHostID' => 11],
            52 => ['stID' => 52, 'stIsGroup' => 1, 'stGroupHostID' => 10],
            53 => ['stID' => 53, 'stIsGroup' => 0, 'stGroupHostID' => 1],
            54 => ['stID' => 54, 'stIsGroup' => 0, 'stGroupHostID' => 5],
        ],
        // A log row has no required field, so its host and task may be 0.
        'taskLog' => [
            71 => ['id' => 71, 'logHostID' => 0, 'taskID' => 0],
            72 => ['id' => 72, 'logHostID' => 5, 'taskID' => 0],
        ],
        // 81 targets host 5 (out), 82 targets host 1 from host 1 (in).
        'agentWake' => [
            81 => ['awID' => 81, 'awTargetID' => 5, 'awSenderID' => 1],
            82 => ['awID' => 82, 'awTargetID' => 1, 'awSenderID' => 1],
        ],
    ];
    foreach ($rows['scheduledTasks'] as $id => $row) {
        $rows['scheduledTasks'][$id] += ['stType' => 'C', 'stTaskTypeID' => 4];
    }
    // Every column of the model, so a load reads no missing key.
    foreach ([
        'snapinAssoc' => 'SnapinAssociation', 'groupMembers' => 'GroupAssociation',
        'snapinJobs' => 'SnapinJob', 'tasks' => 'Task',
        'snapinTasks' => 'SnapinTask',
        'multicastSessionsAssoc' => 'MulticastSessionAssociation',
        'scheduledTasks' => 'ScheduledTask', 'taskLog' => 'TaskLog',
        'agentWake' => 'AgentWake'
    ] as $table => $model) {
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
 * @param object $db    the fake database
 * @param array  $calls the statement log, appended to
 * @param string $who   scoped, star or nosites
 *
 * @return void
 */
function readInstallResponder($db, array &$calls, $who)
{
    $rows = readStoredRows();
    $db->responder = function ($sql, $params) use (&$calls, $rows, $who) {
        $calls[] = preg_replace('/\s+/', ' ', trim($sql));
        // A task's host, as SiteScope::_taskHostID() reads it.
        if (false !== strpos($sql, 'FROM `tasks` WHERE `taskID` = :tid')) {
            $row = $rows['tasks'][(int)$params['tid']] ?? null;
            return ['cnt' => $row ? $row['taskHostID'] : 0];
        }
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
        if (false !== strpos($sql, 'AS `oid`')) {
            $out = [];
            foreach ($scopeIDs as $oid) {
                $out[] = ['oid' => $oid];
            }
            return $out;
        }
        // One column of the stored rows whose own id the statement binds:
        // what the hop reads (_hopHostIDs).
        if (1 === preg_match(
            '/^SELECT `(\w+)` FROM `(\w+)` WHERE `(\w+)` (?:=|IN) /',
            $sql,
            $m
        ) && isset($rows[$m[2]])
            && $m[3] === array_key_first(reset($rows[$m[2]]))
        ) {
            $want = [];
            foreach ($params as $value) {
                if (is_numeric($value)) {
                    $want[] = (int)$value;
                }
            }
            $out = [];
            foreach ($rows[$m[2]] as $id => $row) {
                if (in_array($id, $want, true) && isset($row[$m[1]])) {
                    $out[] = [$m[1] => $row[$m[1]]];
                }
            }
            return $out;
        }
        // A stored row: the one whose id the statement binds.
        foreach ($rows as $table => $byId) {
            if (0 !== strpos($sql, 'SELECT `' . $table . '`.*')
                || false === strpos($sql, 'FROM `' . $table . '`')
            ) {
                continue;
            }
            $want = [];
            foreach ($params as $value) {
                if (is_numeric($value)) {
                    $want[] = (int)$value;
                }
            }
            $out = [];
            foreach ($byId as $id => $row) {
                if (in_array($id, $want, true)) {
                    $out[] = $row;
                }
            }
            return 1 === count($out) ? $out[0] : $out;
        }
        return null;
    };
}

// --- child mode: one read ---------------------------------------------------

if (isset($_GET['mode'])) {
    FogTestHarness::boot('assoc-read-scope-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $calls = [];
    $who = (string)($_GET['who'] ?? 'scoped');
    readInstallResponder($db, $calls, $who);
    $user = (new User())->set('id', 3)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    $perms = 'star' === $who ? ['*'] : ['host.view', 'group.view'];
    if ('dispatch' === (string)$_GET['mode']) {
        // The dispatcher asks for the route's own permission first.
        $perms[] = (string)\FOG\Auth\Authorization::resolveApiPermission(
            'indiv',
            (string)$_GET['cls']
        );
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    // A host task loads its host, whose fake MAC logs through FOGCore.
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $mode = (string)$_GET['mode'];
    $cls = (string)$_GET['cls'];
    $rid = (int)($_GET['id'] ?? 0);
    foreach (['snapinassociation', 'groupassociation', 'snapintask',
        'multicastsessionassociation', 'scheduledtask', 'agentwake'] as $name) {
        if (!in_array($name, Route::$validClasses, true)) {
            Route::$validClasses[] = $name;
        }
    }
    // What a read does, as the dispatcher calls it.
    $read = function ($route, $cls, $id) {
        Route::captureOwnerScopeRead($route, $cls);
        if ('indiv' === $route) {
            Route::indiv($cls, $id);
        } elseif ('active' === $route) {
            Route::active($cls);
        } elseif ('search' === $route) {
            Route::search($cls, (string)($_GET['term'] ?? 'a'));
        } elseif ('count' === $route) {
            Route::count($cls);
        } elseif ('names' === $route) {
            Route::names($cls);
        } elseif ('ids' === $route) {
            Route::ids($cls);
        } else {
            Route::listem($cls);
        }
    };
    $line = 'ALLOWED';
    $cap = function () {
        $v = fogScopeGet('ownerClass');
        return null === $v ? 'none' : $v;
    };
    // The statements run since a mark: query() ones, then prepared ones.
    $mark = function () use (&$calls, $db) {
        return [count($calls), count($db->pdo->log)];
    };
    $since = function ($at) use (&$calls, $db) {
        return array_merge(
            array_slice($calls, $at[0]),
            array_slice($db->pdo->log, $at[1])
        );
    };
    $phases = [];
    try {
        if ('dispatch' === $mode) {
            // The real path: router -> setMatches() -> runMatches(), which
            // is where the dispatcher captures the read. The request is
            // GET <uri>, and the router registers paths without the webroot.
            $define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
            $define->setAccessible(true);
            $router = Route::newDispatcher(
                function (\FastRoute\RouteCollector $r) use ($define) {
                    $define->invoke(null, $r);
                }
            );
            FogTestHarness::setStatic('Route', 'router', $router);
            FogTestHarness::setStatic(
                'Route',
                '_logicalRequestPath',
                (string)$_GET['uri']
            );
            FogTestHarness::setStatic('Route', '_webrootbase', '');
            Route::asValue(function () {
                Route::setMatches();
                Route::runMatches();
            });
        } elseif (in_array($mode, ['nested', 'nestednames'], true)) {
            // The capture is set for the route; an in-process getIds() or
            // getNames() runs first, as a group's member check does.
            $nestFn = 'nestednames' === $mode ? 'getNames' : 'getIds';
            Route::captureOwnerScopeRead('list', $cls);
            $start = $mark();
            Route::$nestFn($cls);
            $phases[] = [$nestFn, $since($start), $cap()];
            $start = $mark();
            Route::asValue(function () use ($cls) {
                Route::listem($cls);
            });
            $phases[] = ['listem', $since($start), $cap()];
            $start = $mark();
            Route::asValue(function () use ($cls) {
                Route::listem($cls);
            });
            $phases[] = ['again', $since($start), $cap()];
        } else {
            Route::asValue(function () use ($read, $mode, $cls, $rid) {
                $read($mode, $cls, $rid);
            });
        }
    } catch (\Throwable $e) {
        $line = ($e instanceof \RuntimeException ? 'STATUS ' : 'CRASH ')
            . $e->getCode() . ' ' . str_replace("\n", ' ', $e->getMessage());
    }
    echo $line . "\n";
    if (in_array($mode, ['nested', 'nestednames'], true)) {
        foreach ($phases as $p) {
            echo 'CAP ' . $p[0] . ' ' . $p[2] . "\n";
            foreach ($p[1] as $sql) {
                echo 'SQL ' . $p[0] . ' '
                    . preg_replace('/\s+/', ' ', trim($sql)) . "\n";
            }
        }
    } else {
        foreach ($since([0, 0]) as $sql) {
            echo 'SQL read ' . preg_replace('/\s+/', ' ', trim($sql)) . "\n";
        }
    }
    exit(0);
}

/**
 * Runs one read in a php-cgi child.
 *
 * stderr goes to a file, never a pipe read after stdout (#2721).
 *
 * @param string $mode  list, count, names, ids, indiv, active, search,
 *                      dispatch, nested or nestednames
 * @param string $cls   the class
 * @param int    $id    the id for indiv
 * @param string $who   scoped, star or nosites
 * @param array  $extra more query values: term (search), uri (dispatch)
 *
 * @return array [marker line, [phase, sql] list, CAP lines, raw output]
 */
function readRestCall($mode, $cls, $id = 0, $who = 'scoped', array $extra = [])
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
    $errFile = tempnam(sys_get_temp_dir(), 'assocread');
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
        return ['SPAWN FAILED', [], [], ''];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)@file_get_contents($errFile);
    @unlink($errFile);
    $line = 'NO MARKER';
    $sql = [];
    $caps = [];
    foreach (preg_split('/\r?\n/', $out) as $row) {
        $row = trim($row);
        if (preg_match('/^(STATUS|ALLOWED|CRASH)/', $row)) {
            $line = $row;
        } elseif (1 === preg_match('/^SQL (\w+) (.*)$/', $row, $m)) {
            $sql[] = [$m[1], $m[2]];
        } elseif (1 === preg_match('/^CAP (\w+) (\S+)$/', $row, $m)) {
            $caps[$m[1]] = $m[2];
        }
    }
    return [$line, $sql, $caps, $out . ' ' . $err];
}

/**
 * The statements of one phase that read a table, and whether they carry the
 * owner fragment on a column.
 *
 * @param array  $sql   readRestCall()'s [phase, sql] list
 * @param string $phase the phase
 * @param string $table the table the statement reads
 * @param string $col   the owner column
 *
 * @return array [statements, how many carry the fragment]
 */
function readFragmentCount(array $sql, $phase, $table, $col)
{
    $n = 0;
    $hit = 0;
    foreach ($sql as list($p, $text)) {
        // The class's own table, as the FROM of a row or count statement.
        if ($p !== $phase
            || 1 !== preg_match('/^SELECT .*FROM `' . $table . '`/', $text)
        ) {
            continue;
        }
        ++$n;
        if (false !== strpos($text, '`' . $col . '` IS NULL OR ')
            && 1 === preg_match('/`' . $col . '` = 0 OR /', $text)
        ) {
            ++$hit;
        }
    }
    return [$n, $hit];
}

/**
 * Like readFragmentCount(), for scheduledtask: its owner fragment is the
 * stIsGroup CASE, not an IS NULL test on one column.
 *
 * @param array  $sql   readRestCall()'s [phase, sql] list
 * @param string $phase the phase
 *
 * @return array [statements that read scheduledTasks, how many carry the CASE]
 */
function readCaseFragmentCount(array $sql, $phase)
{
    $n = 0;
    $hit = 0;
    foreach ($sql as list($p, $text)) {
        if ($p !== $phase
            || 1 !== preg_match('/^SELECT .*FROM `scheduledTasks`/', $text)
        ) {
            continue;
        }
        ++$n;
        if (1 === preg_match('/`scheduledTasks`\.`stIsGroup` = 1 AND [^|]*siteGroupMembers/', $text)) {
            ++$hit;
        }
    }
    return [$n, $hit];
}

/**
 * True when a marker line is a 404 whose body code ends in not_found.
 *
 * @param string $line the child's marker line
 *
 * @return bool
 */
function readIsNotFound($line)
{
    if (1 !== preg_match('/^STATUS (\d+) (.*)$/', $line, $m)) {
        return false;
    }
    $body = json_decode($m[2], true);
    return 404 === (int)$m[1] && is_array($body) && isset($body['code'])
        && 1 === preg_match('/not_found$/', (string)$body['code']);
}

$checks = new FogChecks();
// Only when php-cgi is missing: CI fails, a local box without it skips.
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('association-read-scope');
    $checks->skip("no php-cgi binary");
}

// --- 1. The list routes of snapinassociation carry the fragment -----------

foreach (['list', 'count', 'names', 'ids'] as $route) {
    list($line, $sql, , $raw) = readRestCall($route, 'snapinassociation');
    list($n, $hit) = readFragmentCount($sql, 'read', 'snapinAssoc', 'saHostID');
    // snapinassociation has no `name` field, so names answers {"data": []}
    // with no query at all (scorecard row 40): nothing to narrow.
    $none = 'names' === $route;
    $checks->check(
        "1. bounded $route of snapinassociation runs (got: $line)",
        0 === strpos($line, 'ALLOWED') && ($none ? 0 === $n : $n > 0)
    );
    $checks->check(
        "1. bounded $route of snapinassociation: every query ($n) carries the"
        . " owner fragment on hostID ($hit)",
        $none ? 0 === $n : ($n > 0 && $hit === $n)
    );
}
// scheduledtask has a name (stName), so its names route still runs a query,
// and the query carries the owner fragment (the stIsGroup CASE).
list($line, $sql) = readRestCall('names', 'scheduledtask');
list($n, $hit) = readCaseFragmentCount($sql, 'read');
$checks->check(
    "1. bounded names of scheduledtask runs a query ($line, $n queries)",
    0 === strpos($line, 'ALLOWED') && $n > 0
);
$checks->check(
    "1. bounded names of scheduledtask: every query ($n) carries the owner fragment ($hit)",
    $n > 0 && $hit === $n
);
// The row query and the count query of a list are both narrowed.
list($line, $sql) = readRestCall('list', 'snapinassociation');
$rowQ = 0;
$countQ = 0;
foreach ($sql as list(, $text)) {
    if (false !== strpos($text, '`saHostID` IS NULL OR ')
        && 1 === preg_match('/^SELECT .*FROM `snapinAssoc`/', $text)
    ) {
        false !== strpos($text, 'COUNT(') ? ++$countQ : ++$rowQ;
    }
}
$checks->check('1. list: the row query carries the fragment', $rowQ > 0);
$checks->check('1. list: the count query carries the fragment', $countQ > 0);
// The fragment judges the host by the host scope.
$checks->check(
    '1. the hostID fragment names the host scope',
    1 === preg_match(
        '/`saHostID` IS NULL OR [^|]*`saHostID` = 0 OR [^|]*siteHostMembers/',
        implode("\n", array_column($sql, 1))
    )
);

// --- 2. snapinassociation/<id> ---------------------------------------------

list($line) = readRestCall('indiv', 'snapinassociation', 12);
$checks->check(
    "2. snapinassociation/12 (host 5, out of scope) is 404 not_found ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'snapinassociation', 11);
$checks->check(
    "2. snapinassociation/11 (host 1, in scope) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
// The body of a hidden row is the body of a missing row.
list($hidden) = readRestCall('indiv', 'snapinassociation', 12);
list($missing) = readRestCall('indiv', 'snapinassociation', 99);
$checks->check(
    "2. a hidden row answers as a missing row ($hidden / $missing)",
    readIsNotFound($hidden) && $hidden === $missing
);

// --- 3. groupassociation/<id>: the group counts too ------------------------

list($line) = readRestCall('indiv', 'groupassociation', 22);
$checks->check(
    "3. groupassociation/22 (host in, group 11 out) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'groupassociation', 23);
$checks->check(
    "3. groupassociation/23 (host 5 out, group in) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'groupassociation', 21);
$checks->check(
    "3. groupassociation/21 (host and group in scope) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line, $sql) = readRestCall('list', 'groupassociation');
list($n, $hitH) = readFragmentCount($sql, 'read', 'groupMembers', 'gmHostID');
list(, $hitG) = readFragmentCount($sql, 'read', 'groupMembers', 'gmGroupID');
$checks->check(
    '3. the groupassociation list carries a fragment on hostID and groupID',
    $n > 0 && $hitH === $n && $hitG === $n
);

// --- 4. The hop: snapintask and multicastsessionassociation ----------------

list($line) = readRestCall('indiv', 'snapintask', 32);
$checks->check(
    "4. snapintask/32 (job on host 5) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'snapintask', 31);
$checks->check(
    "4. snapintask/31 (job on host 1) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line) = readRestCall('indiv', 'multicastsessionassociation', 42);
$checks->check(
    "4. multicastsessionassociation/42 (task on host 5) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'multicastsessionassociation', 41);
$checks->check(
    "4. multicastsessionassociation/41 (task on host 1) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line, $sql) = readRestCall('list', 'snapintask');
$text = implode("\n", array_column($sql, 1));
$checks->check(
    '4. the snapintask list judges the job host in a subquery',
    false !== strpos($text, '(SELECT `sjHostID` FROM `snapinJobs` WHERE `sjID` = ')
);
list($line, $sql) = readRestCall('list', 'multicastsessionassociation');
$text = implode("\n", array_column($sql, 1));
$checks->check(
    '4. the multicastsessionassociation list judges the task host in a subquery',
    false !== strpos($text, '(SELECT `taskHostID` FROM `tasks` WHERE `taskID` = ')
);

// --- 5. scheduledtask: a group task is judged as a group -------------------

list($line) = readRestCall('indiv', 'scheduledtask', 51);
$checks->check(
    "5. scheduledtask/51 (group task, group 11 out) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'scheduledtask', 52);
$checks->check(
    "5. scheduledtask/52 (group task, group 10 in) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line) = readRestCall('indiv', 'scheduledtask', 53);
$checks->check(
    "5. scheduledtask/53 (host task, host 1 in) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line) = readRestCall('indiv', 'scheduledtask', 54);
$checks->check(
    "5. scheduledtask/54 (host task, host 5 out) is 404 ($line)",
    readIsNotFound($line)
);
list($line, $sql) = readRestCall('list', 'scheduledtask');
$text = implode("\n", array_column($sql, 1));
$checks->check(
    '5. the scheduledtask list has both arms of the stIsGroup case',
    1 === preg_match(
        '/`stIsGroup` = 1 AND [^|]*siteGroupMembers[^|]*\) OR '
        . '\(`scheduledTasks`\.`stIsGroup` <> 1 AND [^|]*siteHostMembers/',
        $text
    )
);

// --- 6. An unset reference does not hide the row ---------------------------

// A log row has no required field, so it can be valid with no host and no
// task. Row 72 on host 5 is the control: the same class is still narrowed.
list($line) = readRestCall('indiv', 'tasklog', 71);
$checks->check(
    "6. tasklog/71 (hostID 0, taskID 0) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);
list($line) = readRestCall('indiv', 'tasklog', 72);
$checks->check(
    "6. tasklog/72 (host 5 out of scope) is 404 ($line)",
    readIsNotFound($line)
);
list($line, $sql) = readRestCall('list', 'tasklog');
list($n, $hit) = readFragmentCount($sql, 'read', 'taskLog', 'logHostID');
$checks->check(
    "6. the tasklog list lets an unset host through ($hit of $n)",
    $n > 0 && $hit === $n
);

// --- 7. An unbounded caller sees no fragment and no 404 --------------------

foreach (['star', 'nosites'] as $who) {
    foreach (['list', 'count', 'names', 'ids'] as $route) {
        list($line, $sql) = readRestCall($route, 'snapinassociation', 0, $who);
        list($n, $hit) = readFragmentCount($sql, 'read', 'snapinAssoc', 'saHostID');
        $checks->check(
            "7. $who: $route of snapinassociation has no owner fragment"
            . " ($n queries, $hit with it)",
            0 === strpos($line, 'ALLOWED') && ('names' === $route ? 0 === $n : $n > 0) && 0 === $hit
        );
    }
    list($line, $sql) = readRestCall('names', 'scheduledtask', 0, $who);
    list($n, $hit) = readCaseFragmentCount($sql, 'read');
    $checks->check(
        "7. $who: names of scheduledtask has no owner fragment"
        . " ($n queries, $hit with it)",
        0 === strpos($line, 'ALLOWED') && $n > 0 && 0 === $hit
    );
    list($line) = readRestCall('indiv', 'snapinassociation', 12, $who);
    $checks->check(
        "7. $who: snapinassociation/12 (host 5) is 200 ($line)",
        0 === strpos($line, 'ALLOWED')
    );
    list($line) = readRestCall('indiv', 'snapintask', 32, $who);
    $checks->check(
        "7. $who: snapintask/32 (job on host 5) is 200 ($line)",
        0 === strpos($line, 'ALLOWED')
    );
}

// --- 8. A nested getIds() is not narrowed, and the capture is spent once ---

list($line, $sql, $caps) = readRestCall('nested', 'snapinassociation');
list($nNest, $hitNest) = readFragmentCount($sql, 'getIds', 'snapinAssoc', 'saHostID');
list($nOwn, $hitOwn) = readFragmentCount($sql, 'listem', 'snapinAssoc', 'saHostID');
list($nAgain, $hitAgain) = readFragmentCount($sql, 'again', 'snapinAssoc', 'saHostID');
$checks->check(
    "8. the nested getIds() read ran ($line, $nNest queries)",
    0 === strpos($line, 'ALLOWED') && $nNest > 0
);
$checks->check(
    "8. the nested getIds() builds SQL with no owner fragment ($hitNest)",
    0 === $hitNest
);
$checks->check(
    '8. the capture is still set after the nested getIds() ('
    . ($caps['getIds'] ?? 'missing') . ')',
    'snapinassociation' === ($caps['getIds'] ?? '')
);
$checks->check(
    "8. the route's own listem() after it is narrowed ($hitOwn of $nOwn)",
    $nOwn > 0 && $hitOwn === $nOwn
);
$checks->check(
    '8. the capture is spent once listem() consumed it ('
    . ($caps['listem'] ?? 'missing') . ')',
    'none' === ($caps['listem'] ?? '')
);
$checks->check(
    "8. a second listem() of the same class is narrowed too ($hitAgain of $nAgain)",
    $nAgain > 0 && $hitAgain === $nAgain
);

// --- 9. A class that is itself scoped gets no owner fragment ---------------

list($line, $sql) = readRestCall('list', 'host');
$text = implode("\n", array_column($sql, 1));
$checks->check(
    "9. the host list keeps its own site fragment ($line)",
    0 === strpos($line, 'ALLOWED') && false !== strpos($text, 'siteHostMembers')
);
$checks->check(
    '9. the host list gets no owner fragment from this change',
    false === strpos($text, '`hostID` IS NULL OR ')
        && false === strpos($text, ' = 0 OR ')
);

// --- 10. active and search answer through listem() too ---------------------

// The fake database cannot render a snapin task row, so the read may end in
// a date error after its list SQL ran. The SQL is what is judged here.
$hopText = '(SELECT `sjHostID` FROM `snapinJobs` WHERE `sjID` = `snapinTasks`.`stJobID`)';
list($line, $sql) = readRestCall('active', 'snapintask');
$text = implode("\n", array_column($sql, 1));
$checks->check(
    '10. bounded active of snapintask ran its list SQL',
    1 === preg_match('/FROM `snapinTasks` LEFT OUTER JOIN/', $text)
);
$checks->check(
    '10. bounded active of snapintask carries the hop fragment',
    false !== strpos($text, $hopText)
);
foreach (['star', 'nosites'] as $who) {
    list($line, $sql) = readRestCall('active', 'snapintask', 0, $who);
    $text = implode("\n", array_column($sql, 1));
    $checks->check(
        "10. $who: active of snapintask ran its list SQL with no hop fragment",
        1 === preg_match('/FROM `snapinTasks` LEFT OUTER JOIN/', $text)
            && false === strpos($text, '`sjHostID` FROM `snapinJobs` WHERE')
    );
}
list($line, $sql) = readRestCall(
    'search',
    'scheduledtask',
    0,
    'scoped',
    ['term' => 'a']
);
$text = implode("\n", array_column($sql, 1));
$checks->check(
    "10. bounded search of scheduledtask runs ($line)",
    0 === strpos($line, 'ALLOWED')
);
$checks->check(
    '10. bounded search of scheduledtask carries the stIsGroup CASE fragment',
    1 === preg_match(
        '/`scheduledTasks`\.`stIsGroup` = 1 AND [^|]*siteGroupMembers/',
        $text
    )
);

// --- 11. ids and names qualify the correlated outer column -----------------

foreach (['ids', 'names'] as $route) {
    // Neither class has a `name` field, so names answers {"data": []} with no
    // query (scorecard row 40): there is no column to qualify.
    list($line, $sql) = readRestCall($route, 'snapintask');
    $text = implode("\n", array_column($sql, 1));
    $checks->check(
        "11. bounded $route of snapintask qualifies the job column ($line)",
        0 === strpos($line, 'ALLOWED') && ('names' === $route
            ? false === strpos($text, '`snapinTasks`')
            : false !== strpos(
                $text,
                '(SELECT `sjHostID` FROM `snapinJobs` WHERE `sjID` = `snapinTasks`.`stJobID`)'
            ))
    );
    list($line, $sql) = readRestCall($route, 'multicastsessionassociation');
    $text = implode("\n", array_column($sql, 1));
    $checks->check(
        "11. bounded $route of multicastsessionassociation qualifies the task"
        . " column ($line)",
        0 === strpos($line, 'ALLOWED') && ('names' === $route
            ? false === strpos($text, '`multicastSessionsAssoc`')
            : false !== strpos(
                $text,
                '(SELECT `taskHostID` FROM `tasks` WHERE `taskID` = '
                . '`multicastSessionsAssoc`.`tID`)'
            ))
    );
}

// --- 12. A nested getNames() is not narrowed either ------------------------

list($line, $sql, $caps) = readRestCall('nestednames', 'snapinassociation');
list($nNest, $hitNest) = readFragmentCount($sql, 'getNames', 'snapinAssoc', 'saHostID');
list($nOwn, $hitOwn) = readFragmentCount($sql, 'listem', 'snapinAssoc', 'saHostID');
$checks->check(
    // snapinassociation has no `name` field: getNames() runs no query on it
    // (scorecard row 40), so there is nothing to carry a fragment.
    "12. the nested getNames() read ran ($line, $nNest queries)",
    0 === strpos($line, 'ALLOWED') && 0 === $nNest
);
$checks->check(
    "12. the nested getNames() builds SQL with no owner fragment ($hitNest)",
    0 === $hitNest
);
$checks->check(
    '12. the capture is still set after the nested getNames() ('
    . ($caps['getNames'] ?? 'missing') . ')',
    'snapinassociation' === ($caps['getNames'] ?? '')
);
$checks->check(
    "12. the route's own listem() after it is narrowed ($hitOwn of $nOwn)",
    $nOwn > 0 && $hitOwn === $nOwn
);

// scheduledtask has a name, so a nested getNames() on it runs a query, and
// that query carries no owner fragment.
list($line, $sql, $caps) = readRestCall('nestednames', 'scheduledtask');
list($nNest, $hitNest) = readCaseFragmentCount($sql, 'getNames');
$checks->check(
    "12. the nested getNames() of scheduledtask ran ($line, $nNest queries)",
    0 === strpos($line, 'ALLOWED') && $nNest > 0
);
$checks->check(
    "12. the nested getNames() of scheduledtask builds SQL with no owner fragment ($hitNest)",
    0 === $hitNest
);

// --- 13. agentwake: both host columns count --------------------------------

list($line, $sql) = readRestCall('list', 'agentwake');
list($n, $hitT) = readFragmentCount($sql, 'read', 'agentWake', 'awTargetID');
list(, $hitS) = readFragmentCount($sql, 'read', 'agentWake', 'awSenderID');
$checks->check(
    "13. the agentwake list carries a host fragment on targetID ($hitT of $n)"
    . " and senderID ($hitS)",
    0 === strpos($line, 'ALLOWED') && $n > 0 && $hitT === $n && $hitS === $n
);
list($line) = readRestCall('indiv', 'agentwake', 81);
$checks->check(
    "13. agentwake/81 (target host 5 out of scope) is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall('indiv', 'agentwake', 82);
$checks->check(
    "13. agentwake/82 (target and sender in scope) is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);

// --- 14. The real dispatcher captures the read -----------------------------

// router -> setMatches() -> runMatches(). Deleting the dispatcher's
// captureOwnerScopeRead() call leaves the row unjudged and this goes red.
list($line) = readRestCall(
    'dispatch',
    'snapinassociation',
    0,
    'scoped',
    ['uri' => '/snapinassociation/12']
);
$checks->check(
    "14. GET /snapinassociation/12 (host 5) through the dispatcher is 404 ($line)",
    readIsNotFound($line)
);
list($line) = readRestCall(
    'dispatch',
    'snapinassociation',
    0,
    'scoped',
    ['uri' => '/snapinassociation/11']
);
$checks->check(
    "14. GET /snapinassociation/11 (host 1) through the dispatcher is 200 ($line)",
    0 === strpos($line, 'ALLOWED')
);

$checks->finish();
