<?php
/**
 * The API gives a storage group no second enabled master node (#4582).
 *
 * Two masters replace each other's images. The rule is in StorageNode::save(),
 * so the create, the edit, the bulk edit and the import all have it. A server
 * that has two masters already can still save another field of them.
 *
 * Drives the real router against a real per-run database.
 *
 * Usage: FOG_TEST_DSN=... php tests/storage-group-one-master-api-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP one master for each storage group: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one'), (2, 'two')");
// The nodes of a case: ID => [group, master, enabled].
$seed = static function (array $nodes) use ($pdo) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($nodes as $id => list($group, $master, $enabled)) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES ($id, 'node$id', $group, '$master', '$enabled', '/images', '/images', '192.0.2.$id', 'u', 'p', 10)"
        );
    }
};
$masters = static function ($group = 1) use ($pdo) {
    return $pdo->query(
        "SELECT `ngmMemberName` FROM `nfsGroupMembers` WHERE `ngmGroupID` = $group AND `ngmIsMasterNode` = '1'"
        . " AND `ngmIsEnabled` = '1' ORDER BY `ngmID`"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$send = static function ($method, $uri, array $body) use ($db) {
    $r = wsafeRequest(__FILE__, $db, $method, $uri, json_encode($body));
    return [$r['status'], (array)json_decode((string)$r['body'], true), $r['status'] . ' ' . substr((string)$r['body'], 0, 300)];
};
$new = static function (array $more = []) {
    return $more + [
        'name' => 'new', 'ip' => '192.0.2.99', 'storagegroupID' => 1, 'path' => '/images', 'ftppath' => '/images',
        'user' => 'u', 'pass' => 'p', 'isEnabled' => 1, 'isMaster' => 1
    ];
};
$refusal = 'Storage node node1 is the master node of this storage group';

foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $refused = static function ($what, array $got, array $want, $group = 1) use ($t, $prefix, $refusal, $masters) {
        $t->check(
            "$prefix $what is 409 and names the other master: {$got[2]}",
            409 === $got[0] && 0 === strpos((string)($got[1]['error'] ?? ''), $refusal)
            && 'request.conflict' === ($got[1]['code'] ?? '')
        );
        $t->check("$prefix $what changes nothing: " . implode(',', $masters($group)), $want === $masters($group));
    };
    $two = [1 => [1, 1, 1], 2 => [1, 0, 1]];

    $seed($two);
    $refused('a new second master', $send('POST', "$prefix/storagenode", $new()), ['node1']);
    $t->check("$prefix and it is not stored", 2 === (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn());
    $refused('a node that becomes the second master', $send('PUT', "$prefix/storagenode/2", ['isMaster' => 1]), ['node1']);
    $refused('the same with a JSON true', $send('PUT', "$prefix/storagenode/2", ['isMaster' => true]), ['node1']);
    $refused('the same as a bulk edit', $send('PUT', "$prefix/storagenode/join", ['ids' => [2], 'isMaster' => 1]), ['node1']);
    foreach ([['isMaster' => 0], ['isEnabled' => 0], ['storagegroupID' => 2]] as $plain) {
        $got = $send('POST', "$prefix/storagenode", $new($plain));
        $t->check("$prefix a new node with " . json_encode($plain) . " is made: {$got[2]}", $got[0] < 300);
        $pdo->exec("DELETE FROM `nfsGroupMembers` WHERE `ngmMemberName` = 'new'");
    }
    $seed([1 => [1, 1, 1], 2 => [1, 1, 0]]);
    $refused('a disabled master that is enabled', $send('PUT', "$prefix/storagenode/2", ['isEnabled' => 1]), ['node1']);
    $seed([1 => [1, 1, 1], 2 => [2, 1, 1]]);
    $refused('a master that moves into the group', $send('PUT', "$prefix/storagenode/2", ['storagegroupID' => 1]), ['node1']);

    // The bulk edit gives two nodes the flag at once: none gets it.
    $seed([1 => [1, 0, 1], 2 => [1, 0, 1]]);
    $refused('two new masters in one bulk edit', $send('PUT', "$prefix/storagenode/join", ['ids' => [1, 2], 'isMaster' => 1]), []);

    // The switch with two requests.
    $seed($two);
    $off = $send('PUT', "$prefix/storagenode/1", ['isMaster' => 0]);
    $on = $send('PUT', "$prefix/storagenode/2", ['isMaster' => 1]);
    $t->check("$prefix the master changes with two requests: {$off[2]} {$on[2]}", 200 === $off[0] && 200 === $on[0] && ['node2'] === $masters());

    // A server that has two masters now.
    $seed([1 => [1, 1, 1], 2 => [1, 1, 1], 3 => [1, 0, 1]]);
    foreach ([1, 2] as $id) {
        $got = $send('PUT', "$prefix/storagenode/$id", ['maxClients' => 7, 'isMaster' => 1, 'isEnabled' => 1, 'storagegroupID' => 1]);
        $t->check("$prefix one of two old masters saves another field: {$got[2]}", 200 === $got[0]);
    }
    $refused('a third master', $send('PUT', "$prefix/storagenode/3", ['isMaster' => 1]), ['node1', 'node2']);
    $got = $send('PUT', "$prefix/storagenode/2", ['isMaster' => 0]);
    $t->check("$prefix one of them gives up the flag: {$got[2]}", 200 === $got[0] && ['node1'] === $masters());

    // The import reports the row, and makes the others.
    $seed($two);
    $csv = "name,ip,storagegroupID,path,ftppath,user,pass,isEnabled,isMaster\n"
        . "imp1,192.0.2.51,1,/images,/images,u,p,1,1\nimp2,192.0.2.52,1,/images,/images,u,p,1,0\n";
    $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/storagenode/import", $csv, ['CONTENT_TYPE' => 'text/csv']);
    $names = $pdo->query("SELECT `ngmMemberName` FROM `nfsGroupMembers` WHERE `ngmMemberName` LIKE 'imp%'")->fetchAll(\PDO::FETCH_COLUMN);
    $t->check(
        "$prefix an import refuses the row with a second master only: {$r['status']} " . substr((string)$r['body'], 0, 400),
        false !== strpos((string)$r['body'], $refusal) && ['imp2'] === $names && ['node1'] === $masters()
    );
}

// /api/v2 has its own names and its own handler. The rule is the same.
$v2 = static function ($method, $uri, array $body) use ($db) {
    $r = wsafeRequest(__FILE__, $db, $method, "/fog/api/v2/storage-nodes$uri", json_encode($body), ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
    return [$r['status'], (array)json_decode((string)$r['body'], true), $r['status'] . ' ' . substr((string)$r['body'], 0, 300)];
};
$create = ['name' => 'new', 'ip' => '192.0.2.99', 'storageGroupId' => 1, 'path' => '/images', 'ftpPath' => '/images', 'user' => 'u', 'pass' => 'p', 'isEnabled' => true];
$seed([1 => [1, 1, 1], 2 => [1, 0, 1], 3 => [1, 1, 0], 4 => [2, 1, 1]]);
$before = $masters(2);
foreach ([
    'a create' => ['POST', '', $create + ['isMaster' => true]],
    'a PATCH of the flag' => ['PATCH', '/2', ['isMaster' => true]],
    'a PATCH that enables a master' => ['PATCH', '/3', ['isEnabled' => true]],
    'a PATCH that moves a master' => ['PATCH', '/4', ['storageGroupId' => 1]]
] as $what => $request) {
    $got = $v2(...$request);
    $t->check(
        "v2 $what is 409 request.conflict and names the other master: {$got[2]}",
        409 === $got[0] && 'request.conflict' === ($got[1]['code'] ?? '') && 0 === strpos((string)($got[1]['detail'] ?? ''), $refusal)
            && ['node1'] === $masters() && $before === $masters(2)
    );
}
$got = $v2('POST', '', $create + ['isMaster' => false]);
$t->check("v2 a normal node is made: {$got[2]}", 201 === $got[0] && ['node1'] === $masters());

$t->finish();
