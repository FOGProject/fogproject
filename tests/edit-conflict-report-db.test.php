<?php
/**
 * An edit conflict says what conflicts, and the page can resolve it.
 *
 * An edit save whose changed column another writer also changed throws
 * EditConflict from FOGController::save(), and handleEditPost() answers 409.
 * The exception now carries one entry per field, and the 409 body carries
 * `conflicts` and `labels` next to the old `error` and `title`.
 *
 * Drives the real save() and the real handleEditPost() against a real server:
 *
 * - a scalar conflict carries both values and the hashes the page resolves with;
 * - the 409 body keeps error and title, adds conflicts and labels, and maps a
 *   conflict to the one POST key that holds the user's value;
 * - Keep mine and Take theirs, as the page sends them, write and skip;
 * - a secret column returns no value, anywhere in the body;
 * - the one list conflict (Role task types) carries added/removed sets;
 * - who and when go to a user who may read the audit trail, and "another
 *   user" with no time goes to anyone else;
 * - the loaded value comes from the audit trail only when its hash matches;
 * - a failed audit lookup still answers the 409;
 * - a conflicting save writes nothing, the other columns included.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editconf_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-conflict-report-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGController;
use FOG\Db\PDODB;
use FOG\Exception\EditConflict;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Role;
use FOG\Items\User;
use FOG\Pages\RoleManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit conflict report DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
FogTestHarness::boot('edit-conflict-report-db');

$database = 'fog_editconf_' . getmypid();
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

// The signed-in user is 1. Users 2 and 3 are the other writers.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uDisplay`) VALUES (1, 'base-tester', 'x', '')");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uDisplay`) VALUES (2, 'writer-user', 'x', 'Writer Display')");
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uDisplay`) VALUES (3, 'plain-writer', 'x', '')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$_SESSION = [];

$t = new FogChecks();

// ---------------------------------------------------------------------------
// The rig: the real handleEditPost() with the auth gate stubbed and the
// terminal response captured instead of sent.
// ---------------------------------------------------------------------------
class ECRSent extends \Exception
{
    public $status;
    public $body;
    public $raw;
}
class ECRPage extends RoleManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new ECRSent('sent');
        $sent->status = $code;
        $sent->raw = $body;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
    public function setObj($obj)
    {
        $this->obj = $obj;
    }
    /**
     * The edit handler around a save of the given values.
     *
     * @param array $set friendly key => value, set on the object
     */
    public function runSave(array $set)
    {
        $this->handleEditPost(
            'Group',
            'GROUP_EDIT',
            'ok',
            'Ok',
            'Fail',
            function (&$serverFault) use ($set) {
                foreach ($set as $key => $val) {
                    $this->obj->set($key, $val);
                }
                $this->obj->save();
            }
        );
    }
}

/**
 * One edit POST through handleEditPost().
 *
 * @param object $obj  the object, loaded after the other writer's change
 * @param string $node the node the baseline names
 * @param array  $set  friendly key => value the save sets
 * @param array  $post the form fields posted (input name => value)
 * @param array  $base the page's baseline data
 *
 * @return ECRSent the status and body
 */
function ecrPost($obj, $node, array $set, array $post, array $base)
{
    $GLOBALS['node'] = $node;
    $_POST = $post + [
        'fog_base' => json_encode(['node' => $node, 'id' => $obj->get('id')] + $base)
    ];
    $page = (new \ReflectionClass(ECRPage::class))->newInstanceWithoutConstructor();
    $page->setObj($obj);
    try {
        $page->runSave($set);
    } catch (ECRSent $sent) {
        return $sent;
    }
    throw new \RuntimeException('handleEditPost() sent nothing');
}
/**
 * The caller's permissions.
 *
 * @param array $perms the permission names
 */
function ecrCaller(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
}
/**
 * A group another writer changed after the page loaded.
 *
 * @param PDO $pdo the connection
 * @param int $id  the group id
 *
 * @return array the page's baseline data, from before the change
 */
function ecrGroup(\PDO $pdo, $id)
{
    $pdo->exec(
        "INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) "
        . "VALUES ($id, 'orig-name-$id', 'orig-desc')"
    );
    $base = (new Group($id))->editBaselineData();
    $pdo->exec("UPDATE `groups` SET `groupDesc` = 'desc-by-other' WHERE `groupID` = $id");

    return $base;
}
/**
 * One audit change row, as the audit trail writes it.
 *
 * @param PDO    $pdo   the connection
 * @param string $type  the subject type
 * @param int    $id    the subject id
 * @param string $field the column key
 * @param string $old   the old value
 * @param string $by    the writer's username
 * @param string $time  the row's time
 * @param int    $red   acRedacted
 */
function ecrAudit(\PDO $pdo, $type, $id, $field, $old, $by, $time, $red = 0)
{
    $st = $pdo->prepare(
        'INSERT INTO `auditLog` (`alCreatedTime`, `alCreatedBy`, `alType`) '
        . "VALUES (?, ?, 'update')"
    );
    $st->execute([$time, $by]);
    $al = (int)$pdo->lastInsertId();
    $st = $pdo->prepare(
        'INSERT INTO `auditChange` (`acAuditID`, `acSubjectType`, `acSubjectID`, '
        . '`acField`, `acOldValue`, `acRedacted`) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $st->execute([$al, $type, $id, $field, $old, $red]);
}
/**
 * A time after the page loaded.
 *
 * @param array $base    the baseline data
 * @param int   $seconds how long after
 *
 * @return string
 */
function ecrAfter(array $base, $seconds)
{
    return (new \DateTime($base['at']))
        ->modify('+' . (int)$seconds . ' seconds')
        ->format('Y-m-d H:i:s');
}
/**
 * @param PDO $pdo the connection
 * @param int $id  the group id
 *
 * @return array the groups row
 */
function ecrGroupRow(\PDO $pdo, $id)
{
    return (array)$pdo->query("SELECT * FROM `groups` WHERE `groupID` = $id")
        ->fetch(\PDO::FETCH_ASSOC);
}
/**
 * The conflict entry of a 409 body for one field.
 *
 * @param ECRSent $sent  the response
 * @param string  $field the column key
 *
 * @return array|null
 */
function ecrEntry(ECRSent $sent, $field)
{
    foreach ((array)($sent->body['conflicts'] ?? []) as $c) {
        if ($field === ($c['field'] ?? null)) {
            return $c;
        }
    }

    return null;
}

// Set before the first permission check: the registry memoizes the task type
// ids it finds.
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);
ecrCaller(['*']);

// ---------------------------------------------------------------------------
// 1. The exception: a scalar conflict.
// ---------------------------------------------------------------------------
$base = ecrGroup($pdo, 1);
$t->check('premise: the baseline carries when the page loaded', 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)($base['at'] ?? '')));
$g = new Group(1);
$g->setEditBaseline($base['fields']);
$g->set('description', 'desc-by-me');
$caught = null;
try {
    $g->save();
} catch (EditConflict $caught) {
}
$t->check('a column both changed throws EditConflict', null !== $caught);
$list = null === $caught ? [] : $caught->conflicts();
$t->check('with one entry', 1 === count($list));
$e = $list[0] ?? [];
$t->check('the entry names the field', 'description' === ($e['field'] ?? null));
$t->check('yours is the posted value', 'desc-by-me' === ($e['yours'] ?? null));
$t->check('theirs is the stored value', 'desc-by-other' === ($e['theirs'] ?? null));
$t->check('yoursHash is the hash of the posted value', ($e['yoursHash'] ?? null) === FOGController::editHash('desc-by-me'));
$t->check('theirsHash is the hash of the stored value', ($e['theirsHash'] ?? null) === FOGController::editHash('desc-by-other'));
$t->check('baseHash is the posted baseline', ($e['baseHash'] ?? null) === $base['fields']['description']);
$t->check('the old sentence stays on the exception', null !== $caught && false !== strpos($caught->getMessage(), 'description'));
$t->check('the exception has no plain EditConflict arguments: one built with a message only has no entries', [] === (new EditConflict('x'))->conflicts());

// ---------------------------------------------------------------------------
// 2. The 409 body.
// ---------------------------------------------------------------------------
$sent = ecrPost(new Group(1), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('page POST: HTTP 409', 409 === $sent->status);
$t->check('the body keeps error', isset($sent->body['error']) && false !== strpos($sent->body['error'], 'Reload'));
$t->check('the body keeps title', ($sent->body['title'] ?? null) === 'Fail');
$t->check('the body adds conflicts', isset($sent->body['conflicts']) && 1 === count($sent->body['conflicts']));
$t->check('the body adds labels', isset($sent->body['labels']['keepMine'], $sent->body['labels']['takeTheirs'], $sent->body['labels']['title']));
$e = (array)ecrEntry($sent, 'description');
$t->check('the entry has a label', isset($e['label']) && '' !== $e['label']);
$t->check('the entry has yours and theirs', 'desc-by-me' === ($e['yours'] ?? null) && 'desc-by-other' === ($e['theirs'] ?? null));
$t->check('the entry has both hashes', ($e['yoursHash'] ?? null) === FOGController::editHash('desc-by-me') && ($e['theirsHash'] ?? null) === FOGController::editHash('desc-by-other'));
$t->check('inputs lists the one POST key that holds the value', ['description'] === ($e['inputs'] ?? null) && !array_key_exists('input', $e));
$sent2 = ecrPost(new Group(1), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me', 'description2' => 'desc-by-me'], $base);
$e2 = (array)ecrEntry($sent2, 'description');
$t->check('two POST keys with the value: still 409', 409 === $sent2->status && [] !== $e2);
$t->check('inputs lists both keys, for the page to tell apart', ['description', 'description2'] === (static function ($l) {
    sort($l);

    return $l;
})((array)($e2['inputs'] ?? [])));
$sent3 = ecrPost(new Group(1), 'group', ['description' => 'desc-by-me'], ['unrelated' => 'x'], $base);
$t->check('no POST key holds the value: no inputs', !array_key_exists('inputs', (array)ecrEntry($sent3, 'description')));
// A value that is not UTF-8 must not empty the 409: json_encode() would
// return false and the page would get no body at all.
$sent4 = ecrPost(new Group(1), 'group', ['description' => "bad\xff"], ['description' => "bad\xff"], $base);
$t->check('a value that is not UTF-8: still a 409 with its error and conflicts', 409 === $sent4->status && isset($sent4->body['error']) && [] !== (array)ecrEntry($sent4, 'description'));

// ---------------------------------------------------------------------------
// 3. The resolution, as the page sends it.
// ---------------------------------------------------------------------------
// Keep mine: the baseline for the field becomes theirsHash.
$mine = $base;
$mine['fields']['description'] = $e['theirsHash'];
$sent = ecrPost(new Group(1), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $mine);
$t->check('Keep mine: the re-post is 202', 202 === $sent->status);
$t->check('and writes the posted value', 'desc-by-me' === ecrGroupRow($pdo, 1)['groupDesc']);
// Another writer again, then Take theirs: the baseline becomes yoursHash.
$pdo->exec("UPDATE `groups` SET `groupDesc` = 'desc-by-other' WHERE `groupID` = 1");
$theirs = $base;
$theirs['fields']['description'] = $e['yoursHash'];
$sent = ecrPost(new Group(1), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $theirs);
$t->check('Take theirs: the re-post is 202', 202 === $sent->status);
$t->check('and writes nothing: the stored value stays theirs', 'desc-by-other' === ecrGroupRow($pdo, 1)['groupDesc']);

// ---------------------------------------------------------------------------
// 4. A secret column returns no value.
// ---------------------------------------------------------------------------
$oldSecret = 'OLD-AD-SECRET-111';
$theirSecret = 'THEIR-AD-SECRET-222';
$mySecret = 'MY-AD-SECRET-333';
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostADPass`) VALUES (1, 'host-one', '$oldSecret')");
$t->check('premise: ADPass is a secret column', \FOG\Auth\Redaction::isSensitive(new Host(1), 'ADPass'));
$hbase = (new Host(1))->editBaselineData();
$t->check('premise: the page baseline has ADPass', isset($hbase['fields']['ADPass']));
$pdo->exec("UPDATE `hosts` SET `hostADPass` = '$theirSecret' WHERE `hostID` = 1");
$h = new Host(1);
$h->setEditBaseline($hbase['fields']);
$h->set('ADPass', $mySecret);
$caught = null;
try {
    $h->save();
} catch (EditConflict $caught) {
}
$t->check('a secret column both changed throws EditConflict', null !== $caught);
$se = null === $caught ? [] : (array)($caught->conflicts()[0] ?? []);
$t->check('the entry is for ADPass and is marked secret', 'ADPass' === ($se['field'] ?? null) && true === ($se['secret'] ?? null));
$t->check('it has no yours, theirs or base', !array_key_exists('yours', $se) && !array_key_exists('theirs', $se) && !array_key_exists('base', $se));
$t->check('it keeps both hashes', ($se['yoursHash'] ?? null) === FOGController::editHash($mySecret) && ($se['theirsHash'] ?? null) === FOGController::editHash($theirSecret));
$t->check(
    'no secret sits in the exception',
    null !== $caught
    && false === strpos(json_encode($caught->conflicts()) . $caught->getMessage(), $mySecret)
    && false === strpos(json_encode($caught->conflicts()) . $caught->getMessage(), $theirSecret)
);
ecrAudit($pdo, 'host', 1, 'ADPass', '', 'writer-user', ecrAfter($hbase, 5), 1);
$sent = ecrPost(new Host(1), 'host', ['ADPass' => $mySecret], ['adpass' => $mySecret], $hbase);
$t->check('the page POST is 409', 409 === $sent->status);
$t->check('the whole json body holds neither the posted nor the stored secret', false === strpos((string)$sent->raw, $mySecret) && false === strpos((string)$sent->raw, $theirSecret) && false === strpos((string)$sent->raw, $oldSecret));
$se = (array)ecrEntry($sent, 'ADPass');
$t->check('the entry has secret and changed', true === ($se['secret'] ?? null) && true === ($se['changed'] ?? null));
$t->check('and no yours, theirs or base', !array_key_exists('yours', $se) && !array_key_exists('theirs', $se) && !array_key_exists('base', $se));
$t->check('and the input is found by hash', ['adpass'] === ($se['inputs'] ?? null));
$t->check('the writer is still named (audit trail visible)', 'Writer Display' === ($se['by'] ?? null));

// ---------------------------------------------------------------------------
// 5. The list conflict: Role task types.
// ---------------------------------------------------------------------------
class ECRRolePage extends RoleManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new ECRSent('sent');
        $sent->status = $code;
        $sent->raw = $body;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
    public function setObj($obj)
    {
        $this->obj = $obj;
    }
}
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (2, 'admin-role', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (2, '*')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (2, 1)");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (3, 'list-role', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'host.view'), (3, 'tasktype.1'), (3, 'tasktype.2')");
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);
$rbase = (new Role(3))->editBaselineData();
// Another admin grants every task type.
$pdo->exec("DELETE FROM `rolePermissions` WHERE `rpRoleID` = 3 AND `rpName` LIKE 'tasktype.%'");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (3, 'tasktype.*')");
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 2 => 'Upload']);
$GLOBALS['node'] = 'role';
$GLOBALS['tab'] = 'role-tasktype';
$GLOBALS['filter_input_fixture'][INPUT_POST] = [];
$GLOBALS['filter_input_array_fixture'] = ['permission' => null, 'tasktype' => ['tasktype.1']];
$_POST = ['fog_base' => json_encode(['node' => 'role', 'id' => 3] + $rbase)];
$page = (new \ReflectionClass(ECRRolePage::class))->newInstanceWithoutConstructor();
$page->setObj(new Role(3));
$sent = null;
try {
    $page->editPost();
} catch (ECRSent $sent) {
}
$t->check('task types: HTTP 409', null !== $sent && 409 === $sent->status);
$le = null === $sent ? [] : (array)ecrEntry($sent, 'permissions');
$t->check('the entry is a list', true === ($le['list'] ?? null));
$t->check('it has no hashes or scalar values', !array_key_exists('yoursHash', $le) && !is_string($le['yours'] ?? ''));
$t->check('yours removed tasktype.2 and added nothing', in_array('tasktype.2', (array)($le['yours']['removed'] ?? []), true) && [] === array_values((array)($le['yours']['added'] ?? ['x'])));
$t->check('theirs added tasktype.*', in_array('tasktype.*', (array)($le['theirs']['added'] ?? []), true));
$t->check('theirs removed the explicit task types', in_array('tasktype.1', (array)($le['theirs']['removed'] ?? []), true) && in_array('tasktype.2', (array)($le['theirs']['removed'] ?? []), true));
$t->check('and nothing is written', ['host.view', 'tasktype.*'] === (static function (\PDO $pdo) {
    $n = $pdo->query('SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = 3')->fetchAll(\PDO::FETCH_COLUMN);
    sort($n);

    return $n;
})($pdo));
// The same shape from a thrown EditConflict, through the real handler.
$_POST = [];
$shape = [
    'field' => 'permissions',
    'list' => true,
    'yours' => ['added' => ['a.view'], 'removed' => []],
    'theirs' => ['added' => [], 'removed' => ['b.view']]
];
// A handler run with a build that throws a list conflict.
$thrower = new class extends ECRPage {
    public $conflict;
    public function runThrow()
    {
        $this->handleEditPost('Group', 'GROUP_EDIT', 'ok', 'Ok', 'Fail', function (&$f) {
            throw new EditConflict('changed', [$this->conflict]);
        });
    }
};
$thrower->conflict = $shape;
$thrower->setObj(new Group(1));
$sent = null;
try {
    $thrower->runThrow();
} catch (ECRSent $sent) {
}
$le = null === $sent ? [] : (array)ecrEntry($sent, 'permissions');
$t->check('a thrown list conflict: 409 with the sets as thrown', null !== $sent && 409 === $sent->status && true === ($le['list'] ?? null) && $shape['yours'] === ($le['yours'] ?? null) && $shape['theirs'] === ($le['theirs'] ?? null));
// A stored value that is not UTF-8 reaches the page altered (U+FFFD). A
// utf8 column refuses such bytes, so it is thrown here as a connection with
// another charset would hand it over. No input is named, so Take theirs
// cannot put the altered text in the form and save it over the real bytes.
$_POST = ['description' => 'desc-by-me'];
$h = FOGController::editHash('desc-by-me');
$thrower->conflict = ['field' => 'description', 'yours' => 'desc-by-me', 'theirs' => "ab\xff", 'yoursHash' => $h, 'theirsHash' => str_repeat('a', 64), 'baseHash' => str_repeat('b', 64)];
$sent = null;
try {
    $thrower->runThrow();
} catch (ECRSent $sent) {
}
$ue = null === $sent ? [] : (array)ecrEntry($sent, 'description');
$t->check('a stored value that is not UTF-8: still a 409 with the conflict', null !== $sent && 409 === $sent->status && [] !== $ue);
$t->check('a stored value that is not UTF-8: no inputs, so Take theirs keeps the safe fallback', !array_key_exists('inputs', $ue));
$_POST = ['description' => 'desc-by-me'];
$thrower->conflict['theirs'] = 'ab';
$sent = null;
try {
    $thrower->runThrow();
} catch (ECRSent $sent) {
}
$pe = null === $sent ? [] : (array)ecrEntry($sent, 'description');
$t->check('premise: the same conflict with a UTF-8 value names its input', ['description'] === ($pe['inputs'] ?? null));
$_POST = [];

// ---------------------------------------------------------------------------
// 6. Who and when: audit visible, or not.
// ---------------------------------------------------------------------------
$when = '';
$base = ecrGroup($pdo, 10);
ecrAudit($pdo, 'group', 10, 'description', 'orig-desc', 'plain-writer', ecrAfter($base, 3));
ecrAudit($pdo, 'group', 10, 'description', 'desc-mid', 'writer-user', ecrAfter($base, 6));
// Before the page loaded: never the answer.
ecrAudit($pdo, 'group', 10, 'description', 'ancient', 'plain-writer', (new \DateTime($base['at']))->modify('-1 hour')->format('Y-m-d H:i:s'));
// Another object and another field: never the answer.
ecrAudit($pdo, 'group', 99, 'description', 'x', 'plain-writer', ecrAfter($base, 9));
ecrAudit($pdo, 'group', 10, 'name', 'x', 'plain-writer', ecrAfter($base, 9));
ecrCaller(['audit.view']);
$sent = ecrPost(new Group(10), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$e = (array)ecrEntry($sent, 'description');
$t->check('audit visible: by is the newest writer\'s display name', 'Writer Display' === ($e['by'] ?? null));
$t->check('audit visible: when is set', isset($e['when']) && '' !== $e['when']);
$t->check('audit visible: when is the row\'s time, as the page shows times', ($e['when'] ?? null) === FOGBase::formatTime(ecrAfter($base, 6), 'Y-m-d H:i:s'));
// With no display name: the username.
ecrAudit($pdo, 'group', 10, 'description', 'desc-mid', 'plain-writer', ecrAfter($base, 8));
$sent = ecrPost(new Group(10), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('audit visible, no display name: by is the username', 'plain-writer' === ((array)ecrEntry($sent, 'description'))['by']);
ecrCaller(['group.view']);
$sent = ecrPost(new Group(10), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$e = (array)ecrEntry($sent, 'description');
$t->check('no audit.view: by is "another user"', 'another user' === ($e['by'] ?? null));
$t->check('no audit.view: no when', !array_key_exists('when', $e));
$t->check('no audit.view: no username anywhere in the body', false === strpos((string)$sent->raw, 'writer-user') && false === strpos((string)$sent->raw, 'plain-writer') && false === strpos((string)$sent->raw, 'Writer Display'));
// No audit row at all since the page loaded: no when, and no name for an audit user.
$base = ecrGroup($pdo, 11);
ecrCaller(['audit.view']);
$sent = ecrPost(new Group(11), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$e = (array)ecrEntry($sent, 'description');
$t->check('no audit row since the page loaded: 409, no by, no when', 409 === $sent->status && !array_key_exists('by', $e) && !array_key_exists('when', $e));

// ---------------------------------------------------------------------------
// 7. base: the value the page loaded, when the audit trail proves it.
// ---------------------------------------------------------------------------
ecrCaller(['audit.view']);
$base = ecrGroup($pdo, 12);
ecrAudit($pdo, 'group', 12, 'description', 'orig-desc', 'writer-user', ecrAfter($base, 4));
$sent = ecrPost(new Group(12), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('an audit row whose old value hashes to the baseline: base is the loaded value', 'orig-desc' === ((array)ecrEntry($sent, 'description'))['base']);
// base is read from the audit trail, and `at` and the baseline hash come
// from the browser: without audit.view it would answer "was this field
// ever X since T". The same matching row gives no base to such a user.
ecrCaller(['group.view']);
$sent = ecrPost(new Group(12), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('no audit.view: no base even when a row matches', !array_key_exists('base', (array)ecrEntry($sent, 'description')));
ecrCaller(['audit.view']);
$base = ecrGroup($pdo, 13);
ecrAudit($pdo, 'group', 13, 'description', 'something-else', 'writer-user', ecrAfter($base, 4));
$sent = ecrPost(new Group(13), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('no audit row matches the baseline: no base', !array_key_exists('base', (array)ecrEntry($sent, 'description')));
$base = ecrGroup($pdo, 14);
$sent = ecrPost(new Group(14), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
$t->check('no audit row: no base', !array_key_exists('base', (array)ecrEntry($sent, 'description')));

// ---------------------------------------------------------------------------
// 8. A failed audit lookup is not a failed 409.
// ---------------------------------------------------------------------------
$base = ecrGroup($pdo, 15);
ecrAudit($pdo, 'group', 15, 'description', 'orig-desc', 'writer-user', ecrAfter($base, 4));
$pdo->exec('RENAME TABLE `auditChange` TO `auditChange_gone`');
$sent = null;
$escaped = null;
try {
    $sent = ecrPost(new Group(15), 'group', ['description' => 'desc-by-me'], ['description' => 'desc-by-me'], $base);
} catch (\Throwable $escaped) {
}
$pdo->exec('RENAME TABLE `auditChange_gone` TO `auditChange`');
$t->check('the lookup fails and nothing escapes', null === $escaped);
$e = null === $sent ? [] : (array)ecrEntry($sent, 'description');
$t->check('the 409 is still built', null !== $sent && 409 === $sent->status && 'desc-by-me' === ($e['yours'] ?? null));
$t->check('and has no when and no base', !array_key_exists('when', $e) && !array_key_exists('base', $e));

// ---------------------------------------------------------------------------
// 9. A conflicting save writes nothing.
// ---------------------------------------------------------------------------
$base = ecrGroup($pdo, 16);
// The user changed the description (the other writer did too) and the name
// (the other writer did not): the description conflicts, the name does not.
$g = new Group(16);
$g->setEditBaseline($base['fields']);
$g->set('description', 'desc-by-me')->set('name', 'name-by-me');
$caught = null;
try {
    $g->save();
} catch (EditConflict $caught) {
}
$row = ecrGroupRow($pdo, 16);
$t->check('one conflicting and one other changed column: EditConflict', null !== $caught && ['description'] === array_column($caught->conflicts(), 'field'));
$t->check('the conflicting column is not written', 'desc-by-other' === $row['groupDesc']);
$t->check('the other changed column is not written either', 'orig-name-16' === $row['groupName']);
$sent = ecrPost(new Group(16), 'group', ['description' => 'desc-by-me', 'name' => 'name-by-me'], ['description' => 'desc-by-me', 'name' => 'name-by-me'], $base);
$row = ecrGroupRow($pdo, 16);
$t->check('through the handler: 409, and neither column is written', 409 === $sent->status && 'desc-by-other' === $row['groupDesc'] && 'orig-name-16' === $row['groupName']);

$t->finish();
