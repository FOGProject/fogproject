<?php
/**
 * The newest-copy flag is read-only over the API (#2961, ADR 0060).
 *
 * THE RISK. imageGroupAssoc.igaNewest names the group replication copies an
 * image from. Only a capture landing (ImageSource::promote()) sets it. A
 * caller who could write it over REST would point replication at a group that
 * never received the capture, and the next pass would copy old files over the
 * new ones. Route::$serverOwnedFields lists it, so a PUT that changes it
 * answers 400, the row is unchanged, and a PUT that carries the stored value
 * back (an ordinary round trip) still works.
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes.
 *
 *  - GET /imageassociation/{id} shows `newest`
 *  - PUT with a changed `newest`: 400 (v1: 422), and the row is unchanged
 *  - PUT with `newest` as stored: allowed (a round trip)
 *  - a changed `newest` on the other row is refused as well
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/image-newest-copy-api-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image newest copy api: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body = '') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$newestOf = static function ($id) use ($pdo) {
    $s = $pdo->prepare('SELECT `igaNewest` FROM `imageGroupAssoc` WHERE `igaID` = ?');
    $s->execute([$id]);

    return (int)$s->fetchColumn();
};

$pdo->exec('SET SESSION sql_mode = ""');
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (1, 'img', 'img')"
);
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaID`, `igaImageID`, `igaStorageGroupID`, `igaPrimary`, `igaNewest`) '
    . 'VALUES (1, 1, 1, 1, 0), (2, 1, 2, 0, 1)'
);

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    // The unversioned API answers 400 for a refused field, v1 a 422 problem.
    $refused = $v1 ? 422 : 400;
    $pdo->exec('UPDATE `imageGroupAssoc` SET `igaNewest` = (`igaID` = 2)');

    $r = $req('GET', $prefix . '/imageassociation/2');
    $body = json_decode($r['body'], true) ?: [];
    $t->check(
        "$label: GET shows the newest flag of the row, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        200 === $r['status'] && array_key_exists('newest', $body) && 1 === (int)$body['newest']
    );
    $r = $req('GET', $prefix . '/imageassociation/1');
    $body = json_decode($r['body'], true) ?: [];
    $t->check(
        "$label: GET shows newest 0 for the group that is not the newest, got " . $r['status'],
        200 === $r['status'] && array_key_exists('newest', $body) && 0 === (int)$body['newest']
    );

    $r = $req('PUT', $prefix . '/imageassociation/1', json_encode(['newest' => 1]));
    $t->check(
        "$label: PUT that sets newest on the primary row is refused ($refused), got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $refused === $r['status'] && 0 === $newestOf(1) && 1 === $newestOf(2)
    );
    $r = $req('PUT', $prefix . '/imageassociation/2', json_encode(['newest' => 0]));
    $t->check(
        "$label: PUT that clears newest is refused ($refused), got " . $r['status'],
        $refused === $r['status'] && 1 === $newestOf(2)
    );
    $r = $req('PUT', $prefix . '/imageassociation/2', json_encode(['newest' => 1]));
    $t->check(
        "$label: PUT that carries newest as stored is not refused for it, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        400 !== $r['status'] && 1 === $newestOf(2)
    );
}

$t->finish();
