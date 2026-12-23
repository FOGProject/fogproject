<?php
/**
 * The REST API never shows a secret field, and never lets a client set the
 * user's legacy token (#2765, #2776).
 *
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes,
 * /fog/<class> and /fog/api/v1/<class>.
 *
 * Strip. For `user`, `storagenode`, `storagegroup` and `task`, a single GET
 * and a list GET carry no `pass`, `key`, `token` or `password` key anywhere
 * in the body, and none of the seeded secret values. The storage group's
 * `masternode` embed and the task's `storagenode` embed are in the payload
 * (the test asserts the embed is there), so the strip is proven through them.
 *
 * Pin. `user.token` is server-owned (Route::$serverOwnedFields), so a write
 * that CHANGES it is refused on PUT, PATCH and POST (400, or 422 under /api/v1), and writes nothing. A
 * GET-then-PUT round trip passes, because GET never returns `token`. This
 * is why the legacy token needs no REST gate: a gate would open a path that
 * is closed.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-user-secret-fields-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api user secret fields: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$req = static function ($method, $uri, $body = '') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};

// Distinctive secret values, so a leak is found by value as well as by name.
const AUS_PASS = 'AUSnodepass0123456789';
const AUS_KEY = 'AUSnodekey0123456789abcdef';
const AUS_TOKEN = 'AUSusertoken0123456789';
const AUS_HASH = 'AUSuserpasshash0123456789';

$pdo->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (5, 'ausvictim', '"
    . AUS_HASH . "', 1, 'sha256:" . hash('sha256', AUS_TOKEN) . "')"
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'ausgroup')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmMemberDescription`, `ngmIsMasterNode`, `ngmGroupID`,'
    . ' `ngmRootPath`, `ngmFTPPath`, `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmKey`)'
    . " VALUES (1, 'ausnode', 'd', '1', 1, '/images', '/images', '/opt/fog/snapins', '1', '127.0.0.1', 'ausftp', '"
    . AUS_PASS . "', '" . AUS_KEY . "')"
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'aushost')");
$pdo->exec(
    'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskNFSGroupID`, `taskNFSMemberID`, `taskStateID`, `taskTypeID`) '
    . "VALUES (1, 'austask', 1, 1, 1, 1, 1)"
);

/**
 * Every key of a decoded body, at every depth.
 *
 * @param mixed $data the decoded body
 *
 * @return string[]
 */
$allKeys = static function ($data) use (&$allKeys) {
    $keys = [];
    foreach ((array)$data as $k => $v) {
        // A list's `_searchtypes` names every column the grid can be
        // searched on, with the secret ones as `false` (not searchable). It
        // carries names, never values.
        if ('_searchtypes' === $k) {
            continue;
        }
        if (is_string($k)) {
            $keys[] = $k;
        }
        if (is_array($v)) {
            $keys = array_merge($keys, $allKeys($v));
        }
    }
    return $keys;
};

// An invalid write is 400 unversioned and 422 under /api/v1 (the versioned
// shape reports a validation failure as 422).
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    $refused = 'v1' === $label ? 422 : 400;
    // Strip ------------------------------------------------------------
    foreach (['user' => 5, 'storagenode' => 1, 'storagegroup' => 1, 'task' => 1] as $class => $id) {
        foreach (['single' => "$prefix/$class/$id", 'list' => "$prefix/$class"] as $shape => $uri) {
            $r = $req('GET', $uri);
            $body = json_decode($r['body'], true);
            $t->check("$label $class $shape: 200 [{$r['status']}]", 200 === $r['status'] && is_array($body));
            $keys = $allKeys($body);
            foreach (['pass', 'key', 'token', 'password'] as $secretKey) {
                $t->check("$label $class $shape: no `$secretKey` key anywhere", !in_array($secretKey, $keys, true));
            }
            // The stored form of the token is its hash (#3169): it must not leak either.
            foreach ([AUS_PASS, AUS_KEY, AUS_TOKEN, AUS_HASH, base64_encode(AUS_TOKEN), 'sha256:' . hash('sha256', AUS_TOKEN)] as $value) {
                $t->check("$label $class $shape: the body holds no secret value", false === strpos($r['body'], $value));
            }
        }
    }
    // Positive controls: the embeds the strip walks are in the payload.
    // The masternode embed is in the list rows (the grid), not in the single read.
    $groups = json_decode($req('GET', "$prefix/storagegroup")['body'], true);
    $t->check(
        "$label storagegroup list: the masternode embed is present, with its name",
        'ausnode' === ($groups['data'][0]['masternode']['name'] ?? null)
    );
    $task = json_decode($req('GET', "$prefix/task/1")['body'], true);
    $t->check(
        "$label task: the storagenode embed is present, with its name",
        'ausnode' === ($task['storagenode']['name'] ?? null)
    );

    // Pin: the legacy token is server-owned ---------------------------------
    $before = $pdo->query('SELECT `uAPIToken` FROM `users` WHERE `uId` = 5')->fetchColumn();
    foreach (['PUT', 'PATCH'] as $verb) {
        $r = $req($verb, "$prefix/user/5", json_encode(['token' => 'ausattacker-token']));
        $t->check("$label $verb /user/5 with a changed token: $refused [{$r['status']}]", $refused === $r['status']);
        $t->check(
            "$label $verb: the stored token is unchanged",
            $before === $pdo->query('SELECT `uAPIToken` FROM `users` WHERE `uId` = 5')->fetchColumn()
        );
    }
    $r = $req('POST', "$prefix/user", json_encode(['name' => 'ausnew' . $label, 'password' => 'Aus-Passw0rd-12345', 'token' => 'ausattacker-token']));
    $t->check("$label POST /user with a token: $refused [{$r['status']}]", $refused === $r['status']);
    $t->check(
        "$label POST: no user row is made",
        0 === (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `uName` = " . $pdo->quote('ausnew' . $label))->fetchColumn()
    );
    // A GET-then-PUT round trip: GET never returns token, so the PUT carries none.
    $got = json_decode($req('GET', "$prefix/user/5")['body'], true);
    $r = $req('PUT', "$prefix/user/5", json_encode($got));
    $t->check("$label GET-then-PUT round trip answers 200 [{$r['status']}]", 200 === $r['status']);
    $t->check(
        "$label round trip: the stored token is unchanged",
        $before === $pdo->query('SELECT `uAPIToken` FROM `users` WHERE `uId` = 5')->fetchColumn()
    );
}

$t->finish();
