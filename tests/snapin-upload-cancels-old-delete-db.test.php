<?php
/**
 * A new snapin upload is not removed by an older queued delete.
 *
 * Deleting a snapin with its files queues a fileDeleteQueue row that
 * FOGFileDeleter runs hours later. POST uploadsnapinfiles makes no snapin
 * row, so nothing told the worker that the name was in use again, and it
 * deleted the new file.
 *
 * FileDeleteQueueManager::releaseSnapinFiles() cancels the queued rows of the
 * file in every storage group (#4177), and refuses while one is in progress at
 * that place. It runs here
 * against real tables. The upload route runs through the real router in a
 * php-cgi child (tests/lib/api-write-safety-db.php), where a stand-in for
 * the SSH connection records what the queue row said at each node call.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN=... php tests/snapin-upload-cancels-old-delete-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The SSH and SFTP connection to the storage node. A file of the final name
 * is there, so the upload moves it aside. Each call is logged with the state
 * of queue row 1 at that moment.
 */
class RelFakeSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    private $log;

    public function __construct($log)
    {
        $this->log = $log;
    }

    private function note($call)
    {
        $state = wsafePdo((string)getenv('SNAP_REAL_DB'))
            ->query('SELECT `fdqState` FROM `fileDeleteQueue` WHERE `fdqID` = 1')
            ->fetchColumn();
        file_put_contents($this->log, $call . ' ' . (int)$state . "\n", FILE_APPEND);

        return true;
    }

    public function connect($a = '', $port = 22)
    {
        return true;
    }

    public function sftp()
    {
        return $this;
    }

    public function exists($path)
    {
        return true;
    }

    public function isFolder($path)
    {
        return false;
    }

    public function put($src, $dest)
    {
        return $this->note('put');
    }

    public function sftp_rename($from, $to)
    {
        return $this->note('rename');
    }

    public function unlinkFile($path)
    {
        return $this->note('unlink');
    }

    public function disconnect()
    {
        return true;
    }
}

/**
 * The probe that asks whether the storage node answers. It always does.
 */
class RelFakeUrlRequests
{
    public function isAvailable($ip, $timeout = 1, $port = 80)
    {
        return [true];
    }
}

/**
 * Called by apiRouteChild() before the request runs.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $log = (string)getenv('SNAP_SSH_LOG');
    if ('' === $log) {
        return;
    }
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new RelFakeUrlRequests());
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new RelFakeSsh($log));
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin upload cancels old delete DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$t = new FogChecks();
// wsafeSetup() also boots FOG in this process (portableCreate()).
$db = wsafeSetup();
$pdo = efdConnect($db);
// The bound connection can run one statement just before a chosen one, which
// stands in for the worker taking a row between the look and the UPDATE.
putenv('SNAP_RACE_MATCH=/^UPDATE `fileDeleteQueue`/');
putenv('SNAP_RACE_SKIP=0');
putenv('SNAP_RACE_SQL=UPDATE `fileDeleteQueue` SET `fdqState` = 3 WHERE `fdqID` = 90');
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
efdBind(
    new ApiRouteSlowPdo(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $db,
        $user,
        $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    ),
    $db
);

const REL_IP = '127.0.0.1';
const REL_PATH = '/opt/fog/snapin';

// Group 1 is the upload's. 2 is at the same address and snapin path, 3 at
// another address, 4 at the same address with another path.
foreach ([1 => [REL_IP, REL_PATH], 2 => [REL_IP, 'opt/fog/snapin/'], 3 => ['10.9.0.3', REL_PATH], 4 => [REL_IP, '/srv/other']] as $group => $node) {
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($group, 'g$group')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
        . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES ('
        . "'n$group', '1', $group, '/images', '/images', " . $pdo->quote($node[1]) . ", '1', "
        . $pdo->quote($node[0]) . ", 'u', 'p')"
    );
}

/**
 * Empty the queue, then add rows.
 *
 * @param \PDO  $pdo  the connection
 * @param array $rows id => [path, pathtype, group, state]
 *
 * @return void
 */
function relSeed(\PDO $pdo, array $rows)
{
    $pdo->exec('DELETE FROM `fileDeleteQueue`');
    $insert = $pdo->prepare(
        'INSERT INTO `fileDeleteQueue` (`fdqID`, `fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`)'
        . ' VALUES (?, ?, ?, ?, ?)'
    );
    foreach ($rows as $id => $row) {
        $insert->execute(array_merge([$id], $row));
    }
}

/**
 * The state of every row.
 *
 * @param \PDO $pdo the connection
 *
 * @return array id => state
 */
function relStates(\PDO $pdo)
{
    $states = [];
    foreach ($pdo->query('SELECT `fdqID`, `fdqState` FROM `fileDeleteQueue` ORDER BY `fdqID`') as $row) {
        $states[(int)$row['fdqID']] = (int)$row['fdqState'];
    }

    return $states;
}

$release = static function ($file = 'app.msi') {
    $places = \FOG\Util\StoragePaths::snapinPlaces(
        (object)['id' => 1, 'name' => 'n', 'ip' => REL_IP, 'storagegroupID' => 1, 'ftppath' => '', 'snapinpath' => REL_PATH]
    );

    return null === (new \FOG\Managers\FileDeleteQueueManager())->releaseSnapinFiles((array)$file, array_column($places, 0));
};

// (a) the worker takes a row between the first look and the UPDATE.
relSeed($pdo, [90 => ['app.msi', 'Snapin', 1, 1]]);
$t->check('(a) a row taken after the first look: false', false === $release());
$t->check('(a) and that row stays in progress, not canceled', [90 => 3] === relStates($pdo));

// (b) queued rows of this file, of every queued state and spelling.
relSeed($pdo, [
    1 => ['app.msi', 'Snapin', 1, 1],
    2 => ['/app.msi', 'snapin', 1, 0],
    3 => ['//app.msi', 'SNAPIN', 1, 2],
]);
$t->check('(b) queued rows: true', true === $release());
$t->check('(b) every queued row is canceled', [1 => 5, 2 => 5, 3 => 5] === relStates($pdo));
$t->check(
    '(b) each has a completed time',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqCompletedDate` IS NULL')->fetchColumn()
);

// (c) in progress: refused, and the queued row beside it is unchanged.
relSeed($pdo, [1 => ['app.msi', 'Snapin', 1, 1], 2 => ['app.msi', 'Snapin', 1, 3]]);
$t->check('(c) a row in progress: false', false === $release());
$t->check('(c) nothing changes', [1 => 1, 2 => 3] === relStates($pdo));

// (c2) the worker takes a row only while it is open, so a cancel stays.
$claim = static function ($id) {
    return (new \FOG\Managers\FileDeleteQueueManager())->claim($id);
};
relSeed($pdo, [
    1 => ['a.msi', 'Snapin', 1, 1],
    2 => ['b.msi', 'Snapin', 1, 3],
    3 => ['c.msi', 'Snapin', 1, 5],
    4 => ['d.msi', 'Snapin', 1, 4],
]);
$t->check('(c2) a queued row is taken', true === $claim(1));
$t->check('(c2) a row in progress is not taken', false === $claim(2));
$t->check('(c2) a canceled row is not taken', false === $claim(3));
$t->check('(c2) a completed row is not taken', false === $claim(4));
$t->check('(c2) a row that is gone is not taken', false === $claim(99));
$t->check('(c2) only the queued row changes', [1 => 3, 2 => 3, 3 => 5, 4 => 4] === relStates($pdo));
$worker = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/FileDeleter.php');
$t->check(
    '(c2) the worker takes a row with claim(), and does not save the state itself',
    1 === substr_count($worker, '->claim((int)$filedelete->id)')
    && 0 === preg_match('/getProgressState\(\)\)\s*->save\(\)/', $worker)
);

// (c3) one of two files is being deleted: the row of the other one stays.
relSeed($pdo, [1 => ['a.msi', 'Snapin', 1, 1], 2 => ['b.msi', 'Snapin', 1, 3]]);
$t->check('(c3) two files, the second is being deleted: false', false === $release(['a.msi', 'b.msi']));
$t->check('(c3) and the row of the first stays queued', [1 => 1, 2 => 3] === relStates($pdo));
relSeed($pdo, [1 => ['a.msi', 'Snapin', 1, 1], 2 => ['b.msi', 'Snapin', 1, 1]]);
$t->check('(c3) two queued files: both are canceled', true === $release(['a.msi', 'b.msi']) && [1 => 5, 2 => 5] === relStates($pdo));
foreach (['Items/Snapin.php' => 'self', 'Pages/SnapinManagement.php' => 'Snapin'] as $file => $class) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/' . $file);
    // After the transfer and the last check of the name, before the move.
    $t->check(
        "(c3) $file: an upload with a snapin row takes the deletes back after the transfer",
        1 === preg_match(
            '/->put\(\$src, \$tmp\);(?:(?!sftp_rename|->save\(\)).)*?ssertFileFree\([^;]*\);\s*'
            . $class . '::takeBackDeletes\(\[\$snapinfile\]/s',
            $src
        )
    );
}

// (d) two nodes can use one snapin folder, and FOG cannot see that (#4177). So
// a waiting delete is canceled in every group. A running one refuses only at
// the place of the upload.
relSeed($pdo, [
    1 => ['app.msi', 'Snapin', 2, 1],
    2 => ['app.msi', 'Snapin', 3, 1],
    3 => ['app.msi', 'Snapin', 4, 0],
    4 => ['app.msi', 'Snapin', 3, 3],
]);
$pdo->exec("INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`) VALUES (8, 'snapin', 9, 'old', NOW(), '{}')");
$pdo->exec("INSERT INTO `fileDeleteQueue` (`fdqID`, `fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`, `fdqHoldDoID`) VALUES (5, 'app.msi', 'Snapin', 3, 1, 8)");
$pdo->exec("INSERT INTO `fileDeleteTargets` (`fdtQueueID`, `fdtNodeID`, `fdtRoot`) VALUES (2, 3, ''), (5, 3, '')");
$t->check('(d) other groups: true', true === $release());
$t->check(
    '(d) every waiting delete is canceled, not a running or a held one: ' . json_encode(relStates($pdo)),
    [1 => 5, 2 => 5, 3 => 5, 4 => 3, 5 => 1] === relStates($pdo)
);
$t->check(
    '(d) the targets of a canceled row of another group go',
    [5] === array_map('intval', $pdo->query('SELECT `fdtQueueID` FROM `fileDeleteTargets`')->fetchAll(\PDO::FETCH_COLUMN))
);
$t->check(
    '(d) a held delete of another group still refuses no upload',
    null === (new \FOG\Managers\FileDeleteQueueManager())->heldSnapinFile(['app.msi'], [1, 2])
);
$pdo->exec('DELETE FROM `fileDeleteTargets`');
$pdo->exec('DELETE FROM `deletedObjects`');
relSeed($pdo, [1 => ['app.msi', 'Snapin', 3, 3], 2 => ['app.msi', 'Snapin', 4, 3]]);
$t->check('(d) a delete in progress at another place does not refuse', true === $release());
// As Snapin::fileNamedAnywhere() compares: a disk can ignore letter case.
relSeed($pdo, [1 => ['App.msi', 'Snapin', 1, 1], 2 => ['./APP.msi', 'Snapin', 3, 1]]);
$t->check('(d) another spelling of the file is canceled too', true === $release() && [1 => 5, 2 => 5] === relStates($pdo));

// (e) a running one in another letter case, another name, pathtype, and ended rows.
relSeed($pdo, [
    1 => ['app.msi.old', 'Snapin', 1, 1],
    2 => ['App.msi', 'Snapin', 1, 3],
    3 => ['app.msi', 'Image', 1, 1],
    4 => ['app.msi', 'Snapin', 1, 4],
    5 => ['app.msi', 'Snapin', 1, 5],
    6 => ['sub/app.msi', 'Snapin', 1, 1],
]);
$t->check('(e) none of these is this file: true', true === $release());
$t->check('(e) none of these is touched', [1 => 1, 2 => 3, 3 => 1, 4 => 4, 5 => 5, 6 => 1] === relStates($pdo));
$t->check(
    '(e) no completed time is written',
    6 === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqCompletedDate` IS NULL')->fetchColumn()
);

// (h) a row that Recently Deleted holds stays, and the targets of a canceled row go.
relSeed($pdo, [1 => ['app.msi', 'Snapin', 1, 1], 2 => ['app.msi', 'Snapin', 1, 1]]);
$pdo->exec("INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`) VALUES (7, 'snapin', 9, 'old', NOW(), '{}')");
$pdo->exec('UPDATE `fileDeleteQueue` SET `fdqHoldDoID` = 7 WHERE `fdqID` = 2');
$pdo->exec("INSERT INTO `fileDeleteTargets` (`fdtQueueID`, `fdtNodeID`, `fdtRoot`) VALUES (1, 1, ''), (2, 1, '')");
$t->check('(h) a held row beside a queued one: true', true === $release());
$t->check('(h) only the row that is not held is canceled', [1 => 5, 2 => 1] === relStates($pdo));
$t->check(
    '(h) only the targets of the canceled row are gone',
    [2] === array_map('intval', $pdo->query('SELECT `fdtQueueID` FROM `fileDeleteTargets`')->fetchAll(\PDO::FETCH_COLUMN))
);
$held = static function ($file = 'app.msi') {
    return (new \FOG\Managers\FileDeleteQueueManager())->heldSnapinFile([$file], [1]);
};
$t->check('(h) the held file is named', 'app.msi' === $held());
$t->check('(h) another file is not held', null === $held('other.msi'));
$threw = null;
try {
    \FOG\Items\Snapin::takeBackDeletes(['app.msi'], 1, new \FOG\Items\StorageNode(1));
} catch (\FOG\Exception\SnapinFileProtected $e) {
    $threw = $e->getCode();
}
$t->check('(h) an upload over a held delete is refused with 409', 409 === $threw);
$t->check('(h) the refusal cancels nothing', [1 => 5, 2 => 1] === relStates($pdo));
$pdo->exec('DELETE FROM `fileDeleteTargets`');
$pdo->exec('DELETE FROM `deletedObjects`');
$t->check('(h) a row whose entry is gone is not held', null === $held());

// (f) a failing query throws.
$pdo->exec('RENAME TABLE `fileDeleteQueue` TO `fdqAway`');
$threw = false;
try {
    $release();
} catch (\PDOException $e) {
    $threw = true;
}
$pdo->exec('RENAME TABLE `fdqAway` TO `fileDeleteQueue`');
$t->check('(f) a failing query throws', $threw);

// (g) the upload route: the release comes after the transfer and before the
// first move, and a running delete answers 409 with nothing replaced.
$sshLog = tempnam(sys_get_temp_dir(), 'fog-rel-ssh-');
$upload = static function ($prefix, array $names) use ($db, $sshLog) {
    file_put_contents($sshLog, '');
    $boundary = '----fogrel' . bin2hex(random_bytes(6));
    $body = '';
    foreach ($names as $name) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"snapinfiles[]\"; filename=\"$name\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\nbytes\r\n";
    }
    $body .= "--$boundary--\r\n";

    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        $prefix . '/storagegroup/1/uploadsnapinfiles',
        $body,
        ['CONTENT_TYPE' => 'multipart/form-data; boundary=' . $boundary, 'SNAP_SSH_LOG' => $sshLog]
    );
};
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    relSeed($pdo, [1 => ['app.msi', 'Snapin', 1, 1]]);
    $r = $upload($prefix, ['app.msi']);
    $t->check("(g) $label: a queued delete, the upload answers 204 [" . $r['status'] . ']', 204 === $r['status']);
    $t->check(
        "(g) $label: the row is canceled after the transfer and before the first move",
        "put 1\nrename 5\nrename 5\nunlink 5\n" === (string)file_get_contents($sshLog)
    );

    relSeed($pdo, [1 => ['app.msi', 'Snapin', 1, 3]]);
    $r = $upload($prefix, ['free.msi', 'app.msi']);
    $body = json_decode($r['body'], true) ?: [];
    $t->check("(g) $label: a running delete answers 409 [" . $r['status'] . ']', 409 === $r['status']);
    $t->check(
        "(g) $label: the answer says what to do",
        'The storage server is deleting an old file with the name app.msi now. Try again later.'
        === ($body['error'] ?? '')
    );
    $t->check(
        "(g) $label: no file is replaced, and the transfers are removed",
        "put 3\nput 3\nunlink 3\nunlink 3\n" === (string)file_get_contents($sshLog)
    );
}
unlink($sshLog);

$t->finish();
