<?php
/**
 * The API and the import refuse a replication address that cannot be used
 * (#4248, ADR 0076).
 *
 * The create, the edit and the bulk edit answer `validation.invalid` on the
 * field, under the name that the version of the API gives it. The status is
 * 400, and 422 on a versioned prefix, as for each wrong value (ADR 0049). A PUT
 * of v2 replaces the node and may leave both new fields out. The import
 * reports the row and makes the others. The rule is in StorageNode::save();
 * tests/edit-field-storagenode-db.test.php has each address that it refuses.
 *
 * Drives the real router against a real per-run database.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-storagenode-replication-address-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api storagenode replication address: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one')");
// Three machines. Node 3 uses 192.168.50.3 already.
$seed = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ([1 => '', 2 => '', 3 => '192.168.50.3'] as $id => $address) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`,'
            . ' `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmReplicationIP`)'
            . " VALUES ($id, 'node$id', 1, '1', '/images', '/images', '192.0.2.$id', 'u', 'p', 10, '$address')"
        );
    }
};
$stored = static function (string $name) use ($pdo) {
    $query = $pdo->prepare('SELECT `ngmReplicationIP`, `ngmReplicationFallback` FROM `nfsGroupMembers` WHERE `ngmMemberName` = ?');
    $query->execute([$name]);
    $row = $query->fetch(\PDO::FETCH_NUM);
    return false === $row ? null : [(string)$row[0], (int)$row[1]];
};
$send = static function (string $method, string $uri, array $body = []) use ($db): array {
    $v2 = false !== strpos($uri, '/api/v2/');
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        [] === $body ? '' : (string)json_encode($body),
        $v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : [],
        !$v2
    );
    return [$r['status'], (array)json_decode((string)$r['body'], true), $r['status'] . ' ' . substr((string)$r['body'], 0, 400)];
};
$bad = [
    'a hostname' => ['node.example.test', 'The replication address must be an IPv4 or IPv6 address, not a hostname'],
    'an address of another node' => ['192.168.50.3', 'Another storage node already uses this address.'],
];
$new = ['name' => 'new', 'path' => '/images', 'user' => 'u', 'pass' => 'p', 'ip' => '192.0.2.99'];
$old = $new + ['ftppath' => '/images', 'storagegroupID' => 1, 'isEnabled' => 1];
$v2New = $new + ['ftpPath' => '/images', 'storageGroupId' => 1, 'isEnabled' => true];

// The versions: path of a node, name of the field, a create body, the status of
// a refusal, and the method of an edit that names some fields only.
$versions = [
    '/fog' => ['/fog/storagenode', 'replicationIP', $old, 400, 'PUT'],
    '/fog/api/v1' => ['/fog/api/v1/storagenode', 'replicationIP', $old, 422, 'PUT'],
    '/fog/api/v2' => ['/fog/api/v2/storage-nodes', 'replicationIp', $v2New, 422, 'PATCH'],
];
foreach ($versions as $version => list($path, $field, $create, $status, $edit)) {
    list($on, $off) = '/fog/api/v2' === $version ? [true, false] : [1, 0];
    $seed();
    $refused = static function (string $what, array $got, string $message) use ($t, $version, $field, $status): void {
        $problem = array_values(array_filter((array)($got[1]['errors'] ?? []), static function ($entry) use ($field): bool {
            return $field === ($entry['field'] ?? '');
        }));
        $t->check(
            "$version $what is $status validation.invalid on $field: {$got[2]}",
            $status === $got[0] && 1 === count($problem) && 'validation.invalid' === ($problem[0]['code'] ?? '')
            && false !== strpos((string)json_encode($got[1], JSON_UNESCAPED_SLASHES), $message)
        );
    };
    foreach ($bad as $what => list($address, $message)) {
        $refused("a create with $what", $send('POST', $path, [$field => $address] + $create), $message);
        $t->check("$version and no node is made", null === $stored('new'));
        $refused("an edit with $what", $send($edit, "$path/1", [$field => $address]), $message);
        $t->check("$version and the node is unchanged", ['', 0] === $stored('node1'));
        if ('/fog/api/v2' !== $version) {
            $refused("a bulk edit with $what", $send('PUT', "$path/join", ['ids' => [1, 2], $field => $address]), $message);
            $t->check("$version and no node of it is changed", ['', 0] === $stored('node1') && ['', 0] === $stored('node2'));
        }
    }

    $got = $send('POST', $path, [$field => '2001:0DB8::0050', 'replicationFallback' => $on] + $create);
    $t->check("$version a create stores both fields: {$got[2]}", $got[0] < 300 && ['2001:db8::50', 1] === $stored('new'));
    $got = $send($edit, "$path/1", [$field => '192.168.50.1', 'replicationFallback' => $on]);
    $t->check("$version an edit stores both fields: {$got[2]}", 200 === $got[0] && ['192.168.50.1', 1] === $stored('node1'));
    $got = $send('GET', "$path/1");
    $t->check(
        "$version the answer has both fields: {$got[0]}",
        '192.168.50.1' === ($got[1][$field] ?? null) && 1 === (int)($got[1]['replicationFallback'] ?? 0)
    );
    $got = $send($edit, "$path/1", ['description' => 'other']);
    $t->check("$version an edit that names neither field keeps both: {$got[2]}", 200 === $got[0] && ['192.168.50.1', 1] === $stored('node1'));

    // A stored address that is no longer valid does not stop another field.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmReplicationIP` = '192.168.50.3' WHERE `ngmID` = 1");
    $got = $send($edit, "$path/1", ['description' => 'third', $field => '192.168.50.3']);
    $t->check("$version the stored address sent again is not checked: {$got[2]}", 200 === $got[0]);
    $got = $send($edit, "$path/1", [$field => '', 'replicationFallback' => $off]);
    $t->check("$version an edit clears both fields: {$got[2]}", 200 === $got[0] && ['', 0] === $stored('node1'));
}

// A PUT of v2 that an old client sends: every field but the two new ones.
$seed();
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmReplicationFallback` = 1 WHERE `ngmID` = 3");
$got = $send('GET', '/fog/api/v2/storage-nodes/3');
$body = ['description' => 'replaced', 'pass' => 'p', 'key' => ''] + $got[1];
foreach (['id', 'etag', 'tlsPin', 'replicationIp', 'replicationFallback'] as $left) {
    unset($body[$left]);
}
$got = $send('PUT', '/fog/api/v2/storage-nodes/3', $body);
$t->check("v2 a PUT that names neither field works and keeps both: {$got[2]}", 200 === $got[0] && ['192.168.50.3', 1] === $stored('node3'));
$got = $send('PUT', '/fog/api/v2/storage-nodes/3', ['replicationIp' => 'node.example.test'] + $body);
$t->check("v2 a PUT with a hostname is refused: {$got[2]}", 422 === $got[0] && ['192.168.50.3', 1] === $stored('node3'));

// The import makes the good row and reports the bad ones.
foreach (['/fog' => '/fog/storagenode/import', '/fog/api/v1' => '/fog/api/v1/storagenode/import'] as $version => $path) {
    $seed();
    $csv = "name,ip,storagegroupID,path,ftppath,user,pass,isEnabled,replicationIP,replicationFallback\n"
        . "imp1,192.0.2.51,1,/images,/images,u,p,1,node.example.test,1\n"
        . "imp2,192.0.2.52,1,/images,/images,u,p,1,192.168.50.3,1\n"
        . "imp3,192.0.2.53,1,/images,/images,u,p,1,192.168.50.53,1\n";
    $r = wsafeRequest(__FILE__, $db, 'POST', $path, $csv, ['CONTENT_TYPE' => 'text/csv']);
    $shown = $r['status'] . ' ' . substr((string)$r['body'], 0, 500);
    $t->check("$version the import refuses both bad rows: $shown", null === $stored('imp1') && null === $stored('imp2'));
    foreach ($bad as $what => list(, $message)) {
        $t->check("$version the import says why for $what", false !== strpos((string)$r['body'], $message));
    }
    $t->check("$version the import makes the good row with both fields", ['192.168.50.53', 1] === $stored('imp3'));
}

$t->finish();
