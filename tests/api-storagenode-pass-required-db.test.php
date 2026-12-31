<?php
/**
 * A storage node edit that moves the node needs a new password (scorecard row 63).
 *
 * The edit page refuses a blank password with a changed address, user, SSH port
 * or FTP port, because the stored password would go to the new target. REST
 * did not: PUT /storagenode/{id} changed the address and kept the password.
 * The rule is now StorageNode::targetChangeRefusal(), which the page and
 * RouteEntityWrite::_applyEditFields() both call, so PUT /storagenode/{id} and
 * PUT /storagenode/join answer 400 with the page's message. The versioned
 * prefix answers every validation refusal 422 (ADR 0049), so on /api/v1 the
 * status is 422 validation.invalid.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php):
 *
 *  - ip, user, sshport or ftpport changed with no `pass`, or an empty one:
 *    400, the page's message, field `pass`, and the row is unchanged;
 *  - the same change with a new non-empty `pass`: 200, and it is stored;
 *  - an edit that moves nothing (another field, or the stored address sent
 *    again): 200;
 *  - the bulk edit applies the same rule, and a refusal changes no node.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-storagenode-pass-required-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api storagenode pass required: FOG_TEST_DSN not set\n";
    exit(0);
}

$message = 'Type the password again to change the node address, user, SSH port or FTP port.';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$row = static function ($id) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = ' . (int)$id)->fetch(\PDO::FETCH_ASSOC));
};
$dump = static function () use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `nfsGroupMembers` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
$seq = 0;
$addNode = static function () use ($pdo, &$seq) {
    $seq++;
    $pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
    $pdo->prepare(
        "INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, "
        . "`ngmHostname`, `ngmUser`, `ngmPass`, `ngmSshPort`, `ngmFtpPort`, `ngmIsEnabled`) "
        . "VALUES (?, 1, '/images', '/images', ?, 'fogproject', 'oldpass', 22, 21, '1')"
    )->execute(['node' . $seq, '192.0.2.' . $seq]);

    return (int)$pdo->lastInsertId();
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    // The versioned prefix answers a validation refusal 422 (ADR 0049).
    $refused = $v1 ? 422 : 400;
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $id = $addNode();
    $before = $row($id);

    // Each moved target, with no password and with an empty one: refused.
    $moves = [
        'ip' => ['ip' => '198.51.100.9'],
        'user' => ['user' => 'someoneelse'],
        'sshport' => ['sshport' => 2222],
        'ftpport' => ['ftpport' => 2121],
    ];
    foreach ($moves as $name => $change) {
        foreach (['no pass' => $change, 'empty pass' => $change + ['pass' => '']] as $how => $body) {
            $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode($body));
            $out = json_decode($r['body'], true) ?: [];
            $t->check("$label: changing $name with $how is refused with $refused", $refused === $r['status']);
            $t->check("$label: $name with $how gives the edit page's message", $message === ($out['error'] ?? null));
            $t->check("$label: $name with $how names the field pass", ['pass'] === array_column((array)($out['errors'] ?? []), 'field'));
            $t->check("$label: $name with $how leaves the node unchanged", $before === $row($id));
        }
    }
    // A password of only spaces is empty.
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['ip' => '198.51.100.9', 'pass' => '   ']));
    $t->check("$label: a spaces-only pass is refused with $refused", $refused === $r['status'] && $before === $row($id));
    $r = $req('PATCH', $prefix . '/storagenode/' . $id, json_encode(['ip' => '198.51.100.9']));
    $t->check("$label: PATCH is refused with $refused too", $refused === $r['status'] && $before === $row($id));

    // Controls: an edit that moves nothing is accepted.
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['maxClients' => 7]));
    $t->check("$label control: a field that is not a target answers 200", 200 === $r['status']);
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['ip' => $pdo->query('SELECT `ngmHostname` FROM `nfsGroupMembers` WHERE `ngmID` = ' . $id)->fetchColumn(), 'user' => 'fogproject', 'sshport' => 22, 'ftpport' => 21]));
    $t->check("$label control: the stored address, user and ports sent again answer 200", 200 === $r['status']);
    $t->check(
        "$label control: the password is still the stored one",
        'oldpass' === $pdo->query('SELECT `ngmPass` FROM `nfsGroupMembers` WHERE `ngmID` = ' . $id)->fetchColumn()
    );

    // Control: a new password with the move is accepted and stored.
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['ip' => '198.51.100.9', 'pass' => 'newpass']));
    $t->check("$label control: a new pass with a new address answers 200", 200 === $r['status']);
    $t->check(
        "$label control: the address and the password are stored",
        ['198.51.100.9', 'newpass'] === $pdo->query('SELECT `ngmHostname`, `ngmPass` FROM `nfsGroupMembers` WHERE `ngmID` = ' . $id)->fetch(\PDO::FETCH_NUM)
    );

    // A node with empty settings (#4571): it can be read, an edit that leaves
    // one empty names it, and an edit that fills them in repairs the node.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '', `ngmFTPPath` = '' WHERE `ngmID` = $id");
    $before = $row($id);
    $r = $req('GET', $prefix . '/storagenode/' . $id, '');
    $t->check("$label: a node with empty settings is read, got {$r['status']}", 200 === $r['status']);
    $r = $req('GET', $prefix . '/storagenode/424242', '');
    $t->check("$label: a node that is gone is not, got {$r['status']}", 404 === $r['status']);
    foreach (['ftppath,pass' => ['maxClients' => 3], 'ftppath' => ['pass' => 'again']] as $fields => $change) {
        $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode($change));
        $out = json_decode($r['body'], true) ?: [];
        $t->check("$label: an edit that leaves $fields empty is refused, got {$r['status']}", $refused === $r['status']);
        $t->check("$label: ... and names $fields", explode(',', $fields) === array_column((array)($out['errors'] ?? []), 'field'));
        $t->check("$label: ... and changes nothing", $before === $row($id));
    }
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['pass' => 'again', 'ftppath' => '/images']));
    $t->check("$label: an edit that fills them in answers 200, got {$r['status']}", 200 === $r['status']);
    $r = $req('PUT', $prefix . '/storagenode/' . $id, json_encode(['ftppath' => '']));
    $t->check("$label: a good node keeps its settings, got {$r['status']}", $refused === $r['status']);

    // The bulk edit: the same rule per node, and a refusal changes no node.
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $ids = [$addNode(), $addNode()];
    $before = $dump();
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'user' => 'someoneelse']));
    $out = json_decode($r['body'], true) ?: [];
    $t->check("$label join: a moved user with no pass is refused with $refused", $refused === $r['status']);
    $t->check("$label join: the message is the edit page's", $message === ($out['error'] ?? null));
    $t->check("$label join: no node changed", $before === $dump());
    // Node A keeps its address, node B moves, and both get a new maxClients.
    // A is saved first; B's refusal ends the request inside the transaction,
    // so A's change must roll back and the audit row must read `failed`.
    $keep = $pdo->query('SELECT `ngmHostname` FROM `nfsGroupMembers` WHERE `ngmID` = ' . $ids[0])->fetchColumn();
    $pdo->exec('DELETE FROM `auditLog`');
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'ip' => $keep, 'maxClients' => 9]));
    $t->check("$label join: A keeps its ip, B moves, with no pass, is refused with $refused", $refused === $r['status']);
    $t->check("$label join: A's maxClients is unchanged", $before === $dump());
    $outcomes = $pdo->query("SELECT `alOutcome` FROM `auditLog` ORDER BY `alID`")->fetchAll(\PDO::FETCH_COLUMN);
    $t->check("$label join: the audit row reads failed (" . implode(',', $outcomes) . ')', ['failed'] === $outcomes);
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'maxClients' => 5]));
    $t->check("$label join control: a field that is not a target answers 202", 202 === $r['status']);
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'user' => 'someoneelse', 'pass' => 'newpass']));
    $t->check("$label join control: a moved user with a new pass answers 202", 202 === $r['status']);
    // A broken node in the list (#4571): the same answers as for one node.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '' WHERE `ngmID` = {$ids[0]}");
    $before = $dump();
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'maxClients' => 6]));
    $out = json_decode($r['body'], true) ?: [];
    $t->check(
        "$label join: an edit that leaves pass empty is refused and names it, got {$r['status']}",
        $refused === $r['status'] && ['pass'] === array_column((array)($out['errors'] ?? []), 'field') && $before === $dump()
    );
    $r = $req('PUT', $prefix . '/storagenode/join', json_encode(['ids' => $ids, 'pass' => 'again']));
    $t->check("$label join: an edit that fills it in answers 202, got {$r['status']}", 202 === $r['status']);
}

// /api/v2 has its own handler: the same rule for a node with empty settings.
$pdo->exec('DELETE FROM `nfsGroupMembers`');
$id = $addNode();
$uri = '/fog/api/v2/storage-nodes/';
$req = static function ($method, $uri, $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
};
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '', `ngmFTPPath` = '' WHERE `ngmID` = $id");
$before = $row($id);
$r = $req('GET', $uri . $id, '');
$read = json_decode($r['body'], true) ?: [];
$t->check("v2: a node with empty settings is read, got {$r['status']}", 200 === $r['status'] && $id === ($read['id'] ?? null));
foreach (['GET' => '', 'PATCH' => '{"maxClients":3}'] as $method => $body) {
    $r = $req($method, $uri . '424242', $body);
    $t->check("v2: $method of a node that is gone, got {$r['status']}", 404 === $r['status']);
}
foreach ([
    'PATCH, both stay empty' => ['PATCH', ['maxClients' => 3], ['ftpPath', 'pass']],
    'PATCH, one stays empty' => ['PATCH', ['pass' => 'again'], ['ftpPath']],
    'PUT, both stay empty' => ['PUT', ['maxClients' => 3] + $read, ['ftpPath', 'pass']],
] as $what => list($method, $body, $fields)) {
    $r = $req($method, $uri . $id, json_encode($body));
    $named = array_column((array)((json_decode($r['body'], true) ?: [])['errors'] ?? []), 'field');
    sort($named);
    $t->check("v2: $what: 422 that names them, got {$r['status']} " . substr($r['body'], 0, 400), 422 === $r['status'] && $fields === $named);
    $t->check("v2: $what: nothing changes", $before === $row($id));
}
$r = $req('PATCH', $uri . $id, json_encode(['pass' => 'again', 'ftpPath' => '/images']));
$t->check("v2: a PATCH that fills them in answers 200, got {$r['status']} " . substr($r['body'], 0, 300), 200 === $r['status']);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '' WHERE `ngmID` = $id");
$r = $req('PUT', $uri . $id, json_encode(['ftpPath' => '/images'] + array_diff_key($read, ['etag' => 1])));
$t->check("v2: a PUT that fills it in answers 200, got {$r['status']} " . substr($r['body'], 0, 300), 200 === $r['status']);

$t->finish();
