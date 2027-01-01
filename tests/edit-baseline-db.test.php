<?php
/**
 * A stale edit tab does not overwrite another admin's change (#2693).
 *
 * An edit form posts every field it shows. A tab opened before another
 * admin's save posts the old values, and save() wrote them back. The edit
 * page now emits a keyed hash of each column as it loaded, the POST sends it
 * back as fog_base, and save() writes only what the user changed from it.
 *
 * Drives the real save() and the real RoleManagement::editPost() (through
 * handleEditPost()) against a real server:
 *
 * - a column the user left alone is kept when another writer changed it;
 * - a column both changed answers 409 and nothing is written;
 * - a column only the user changed is written;
 * - no baseline posted: the #2692 behavior, no error;
 * - the emitted baseline carries no value, a secret included;
 * - a stale role Permissions tab neither restores a revoked permission nor
 *   removes an added one; the last-admin guard judges the RESULTING list;
 *   the grant guard still refuses what the caller does not hold.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editbase_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-baseline-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGController;
use FOG\Base\FOGPage;
use FOG\Db\PDODB;
use FOG\Exception\EditConflict;
use FOG\Items\Group;
use FOG\Items\Role;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\RoleManagement;
use FOG\Pages\StorageNodeManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit baseline DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
FogTestHarness::boot('edit-baseline-db');

$database = 'fog_editbase_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$admin = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$admin = null;

$pdo = new \PDO(
    $dsn . ';dbname=' . $database,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
);
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());

$secret = 'S3CR3T-PASSWORD-VALUE';
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'base-tester', '$secret')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$_SESSION = [];

$t = new FogChecks();

/**
 * @param PDO $pdo the connection
 * @param int $id  the group id
 *
 * @return array the groups row
 */
function editBaseGroupRow(\PDO $pdo, $id)
{
    return (array)$pdo->query("SELECT * FROM `groups` WHERE `groupID` = $id")
        ->fetch(\PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// 1. save(): the baseline decides what the USER changed.
// ---------------------------------------------------------------------------
$pdo->exec(
    "INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) "
    . "VALUES (1, 'orig-name', 'orig-desc')"
);
$opened = (new Group(1))->editBaselineData();
$t->check('premise: the page baseline has hashes for the columns', count($opened['fields']) > 2);
$t->check('the id is not in the baseline', !array_key_exists('id', $opened['fields']));

// Another admin saves the description after the tab opened.
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'desc-by-other' WHERE `groupID` = 1");
// The stale tab posts the name it changed and the description it still shows.
$g = new Group(1);
$g->setEditBaseline($opened['fields']);
$g->set('name', 'name-by-me')->set('description', 'orig-desc');
$t->check('stale tab saves', (bool)$g->save());
$r = editBaseGroupRow($pdo, 1);
$t->check('the column the user changed is written', 'name-by-me' === $r['groupName']);
$t->check('the column the user left alone keeps the other admin\'s change', 'desc-by-other' === $r['groupDesc']);

// Both changed the name: refuse, and write nothing, the description included.
$pdo->exec("UPDATE `groups` SET `groupName` = 'name-by-other' WHERE `groupID` = 1");
$g = new Group(1);
$g->setEditBaseline($opened['fields']);
$g->set('name', 'name-by-me-2')->set('description', 'desc-by-me');
$conflict = false;
$message = '';
try {
    $g->save();
} catch (\Exception $e) {
    $conflict = $e instanceof EditConflict;
    $message = $e->getMessage();
}
$r = editBaseGroupRow($pdo, 1);
$t->check('a column both changed throws EditConflict', $conflict);
$t->check('the message names the column', false !== strpos($message, 'name'));
$t->check('nothing is written on a conflict (name)', 'name-by-other' === $r['groupName']);
$t->check('nothing is written on a conflict (description)', 'desc-by-other' === $r['groupDesc']);

// The user changed a column and the row did not move: written.
$pdo->exec("UPDATE `groups` SET `groupName` = 'orig-name', `groupDesc` = 'orig-desc' WHERE `groupID` = 1");
$opened = (new Group(1))->editBaselineData();
$g = new Group(1);
$g->setEditBaseline($opened['fields']);
$g->set('name', 'plain-edit')->set('description', 'orig-desc');
$t->check('an edit with no other writer saves', (bool)$g->save());
$r = editBaseGroupRow($pdo, 1);
$t->check('and is written', 'plain-edit' === $r['groupName'] && 'orig-desc' === $r['groupDesc']);
$wrote = $g->editBaselineWritten();
$t->check(
    'the written columns, and only those, are answered for the page',
    ['name'] === array_keys($wrote['fields'])
    && $wrote['fields']['name'] === FOGController::editHash('plain-edit')
);

// No baseline: the #2692 rule. The stale value is written back, no error.
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'desc-by-other' WHERE `groupID` = 1");
$g = new Group(1);
$g->set('name', 'plain-edit')->set('description', 'orig-desc');
$t->check('no baseline: saves with no error', (bool)$g->save());
$t->check(
    'no baseline: today\'s behavior, the posted value is written',
    'orig-desc' === editBaseGroupRow($pdo, 1)['groupDesc']
);

// A malformed baseline is dropped, not trusted.
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'desc-by-other' WHERE `groupID` = 1");
$g = new Group(1);
$g->setEditBaseline(['description' => 'not-a-hash', 'nosuchfield' => str_repeat('a', 64)]);
$g->set('description', 'orig-desc');
$t->check('a malformed baseline is ignored', (bool)$g->save() && 'orig-desc' === editBaseGroupRow($pdo, 1)['groupDesc']);

// ---------------------------------------------------------------------------
// 2. The emitted baseline carries no value.
// ---------------------------------------------------------------------------
$u = new User(1);
$json = json_encode($u->editBaselineData());
$t->check('premise: the user row has a password field', '' !== (string)$u->get('password'));
$t->check('a secret is never in the emitted baseline', false === strpos($json, $secret));
$t->check('and no plain value is: only 64-hex hashes', 1 === preg_match('/^\{"fields":\{("[a-zA-Z]+":"[0-9a-f]{64}",?)+\},"keyId":"[0-9a-f]{16}","at":"\d{4}-\d\d-\d\d \d\d:\d\d:\d\d"\}$/', $json));
// The key is per session: a new session key hashes the same value differently.
$one = FOGController::editHash('x');
$_SESSION = [];
$t->check('the hash key is per session', $one !== FOGController::editHash('x'));

// A save with no baseline (API, daemon, client check-in) makes no session key
// and does no hashing.
$_SESSION = [];
$g = new Group(1);
$g->set('name', 'no-baseline-save');
$t->check('premise: a plain save succeeds', (bool)$g->save());
$t->check('a plain save() makes no session key', !array_key_exists('fog_edit_base_key', $_SESSION));
$t->check('and the key id is empty without a key', '' === FOGController::editKeyId());

$t->check('NULL and empty hash the same', FOGController::editHash(null) === FOGController::editHash(''));

// The page emit point.
$GLOBALS['node'] = 'group';
$html = FOGPage::tabFields(
    [['name' => 'General', 'id' => 'g', 'generator' => function () {
        echo 'x';
    }]],
    new Group(1)
);
$t->check('tabFields emits the baseline element', false !== strpos($html, 'id="fog-edit-base"'));
$t->check('for this node and id', false !== strpos($html, 'data-node="group" data-id="1"'));
$t->check('as JSON the page cannot be broken out of', false === strpos(substr($html, strpos($html, 'fog-edit-base')), '</div>'));
$noObj = FOGPage::tabFields([], false);
$t->check('a page with no object emits none', false === strpos($noObj, 'fog-edit-base'));

// ---------------------------------------------------------------------------
// 3. The real page POST: RoleManagement::editPost() through handleEditPost().
// ---------------------------------------------------------------------------
class RigSent extends \Exception
{
    public $status;
    public $body;
}
/**
 * A real edit page with the auth gate stubbed and the terminal response
 * captured instead of exiting.
 */
trait RigEditPage
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new RigSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
    public function setObj($obj)
    {
        $this->obj = $obj;
    }
}
class RigRolePage extends RoleManagement
{
    use RigEditPage;

    public function runEdit(callable $build)
    {
        $this->handleEditPost('Role', 'ROLE_EDIT', 'ok', 'Ok', 'Fail', $build);
    }
}

/**
 * One real edit POST of the role page.
 *
 * @param int         $roleID the role
 * @param string      $tab    the tab id
 * @param array       $post   filter_input fields
 * @param array|null  $perms  the permission[] checkboxes, null for none
 * @param array|null  $base   the page's baseline data, null to send none
 * @param bool        $allperm post the Administrator (full access) toggle
 * @param array|null  $tasktype the tasktype[] checkboxes, null for none
 *
 * @return RigSent the status and body
 */
function editBaseRolePost($roleID, $tab, array $post, $perms, $base, $allperm = false, $tasktype = null)
{
    $GLOBALS['node'] = 'role';
    $GLOBALS['tab'] = $tab;
    // A successful save resets the Authorization cache, which empties the
    // task type names the Task Types tab validates against.
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $GLOBALS['filter_input_array_fixture'] = ['permission' => $perms, 'tasktype' => $tasktype];
    $_POST = $allperm ? ['allperm' => '1'] : [];
    if (null !== $base) {
        $_POST['fog_base'] = json_encode(['node' => 'role', 'id' => $roleID] + $base);
    }
    $page = (new \ReflectionClass(RigRolePage::class))->newInstanceWithoutConstructor();
    $page->setObj(new Role($roleID));
    try {
        $page->editPost();
    } catch (RigSent $sent) {
        return $sent;
    }
    throw new \RuntimeException('editPost() sent nothing');
}
/**
 * A Task Types tab save with "All task types" ticked.
 *
 * @param int   $roleID the role
 * @param array $base   the page's baseline data
 *
 * @return RigSent the status and body
 */
function editBaseRolePostAll($roleID, array $base)
{
    $GLOBALS['node'] = 'role';
    $GLOBALS['tab'] = 'role-tasktype';
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);
    $GLOBALS['filter_input_fixture'][INPUT_POST] = [];
    $GLOBALS['filter_input_array_fixture'] = ['permission' => null, 'tasktype' => null];
    $_POST = [
        'tasktypeall' => '1',
        'fog_base' => json_encode(['node' => 'role', 'id' => $roleID] + $base)
    ];
    $page = (new \ReflectionClass(RigRolePage::class))->newInstanceWithoutConstructor();
    $page->setObj(new Role($roleID));
    try {
        $page->editPost();
    } catch (RigSent $sent) {
        return $sent;
    }
    throw new \RuntimeException('editPost() sent nothing');
}
/**
 * @param PDO $pdo the connection
 * @param int $id  the role id
 *
 * @return array the role's permission names, sorted
 */
function editBasePermsOf(\PDO $pdo, $id)
{
    $names = $pdo->query("SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = $id")
        ->fetchAll(\PDO::FETCH_COLUMN);
    sort($names);

    return $names;
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (2, 'admin-role', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (3, 'stale-role', 'orig-desc')");

// 3a. General tab: the other admin changed the description; this tab changed
//     the name and re-posts the description it showed.
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("UPDATE `roles` SET `rDesc` = 'desc-by-other' WHERE `rID` = 3");
$sent = editBaseRolePost(3, 'role-general', ['role' => 'renamed', 'description' => 'orig-desc', 'allowednetworks' => ''], null, $baseline);
$row = (array)$pdo->query('SELECT * FROM `roles` WHERE `rID` = 3')->fetch(\PDO::FETCH_ASSOC);
$t->check('page POST, stale tab: 202', 202 === $sent->status);
$t->check('the name this tab changed is written', 'renamed' === $row['rName']);
$t->check('the description it left alone keeps the other admin\'s change', 'desc-by-other' === $row['rDesc']);
$t->check(
    'the response carries the written field\'s hash for the page',
    isset($sent->body['base']['fields']['name'])
    && FOGController::editHash('renamed') === $sent->body['base']['fields']['name']
    && !isset($sent->body['base']['fields']['description'])
);

// 3b. Both changed the name: 409, nothing written.
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("UPDATE `roles` SET `rName` = 'name-by-other' WHERE `rID` = 3");
$sent = editBaseRolePost(3, 'role-general', ['role' => 'name-by-me', 'description' => 'desc-by-me', 'allowednetworks' => ''], null, $baseline);
$row = (array)$pdo->query('SELECT * FROM `roles` WHERE `rID` = 3')->fetch(\PDO::FETCH_ASSOC);
$t->check('page POST, same column changed twice: HTTP 409', 409 === $sent->status);
$t->check('the body names the reason', isset($sent->body['error']) && false !== strpos($sent->body['error'], 'Reload'));
$t->check('nothing written', 'name-by-other' === $row['rName'] && 'desc-by-other' === $row['rDesc']);

// 3c. No fog_base: today's behavior, no error.
$sent = editBaseRolePost(3, 'role-general', ['role' => 'name-by-other', 'description' => 'desc-no-base', 'allowednetworks' => ''], null, null);
$t->check('page POST with no baseline: 202, no error', 202 === $sent->status);
$t->check('and the posted description is written', 'desc-no-base' === (string)$pdo->query('SELECT `rDesc` FROM `roles` WHERE `rID` = 3')->fetchColumn());


// ---------------------------------------------------------------------------
// 4. Role Permissions tab: the delta, and the guards on it.
// ---------------------------------------------------------------------------
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'image.view')");
$baseline = (new Role(3))->editBaselineData();
$t->check(
    'the permissions list is the role\'s own list in the baseline',
    ['host.view', 'image.view'] === editBaseSorted($baseline['lists']['permissions'])
);
// Another admin revokes image.view and adds snapin.view after the tab opened.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = 'image.view'");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'snapin.view')");
// The stale tab still shows host.view and image.view, and the user ticks
// host.edit.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'image.view', 'host.edit'], $baseline);
$t->check('stale Permissions tab saves: 202', 202 === $sent->status);
$t->check(
    'it does not restore the revoked permission, does not remove the added one, and adds its own',
    ['host.edit', 'host.view', 'snapin.view'] === editBasePermsOf($pdo, 3)
);
$t->check(
    'the response carries the list the tab now shows',
    isset($sent->body['base']['lists']['permissions'])
    && ['host.edit', 'host.view', 'image.view'] === editBaseSorted($sent->body['base']['lists']['permissions'])
);

// 4b. The last-admin guard judges the RESULTING list. The other admin granted
//     '*' to this role after the tab opened, and this role holds the only '*'.
//     The tab posts a list with no '*', which a guard on the posted list would
//     refuse; the result still holds '*'.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 2");
$pdo->exec("DELETE FROM `roleUserAssoc` WHERE `ruaRoleID` = 2");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (3, 1)");
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, '*')");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view'], $baseline);
$t->check('a stale list that leaves the other admin\'s * in place is allowed: 202', 202 === $sent->status);
$t->check('and the * stays', ['*', 'host.view'] === editBasePermsOf($pdo, 3));

// 4c. A delta that removes the last admin is refused, and nothing is written.
$baseline = (new Role(3))->editBaselineData();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view'], $baseline);
$t->check('a delta that removes the last administrator: HTTP 400', 400 === $sent->status);
$t->check(
    'with the guard\'s message',
    'This would leave no account able to administer FOG.' === ($sent->body['error'] ?? '')
);
$t->check('and nothing is written', ['*', 'host.view'] === editBasePermsOf($pdo, 3));

// 4d. The grant guard still runs on what the delta adds. Another role holds
//     '*' again, so the last-admin guard is not what answers.
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)");
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = '*'");
$baseline = (new Role(3))->editBaselineData();
// The caller does not hold '*'; the tab posts the full-access toggle, which
// adds '*' to the role.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view']]);
$sent = editBaseRolePost(3, 'role-permission', [], null, $baseline, true);
$t->check('adding full access without holding it is refused: HTTP 400', 400 === $sent->status);
$t->check(
    'by the grant guard, not the last-administrator guard',
    isset($sent->body['error']) && false !== strpos($sent->body['error'], 'full access')
);
// A refused grant changes nothing: the guard runs on every add before
// Role::_syncPermissions() deletes a row, so host.view is still held.
$t->check('and nothing is written, the removal of host.view included', ['host.view'] === editBasePermsOf($pdo, 3));
// The same add by a caller who holds it goes through.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], null, $baseline, true);
$t->check('the same add by a caller who holds it: 202', 202 === $sent->status);
$t->check('and is written', ['*'] === editBasePermsOf($pdo, 3));

// 4e. A '<node>.*' row is every action of the node (the delta is taken on
//     expanded sets). The role holds host.*; another admin narrows it to
//     host.view; this stale tab unticks only host.delete.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.*')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.create', 'host.edit', 'host.task'], $baseline);
$t->check('stale tab on a wildcard row saves: 202', 202 === $sent->status);
$t->check('the other admin\'s narrowing to host.view survives', ['host.view'] === editBasePermsOf($pdo, 3));
// The mirror: a partial row; the other admin adds host.task while this tab
// unticks host.edit.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'host.edit')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.task')");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view'], $baseline);
$t->check('stale tab on a partial row saves: 202', 202 === $sent->status);
$t->check('the other admin\'s added host.task survives, host.edit is gone', ['host.task', 'host.view'] === editBasePermsOf($pdo, 3));
// A full row is stored by name, so no later action is in it (#4215).
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
$baseline = (new Role(3))->editBaselineData();
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.create', 'host.edit', 'host.delete', 'host.task'], $baseline);
$t->check(
    'a full row is stored as its five names, not host.*',
    202 === $sent->status
    && ['host.create', 'host.delete', 'host.edit', 'host.task', 'host.view'] === editBasePermsOf($pdo, 3)
);

// 4f. 'tasktype.*' is more than today's ids: every type, including types added
//     later. Unticking "all" with every box still ticked removes it.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.*')");
$baseline = (new Role(3))->editBaselineData();
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $baseline, false, ['tasktype.1', 'tasktype.2']);
$t->check(
    'unticking "all task types" stores the explicit ids, not tasktype.*',
    202 === $sent->status && ['host.view', 'tasktype.1', 'tasktype.2'] === editBasePermsOf($pdo, 3)
);
// Another admin narrows tasktype.* to the explicit full set. A stale tab that
// still shows tasktype.* changes a host row only: the narrowing is kept.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.*')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = 'tasktype.*'");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'tasktype.1'), (3, 'tasktype.2')");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.edit'], $baseline);
$t->check(
    'a stale tab does not turn the explicit task type set back into tasktype.*',
    202 === $sent->status
    && ['host.edit', 'host.view', 'tasktype.1', 'tasktype.2'] === editBasePermsOf($pdo, 3)
);
// Another admin grants every task type while a stale tab unticks one. 'Every
// type but this one' cannot be stored: 409, nothing written.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.1'), (3, 'tasktype.2')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` LIKE 'tasktype.%'");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'tasktype.*')");
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $baseline, false, ['tasktype.1']);
$t->check('unticking a type after another admin granted all: 409', 409 === $sent->status);
$t->check('and nothing is written', ['host.view', 'tasktype.*'] === editBasePermsOf($pdo, 3));
// The 409 is for another admin's grant only. A grant for a removed task type
// (99) is dropped when this admin ticks "all" with no concurrent change.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.99')");
$baseline = (new Role(3))->editBaselineData();
$_POST = [];
$sent = editBaseRolePostAll(3, $baseline);
$t->check(
    'ticking "all" over a removed type\'s grant saves: 202, tasktype.* stored',
    202 === $sent->status && ['host.view', 'tasktype.*'] === editBasePermsOf($pdo, 3)
);
// A no-op "all" save on a role holding tasktype.* and a removed type's grant.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.*'), (3, 'tasktype.99')");
$baseline = (new Role(3))->editBaselineData();
$sent = editBaseRolePostAll(3, $baseline);
$t->check('a no-op "all" save is not a conflict', 202 === $sent->status);
// A node this tab did not change keeps its stored shape: another admin's
// explicit host rows are not folded into a new host.* grant.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'host.create'), (3, 'host.edit'), (3, 'host.task')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.delete')");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.create', 'host.edit', 'host.task', 'image.view'], $baseline);
$t->check(
    'an untouched node keeps its explicit rows; only image.view is added',
    202 === $sent->status
    && ['host.create', 'host.delete', 'host.edit', 'host.task', 'host.view', 'image.view'] === editBasePermsOf($pdo, 3)
);

// Granting full access stores '*' alone, as a whole-list save did, even when
// another admin added a row after the tab opened.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'image.view')");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view'], $baseline, true);
$t->check('granting full access stores * alone', 202 === $sent->status && ['*'] === editBasePermsOf($pdo, 3));

/**
 * @param mixed $obj the object
 *
 * @return array the page baseline
 */
function editBaseOpen($obj)
{
    return $obj->editBaselineData();
}
/**
 * Save a stale tab: bitrate posted as '', which the page showed for NULL.
 *
 * @param mixed $obj    the object
 * @param array $fields the baseline hashes
 *
 * @return bool
 */
function editBaseSaveStale($obj, array $fields)
{
    $obj->setEditBaseline($fields);
    $obj->set('description', 'null-test')->set('bitrate', '');

    return (bool)$obj->save();
}
/**
 * @param array $list a list
 *
 * @return array it, sorted
 */
function editBaseSorted(array $list)
{
    sort($list);

    return $list;
}
// Full access stays on role 2, so the last-admin guard is not what answers
// below. The caller holds everything.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);

// ---------------------------------------------------------------------------
// 5. The Permissions and Task Types tabs post halves of one list.
// ---------------------------------------------------------------------------
// 5a. Another admin revokes image.view and tasktype.1. This tab saves Task
//     Types, then Permissions with image.view still ticked.
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'image.view'), (3, 'tasktype.1')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` IN ('image.view', 'tasktype.1')");
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $baseline, false, ['tasktype.1', 'tasktype.2']);
$t->check('stale Task Types tab saves: 202', 202 === $sent->status);
$t->check(
    'it adds only its own grant: the revoked image.view and tasktype.1 stay revoked',
    ['host.view', 'tasktype.2'] === editBasePermsOf($pdo, 3)
);
$t->check(
    'the base it answers is the list the tab now shows, not the stored list',
    isset($sent->body['base']['lists']['permissions'])
    && ['host.view', 'image.view', 'tasktype.1', 'tasktype.2'] === editBaseSorted($sent->body['base']['lists']['permissions'])
);
$merged = $baseline;
$merged['lists'] = $sent->body['base']['lists'];
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'image.view'], $merged);
$t->check('then the Permissions tab saves: 202', 202 === $sent->status);
$t->check(
    'image.view ticked on a stale tab does not come back; tasktype.1 stays revoked',
    ['host.view', 'tasktype.2'] === editBasePermsOf($pdo, 3)
);

// 5b. The mirror: another admin revokes tasktype.1; this tab saves Permissions,
//     then a stale Task Types tab with tasktype.1 still ticked.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.1')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = 'tasktype.1'");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.edit'], $baseline);
$t->check('stale Permissions tab saves: 202', 202 === $sent->status);
$t->check('it does not restore the revoked tasktype.1', ['host.edit', 'host.view'] === editBasePermsOf($pdo, 3));
$merged = $baseline;
$merged['lists'] = $sent->body['base']['lists'];
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $merged, false, ['tasktype.1']);
$t->check('stale Task Types tab saves: 202', 202 === $sent->status);
$t->check('and does not restore it either', ['host.edit', 'host.view'] === editBasePermsOf($pdo, 3));

// 5b2. Another admin ADDS rows this tab never showed. A save of one tab must
//      not put them in the baseline of the other tab, or that tab's next save
//      removes them.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'snapin.view'), (3, 'tasktype.2')");
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $baseline, false, ['tasktype.1']);
$t->check('Task Types saves with rows it never showed in the table: 202', 202 === $sent->status);
$merged = $baseline;
$merged['lists'] = $sent->body['base']['lists'];
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view'], $merged);
$t->check('the Permissions tab then does not remove the other admin\'s snapin.view', in_array('snapin.view', editBasePermsOf($pdo, 3), true));
$t->check('and tasktype.2 was not removed by the stale Task Types half', in_array('tasktype.2', editBasePermsOf($pdo, 3), true));
$t->check('tasktype.1 from the Task Types save is kept', in_array('tasktype.1', editBasePermsOf($pdo, 3), true));
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.1')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'tasktype.2')");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'host.edit'], $baseline);
$merged = $baseline;
$merged['lists'] = $sent->body['base']['lists'];
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $merged, false, ['tasktype.1']);
$t->check('the Task Types tab then does not remove the other admin\'s tasktype.2', in_array('tasktype.2', editBasePermsOf($pdo, 3), true));

// 5c. The last-admin guard judges the stored list on the Task Types tab too.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` IN (2, 3)");
$pdo->exec("DELETE FROM `roleUserAssoc`");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (3, 1)");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view')");
$baseline = (new Role(3))->editBaselineData();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-tasktype', [], null, $baseline, false, ['tasktype.1']);
$t->check('a Task Types save that leaves no administrator: HTTP 400', 400 === $sent->status);
$t->check('and writes nothing', ['host.view'] === editBasePermsOf($pdo, 3));

// ---------------------------------------------------------------------------
// 6. One source for the list a save stores.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$noisy = ['host.view', ' ', '', 'image.view ', 'image.view', "\t"];
$role = new Role(3);
$role->get('permissions');
$role->set('permissions', $noisy);
$resulting = editBaseSorted($role->resultingPermissions());
$role->save();
$t->check('no baseline: the guarded list is the stored list', $resulting === editBasePermsOf($pdo, 3));
$t->check('and it holds no blank or duplicate', ['host.view', 'image.view'] === $resulting);
// With a baseline whose list also carries blanks, and a row another admin added.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'snapin.view')");
$role = new Role(3);
$role->setEditBaseline([], ['permissions' => ['host.view', ' ', '']]);
$role->set('permissions', ['host.view', 'image.view', ' ', '']);
$resulting = editBaseSorted($role->resultingPermissions());
$role->save();
$t->check('with a baseline: the guarded list is the stored list', $resulting === editBasePermsOf($pdo, 3));
$t->check('and keeps the other admin\'s row', ['host.view', 'image.view', 'snapin.view'] === $resulting);

// ---------------------------------------------------------------------------
// 7. Re-login: a baseline made under another session key is ignored.
// ---------------------------------------------------------------------------
$pdo->exec("UPDATE `roles` SET `rName` = 'key-test', `rDesc` = 'd0' WHERE `rID` = 3");
$baseline = (new Role(3))->editBaselineData();
$t->check('premise: the baseline carries a key id', 1 === preg_match('/^[0-9a-f]{16}$/', (string)$baseline['keyId']));
$pdo->exec("UPDATE `roles` SET `rName` = 'name-by-other' WHERE `rID` = 3");
// Sign out, sign in: a new session key.
$_SESSION = ['fog_edit_base_key' => bin2hex(random_bytes(32))];
$sent = editBaseRolePost(3, 'role-general', ['role' => 'name-by-me', 'description' => 'd0', 'allowednetworks' => ''], null, $baseline);
$t->check('old tab after re-login: 202, no false 409', 202 === $sent->status);
$t->check(
    'and the change is written (no baseline in force)',
    'name-by-me' === (string)$pdo->query('SELECT `rName` FROM `roles` WHERE `rID` = 3')->fetchColumn()
);
$t->check('and no stale base is answered', !isset($sent->body['base']));

// 7b. The list baseline is plain names, not keyed hashes, so it survives the
//     new key: an old Permissions tab still does not restore a revoked row.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'snapin.view')");
$baseline = (new Role(3))->editBaselineData();
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = 'snapin.view'");
$_SESSION = ['fog_edit_base_key' => bin2hex(random_bytes(32))];
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'snapin.view', 'image.view'], $baseline);
$t->check('old Permissions tab after re-login: 202', 202 === $sent->status);
$t->check('another admin\'s revoke is kept, the tab\'s own add is made', ['host.view', 'image.view'] === editBasePermsOf($pdo, 3));

// 7c. The same old tab saves twice. The first save must move the tab's list
//     baseline, or the second re-applies it and restores a revoke made in
//     between.
$t->check(
    'the re-login save answers the list the tab now shows',
    isset($sent->body['base']['lists']['permissions'])
    && ['host.view', 'image.view', 'snapin.view'] === editBaseSorted($sent->body['base']['lists']['permissions'])
);
$t->check('and no field hashes under the new key', [] === ($sent->body['base']['fields'] ?? []));
$merged = $baseline;
$merged['lists'] = $sent->body['base']['lists'] ?? [];
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` = 'image.view'");
$sent = editBaseRolePost(3, 'role-permission', [], ['host.view', 'snapin.view', 'image.view', 'group.view'], $merged);
$t->check('the second save from that tab: 202', 202 === $sent->status);
$t->check(
    'the revoke made between its two saves is kept',
    ['group.view', 'host.view'] === editBasePermsOf($pdo, 3)
);

// ---------------------------------------------------------------------------
// 8. A 409 code is not an edit conflict; only EditConflict is. A DuplicateKey
// is a 409 too.
// ---------------------------------------------------------------------------
$page = (new \ReflectionClass(RigRolePage::class))->newInstanceWithoutConstructor();
$page->setObj(new Role(3));
$_POST = [];
// $sent stays null when nothing is sent, which records a FAIL.
$sent = null;
try {
    $page->runEdit(function (&$serverFault) {
        throw new \Exception('a database error', 409);
    });
} catch (RigSent $sent) {
}
$t->check('an exception that merely carries code 409 is HTTP 400', null !== $sent && 400 === $sent->status);
$sent = null;
try {
    $page->runEdit(function (&$serverFault) {
        throw new EditConflict('changed');
    });
} catch (RigSent $sent) {
}
$t->check('an EditConflict is HTTP 409', null !== $sent && 409 === $sent->status);
// A taken unique value on an update is a DuplicateKey: HTTP 409, the sentence,
// no table or key name, no value (scorecard gap 19).
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (91, 'dupone91'), (92, 'duptwo92')");
$dupPage = (new \ReflectionClass(RigRolePage::class))->newInstanceWithoutConstructor();
$dupPage->setObj(new Role(92));
$sent = null;
try {
    $dupPage->runEdit(function (&$serverFault) {
        $role = new Role(92);
        $role->set('name', 'dupone91')->save();
    });
} catch (RigSent $sent) {
}
$t->check('an update onto a taken unique value is HTTP 409', null !== $sent && 409 === $sent->status);
$t->check(
    'the 409 shows the sentence: names the field, not the table, the key or the value',
    null !== $sent
    && false !== strpos((string)($sent->body['error'] ?? ''), 'already in use')
    && !preg_match('/roles|rName|dupone91|for key|Duplicate/i', (string)($sent->body['error'] ?? ''))
);
$t->check(
    'the refused update left the row unchanged',
    'duptwo92' === $pdo->query('SELECT `rName` FROM `roles` WHERE `rID` = 92')->fetchColumn()
);

// ---------------------------------------------------------------------------
// 9. StorageNode edit goes through handleEditPost().
// ---------------------------------------------------------------------------
class RigStorageNodePage extends StorageNodeManagement
{
    use RigEditPage;
}
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmSnapinPath`, `ngmWebroot`, `ngmUser`, `ngmPass`) "
    . "VALUES (1, 'node-one', 1, '127.0.0.1', '/images', '/images', '/snapins', '/fog', 'fog', 'x')"
);
// NULL and '' are one value: a form posts '' for a NULL column. ngmMaxBitrate
// (bitrate) is nullable.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMaxBitrate` = NULL WHERE `ngmID` = 1");
// Untyped: other tests declare a stub StorageNode that phpstan
// merges into the real one.
$opened = editBaseOpen(new StorageNode(1));
$t->check(
    'premise: the column is NULL and the page baseline hashes it as empty',
    null === $pdo->query('SELECT `ngmMaxBitrate` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn()
    && FOGController::editHash('') === $opened['fields']['bitrate']
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMaxBitrate` = '99' WHERE `ngmID` = 1");
$t->check(
    'an untouched NULL column posted as empty saves without a conflict',
    editBaseSaveStale(new StorageNode(1), $opened['fields'])
);
$t->check(
    'and keeps the other writer\'s value',
    '99' === (string)$pdo->query('SELECT `ngmMaxBitrate` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn()
);
// The page showed '5'; another writer set NULL; the user clears the field
// and posts ''. NULL and '' are one value, so this is no clash.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMaxBitrate` = '5' WHERE `ngmID` = 1");
$opened = editBaseOpen(new StorageNode(1));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMaxBitrate` = NULL WHERE `ngmID` = 1");
$conflict = null;
try {
    $saved = editBaseSaveStale(new StorageNode(1), $opened['fields']);
} catch (EditConflict $conflict) {
    $saved = false;
}
$t->check('clearing a field another writer set to NULL is no conflict', null === $conflict && $saved);

// The node answers nothing on the network, so the General tab returns its
// warning, which must survive handleEditPost().
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable()
    {
        return [false];
    }
});
$GLOBALS['node'] = 'storagenode';
$GLOBALS['tab'] = 'storagenode-general';
$GLOBALS['filter_input_fixture'][INPUT_POST] = [
    'storagenode' => 'node-renamed',
    'ip' => '127.0.0.1',
    'user' => 'fog',
    'pass' => 'x',
    'description' => 'by-edit',
    'path' => '/images',
    'ftppath' => '/images',
    'snapinpath' => '/snapins',
    'webroot' => '/fog',
    'storagegroupID' => '1',
];
$_POST = [];
$page = (new \ReflectionClass(RigStorageNodePage::class))->newInstanceWithoutConstructor();
$page->setObj(new StorageNode(1));
try {
    $page->editPost();
    $sent = null;
} catch (RigSent $sent) {
}
$t->check('StorageNode edit through handleEditPost(): 202', null !== $sent && 202 === $sent->status);
$t->check(
    'the field is stored',
    'node-renamed' === (string)$pdo->query('SELECT `ngmMemberName` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn()
    && 'by-edit' === (string)$pdo->query('SELECT `ngmMemberDescription` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn()
);
$t->check(
    'the warning body is intact',
    null !== $sent
    && isset($sent->body['warning'], $sent->body['title'])
    && false !== strpos($sent->body['warning'], 'did not answer')
    && false !== strpos($sent->body['warning'], 'Storage Node updated successfully')
);

$t->finish();
