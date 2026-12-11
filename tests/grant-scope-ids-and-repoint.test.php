<?php
/**
 * A grant row cannot reach a host outside the user's sites by a fractional id
 * or by a re-point (#2708).
 *
 * Two paths went around the #2384 grant check:
 *
 *   - R1. The group grant key was cast with (int) while the row stored the
 *     raw value, which MySQL rounds. A group with an outside member that held
 *     software 5 took {softwareID: "5.6"} as "software 5, already held", and
 *     the row stored software 6. A bounded caller now needs whole-number
 *     owner and item ids on every grant class, on create, edit and join.
 *   - R2. The #2384 before/after key rule covers every group-keyed grant
 *     class (software, snapin, printer, module), through create, edit and
 *     the join pre-check, not only software.
 *   - R3. An edit or join row of a host-keyed grant class (software, snapin,
 *     printer, module, power management) whose STORED hostID is outside the
 *     caller's sites is refused with 404 when it changes any field, even
 *     when hostID itself stays put.
 *
 * The user is in site 7, which holds hosts 1 and 2 and groups 1, 2, 3, 9 and
 * 10. Group 9 holds hosts 1 to 4 (mixed); group 10 holds hosts 1 and 2. Host
 * 5 is in another site. Each REST call runs in a php-cgi child (Route reads
 * php://input) against a fake database, as group-schedule-grant-refusal
 * does. Only software has a REST route today, so the other group-keyed
 * classes are added to Route::$validClasses in the child, as a plugin's
 * hook may do.
 *
 * Usage: php tests/grant-scope-ids-and-repoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

const GRANT_GROUP_MSG = 'This group has hosts outside your sites. A printer, '
    . 'snapin, software or module added to a group reaches every member, so '
    . 'you cannot add one to this group. Ask an administrator.';
const GRANT_WHOLE_MSG = 'A referenced id must be a whole number.';
const GRANT_GONE_MSG = 'A referenced object does not exist.';

/**
 * The grant classes: [table, id column, owner column, item column, item field].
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
 * are the ones a join loads (the fake database lists ids 1, 2 and 3): the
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
                70 => $row(70, 10), 71 => $row(71, 9)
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
    $db->responder = function ($sql, $params) use (&$calls, $rows) {
        $calls[] = [preg_replace('/\s+/', ' ', trim($sql)), $params];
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
            $hosts = 10 === $gid ? [1, 2] : [1, 2, 3, 4];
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
    $user = (new User())->set('id', 3)->set('name', 'scoped');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [3 => 'star' === ($_GET['who'] ?? '') ? ['*'] : ['host.view', 'group.view']]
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
        if (isset($_GET['dbg'])) {
            echo 'SQL ' . $c[0] . ' ' . json_encode($c[1]) . "\n";
        }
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
    $proc = proc_open(
        [$bin, '-q'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['SPAWN FAILED', [], ''];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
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
        // Not the whole-number 400: the ORM's own save() check answers (500).
        $t->check(
            "R1 a '*' user's POST $cls with \"5.6\" is not refused by R1",
            400 !== grantStatusOf($line) && 403 !== grantStatusOf($line)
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

$t->finish();
