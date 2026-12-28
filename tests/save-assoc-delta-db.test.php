<?php
/**
 * An association save applies what the object CHANGED, not the whole list.
 *
 * assocSetter() and Image::save()'s host list used to read the table at save
 * time and make it equal the list the object had read lazily and edited in
 * memory. A link another writer added between that read and the save is in
 * the table and not in the list, so the save deleted it. They now take the
 * list as first read, add the links the object added and remove the links it
 * dropped, and leave every other link alone.
 *
 * Drives the real save() against a real server:
 *
 * - two hosts loaded from one row, each adding a different group: both links
 *   persist;
 * - a link inserted by a third writer after the load survives the save;
 * - a removal still removes, an add still adds, and a whole-list set() (the
 *   REST edit contract) removes the links that were there at the load and
 *   adds the new ones, but not a link added concurrently;
 * - the same for the hosts of an image;
 * - a new object, which read nothing, still gets all its links;
 * - the same for the permissions of a role (a permission another writer
 *   revoked is not put back, the grant guard still runs) and the power
 *   management tasks of a host.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_assocdelta_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/save-assoc-delta-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Db\PDODB;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Role;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP save assoc delta DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('save-assoc-delta-db');

$database = 'fog_assocdelta_' . getmypid();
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

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'assoc-tester', 'x')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

// Three groups, two hosts (each with the MAC a host needs to load) and an
// image with its type rows.
foreach ([1, 2, 3] as $gid) {
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES ($gid, 'g$gid')");
}
foreach ([1, 2, 3] as $hid) {
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($hid, 'host$hid')");
    $pdo->exec(
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) "
        . "VALUES ($hid, '00:11:22:33:44:5$hid', '1')"
    );
}
$pdo->exec("INSERT INTO `imageTypes` VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (5, 'Linux')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageOSID`) VALUES (7, 'img', '/images/img', 1, 1, 5)"
);

$t = new FogChecks();

/**
 * The group ids a host is linked to, sorted.
 *
 * @param PDO $pdo the connection
 * @param int $hid the host
 *
 * @return array
 */
function groupsOf(\PDO $pdo, $hid)
{
    $ids = $pdo->query("SELECT `gmGroupID` FROM `groupMembers` WHERE `gmHostID` = $hid")
        ->fetchAll(\PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
}

/**
 * The host ids an image is assigned to, sorted.
 *
 * @param PDO $pdo the connection
 *
 * @return array
 */
function hostsOfImage(\PDO $pdo)
{
    $ids = $pdo->query('SELECT `hostID` FROM `hosts` WHERE `hostImage` = 7')
        ->fetchAll(\PDO::FETCH_COLUMN);
    $ids = array_map('intval', $ids);
    sort($ids);

    return $ids;
}

// ---------------------------------------------------------------------------
// 1. Two writers add different groups to one host: both links persist.
// ---------------------------------------------------------------------------
$a = new Host(1);
$b = new Host(1);
$a->addGroup([1]);
$b->addGroup([2]);
$t->check('A saves', (bool)$a->save());
$t->check('B saves', (bool)$b->save());
$t->check('both links persist, B did not delete A\'s', [1, 2] === groupsOf($pdo, 1));

// ---------------------------------------------------------------------------
// 2. A link inserted by someone else after the load survives the save.
// ---------------------------------------------------------------------------
$c = new Host(2);
$c->addGroup([1]);
// The load of the list happened at addGroup(). Now a third writer links group 2.
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 2)');
$t->check('C saves', (bool)$c->save());
$t->check('the concurrent link survived, and the added one is there', [1, 2] === groupsOf($pdo, 2));

// ---------------------------------------------------------------------------
// 3. A removal still removes. And not a link added behind the object's back.
// ---------------------------------------------------------------------------
$d = new Host(1);
$d->removeGroup([1]);
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 3)');
$t->check('D saves', (bool)$d->save());
$t->check('the removed link is gone, the others stay', [2, 3] === groupsOf($pdo, 1));

// A removal of a link another writer already removed is a no-op, not an error.
$e = new Host(1);
$e->removeGroup([3]);
$pdo->exec('DELETE FROM `groupMembers` WHERE `gmHostID` = 1 AND `gmGroupID` = 3');
$t->check('E saves although the link was already gone', (bool)$e->save());
$t->check('and the rest is untouched', [2] === groupsOf($pdo, 1));

// ---------------------------------------------------------------------------
// 4. The REST edit contract: the submitted list is the whole membership, as
//    the object read it. A whole-list set() removes what was there at the load
//    and is not in the list, and adds what is new -- not a concurrent link.
// ---------------------------------------------------------------------------
$pdo->exec('DELETE FROM `groupMembers` WHERE `gmHostID` = 3');
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (3, 1)');
$f = new Host(3);
$f->set('groups', [3]);
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (3, 2)');
$t->check('F saves', (bool)$f->save());
$t->check(
    'the list is the membership as read: 1 removed, 3 added, the concurrent 2 kept',
    [2, 3] === groupsOf($pdo, 3)
);

// The same edit built the way RouteEntityWrite::_applyEditAssociations() builds it.
$pdo->exec('DELETE FROM `groupMembers` WHERE `gmHostID` = 3');
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (3, 1)');
$g = new Host(3);
$submitted = [3];
$toAdd = array_diff($submitted, (array)$g->get('groups'));
$toRem = array_diff((array)$g->get('groups'), $submitted);
$g->removeGroup($toRem)->addGroup($toAdd);
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (3, 2)');
$t->check('G saves', (bool)$g->save());
$t->check('the REST shape gives the same result', [2, 3] === groupsOf($pdo, 3));

// ---------------------------------------------------------------------------
// 5. The other direction: a group's hosts.
// ---------------------------------------------------------------------------
$pdo->exec('DELETE FROM `groupMembers`');
$ga = new Group(1);
$gb = new Group(1);
$ga->addHost([1]);
$gb->addHost([2]);
$t->check('group A saves', (bool)$ga->save());
$t->check('group B saves', (bool)$gb->save());
$hostsOfGroup = array_map(
    'intval',
    $pdo->query('SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = 1 ORDER BY 1')
        ->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check('both hosts are members of the group', [1, 2] === $hostsOfGroup);

// ---------------------------------------------------------------------------
// 6. An image's host list (Image::save).
// ---------------------------------------------------------------------------
$ia = new Image(7);
$ib = new Image(7);
$ia->addHost([1]);
$ib->addHost([2]);
$t->check('image A saves', (bool)$ia->save());
$t->check('image B saves', (bool)$ib->save());
$t->check('both hosts are on the image, B did not unassign A\'s', [1, 2] === hostsOfImage($pdo));

$ic = new Image(7);
$ic->removeHost([1]);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 7 WHERE `hostID` = 3');
$t->check('image C saves', (bool)$ic->save());
$t->check(
    'the removed host is off the image, and a host assigned behind its back stays',
    [2, 3] === hostsOfImage($pdo)
);

$id = new Image(7);
$id->set('hosts', [1]);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 7 WHERE `hostID` = 1');
$id->save();
// The list as read was [2, 3], and was replaced by [1]: 2 and 3 go, 1 stays on.
$t->check('a whole-list set() removes what was read and is absent', [1] === hostsOfImage($pdo));

// Emptying the host list must not skip the rest of save() (#2689): the
// storage groups set in the same save are written too.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'sg1'), (2, 'sg2')");
$pdo->exec(
    'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
    . "VALUES (7, 1, '1')"
);
$ie = new Image(7);
$ie->set('hosts', []);
$ie->set('storagegroups', [2]);
$t->check('an image with its last host removed saves', (bool)$ie->save());
$t->check('the image has no host', [] === hostsOfImage($pdo));
$groups = array_map(
    'intval',
    $pdo->query('SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = 7 ORDER BY 1')
        ->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check(
    'the storage groups set in the same save are written (got ' . json_encode($groups) . ')',
    [2] === $groups
);
// A primary group that is kept gets its flag back on the same kind of save.
$pdo->exec('UPDATE `hosts` SET `hostImage` = 7 WHERE `hostID` = 1');
$pdo->exec("UPDATE `imageGroupAssoc` SET `igaPrimary` = '1' WHERE `igaImageID` = 7");
$ig = new Image(7);
$ig->get('hosts');
$ig->set('hosts', []);
$ig->set('storagegroups', [1, 2]);
$t->check('an image saves with its last host removed and a group added', (bool)$ig->save());
$groups = array_map(
    'intval',
    $pdo->query('SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = 7 ORDER BY 1')
        ->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check('the added group is written (got ' . json_encode($groups) . ')', [1, 2] === $groups);
$primary = $pdo->query(
    "SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = 7 AND `igaPrimary` = '1'"
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'the kept primary group is still primary (got ' . json_encode($primary) . ')',
    ['2'] === array_map('strval', $primary)
);

// ---------------------------------------------------------------------------
// 7. An object that read nothing (new) still gets every link it names.
// ---------------------------------------------------------------------------
$new = (new Group())->set('name', 'brand-new');
$new->addHost([1, 2, 3]);
$t->check('a new group saves', (bool)$new->save());
$newID = (int)$new->get('id');
$linked = array_map(
    'intval',
    $pdo->query("SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = $newID ORDER BY 1")
        ->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check('a new group has all the hosts it was given', [1, 2, 3] === $linked);

// ---------------------------------------------------------------------------
// 8. Role permissions: the same delta. A permission another writer revoked
//    after this object's lazy read is not put back, a permission it added is
//    added, and the grant guard still runs on every add.
// ---------------------------------------------------------------------------
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
// The last-administrator guard on a revoke needs an administrator to remain.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (2, 'admin-role')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'race-role')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, 'host.view'), (1, 'image.view')");
/**
 * @param PDO $pdo the connection
 *
 * @return array the role's permission names, sorted
 */
function rolePerms(\PDO $pdo)
{
    $names = $pdo->query('SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = 1')
        ->fetchAll(\PDO::FETCH_COLUMN);
    sort($names);

    return $names;
}
$ra = new Role(1);
$rb = new Role(1);
$ra->get('permissions');
$rb->get('permissions');
$ra->set('permissions', ['host.view']);
$rb->set('permissions', ['host.view', 'image.view', 'snapin.view']);
$t->check('role A saves its revoke', (bool)$ra->save());
$t->check('role B saves its add', (bool)$rb->save());
$t->check(
    'A\'s revoke stays and B\'s add landed',
    ['host.view', 'snapin.view'] === rolePerms($pdo)
);
// The grant guard still runs on an add: a name the registry does not know is
// refused, and nothing is written for it.
$rc = new Role(1);
$rc->get('permissions');
$rc->set('permissions', ['host.view', 'snapin.view', 'no.such.permission']);
$refused = false;
try {
    @$rc->save();
} catch (\Exception $e) {
    $refused = true;
}
$t->check('an unknown permission is still refused on add', $refused);
$t->check('and is not written', ['host.view', 'snapin.view'] === rolePerms($pdo));
// A retry on the same object runs the guard again: the refused save must not
// have moved the baseline, or the retry would see nothing to add.
$retried = false;
try {
    @$rc->save();
} catch (\Exception $e) {
    $retried = true;
}
$t->check('a retry of the refused save is refused again', $retried);
// An object with no baseline -- built from a row array, as loadMany() builds
// it, so loadItem() never records what it read -- diffs the whole table.
$roleRow = $pdo->query('SELECT * FROM `roles` WHERE `rID` = 1')
    ->fetch(\PDO::FETCH_ASSOC);
$rd = new Role($roleRow);
$rd->set('permissions', ['host.view']);
$baselineOf = new \ReflectionProperty($rd, 'assocBaseline');
$baselineOf->setAccessible(true);
$t->check(
    'the array-built role carries no permissions baseline',
    !array_key_exists('permissions', (array)$baselineOf->getValue($rd))
);
$t->check('a role that never read its permissions still saves', (bool)$rd->save());
$t->check('and its list is the whole list', ['host.view'] === rolePerms($pdo));

// ---------------------------------------------------------------------------
// 9. Host power management tasks: a task another writer added after this
//    host's read is kept; a task this host dropped is removed.
// ---------------------------------------------------------------------------
$pdo->exec(
    "INSERT INTO `powerManagement` (`pmID`, `pmHostID`, `pmMin`, `pmHour`, `pmDom`, `pmMonth`, `pmDow`, `pmAction`) "
    . "VALUES (1, 1, '0', '1', '*', '*', '*', 'shutdown'), (2, 1, '0', '2', '*', '*', '*', 'shutdown')"
);
$ha = new Host(1);
$ha->get('powermanagementtasks');
$pdo->exec(
    "INSERT INTO `powerManagement` (`pmID`, `pmHostID`, `pmMin`, `pmHour`, `pmDom`, `pmMonth`, `pmDow`, `pmAction`) "
    . "VALUES (3, 1, '0', '3', '*', '*', '*', 'shutdown')"
);
$ha->set('powermanagementtasks', [1]);
$t->check('host saves its power management list', (bool)$ha->save());
$pm = array_map(
    'intval',
    $pdo->query('SELECT `pmID` FROM `powerManagement` WHERE `pmHostID` = 1 ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check('the dropped task is gone, the task added behind its back stays', [1, 3] === $pm);

$t->finish();
