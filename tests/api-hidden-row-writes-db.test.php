<?php
/**
 * A write to a row the caller may not see answers as a missing row does, and
 * shows nothing (#3427). On both URL prefixes:
 *
 *   - PATCH, PUT and DELETE of a row on another site's host or group are the
 *     404 of a missing id, with an empty body, a field, an If-Match, and
 *     while another connection holds the lock of the row;
 *   - the row is unchanged;
 *   - the answer of an update lists the related rows that a GET lists;
 *   - a row of the caller's site and a caller with full access work as before.
 *
 * Drives the real router against a real per-run database.
 *
 * FOG_TEST_SERIAL: holds a server-wide GET_LOCK
 *
 * Usage: FOG_TEST_DSN=... php tests/api-hidden-row-writes-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hidden row writes: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the rules read.
$pdo->exec("SET SESSION sql_mode = ''");
// Host 901 and group 901 are on the caller's site. 902 are not.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (901, 'in-site'), (902, 'off-site')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (901, 'in'), (902, 'off')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'one')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 901)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (901, 901)');
$pdo->exec("INSERT INTO `inventory` (`iID`, `iHostID`, `iPrimaryUser`) VALUES (901, 901, 'canary-in'), (902, 902, 'canary-off')");
// 912 is on the caller's host, in a group of another site.
$pdo->exec('INSERT INTO `groupMembers` (`gmID`, `gmHostID`, `gmGroupID`) VALUES (911, 901, 901), (912, 901, 902)');

$perms = [];
foreach (['host', 'group', 'inventory', 'groupassociation'] as $class) {
    foreach (['view', 'create', 'edit', 'delete'] as $verb) {
        $perms[] = "$class.$verb";
    }
}
$scoped = ['SNAP_PERMS' => implode(',', $perms)];
$rows = static function () use ($pdo) {
    return json_encode([
        $pdo->query('SELECT * FROM `inventory` ORDER BY `iID`')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT * FROM `groupMembers` ORDER BY `gmID`')->fetchAll(\PDO::FETCH_NUM),
    ]);
};
$before = $rows();
$hidden = [
    ['/inventory/', 902, 'inventory', ['other1' => 'x']],
    ['/groupassociation/', 912, 'groupMembers', ['hostID' => 901]],
];
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $call = static function ($method, $path, $body = null, array $env = []) use ($db, $prefix) {
        return wsafeRequest(__FILE__, $db, $method, $prefix . $path, null === $body ? '' : json_encode($body), $env);
    };
    // The body names a request id of its own on v1.
    $plain = static function (array $r) {
        return $r['status'] . ' ' . preg_replace('/"(requestId|instance|request_id)":"[^"]*",?/', '', (string)$r['body']);
    };
    foreach ($hidden as list($path, $id, $table, $change)) {
        $t->check("$prefix GET $path$id is hidden", 404 === $call('GET', $path . $id, null, $scoped)['status']);
        foreach (
            [
                ['PATCH', new \stdClass()], ['PUT', new \stdClass()], ['PATCH', $change], ['DELETE', null]
            ] as list($verb, $body)
        ) {
            foreach ([[], ['HTTP_IF_MATCH' => '"x"']] as $match) {
                $what = "$prefix $verb $path$id " . json_encode($body) . ($match ? ' with If-Match' : '');
                $pdo->query("SELECT GET_LOCK('fog_etag_{$table}_{$id}', 5)")->fetchAll();
                $r = $call($verb, $path . $id, $body, $scoped + $match);
                $pdo->query("SELECT RELEASE_LOCK('fog_etag_{$table}_{$id}')")->fetchAll();
                $gone = $call($verb, $path . '99999', $body, $scoped + $match);
                $t->check("$what is the 404 of a missing row: " . $r['status'] . ' ' . $r['body'], 404 === $r['status'] && $plain($r) === $plain($gone));
            }
        }
    }
    $t->check("$prefix no refusal changed a row", $before === $rows());

    // The answer of an update.
    foreach ([$scoped, []] as $env) {
        $read = $call('GET', '/host/901?expand=groups', null, $env);
        $write = $call('PATCH', '/host/901?expand=groups', new \stdClass(), $env);
        $who = $env ? 'a site user' : 'an administrator';
        $groups = static function (array $r) {
            $body = json_decode((string)$r['body'], true);

            return json_encode([$body['groups'] ?? null, $body['groups_total'] ?? null]);
        };
        $t->check(
            "$prefix an update shows $who the groups a GET shows: " . $write['status'],
            200 === $write['status'] && $groups($read) === $groups($write)
        );
        $t->check("$prefix and the group of the other site only to an administrator", (bool)$env === (false === strpos($groups($write), '902')));
    }

    // What the caller may see, and full access.
    $r = $call('PATCH', '/inventory/901', ['other1' => 'n' . $prefix], $scoped);
    $t->check("$prefix a row of the site can change: " . $r['status'], 200 === $r['status'] && false !== strpos((string)$r['body'], 'canary-in'));
    $r = $call('PATCH', '/inventory/902', new \stdClass());
    $t->check("$prefix an administrator can write each row: " . $r['status'], 200 === $r['status'] && false !== strpos((string)$r['body'], 'canary-off'));
    $before = $rows();
}
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/api/v1/groupassociation/911', '', $scoped);
$t->check('a site user can delete a row of the site: ' . $r['status'], $r['status'] < 300 && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `groupMembers` WHERE `gmID` = 911')->fetchColumn());

$t->finish();
