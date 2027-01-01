<?php
/**
 * The storage pool of a new image, on the page and in the API (#4098).
 *
 * The page methods run in this process, and the requests of the API in php-cgi
 * children, both on one scratch database. Checks that:
 *  - the select shows only when there is a choice, in the page, in the modal
 *    and for another storage group;
 *  - an image goes to the pool that was named, before its first capture, and
 *    "Default pool" writes no row;
 *  - each refused pool leaves no image: a pool of another node, one that is
 *    off, one that is gone, one that goes while the request runs, a node or a
 *    group that is hidden, a value that is no ID, and a failed query;
 *  - the folder before the image path is the one of the pool, as text;
 *  - `storagePoolID` is in the answer of one image, and an edit cannot change it;
 *  - v2 takes `storagePoolId` on a create only, and names it in a refusal.
 *
 * tests/image-pool-automatic-db.test.php has the choice "Automatic".
 *
 * Needs FOG_TEST_DSN and php-cgi. The scratch database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-pool-choice-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image pool choice: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Pages\ImageManagement;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;

/**
 * The plugin that hides one record, written as `class:id`, from a user with
 * PERMS. A user with every permission sees all.
 */
class PoolChoiceHide
{
    const PERMS = ['image.*', 'storagegroup.*', 'storagenode.*'];
    /** @var string */
    public static $what = '';

    public static function set(string $what): void
    {
        self::$what = $what;
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => '' === $what ? ['*'] : self::PERMS]);
    }

    public static function register(): void
    {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
            if (self::$what === $arguments['node'] . ':' . $arguments['id']) {
                $arguments['allowed'] = false;
            }
        });
        // POOL_LISTS: the plugin filters lists too. `it` hides the record
        // there, and `all` hides every record of that class.
        $lists = (string)getenv('POOL_LISTS');
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_SCOPE_WHERE', static function ($arguments) use ($lists) {
            list($class, $id) = explode(':', self::$what . ':');
            if ('' !== $lists && $class === $arguments['classname']) {
                $arguments['where'] = 'all' === $lists ? '1=0' : $arguments['idExpr'] . ' <> ' . (int)$id;
            }
        });
    }
}

/** A read of a storage group asks whether its nodes answer: no. */
class PoolChoiceOffline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [false];
    }
}

/** The child of a request calls this before the route runs. */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new PoolChoiceOffline());
    PoolChoiceHide::$what = (string)getenv('POOL_HIDE');
    PoolChoiceHide::register();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

/** A connection that runs a rival statement, or fails, before one statement. */
class PoolChoicePdo extends \PDO
{
    /** @var array{0: string, 1: callable}|null */
    public $before = null;

    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        if (null !== $this->before && false !== strpos($statement, $this->before[0])) {
            $call = $this->before[1];
            $this->before = null;
            $call();
        }
        return parent::prepare($statement, $options);
    }
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the image pool choice requests did not run');
    echo "SKIP image pool choice: no php-cgi binary\n";
    exit(0);
}
FogTestHarness::boot('image-pool-choice-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");

$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$own = new PoolChoicePdo(
    rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $db,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
$own->exec("SET SESSION sql_mode = ''");
efdBind($own, $db);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new PoolChoiceOffline());
PoolChoiceHide::register();

// The pool tables as an update makes them, with their foreign keys.
$pdo->exec('DROP TABLE imageOnNode');
$pdo->exec('DROP TABLE storageNodePaths');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-storage-paths.php';
foreach ($step['run']() as $statement) {
    is_callable($statement) ? $statement() : $pdo->exec($statement);
}
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'Main'), (2, 'One path'), (3, 'No master')");
foreach ([
    [1, 'store1', 1, '1', '/images'], [2, 'store2', 2, '1', '/one'], [3, 'store3', 1, '0', '/images'], [4, 'store4', 3, '0', '/four']
] as [$id, $name, $group, $master, $root]) {
    $pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath,'
        . " ngmFTPPath, ngmUser, ngmPass, ngmMaxClients) VALUES ($id, '$name', $group, '$master', '1', '192.0.2.$id', '$root', '$root', 'fog', 'x', 10)");
}
const POOL_DEFAULT = 11;
const POOL_DATA = 12;
const POOL_OFF = 13;
const POOL_ELSEWHERE = 14;
const POOL_NO_UUID = 15;
/** No image, and the pools of the start: one of store1 is off, one is of store3. */
$reset = static function () use ($pdo, $own): void {
    $own->before = null;
    PoolChoiceHide::set('');
    foreach (['imageOnNode', 'storageNodePaths', 'imageGroupAssoc', 'images', 'history', 'auditChange', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec('INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID) VALUES '
        . '(' . POOL_DEFAULT . ", 1, '/images', '/images', 1, 1, 'aaaa-0001'),"
        . '(' . POOL_DATA . ", 1, '/data/images', '/data/images', NULL, 1, 'aaaa-0002'),"
        . '(' . POOL_OFF . ", 1, '/off/images', '/off/images', NULL, 0, 'aaaa-0003'),"
        . '(' . POOL_ELSEWHERE . ", 3, '/else/images', '/else/images', NULL, 1, 'aaaa-0004'),"
        . '(' . POOL_NO_UUID . ", 1, '/old/images', '/old/images', NULL, 1, NULL)");
};
$images = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT imageID FROM images ORDER BY imageID')->fetchAll(\PDO::FETCH_COLUMN));
};
$pools = static function () use ($pdo): array {
    return $pdo->query('SELECT CONCAT_WS(":", ionNodeID, ionPathID) FROM imageOnNode')->fetchAll(\PDO::FETCH_COLUMN);
};
/** The group links, and the audit rows that name an image that was saved. */
$traces = static function () use ($pdo): array {
    return $pdo->query("SELECT CONCAT('group ', igaStorageGroupID) FROM imageGroupAssoc"
        . " UNION ALL SELECT CONCAT('history ', hText) FROM history WHERE hSubjectType LIKE 'image%' OR hText LIKE 'Image%'"
        . " UNION ALL SELECT CONCAT('change ', acField) FROM auditChange WHERE acSubjectType LIKE 'image%'"
        . " UNION ALL SELECT CONCAT('audit ', alType) FROM auditLog WHERE alSubjectType LIKE 'image%' AND alSubjectID > 0")
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$folder = static function (int $id): string {
    return StoragePaths::resolve(new Image($id), new StorageNode(1))['path'];
};

// ---- The page.
$page = static function () {
    return new class extends ImageManagement {
        use EfdPageStub;
    };
};
/** What a page method prints: with an image, a part of its edit page. */
$print = static function (string $method, int $imageID = 0) use ($page): string {
    efdRequest('image', '', []);
    $GLOBALS['id'] = $imageID;
    if ($imageID < 1) {
        unset($GLOBALS['id']);
        $GLOBALS['sub'] = $method;
    }
    $sent = $page();
    ob_start();
    try {
        $sent->$method();
    } finally {
        $out = (string)ob_get_clean();
    }
    return $out;
};
/** The options of the select, by value, or null when there is none. */
$options = static function (string $html): ?array {
    $select = efdParse($html)->getElementById('storagePoolID');
    if (null === $select) {
        return null;
    }
    $got = [];
    foreach ($select->getElementsByTagName('option') as $option) {
        $got[$option->getAttribute('value')] = $option->textContent;
    }
    return $got;
};
/** The text before the image path, or null. */
$prefix = static function (string $html): ?string {
    $path = efdParse($html)->getElementById('path');
    $before = null === $path ? null : $path->previousSibling;
    return null === $before ? null : $before->textContent;
};
/** The answer to a change of the storage group. */
$choices = static function ($group) use ($page): array {
    efdRequest('image', '', []);
    unset($GLOBALS['id']);
    $GLOBALS['sub'] = 'addPoolChoices';
    $GLOBALS['filter_input_fixture'][INPUT_GET] = ['storagegroup' => (string)$group];
    try {
        $page()->addPoolChoices();
    } catch (EfdSent $e) {
        return [$e->status, $e->body];
    }
    return [0, []];
};
$form = [
    'image' => 'Win11', 'path' => 'Win11', 'os' => '1', 'imagetype' => '1', 'imagepartitiontype' => '1',
    'imagemanage' => '5', 'compression' => '6', 'storagegroup' => '1', 'isEnabled' => 'on'
];
/** Posts the create form. [status, body] */
$add = static function (array $more = []) use ($page, $form): array {
    efdRequest('image', '', $more + $form);
    unset($GLOBALS['id']);
    $GLOBALS['sub'] = 'add';
    try {
        $page()->addPost();
    } catch (EfdSent $e) {
        return [$e->status, $e->body];
    }
    return [0, []];
};
$say = static function ($got): string {
    return ', got ' . substr((string)json_encode($got), 0, 400);
};

$t->check('the choices need image.create', 'image.create' === Authorization::resolvePagePermission('image', 'addPoolChoices'));

$reset();
$want = ['' => 'Default pool (/images)', 'auto' => 'Automatic (most free space)', POOL_DATA => '/data/images'];
foreach (['add', 'addModal'] as $method) {
    $html = $print($method);
    $got = $options($html);
    $t->check("$method: the default first, then Automatic, then the pools that an image can go to" . $say($got), $want === $got);
    preg_match_all('/<option[^>]*>/', (string)strstr($html, 'id="storagePoolID"'), $tags);
    $t->check(
        "$method: the default is selected, and Automatic has no folder" . $say(array_slice($tags[0], 0, 3)),
        '<option value="" data-path="/images">' === $tags[0][0] && '<option value="auto">' === $tags[0][1]
        && false === strpos(implode('', array_slice($tags[0], 0, 3)), 'selected')
    );
    $t->check("$method: the folder of the default pool" . $say($prefix($html)), '/images/' === $prefix($html));
    $t->check(
        "$method: the help text names the node",
        false !== strpos($html, 'This sets the folder on store1. Other storage nodes use their own default pool. '
            . 'Automatic chooses when you save the image. The image then stays in that pool.')
    );
    $t->check(
        "$method: the select is below the storage group",
        1 === preg_match('/id="storagegroup".*id="storagePoolID".*id="os"/s', $html)
    );
}
[$status, $body] = $choices(1);
$t->check('the choices of a group' . $say($body), 200 === $status && '/images' === ($body['path'] ?? '') && $want === $options($body['row'] ?? ''));
$t->check('the choices of no group are of the first one', [$status, $body] === $choices(''));
$t->check('a group with one path has no row' . $say($choices(2)), [200, ['row' => '', 'path' => '/one']] === $choices(2));
$t->check('a group with no master has no row and no folder' . $say($choices(3)), [200, ['row' => '', 'path' => '']] === $choices(3));
foreach (['storagenode:1', 'storagegroup:1'] as $what) {
    PoolChoiceHide::set($what);
    $t->check("hidden $what: no row and no folder" . $say($choices(1)), [200, ['row' => '', 'path' => '']] === $choices(1));
    $t->check("hidden $what: no select in the form", null === $options($print('add')));
}
$reset();
$pdo->exec("UPDATE storageNodePaths SET snpPath = '/data/<b>x</b>' WHERE snpID = " . POOL_DATA);
$pdo->exec("UPDATE storageNodePaths SET snpPath = '/images/<b>y</b>' WHERE snpID = " . POOL_DEFAULT);
$html = $print('add');
$t->check('a <b> in a path is text in the form', false === strpos($html, '<b>') && '/images/<b>y</b>/' === $prefix($html)
    && ['' => 'Default pool (/images/<b>y</b>)', 'auto' => 'Automatic (most free space)', POOL_DATA => '/data/<b>x</b>'] === $options($html));
$t->check('...and in the row of another group', false === strpos($choices(1)[1]['row'], '<b>'));
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID <> ' . POOL_DEFAULT);
$pdo->exec("UPDATE storageNodePaths SET snpPath = '/images' WHERE snpID = " . POOL_DEFAULT);
$one = $print('add');
$pdo->exec('DELETE FROM storageNodePaths');
$t->check('a node with one path has no select, with a record of it or not', null === $options($one) && $one === $print('add') && '/images/' === $prefix($one));

// An image with a pool.
$reset();
$got = $add(['storagePoolID' => (string)POOL_DATA]);
$id = $images()[0] ?? 0;
$t->check('page: an image with a pool is saved' . $say($got), 201 === $got[0] && ['1:' . POOL_DATA] === $pools());
$t->check('page: its files go there, before the first capture', '/data/images' === $folder($id));
$t->check('page: a saved image has its group link and an audit row' . $say($traces()), in_array('group 1', $traces(), true) && count($traces()) > 1);
$html = $print('imageGeneral', $id);
$t->check('General: the folder of the pool' . $say($prefix($html)), '/data/images/' === $prefix($html));
$line = efdParse($html)->getElementById('storage-pool');
$t->check('General: the line "Storage pool"', null !== $line && '/data/images' === $line->textContent);
$pdo->exec("UPDATE storageNodePaths SET snpPath = '/data/<b>x</b>' WHERE snpID = " . POOL_DATA);
$html = $print('imageGeneral', $id);
$t->check('General: a <b> in a path is text', false === strpos($html, '<b>') && '/data/<b>x</b>/' === $prefix($html));
$pdo->exec('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . POOL_DATA);
$html = $print('imageGeneral', $id);
$line = efdParse($html)->getElementById('storage-pool');
$t->check(
    'General: a pool that cannot be used shows the reason as text, and no folder',
    null === $prefix($html) && false === strpos($html, '<b>')
    && null !== $line && 'The storage pool /data/<b>x</b> is turned off.' === $line->textContent
);
$own->before = ['LEFT JOIN imageOnNode', static function (): void {
    throw new \PDOException('SQLSTATE secret statement');
}];
$html = $print('imageGeneral', $id);
$t->check('General: a failed query does not show its statement', false === strpos($html, 'secret') && null === $prefix($html));
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 1");
$html = $print('imageGeneral', $id);
$t->check('General: a group with no master says so', null === $prefix($html) && false !== strpos($html, 'has no enabled master node'));
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 1");

// A plugin hides the master node: the folder of the node, and no other pool.
$reset();
$add(['storagePoolID' => (string)POOL_DATA]);
$id = $images()[0] ?? 0;
foreach ([
    'an image with a pool' => 'SELECT 1',
    'a pool that is off' => 'UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . POOL_DATA,
    'an image in a default that is not the own folder' => 'DELETE FROM imageOnNode; UPDATE storageNodePaths SET snpDefault = NULL; '
        . 'UPDATE storageNodePaths SET snpDefault = 1, snpEnabled = 1 WHERE snpID = ' . POOL_DATA
] as $name => $sql) {
    foreach (explode(';', $sql) as $statement) {
        $pdo->query($statement)->closeCursor();
    }
    PoolChoiceHide::set('storagenode:1');
    $html = $print('imageGeneral', $id);
    $line = efdParse($html)->getElementById('storage-pool');
    $t->check(
        "General: a hidden node, $name: a neutral line, and no folder" . $say([$prefix($html), null === $line ? null : $line->textContent]),
        '' === (string)$prefix($html) && false === strpos($html, '/images/') && false === strpos($html, '/data/images')
        && null !== $line && 'You cannot see the storage node of this image.' === $line->textContent
    );
    PoolChoiceHide::set('storagenode:3');
    $html = $print('imageGeneral', $id);
    $t->check("General: $name, and another node is hidden: no change", false !== strpos($html, '/data/images') && false === strpos($html, 'You cannot see'));
}

// An image in the default pool.
foreach (['an empty value' => ['storagePoolID' => ''], 'no field' => []] as $name => $more) {
    $reset();
    $got = $add($more);
    $id = $images()[0] ?? 0;
    $t->check("page: $name writes no row" . $say($got), 201 === $got[0] && [] === $pools() && '/images' === $folder($id));
    StoragePools::edit(1, POOL_DATA, ['default' => true]);
    $t->check("page: $name: a new default does not move the image", ['1:' . POOL_DEFAULT] === $pools() && '/images' === $folder($id));
}
$reset();
$got = $add(['storagegroup' => '3']);
$t->check('page: a group with no master takes an image with no pool' . $say($got), 201 === $got[0] && 1 === count($images()));

// ---- The API.
$paths = ['unversioned' => 'image', 'v1' => 'api/v1/image'];
$send = static function (string $method, string $path, ?array $body = null, array $more = []) use ($db): array {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : (string)json_encode($body),
        $more + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    $r['json'] = (array)json_decode($r['body'], true);
    return $r;
};
$new = ['name' => 'Win11', 'path' => 'Win11', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'storagegroups' => [1]];
/** Sends a create. */
$create = static function (string $path, array $more = [], array $env = []) use ($send, $new): array {
    return $send('POST', $path, $more + $new, $env);
};
/** The environment that hides one record from the caller. */
$hide = static function (string $what): array {
    return '' === $what ? [] : ['POOL_HIDE' => $what, 'SNAP_PERMS' => implode(',', PoolChoiceHide::PERMS)];
};

foreach ($paths as $version => $path) {
    $reset();
    $r = $create($path, ['storagePoolID' => POOL_DATA]);
    $id = $images()[0] ?? 0;
    $t->check("$version: an image with a pool is saved" . $say($r['body']), $r['status'] < 300 && ['1:' . POOL_DATA] === $pools());
    $t->check("$version: its files go there", '/data/images' === $folder($id));
    $t->check("$version: a saved image has its group link and an audit row" . $say($traces()), in_array('group 1', $traces(), true) && count($traces()) > 1);
    $r = $send('GET', "$path/$id");
    $t->check("$version: GET answers the pool", POOL_DATA === ($r['json']['storagePoolID'] ?? null));
    $image = $r['json'];
    foreach (['PUT' => $image, 'PATCH' => ['storagePoolID' => (string)POOL_DATA, 'description' => 'sent']] as $method => $sent) {
        $r = $send($method, "$path/$id", $sent);
        $t->check("$version: $method with the pool of now is accepted" . $say([$r['status'], substr($r['body'], 0, 200)]), 200 === $r['status']
            && POOL_DATA === ($r['json']['storagePoolID'] ?? null) && ['1:' . POOL_DATA] === $pools());
        foreach ([POOL_DEFAULT, null, 0, '', 'abc', -1, true, [POOL_DATA]] as $other) {
            $r = $send($method, "$path/$id", ['storagePoolID' => $other, 'description' => 'moved'] + $sent);
            $t->check(
                "$version: $method with " . json_encode($other) . ' is refused' . $say([$r['status'], substr($r['body'], 0, 300)]),
                400 === $r['status'] && false !== strpos(
                    (string)($r['json']['detail'] ?? $r['json']['error'] ?? ''),
                    'An edit cannot change the storage pool of an image. Use POST /image/{id}/pools/move to move it.'
                )
                && ['1:' . POOL_DATA] === $pools()
                && 'moved' !== $pdo->query("SELECT imageDesc FROM images WHERE imageID = $id")->fetchColumn()
            );
        }
    }

    foreach (['null' => ['storagePoolID' => null], 'an empty value' => ['storagePoolID' => ''], 'no key' => []] as $name => $more) {
        $reset();
        $r = $create($path, $more);
        $id = $images()[0] ?? 0;
        $t->check("$version: $name writes no row" . $say($r['body']), $r['status'] < 300 && [] === $pools());
        $r = $send('GET', "$path/$id");
        $t->check("$version: ...and GET answers null", array_key_exists('storagePoolID', $r['json']) && null === $r['json']['storagePoolID']);
        $r = $send('PUT', "$path/$id", $r['json']);
        $t->check("$version: ...and PUT takes it back" . $say($r['status']), 200 === $r['status'] && [] === $pools());
    }
    $r = $send('PUT', "$path/$id", ['storagePoolID' => POOL_DATA]);
    $t->check("$version: an image in the default pool is not moved", 400 === $r['status'] && [] === $pools());
    $t->check("$version: a list has no key", false === strpos($send('GET', $path)['body'], 'storagePoolID'));
}
$r = $send('GET', "api/v2/images/$id");
$t->check('v2: no key', 200 === $r['status'] && false === stripos($r['body'], 'storagePool'));

// ---- The refusals, on the page and in the API.
// name => [statuses of the API, part of the text, pool, group, hidden]
$cases = [
    // These two have one answer, so nobody can find the ID of a pool.
    'a pool of another node' => [[404], 'This storage pool was not found on the storage node.', POOL_ELSEWHERE],
    'a pool that is gone' => [[404], 'This storage pool was not found on the storage node.', 9999],
    'a pool that is off' => [[409], 'turned off', POOL_OFF],
    '0' => [[400], '', 0],
    'abc' => [[400], '', 'abc'],
    '-1' => [[400], '', -1],
    'a list' => [[400], '', [POOL_DATA]],
    'a pool of a hidden node' => [[404], '', POOL_DATA, 1, 'storagenode:1'],
    'no pool, and a hidden node' => [[404], '', null, 1, 'storagenode:1'],
    // The answer of a group that does not exist (#4165).
    'a pool of a hidden group' => [[400, 422], '', POOL_DATA, 1, 'storagegroup:1'],
    'no pool, and a hidden group' => [[400, 422], '', null, 1, 'storagegroup:1'],
    'a pool, and a group with no master' => [[409], 'has no master node', POOL_DATA, 3],
];
/** Is the text in there? PHP before 8 does not find an empty text. */
$has = static function (string $text, string $part): bool {
    return '' === $part || false !== strpos($text, $part);
};
foreach ($cases as $name => $case) {
    [$codes, $part, $poolID] = $case;
    $group = $case[3] ?? 1;
    $reset();
    $what = $case[4] ?? '';
    PoolChoiceHide::set($what);
    // A form sends text.
    $sent = is_int($poolID) ? (string)$poolID : $poolID;
    $got = $add(['storagegroup' => (string)$group] + (null === $poolID ? [] : ['storagePoolID' => $sent]));
    $t->check("page: $name is refused, and no image is left" . $say($got), 400 === $got[0] && $has($got[1]['error'] ?? '', $part)
        && [] === $images() && [] === $pools());
    $t->check("page: $name leaves no group link and no audit row of the image" . $say($traces()), [] === $traces());
    foreach ($paths as $version => $path) {
        $r = $create($path, ['storagegroups' => [$group]] + (null === $poolID ? [] : ['storagePoolID' => $poolID]), $hide($what));
        $t->check(
            "$version: $name is refused, and no image is left" . $say([$r['status'], $r['body']]),
            in_array($r['status'], $codes, true) && $has($r['body'], $part) && [] === $images() && [] === $pools()
            && ((in_array(422, $codes, true) && 'validation.invalid' === ($r['json']['code'] ?? ''))
                || [400 => 'storage_pool.invalid', 404 => 'storage_pool.not_found', 409 => 'storage_pool.conflict'][$r['status']]
                === ($r['json']['code'] ?? ''))
        );
        $t->check("$version: $name leaves no group link and no audit row of the image" . $say($traces()), [] === $traces());
    }
}
// v2 takes a pool on a create, and no answer has it. It refuses a hidden node
// too, also when the body names no pool (#4164).
$v2 = ['name' => 'Win11', 'path' => 'Win11', 'osId' => 1, 'imageTypeId' => 1, 'imagePartitionTypeId' => 1];
/** The number of rows of each table. */
$counts = static function () use ($pdo): array {
    $got = [];
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        $got[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    }
    return $got;
};
// A create that names no group goes to the lowest one, which is group 1.
$named = ['storageGroupIds' => [1]];
foreach ([
    'a named group with a hidden node' => [$named, 'storagenode:1', 'This storage node was not found.'],
    'the default group with a hidden node' => [[], 'storagenode:1', 'This storage node was not found.'],
    'a hidden default group' => [[], 'storagegroup:1', 'This storage group was not found.'],
    'a named group that is hidden' => [$named, 'storagegroup:1', null]
] as $name => [$more, $what, $text]) {
    $reset();
    $before = $counts();
    $r = $send('POST', 'api/v2/images', $more + $v2, $hide($what));
    $errors = $r['json']['errors'] ?? [];
    $t->check("v2: $name is refused on its field" . $say([$r['status'], $r['body']]), 422 === $r['status']
        && 1 === count($errors) && 'storageGroupIds' === $errors[0]['field'] && 'validation.invalid' === $errors[0]['code']
        && 'validation.invalid' === ($r['json']['code'] ?? ''));
    // The audit row of the refused request stays, as on v1. It names no image.
    $left = array_keys(array_diff_assoc($counts(), $before));
    $t->check("v2: $name leaves no row of the image in any table" . $say([$left, $traces()]), ['auditLog'] === $left && [] === $traces());
    if (null !== $text) {
        $told = json_encode([$r['json']['title'] ?? '', $r['json']['detail'] ?? '', $errors]);
        $t->check("v2: $name: the answer has no name and no ID" . $say($told), $text === ($errors[0]['message'] ?? '')
            && false === strpos($r['body'], 'store1') && 0 === preg_match('/\d/', $told));
    }
}
foreach (['no plugin' => '', 'another node is hidden' => 'storagenode:3'] as $name => $what) {
    foreach (['a named group' => $named, 'the default group' => []] as $which => $more) {
        $reset();
        $r = $send('POST', 'api/v2/images', $more + $v2, $hide($what));
        $t->check("v2: $name, $which: the image is saved" . $say([$r['status'], $r['body']]), 201 === $r['status']
            && 1 === count($images()) && [] === $pools());
    }
}
// A plugin that also filters lists must not turn the default group into the
// next one that the user can see, or into none.
foreach (['image' => [], 'api/v1/image' => [], 'api/v2/images' => $v2] as $path => $body) {
    foreach (['it' => 'hidden in lists', 'all' => 'every group is hidden in lists'] as $lists => $name) {
        $reset();
        $env = ['POOL_LISTS' => $lists] + $hide('storagegroup:1');
        $r = [] === $body ? $create($path, ['storagegroups' => []], $env) : $send('POST', $path, $body, $env);
        $t->check("$path: the default group, $name, is refused" . $say([$r['status'], $r['body']]),
            ('api/v2/images' === $path ? 422 : 404) === $r['status'] && [] === $images() && [] === $traces());
    }
}
$reset();
$r = $send('POST', 'api/v2/images', ['storagePoolId' => POOL_DATA] + $v2);
$t->check('v2: an image with a pool is saved, and the answer has no pool' . $say($r['body']), 201 === $r['status']
    && ['1:' . POOL_DATA] === $pools() && false === stripos($r['body'], 'storagePool'));
$id = $images()[0] ?? 0;
foreach (['PUT' => ['etag' => null] + $r['json'], 'PATCH' => []] as $method => $sent) {
    $r = $send($method, "api/v2/images/$id", ['storagePoolId' => POOL_DATA] + array_filter($sent, static function ($value): bool {
        return null !== $value;
    }));
    $names = array_column($r['json']['errors'] ?? [], 'code', 'field');
    $t->check("v2: $method does not know the field" . $say([$r['status'], $r['body']]), 422 === $r['status']
        && 'validation.unknown_field' === ($names['storagePoolId'] ?? '') && ['1:' . POOL_DATA] === $pools());
}
$reset();
$r = $send('POST', 'api/v2/images', ['storagePoolId' => null] + $v2);
$t->check('v2: null is the default pool' . $say($r['body']), 201 === $r['status'] && 1 === count($images()) && [] === $pools());
// The field, the group of the image and the field that the refusal names.
foreach ([
    'a pool of another node' => [POOL_ELSEWHERE, 1, 'storagePoolId'],
    'a pool that is gone' => [9999, 1, 'storagePoolId'],
    'a pool that is off' => [POOL_OFF, 1, 'storagePoolId'],
    'a text' => [(string)POOL_DATA, 1, 'storagePoolId'],
    'zero' => [0, 1, 'storagePoolId'],
    'true' => [true, 1, 'storagePoolId'],
    'a pool, and a group with no master' => [POOL_DATA, 3, 'storageGroupIds']
] as $name => [$poolID, $group, $field]) {
    $reset();
    $r = $send('POST', 'api/v2/images', ['storagePoolId' => $poolID, 'storageGroupIds' => [$group]] + $v2);
    $errors = $r['json']['errors'] ?? [];
    $t->check("v2: $name is refused on $field" . $say([$r['status'], $r['body']]), 422 === $r['status'] && 1 === count($errors)
        && [$field, 'validation.invalid'] === [$errors[0]['field'], $errors[0]['code']] && [] === $images() && [] === $traces());
}
// Every group is checked, not only the primary one.
$reset();
$r = $create('image', ['storagegroups' => [1, 2]], $hide('storagegroup:2'));
$t->check('a hidden second group is refused' . $say($r['body']), 400 === $r['status'] && [] === $images());

// The pool goes after the form was sent and before the lock.
$race = 'SELECT snpNodeID, snpEnabled FROM storageNodePaths WHERE snpID = ? FOR UPDATE';
foreach ([
    'turned off' => ['UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . POOL_DATA, 409],
    'removed' => ['DELETE FROM storageNodePaths WHERE snpID = ' . POOL_DATA, 404]
] as $name => [$sql, $code]) {
    $reset();
    $own->before = [$race, static function () use ($pdo, $sql): void {
        $pdo->exec($sql);
    }];
    $got = $add(['storagePoolID' => (string)POOL_DATA]);
    $t->check("page: a pool that is $name in the meantime is refused" . $say($got), 400 === $got[0] && null === $own->before && [] === $images());
    $reset();
    $r = $create('image', ['storagePoolID' => POOL_DATA], [
        'SNAP_RACE_MATCH' => '/' . preg_quote($race, '/') . '/', 'SNAP_RACE_SQL' => $sql, 'SNAP_RACE_OWN_CONN' => '1'
    ]);
    $t->check("API: a pool that is $name in the meantime is refused" . $say($r['body']), $code === $r['status'] && [] === $images());
}

// A row that cannot be written.
$reset();
$own->before = ['INSERT INTO imageOnNode', static function (): void {
    throw new \PDOException('SQLSTATE secret statement');
}];
$got = $add(['storagePoolID' => (string)POOL_DATA]);
$t->check('page: a row that cannot be written leaves no image, and shows no statement' . $say($got), 500 === $got[0]
    && 'Add image failed!' === ($got[1]['error'] ?? '') && [] === $images());
$r = $create('image', ['storagePoolID' => POOL_DATA], ['SNAP_RACE_MATCH' => '/INSERT INTO imageOnNode/', 'SNAP_RACE_SQL' => 'SELECT * FROM not_there']);
$t->check('API: a row that cannot be written leaves no image' . $say($r['body']), 500 === $r['status']
    && false === strpos($r['body'], 'not_there') && [] === $images() && [] === $pools());
// A deadlock runs the create again, from its start.
$reset();
$own->before = ['INSERT INTO imageOnNode', static function (): void {
    $e = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
    $e->errorInfo = ['40001', 1213, 'Deadlock found'];
    throw $e;
}];
$got = $add(['storagePoolID' => (string)POOL_DATA]);
$t->check('page: a deadlock saves one image on the second try' . $say($got), 201 === $got[0] && 1 === count($images()) && ['1:' . POOL_DATA] === $pools());

// ---- The OS selection shares the native image form and create routes.
$readOS = static function () use ($pdo): array {
    $row = $pdo->query('SELECT imageOSID, imageDetectOS, imageDataState FROM images')->fetch(\PDO::FETCH_ASSOC);
    return false === $row ? [] : array_map(static function ($value): ?int {
        return null === $value ? null : (int)$value;
    }, $row);
};
$automaticOS = ['imageOSID' => null, 'imageDetectOS' => 1, 'imageDataState' => 1];
$reset();
$formOptions = new \DOMXPath(efdParse($print('add')));
$t->check('image form defaults to detection and offers an explicit OS',
    1.0 === $formOptions->evaluate('count(//select[@id="os"]/option[1][@value="detect" and @selected])')
    && 1.0 === $formOptions->evaluate('count(//select[@id="os"]/option[@value="1"])'));
$got = $add(['os' => 'detect']);
$t->check('image form saves an automatic image awaiting capture' . $say($got), 201 === $got[0] && $automaticOS === $readOS());
$reset();
$r = $send('POST', 'api/v2/images', array_diff_key($v2, ['osId' => true]));
$t->check('v2 create omits osId for an automatic image' . $say([$r['status'], $r['body']]),
    201 === $r['status'] && $automaticOS === $readOS() && true === ($r['json']['detectOs'] ?? null));
$id = $images()[0] ?? 0;
$r = $send('PATCH', "api/v2/images/$id", ['description' => 'Edited without changing OS']);
$t->check('v2 unrelated edits preserve automatic detection' . $say([$r['status'], $r['body']]),
    200 === $r['status'] && $automaticOS === $readOS());
$r = $send('PATCH', "api/v2/images/$id", ['osId' => 1]);
$t->check('v2 explicit OS edit disables automatic detection' . $say([$r['status'], $r['body']]),
    200 === $r['status'] && 1 === ($readOS()['imageOSID'] ?? null) && 0 === ($readOS()['imageDetectOS'] ?? null));
foreach ($paths as $version => $path) {
    $reset();
    $r = $send('POST', $path, array_diff_key($new, ['osID' => true]));
    $t->check("$version still requires an OS on create" . $say([$r['status'], $r['body']]),
        ('v1' === $version ? 422 : 400) === $r['status'] && [] === $readOS());
    $r = $create($path);
    $id = $images()[0] ?? 0;
    foreach ([$path, "$path/$id"] as $read) {
        $r = $send('GET', $read);
        $t->check("$version $read keeps the legacy image representation" . $say([$r['status'], $r['body']]),
            200 === $r['status'] && false === stripos($r['body'], '"detectOS"') && false === stripos($r['body'], '"detectedOS"'));
    }
}

// ---- A server with no storage group. This is last: it removes the groups.
$reset();
$pdo->exec('DELETE FROM storageNodePaths');
$pdo->exec('DELETE FROM nfsGroupMembers');
$pdo->exec('DELETE FROM nfsGroups');
$noGroup = array_diff_key($new, ['storagegroups' => 0]);
$got = $add(['storagegroup' => '']);
$t->check('page: no storage group: an image with no pool is saved' . $say($got), 201 === $got[0] && 1 === count($images()));
$pdo->exec('DELETE FROM images');
$got = $add(['storagegroup' => '', 'storagePoolID' => (string)POOL_DATA]);
$t->check('page: no storage group: a pool is refused' . $say($got), 400 === $got[0]
    && 'This storage group was not found.' === ($got[1]['error'] ?? '') && [] === $images());
foreach ($paths as $version => $path) {
    $r = $send('POST', $path, $noGroup);
    $t->check("$version: no storage group: an image with no pool is saved" . $say([$r['status'], $r['body']]), $r['status'] < 300 && 1 === count($images()));
    $pdo->exec('DELETE FROM images');
    $r = $send('POST', $path, ['storagePoolID' => POOL_DATA] + $noGroup);
    $t->check("$version: no storage group: a pool is refused" . $say([$r['status'], $r['body']]), 404 === $r['status']
        && 'storage_pool.not_found' === ($r['json']['code'] ?? '') && [] === $images());
}

$t->finish();
