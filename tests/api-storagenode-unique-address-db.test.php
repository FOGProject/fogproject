<?php
/**
 * A storage node create or edit refuses another node's address (#2965).
 *
 * Two nodes with one address make "which node is this" depend on which row is
 * read first. The create page, the edit page and the REST create and edit all
 * call StorageNode::addressRefusal(). This test drives the REST routes through
 * the real router (a php-cgi child) against a real scratch database
 * (tests/lib/api-write-safety-db.php):
 *
 *  - POST with an address another node holds: 409, a message that names no
 *    node (a caller may not read every node), and no row is added. The match ignores case and surrounding space;
 *  - PUT that moves a node onto another node's address: 409, row unchanged;
 *  - controls: a free address, the node's own address sent again, and a node
 *    that is already a duplicate saving another field, all answer 2xx.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-storagenode-unique-address-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api storagenode unique address: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn();
};
$row = static function ($id) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = ' . (int)$id)->fetch(\PDO::FETCH_ASSOC));
};
$addNode = static function ($name, $ip) use ($pdo) {
    $pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
    $pdo->prepare(
        "INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, "
        . "`ngmHostname`, `ngmUser`, `ngmPass`, `ngmSshPort`, `ngmFtpPort`, `ngmIsEnabled`) "
        . "VALUES (?, 1, '/images', '/images', ?, 'fogproject', 'oldpass', 22, 21, '1')"
    )->execute([$name, $ip]);

    return (int)$pdo->lastInsertId();
};
$message = 'Another storage node already uses this address.';

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $first = $addNode('first', 'Node.Example.Test');
    $second = $addNode('second', '192.0.2.2');
    $newBody = static function ($name, $ip) {
        return json_encode([
            'name' => $name, 'ip' => $ip, 'storagegroupID' => 1,
            'path' => '/images', 'ftppath' => '/images',
            'user' => 'fogproject', 'pass' => 'pw', 'isEnabled' => 1,
        ]);
    };

    // Create: the same address, then the same with case and space changed.
    foreach (['Node.Example.Test', '  node.example.test '] as $ip) {
        $r = $req('POST', $prefix . '/storagenode', $newBody('third', $ip));
        $out = json_decode($r['body'], true) ?: [];
        $t->check("$label: create with '$ip' answers 409 (got {$r['status']})", 409 === $r['status']);
        $t->check("$label: create with '$ip' answers the generic message", $message === ($out['error'] ?? null));
        $t->check(
            "$label: create with '$ip' puts ip in errors as resource.duplicate",
            'ip' === ($out['errors'][0]['field'] ?? null)
            && 'resource.duplicate' === ($out['errors'][0]['code'] ?? null)
        );
        $t->check("$label: create with '$ip' adds no row", 2 === $count());
    }
    // Control: a free address is created.
    $r = $req('POST', $prefix . '/storagenode', $newBody('third', '192.0.2.3'));
    $t->check("$label control: a free address is created (got {$r['status']})", 201 === $r['status'] || 200 === $r['status']);
    $t->check("$label control: the row is added", 3 === $count());
    $pdo->exec("DELETE FROM `nfsGroupMembers` WHERE `ngmMemberName` = 'third'");

    // Edit: moving the second node onto the first one's address.
    $before = $row($second);
    $r = $req('PUT', $prefix . '/storagenode/' . $second, json_encode(['ip' => 'NODE.example.test', 'pass' => 'pw']));
    $out = json_decode($r['body'], true) ?: [];
    $t->check("$label: edit onto another node's address answers 409 (got {$r['status']})", 409 === $r['status']);
    $t->check("$label: edit answers the generic message", $message === ($out['error'] ?? null));
    $t->check("$label: edit leaves the node unchanged", $before === $row($second));
    // Controls: the node's own address, and a free address.
    $r = $req('PUT', $prefix . '/storagenode/' . $second, json_encode(['ip' => '192.0.2.2', 'maxClients' => 3]));
    $t->check("$label control: its own address sent again answers 200 (got {$r['status']})", 200 === $r['status']);
    $r = $req('PUT', $prefix . '/storagenode/' . $second, json_encode(['ip' => '192.0.2.22', 'pass' => 'pw']));
    $t->check("$label control: a free address answers 200 (got {$r['status']})", 200 === $r['status']);

    // A node that is already a duplicate can save another field.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = 'Node.Example.Test' WHERE `ngmID` = " . (int)$second);
    $r = $req('PUT', $prefix . '/storagenode/' . $second, json_encode(['maxClients' => 4, 'ip' => 'Node.Example.Test']));
    $t->check("$label control: an existing duplicate saves another field (got {$r['status']})", 200 === $r['status']);
}

$t->finish();
