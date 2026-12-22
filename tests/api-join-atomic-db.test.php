<?php
/**
 * Bulk PUT /{class}/join runs in one transaction (scorecard row 66).
 *
 * Before: RouteJoining::_joiningUpdate() saved each object in turn. A unique clash on
 * object N answered 409 and left objects 1 to N-1 written, so a client read
 * "409" as "nothing changed" and was wrong.
 *
 * Now: one transaction. A clash on the third object rolls back the first two.
 *
 * The fixture is `powerManagement`, whose unique key `cron` is (host, min,
 * hour, dom, month, dow, action). The body sets `min` for three rows of three
 * hosts. A fourth row, outside the join, already holds the target value for
 * the THIRD host, so only the third save clashes.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - clash on the third object: 409 resource.duplicate, and the first two rows
 *    are as they were (the whole table is byte-identical);
 *  - no history row records a change that was rolled back;
 *  - control: no clash, all three rows change and the answer is 202.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-join-atomic-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api join atomic: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
$mins = static function (array $ids) use ($pdo) {
    $out = [];
    foreach ($ids as $id) {
        $out[] = $pdo->query('SELECT `pmMin` FROM `powerManagement` WHERE `pmID` = ' . (int)$id)->fetchColumn();
    }

    return $out;
};

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $pdo->exec('DELETE FROM `powerManagement`');
    $pdo->exec('DELETE FROM `history`');
    $pdo->exec('DELETE FROM `hosts`');
    $hosts = [];
    foreach ([1, 2, 3] as $n) {
        $pdo->prepare('INSERT INTO `hosts` (`hostName`) VALUES (?)')->execute(['pm' . $n . ($v1 ? 'v' : 'u')]);
        $hosts[] = (int)$pdo->lastInsertId();
    }
    $insert = $pdo->prepare(
        "INSERT INTO `powerManagement` (`pmHostID`, `pmMin`, `pmHour`, `pmDom`, `pmMonth`, `pmDow`, `pmAction`) "
        . "VALUES (?, ?, '1', '*', '*', '*', 'reboot')"
    );
    $ids = [];
    foreach ($hosts as $i => $host) {
        $insert->execute([$host, (string)($i + 1)]);
        $ids[] = (int)$pdo->lastInsertId();
    }
    // The rival: host three already holds min 9, so only the third clashes.
    $insert->execute([$hosts[2], '9']);
    $pdo->exec('DELETE FROM `history`');
    $before = $dump('powerManagement');

    $r = $req('PUT', $prefix . '/powermanagement/join', json_encode(['ids' => $ids, 'min' => '9']));
    $body = json_decode($r['body'], true) ?: [];
    $t->check("$label: a clash on the third object answers 409", 409 === $r['status']);
    $t->check("$label: the code is resource.duplicate", 'resource.duplicate' === ($body['code'] ?? ''));
    $t->check("$label: the first two objects are unchanged", ['1', '2'] === array_slice($mins($ids), 0, 2));
    $t->check("$label: the third object is unchanged", '3' === $mins($ids)[2]);
    $t->check("$label: the whole table is as it was", $before === $dump('powerManagement'));
    $t->check(
        "$label: no history row records a rolled-back change",
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = 'powermanagement'")->fetchColumn()
    );

    // Control: a free value changes all three and answers 202.
    $r = $req('PUT', $prefix . '/powermanagement/join', json_encode(['ids' => $ids, 'min' => '7']));
    $t->check("$label control: no clash answers 202", 202 === $r['status']);
    $t->check("$label control: all three objects changed", ['7', '7', '7'] === $mins($ids));
}

$t->finish();
