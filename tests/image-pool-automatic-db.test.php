<?php
/**
 * Automatic: FOG chooses the storage pool of a new image by free space (#3128).
 *
 * THE RISK. A wrong choice puts an image on a disk that cannot hold it, and an
 * image with no files cannot be moved away. A choice that asks the storage node
 * too often, in a transaction, or for a user who may not see that node, stops
 * other work or tells that user something.
 *
 * The page runs in this process, and each request of the API in a php-cgi child,
 * on one scratch database. A stub stands in place of ssh and counts its starts.
 *
 *  1. The pool that wins, and each reason that a pool cannot win.
 *  2. No pool can win, and a node that does not answer.
 *  3. The checks of the body come first, and a hidden node is not asked.
 *  4. One read a minute, with no transaction and no open session.
 *  5. One choice, and an external store.
 *  6. A change between the read and the save.
 *  7. The message of the page.
 *  8. The fields of each version of the API.
 *
 * tests/image-pool-choice-db.test.php has the form and the other choices.
 *
 * Needs FOG_TEST_DSN and php-cgi. The scratch database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-pool-automatic-db.test.php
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
    echo "SKIP image pool automatic: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pool-ssh-stub.php';

use FOG\Pages\ImageManagement;
use FOG\Util\StoragePools;

/** What the user holds when a plugin hides a record. It hides none from `*`. */
const AUTO_PERMS = ['image.*'];

/** A read of a storage group asks whether its nodes answer: no. */
class PoolAutoOffline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [false];
    }
}

/** Hides the records of AUTO_HIDE, each as class:id. */
function autoHide(): void
{
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
        if ((string)getenv('AUTO_HIDE') === $arguments['node'] . ':' . $arguments['id']) {
            $arguments['allowed'] = false;
        }
    });
}

/** Opens a PHP session with its file in the folder of the stub. */
function autoSession(string $dir): void
{
    session_save_path($dir . '/sessions');
    @session_start(['use_cookies' => 0, 'cache_limiter' => '']);
}

/** The child of a request calls this before the route runs. */
function apiRouteRigHook($db)
{
    $dir = (string)getenv('AUTO_DIR');
    PoolSshStub::useWorld($dir);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new PoolAutoOffline());
    autoHide();
    if ('1' === (string)getenv('AUTO_SESSION')) {
        autoSession($dir);
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The answer of a node is kept between two requests.
    define('FOG_CACHE_DIR', getenv('AUTO_DIR') . '/cache');
    apiRouteChild();
    exit(0);
}

/** A connection that does something before one statement. */
class PoolAutoPdo extends \PDO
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
    FogTestHarness::failIfCiLacksCgi('the requests for an automatic pool did not run');
    echo "SKIP image pool automatic: no php-cgi binary\n";
    exit(0);
}
FogTestHarness::boot('image-pool-automatic-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$own = new PoolAutoPdo(
    rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $db,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
$own->exec("SET SESSION sql_mode = ''");
efdBind($own, $db);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new PoolAutoOffline());
autoHide();

// ---- The stub of ssh. It also writes whether the session is locked.
$dir = PoolSshStub::installWorld();
mkdir($dir . '/cache', 0700);
mkdir($dir . '/sessions', 0700);
rename($dir . '/bin/ssh', $dir . '/ssh.sh');
file_put_contents($dir . '/bin/ssh', <<<SH
#!/bin/sh
for file in '$dir'/sessions/sess_*; do
    [ -e "\$file" ] || continue
    flock -n "\$file" true && echo free >'$dir/session' || echo held >'$dir/session'
done
exec '$dir/ssh.sh'
SH
);
chmod($dir . '/bin/ssh', 0755);
PoolSshStub::useWorld($dir);

// ---- The database. The pool tables as an update makes them.
$pdo->exec('DROP TABLE imageOnNode');
$pdo->exec('DROP TABLE storageNodePaths');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-storage-paths.php';
foreach ($step['run']() as $statement) {
    is_callable($statement) ? $statement() : $pdo->exec($statement);
}
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'Everything', 'all')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'Main'), (2, 'Second'), (3, 'No master')");
$pdo->exec('CREATE TABLE probe (n INT) ENGINE=InnoDB');
const AUTO_DEFAULT = 11;
const AUTO_DATA = 12;
const AUTO_MORE = 13;
const GB = 1000000000;
/** Sets the free space of each folder, with more changes of the stub. */
$world = static function (array $free, array $change = []) use ($dir): void {
    $folders = [];
    foreach ($free as $path => $gigabytes) {
        $folders[$path] = ($change[$path] ?? []) + ['size' => 900 * GB . ' 1 ' . $gigabytes * GB];
    }
    PoolSshStub::world($dir, $folders);
    array_map('unlink', array_merge((array)glob("$dir/cache/*pool-facts-*"), (array)glob(FOG_CACHE_DIR . '/*pool-facts-*')));
    file_put_contents("$dir/starts", '');
};
/**
 * No image, and the nodes and pools of the start. The example of the brief:
 * /images has 50 GB above its minimum, and /data/images has 180 GB.
 */
$reset = static function () use ($pdo, $own, $world): void {
    $own->before = null;
    putenv('AUTO_HIDE');
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    foreach (['imageOnNode', 'storageNodePaths', 'imageGroupAssoc', 'images', 'history', 'auditChange', 'auditLog', 'nodeIdentities', 'nfsGroupMembers', 'probe'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    foreach ([[1, 'store1', 1, '1', '/images'], [2, 'store2', 2, '1', '/images'], [3, 'store3', 1, '0', '/images'], [4, 'store4', 3, '0', '/images']] as [$id, $name, $group, $master, $root]) {
        $pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath,'
            . " ngmFTPPath, ngmUser, ngmPass, ngmMaxClients, ngmIsExternal) VALUES ($id, '$name', $group, '$master', '1', '192.0.2.$id', '$root', '$root', 'fog', 'x', 10, 0)");
        $pdo->prepare('INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint, niSshHostKeys) VALUES (?, ?, ?, ?)')
            ->execute([$id, 'key', hash('sha256', (string)$id), 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat(chr(64 + $id), 32))]);
    }
    $pdo->exec('INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID, snpMinFree) VALUES '
        . '(' . AUTO_DEFAULT . ", 1, '/images', '/images', 1, 1, '1111-2222', " . 250 * GB . '),'
        . '(' . AUTO_DATA . ", 1, '/data/images', '/data/images', NULL, 1, 'abcd-1234', " . 20 * GB . '),'
        . '(' . AUTO_MORE . ", 1, '/more/images', '/more/images', NULL, 1, 'abcd-5678', 0)");
    $world(['/images' => 300, '/data/images' => 200, '/more/images' => 10]);
};
/** @phpstan-impure */
$starts = static function () use ($dir): int {
    clearstatcache();
    return count((array)file("$dir/starts"));
};
/** @phpstan-impure */
$images = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT imageID FROM images ORDER BY imageID')->fetchAll(\PDO::FETCH_COLUMN));
};
/** @phpstan-impure */
$pools = static function () use ($pdo): array {
    return $pdo->query('SELECT CONCAT_WS(":", ionNodeID, ionPathID) FROM imageOnNode ORDER BY ionImageID')->fetchAll(\PDO::FETCH_COLUMN);
};
/** Is there no trace of an image?
 *
 * @phpstan-impure
 */
$isEmpty = static function () use ($pdo, $images, $pools): bool {
    return [] === $images() && [] === $pools() && 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageGroupAssoc')->fetchColumn();
};
/** The lines of this process that name a refused choice, or a lost message.
 *
 * @phpstan-impure
 */
$log = static function (string $part): int {
    clearstatcache();
    return substr_count((string)@file_get_contents(FOG_LOG_DIR . '/faults/faults-service.log'), $part);
};
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$say = static function ($got): string {
    return ', got ' . substr((string)json_encode($got), 0, 500);
};
/** Has an answer a fact of a pool? Also none of its numbers. */
$leaks = static function (string $raw): array {
    return array_values(array_filter(
        ['1111-2222', 'abcd-1234', 'abcd-5678', 'UUID', 'uuid', 'minFree', 'notready', 'belowminimum', 'unreachable', '000000000'],
        static function (string $fact) use ($raw): bool {
            return false !== strpos($raw, $fact);
        }
    ));
};

// ---- The page.
$page = static function () {
    return new class extends ImageManagement {
        use EfdPageStub;
    };
};
$form = [
    'image' => 'Win11', 'path' => 'Win11', 'os' => '1', 'imagetype' => '1', 'imagepartitiontype' => '1',
    'imagemanage' => '5', 'compression' => '6', 'storagegroup' => '1', 'isEnabled' => 'on', 'storagePoolID' => 'auto'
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

// ---- The API.
$paths = ['unversioned' => 'image', 'v1' => 'api/v1/image', 'v2' => 'api/v2/images'];
$new = ['name' => 'Win11', 'path' => 'Win11', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'storagegroups' => [1]];
$new2 = ['name' => 'Win11', 'path' => 'Win11', 'osId' => 1, 'imageTypeId' => 1, 'imagePartitionTypeId' => 1, 'storageGroupIds' => [1]];
$send = static function (string $method, string $path, ?array $body = null, array $more = []) use ($db, $dir): array {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : (string)json_encode($body),
        $more + ['HTTPS' => 'on', 'AUTO_DIR' => $dir, 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    $r['json'] = (array)json_decode($r['body'], true);
    return $r;
};
/** Sends a create with Automatic. */
$create = static function (string $version, array $more = [], array $env = []) use ($send, $paths, $new, $new2): array {
    return $send('POST', $paths[$version], $more + ['automaticStoragePool' => true] + ('v2' === $version ? $new2 : $new), $env);
};
/** Is this the 409 of a refused choice in this version? */
$isConflict = static function (string $version, array $r): bool {
    return 409 === $r['status'] && 'storage_pool.conflict' === ($r['json']['code'] ?? '')
        && ('v2' === $version ? ['automaticStoragePool' => 'storage_pool.conflict'] : []) === array_column($r['json']['errors'] ?? [], 'code', 'field');
};

// ------------------------------------------------------- 1. the pool that wins
$reset();
$got = $add();
$t->check('page: the pool with the most room above its minimum wins, not the one with the most free space' . $say($got), 201 === $got[0]
    && ['1:' . AUTO_DATA] === $pools());
$t->check('page: the message names that pool and the node', 'Image added! FOG chose the storage pool /data/images on store1, '
    . 'because it has the most free space above its minimum.' === ($got[1]['msg'] ?? ''));
$t->check('page: no fact of a pool is in the answer' . $say($leaks((string)json_encode($got))), [] === $leaks((string)json_encode($got)));
foreach (array_keys($paths) as $version) {
    $reset();
    $r = $create($version);
    $t->check("$version: that pool wins" . $say([$r['status'], $r['body']]), $r['status'] < 300 && ['1:' . AUTO_DATA] === $pools() && 1 === $starts());
    $t->check("$version: no fact of a pool is in the answer" . $say($leaks($r['body'])), [] === $leaks($r['body']));
    $r = $send('GET', $paths[$version] . '/' . ($images()[0] ?? 0));
    $t->check("$version: the read" . $say($r['body']), 200 === $r['status'] && false === strpos($r['body'], 'automaticStoragePool')
        && ('v2' === $version ? false === stripos($r['body'], 'storagePool') : AUTO_DATA === ($r['json']['storagePoolID'] ?? null)));
}

// Free space of the three folders, minimum 0 => the row that is made, '' for none.
foreach ([
    'the default pool has the most' => [[30, 20, 10], []],
    'all are equal' => [[20, 20, 20], []],
    'the default and another are equal' => [[20, 10, 20], []],
    'two others are equal' => [[10, 20, 20], ['1:' . AUTO_DATA]],
    'the last one has the most' => [[10, 20, 30], ['1:' . AUTO_MORE]],
    'all are full, and the minimum is 0' => [[0, 0, 0], []]
] as $name => [$free, $want]) {
    $reset();
    $pdo->exec('UPDATE storageNodePaths SET snpMinFree = 0');
    $world(array_combine(['/images', '/data/images', '/more/images'], $free));
    $got = $add();
    $t->check("$name: the row" . $say([$got, $pools()]), 201 === $got[0] && $want === $pools());
}
$reset();
$pdo->exec('UPDATE storageNodePaths SET snpMinFree = 0');
$pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = " . AUTO_DEFAULT);
$got = $add();
$t->check('the own folder with no UUID can win' . $say($got), 201 === $got[0] && [] === $pools() && false !== strpos($got[1]['msg'] ?? '', 'pool /images on store1'));
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = ' . AUTO_DEFAULT);
$got = $add(['image' => 'Win12', 'path' => 'Win12']);
$t->check('...and with no record' . $say($got), 201 === $got[0] && [] === $pools() && false !== strpos($got[1]['msg'] ?? '', 'pool /images on store1'));

// Pool 12 has the most room each time, and one thing is wrong with it. Pool 13
// wins then. name => [SQL, changes of the folder]
$faults = [
    'off' => ['UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 12', []],
    'with no recorded UUID' => ['UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = 12', []],
    'not mounted' => ['', ['realpath' => '']],
    'on the wrong disk' => ['', ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"']],
    'on a disk with no UUID' => ['', ['mount' => 'TARGET="/data" FSTYPE="ext4"']],
    'of another owner' => ['', ['owned' => 'no']],
    'not writable' => ['', ['writable' => 'no']],
    'with no dev folder' => ['', ['dev' => 'no']],
    'a link' => ['', ['realpath' => '/else']],
    'not exported' => ['', ['etab' => null]],
    'with no marks' => ['', ['marks' => 'no']],
    'below its minimum' => ['UPDATE storageNodePaths SET snpMinFree = ' . 201 * GB . ' WHERE snpID = 12', []],
    'with free space that is not known' => ['', ['size' => null]],
    'with no answer' => ['', ['hung' => true]],
    // Node 3 is on the same machine, and its folder is in the pool.
    'that overlaps another folder' => ["UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.1', ngmRootPath = '/data/images/x', ngmFTPPath = '/data/images/x' WHERE ngmID = 3", []]
];
foreach ($faults as $name => [$sql, $change]) {
    $reset();
    '' === $sql ?: $pdo->exec($sql);
    // The default pool is below its minimum.
    $world(['/images' => 200, '/data/images' => 200, '/more/images' => 10], ['/data/images' => $change]);
    $got = $add();
    $t->check("a pool $name does not win" . $say([$got, $pools()]), 201 === $got[0] && ['1:' . AUTO_MORE] === $pools());
}
$reset();
$pdo->exec('UPDATE storageNodePaths SET snpMinFree = 0');
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.1', ngmRootPath = '/else', ngmFTPPath = '/else' WHERE ngmID = 3");
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES (14, 3, '/images/x', '/images/x', 1)");
foreach (['with a record' => 'SELECT 1', 'with no record' => 'DELETE FROM storageNodePaths WHERE snpID = ' . AUTO_DEFAULT] as $name => $sql) {
    $pdo->query($sql)->closeCursor();
    $got = $add(['image' => $name, 'path' => md5($name)]);
    $t->check("the own folder $name that overlaps does not win" . $say($got), 201 === $got[0] && '1:' . AUTO_DATA === (string)array_slice($pools(), -1)[0]);
}

// ---------------------------------------------------------- 2. no pool can win
$refusal = 'FOG found no storage pool on store1 that can take a new image now. Choose a storage pool yourself, or ask an administrator '
    . 'to look at the Storage Pools tab of the storage node.';
$allLow = 'UPDATE storageNodePaths SET snpMinFree = ' . 800 * GB;
foreach (['all pools are low' => $allLow, 'the node does not answer' => ''] as $name => $sql) {
    $low = static function () use ($reset, $pdo, $dir, $sql): void {
        $reset();
        '' === $sql ? PoolSshStub::world($dir, null) : $pdo->exec($sql);
    };
    $low();
    $lines = $log('No storage pool of storage node 1 can take a new image');
    $got = $add();
    $t->check("page: $name: refused, and nothing is saved" . $say($got), 400 === $got[0] && $refusal === ($got[1]['error'] ?? '') && $isEmpty());
    $t->check("page: $name: the reason is in the log", $lines + 1 === $log('No storage pool of storage node 1 can take a new image'));
    foreach (array_keys($paths) as $version) {
        $low();
        $r = $create($version);
        $t->check("$version: $name: a 409, and nothing is saved" . $say([$r['status'], $r['body']]), $isConflict($version, $r)
            && false !== strpos((string)json_encode($r['json']), 'FOG found no storage pool on store1') && $isEmpty() && [] === $leaks($r['body']));
    }
    $got = $add(['storagePoolID' => (string)AUTO_DATA]);
    $t->check("page: $name: a named pool still works" . $say($got), 201 === $got[0] && ['1:' . AUTO_DATA] === $pools());
}
$t->check('the log has the reason of each pool', $log('/images: belowminimum; /data/images: belowminimum; /more/images: belowminimum') > 0
    && $log('/images: unknown (unreachable)') > 0);
// A refusal is stored for its key, also when there is room now.
$reset();
$pdo->exec($allLow);
$key = ['HTTP_IDEMPOTENCY_KEY' => 'auto-1'];
$first = $create('v2', [], $key);
$pdo->exec('UPDATE storageNodePaths SET snpMinFree = 0');
$again = $create('v2', [], $key);
$t->check('v2: the same key gets the same refusal' . $say([$first['status'], $again['status']]), [409, 409] === [$first['status'], $again['status']]
    && $first['json'] === $again['json'] && [] === $images());
$r = $create('v2', [], ['HTTP_IDEMPOTENCY_KEY' => 'auto-2']);
$t->check('v2: a new key can work' . $say($r['body']), 201 === $r['status']);

// ------------------------------------- 3. the checks before the read of a node
$reset();
$add(['storagePoolID' => '']);
$world(['/images' => 300, '/data/images' => 200, '/more/images' => 10]);
$pdo->exec($allLow);
$got = $add();
$t->check('page: a name that is taken wins, and starts no read' . $say($got), 400 === $got[0] && 'An image already exists with this name!' === ($got[1]['error'] ?? '')
    && 0 === $starts());
foreach (array_keys($paths) as $version) {
    $r = $create($version);
    $t->check("$version: a name that is taken wins, and starts no read" . $say([$r['status'], $r['body']]), 409 === $r['status']
        && 'storage_pool.conflict' !== ($r['json']['code'] ?? '') && 0 === $starts() && 1 === count($images()));
}
$reset();
$got = $add(['storagegroup' => '99']);
$t->check('page: a group that is not there starts no read' . $say($got), 400 === $got[0] && 'This storage group was not found.' === ($got[1]['error'] ?? '')
    && 0 === $starts() && $isEmpty());
$got = $add(['storagegroup' => '3']);
$t->check('page: a group with no master' . $say($got), 400 === $got[0] && 'The storage group of this image has no master node, so no storage pool can be chosen.' === ($got[1]['error'] ?? '')
    && 0 === $starts() && $isEmpty());
$got = $add(['path' => 'dev/']);
$t->check('page: a reserved folder starts no read' . $say($got), 400 === $got[0] && 0 === $starts() && $isEmpty());
foreach (['automatic', 'AUTO', ['auto']] as $sent) {
    $got = $add(['storagePoolID' => $sent]);
    $t->check('page: ' . json_encode($sent) . ' is no choice' . $say($got), 400 === $got[0] && 'Choose a storage pool from the list.' === ($got[1]['error'] ?? '') && $isEmpty());
}
foreach (array_keys($paths) as $version) {
    $groups = 'v2' === $version ? 'storageGroupIds' : 'storagegroups';
    $r = $create($version, [$groups => [99]]);
    $t->check("$version: a group that is not there starts no read" . $say([$r['status'], $r['body']]), ('unversioned' === $version ? 400 : 422) === $r['status']
        && [$groups] === array_column($r['json']['errors'] ?? [], 'field') && 0 === $starts() && $isEmpty());
    $r = $create($version, [$groups => [3]]);
    $t->check("$version: a group with no master" . $say([$r['status'], $r['body']]), ('v2' === $version
        ? 422 === $r['status'] && [$groups] === array_column($r['json']['errors'] ?? [], 'field')
        : 409 === $r['status'] && 'storage_pool.conflict' === ($r['json']['code'] ?? ''))
        && false !== strpos($r['body'], 'has no master node') && 0 === $starts() && $isEmpty());
}
foreach (['storagenode:1', 'storagegroup:1'] as $hidden) {
    $reset();
    putenv("AUTO_HIDE=$hidden");
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => AUTO_PERMS]);
    $got = $add();
    $t->check("page: $hidden is hidden: not asked, and not named" . $say($got), 400 === $got[0] && 0 === $starts() && $isEmpty()
        && ('storagenode:1' === $hidden ? 'This storage node was not found.' : 'This storage group was not found.') === ($got[1]['error'] ?? ''));
    // Also for a caller that did not ask first.
    try {
        StoragePools::automaticPool(1, 1);
        $code = 0;
    } catch (\RuntimeException $e) {
        $code = $e->getCode();
    }
    $t->check("automaticPool(): $hidden is hidden: a 404, and not asked" . $say([$code, $starts()]), 404 === $code && 0 === $starts());
    putenv('AUTO_HIDE');
    foreach (array_keys($paths) as $version) {
        $env = ['AUTO_HIDE' => $hidden, 'SNAP_PERMS' => implode(',', AUTO_PERMS)];
        $r = $create($version, [], $env);
        $with = $create($version, ['automaticStoragePool' => false], $env);
        unset($r['json']['instance'], $with['json']['instance'], $r['json']['requestId'], $with['json']['requestId']);
        $t->check("$version: $hidden is hidden: not asked, and the answer of a create with no choice" . $say([$r['status'], $r['body']]),
            $r['status'] >= 400 && [$with['status'], $with['json']] === [$r['status'], $r['json']] && 0 === $starts() && $isEmpty() && false === strpos($r['body'], 'store1'));
    }
}
$reset();
putenv('AUTO_HIDE=storagenode:3');
FogTestHarness::setStatic('Authorization', '_permCache', [1 => AUTO_PERMS]);
$got = $add();
$t->check('page: a user with no permission for storage nodes can ask for Automatic' . $say($got), 201 === $got[0] && ['1:' . AUTO_DATA] === $pools());

// ------------------------------------------------------------------ 4. the read
$reset();
for ($i = 1; $i <= 10; ++$i) {
    $add(['image' => "Win$i", 'path' => "Win$i"]);
}
$t->check('ten creates start one read' . $say([$starts(), $pools()]), 1 === $starts() && array_fill(0, 10, '1:' . AUTO_DATA) === $pools());
$reset();
foreach (['one', 'two'] as $name) {
    $create('v1', ['name' => $name, 'path' => $name]);
}
$t->check('two requests start one read', 1 === $starts() && 2 === count($pools()));

$reset();
$isIn = null;
$own->before = ['SELECT `niSshHostKeys`', static function () use ($own, &$isIn): void {
    $isIn = $own->inTransaction();
}];
$got = $add();
$t->check('page: no transaction is open during the read' . $say([$got, $isIn]), 201 === $got[0] && false === $isIn);
// The row of the probe goes with a transaction that the refusal rolls back.
foreach (array_keys($paths) as $version) {
    $reset();
    $pdo->exec($allLow);
    $r = $create($version, [], ['SNAP_RACE_MATCH' => '/SELECT `niSshHostKeys`/', 'SNAP_RACE_SQL' => 'INSERT INTO probe VALUES (1)']);
    $t->check("$version: no transaction is open during the read" . $say($r['status']), 409 === $r['status'] && 1 === (int)$pdo->query('SELECT COUNT(*) FROM probe')->fetchColumn());
}

$keep = $_SESSION ?? [];
$reset();
autoSession($dir);
$isOpen = PHP_SESSION_ACTIVE === session_status();
$got = $add();
$t->check('page: the session is closed during the read, and the message is there' . $say([$isOpen, @file_get_contents("$dir/session"), $got]), $isOpen && "free\n" === file_get_contents("$dir/session")
    && 201 === $got[0] && false !== strpos($got[1]['msg'] ?? '', 'FOG chose'));
$_SESSION = $keep;
file_put_contents("$dir/session", '');
$reset();
$r = $create('v1', [], ['AUTO_SESSION' => '1']);
$t->check('v1: the session is closed during the read' . $say([$r['status'], $r['body']]), $r['status'] < 300 && "free\n" === file_get_contents("$dir/session"));
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/FOGPagePost.php');
$scaffold = substr($source, (int)strpos($source, 'function handleAddPost('));
$t->check('page: the CSRF check comes before the create', false !== strpos($scaffold, 'self::checkAuthAndCSRF();')
    && strpos($scaffold, 'self::checkAuthAndCSRF();') < strpos($scaffold, '$build($serverFault)'));

// --------------------------------------------- 5. one choice, an external store
foreach ([
    'one pool' => 'DELETE FROM storageNodePaths WHERE snpID <> ' . AUTO_DEFAULT,
    'no record of a pool' => 'DELETE FROM storageNodePaths',
    'all other pools off' => 'UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID <> ' . AUTO_DEFAULT,
    'an external store' => 'UPDATE nfsGroupMembers SET ngmIsExternal = 1 WHERE ngmID = 1'
] as $name => $sql) {
    $reset();
    PoolSshStub::world($dir, null);
    $pdo->exec($sql);
    $got = $add();
    $t->check("page: $name: the default pool, no read and no message" . $say($got), 201 === $got[0] && [] === $pools() && 0 === $starts()
        && 'Image added!' === ($got[1]['msg'] ?? ''));
    foreach (array_keys($paths) as $version) {
        $r = $create($version, ['name' => $version, 'path' => $version]);
        $t->check("$version: $name: the default pool, and no read" . $say([$r['status'], $r['body']]), $r['status'] < 300 && [] === $pools() && 0 === $starts());
    }
}

// ------------------------------------ 6. a change between the read and the save
$changedText = 'The storage node or its storage pools changed while FOG chose a storage pool. Try again.';
$defaultWins = 'UPDATE storageNodePaths SET snpMinFree = 0';
foreach ([
    'the pool is turned off' => ['', 'UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 12'],
    'the pool is removed' => ['', 'DELETE FROM storageNodePaths WHERE snpID = 12'],
    'another node is the master' => ['', "UPDATE nfsGroupMembers SET ngmIsMasterNode = IF(ngmID = 3, '1', '0') WHERE ngmGroupID = 1"],
    'the group has no master now' => ['', "UPDATE nfsGroupMembers SET ngmIsMasterNode = '0' WHERE ngmGroupID = 1"],
    'another pool is the default' => [$defaultWins, 'UPDATE storageNodePaths SET snpDefault = IF(snpID = 11, NULL, 1) WHERE snpID IN (11, 12) ORDER BY snpID'],
    'the default pool has another folder' => [$defaultWins, "UPDATE storageNodePaths SET snpPath = '/other' WHERE snpID = 11"]
] as $name => [$before, $sql]) {
    $prepare = static function () use ($reset, $pdo, $before): void {
        $reset();
        '' === $before ?: $pdo->exec($before);
    };
    // A change of a pool comes as late as it can: before the first row of the
    // image. The master node is read as it was when the transaction began, so
    // its change comes during the read of the node.
    $moment = false === strpos($sql, 'ngmIsMasterNode') ? 'INSERT INTO `images`' : 'SELECT `niSshHostKeys`';
    $prepare();
    $own->before = [$moment, static function () use ($pdo, $sql): void {
        $pdo->exec($sql);
    }];
    $got = $add();
    $t->check("page: $name: refused, and nothing is saved" . $say($got), 400 === $got[0] && $changedText === ($got[1]['error'] ?? '') && null === $own->before && $isEmpty());
    foreach (array_keys($paths) as $version) {
        $prepare();
        $r = $create($version, [], ['SNAP_RACE_MATCH' => "/$moment/", 'SNAP_RACE_SQL' => $sql, 'SNAP_RACE_OWN_CONN' => '1']);
        $t->check("$version: $name: a 409, and nothing is saved" . $say([$r['status'], $r['body']]), $isConflict($version, $r)
            && false !== strpos($r['body'], 'Try again') && $isEmpty());
    }
}
// The own folder gets its record in the meantime: it is the same folder.
$reset();
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = ' . AUTO_DEFAULT);
$world(['/images' => 300, '/data/images' => 20, '/more/images' => 10]);
$own->before = ['SELECT `niSshHostKeys`', static function () use ($pdo): void {
    $pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled) VALUES (11, 1, '/images/', '/images', 1, 1)");
}];
$got = $add();
$t->check('a default pool that gets its record is still the default' . $say($got), 201 === $got[0] && [] === $pools() && null === $own->before);
// The default pool that won stays locked until the COMMIT.
$reset();
$pdo->exec($defaultWins);
$isLocked = null;
$own->before = ['SELECT snpPath, snpFtpPath, snpDefault, snpEnabled', static function () use ($pdo, &$isLocked): void {
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    try {
        $pdo->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 11 WHERE ngmID = 1');
        $isLocked = false;
    } catch (\PDOException $e) {
        $isLocked = 1205 === (int)($e->errorInfo[1] ?? 0);
    }
}];
$got = $add();
$t->check('the node is locked before the default is read' . $say([$got, $isLocked]), 201 === $got[0] && true === $isLocked);

// ------------------------------------------------- 7. the message of the page
$reset();
$lines = $log('no text for the success message');
$own->before = ['LEFT JOIN imageOnNode', static function (): void {
    throw new \PDOException('SQLSTATE secret statement');
}];
$got = $add();
$t->check('a fault in the message leaves the success' . $say($got), 201 === $got[0] && 'Image added!' === ($got[1]['msg'] ?? '') && null === $own->before
    && ['1:' . AUTO_DATA] === $pools());
$t->check('...and one line in the log', $lines + 1 === $log('no text for the success message'));
foreach (['' => [], (string)AUTO_DATA => ['1:' . AUTO_DATA]] as $poolID => $want) {
    $reset();
    $got = $add(['storagePoolID' => (string)$poolID]);
    $t->check("the choice '$poolID' is as before: no read, and no text" . $say($got), 201 === $got[0] && $want === $pools() && 0 === $starts()
        && 'Image added!' === ($got[1]['msg'] ?? ''));
}
$reset();
$own->before = ['SELECT `niSshHostKeys`', static function (): void {
    throw new \PDOException('SQLSTATE secret statement');
}];
$got = $add();
$t->check('a failed query in the choice shows no statement' . $say($got), 500 === $got[0] && 'Add image failed!' === ($got[1]['error'] ?? '') && $isEmpty());

// ------------------------------------------------- 8. the fields of the API
foreach (array_keys($paths) as $version) {
    $isV2 = 'v2' === $version;
    $bad = $isV2 ? 422 : 400;
    $poolKey = $isV2 ? 'storagePoolId' : 'storagePoolID';
    foreach (['true' => 'true', 'one' => 1, 'null' => null, 'an empty text' => '', 'a list' => [true]] as $name => $value) {
        $reset();
        $r = $create($version, ['automaticStoragePool' => $value]);
        $t->check("$version: automaticStoragePool with $name is refused" . $say([$r['status'], $r['body']]), $bad === $r['status'] && $isEmpty() && 0 === $starts()
            && ($isV2 ? ['automaticStoragePool'] === array_column($r['json']['errors'], 'field') : 'storage_pool.invalid' === ($r['json']['code'] ?? '')));
    }
    $r = $create($version, [$poolKey => AUTO_MORE]);
    $t->check("$version: both fields are refused" . $say([$r['status'], $r['body']]), $bad === $r['status'] && $isEmpty() && 0 === $starts()
        && ($isV2 ? ['automaticStoragePool'] === array_column($r['json']['errors'], 'field') : 'storage_pool.invalid' === ($r['json']['code'] ?? '')));
    $r = $create($version, ['automaticStoragePool' => false, $poolKey => AUTO_MORE]);
    $t->check("$version: false and a pool" . $say([$r['status'], $r['body']]), $r['status'] < 300 && ['1:' . AUTO_MORE] === $pools() && 0 === $starts());
    $reset();
    $r = $create($version, ['automaticStoragePool' => false]);
    $t->check("$version: false is the default pool" . $say([$r['status'], $r['body']]), $r['status'] < 300 && [] === $pools() && 1 === count($images()) && 0 === $starts());
    $reset();
    $r = $create($version, [$poolKey => null]);
    $t->check("$version: true and a pool that is null" . $say([$r['status'], $r['body']]), $r['status'] < 300 && ['1:' . AUTO_DATA] === $pools());

    // An edit.
    $id = $images()[0] ?? 0;
    $object = $send('GET', "$paths[$version]/$id")['json'];
    foreach (['PUT' => $object, 'PATCH' => []] as $method => $sent) {
        foreach ([true, false, 'x'] as $value) {
            $r = $send($method, "$paths[$version]/$id", ['automaticStoragePool' => $value, 'description' => 'sent'] + $sent);
            $isRefused = $isV2
                ? 422 === $r['status'] && 'validation.unknown_field' === (array_column($r['json']['errors'] ?? [], 'code', 'field')['automaticStoragePool'] ?? '')
                : 400 === $r['status'] && 'storage_pool.invalid' === ($r['json']['code'] ?? '');
            $t->check("$version: $method with " . json_encode($value) . $say([$r['status'], $r['body']]), ['1:' . AUTO_DATA] === $pools()
                && (!$isV2 && false === $value ? 200 === $r['status'] : $isRefused));
        }
    }
}
// The lowest group is the primary one, in any order.
foreach (['image' => [2, 1], 'api/v1/image' => []] as $path => $groups) {
    $reset();
    $r = $send('POST', $path, ['automaticStoragePool' => true, 'storagegroups' => $groups] + $new);
    $t->check("$path: the groups " . json_encode($groups) . $say([$r['status'], $r['body']]), $r['status'] < 300 && ['1:' . AUTO_DATA] === $pools());
}

$t->finish();
