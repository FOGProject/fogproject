<?php
/**
 * Bulk PUT /{class}/join answers 404 when a matched row was deleted
 * (scorecard row 77, #2929).
 *
 * Before: RouteJoining::_joiningUpdate() listed the ids with listem(), then loaded
 * each row again. A row deleted between the two was not found, and save()
 * took the upsert arm: it re-created the row, or, on a class with one unique
 * key, overwrote a different row that held the body's unique value. The answer
 * was 202.
 *
 * Now: 404 with the `<class>.not_found` body that edit() gives a missing row,
 * and nothing is written.
 *
 * The fixture is `imageTypes`, whose one unique key is `imageTypeValue` (the
 * `type` field). The rival delete runs on a second connection just before the
 * router prepares a row load (SNAP_RACE_MATCH, SNAP_RACE_SKIP,
 * SNAP_RACE_OWN_CONN in tests/lib/api-route-cgi.php):
 *
 *  - the first load is the reference check before the transaction;
 *  - the second load is inside the transaction (SNAP_RACE_SKIP=1).
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - overwrite case: the deleted row stays deleted, the other row that holds
 *    the body's unique value is byte-identical, no history row;
 *  - re-create case: no other row holds the value; the row stays deleted;
 *  - control: a row that still exists is edited and answers 202.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-join-vanished-row-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api join vanished row: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body, array $headers = []) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body, $headers);
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `imageTypes`')->fetchColumn();
};
$exists = static function ($id) use ($pdo) {
    return 1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageTypes` WHERE `imageTypeID` = ' . (int)$id)->fetchColumn();
};
$insert = static function ($name, $value) use ($pdo) {
    $pdo->prepare('INSERT INTO `imageTypes` (`imageTypeName`, `imageTypeValue`) VALUES (?, ?)')->execute([$name, $value]);

    return (int)$pdo->lastInsertId();
};
// The load of one row, as FOGController::load() builds it.
$load = '/^\s*SELECT .* FROM `imageTypes` .*WHERE `imageTypeID`=/s';

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $sfx = $v1 ? 'v' : 'u';
    // skip: 0 races the reference check before the transaction, 1 races the
    // load inside it.
    foreach ([0 => 'before the transaction', 1 => 'inside the transaction'] as $skip => $where) {
        // Overwrite case: another row holds the body's unique value.
        $pdo->exec('DELETE FROM `imageTypes`');
        $pdo->exec('DELETE FROM `history`');
        $gone = $insert('gone' . $sfx . $skip, 'g' . $sfx . $skip);
        $keep = $insert('keep' . $sfx . $skip, 'k' . $sfx . $skip);
        $before = $dump('imageTypes');
        $r = $req(
            'PUT',
            $prefix . '/imagetype/join',
            // A name too: the model requires one, so without it the old code
            // failed with a 500 and never reached the upsert this test pins.
            json_encode(['ids' => [$gone], 'name' => 'x' . $sfx . $skip, 'type' => 'k' . $sfx . $skip]),
            [
                'SNAP_RACE_MATCH' => $load,
                'SNAP_RACE_SKIP' => (string)$skip,
                'SNAP_RACE_OWN_CONN' => '1',
                'SNAP_RACE_SQL' => 'DELETE FROM `imageTypes` WHERE `imageTypeID` = ' . $gone,
            ]
        );
        $body = json_decode($r['body'], true) ?: [];
        $t->check("$label $where, overwrite case: answers 404", 404 === $r['status']);
        $t->check(
            "$label $where, overwrite case: the body is imagetype.not_found",
            'imagetype.not_found' === ($body['code'] ?? '')
        );
        $t->check("$label $where, overwrite case: the deleted row stays deleted", !$exists($gone));
        $t->check(
            "$label $where, overwrite case: the other row is byte-identical",
            json_encode($pdo->query('SELECT * FROM `imageTypes` WHERE `imageTypeID` = ' . $keep)->fetchAll(\PDO::FETCH_ASSOC))
            === json_encode(array_values(array_filter(json_decode($before, true), static function ($row) use ($keep) {
                return (int)$row['imageTypeID'] === $keep;
            })))
        );
        $t->check("$label $where, overwrite case: one row is left", 1 === $count());
        $t->check(
            "$label $where, overwrite case: no history row",
            0 === (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = 'imagetype'")->fetchColumn()
        );

        // Re-create case: no other row holds the value.
        $pdo->exec('DELETE FROM `imageTypes`');
        $pdo->exec('DELETE FROM `history`');
        $gone = $insert('gone' . $sfx . $skip, 'g' . $sfx . $skip);
        $r = $req(
            'PUT',
            $prefix . '/imagetype/join',
            json_encode(['ids' => [$gone], 'name' => 'y' . $sfx . $skip, 'type' => 'free' . $sfx . $skip]),
            [
                'SNAP_RACE_MATCH' => $load,
                'SNAP_RACE_SKIP' => (string)$skip,
                'SNAP_RACE_OWN_CONN' => '1',
                'SNAP_RACE_SQL' => 'DELETE FROM `imageTypes` WHERE `imageTypeID` = ' . $gone,
            ]
        );
        $body = json_decode($r['body'], true) ?: [];
        $t->check("$label $where, re-create case: answers 404", 404 === $r['status']);
        $t->check(
            "$label $where, re-create case: the body is imagetype.not_found",
            'imagetype.not_found' === ($body['code'] ?? '')
        );
        $t->check("$label $where, re-create case: the row stays deleted", !$exists($gone));
        $t->check("$label $where, re-create case: the table is empty", 0 === $count());
        $t->check(
            "$label $where, re-create case: no history row",
            0 === (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = 'imagetype'")->fetchColumn()
        );
    }

    // Two rows, the second deleted inside the transaction: the first row's
    // edit rolls back with it.
    $pdo->exec('DELETE FROM `imageTypes`');
    $pdo->exec('DELETE FROM `history`');
    $first = $insert('first' . $sfx, 'f' . $sfx);
    $second = $insert('second' . $sfx, 's' . $sfx);
    $r = $req(
        'PUT',
        $prefix . '/imagetype/join',
        json_encode(['ids' => [$first, $second], 'name' => 'renamed' . $sfx]),
        [
            'SNAP_RACE_MATCH' => $load,
            'SNAP_RACE_SKIP' => '2',
            'SNAP_RACE_OWN_CONN' => '1',
            'SNAP_RACE_SQL' => 'DELETE FROM `imageTypes` WHERE `imageTypeID` = ' . $second,
        ]
    );
    $t->check("$label two rows, the second vanishes: answers 404", 404 === $r['status']);
    $t->check(
        "$label two rows, the second vanishes: the first row is not renamed",
        'first' . $sfx === $pdo->query('SELECT `imageTypeName` FROM `imageTypes` WHERE `imageTypeID` = ' . $first)->fetchColumn()
    );
    $t->check("$label two rows, the second vanishes: the second stays deleted", !$exists($second));
    $t->check(
        "$label two rows, the second vanishes: no history row",
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = 'imagetype'")->fetchColumn()
    );

    // Control: rows that still exist are edited and answer 202.
    $pdo->exec('DELETE FROM `imageTypes`');
    $a = $insert('a' . $sfx, 'a' . $sfx);
    $r = $req('PUT', $prefix . '/imagetype/join', json_encode(['ids' => [$a], 'name' => 'renamed' . $sfx]));
    $t->check("$label control: answers 202 (got {$r['status']})", 202 === $r['status']);
    $t->check(
        "$label control: the row is renamed",
        'renamed' . $sfx === $pdo->query('SELECT `imageTypeName` FROM `imageTypes` WHERE `imageTypeID` = ' . $a)->fetchColumn()
    );
}

$t->finish();
