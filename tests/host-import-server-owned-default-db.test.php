<?php
/**
 * A host import is silent about a server-owned column that holds the value
 * the server stores anyway (#3165), through the real FOGPage::importText()
 * against a real scratch database.
 *
 * THE BUG THIS GUARDS. The host export writes the server-owned columns
 * (authFailCount, agentUpdateState, lastcheckin and the rest), and the import
 * skips them (GHSA-97vv-f7hc-rp5m). The skip warned on every non-empty cell.
 * authFailCount is an int NOT NULL DEFAULT 0, so FOG's own export writes "0"
 * for every host, and a 185-host round trip reported "Import Partially
 * Succeeded" with one warning per row. Nothing was ignored: "0" is what the
 * server writes for a new host.
 *
 * A value that differs from the server's own still warns, and is still not
 * written. That warning is true: the value was dropped.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-import-server-owned-default-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host import server-owned default db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('host-import-server-owned-default-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

/**
 * Imports one host row and reads back its auth-failure count.
 *
 * @param string $header the CSV header
 * @param string $row    the CSV row
 * @param string $name   the host name in the row
 *
 * @return array [count or null when no host row, the answer as JSON]
 */
$import = static function ($header, $row, $name) use ($pdo) {
    $page = Route::importExportPage('host', 'import');
    $res = $page->importText($header . "\n" . $row . "\n", false);
    $q = $pdo->prepare('SELECT `hostAuthFailCount` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);
    $r = $q->fetchColumn();

    return [false === $r ? null : (int)$r, (string)json_encode($res)];
};

// The server-owned columns exactly as the export writes them for a host
// that never failed a handshake and never checked in.
$header = 'primac,name,authFailCount,authFailCode,authFailIP,authFailSince,agentUpdateState,lastcheckin';
list($count, $body) = $import($header, '02:00:00:00:65:01,imp3165a,0,,,,,', 'imp3165a');
$t->check('a default row imports, got ' . $body, 0 === $count);
$t->check(
    'and warns nothing about authFailCount, got ' . $body,
    false === strpos($body, 'authFailCount')
);
$t->check(
    'and says nothing is set by the server, got ' . $body,
    false === strpos($body, 'set by the server')
);

// A value the server would not store is still refused, and says so.
list($count, $body) = $import($header, '02:00:00:00:65:02,imp3165b,3,,,,,', 'imp3165b');
$t->check('a non-default count is not written, got ' . $body, 0 === $count);
$t->check(
    'and the answer warns about authFailCount, got ' . $body,
    false !== strpos($body, 'authFailCount') && false !== strpos($body, 'set by the server')
);
list($count, $body) = $import($header, '02:00:00:00:65:03,imp3165c,0,,,,,2026-12-01 10:00:00', 'imp3165c');
$t->check(
    'a real lastcheckin still warns, got ' . $body,
    0 === $count && false !== strpos($body, 'lastcheckin')
);

$t->finish();
