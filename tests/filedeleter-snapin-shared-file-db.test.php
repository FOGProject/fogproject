<?php
/**
 * FOGFileDeleter keeps a snapin file that another snapin still names (#2949),
 * and an image folder that another image still uses.
 *
 * Deleting a snapin "with its file" queues the file in every group of the
 * snapin. FOGFileDeleter deleted it on each node without asking whether
 * another snapin names a file of the same name there. This drives the real
 * FOGFileDeleter loop (its private _commonOutput()) against a scratch
 * database, with only the SSH layer stubbed, and asserts:
 *
 *  - the node whose group another snapin names the file on gets no delete
 *    call, and the log says why;
 *  - no other node gets it either: two nodes with different addresses can use
 *    one share (#4176);
 *  - a file that no other snapin names goes, on every node;
 *  - the queue row is completed either way;
 *  - a failed check (the association table is gone) refuses the delete,
 *    logs it, and keeps the row queued;
 *  - an image item asks about images, never about snapins;
 *  - an image item stays on every node when another image has its path or one
 *    in it, for the nodes can use one share (#4176): (f) to (i);
 *  - an image folder stays when another record of the machine has an image path
 *    in it or around it that needs it (#3882): (j) to (m).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/filedeleter-snapin-shared-file-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP filedeleter snapin shared file DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
$pdo = efdBoot('filedeleter');
$t = new FogChecks();

/**
 * The SSH stub: every node connects and has the file, and a delete is
 * recorded with the host it went to.
 */
class FdSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    public $deleted = [];
    public function connect($a = '', $port = 22)
    {
        return true;
    }
    public function listDir($path)
    {
        return [];
    }
    public function sftp_lstat($path)
    {
        // Every path is an empty folder.
        return ['mode' => 0040775];
    }
    // Every node has its .mntcheck (#3682).
    public function sftp_stat($path)
    {
        return ['mode' => 0100775];
    }
    public function isGone($path)
    {
        return false;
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

$log = tempnam(sys_get_temp_dir(), 'fdlog');
$ssh = new FdSsh();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 0);
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FILEDELETEQUEUEGLOBALENABLED', '1')"
);

/**
 * Seed groups 1 and 2 (one node each, own address and snapin path) and a
 * queued row for each group, plus snapin 7 on group 2 naming the file.
 *
 * @param \PDO   $pdo      the connection
 * @param string $type     Snapin or Image
 * @param bool   $other    whether snapin 7 exists
 *
 * @return void
 */
function fdSeed(\PDO $pdo, $type, $other)
{
    foreach (['snapins', 'snapinGroupAssoc', 'nfsGroups', 'nfsGroupMembers', 'fileDeleteQueue'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([1 => '10.9.0.1', 2 => '10.9.0.2'] as $group => $ip) {
        $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($group, 'g$group')");
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
            . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES ('
            . "'n$group', $group, '/', '/images', '/opt/fog/snapins', '1', '$ip', 'u', 'p')"
        );
        $pdo->exec(
            'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
            . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES ('
            . "'f.exe', $group, '2000-01-01 00:00:00', 'tester', 1, '$type')"
        );
    }
    if ($other) {
        $pdo->exec(
            'INSERT INTO `snapins` (`sID`, `sName`, `sDesc`, `sFilePath`, `sArgs`, `sReboot`, `sRunWith`,'
            . ' `sRunWithArgs`, `snapinProtect`, `sEnabled`, `sReplicate`, `sShutdown`, `sHideLog`,'
            . ' `sTimeout`, `sPackType`, `sHash`, `sSize`, `sReturnCodes`, `sRerunLimit`,'
            . " `sBeforeSoftware`, `sOS`) VALUES (7, 'keeper', '', 'f.exe', '', '0', '/bin/bash', '',"
            . " 0, 1, 1, 0, 0, 30, 0, 'h', 1, '0=success', 3, 0, 'windows')"
        );
        $pdo->exec(
            'INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (7, 2, 1)'
        );
    }
}

/**
 * Run one pass of the real deleter loop.
 *
 * @param FdSsh  $ssh the SSH stub
 * @param string $log the log path
 *
 * @return array [delete calls, log text]
 */
function fdRun(FdSsh $ssh, $log)
{
    $ssh->deleted = [];
    file_put_contents($log, '');
    $svc = (new \ReflectionClass(\FOG\Service\FileDeleter::class))->newInstanceWithoutConstructor();
    $m = new \ReflectionMethod($svc, '_commonOutput');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    $m->invoke($svc);
    return [$ssh->deleted, (string)file_get_contents($log)];
}

// (a) snapin 7 names f.exe on group 2: node 2 keeps it, and so does node 1,
// because the two nodes can use one share (#4176).
fdSeed($pdo, 'Snapin', true);
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(a) no node gets the delete (' . json_encode($deleted) . ')', [] === $deleted);
$t->check(
    '(a) the log names the file, node and snapin',
    false !== strpos($text, 'Not deleting snapin file f.exe on n2: snapin keeper (id 7) still names it.')
);
$states = $pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('(a) both queue rows are completed', ['4', '4'] === array_map('strval', $states));
$t->check(
    "(a) the log of node 1 names the full path, the snapin and the check to make ($text)",
    false !== strpos($text, 'Not deleting snapin file /opt/fog/snapins/f.exe on n1: snapin keeper (id 7) names the file f.exe.')
        && false !== strpos($text, 'Before you delete the file by hand, check that the storage nodes of that snapin do not use the same folder.')
);
// The same file in another spelling, and one that is not the same.
foreach (['F.EXE' => 0, './/f.exe' => 0, 'g.exe' => 2, 'f.exe.bak' => 2, 'sub/f.exe' => 2] as $file => $gone) {
    fdSeed($pdo, 'Snapin', true);
    $pdo->prepare('UPDATE `snapins` SET `sFilePath` = ?')->execute([$file]);
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check("(a) snapin 7 names $file: $gone nodes get the delete (" . json_encode($deleted) . ')', $gone === count($deleted));
}
// The file of snapin 7 changed from f.exe to new.exe, on both groups: the old
// one goes, on every node of a group too.
fdSeed($pdo, 'Snapin', true);
$pdo->exec("UPDATE `snapins` SET `sFilePath` = 'new.exe'");
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (7, 1, 0)');
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
    . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`)'
    . " VALUES ('n3', 2, '/', '/images', '/opt/fog/snapins', '1', '10.9.0.3', 'u', 'p')"
);
list($deleted, $text) = fdRun($ssh, $log);
sort($deleted);
$t->check(
    '(a) the snapin has another file now: the old one goes on every node (' . json_encode($deleted) . ')',
    ['10.9.0.1 /opt/fog/snapins/f.exe', '10.9.0.2 /opt/fog/snapins/f.exe', '10.9.0.3 /opt/fog/snapins/f.exe'] === $deleted
);

// It comes back from Recently Deleted during the check of node 1: after the
// live snapins were read, and before the entries.
foreach ([0, 1] as $read) {
    fdSeed($pdo, 'Snapin', false);
    $pdo->exec('DELETE FROM `fileDeleteQueue` WHERE `fdqStorageGroupID` = 2');
    BinReadStatement::arm($pdo, $read, static function () use ($pdo) {
        $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (7, 'keeper', 'f.exe')");
        $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (7, 2, 1)');
    });
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check(
        "(a) a restore before read $read of Recently Deleted: the file stays (" . json_encode($deleted) . ')',
        BinReadStatement::disarm() && [] === $deleted && false !== strpos($text, 'snapin keeper (id 7) names the file f.exe.')
    );
}

// (b) no other snapin: both nodes delete.
fdSeed($pdo, 'Snapin', false);
list($deleted, $text) = fdRun($ssh, $log);
sort($deleted);
$t->check(
    '(b) no other snapin: both nodes get the delete',
    ['10.9.0.1 /opt/fog/snapins/f.exe', '10.9.0.2 /opt/fog/snapins/f.exe'] === $deleted
);
$t->check('(b) nothing is logged as kept', false === strpos($text, 'Not deleting'));

// (c) a failed check refuses every delete, and logs it.
fdSeed($pdo, 'Snapin', true);
$pdo->exec('DROP TABLE `snapinGroupAssoc`');
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(c) a failed check deletes nothing', [] === $deleted);
$states = $pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('(c) both queue rows are tried again', ['1', '1'] === array_map('strval', $states));
$t->check(
    '(c) the log says the check failed',
    false !== strpos($text, 'Not deleting snapin file f.exe on n1: could not check whether another snapin names it:')
);
$pdo->exec(
    'CREATE TABLE `snapinGroupAssoc` (`sgaID` int(11) NOT NULL AUTO_INCREMENT, `sgaSnapinID` int(11) NOT NULL,'
    . ' `sgaStorageGroupID` int(11) NOT NULL, `sgaPrimary` tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (`sgaID`))'
);

// (d) an image item does not ask about snapins: one of that name is no reason.
fdSeed($pdo, 'Image', true);
list($deleted, $text) = fdRun($ssh, $log);
sort($deleted);
$t->check(
    '(d) an image item deletes on both nodes',
    ['10.9.0.1 /images/f.exe', '10.9.0.2 /images/f.exe'] === $deleted
);
$t->check('(d) an image item logs no snapin refusal', false === strpos($text, 'Not deleting'));

// (e) the real delete flow: the delete queues the snapin's own file and
// removes its row; a purge from Recently Deleted then releases the queue
// row (#3158), which leaves it unheld, as written here. The deleter must
// then delete the file: the deleted snapin is not "another" snapin.
fdSeed($pdo, 'Snapin', true);
$pdo->exec('DELETE FROM `fileDeleteQueue`');
$pdo->exec(
    'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
    . " `fdqCreateBy`, `fdqState`, `fdqPathType`, `fdqHoldDoID`) VALUES ('f.exe', 2, NOW(), 'tester', 1, 'Snapin', NULL)"
);
(new \FOG\Items\Snapin(7))->destroy();
// The purge. While the entry is there, it needs the file.
$pdo->exec('DELETE FROM `deletedObjects`');
// The deleter waits FILEDELETEQUEUESLEEPTIME (6 hours) on a new row: age it.
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqCreateDate` = '2000-01-01 00:00:00'");
$t->check(
    '(e) the deleted snapin row is gone before the deleter runs',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `snapins` WHERE `sID` = 7')->fetchColumn()
);
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(e) its own file is deleted on its group', ['10.9.0.2 /opt/fog/snapins/f.exe'] === $deleted);
$t->check('(e) nothing is logged as kept', false === strpos($text, 'Not deleting'));

/**
 * fdSeed() for an image item, plus image 7 on group 2.
 *
 * @param \PDO   $pdo  the connection
 * @param string $path the path of image 7
 *
 * @return void
 */
function fdSeedImage(\PDO $pdo, $path)
{
    fdSeed($pdo, 'Image', false);
    $pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathName` = 'win11'");
    $pdo->exec('DELETE FROM `images`');
    $pdo->exec('DELETE FROM `imageGroupAssoc`');
    $pdo->prepare("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (7, 'keeper', ?)")->execute([$path]);
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (7, 2, 1)');
}
$pdo->exec("SET SESSION sql_mode = ''");
$both = ['10.9.0.1 /images/win11', '10.9.0.2 /images/win11'];

// (f) image 7 uses the folder on group 2, also in another spelling that a disk
// can take for the same one, or has its own folder in it: node 2 keeps it, and
// so does node 1, because the two nodes can use one share (#4176).
foreach (['win11', '/win11/', '//win11', './win11', 'WIN11', 'win11/office', 'win11//office', 'win11/./office'] as $path) {
    fdSeedImage($pdo, $path);
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check("(f) $path: no node gets the delete", [] === $deleted);
    $t->check(
        "(f) $path: the log names the folder, node and image",
        false !== strpos($text, 'Not deleting image folder win11 on n2: image keeper (id 7) still uses it.')
            && false !== strpos($text, "Not deleting image folder /images/win11 on n1: image keeper (id 7) has the image path $path.")
    );
    $states = $pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchAll(\PDO::FETCH_COLUMN);
    $t->check("(f) $path: both queue rows are completed", ['4', '4'] === array_map('strval', $states));
}
// Group 1's node is the same place as group 2's: neither deletes.
fdSeedImage($pdo, 'win11');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.2', `ngmFTPPath` = '/images/' WHERE `ngmGroupID` = 1");
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(f) two groups on one node: nothing is deleted', [] === $deleted);
fdSeedImage($pdo, 'win11');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.2', `ngmFTPPath` = '/data//images' WHERE `ngmGroupID` = 1");
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/data/images' WHERE `ngmGroupID` = 2");
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(f) the same with a doubled slash in one node path', [] === $deleted);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/images' WHERE `ngmGroupID` = 2");

// (g) an image with another folder, or a name that only starts the same.
foreach (['win10', 'win11x', 'office/win11'] as $path) {
    fdSeedImage($pdo, $path);
    list($deleted, $text) = fdRun($ssh, $log);
    sort($deleted);
    $t->check("(g) $path: both nodes get the delete", $both === $deleted && false === strpos($text, 'Not deleting'));
}

// (j) the copy a capture kept beside an image (#3494), with no image ID in its
// name: it goes with a deleted image, and stays on every node when an image has
// that path (a new one, say): it can be the only old copy of that image.
foreach (['win11.movetmp', 'win11.movetmp.drop'] as $kept) {
    foreach (['win11' => [], 'win10' => ["10.9.0.1 /images/$kept", "10.9.0.2 /images/$kept"]] as $path => $want) {
        fdSeedImage($pdo, $path);
        $pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathName` = '$kept'");
        list($deleted, $text) = fdRun($ssh, $log);
        sort($deleted);
        $t->check("(j) image 7 at $path: $kept goes where no image uses win11", $want === $deleted);
    }
}

/**
 * Two storage node records and their image paths (#3882). Node n1 of group 1
 * has the queued delete. Node n2 of group 2 has image 7.
 *
 * @param \PDO  $pdo  the connection
 * @param array $case what differs from the case of the issue
 *
 * @return void
 */
function fdSeedStores(\PDO $pdo, array $case)
{
    $case += [
        'queued' => 'branch/win', 'on' => '10.9.0.1', 'root' => '/images',
        'host' => '10.9.0.1', 'store' => '/images/branch', 'path' => '/', 'image' => 'win', 'enabled' => '1', 'extra' => []
    ];
    // More addresses of a node, by its group.
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $extra = $pdo->prepare(
        'INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`)'
        . ' SELECT `ngmID`, ?, 4 FROM `nfsGroupMembers` WHERE `ngmGroupID` = ?'
    );
    fdSeedImage($pdo, $case['image']);
    $pdo->exec('DELETE FROM `fileDeleteQueue` WHERE `fdqStorageGroupID` = 2');
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqPathName` = ?')->execute([$case['queued']]);
    $node = $pdo->prepare(
        'UPDATE `nfsGroupMembers` SET `ngmHostname` = ?, `ngmFTPPath` = ?, `ngmRootPath` = ?, `ngmIsEnabled` = ?'
        . ' WHERE `ngmGroupID` = ?'
    );
    $node->execute([$case['on'], $case['root'], $case['root'], '1', 1]);
    $node->execute([$case['host'], $case['store'], $case['path'], $case['enabled'], 2]);
    foreach ($case['extra'] as $group => $address) {
        $extra->execute([$address, $group]);
    }
}
/**
 * @param \PDO $pdo the connection
 *
 * @return string the state of the one queue row
 */
function fdState(\PDO $pdo)
{
    return (string)$pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchColumn();
}
$image = ': image keeper (id 7) still uses it.';
$store = ': it holds the image store ';

// (j) the folder is in the store of another record of the machine, or it holds
// that store: nothing is deleted.
foreach ([
    'the folder of an image of a store in this one' => [[], $image],
    'an image has its folder in it' => [['image' => 'win/office'], $image],
    'the folder is the store' => [['queued' => 'branch'], $store],
    'the folder holds the store' => [['queued' => 'branch', 'store' => '/images/branch/deep'], $store],
    'the other store is around this one' => [
        ['queued' => 'win', 'root' => '/images/branch', 'store' => '/images', 'image' => 'branch/win'], $image
    ],
    'the other store is "/"' => [['store' => '/', 'image' => 'images/branch/win'], $image],
    'another spelling of the paths' => [['store' => '//Images/Branch/', 'image' => '/WIN/'], $image],
    'only the image path of the other record is in this store' => [['store' => '/images', 'path' => '/images/branch'], $image],
    'the folder is the image path of the other record only' => [
        ['store' => '/images', 'path' => '/images/branch', 'queued' => 'branch'], $store
    ],
    'one name that does not resolve' => [['on' => 'node.invalid', 'host' => 'NODE.invalid'], $image],
    'a disabled record' => [['enabled' => '0'], $image],
    'a disabled record, the folder is the store' => [['enabled' => '0', 'queued' => 'branch'], $store],
    'an address, and a name in the other record' => [['on' => '127.0.0.1', 'host' => 'localhost'], $image],
    'a name, and an address in the other record' => [['on' => 'LocalHost', 'host' => '127.0.0.1'], $image],
    'a name of this server that resolves to loopback' => [['on' => '127.0.0.2', 'host' => 'localhost'], $image],
    'two addresses of this server' => [['on' => '127.0.0.2', 'host' => '127.0.0.3', 'queued' => 'branch'], $store],
    'two spellings of an IPv6 address' => [['on' => 'fd00::1', 'host' => '[FD00:0:0::1]'], $image],
    'an IPv4-mapped address' => [['host' => '::ffff:10.9.0.1'], $image],
    'an extra address of the other record' => [['host' => '10.9.0.7', 'extra' => [2 => '10.9.0.1']], $image],
    'an extra address of this record' => [['host' => '10.9.0.7', 'extra' => [1 => '10.9.0.7'], 'queued' => 'branch'], $store],
    'the copy that a capture put beside the image' => [['queued' => 'branch/win.movetmp'], $image]
] as $what => list($case, $why)) {
    fdSeedStores($pdo, $case);
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check("(j) $what: nothing is deleted (" . json_encode($deleted) . ')', [] === $deleted);
    $t->check("(j) $what: the log says why", false !== strpos($text, " on n1$why"));
    // A store in the folder can go, so that row is tried again.
    $t->check("(j) $what: the row", ($why === $store ? '1' : '4') === fdState($pdo));
}

// (k) nobody else uses the folder: it goes.
foreach ([
    'two records with one image path' => ['queued' => 'win', 'store' => '/images', 'image' => 'win10'],
    'a store in this one that has another image' => ['image' => 'win10'],
    'a store that only starts the same as the folder' => ['queued' => 'win', 'store' => '/images/wi', 'image' => 'n'],
    'a folder that only starts the same as the store' => ['queued' => 'win', 'store' => '/images/win2', 'image' => 'win10'],
    'the store is on another machine' => ['host' => '10.9.0.2'],
    'the folder is a store of another machine' => ['host' => '10.9.0.2', 'queued' => 'branch'],
    'this server and another machine' => ['on' => '127.0.0.2', 'host' => '10.9.0.2', 'queued' => 'branch'],
    'IPv4 against IPv6 with an extra IPv4 address' => ['host' => 'fd00::1', 'extra' => [2 => '10.9.0.8']],
    'extra addresses of two machines' =>['host' => '10.9.0.2', 'extra' => [1 => '10.9.0.7', 2 => '10.9.0.8']],
    'a name that does not resolve, with another image' => ['host' => 'node.invalid', 'image' => 'win10']
] as $what => $case) {
    fdSeedStores($pdo, $case);
    list($deleted, $text) = fdRun($ssh, $log);
    $want = [($case['on'] ?? '10.9.0.1') . ' /images/' . ($case['queued'] ?? 'branch/win')];
    $t->check("(k) $what: the folder is deleted (" . json_encode($deleted) . " $text)", $want === $deleted);
    $t->check("(k) $what: the row is done", '4' === fdState($pdo));
}
// One machine has two stores, each with a folder win. The paths of the images
// are the same, so the folder stays (#4176). The log must fit one disk too.
fdSeedStores($pdo, ['queued' => 'win', 'store' => '/images/win2']);
list($deleted, $text) = fdRun($ssh, $log);
$t->check(
    "(k) one machine, two stores, one image path: the folder stays, and the row is done ($text)",
    [] === $deleted && '4' === fdState($pdo)
        && false !== strpos($text, 'Not deleting image folder /images/win on n1: image keeper (id 7) has the image path win.')
        && false !== strpos($text, 'check that the storage nodes of that image do not use the same folder.')
);
// The same for a snapin file.
fdSeed($pdo, 'Snapin', true);
$pdo->exec('DELETE FROM `fileDeleteQueue` WHERE `fdqStorageGroupID` = 2');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.1', `ngmSnapinPath` = '/opt/fog/snapins/two' WHERE `ngmGroupID` = 2");
list($deleted, $text) = fdRun($ssh, $log);
$t->check(
    "(k) one machine, two snapin folders, one file name: the file stays, and the row is done ($text)",
    [] === $deleted && '4' === fdState($pdo)
        && false !== strpos($text, 'Not deleting snapin file /opt/fog/snapins/f.exe on n1: snapin keeper (id 7) names the file f.exe.')
);
// Group 2 is on this machine with /images, and on another one with the store.
fdSeedStores($pdo, ['host' => '10.9.0.2']);
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
    . " VALUES ('n3', 2, '/images', '1', '10.9.0.1')"
);
list($deleted, $text) = fdRun($ssh, $log);
$t->check("(k) each record goes with its own path ($text)", ['10.9.0.1 /images/branch/win'] === $deleted);

// (l) FOG cannot tell whether the other record is this machine: nothing is
// deleted, and the row is tried again. A lookup that fails for one address
// family only looks like the case of IPv4 against IPv6.
foreach ([
    'IPv4 against IPv6' => ['host' => 'fd00::1'],
    'a name that does not resolve, with an extra address' => ['host' => 'node.invalid', 'extra' => [2 => '10.9.0.7']],
    'a name that does not resolve' => ['host' => 'node.invalid'],
    'a name that does not resolve, the folder is the store' => ['host' => 'node.invalid', 'queued' => 'branch']
] as $what => $case) {
    fdSeedStores($pdo, $case);
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check("(l) $what: nothing is deleted", [] === $deleted);
    $t->check("(l) $what: the row stays queued", '1' === fdState($pdo));
    $t->check(
        "(l) $what: the log names the record and both addresses",
        false !== strpos(
            $text,
            "uses it: FOG cannot tell whether 10.9.0.1 and {$case['host']} (storage node n2) are one machine"
        )
    );
}
// A third record is this machine for sure: no need to try again.
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
    . " VALUES ('n3', 2, '/images/branch', '1', '10.9.0.1')"
);
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(l) another record answers it: nothing is deleted, and the log says who', [] === $deleted && false !== strpos($text, 'storage node n3'));

// (m) a failed read in the case of the issue: nothing goes, and the row waits.
foreach ([
    'images' => [],
    'imageGroupAssoc' => [],
    'nodeAddresses' => ['on' => '127.0.0.1', 'host' => 'localhost']
] as $table => $case) {
    fdSeedStores($pdo, $case);
    $pdo->exec("RENAME TABLE `$table` TO `away`");
    list($deleted, $text) = fdRun($ssh, $log);
    $pdo->exec("RENAME TABLE `away` TO `$table`");
    $t->check("(m) $table cannot be read: nothing is deleted, and the row stays queued", [] === $deleted && '1' === fdState($pdo));
    list($deleted, $text) = fdRun($ssh, $log);
    $t->check("(m) $table can be read again: the folder of image 7 stays", [] === $deleted && '4' === fdState($pdo));
}

// (h) a failed check refuses every delete, and logs it.
fdSeedImage($pdo, 'win11');
$pdo->exec('DROP TABLE `imageGroupAssoc`');
list($deleted, $text) = fdRun($ssh, $log);
$t->check('(h) a failed check deletes nothing', [] === $deleted);
$t->check(
    '(h) the log says the check failed',
    false !== strpos($text, 'Not deleting image folder win11 on n1: could not check whether another image uses it:')
);

// (i) one pass reads the copy of each entry once: a copy that breaks after the
// first read stops a new pass, not this one.
$pdo->exec('DELETE FROM `deletedObjects`');
$pdo->exec("INSERT INTO `deletedObjects` (`doType`, `doObjectID`, `doName`, `doSnapshot`, `doDeletedAt`) VALUES ('image', 8,"
    . " 'binned', '{\"root\":{\"row\":{\"imagePath\":\"win11\"}},\"tables\":{\"imageGroupAssoc\":[{\"igaStorageGroupID\":1}]}}', NOW())");
$read = [];
$needs = static function ($path, array &$read) {
    return \FOG\Items\RecycleBin::itemNeedingAt('image', $path, 1, '10.9.0.1', '/images', $read);
};
$t->check('(i) the entry needs its folder', ['id' => 8, 'name' => 'binned'] === $needs('win11', $read));
foreach (['win11.movetmp' => true, 'win11.movetmp.drop' => true, 'win7.movetmp.img8.gen2.drop' => true, 'win11.movetmp.img9.gen2' => false, 'win11.movetmp.older' => false, 'win1.movetmp' => false] as $kept => $want) {
    $t->check(
        "(i) the entry needs $kept, a copy a capture kept beside its image: " . ($want ? 'yes' : 'no'),
        $want === (null !== $needs($kept, $read))
    );
}
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{'");
try {
    $t->check('(i) the same pass does not read the copy again', null === $needs('other', $read) && null !== $needs('win11', $read));
} catch (\RuntimeException $e) {
    $t->check('(i) the same pass does not read the copy again: ' . $e->getMessage(), false);
}
$new = [];
try {
    $needs('other', $new);
    $t->check('(i) a new pass reads it', false);
} catch (\RuntimeException $e) {
    $t->check('(i) a new pass reads it', false !== strpos($e->getMessage(), 'binned'));
}
$pdo->exec('DELETE FROM `deletedObjects`');
$t->check('(i) an entry that is gone needs nothing', null === $needs('other', $read) && [] === $read['image']);

$t->finish();
