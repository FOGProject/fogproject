<?php
/**
 * The rules that need more than the permission of the class, on /api/v2.
 *
 * The models and the edit services hold these rules, and the v1 tests check
 * them in depth. This checks that a v2 write reaches each one, that a refusal
 * writes nothing, and the v2 status it gets: storage nodes, file deletions,
 * the last site, a role that grants a site, a protected image.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-full-access-rules.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 full access rules: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v2 full access rules were not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-full-access-rules');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$one = static function ($sql) use ($pdo) {
    return (string)$pdo->query($sql)->fetchColumn();
};
/**
 * Sends one request as user 1 with $perms, and checks the status, the value
 * $sql reads afterward, and that a refusal is a v2 problem.
 */
$check = static function ($label, $perms, $method, $path, $body, $status, $sql, $want) use ($t, $db, $one) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v2' . $path,
        null === $body ? '' : json_encode($body),
        ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'SNAP_PERMS' => $perms],
        false
    );
    $got = $one($sql);
    $t->check(
        "$label: $status, got {$r['status']}, then $got " . ($status === $r['status'] ? '' : substr($r['body'], 0, 400)),
        $status === $r['status'] && $want === $got
        && ($status < 300 || 'application/problem+json' === $r['type'])
    );
};

// One site that holds user 1 and everything the requests name, so a refusal
// here is never the site boundary.
$pdo->exec('DELETE FROM `sites`');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (901, 'v2 all', 1)");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');

// ---- storage nodes.
$node = 'storagenode.view,storagenode.create,storagenode.edit';
$sql = "SELECT CONCAT(`ngmRootPath`, ' ', `ngmMemberDescription`) FROM `nfsGroupMembers` WHERE `ngmID` = 1";
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '/images', `ngmMemberDescription` = 'old' WHERE `ngmID` = 1");
$check('a node path without full access', $node, 'PATCH', '/storage-nodes/1', ['path' => '/other', 'description' => 'half'], 403, $sql, '/images old');
$check('a node description', $node, 'PATCH', '/storage-nodes/1', ['description' => 'new'], 200, $sql, '/images new');
$count = $one('SELECT COUNT(*) FROM `nfsGroupMembers`');
$check(
    'a new node without full access',
    $node,
    'POST',
    '/storage-nodes',
    ['name' => 'v2new', 'ip' => '192.0.2.77', 'storageGroupId' => 1, 'path' => '/images', 'ftpPath' => '/images', 'user' => 'u', 'pass' => 'p'],
    403,
    'SELECT COUNT(*) FROM `nfsGroupMembers`',
    $count
);

// ---- file deletions.
$pdo->exec("UPDATE `images` SET `imagePath` = 'v2folder', `imageProtect` = 0 WHERE `imageID` = 1");
$pdo->exec('DELETE FROM `fileDeleteQueue`');
$rows = "SELECT COALESCE(GROUP_CONCAT(`fdqPathName`), '') FROM `fileDeleteQueue`";
$queue = 'task.view,task.create,image.delete';
$file = ['path' => 'v2folder', 'pathType' => 'Image', 'storageGroupId' => 1, 'stateId' => 1];
$check('a file deletion without image.delete', 'task.view,task.create', 'POST', '/file-deletions', $file, 403, $rows, '');
$check('the path of no image', $queue, 'POST', '/file-deletions', ['path' => 'nothing'] + $file, 403, $rows, '');
$pdo->exec('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1');
$check('the path of a protected image', $queue, 'POST', '/file-deletions', $file, 409, $rows, '');

// ---- a protected image: its delete, and a capture of it.
$left = 'SELECT COUNT(*) FROM `images` WHERE `imageID` = 1';
$check('the delete of a protected image', '*', 'DELETE', '/images/1', null, 409, $left, '1');
$pdo->exec('UPDATE `images` SET `imageEnabled` = 1 WHERE `imageID` = 1');
$pdo->exec('UPDATE `hosts` SET `hostImage` = 1, `hostPending` = 0');
$pdo->exec('UPDATE `tasks` SET `taskStateID` = 4');
$tasks = 'SELECT COUNT(*) FROM `tasks` WHERE `taskTypeID` = 2';
$pdo->exec('UPDATE `tasks` SET `taskTypeID` = 1, `taskImageID` = 1');
$check('a capture from a host', '*', 'POST', '/hosts/1/tasks', ['taskTypeId' => 2], 422, $tasks, '0');
$check('a capture from a group', '*', 'POST', '/groups/1/tasks', ['taskTypeId' => 2], 422, $tasks, '0');
$check('a task edited into a capture', '*', 'PATCH', '/tasks/1', ['typeId' => 2], 400, $tasks, '0');
$pdo->exec("UPDATE `scheduledTasks` SET `stTaskTypeID` = 1, `stGroupHostID` = 1, `stIsGroup` = '0' WHERE `stID` = 1");
$check(
    'a scheduled task edited into a capture',
    '*',
    'PATCH',
    '/scheduled-tasks/1',
    ['taskTypeId' => 2],
    400,
    'SELECT `stTaskTypeID` FROM `scheduledTasks` WHERE `stID` = 1',
    '1'
);
$pdo->exec('UPDATE `images` SET `imageProtect` = 0 WHERE `imageID` = 1');
$check('a file deletion with image.delete', $queue, 'POST', '/file-deletions', $file, 201, $rows, 'v2folder');

// ---- the sites a role grants, and the last site.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (902, 'v2 own'), (903, 'v2 other')");
$pdo->exec('DELETE FROM `siteUserMembers`');
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (902, 1), (902, 3)');
$pdo->exec('DELETE FROM `siteRoleGrants`');
$pdo->exec('INSERT INTO `siteRoleGrants` (`srgSiteID`, `srgRoleID`) VALUES (903, 2)');
$pdo->exec('DELETE FROM `rolePermissions` WHERE `rpRoleID` = 2');
$pdo->exec('DELETE FROM `roleUserAssoc` WHERE `ruaRoleID` = 2');
$held = 'SELECT COUNT(*) FROM `roleUserAssoc` WHERE `ruaRoleID` = 2';
$role = 'role.view,role.edit,role.create,user.view';
$check('a role that grants a site of others', $role, 'PATCH', '/roles/2', ['userIds' => [3]], 403, $held, '0');
$pdo->exec('UPDATE `siteRoleGrants` SET `srgSiteID` = 902');
$check('a role that grants the site of the caller', $role, 'PATCH', '/roles/2', ['userIds' => [3]], 200, $held, '1');
$pdo->exec('DELETE FROM `sites` WHERE `siteID` = 903');
$sites = 'SELECT COUNT(*) FROM `sites` WHERE `siteCatchAll` IS NULL';
$check('the last site without full access', 'site.view,site.delete,site.manage', 'DELETE', '/sites/902', null, 403, $sites, '1');
$check('the last site with full access', '*', 'DELETE', '/sites/902', null, 204, $sites, '0');

$t->finish();
