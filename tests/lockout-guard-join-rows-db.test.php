<?php
/**
 * A delete of the row that makes the last administrator one is refused
 * (#3346): the role membership, the group's role, the group membership and
 * the `*` permission. Through the REAL router on a REAL database.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/lockout-guard-join-rows-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP lockout guard on join rows: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the lockout guard was not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('lockout-guard-join-rows');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
};
$delete = static function ($path) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/api/v1/' . $path, '', ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER], false);
};
/** Deletes one row and checks that it is refused, or that it is done. */
$check = static function ($label, $class, $table, $id, $refused) use ($t, $delete, $count) {
    $before = $count($table);
    $r = $delete("$class/$id");
    $t->check(
        "$label: " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $refused
            ? 422 === $r['status'] && false !== strpos($r['body'], 'no account able to administer FOG') && $before === $count($table)
            : 200 === $r['status'] && $before - 1 === $count($table)
    );
};

// User 1 is the only administrator, through a role of their own.
$own = (int)$pdo->query('SELECT `ruaID` FROM `roleUserAssoc` WHERE `ruaRoleID` = 1 AND `ruaUserID` = 1')->fetchColumn();
$star = (int)$pdo->query("SELECT `rpID` FROM `rolePermissions` WHERE `rpRoleID` = 1 AND `rpName` = '*'")->fetchColumn();
$check('the role of the last administrator', 'roleuserassociation', 'roleUserAssoc', $own, true);
$check('the * permission of that role', 'rolepermission', 'rolePermissions', $star, true);
$other = (int)$pdo->query('SELECT MIN(`ruaID`) FROM `roleUserAssoc` WHERE `ruaRoleID` <> 1')->fetchColumn();
$check('the role of another user', 'roleuserassociation', 'roleUserAssoc', $other, false);

// Now through a user group: the group holds the role, and user 1 is in it.
$pdo->exec("INSERT INTO `userGroups` (`ugID`, `ugName`) VALUES (901, 'admins')");
$pdo->exec("INSERT INTO `userGroupMembers` (`ugmID`, `ugmName`, `ugmGroupID`, `ugmUserID`) VALUES (901, '', 901, 1)");
$pdo->exec("INSERT INTO `roleUserGroupAssoc` (`rugID`, `rugName`, `rugGroupID`, `rugRoleID`) VALUES (901, '', 901, 1)");
$check('the role of a user who has it through a group too', 'roleuserassociation', 'roleUserAssoc', $own, false);
$check('the role of the last group that has it', 'roleusergroupassociation', 'roleUserGroupAssoc', 901, true);
$check('the last member of that group', 'usergroupmember', 'userGroupMembers', 901, true);
$free = (int)$pdo->query('SELECT MIN(`ugmID`) FROM `userGroupMembers` WHERE `ugmGroupID` <> 901')->fetchColumn();
$check('a member of another group', 'usergroupmember', 'userGroupMembers', $free, false);

$t->finish();
