<?php
/**
 * A create that the database refuses answers a bare 500. Its reference is in
 * the server log (#4543).
 *
 * The request goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php). A trigger refuses the
 * insert, so Route::create() sends a 500 with no body of its own.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-bare-500-is-logged-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api bare 500 is logged: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// User 1 is an administrator by role.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'admin')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)");
$pdo->exec(
    'CREATE TRIGGER `refuse_group` BEFORE INSERT ON `groups` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);

$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/group', json_encode(['name' => 'refused']));
// `raw` is the body as sent: `body` replaces the request id with "ID".
$out = json_decode(substr($r['raw'], (int)strpos($r['raw'], '{')), true) ?: [];
$t->check("the refused create answers 500 (got {$r['status']} {$r['body']})", 500 === $r['status']);
$id = str_replace('urn:fog:request:', '', (string)($out['instance'] ?? ''));
$t->check('the answer names the request', 1 === preg_match('/^[0-9a-f]{32}$/', $id));
$t->check(
    "the log has a line with that id [{$r['log']}]",
    '' !== $id && false !== strpos($r['log'], "FOG API $id ")
);
$t->check('... which says that no cause was given', false !== strpos($r['log'], 'The request failed and gave no cause'));

$t->finish();
