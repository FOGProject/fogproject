<?php
/**
 * A v2 list runs again after the database asks for a restart (#3799).
 *
 * The first use of a hook event writes its name, and MariaDB 11.6.2 and later
 * refuse that write when another transaction made it first. The list and the
 * peer export answered 500. Their transaction now runs again.
 *
 * The retried answer must be the answer of a request that lost nothing: the
 * scope gives the route's own read once, so a second run with the same scope
 * would read without the v2 rules.
 *
 * A trigger or SNAP_RACE_SQL raises the error, so the test needs no rival and
 * gives the same result on every server.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-v2-list-retry-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 list retry: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->prepare('INSERT INTO `peerExportIdentity` VALUES (1, ?)')->execute([str_repeat('a', 32)]);
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostExportOrigin`) VALUES'
    . " (1, 'one', 'local'), (2, 'two', 'local'), (3, 'three', 'local'), (4, 'elsewhere', 'local')"
);
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`, `groupExportOrigin`) VALUES (1, 'g', 'local')");
$pdo->exec('INSERT INTO `groupMembers` (`gmID`, `gmGroupID`, `gmHostID`) VALUES (1, 1, 1), (2, 1, 2), (3, 1, 4)');
// The reader is bound to one site, so a run without its scope shows more.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 1), (1, 2), (1, 3)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (1, 1)');
$pdo->exec('CREATE TABLE `runs` (`at` INT) ENGINE=MyISAM');

$restart = static function ($errno) {
    return "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'try restarting transaction'";
};
/**
 * One GET. $race is [pattern, errno]: the first statement that matches fails.
 * The event names and the tag key are forgotten first, so each request writes
 * them for the first time.
 */
$get = static function ($uri, array $race = [], $keep = false) use ($db, $pdo, $restart) {
    if (!$keep) {
        $pdo->exec('DELETE FROM `hookEvents`');
        $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'");
    }
    $env = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'SNAP_PERMS' => 'host.view,group.view'];
    if ($race) {
        $env += ['SNAP_RACE_MATCH' => $race[0], 'SNAP_RACE_SQL' => $restart($race[1])];
    }
    $r = wsafeRequest(__FILE__, $db, 'GET', $uri, '', $env, false);
    $r['json'] = json_decode($r['body'], true);
    return $r;
};
/**
 * What the answer says, without the cursor text: the tag key is new for each
 * request here, so the seals differ.
 */
$said = static function (array $r) {
    $json = (array)$r['json'];
    // The tag of a row is signed with the same new key.
    foreach ($json['data'] ?? [] as $i => $row) {
        unset($json['data'][$i]['etag']);
    }
    $page = (array)($json['page'] ?? []);
    return [
        $r['status'],
        $json['data'] ?? null,
        $page['returned'] ?? null,
        $page['total'] ?? null,
        null !== ($page['nextCursor'] ?? null),
        null !== ($page['prevCursor'] ?? null),
        isset($r['headers']['link']) ? substr_count($r['headers']['link'], 'rel=') : 0,
    ];
};
/**
 * Makes the first $losses writes of the event $name fail with $errno.
 */
$lose = static function ($name, $errno, $losses) use ($pdo, $restart) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
    $pdo->exec('DELETE FROM `runs`');
    $pdo->exec(
        'CREATE TRIGGER `lose` BEFORE INSERT ON `hookEvents` FOR EACH ROW BEGIN '
        . "IF NEW.`heName` = '$name' THEN "
        . 'INSERT INTO `runs` VALUES (1); '
        . "IF (SELECT COUNT(*) FROM `runs`) <= $losses THEN " . $restart($errno) . '; '
        . 'END IF; END IF; END'
    );
};
$allow = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS `lose`');
};
$runs = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `runs`')->fetchColumn();
};

$list = '/fog/api/v2/hosts?limit=2';
$clean = $get($list);
$t->check(
    'the list answers its scoped rows, total and next cursor: ' . $clean['body'],
    200 === $clean['status']
    && [1, 2] === array_column($clean['json']['data'] ?? [], 'id')
    && 3 === ($clean['json']['page']['total'] ?? null)
    && is_string($clean['json']['page']['nextCursor'] ?? null)
);

foreach ([1213, 1020] as $errno) {
    $lose('API_MASSDATA_MAPPING', $errno, 1);
    $r = $get($list);
    $t->check("$errno on the event's first write: the list answers as before (got {$r['status']} {$r['body']})", $said($clean) === $said($r));
    $t->check("$errno on the event's first write: it failed once (got {$runs()} writes)", 1 === $runs());
    $allow();
    $next = $get($r['json']['links']['next'] ?? $list, [], true);
    $t->check(
        "$errno: the next cursor works (got {$next['status']} {$next['body']})",
        200 === $next['status'] && [3] === array_column($next['json']['data'] ?? [], 'id')
        && is_string($next['json']['page']['prevCursor'] ?? null)
    );
}

// The `hostMAC` read comes after the cursor is signed. The tag key that signs
// it is stored outside the transaction, so a run that is rolled back leaves no
// key in memory that the database does not hold.
$r = $get($list, ['/FROM `hostMAC`/', 1644]);
$t->check(
    'the tag key is stored also when the list is rolled back',
    false !== $pdo->query("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_API_ETAG_KEY'")->fetchColumn()
);
$t->check("another error is a 500 (got {$r['status']})", 500 === $r['status']);
$lose('API_MASSDATA_MAPPING', 1020, 1);
$r = $get($list, ['/FROM `hostMAC`/', 1644]);
$t->check("another error on the second run is a 500 (got {$r['status']}, {$runs()} writes)", 500 === $r['status'] && 1 === $runs());
$allow();

// The export reads no hook event for the first time here, so the restart is
// raised at a statement of each read.
foreach ([
    'hosts' => ['/remote-export/hosts?limit=2', '/SELECT `hostID`,`hostName` FROM `hosts`/', [1, 2]],
    'group memberships' => ['/remote-export/group-memberships?limit=1', '/FROM `groupMembers`/', [1]],
] as $name => list($path, $match, $ids)) {
    $uri = '/fog/api/v2' . $path;
    $clean = $get($uri);
    $t->check(
        "the export of $name answers its scoped rows: " . $clean['body'],
        200 === $clean['status'] && $ids === array_column($clean['json']['data'] ?? [], 'id')
        && is_string($clean['json']['page']['nextCursor'] ?? null)
        && 1 === substr_count($clean['headers']['link'] ?? '', 'rel="next"')
    );
    foreach ([1213, 1020] as $errno) {
        $r = $get($uri, [$match, $errno]);
        $t->check("$errno in the export of $name: it answers as before (got {$r['status']} {$r['body']})", $said($clean) === $said($r));
        $next = $get($r['json']['links']['next'] ?? $uri, [], true);
        $t->check(
            "$errno in the export of $name: the next cursor works (got {$next['status']} {$next['body']})",
            200 === $next['status'] && is_string($next['json']['page']['prevCursor'] ?? null)
        );
    }
    $r = $get($uri, [$match, 1644]);
    $t->check("another error in the export of $name is a 500 (got {$r['status']})", 500 === $r['status']);
}

$t->finish();
