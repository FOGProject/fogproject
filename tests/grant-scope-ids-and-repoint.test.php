<?php
/**
 * A grant row cannot reach a host outside the user's sites by a fractional id
 * or by a re-point (#2708).
 *
 * Two paths went around the #2384 grant check, and the rules below close
 * them and the paths that followed:
 *
 *   - R1. The group grant key is cast with (int) in the compare. The model's
 *     required-id check already refuses "5.6" at save (500, no row), so this
 *     is not an open path. A bounded caller now gets a clean 400 earlier: the
 *     owner and item ids must be whole numbers on every grant class, on
 *     create, edit and join.
 *   - R2. The #2384 before/after key rule covers every group-keyed grant
 *     class (software, snapin, printer, module), through create, edit and
 *     the join pre-check, not only software.
 *   - R3. An edit or join row of a host-keyed grant class (software, snapin,
 *     printer, module, power management) whose STORED hostID is outside the
 *     caller's sites is refused with 404 when it changes any field, even
 *     when hostID itself stays put.
 *   - R4. A changed group key also checks the group the row is stored on.
 *   - R5. Any class whose stored row names a host (hostsoftware, a host MAC,
 *     a group membership, a scheduled host task) follows R3.
 *   - R6. A snapin task and a multicast session association reach their
 *     host through the job or task they store; the stored one and the one
 *     a change moves the row to both count.
 *   - R7. A REST DELETE of such a row follows the same rules (404 for another
 *     site's host, 403 for a grant on a mixed group). The host read of a hop
 *     row is unscoped. Only Route::delete() judges: in-process callers of
 *     deletemass() (Group::removeSoftware, the legacy client) are untouched.
 *
 * The user is in site 7, which holds hosts 1 and 2 and groups 1, 2, 3, 9 and
 * 10. Group 9 holds hosts 1 to 4 (mixed); group 10 holds hosts 1 and 2. Host
 * 5 is in another site. Group 11 holds hosts 1 and 2 but is outside the
 * caller's group scope (#2727, R8). Each REST call runs in a php-cgi
 * child (Route reads php://input) against a fake database, as
 * group-schedule-grant-refusal does. Only software has a REST route today, so the other group-keyed
 * classes are added to Route::$validClasses in the child, as a plugin's
 * hook may do.
 *
 * Usage: php tests/grant-scope-ids-and-repoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const GRANT_GROUP_MSG = 'This group has hosts outside your sites. A printer, '
    . 'snapin, software, module or bundle added to a group reaches every '
    . 'member, so you cannot add one to this group. Ask an administrator.';
const GRANT_WHOLE_MSG = 'A referenced id must be a whole number.';
const GRANT_GONE_MSG = 'A referenced object does not exist.';

/**
 * The grant classes: [table, id column, owner column, item column, item
 * field, owner field ('groupID' or 'hostID')].
 *
 * @return array class => spec
 */
function grantSpecs()
{
    return [
        'groupsoftwareassociation' => ['groupSoftwareAssoc', 'gswaID',
            'gswaGroupID', 'gswaSoftwareID', 'softwareID', 'groupID'],
        'groupsnapinassociation' => ['groupSnapinAssoc', 'gsaID',
            'gsaGroupID', 'gsaSnapinID', 'snapinID', 'groupID'],
        'groupprinterassociation' => ['groupPrinterAssoc', 'gpaID',
            'gpaGroupID', 'gpaPrinterID', 'printerID', 'groupID'],
        'groupmoduleassociation' => ['groupModuleAssoc', 'gmaID',
            'gmaGroupID', 'gmaModuleID', 'moduleID', 'groupID'],
        'softwareassociation' => ['softwareAssoc', 'swaID',
            'swaHostID', 'swaSoftwareID', 'softwareID', 'hostID'],
        'snapinassociation' => ['snapinAssoc', 'saID',
            'saHostID', 'saSnapinID', 'snapinID', 'hostID'],
        'printerassociation' => ['printerAssoc', 'paID',
            'paHostID', 'paPrinterID', 'printerID', 'hostID'],
        'moduleassociation' => ['moduleStatusByHost', 'msID',
            'msHostID', 'msModuleID', 'moduleID', 'hostID'],
    ];
}

/**
 * The stored grant rows, table => id => columns.
 *
 * A group-keyed row 70 belongs to group 10 (all members in the site) and row
 * 71 to group 9 (mixed); both hold item 5. A host-keyed row 80 belongs to
 * host 5 (another site) and row 81 to host 1; both hold item 5. Rows 1 to 3
 * are the ones a join loads (the bodies name ids 1, 2 and 3): the
 * second row is the one a scoped user may not change.
 *
 * @return array
 */
function grantStoredRows()
{
    $rows = [];
    foreach (grantSpecs() as $cls => $s) {
        $row = function ($id, $owner) use ($s) {
            return [$s[1] => $id, $s[2] => $owner, $s[3] => 5];
        };
        $rows[$s[0]] = 0 === strpos($cls, 'group')
            ? [
                1 => $row(1, 10), 2 => $row(2, 9), 3 => $row(3, 10),
                70 => $row(70, 10), 71 => $row(71, 9), 72 => $row(72, 11)
            ]
            : [
                1 => $row(1, 1), 2 => $row(2, 5), 3 => $row(3, 1),
                80 => $row(80, 5), 81 => $row(81, 1)
            ];
    }
    $power = function ($id, $host) {
        return [
            'pmID' => $id, 'pmHostID' => $host, 'pmMin' => '0',
            'pmHour' => '0', 'pmDom' => '*', 'pmMonth' => '*', 'pmDow' => '*',
            'pmOndemand' => 0, 'pmAction' => 'wol'
        ];
    };
    $rows['powerManagement'] = [
        1 => $power(1, 1), 2 => $power(2, 5), 3 => $power(3, 1),
        80 => $power(80, 5), 81 => $power(81, 1)
    ];
    // Not grants, but a row of a host all the same.
    $member = function ($id, $host) {
        return ['gmID' => $id, 'gmHostID' => $host, 'gmGroupID' => 10];
    };
    $rows['groupMembers'] = [
        80 => $member(80, 5), 81 => $member(81, 1)
    ];
    $mac = function ($id, $host) {
        return [
            'hmID' => $id, 'hmHostID' => $host, 'hmMAC' => '00:11:22:33:44:5'
                . $id % 10, 'hmDesc' => '', 'hmPending' => 0, 'hmPrimary' => 0,
            'hmIgnoreClient' => 0, 'hmIgnoreImaging' => 0
        ];
    };
    $rows['hostMAC'] = [80 => $mac(80, 5), 81 => $mac(81, 1)];
    $soft = function ($id, $host) {
        return [
            'hsID' => $id, 'hsHostID' => $host, 'hsName' => 'app',
            'hsSource' => 'msi', 'hsVersion' => '1'
        ];
    };
    $rows['hostSoftware'] = [80 => $soft(80, 5), 81 => $soft(81, 1)];
    // A scheduled task: 80 is on host 5 (another site), 82 on host 1, and 81
    // is a group task on group 10, whose members are all in the site.
    $sched = function ($id, $isGroup, $target) {
        return [
            'stID' => $id, 'stName' => 'job', 'stDesc' => '', 'stType' => 'C',
            'stTaskTypeID' => 4, 'stMinute' => '0', 'stHour' => '0',
            'stDOM' => '*', 'stMonth' => '*', 'stDOW' => '*',
            'stIsGroup' => $isGroup, 'stGroupHostID' => $target,
            'stShutDown' => 0, 'stActive' => 1, 'stImageID' => 0,
            'stCancelSnapins' => 0
        ];
    };
    $rows['scheduledTasks'] = [
        80 => $sched(80, 0, 5), 81 => $sched(81, 1, 10), 82 => $sched(82, 0, 1)
    ];
    // Hosts one hop away: a snapin job and a task each name their host, and
    // the snapin task and the multicast session association name the job
    // and the task. 50 and 60 are on host 5; 51 and 61 on host 1.
    $job = function ($id, $host) {
        return [
            'sjID' => $id, 'sjHostID' => $host, 'sjStateID' => 1,
            'sjAbortOnFail' => 0, 'sjCreateTime' => ''
        ];
    };
    $rows['snapinJobs'] = [50 => $job(50, 5), 51 => $job(51, 1)];
    $rows['tasks'] = [
        60 => ['taskID' => 60, 'taskHostID' => 5],
        61 => ['taskID' => 61, 'taskHostID' => 1]
    ];
    $stask = function ($id, $job) {
        return ['stID' => $id, 'stJobID' => $job, 'stSnapinID' => 5,
            'stState' => 1, 'stCheckinDate' => '2026-01-01 00:00:00',
            'stCompleteDate' => '2026-01-01 00:00:00'];
    };
    // Rows 1 to 3 are the ones a join loads; the second is on host 5.
    $rows['snapinTasks'] = [
        1 => $stask(1, 51), 2 => $stask(2, 50), 3 => $stask(3, 51),
        80 => $stask(80, 50), 81 => $stask(81, 51)
    ];
    $rows['multicastSessionsAssoc'] = [
        1 => ['msaID' => 1, 'msID' => 1, 'tID' => 61],
        2 => ['msaID' => 2, 'msID' => 1, 'tID' => 60],
        3 => ['msaID' => 3, 'msID' => 1, 'tID' => 61],
        80 => ['msaID' => 80, 'msID' => 1, 'tID' => 60],
        81 => ['msaID' => 81, 'msID' => 1, 'tID' => 61]
    ];
    // Every column of the model, so a load reads no missing key (a warning
    // on stderr fills the pipe the parent has not read yet).
    foreach ([
        'hostSoftware' => 'HostSoftware', 'scheduledTasks' => 'ScheduledTask',
        'snapinJobs' => 'SnapinJob', 'tasks' => 'Task',
        'snapinTasks' => 'SnapinTask',
        'multicastSessionsAssoc' => 'MulticastSessionAssociation'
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
 *
 * @return void
 */
function grantInstallResponder($db, array &$calls)
{
    $rows = grantStoredRows();
    // who=hidden: the scoped user, with every group-keyed row a join loads
    // (ids 1 to 3) stored on hidden group 11 (#2727). The bodies name ids 1
    // to 3, so the rows are moved instead of asked for.
    if ('hidden' === ($_GET['who'] ?? '')) {
        foreach (grantSpecs() as $hs) {
            if ('groupID' === $hs[5]) {
                foreach ([1, 2, 3] as $hid) {
                    $rows[$hs[0]][$hid][$hs[2]] = 11;
                }
            }
        }
    }
    $db->responder = function ($sql, $params) use (&$calls, $rows) {
        $calls[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
        // A bulk update's row query: the stored rows with an id it names. The
        // site clause is not applied, so the per-row refusals are what these
        // cases test.
        foreach ($rows as $table => $byId) {
            $column = array_key_first(reset($byId));
            $asked = fogFakeJoinIds($sql, $params, $table, $column);
            if (null === $asked) {
                continue;
            }
            $out = [];
            foreach ($byId as $id => $row) {
                if (in_array($id, $asked, true)) {
                    $out[] = [$column => $id];
                }
            }
            return $out;
        }
        // A read of a task or a snapin job that carries the request's site
        // scope fragment finds nothing, as the real database does for another
        // site's row: the hop read must carry none (#2708).
        if (false !== strpos($sql, 'siteHostMembers')
            && 1 === preg_match('/FROM `(tasks|snapinJobs)`/', $sql)
        ) {
            return [];
        }
        // Every multicast session holds one task, of host 1 (in site).
        if (0 === strpos($sql, 'SELECT DISTINCT `taskHostID` AS `hid`')) {
            return [['hid' => 1]];
        }
        // Group 9's software grant row, which Group::removeSoftware(9) takes.
        if (0 === strpos($sql, 'SELECT `gswaID` FROM `groupSoftwareAssoc`')) {
            return [['gswaID' => 71]];
        }
        if (0 === strpos($sql, 'SELECT `groupID`,`groupName` FROM `groups`')) {
            return [['groupID' => 9, 'groupName' => 'lab']];
        }
        // The grants a group already holds: group 9 holds item 5 of each.
        foreach (grantSpecs() as $cls => $s) {
            if (0 === strpos($cls, 'group')
                && 0 === strpos(
                    $sql,
                    'SELECT `' . $s[3] . '` FROM `' . $s[0] . '` WHERE `'
                    . $s[2] . '` = :where_0'
                )
            ) {
                return [[$s[3] => 5]];
            }
        }
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => 2];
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
        // One column of the stored rows whose own id the statement binds: what
        // getIds() reads for a delete (#2708).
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
                // The host-task filter: a group task is not selected.
                if (false !== strpos($sql, '`stIsGroup` =')
                    && !empty($row['stIsGroup'])
                ) {
                    continue;
                }
                if (in_array($id, $want, true) && isset($row[$m[1]])) {
                    $out[] = [$m[1] => $row[$m[1]]];
                }
            }
            return $out;
        }
        // A stored grant row: the ones whose id the statement binds.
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
        if (false !== strpos($sql, 'FROM `groups`')) {
            return [
                'groupID' => (int)($params[':id'] ?? $params['id'] ?? 9),
                'groupName' => 'lab', 'groupBuilding' => 0,
                'groupCreateBy' => '', 'groupDateTime' => '',
                'groupDesc' => '', 'groupExpectedHosts' => 0,
                'groupAutoSpeedSplit' => 0, 'groupInit' => '',
                'groupKernel' => '', 'groupKernelArgs' => '',
                'groupOrder' => '', 'groupPrimaryDisk' => ''
            ];
        }
        if (false !== strpos($sql, 'FROM `groupMembers`')) {
            $gid = 9;
            foreach ($params as $value) {
                if (is_numeric($value)) {
                    $gid = (int)$value;
                    break;
                }
            }
            // Groups 10 and 11 hold only hosts in the site; 11 is outside
            // the group scope (#2727).
            $hosts = in_array($gid, [10, 11], true) ? [1, 2] : [1, 2, 3, 4];
            $out = [];
            foreach ($hosts as $hostID) {
                $out[] = ['gmHostID' => $hostID, 'gmGroupID' => $gid];
            }
            return $out;
        }
        return null;
    };
}

// --- child mode: one Route call -------------------------------------------

if (isset($_GET['case'])) {
    FogTestHarness::boot('grant-scope-ids-child');
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );
    $db = FogTestHarness::fakeDb();
    $calls = [];
    grantInstallResponder($db, $calls);
    // 'anon' is the legacy client: no user, so no bound and no principal.
    $user = 'anon' === ($_GET['who'] ?? '')
        ? new User()
        : (new User())->set('id', 3)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    // Task type 4 is declared, and the scoped user may start it.
    FogTestHarness::setStatic('Authorization', '_taskTypes', [4 => 'Inventory']);
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => 'star' === ($_GET['who'] ?? '') ? ['*'] : ['host.view', 'group.view', 'tasktype.4']]
    );
    $call = (string)$_GET['case'];
    $cls = (string)$_GET['cls'];
    $rid = (int)($_GET['id'] ?? 0);
    // A plugin's hook may add a class; core lists only software.
    if (!in_array($cls, Route::$validClasses, true)) {
        Route::$validClasses[] = $cls;
    }
    $line = 'ALLOWED';
    try {
        Route::asValue(
            function () use ($call, $cls, $rid) {
                if ('create' === $call) {
                    Route::create($cls);
                } elseif ('edit' === $call) {
                    Route::edit($cls, $rid);
                } elseif ('delete' === $call) {
                    Route::delete($cls, $rid);
                } elseif ('removesoftware' === $call) {
                    // In process, as a page or a plugin calls it (#2708).
                    (new FOG\Items\Group($rid))->removeSoftware([5]);
                } elseif ('deletemass' === $call) {
                    // In process, as the legacy client's check-in calls it.
                    Route::deletemass($cls, ['hostID' => $rid]);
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
 * @param string $who    'scoped' (site 7) or 'star' (the '*' holder)
 *
 * @return array [marker line, WRITE lines, raw output]
 */
function grantRestCall($call, $cls, $id, $method, array $body, $who = 'scoped')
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
            ['case' => $call, 'cls' => $cls, 'id' => $id, 'who' => $who]
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'gsir-err-');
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
 * How many writes touch a table (an INSERT, or save()'s UPDATE).
 *
 * @param array  $writes grantRestCall()'s write lines
 * @param string $table  the table
 *
 * @return int
 */
function grantWritesTo(array $writes, $table)
{
    $n = 0;
    foreach ($writes as $w) {
        if (false !== strpos($w, 'INTO `' . $table . '`')
            || false !== strpos($w, 'UPDATE `' . $table . '` SET')
        ) {
            ++$n;
        }
    }
    return $n;
}

/**
 * How many DELETE statements hit a table.
 *
 * @param array  $writes grantRestCall()'s write lines
 * @param string $table  the table
 *
 * @return int
 */
function grantDeletesFrom(array $writes, $table)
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
 * True when a marker line is this status with exactly this message.
 *
 * @param string $line   the child's marker line
 * @param int    $status the HTTP status
 * @param string $msg    the `error` text
 *
 * @return bool
 */
function grantRefusedAs($line, $status, $msg)
{
    if (1 !== preg_match('/^STATUS (\d+) (.*)$/', $line, $m)) {
        return false;
    }
    $body = json_decode($m[2], true);
    return $status === (int)$m[1] && is_array($body)
        && isset($body['error']) && $msg === $body['error'];
}

/**
 * The status of a marker line, or -1.
 *
 * @param string $line the marker line
 *
 * @return int
 */
function grantStatusOf($line)
{
    return 1 === preg_match('/^STATUS (\d+)/', $line, $m) ? (int)$m[1] : -1;
}

FogTestHarness::boot('grant-scope-ids-and-repoint');
$t = new FogChecks();

foreach (grantSpecs() as $cls => $s) {
    list($table, , , , $itemField, $ownerField) = $s;
    $group = 'groupID' === $ownerField;
    // The owner a body may name freely: group 9 is mixed, host 1 is in site.
    $owner = $group ? 9 : 1;

    if ($group) {
        // --- R1: whole numbers ---------------------------------------------
        list($line, $w) = grantRestCall(
            'create',
            $cls,
            0,
            'POST',
            [$ownerField => 9, $itemField => '5.6']
        );
        $t->check(
            "R1 POST $cls {{$itemField}: \"5.6\"} on a mixed group: 400, no row",
            grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'create',
            $cls,
            0,
            'POST',
            [$ownerField => '9.5', $itemField => 5]
        );
        $t->check(
            "R1 POST $cls with a fractional $ownerField: 400, no row",
            grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            71,
            'PUT',
            [$itemField => '5.6']
        );
        $t->check(
            "R1 PUT $cls/71 {{$itemField}: \"5.6\"}: 400, no row",
            grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'joining',
            $cls,
            0,
            'PUT',
            ['ids' => [1, 2, 3], $itemField => '5.6']
        );
        $t->check(
            "R1 PUT $cls/join {{$itemField}: \"5.6\"}: 400, no row",
            grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
        );
        // A '*' user keeps today's behavior: no 400.
        list($line, $w) = grantRestCall(
            'create',
            $cls,
            0,
            'POST',
            [$ownerField => 9, $itemField => '5.6'],
            'star'
        );
        // Not the whole-number 400: the ORM's own save() check refuses it,
        // and the API answers that as a bad reference (#3392).
        $t->check(
            "R1 a '*' user's POST $cls with \"5.6\" is not refused by R1",
            !grantRefusedAs($line, 400, GRANT_WHOLE_MSG)
            && 403 !== grantStatusOf($line)
            && 0 === grantWritesTo($w, $table)
        );

        // --- R2: a new item on a mixed group --------------------------------
        list($line, $w) = grantRestCall(
            'create',
            $cls,
            0,
            'POST',
            [$ownerField => 9, $itemField => 6]
        );
        $t->check(
            "R2 POST $cls with a new item on a mixed group: 403, no row",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'create',
            $cls,
            0,
            'POST',
            [$ownerField => 10, $itemField => 6]
        );
        $t->check(
            "R2 POST $cls with a new item on an in-site group writes the row",
            403 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            71,
            'PUT',
            [$itemField => 6]
        );
        $t->check(
            "R2 PUT $cls/71 re-pointed to a new item on a mixed group: 403",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            70,
            'PUT',
            [$itemField => 6]
        );
        $t->check(
            "R2 PUT $cls/70 re-pointed on an in-site group writes the row",
            403 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'joining',
            $cls,
            0,
            'PUT',
            ['ids' => [1, 2, 3], $itemField => 6]
        );
        $t->check(
            "R2 PUT $cls/join: the second row is refused, none saved",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            71,
            'PUT',
            [$itemField => 6],
            'star'
        );
        $t->check(
            "R2 a '*' user's PUT $cls/71 with a new item writes the row",
            403 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
        );

        // --- R4: a changed key leaves a mixed STORED group ----------------------
        // Row 71 is on group 9 (a member outside the sites). Group 10 holds
        // the same item, so the new key alone reaches nothing new.
        list($line, $w) = grantRestCall('edit', $cls, 71, 'PUT', [$ownerField => 10]);
        $t->check(
            "R4 PUT $cls/71 moved off the mixed group 9 onto group 10: 403, no row",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            71,
            'PUT',
            [$ownerField => 10, $itemField => 6]
        );
        $t->check(
            "R4 PUT $cls/71 moved to group 10 with a swapped item: 403, no row",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall('edit', $cls, 70, 'PUT', [$ownerField => 10]);
        $t->check(
            "R4 PUT $cls/70 re-sending its own group 10 is not refused",
            403 !== grantStatusOf($line)
        );
        list($line, $w) = grantRestCall(
            'joining',
            $cls,
            0,
            'PUT',
            ['ids' => [1, 2, 3], $ownerField => 10]
        );
        $t->check(
            "R4 PUT $cls/join: the row stored on group 9 is refused, none saved",
            grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
        );
        list($line, $w) = grantRestCall(
            'edit',
            $cls,
            71,
            'PUT',
            [$ownerField => 10],
            'star'
        );
        $t->check(
            "R4 a '*' user's PUT $cls/71 moved to group 10 writes the row",
            403 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
        );
        continue;
    }

    // --- host-keyed -------------------------------------------------------
    list($line, $w) = grantRestCall(
        'create',
        $cls,
        0,
        'POST',
        [$ownerField => 1, $itemField => '5.6']
    );
    $t->check(
        "R1 POST $cls {{$itemField}: \"5.6\"}: 400, no row",
        grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        81,
        'PUT',
        [$itemField => '5.6']
    );
    $t->check(
        "R1 PUT $cls/81 {{$itemField}: \"5.6\"}: 400, no row",
        grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'joining',
        $cls,
        0,
        'PUT',
        ['ids' => [1, 2, 3], $itemField => '5.6']
    );
    $t->check(
        "R1 PUT $cls/join {{$itemField}: \"5.6\"}: 400, no row",
        grantRefusedAs($line, 400, GRANT_WHOLE_MSG) && 0 === grantWritesTo($w, $table)
    );

    // --- R3: a re-point on a row of an out-of-site host -----------------------
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        80,
        'PUT',
        [$itemField => 6]
    );
    $t->check(
        "R3 PUT $cls/80 (host 5, another site) changing $itemField: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        80,
        'PUT',
        [$itemField => 5, $ownerField => 5]
    );
    $t->check(
        "R3 PUT $cls/80 re-sending the stored values is not refused",
        404 !== grantStatusOf($line)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        81,
        'PUT',
        [$itemField => 6]
    );
    $t->check(
        "R3 PUT $cls/81 (host 1, in site) changing $itemField writes the row",
        404 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'joining',
        $cls,
        0,
        'PUT',
        ['ids' => [81, 80], $itemField => 6]
    );
    $t->check(
        "R3 PUT $cls/join with host 5's row second: 404, none saved",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'joining',
        $cls,
        0,
        'PUT',
        ['ids' => [1, 2, 3], $itemField => 6],
        'star'
    );
    $t->check(
        "R3 a '*' user's PUT $cls/join saves all three rows",
        404 !== grantStatusOf($line) && 3 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        80,
        'PUT',
        [$itemField => 6],
        'star'
    );
    $t->check(
        "R3 a '*' user's PUT $cls/80 writes the row",
        404 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
    );
}

// Power management has no item: any changed field is a change.
list($line, $w) = grantRestCall('edit', 'powermanagement', 80, 'PUT', ['min' => '5']);
$t->check(
    'R3 PUT powermanagement/80 (host 5, another site): 404, no row',
    grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, 'powerManagement')
);
list($line, $w) = grantRestCall('edit', 'powermanagement', 81, 'PUT', ['min' => '5']);
$t->check(
    'R3 PUT powermanagement/81 (host 1, in site) writes the row',
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'powerManagement')
);
list($line, $w) = grantRestCall(
    'joining',
    'powermanagement',
    0,
    'PUT',
    ['ids' => [1, 2, 3], 'min' => '5']
);
$t->check(
    'R3 PUT powermanagement/join with host 5\'s row second: 404, none saved',
    grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, 'powerManagement')
);
list($line, $w) = grantRestCall('edit', 'powermanagement', 80, 'PUT', ['min' => '5'], 'star');
$t->check(
    "R3 a '*' user's PUT powermanagement/80 writes the row",
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'powerManagement')
);

// Every class whose stored row names a host, not only the grants: a group
// membership (a re-pointed groupID would pull the host into the caller's
// group and its grants) and a host's MAC.
foreach ([
    'groupassociation' => ['groupMembers', 'groupID', 9],
    'macaddressassociation' => ['hostMAC', 'description', 'new text']
] as $cls => $spec) {
    list($table, $field, $value) = $spec;
    list($line, $w) = grantRestCall('edit', $cls, 80, 'PUT', [$field => $value]);
    $t->check(
        "R3 PUT $cls/80 (host 5, another site) changing $field: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG)
        && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall('edit', $cls, 81, 'PUT', [$field => $value]);
    $t->check(
        "R3 PUT $cls/81 (host 1, in site) changing $field writes the row",
        404 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        80,
        'PUT',
        [$field => $value],
        'star'
    );
    $t->check(
        "R3 a '*' user's PUT $cls/80 writes the row",
        404 !== grantStatusOf($line) && 1 === grantWritesTo($w, $table)
    );
}

// A null field is no change: the edit skips it, so the stored row of another
// site's host is left alone and the request is not refused.
list($line, $w) = grantRestCall(
    'edit',
    'softwareassociation',
    80,
    'PUT',
    ['softwareID' => null, 'hostID' => null]
);
$t->check(
    'R5 PUT softwareassociation/80 (host 5) with null fields is not refused',
    404 !== grantStatusOf($line)
);

// A host-ID class that is not a grant: a change to another site's host row.
list($line, $w) = grantRestCall('edit', 'hostsoftware', 80, 'PUT', ['name' => 'new']);
$t->check(
    'R5 PUT hostsoftware/80 (host 5, another site) changing name: 404, no row',
    grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, 'hostSoftware')
);
list($line, $w) = grantRestCall('edit', 'hostsoftware', 81, 'PUT', ['name' => 'new']);
$t->check(
    'R5 PUT hostsoftware/81 (host 1, in site) changing name writes the row',
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'hostSoftware')
);
list($line, $w) = grantRestCall('edit', 'hostsoftware', 80, 'PUT', ['name' => 'new'], 'star');
$t->check(
    "R5 a '*' user's PUT hostsoftware/80 writes the row",
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'hostSoftware')
);

// A scheduled task: a host task keeps its host in hostID; a group task keeps
// its group's id there, and is not read as a host.
list($line, $w) = grantRestCall('edit', 'scheduledtask', 80, 'PUT', ['description' => 'd']);
$t->check(
    'R5 PUT scheduledtask/80 (host task on host 5, another site): 404, no row',
    grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, 'scheduledTasks')
);
list($line, $w) = grantRestCall('edit', 'scheduledtask', 82, 'PUT', ['description' => 'd']);
$t->check(
    'R5 PUT scheduledtask/82 (host task on host 1, in site) writes the row',
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'scheduledTasks')
);
list($line, $w) = grantRestCall('edit', 'scheduledtask', 81, 'PUT', ['description' => 'd']);
$t->check(
    'R5 PUT scheduledtask/81 (group task on in-site group 10) keeps today\'s behavior',
    404 !== grantStatusOf($line) && 1 === grantWritesTo($w, 'scheduledTasks')
);

// A host one hop away: the row stores a job or a task, and that names the host.
$hops = [
    'snapintask' => ['snapinTasks', 'snapinID', 6, 'jobID', 50],
    'multicastsessionassociation' => ['multicastSessionsAssoc', 'msID', 2, 'taskID', 60]
];
foreach ($hops as $cls => $spec) {
    list($table, $field, $value, $hopField, $outsideHop) = $spec;
    list($line, $w) = grantRestCall('edit', $cls, 80, 'PUT', [$field => $value]);
    $t->check(
        "R6 PUT $cls/80 (host 5 through its $hopField) changing $field: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall('edit', $cls, 81, 'PUT', [$field => $value]);
    $t->check(
        "R6 PUT $cls/81 (host 1 through its $hopField) changing $field is not refused",
        404 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
    );
    list($line, $w) = grantRestCall(
        'edit',
        $cls,
        81,
        'PUT',
        [$hopField => $outsideHop]
    );
    $t->check(
        "R6 PUT $cls/81 re-pointed at host 5's $hopField: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    // The snapin task list runs its own joined query, which the fake database
    // does not answer, so its join is not driven here; it shares the check.
    if ('snapintask' !== $cls) {
        list($line, $w) = grantRestCall(
            'joining',
            $cls,
            0,
            'PUT',
            ['ids' => [1, 2, 3], $field => $value]
        );
        $t->check(
            "R6 PUT $cls/join with host 5's row second: 404, none saved",
            grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
        );
    }
    list($line, $w) = grantRestCall('edit', $cls, 80, 'PUT', [$field => $value], 'star');
    $t->check(
        "R6 a '*' user's PUT $cls/80 is not refused",
        404 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
    );
}

// --- R7: a delete is a change -----------------------------------------------
// A row of a host outside the sites is refused with 404; a row of a group
// with a member outside the sites, 403. Nothing is deleted on a refusal.
list($line, $w) = grantRestCall('delete', 'hostsoftware', 80, 'DELETE', []);
$t->check(
    'R7 DELETE hostsoftware/80 (host 5, another site): 404, no delete',
    // The class's own not-found body: a hidden row reads as a missing one.
    grantRefusedAs($line, 404, 'No such hostsoftware.')
    && 0 === grantDeletesFrom($w, 'hostSoftware')
);
list($line, $w) = grantRestCall('delete', 'hostsoftware', 81, 'DELETE', []);
$t->check(
    'R7 DELETE hostsoftware/81 (host 1, in site) deletes the row',
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'hostSoftware')
);
list($line, $w) = grantRestCall('delete', 'hostsoftware', 80, 'DELETE', [], 'star');
$t->check(
    "R7 a '*' user's DELETE hostsoftware/80 deletes the row",
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'hostSoftware')
);
list($line, $w) = grantRestCall('delete', 'groupsoftwareassociation', 71, 'DELETE', []);
$t->check(
    'R7 DELETE groupsoftwareassociation/71 (mixed group 9): 403, no delete',
    grantRefusedAs($line, 403, GRANT_GROUP_MSG)
    && 0 === grantDeletesFrom($w, 'groupSoftwareAssoc')
);
list($line, $w) = grantRestCall('delete', 'groupsoftwareassociation', 70, 'DELETE', []);
$t->check(
    'R7 DELETE groupsoftwareassociation/70 (in-site group 10) deletes the row',
    403 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'groupSoftwareAssoc')
);
list($line, $w) = grantRestCall('delete', 'groupsoftwareassociation', 71, 'DELETE', [], 'star');
$t->check(
    "R7 a '*' user's DELETE groupsoftwareassociation/71 deletes the row",
    403 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'groupSoftwareAssoc')
);
list($line, $w) = grantRestCall('delete', 'snapintask', 80, 'DELETE', []);
$t->check(
    'R7 DELETE snapintask/80 (job on host 5, another site): 404, no delete',
    // The class's own not-found body: a hidden row reads as a missing one.
    grantRefusedAs($line, 404, 'No such snapintask.')
    && 0 === grantDeletesFrom($w, 'snapinTasks')
);
list($line, $w) = grantRestCall('delete', 'snapintask', 81, 'DELETE', []);
$t->check(
    'R7 DELETE snapintask/81 (job on host 1, in site) deletes the row',
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'snapinTasks')
);
list($line, $w) = grantRestCall('delete', 'snapintask', 80, 'DELETE', [], 'star');
$t->check(
    "R7 a '*' user's DELETE snapintask/80 deletes the row",
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'snapinTasks')
);
list($line, $w) = grantRestCall('delete', 'scheduledtask', 80, 'DELETE', []);
$t->check(
    'R7 DELETE scheduledtask/80 (host task on host 5): 404, no delete',
    // The class's own not-found body: a hidden row reads as a missing one.
    grantRefusedAs($line, 404, 'No such scheduledtask.')
    && 0 === grantDeletesFrom($w, 'scheduledTasks')
);
list($line, $w) = grantRestCall('delete', 'scheduledtask', 81, 'DELETE', []);
$t->check(
    'R7 DELETE scheduledtask/81 (group task) keeps today\'s behavior',
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'scheduledTasks')
);

// A multicast session association reaches its host through the task it
// stores. The task read must carry no scope fragment: the fake database
// returns nothing for a scoped read of a task, so a scoped read would let 80
// through.
list($line, $w) = grantRestCall('delete', 'multicastsessionassociation', 80, 'DELETE', []);
$t->check(
    'R7 DELETE multicastsessionassociation/80 (task on host 5): 404, no delete',
    // The class's own not-found body: a hidden row reads as a missing one.
    grantRefusedAs($line, 404, 'No such multicastsessionassociation.')
    && 0 === grantDeletesFrom($w, 'multicastSessionsAssoc')
);
list($line, $w) = grantRestCall('delete', 'multicastsessionassociation', 81, 'DELETE', []);
$t->check(
    'R7 DELETE multicastsessionassociation/81 (task on host 1) deletes the row',
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'multicastSessionsAssoc')
);
list($line, $w) = grantRestCall('delete', 'multicastsessionassociation', 80, 'DELETE', [], 'star');
$t->check(
    "R7 a '*' user's DELETE multicastsessionassociation/80 deletes the row",
    404 !== grantStatusOf($line) && 1 === grantDeletesFrom($w, 'multicastSessionsAssoc')
);

// --- R7: callers in process are not judged ----------------------------------
// Only the REST DELETE is gated. A page or a plugin removing a grant, and the
// legacy client's check-in, call deletemass() as they did before.
list($line, $w) = grantRestCall('removesoftware', 'groupsoftwareassociation', 9, 'DELETE', []);
$t->check(
    'R7 a bounded caller\'s Group::removeSoftware on mixed group 9 still deletes',
    403 !== grantStatusOf($line) && 404 !== grantStatusOf($line)
    && 1 === grantDeletesFrom($w, 'groupSoftwareAssoc')
);

// --- R8: a stored group outside the group scope is a 404 (#2727) -----------
// Row 72 is stored on group 11: outside the caller's group scope, with every
// host inside the caller's sites, so the members check alone passes it. A
// re-point or a delete is refused with 404 and writes nothing. A stored
// group in scope but mixed (row 71, group 9) keeps the 403 grant text.
foreach (grantSpecs() as $cls => $s) {
    list($table, , , , $itemField, $ownerField) = $s;
    if ('groupID' !== $ownerField) {
        continue;
    }
    list($line, $w) = grantRestCall('edit', $cls, 72, 'PUT', [$ownerField => 10]);
    $t->check(
        "R8 PUT $cls/72 moved off hidden group 11: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall('edit', $cls, 72, 'PUT', [$ownerField => 10], 'star');
    $t->check(
        "R8 a '*' user's PUT $cls/72 moves the row",
        404 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
        && 1 === grantWritesTo($w, $table)
    );
    // An edit that keeps the key still writes the hidden group's grant.
    list($line, $w) = grantRestCall('edit', $cls, 72, 'PUT', [$ownerField => 11]);
    $t->check(
        "R8 PUT $cls/72 keeping hidden group 11: 404, no row",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    // The same edit on an in-scope mixed group passes, as before.
    list($line, $w) = grantRestCall('edit', $cls, 71, 'PUT', [$ownerField => 9]);
    $t->check(
        "R8 PUT $cls/71 keeping in-scope mixed group 9 passes",
        // The fixture row holds only its key, so an unchanged edit may
        // write nothing; ALLOWED proves the child saved without a throw.
        0 === strpos($line, 'ALLOWED')
    );
    list($line, $w) = grantRestCall('edit', $cls, 71, 'PUT', [$ownerField => 10]);
    $t->check(
        "R8 PUT $cls/71 off in-scope mixed group 9 keeps the 403 grant text",
        grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'joining',
        $cls,
        0,
        'PUT',
        ['ids' => [1, 2, 3], $ownerField => 10],
        'hidden'
    );
    $t->check(
        "R8 PUT $cls/join re-pointing rows of hidden group 11: 404, none saved",
        grantRefusedAs($line, 404, GRANT_GONE_MSG) && 0 === grantWritesTo($w, $table)
    );
    list($line, $w) = grantRestCall(
        'joining',
        $cls,
        0,
        'PUT',
        ['ids' => [1, 2, 3], $ownerField => 10],
        'star'
    );
    $t->check(
        "R8 a '*' user's PUT $cls/join saves the rows",
        404 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
        && grantWritesTo($w, $table) > 0
    );
    list($line, $w) = grantRestCall('delete', $cls, 72, 'DELETE', []);
    $t->check(
        "R8 DELETE $cls/72 of hidden group 11: 404, no delete",
        // The class's own not-found body, as for a hidden host's row.
        grantRefusedAs($line, 404, "No such $cls.")
        && 0 === grantDeletesFrom($w, $table)
    );
    list($line, $w) = grantRestCall('delete', $cls, 72, 'DELETE', [], 'star');
    $t->check(
        "R8 a '*' user's DELETE $cls/72 deletes the row",
        404 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
        && 1 === grantDeletesFrom($w, $table)
    );
    list($line, $w) = grantRestCall('delete', $cls, 71, 'DELETE', []);
    $t->check(
        "R8 DELETE $cls/71 of in-scope mixed group 9 keeps the 403 grant text",
        grantRefusedAs($line, 403, GRANT_GROUP_MSG) && 0 === grantDeletesFrom($w, $table)
    );
}

$t->finish();
