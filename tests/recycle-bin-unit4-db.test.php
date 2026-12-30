<?php
/**
 * Recently Deleted for images and snapins, with held file deletes (#3158,
 * Phase 3 unit 4), over the real pages, the real router, the real
 * FOGFileDeleter loop and a real scratch database. Only the SSH layer of
 * the deleter is stubbed: it records each delete call.
 *
 * THE RISK.
 *  - An image or a snapin deleted "with its files" loses the files at
 *    once, so a restore brings back an object with no files.
 *  - The deleter deletes a held file: a row it cannot judge, a row a
 *    restore cancels at the same moment, a row of a delete that is still
 *    committing.
 *  - A purge or the retention sweep never releases the files, so the disk
 *    space never comes back.
 *  - A new image made with the same path while the old one sat in the bin
 *    loses its files when the old one is purged.
 *  - The archive sweep deletes the archived generations of a binned image.
 *  - A restore brings back canceled work, or silently leaves it out.
 *
 * The guard inputs:
 *  - who asks: a site-bounded caller restores an image whose hosts are in
 *    two sites; a protected image or snapin is still refused (409);
 *  - two at once: the deleter runs while a delete commits, and while a
 *    restore runs;
 *  - fails closed: the deleter cannot read the hold; the archive keep list
 *    cannot read the bin;
 *  - edge input: an image shared by hosts in another site, an image with
 *    archived generations, a snapin with no file, a new image on the same
 *    path.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/recycle-bin-unit4-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The deleter's SSH stub: every node connects and has the file, but no copy
 * a capture kept beside an image (#3494). Each delete is recorded with the
 * host it went to.
 */
class U4Ssh
{
    public $username = '';
    public $password = '';
    public $host = '';
    public $deleted = [];
    public function connect($a = '', $port = 22)
    {
        return true;
    }
    public function sftp_stat($path)
    {
        // The .mntcheck of the image folder is there (#3682).
        return ['mode' => 0100775];
    }
    public function sftp_lstat($path)
    {
        return ['size' => 1];
    }
    public function isGone($path)
    {
        return false;
    }
    public function listDir($path)
    {
        return [];
    }
    public function delete($path)
    {
        $this->deleted[] = $this->host . ' ' . $path;
        return true;
    }
    public function disconnect()
    {
        return true;
    }
}

/**
 * Boots FOG in a child on the scratch database, as user 1 with BIN_GRANTS.
 *
 * @return void
 */
function u4Boot()
{
    FogTestHarness::boot('recycle-bin-unit4');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $grants = explode(',', (string)(getenv('BIN_GRANTS') ?: '*'));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
    $_SESSION['_csrf_token'] = 'test-token';
}

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('BIN_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    $barrier = (string)getenv('SNAP_BARRIER');
    if ('' !== $barrier) {
        touch($barrier . '.ready.' . getmypid());
        $until = microtime(true) + 20;
        while (!is_file($barrier . '.go') && microtime(true) < $until) {
            usleep(1000);
        }
    }
    u4Boot();
    if ('deleter' === $action) {
        // One pass of the real FOGFileDeleter loop.
        $ssh = new U4Ssh();
        $log = tempnam(sys_get_temp_dir(), 'u4fd');
        FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
        FogTestHarness::setStatic('FOGService', 'log', $log);
        FogTestHarness::setStatic('FOGService', 'zzz', 0);
        $svc = (new \ReflectionClass(\FOG\Service\FileDeleter::class))->newInstanceWithoutConstructor();
        $m = new \ReflectionMethod($svc, '_commonOutput');
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        $m->invoke($svc);
        echo json_encode(['deleted' => $ssh->deleted, 'log' => (string)file_get_contents($log)]);
        @unlink($log);
        exit;
    }
    if ('archivekeep' === $action) {
        try {
            echo json_encode((new \FOG\Managers\ImageArchiveManager())->binnedKeep([8201]));
        } catch (\Throwable $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
        exit;
    }
    if ('retention' === $action) {
        \FOG\Audit\Retention::sweep();
        echo 'swept';
        exit;
    }
    if ('pagedelete' === $action) {
        // The image or snapin page, as the browser posts its delete.
        $node = (string)getenv('BIN_PAGE');
        $GLOBALS['node'] = $node;
        $GLOBALS['sub'] = 'single' === getenv('BIN_MODE') ? 'delete' : 'deletemulti';
        $GLOBALS['id'] = 'single' === getenv('BIN_MODE') ? (int)getenv('BIN_ID') : null;
        $pages = [
            'image' => \FOG\Pages\ImageManagement::class,
            'snapin' => \FOG\Pages\SnapinManagement::class,
            'storagenode' => \FOG\Pages\StorageNodeManagement::class,
        ];
        $page = new $pages[$node]();
        if ('single' === getenv('BIN_MODE')) {
            $page->delete();
        } else {
            $page->deletemulti();
        }
        exit;
    }
    $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
    if ('restore' === $action) {
        $page->recyclebinrestorePost();
    } elseif ('purge' === $action) {
        $page->recyclebinpurgePost();
    } else {
        $page->recyclebinlistPost();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP recycle bin unit 4: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The installed keys that point at the tables under test, as a server has
// them. Core declarations only; a key the scratch schema cannot take is left
// out.
$wanted = ['images', 'snapins', 'deletedObjects', 'imageArchive'];
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $rel) {
    if (empty($rel['enabled']) || is_string($rel['group'] ?? null) || !in_array($rel['parent'], $wanted, true)) {
        continue;
    }
    try {
        $pdo->exec(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
            $rel['child'],
            $rel['child'],
            $rel['column'],
            $rel['column'],
            $rel['parent'],
            $rel['pcolumn'],
            $rel['action']
        ));
    } catch (\PDOException $e) {
        // Not every declared key fits the scratch schema.
    }
}
$installedKeys = $pdo->query(
    'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'setup: the keys the checks need are installed, the hold key among them',
    [] === array_diff([
        'fk_imageGroupAssoc_igaImageID', 'fk_snapinGroupAssoc_sgaSnapinID', 'fk_imageArchive_iaImageID',
        'fk_hosts_hostImage', 'fk_fileDeleteQueue_fdqHoldDoID', 'fk_imageDeploySources_idsArchiveID'
    ], $installedKeys)
);

$api = static function ($class, $id, array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'DELETE', '/fog/' . $class . '/' . $id, '', $more);
};
$pageHeaders = static function ($action, array $more = []) {
    return [
        'BIN_ACTION' => $action,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more;
};
$page = static function ($action, $body = '', array $more = []) use ($db, $pageHeaders) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, $pageHeaders($action, $more), false);
};
// A delete from the image or snapin page with "remove files" ticked.
$pageDelete = static function ($node, $id, $mode = 'mass', $andFile = 1, array $more = []) use ($page) {
    $query = 'single' === $mode
        ? "node=$node&sub=delete&id=$id"
        : "node=$node&sub=deletemulti";
    return $page(
        'pagedelete',
        ('single' === $mode ? '' : 'remitems[]=' . $id . '&') . 'andFile=' . $andFile,
        ['BIN_PAGE' => $node, 'BIN_MODE' => $mode, 'BIN_ID' => (string)$id, 'QUERY_STRING' => $query] + $more
    );
};
$deleter = static function (array $env = []) use ($page, $t) {
    $r = $page('deleter', '', $env);
    $out = json_decode((string)$r['body'], true);
    $t->check('deleter: the pass ran (' . substr((string)$r['body'], 0, 200) . ')', is_array($out));
    return is_array($out) ? $out : ['deleted' => ['unreadable'], 'log' => ''];
};
$rows = static function ($table, $where) use ($pdo) {
    return $pdo->query('SELECT * FROM `' . $table . '` WHERE ' . $where . ' ORDER BY 1')
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$entry = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT doID FROM deletedObjects WHERE BINARY doType = ? AND doObjectID = ?');
    $q->execute([$type, (int)$id]);
    return (int)$q->fetchColumn();
};
$queue = static function ($path) use ($pdo) {
    $q = $pdo->prepare('SELECT fdqStorageGroupID, fdqState, fdqHoldDoID, fdqPathType FROM fileDeleteQueue'
        . ' WHERE fdqPathName = ? ORDER BY fdqID');
    $q->execute([$path]);
    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
$status = static function ($label, $code, array $response) use ($t) {
    $t->check(
        $label . ' (' . $response['status'] . ' ' . substr($response['body'], 0, 300) . ')',
        $response['status'] === $code
    );
};
$age = static function () use ($pdo) {
    // The deleter waits on a new row; the pass runs with no wait, but age
    // the rows anyway so the wait is never the reason a file stays.
    $pdo->exec("UPDATE fileDeleteQueue SET fdqCreateDate = '2000-01-01 00:00:00'");
};

// The fixtures. One storage group with one enabled node.
$pdo->exec("INSERT INTO globalSettings (settingKey,settingValue) VALUES ('FILEDELETEQUEUEGLOBALENABLED','1')");
$pdo->exec("INSERT INTO taskStates (tsID,tsName) VALUES (1,'Queued'),(2,'Checked In'),(3,'In-Progress'),"
    . "(4,'Complete'),(5,'Cancelled')");
$pdo->exec("INSERT INTO imageTypes (imageTypeID,imageTypeName,imageTypeValue) VALUES (1,'Single Disk','n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID,imagePartitionTypeName,imagePartitionTypeValue)"
    . " VALUES (1,'Everything','all')");
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (1,'default'),(801,'u4-sg')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmSnapinPath,"
    . "ngmIsEnabled,ngmHostname,ngmUser,ngmPass) VALUES (8201,'u4-node',801,'/images','/images',"
    . "'/opt/fog/snapins','1','192.0.2.20','fogproject','x')");
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageProtect) VALUES "
    . "(901,'u4-image','u4img',1,1,0),(902,'u4-protected','u4prot',1,1,1),(903,'u4-shared','u4shared',1,1,0),"
    . "(904,'u4-race','u4race',1,1,0),(905,'u4-old','u4same',1,1,0),(907,'u4-blind','u4blind',1,1,0)");
// The page loads an image only when its required fields are set.
$pdo->exec('UPDATE images SET imageOSID=1');
$pdo->exec('INSERT INTO imageGroupAssoc (igaID,igaImageID,igaStorageGroupID,igaPrimary) VALUES '
    . '(9011,901,801,1),(9021,902,801,1),(9031,903,801,1),(9041,904,801,1),(9051,905,801,1),(9071,907,801,1)');
// Image 901 has three archived generations: kept, pending and deleting.
$pdo->exec("INSERT INTO imageArchive (iaID,iaImageID,iaGeneration,iaNodeID,iaState,iaPendingPath) VALUES "
    . "(1,901,1,8201,'archived',''),(2,901,2,8201,'pending','pending/u4img-2'),(3,901,3,8201,'deleting','')");
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostImage) VALUES (501,'u4-a',901),(502,'u4-b',901),"
    . "(503,'u4-site10',903),(504,'u4-site20',903)");
$pdo->exec("INSERT INTO tasks (taskID,taskName,taskHostID,taskImageID,taskStateID,taskTypeID) VALUES "
    . "(7001,'u4-deploy',501,901,1,1)");
$pdo->exec("INSERT INTO snapins (sID,sName,sFilePath,snapinProtect) VALUES (951,'u4-snapin','u4.exe',0),"
    . "(952,'u4-nofile','',0),(953,'u4-protected-snapin','u4prot.exe',1)");
$pdo->exec('INSERT INTO snapinGroupAssoc (sgaID,sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES '
    . '(9511,951,801,1),(9521,952,801,1),(9531,953,801,1)');
$pdo->exec('INSERT INTO snapinAssoc (saID,saHostID,saSnapinID) VALUES (9512,501,951)');

$pdo->exec("INSERT INTO imageDeploySources (idsArchiveID,idsOwnerType,idsOwnerID,idsRoot,idsSettings,idsState)"
    . " VALUES (1,'task',7001,'/images','{}','ready')");
foreach (['image' => 901, 'storagenode' => 8201] as $entity => $id) {
    $r = $api($entity, $id);
    $status($entity . ': delete refuses an open deployment', 409, $r);
    $t->check($entity . ': the conflict names the task', false !== strpos($r['body'], '7001'));
}
$t->check('refused delete leaves the task active and queues no files',
    1 === $count('SELECT taskStateID FROM tasks WHERE taskID=7001') && [] === $queue('u4img'));
// The page paths too: the list delete (deletemass() with the ids) and the
// image's own page (destroy()), both with "remove files". Only these queue
// files, so only these prove the refusal queues none.
foreach (['mass', 'single'] as $mode) {
    $r = $pageDelete('image', 901, $mode);
    $t->check(
        'image 901: the ' . $mode . ' page delete refuses an open deployment (' . $r['status'] . ' '
        . substr($r['body'], 0, 200) . '); no entry, nothing queued, the task stays queued',
        200 !== $r['status'] && false !== strpos($r['body'], '7001') && 0 === $entry('image', 901)
        && [] === $queue('u4img') && 1 === $count('SELECT COUNT(*) FROM images WHERE imageID=901')
        && 1 === $count('SELECT taskStateID FROM tasks WHERE taskID=7001')
    );
}
// A multicast session owner is named as a session, not as a task.
$pdo->exec("UPDATE imageDeploySources SET idsOwnerType='session', idsOwnerID=6101 WHERE idsOwnerID=7001");
$r = $api('image', 901);
$status('image: delete refuses a session deployment', 409, $r);
$t->check('image: the conflict names the multicast session', false !== strpos($r['body'], 'Multicast session 6101'));
$pdo->exec("UPDATE imageDeploySources SET idsOwnerType='task', idsOwnerID=7001 WHERE idsOwnerID=6101");
// The 409 names the owner only when the caller can see its host (#3129,
// as the #2713 group refusal). The caller is bounded to site 30. Host 501,
// the task's host, starts in site 40.
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (30,'Caller site'),(40,'Other site')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (30,1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (40,501)');
$scoped = ['BIN_GRANTS' => 'image.view,image.delete,storagenode.view,storagenode.delete,host.view'];
$refused = static function ($label, $node, $id, $show, array $more) use ($pageDelete, $t, $entry, $queue, $count) {
    $r = $pageDelete($node, $id, 'mass', 1, $more);
    $generic = 'storagenode' === $node
        ? 'A deployment outside your sites uses this storage node.'
        : 'A deployment outside your sites uses this image.';
    $named = null === $show ? false !== strpos($r['body'], $generic)
        && false === strpos($r['body'], '7001') && false === strpos($r['body'], '6101')
        : false !== strpos($r['body'], $show) && false === strpos($r['body'], $generic);
    $t->check(
        $label . ' (' . $r['status'] . ' ' . substr($r['body'], 0, 200) . '); refused, no entry, nothing queued',
        $named && 200 !== $r['status'] && 0 === $entry('image', 901) && [] === $queue('u4img')
        && 1 === $count('SELECT COUNT(*) FROM images WHERE imageID=901')
        && 1 === $count('SELECT COUNT(*) FROM nfsGroupMembers WHERE ngmID=8201')
        && 1 === $count('SELECT taskStateID FROM tasks WHERE taskID=7001')
    );
};
$refused('image: a caller whose sites exclude the task host gets the generic text', 'image', 901, null, $scoped);
$refused('storagenode: the same caller gets the storage node text', 'storagenode', 8201, null, $scoped);
$refused('image: a global caller sees the task', 'image', 901, 'Task 7001', []);
$pdo->exec('UPDATE siteHostMembers SET shmSiteID=30 WHERE shmHostID=501');
$refused('image: a caller whose sites include the task host sees the task', 'image', 901, 'Task 7001', $scoped);
// A session counts by every task host in it, as a write on it does.
$pdo->exec("UPDATE imageDeploySources SET idsOwnerType='session', idsOwnerID=6101 WHERE idsOwnerID=7001");
$refused('image: a session with no task host is generic to a bounded caller', 'image', 901, null, $scoped);
$pdo->exec('UPDATE tasks SET taskMulticastSessionID=6101 WHERE taskID=7001');
$refused('image: a session whose hosts are all in scope is named', 'image', 901, 'Multicast session 6101', $scoped);
$pdo->exec('INSERT INTO hosts (hostID,hostName) VALUES (505,\'u4-site40\')');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (40,505)');
$pdo->exec("INSERT INTO tasks (taskID,taskName,taskHostID,taskImageID,taskStateID,taskTypeID,taskMulticastSessionID)"
    . " VALUES (7002,'u4-mc-other',505,901,1,8,6101)");
$refused('image: a session with one host outside the sites is generic', 'image', 901, null, $scoped);
$pdo->exec('DELETE FROM tasks WHERE taskID=7002');
$pdo->exec('DELETE FROM hosts WHERE hostID=505');
$pdo->exec('UPDATE tasks SET taskMulticastSessionID=0 WHERE taskID=7001');
$pdo->exec("UPDATE imageDeploySources SET idsOwnerType='task', idsOwnerID=7001 WHERE idsOwnerID=6101");
// Fails closed: a task whose host is gone, or has none, is generic.
$pdo->exec('UPDATE tasks SET taskHostID=599 WHERE taskID=7001');
$refused('image: a task whose host was deleted is generic', 'image', 901, null, $scoped);
$pdo->exec('UPDATE tasks SET taskHostID=0 WHERE taskID=7001');
$refused('image: a task with no host is generic', 'image', 901, null, $scoped);
$pdo->exec('UPDATE tasks SET taskHostID=501 WHERE taskID=7001');
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM sites');
$pdo->exec("UPDATE imageDeploySources SET idsState='done' WHERE idsOwnerID=7001");
$pdo->exec('RENAME TABLE imageArchive TO imageArchive_test_unavailable');
try {
    $r = $api('image', 901);
    $t->check('image delete refuses when the archive hold lookup is unavailable',
        $r['status'] >= 400 && 1 === $count('SELECT COUNT(*) FROM images WHERE imageID=901') && [] === $queue('u4img'));
} finally {
    $pdo->exec('RENAME TABLE imageArchive_test_unavailable TO imageArchive');
}

// --- An image with its files: delete, wait, restore ------------------------
$saved = ['images' => 'imageID=901', 'imageGroupAssoc' => 'igaImageID=901', 'imageArchive' => 'iaImageID=901'];
$before = [];
foreach ($saved as $table => $where) {
    $before[$table] = $rows($table, $where);
}
// A transfer grant of the image (#3523): it holds the hash of a token.
$grantHash = str_repeat('ab', 32);
$pdo->exec('INSERT INTO contentTransfers (ctTokenHash,ctImageID,ctGeneration,ctNodeID,ctAPITokenID,ctExpires)'
    . " VALUES ('$grantHash',901,1,8201,1,'2099-01-01 00:00:00')");
$status('image 901: deleted from the list page with its files', 200, $pageDelete('image', 901));
$doID = $entry('image', 901);
$copy = (string)$pdo->query("SELECT doSnapshot FROM deletedObjects WHERE doID=$doID")->fetchColumn();
$t->check(
    'image 901: the saved copy counts the transfer grant and does not hold it',
    false === strpos($copy, $grantHash) && 1 === (json_decode($copy, true)['omitted']['contentTransfers'] ?? 0)
    && 0 === $count('SELECT COUNT(*) FROM contentTransfers WHERE ctImageID=901')
);
$held = $queue('u4img');
$t->check(
    'image 901: one entry; the file delete is queued and held by it (' . json_encode($held) . ')',
    $doID > 0 && 1 === count($held) && 801 === (int)$held[0]['fdqStorageGroupID']
    && 1 === (int)$held[0]['fdqState'] && $doID === (int)$held[0]['fdqHoldDoID'] && 'Image' === $held[0]['fdqPathType']
);
$t->check('image 901: the held delete records the group node before deleting the image',
    1 === $count("SELECT COUNT(*) FROM fileDeleteQueue q JOIN fileDeleteTargets t ON q.fdqID=t.fdtQueueID"
        . " WHERE q.fdqHoldDoID=$doID AND q.fdqTargetsBound=1 AND t.fdtNodeID=8201 AND t.fdtPoolID IS NULL"));
$t->check(
    'image 901: the image, its group link and its archive rows are gone; its hosts are cleared and its task canceled',
    0 === $count('SELECT COUNT(*) FROM images WHERE imageID=901')
    && 0 === $count('SELECT COUNT(*) FROM imageGroupAssoc WHERE igaImageID=901')
    && 0 === $count('SELECT COUNT(*) FROM imageArchive WHERE iaImageID=901')
    && 0 === $count('SELECT COUNT(*) FROM hosts WHERE hostImage=901')
    && 5 === $count('SELECT taskStateID FROM tasks WHERE taskID=7001')
);
$age();
$run = $deleter();
$t->check(
    'deleter: a held row deletes nothing, stays queued, and the log says it waits (' . json_encode($run) . ')',
    [] === $run['deleted'] && 1 === $count("SELECT fdqState FROM fileDeleteQueue WHERE fdqPathName='u4img'")
    && false !== strpos($run['log'], '1 item waits while its image or snapin is in Recently Deleted.')
);
$keep = json_decode((string)$page('archivekeep')['body'], true);
$t->check(
    'archive sweep: the archived and pending generations of the binned image are kept, the deleting one is not ('
        . json_encode($keep) . ')',
    ['901/1', '901/2'] === ($keep['keep'] ?? null) && ['pending/u4img-2'] === ($keep['pending'] ?? null)
);
$r = $page('restore', 'remitems[]=' . $doID);
$status('image 901: restore', 200, $r);
$t->check('image 901: restoring the image releases its queued deletion targets',
    0 === $count("SELECT COUNT(*) FROM fileDeleteTargets t JOIN fileDeleteQueue q ON q.fdqID=t.fdtQueueID"
        . " WHERE q.fdqPathName='u4img'"));
$diff = [];
foreach ($saved as $table => $where) {
    if ($rows($table, $where) !== $before[$table]) {
        $diff[] = $table;
    }
}
$t->check('image 901: the image, its group link and its archive rows are back, identical: ' . implode(', ', $diff), [] === $diff);
$t->check('image 901: restore does not revive its deployment source',
    0 === $count('SELECT COUNT(*) FROM imageDeploySources WHERE idsOwnerID=7001'));
$t->check(
    'image 901: both hosts name it again; the task stays canceled; the file delete is canceled',
    2 === $count('SELECT COUNT(*) FROM hosts WHERE hostImage=901 AND hostID IN (501,502)')
    && 5 === $count('SELECT taskStateID FROM tasks WHERE taskID=7001')
    && 5 === $count("SELECT fdqState FROM fileDeleteQueue WHERE fdqPathName='u4img'")
);
$t->check(
    'image 901: the notes say the files were kept and the canceled work stays canceled',
    false !== strpos($r['body'], 'FOG kept its files and canceled the file delete queued with it.')
    && false !== strpos($r['body'], 'Tasks and boot PINs that the delete canceled stay canceled.')
);
$t->check(
    'image 901: the transfer grant does not come back, and the notes do not call it a sign-in credential',
    0 === $count('SELECT COUNT(*) FROM contentTransfers WHERE ctImageID=901')
    && false === strpos($r['body'], 'sign-in credential') && false === strpos($r['body'], 'runtime row')
);
$run = $deleter();
$t->check('deleter: after the restore, nothing is deleted', [] === $run['deleted']);

// --- Delete again (the single delete), purge, and the files go -------------
$status('image 901: deleted again from its own page with its files', 200, $pageDelete('image', 901, 'single'));
$doID = $entry('image', 901);
$t->check(
    'image 901: the single delete holds its file delete too',
    $doID > 0 && 1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4img' AND fdqState=1"
        . " AND fdqHoldDoID=$doID")
);
$status('image 901: purge', 200, $page('purge', 'remitems[]=' . $doID));
$t->check(
    'image 901: the purge releases the file delete',
    1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4img' AND fdqState=1 AND fdqHoldDoID IS NULL")
);
$keep = json_decode((string)$page('archivekeep')['body'], true);
$t->check('archive sweep: a purged image keeps nothing', [] === ($keep['keep'] ?? null));
$age();
$run = $deleter();
$t->check(
    'deleter: the released row deletes the folder and completes (' . json_encode($run['deleted']) . ')',
    ['192.0.2.20 /images/u4img'] === $run['deleted']
    && 1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4img' AND fdqState=4")
);

// --- A snapin: held, then released by the retention sweep ------------------
$status('snapin 951: deleted from the list page with its file', 200, $pageDelete('snapin', 951));
$doID = $entry('snapin', 951);
$t->check(
    'snapin 951: one entry, the file delete held by it',
    $doID > 0 && 1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4.exe' AND fdqHoldDoID=$doID")
);
$age();
$t->check('deleter: a held snapin file is not deleted', [] === $deleter()['deleted']);
$pdo->exec("INSERT INTO globalSettings (settingKey,settingValue) VALUES ('FOG_RECYCLEBIN_RETENTION_DAYS','1')");
$pdo->exec("UPDATE deletedObjects SET doDeletedAt = '2000-01-01 00:00:00' WHERE doID=$doID");
$status('retention: the sweep runs', 200, $page('retention'));
$t->check(
    'snapin 951: the retention sweep removed the entry, and that released the file delete',
    0 === $entry('snapin', 951)
    && 1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4.exe' AND fdqHoldDoID IS NULL AND fdqState=1")
);
$t->check(
    'deleter: the snapin file goes after retention',
    ['192.0.2.20 /opt/fog/snapins/u4.exe'] === $deleter()['deleted']
);
$pdo->exec("DELETE FROM globalSettings WHERE settingKey='FOG_RECYCLEBIN_RETENTION_DAYS'");

// --- Edge: a snapin with no file -------------------------------------------
$status('snapin 952: a snapin with no file is deleted with "remove files"', 200, $pageDelete('snapin', 952));
$t->check(
    'snapin 952: it is in the bin, and nothing is queued for it',
    $entry('snapin', 952) > 0 && 0 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName=''")
    && 0 === $count('SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqHoldDoID=' . $entry('snapin', 952))
);
$r = $page('restore', 'remitems[]=' . $entry('snapin', 952));
$status('snapin 952: restore', 200, $r);
$t->check(
    'snapin 952: no file note; the notes say its canceled work stays canceled',
    false === strpos($r['body'], 'FOG kept its files')
    && false !== strpos($r['body'], 'Snapin tasks and jobs that the delete canceled stay canceled.')
);

// --- A shared snapin or image comes back not shared (#3089) ----------------
// The person who restores it did not choose to share it. The note is only for
// one that was shared.
$pdo->exec("INSERT INTO snapins (sID,sName,sFilePath,sAllowRemotePull) VALUES (954,'u4-remote','u4r.exe',1),(955,'u4-local','u4l.exe',0)");
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID,imageAllowRemotePull)"
    . " VALUES (908,'u4-remote','u4remote',1,1,1,1),(909,'u4-local','u4local',1,1,1,0)");
$unshared = 'It is not shared with other FOG servers any more.';
foreach (['snapin' => 955, 'image' => 909] as $type => $id) {
    $status("$type $id: one that is not shared is deleted", 200, $pageDelete($type, $id, 'mass', 0));
    $r = $page('restore', 'remitems[]=' . $entry($type, $id));
    $status("$type $id: restore", 200, $r);
    $t->check("$type $id: no note on sharing", false === strpos($r['body'], $unshared));
}
$pdo->exec("INSERT INTO snapinTransfers (sptTokenHash,sptSnapinID,sptNodeID,sptAPITokenID,sptHash,sptSize,sptExpires)"
    . " VALUES ('u4',954,8201,1,'',0,'2099-01-01 00:00:00')");
foreach (['snapin' => [954, 'snapins', 'sID', 'sAllowRemotePull'], 'image' => [908, 'images', 'imageID', 'imageAllowRemotePull']] as $type => [$id, $table, $key, $flag]) {
    $status("$type $id: a shared one is deleted", 200, $pageDelete($type, $id, 'mass', 0));
    $r = $page('restore', 'remitems[]=' . $entry($type, $id), ['BIN_GRANTS' => $type . '.create']);
    $status("$type $id: a user with only $type.create restores it", 200, $r);
    $t->check(
        "$type $id: it is back, and it is not shared with other FOG servers",
        1 === $count("SELECT COUNT(*) FROM $table WHERE $key=$id") && 0 === $count("SELECT $flag FROM $table WHERE $key=$id")
    );
    $t->check(
        "$type $id: the answer does not call a transfer grant a sign-in credential (" . $r['body'] . ')',
        false === strpos($r['body'], 'sign-in credential')
    );
    $label = 'snapin' === $type ? 'Allow remote snapin pull' : 'Allow remote pull';
    $t->check(
        "$type $id: the note says that it is not shared any more, and names the box",
        false !== strpos($r['body'], $unshared . ' Turn on \"' . $label . '\" again')
    );
}
$t->check('snapin 954: its transfer grant is gone', 0 === $count('SELECT COUNT(*) FROM snapinTransfers'));

// --- Edge: a new image on the same path ------------------------------------
$status('image 905: deleted with its files', 200, $pageDelete('image', 905));
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID) VALUES (906,'u4-new','u4same',1,1)");
// On the same storage group: an image elsewhere does not keep this folder.
$pdo->exec('INSERT INTO imageGroupAssoc (igaID,igaImageID,igaStorageGroupID,igaPrimary) VALUES (9061,906,801,1)');
$status('image 905: purge', 200, $page('purge', 'remitems[]=' . $entry('image', 905)));
$age();
$run = $deleter();
$t->check(
    'deleter: the folder a live image names is not deleted, and the log names that image (' . json_encode($run) . ')',
    [] === $run['deleted']
    && false !== strpos($run['log'], 'Not deleting image folder u4same on u4-node: image u4-new (id 906) still uses it.')
);

// --- Two objects in the bin share the files --------------------------------
// A purge releases the file delete of one entry. While another entry names
// the files, they stay, so that entry can still be restored with them.
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (802,'u4-same-place'),(803,'u4-elsewhere'),(804,'u4-gone')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmGroupID,ngmRootPath,ngmFTPPath,ngmSnapinPath,"
    . "ngmIsEnabled,ngmHostname,ngmUser,ngmPass) VALUES "
    . "(8202,'u4-twin',802,'/images','/images/','/opt/fog/snapins/','0','192.0.2.20','fogproject','x'),"
    . "(8203,'u4-far',803,'/images','/images','/opt/fog/snapins','0','192.0.2.21','fogproject','x')");
$nextID = 2000; // past the images and snapins of the fixtures
/** Adds an image or a snapin with this path on this group, 0 for no row. */
$add = static function ($type, $path, $group) use ($pdo, &$nextID) {
    $id = $nextID++;
    $pdo->prepare('image' === $type
        ? 'INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageOSID) VALUES (?,?,?,1,1,1)'
        : 'INSERT INTO snapins (sID,sName,sFilePath) VALUES (?,?,?)')->execute([$id, "u4-$type-$id", $path]);
    if ($group) {
        $pdo->exec('image' === $type
            ? "INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES ($id,$group,1)"
            : "INSERT INTO snapinGroupAssoc (sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES ($id,$group,1)");
    }
    return $id;
};
/** Deletes both, the second one with its files or not, and purges the first. */
$pair = static function ($label, $type, $path, $path2, $group2, $files2, $gone = 0) use (
    $add,
    $pageDelete,
    $page,
    $entry,
    $status,
    $age,
    $deleter,
    $pdo
) {
    $pdo->exec('DELETE FROM fileDeleteQueue');
    $a = $add($type, $path, 801);
    $b = $add($type, $path2, $group2);
    $status("$label: the first delete, with its files", 200, $pageDelete($type, $a));
    $status("$label: the second delete", 200, $pageDelete($type, $b, 'mass', $files2));
    if ($gone) {
        $pdo->exec("DELETE FROM nfsGroups WHERE ngID=$gone");
    }
    $status("$label: purge the first", 200, $page('purge', 'remitems[]=' . $entry($type, $a)));
    $age();
    return [$b, $deleter()];
};
$states = static function () use ($pdo) {
    return $pdo->query("SELECT fdqState FROM fileDeleteQueue ORDER BY fdqID")->fetchAll(\PDO::FETCH_COLUMN);
};
foreach (
    [
        // label, type, path, the other path, its group, with files, why it is kept or ''
        ['images, both with files', 'image', 'u4pair', 'u4pair', 801, 1, 'still needs it.'],
        ['images, the other with no file delete', 'image', 'u4pair', 'u4pair', 801, 0, 'still needs it.'],
        ['images, another spelling', 'image', 'u4pair', '/U4Pair//', 801, 0, 'still needs it.'],
        ['images, a folder inside it', 'image', 'u4pair', 'u4pair/sub', 801, 0, 'still needs it.'],
        ['images, a group at the same place', 'image', 'u4pair', 'u4pair', 802, 0, 'still needs it.'],
        ['images, a longer name', 'image', 'u4pair', 'u4pair2', 801, 0, ''],
        // Nodes with two addresses can use one share (#4176).
        ['images, another place', 'image', 'u4pair', 'u4pair', 803, 0, 'has the image path u4pair.'],
        ['images, another place, both with files', 'image', 'u4pair', 'u4pair', 803, 1, 'has the image path u4pair.'],
        ['images, a folder around it, another place', 'image', 'u4pair/sub', 'u4pair', 803, 0, 'has the image path u4pair.'],
        ['images, no group row is the lowest group', 'image', 'u4pair', 'u4pair', 0, 0, 'has the image path u4pair.'],
        ['snapins, both with files', 'snapin', 'u4pair.exe', 'u4pair.exe', 801, 1, 'still needs it.'],
        ['snapins, the other with no file delete', 'snapin', 'u4pair.exe', 'U4pair.exe', 801, 0, 'still needs it.'],
        ['snapins, a group at the same place', 'snapin', 'u4pair.exe', 'u4pair.exe', 802, 0, 'still needs it.'],
        ['snapins, another place', 'snapin', 'u4pair.exe', 'U4pair.exe', 803, 0, 'names the file U4pair.exe.'],
        ['snapins, another place, both with files', 'snapin', 'u4pair.exe', 'u4pair.exe', 803, 1, 'names the file u4pair.exe.'],
        ['snapins, another name', 'snapin', 'u4pair.exe', 'sub/u4pair.exe', 803, 0, '']
    ] as list($label, $type, $path, $path2, $group2, $files2, $kept)
) {
    list($b, $run) = $pair($label, $type, $path, $path2, $group2, $files2);
    $file = '192.0.2.20 ' . ('image' === $type ? '/images/' : '/opt/fog/snapins/') . $path;
    if (!$kept) {
        $t->check("$label: the files go (" . json_encode($run) . ')', [$file] === $run['deleted'] && ['4'] === array_map('strval', $states()));
        $page('purge', 'remitems[]=' . $entry($type, $b));
        continue;
    }
    $t->check(
        "$label: the files stay, the row waits, and the log names the entry (" . json_encode($run) . ')',
        [] === $run['deleted'] && '1' === (string)$states()[0]
        && false !== strpos($run['log'], "u4-$type-$b (id $b) in Recently Deleted $kept")
    );
    $status("$label: purge the second", 200, $page('purge', 'remitems[]=' . $entry($type, $b)));
    $run = $deleter();
    $t->check(
        "$label: the last purge removes the files (" . json_encode($run['deleted']) . ' ' . json_encode($states()) . ')',
        in_array($file, $run['deleted'], true) && ['4'] === array_values(array_unique(array_map('strval', $states())))
    );
}
// One item on two machines, with its files. Its own entry holds both rows, and
// does not keep the files after the purge (#4176).
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled='1' WHERE ngmID=8203");
foreach (['image' => ['u4own', '/images/'], 'snapin' => ['u4own.exe', '/opt/fog/snapins/']] as $type => list($path, $root)) {
    $label = "$type on two machines";
    $pdo->exec('DELETE FROM fileDeleteQueue');
    $a = $add($type, $path, 801);
    $pdo->exec('image' === $type
        ? "INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES ($a,803,0)"
        : "INSERT INTO snapinGroupAssoc (sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES ($a,803,0)");
    $status("$label: the delete, with its files", 200, $pageDelete($type, $a));
    $age();
    $run = $deleter();
    $t->check(
        "$label: in Recently Deleted both rows are held (" . json_encode($run) . ')',
        [] === $run['deleted'] && ['1', '1'] === array_map('strval', $states())
    );
    $status("$label: purge", 200, $page('purge', 'remitems[]=' . $entry($type, $a)));
    $run = $deleter();
    sort($run['deleted']);
    $t->check(
        "$label: after the purge the files go on both (" . json_encode($run) . ')',
        ["192.0.2.20 $root$path", "192.0.2.21 $root$path"] === $run['deleted'] && ['4', '4'] === array_map('strval', $states())
    );
}
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled='0' WHERE ngmID=8203");
// Its only storage group is gone: a restore puts it on the lowest group.
$pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID=1 WHERE ngmID=8202');
list($b, $run) = $pair('images, its group is gone', 'image', 'u4pair', 'u4pair', 804, 0, 804);
$t->check('images, its group is gone: the lowest group counts (' . json_encode($run) . ')', [] === $run['deleted']);
// A restore of the other one: it is live again, so the row ends.
$status('the other image is restored', 200, $page('restore', 'remitems[]=' . $entry('image', $b)));
$run = $deleter();
$t->check(
    'the restored image keeps the files, and the row is done (' . json_encode($run) . ')',
    [] === $run['deleted'] && ['4'] === array_map('strval', $states())
);
$pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID=802 WHERE ngmID=8202');
// A copy that cannot be read: the files stay, and the row is tried again.
foreach (['image' => 'u4bad', 'snapin' => 'u4bad.exe'] as $type => $path) {
    $label = "$type, a copy that cannot be read";
    $pdo->exec('DELETE FROM fileDeleteQueue');
    $a = $add($type, $path, 801);
    $status("$label: the delete", 200, $pageDelete($type, $a));
    $pdo->exec("INSERT INTO deletedObjects (doType,doObjectID,doName,doSnapshot,doDeletedAt) VALUES ('$type',999,'u4-bad','{',NOW())");
    $status("$label: purge", 200, $page('purge', 'remitems[]=' . $entry($type, $a)));
    $age();
    $run = $deleter();
    $t->check(
        "$label: nothing is deleted, the row waits, and the log says why (" . json_encode($run) . ')',
        [] === $run['deleted'] && ['1'] === array_map('strval', $states()) && false !== strpos($run['log'], 'u4-bad')
    );
    $pdo->exec("DELETE FROM deletedObjects WHERE doName='u4-bad'");
    $t->check("$label: with the entry gone, the files go", 1 === count($deleter()['deleted']));
}

// The delete keeps the place of the files in columns (#3781): the path as the
// item's row has it, and the storage groups at the time of the delete.
$place = static function ($type, $id) use ($pdo) {
    return $pdo->query("SELECT doFilePath, doFileGroups FROM deletedObjects WHERE BINARY doType='$type' AND doObjectID=$id")
        ->fetch(\PDO::FETCH_NUM);
};
$nextID = 3000; // past the snapins of the fixtures
foreach (['image' => '/U4Place/', 'snapin' => 'U4place.exe'] as $type => $path) {
    foreach ([
        'the page' => static function ($id) use ($pageDelete, $type) {
            return $pageDelete($type, $id, 'mass', 0);
        },
        'the page of the item' => static function ($id) use ($pageDelete, $type) {
            return $pageDelete($type, $id, 'single', 0);
        },
        'the API' => static function ($id) use ($api, $type) {
            return $api($type, $id);
        }
    ] as $how => $remove) {
        $label = "$type, deleted by $how";
        $a = $add($type, $path, 801);
        $pdo->exec('image' === $type
            ? "INSERT INTO imageGroupAssoc (igaImageID,igaStorageGroupID,igaPrimary) VALUES ($a,802,0)"
            : "INSERT INTO snapinGroupAssoc (sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES ($a,802,0)");
        $status($label, 200, $remove($a));
        $got = $place($type, $a);
        $t->check("$label: the columns have the raw path and the groups (" . json_encode($got) . ')', [$path, '[801,802]'] === $got);
        // The rows of its groups are gone, and a group that goes later
        // changes nothing here.
        $pdo->exec("UPDATE nfsGroups SET ngID=899 WHERE ngID=802");
        $t->check("$label: a change of the groups does not change it", $got === $place($type, $a));
        $pdo->exec("UPDATE nfsGroups SET ngID=802 WHERE ngID=899");
    }
    $a = $add($type, $path, 0);
    $status("$type with no storage group: the delete", 200, $api($type, $a));
    $t->check("$type with no storage group: an empty list, not unknown", [$path, '[]'] === $place($type, $a));
}
$pdo->exec("INSERT INTO printers (pID,pAlias) VALUES (4781,'u4-printer')");
$status('a type that holds no files: the delete', 200, $api('printer', 4781));
$t->check('a type that holds no files: the place stays NULL', [null, null] === $place('printer', 4781));

// A restore lands after the first read of the live images and before the read
// of the entries: neither read has the image. The last live read finds it.
$keysRead = '/FROM `deletedObjects` WHERE `doType` = \? ORDER BY `doID`/';
$pdo->exec('DELETE FROM fileDeleteQueue');
$pdo->exec('DELETE FROM deletedObjects');
$a = $add('image', 'u4late', 801);
$b = $add('image', 'u4late', 801);
$status('restore during the check: the first delete, with its files', 200, $pageDelete('image', $a));
$status('restore during the check: the second delete', 200, $pageDelete('image', $b, 'mass', 0));
$status('restore during the check: purge the first', 200, $page('purge', 'remitems[]=' . $entry('image', $a)));
$b = $add('image', 'u4late-not-yet', 801);
$age();
$run = $deleter([
    'SNAP_RACE_MATCH' => $keysRead,
    'SNAP_RACE_SQL' => "UPDATE images, deletedObjects SET imagePath='u4late', doType='restored' WHERE imageID=$b AND doType='image'"
]);
$t->check(
    'restore during the check: the files stay, and the log names the live image (' . json_encode($run) . ')',
    [] === $run['deleted'] && false !== strpos($run['log'], "image u4-image-$b (id $b) still uses it.")
);
// An entry that arrives during the pass, with a lower id than one that the
// pass has read: the next check in the same pass finds it.
$pdo->exec('DELETE FROM fileDeleteQueue');
$pdo->exec('DELETE FROM deletedObjects');
foreach (['u4first', 'u4second'] as $path) {
    $a = $add('image', $path, 801);
    $status("a new entry in the pass, $path: the delete, with its files", 200, $pageDelete('image', $a));
    $status("a new entry in the pass, $path: purge", 200, $page('purge', 'remitems[]=' . $entry('image', $a)));
}
$b = $add('image', 'u4second', 801);
$status('a new entry in the pass: the late delete', 200, $pageDelete('image', $b, 'mass', 0));
$pdo->exec("UPDATE deletedObjects SET doType='not-yet' WHERE doObjectID=$b");
$a = $add('image', 'u4other', 801);
$status('a new entry in the pass: an entry with a higher id', 200, $pageDelete('image', $a, 'mass', 0));
$age();
$run = $deleter([
    'SNAP_RACE_MATCH' => $keysRead,
    'SNAP_RACE_SKIP' => '1',
    'SNAP_RACE_SQL' => "UPDATE deletedObjects SET doType='image' WHERE doType='not-yet'"
]);
$t->check(
    'a new entry in the pass: only the first path is deleted, and the log names the entry (' . json_encode($run) . ')',
    ['192.0.2.20 /images/u4first'] === $run['deleted']
    && false !== strpos($run['log'], "u4-image-$b (id $b) in Recently Deleted still needs it.")
);
$pdo->exec('DELETE FROM deletedObjects');
$pdo->exec('DELETE FROM fileDeleteQueue');

// --- Edge: an old row with an empty path -----------------------------------
// The list page used to queue a snapin with no file as an empty path. That
// row must not stop the pass: the row after it is still deleted.
$pdo->exec('DELETE FROM fileDeleteQueue WHERE fdqState IN (4,5)');
$pdo->exec("INSERT INTO fileDeleteQueue (fdqID,fdqPathName,fdqStorageGroupID,fdqCreateDate,fdqState,fdqPathType)"
    . " VALUES (99001,'',801,'2000-01-01 00:00:00',1,'Snapin'),(99002,'u4legacy',801,'2000-01-01 00:00:00',1,'Image')");
$run = $deleter();
$t->check(
    'deleter: an empty path is skipped and completed, and the next row is still deleted (' . json_encode($run['deleted']) . ')',
    in_array('192.0.2.20 /images/u4legacy', $run['deleted'], true)
    && 2 === $count('SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqID IN (99001,99002) AND fdqState=4')
);

// --- Who asks -------------------------------------------------------------
// Protected: still refused, before any write.
$status('image 902: a protected image is refused over REST', 409, $api('image', 902));
$r = $pageDelete('image', 902);
$t->check(
    'image 902: refused on the page too (' . $r['status'] . '); no entry and nothing queued',
    200 !== $r['status'] && 0 === $entry('image', 902) && [] === $queue('u4prot')
    && 1 === $count('SELECT COUNT(*) FROM images WHERE imageID=902')
);
$status('snapin 953: a protected snapin is refused over REST', 409, $api('snapin', 953));
$r = $pageDelete('snapin', 953);
$t->check(
    'snapin 953: refused on the page too (' . $r['status'] . '); no entry and nothing queued',
    200 !== $r['status'] && 0 === $entry('snapin', 953) && [] === $queue('u4prot.exe')
);
// An image shared by hosts in two sites. A caller bounded to site 10
// restores it: their host names it again, the other site's host does not.
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Caller site'),(20,'Other site')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (10,503),(20,504)');
$status('image 903: deleted with its files', 200, $pageDelete('image', 903));
$bounded = ['BIN_GRANTS' => 'image.view,image.create,image.delete,host.view'];
$r = $page('restore', 'remitems[]=' . $entry('image', 903), $bounded);
$status('image 903: a bounded caller restores it', 200, $r);
$t->check(
    'image 903: the host of the caller\'s site names it again; the other site\'s host is left and reported',
    1 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=503 AND hostImage=903')
    && 1 === $count('SELECT COUNT(*) FROM hosts WHERE hostID=504 AND hostImage IS NULL')
    && false !== strpos($r['body'], 'left as it is')
);
$t->check(
    'image 903: the bounded restore canceled the file delete',
    1 === count($queue('u4shared')) && 5 === (int)$queue('u4shared')[0]['fdqState']
);
// The same bounded caller deletes it, with its files. The restore above
// left host 504 (site 20) with no image, so no host outside the caller's
// sites uses image 903: the scope guard (#3340) lets it through, and the
// file delete is held like any other.
$r = $pageDelete('image', 903, 'mass', 1, $bounded);
$status('image 903: a bounded caller deletes it with its files', 200, $r);
$held903 = array_values(array_filter($queue('u4shared'), static function ($q) {
    return 1 === (int)$q['fdqState'];
}));
$t->check(
    'image 903: the bounded delete is in the bin, and its file delete is held by the entry',
    $entry('image', 903) > 0 && 1 === count($held903)
    && $entry('image', 903) === (int)$held903[0]['fdqHoldDoID']
);
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM siteHostMembers');
$pdo->exec('DELETE FROM sites');

// --- Fails closed ---------------------------------------------------------
$status('image 907: deleted with its files', 200, $pageDelete('image', 907));
$age();
$pdo->exec('RENAME TABLE deletedObjects TO deletedObjectsHidden');
$run = $deleter();
$pdo->exec('RENAME TABLE deletedObjectsHidden TO deletedObjects');
$t->check(
    'deleter: when the hold cannot be read, nothing is deleted and the log says why (' . json_encode($run) . ')',
    [] === $run['deleted'] && false !== strpos($run['log'], 'cannot read which items Recently Deleted holds')
    && 1 === $count("SELECT fdqState FROM fileDeleteQueue WHERE fdqPathName='u4blind'")
);
$pdo->exec('RENAME TABLE deletedObjects TO deletedObjectsHidden');
$keep = json_decode((string)$page('archivekeep')['body'], true);
$pdo->exec('RENAME TABLE deletedObjectsHidden TO deletedObjects');
$t->check('archive sweep: when the bin cannot be read, the keep list throws, so nothing is swept', isset($keep['error']));

// --- Two at once ----------------------------------------------------------
// The deleter runs while a delete commits: the row is held from the moment
// it exists.
$race = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php?node=image&sub=deletemulti', 'remitems[]=904&andFile=1',
        $pageHeaders('pagedelete', ['BIN_PAGE' => 'image', 'BIN_MODE' => 'mass', 'BIN_ID' => '904'])],
    ['POST', '/fog/management/index.php', '', $pageHeaders('deleter')]
]);
$run = json_decode((string)$race[1]['body'], true);
$t->check(
    'image 904 and the deleter at once: the delete lands, and no file goes (' . $race[0]['status'] . ' '
        . json_encode($run['deleted'] ?? null) . ')',
    200 === $race[0]['status'] && is_array($run) && [] === $run['deleted']
    && $entry('image', 904) > 0
    && 1 === $count("SELECT COUNT(*) FROM fileDeleteQueue WHERE fdqPathName='u4race' AND fdqHoldDoID IS NOT NULL")
);
// The deleter runs while the restore commits: the row is never deleted.
$age();
$race = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', 'remitems[]=' . $entry('image', 904), $pageHeaders('restore')],
    ['POST', '/fog/management/index.php', '', $pageHeaders('deleter')]
]);
$run = json_decode((string)$race[1]['body'], true);
$t->check(
    'image 904 restore and the deleter at once: the restore lands, no file goes, the row is canceled ('
        . $race[0]['status'] . ' ' . json_encode($run['deleted'] ?? null) . ')',
    200 === $race[0]['status'] && is_array($run) && [] === $run['deleted']
    && 1 === $count('SELECT COUNT(*) FROM images WHERE imageID=904')
    && 5 === $count("SELECT fdqState FROM fileDeleteQueue WHERE fdqPathName='u4race'")
);

// --- A folder that another image uses by now (#4461) -----------------------
// The restore works, and its notes name the folder. The page shows the notes
// as text, so the path is not HTML escaped.
$shareImage = static function ($id, $name, $path) use ($pdo) {
    $pdo->prepare('INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageProtect,imageOSID)'
        . ' VALUES (?,?,?,1,1,0,1)')->execute([$id, $name, $path]);
    $pdo->exec("INSERT INTO imageGroupAssoc (igaID,igaImageID,igaStorageGroupID,igaPrimary) VALUES ($id,$id,801,1)");
};
$shareID = 960;
foreach ([
    'the same folder' => ['u4dup', 'u4dup', true],
    'another spelling' => ['win', '/win/', true],
    'inside the folder of the other' => ['u4outer/sub', 'u4outer', true],
    'around the folder of the other' => ['u4around', 'u4around/sub', true],
    'a path with markup' => ["u4<b>&'x", "u4<b>&'x", true],
    'no other image, one with a longer name' => ['u4alone', 'u4alone2', false]
] as $label => list($path, $otherPath, $isShared)) {
    $id = ++$shareID;
    $other = ++$shareID;
    $shareImage($id, "u4-back-$id", $path);
    $status("shared folder, $label: delete", 200, $pageDelete('image', $id, 'mass', 0));
    $shareImage($other, "u4-other-$other", $otherPath);
    $r = $page('restore', 'remitems[]=' . $entry('image', $id));
    $status("shared folder, $label: the restore works", 200, $r);
    $t->check(
        "shared folder, $label: the image is back",
        1 === $count('SELECT COUNT(*) FROM images WHERE imageID=' . $id) && 0 === $entry('image', $id)
    );
    $notes = (array)(json_decode((string)$r['body'], true)['skipped'] ?? []);
    $note = 'Another image also uses the folder ' . $path . ', or a folder inside it or around it. '
        . 'A capture of one of the two images can replace the files of the other, or FOG refuses the capture. '
        . 'Change the path of one of the two images.';
    $t->check(
        "shared folder, $label: " . ($isShared ? 'the notes name the folder' : 'no note') . ' (' . json_encode($notes) . ')',
        $isShared
            ? in_array($note, $notes, true)
            : [] === preg_grep('/Another image also uses/', $notes)
    );
    $t->check("shared folder, $label: the other image is not named", false === strpos($r['body'], "u4-other-$other"));
}

$t->finish();
