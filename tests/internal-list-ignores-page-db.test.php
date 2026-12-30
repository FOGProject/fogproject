<?php
/**
 * A list that FOG reads for its own work ignores the page of the request.
 *
 * Route::listem() takes `length` and `start` from the request. Three callers
 * need every row and not a page of them: the master and the optimal pick of a
 * storage group, and the bulk create of groups. On page 2 of the storage
 * groups, each group listed its nodes from position 1 on, found no master,
 * and named another node. A bulk create with `?length=1` added the hosts to
 * the first group only.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/internal-list-ignores-page-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP internal list ignores page: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows leave out the columns that have no default.
$pdo->exec("SET SESSION sql_mode = ''");
$req = static function ($method, $uri, $body = '') use ($db) {
    $r = wsafeRequest(__FILE__, $db, $method, $uri, $body);

    return [$r['status'], json_decode($r['body'], true) ?: []];
};

// Two storage groups. In each, the master is the second node, so the fallback
// (the first node) is a wrong answer that shows. Port 9 of the loopback
// address refuses at once: no node is online, and an enabled master is still
// the right pick.
$node = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`, '
    . '`ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`) '
    . "VALUES (?, ?, ?, '1', '127.0.0.1:9', 10, '/images', '/images', 'x', 'x')"
);
foreach ([1, 2] as $group) {
    $pdo->prepare('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (?, ?)')->execute([$group, 'group' . $group]);
    $node->execute(['first' . $group, $group, '0']);
    $node->execute(['master' . $group, $group, '1']);
}
$masters = static function (array $body) {
    $out = [];
    foreach ($body['data'] ?? [] as $row) {
        $out[$row['name']] = $row['masternode']['name'] ?? null;
    }
    ksort($out);

    return $out;
};
list($status, $body) = $req('GET', '/fog/storagegroup');
$t->check(
    'control: the whole list names the master of each group: ' . json_encode($masters($body)),
    200 === $status && ['group1' => 'master1', 'group2' => 'master2'] === $masters($body)
);
foreach ([0, 1] as $start) {
    list($status, $body) = $req('GET', '/fog/storagegroup?length=1&start=' . $start);
    $rows = $masters($body);
    $name = (string)key($rows);
    $t->check(
        "page $start of the list names the master of its group: " . json_encode($rows),
        200 === $status && 1 === count($rows) && [$name => str_replace('group', 'master', $name)] === $rows
    );
}

// The bulk create of groups, with a page in the query string.
$pdo->exec("INSERT INTO `hosts` (`hostName`) VALUES ('pc1')");
$host = (int)$pdo->lastInsertId();
$members = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `groupName` FROM `groups` JOIN `groupMembers` ON `gmGroupID` = `groupID` ORDER BY `groupName`'
    )->fetchAll(\PDO::FETCH_COLUMN);
};
list($status) = $req(
    'POST',
    '/fog/group/join?length=1',
    json_encode(['names' => ['lab1', 'lab2'], 'hosts' => [$host]])
);
$t->check(
    'a bulk create adds the hosts to every group: ' . $status . ' ' . json_encode($members()),
    $status < 300 && ['lab1', 'lab2'] === $members()
);

$t->finish();
