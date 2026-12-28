<?php
/**
 * FOGFileDeleter keeps an unfinished delete queued, and clears fileHashes (#3007).
 *
 * A queue row used to complete even when a node was unreachable or refused the
 * delete, so the file stayed on disk and nothing retried. This drives the real
 * FOGFileDeleter loop (its private _commonOutput()) against a scratch
 * database, with only the SSH layer stubbed, and asserts:
 *
 *  - (a) one node's delete fails: the row stays queued, that node's
 *    fileHashes rows stay, the other node's rows are gone;
 *  - (b) every node succeeds: the row is complete and the rows are gone;
 *  - (c) the SSH connect fails: the row stays queued;
 *  - (d) the next cycle after (a), with the node fixed, completes the row;
 *  - (f) a row that is removed or canceled while the pass works on an earlier
 *    one is left alone, and the pass goes on with the next row (#3489);
 *  - (g) a row removed or canceled during its own delete does not go back to
 *    the queue;
 *  - (h) a dropped session keeps the row queued;
 *  - (i) the copies that captures kept beside the image go with it (#3494);
 *  - (j) an image folder that holds the folder of another image stays (#3531);
 *  - (k) so does one that holds a kept copy of an image that still exists, at
 *    any depth, and one that cannot be read is retried;
 *  - (l) a row that a stopped service left in progress is finished by the
 *    next pass (#3651);
 *  - (m) but not while Recently Deleted holds it;
 *  - (n) a complete or canceled row is not put back in the queue;
 *  - (o) a node whose SFTP does not open keeps its own row queued, and the
 *    pass goes on with the next node and the next row;
 *  - (p) a disabled service changes no row;
 *  - (q) a failed "is it still used" check keeps the row queued (#3663);
 *  - (r) an image that is not on a node whose image folder has no .mntcheck
 *    keeps the row queued: the disk may not be mounted (#3682);
 *  - (s) the copies beside an image on a node whose image folder is "/" are
 *    found (#3682);
 *  - (t) a folder that holds a kept copy of an image in Recently Deleted stays
 *    and the row waits, until that image is restored or gone (#3735);
 *  - (u) the log names when an item that waits is due (#3772);
 *  - (v) an image folder stays when another image has the same path, one
 *    inside it or one around it, on any storage node: two nodes with different
 *    addresses can use one share (#4176);
 *  - (w) the same for an image in Recently Deleted, and the row waits.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 * FOG_TEST_SERIAL: case (u) asserts a time relative to the clock, so CPU load
 * from tests running beside it can make it flaky.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/filedeleter-retry-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP filedeleter retry DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
$pdo = efdBoot('filedeleter-retry');
$t = new FogChecks();

/**
 * The SSH stub: a host in $failConnect refuses the connection, a host in
 * $failDelete refuses the delete, and every other host has the file.
 */
class FdrSsh
{
    public $username = '';
    public $password = '';
    public $host = '';
    public $failConnect = [];
    public $failDelete = [];
    public $deleted = [];
    public $verifiedPools = [];
    public function matchesCapturePool(string $root, string $ftp, string $uuid): bool
    {
        return ($this->verifiedPools[$root] ?? null) === [$ftp, $uuid];
    }
    /** @var callable|null run at each delete, for a change during the pass */
    public $during;
    public function connect($a = '', $port = 22)
    {
        $ok = !in_array($this->host, $this->failConnect, true);
        $this->open += $ok ? 1 : 0;
        return $ok;
    }
    public function failureText(string $text): string
    {
        return $text;
    }
    /** @var int the sessions that are open */
    public $open = 0;
    /** @var array "host path" that throws, as FOGSSH::sftp() does */
    public $noSftp = [];
    public $absent = [];
    /** @var array what a folder holds, by path, null when it cannot be listed */
    public $folders = [];
    public function sftp_lstat($path)
    {
        if (array_key_exists($path, $this->folders)) {
            return ['mode' => 0040775];
        }
        // A host in $absent no longer holds the file ("Nothing to do").
        return in_array($this->host, array_merge($this->absent, $this->dropped), true) ? false : ['size' => 1];
    }
    // The session of a host in $dropped is lost after the connect.
    public $dropped = [];
    // What the folder of the images holds, by host.
    public $names = [];
    public $noList = [];
    public function listDir($path)
    {
        if (array_key_exists($path, $this->folders)) {
            return $this->folders[$path];
        }
        return in_array($this->host, array_merge($this->noList, $this->dropped), true) ? null : $this->names[$this->host] ?? [];
    }
    /** @var array what stat says of .mntcheck, by host; false when it is not there */
    public $marker = [];
    public function sftp_stat($path)
    {
        return in_array($path, ['/images/.mntcheck', '/.mntcheck'], true)
            ? $this->marker[$this->host] ?? ['mode' => 0100775]
            : false;
    }
    public function isGone($path)
    {
        if (in_array($this->host . ' ' . $path, $this->noSftp, true)) {
            throw new \Exception('no SFTP');
        }
        return in_array($this->host, $this->absent, true);
    }
    public function delete($path)
    {
        if (in_array($this->host, array_merge($this->failDelete, $this->dropped), true)) {
            if ($this->during) {
                ($this->during)($path);
            }
            return false;
        }
        $this->deleted[] = $this->host . ' ' . $path;
        if ($this->during) {
            ($this->during)($path);
        }
        return true;
    }
    public function disconnect()
    {
        $this->open--;
        return true;
    }
}

$log = tempnam(sys_get_temp_dir(), 'fdrlog');
$ssh = new FdrSsh();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 0);
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FILEDELETEQUEUEGLOBALENABLED', '1')"
);

/**
 * Seed one group with nodes 1 and 2, one queued image row and a fileHashes
 * row under the image on each node.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function fdrSeed(\PDO $pdo)
{
    foreach (['nfsGroups', 'nfsGroupMembers', 'fileDeleteQueue', 'fileHashes'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
    foreach ([1 => '10.9.0.1', 2 => '10.9.0.2'] as $id => $ip) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
            . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES ('
            . "$id, 'n$id', 1, '/', '/images', '/opt/fog/snapins', '1', '$ip', 'u', 'p')"
        );
        $pdo->exec(
            'INSERT INTO `fileHashes` (`fhNodeID`,`fhPath`,`fhPathHash`,`fhSize`,`fhMtime`,`fhCtime`,'
            . '`fhSha256`,`fhHashedAt`) VALUES ('
            . "$id, '/images/img1/d1p1.img', '" . hash('sha256', '/images/img1/d1p1.img')
            . "', 1, 1, 1, 'x', '2000-01-01 00:00:00')"
        );
    }
    $pdo->exec(
        'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
        . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES ('
        . "'img1', 1, '2000-01-01 00:00:00', 'tester', 1, 'Image')"
    );
}

/**
 * Queue every row a number of seconds ago, in the storage zone.
 *
 * @param \PDO $pdo     the connection
 * @param int  $seconds how long ago
 *
 * @return void
 */
function fdrQueuedAgo(\PDO $pdo, $seconds)
{
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqCreateDate` = ?')->execute(
        [\FOG\Base\FOGBase::niceDate('now')->modify("-$seconds seconds")->format('Y-m-d H:i:s')]
    );
}

/**
 * Run one pass of the real deleter loop.
 *
 * @param FdrSsh $ssh the SSH stub
 * @param string $log the log path
 *
 * @return string the log text
 */
function fdrRun(FdrSsh $ssh, $log)
{
    $ssh->deleted = [];
    $ssh->open = 0;
    file_put_contents($log, '');
    $svc = (new \ReflectionClass(\FOG\Service\FileDeleter::class))->newInstanceWithoutConstructor();
    $m = new \ReflectionMethod($svc, '_commonOutput');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    $m->invoke($svc);
    return (string)file_get_contents($log);
}

/**
 * @param \PDO $pdo the connection
 *
 * @return string the queue row's state
 */
function fdrState(\PDO $pdo)
{
    return (string)$pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchColumn();
}

/**
 * @param \PDO $pdo the connection
 *
 * @return array the node ids that still hold a fileHashes row
 */
function fdrNodes(\PDO $pdo)
{
    $nodes = array_map('intval', $pdo->query('SELECT `fhNodeID` FROM `fileHashes`')->fetchAll(\PDO::FETCH_COLUMN));
    sort($nodes);
    return $nodes;
}

// (a) node 2 refuses the delete.
fdrSeed($pdo);
$ssh->failConnect = [];
$ssh->failDelete = ['10.9.0.2'];
$text = fdrRun($ssh, $log);
$t->check('(a) the row stays queued', '1' === fdrState($pdo));
$t->check('(a) the failed node keeps its hash rows, the other loses them', [2] === fdrNodes($pdo));
$t->check('(a) a refused delete is not logged as one that cannot be told', false === strpos($text, 'Cannot tell'));
$t->check('(a) the log says it is kept', false !== strpos($text, 'Kept in the queue'));

// (d) the node recovers on the next cycle.
$ssh->failDelete = [];
fdrRun($ssh, $log);
$t->check('(d) the retry completes the row', '4' === fdrState($pdo));
$t->check('(d) the retry clears the last hash rows', [] === fdrNodes($pdo));

// (b) every node succeeds.
fdrSeed($pdo);
fdrRun($ssh, $log);
$t->check('(b) the row is complete', '4' === fdrState($pdo));
$t->check('(b) every hash row is gone', [] === fdrNodes($pdo));

// (c) node 1 cannot be reached.
fdrSeed($pdo);
$ssh->failConnect = ['10.9.0.1'];
$text = fdrRun($ssh, $log);
$t->check('(c) an unreachable node keeps the row queued', '1' === fdrState($pdo));
$t->check('(c) the unreachable node keeps its hash rows', [1] === fdrNodes($pdo));

// (e) node 1 no longer holds the file: nothing to delete there, but its
// hash rows describe a file that is gone, so they go too.
fdrSeed($pdo);
$ssh->failConnect = [];
$ssh->absent = ['10.9.0.1'];
fdrRun($ssh, $log);
$t->check('(e) the row is complete', '4' === fdrState($pdo));
$t->check('(e) the absent node loses its hash rows', [] === fdrNodes($pdo));
$t->check('(e) nothing was deleted on the absent node', 1 === count($ssh->deleted));
$ssh->absent = [];

// (f) rows 2 and 3 are in the list the pass read. Row 2 is gone, or canceled,
// by the time the pass comes to it.
foreach ([
    'removed' => 'DELETE FROM `fileDeleteQueue` WHERE `fdqPathName` = \'img2\'',
    'canceled' => 'UPDATE `fileDeleteQueue` SET `fdqState` = 5 WHERE `fdqPathName` = \'img2\''
] as $what => $change) {
    fdrSeed($pdo);
    $pdo->exec(
        'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
        . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES '
        . "('img2', 1, '2000-01-01 00:00:00', 'tester', 1, 'Image'),"
        . "('img3', 1, '2000-01-01 00:00:00', 'tester', 1, 'Image')"
    );
    $ssh->during = function ($path) use ($pdo, $change) {
        if ('/images/img1' === $path) {
            $pdo->exec($change);
        }
    };
    fdrRun($ssh, $log);
    $ssh->during = null;
    $paths = array_values(array_unique(array_map(function ($entry) {
        return explode(' ', $entry, 2)[1];
    }, $ssh->deleted)));
    sort($paths);
    $t->check(
        "(f) a row $what during the pass is skipped, the next one is done (" . implode(',', $paths) . ')',
        ['/images/img1', '/images/img3'] === $paths
    );
    $t->check(
        "(f) a row $what during the pass keeps that state",
        ('canceled' === $what ? ['5'] : [])
        === array_map('strval', $pdo->query("SELECT `fdqState` FROM `fileDeleteQueue` WHERE `fdqPathName` = 'img2'")->fetchAll(\PDO::FETCH_COLUMN))
    );
}

// (g) a row canceled while its own file is being deleted stays canceled.
foreach (['finished' => [], 'unfinished' => ['10.9.0.2']] as $what => $refuse) {
    fdrSeed($pdo);
    $ssh->failDelete = $refuse;
    $ssh->during = function () use ($pdo) {
        $pdo->exec('UPDATE `fileDeleteQueue` SET `fdqState` = 5');
    };
    fdrRun($ssh, $log);
    $t->check("(g) canceled during its own delete, $what: stays canceled (" . fdrState($pdo) . ')', '5' === fdrState($pdo));
}
$ssh->failDelete = ['10.9.0.2'];
fdrSeed($pdo);
$ssh->during = function () use ($pdo) {
    $pdo->exec('DELETE FROM `fileDeleteQueue`');
};
fdrRun($ssh, $log);
$ssh->during = null;
$ssh->failDelete = [];
$t->check(
    '(g) removed during its own delete: the row does not come back',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue`')->fetchColumn()
);

// (h) the session to node 1 drops after the connect: the file is still there.
fdrSeed($pdo);
$ssh->dropped = ['10.9.0.1'];
$text = fdrRun($ssh, $log);
$t->check('(h) a dropped session keeps the row queued', '1' === fdrState($pdo));
$t->check('(h) the node keeps its hash rows', [1] === fdrNodes($pdo));
$t->check(
    '(h) the log says it cannot tell, with the path',
    false !== strpos($text, 'could not check whether another image uses it: The folder /images/img1 cannot be read.')
);
$t->check('(h) the log does not say there is nothing to do', false === strpos($text, 'Nothing to do'));
$ssh->dropped = [];

// (i) the copies that captures kept beside the image go with it, and nothing
// else that is in that folder (#3494).
fdrSeed($pdo);
$copies = [
    'img1.movetmp', 'img1.movetmp.drop', 'img1.movetmp.img5.gen0', 'img1.movetmp.img5.gen12', 'img1.movetmp.img5.gen12.2',
    'img1.movetmp.img5.gen3.drop'
];
$others = [
    'img1', 'img10', 'img10.movetmp.img5.gen1', 'ximg1.movetmp.img5.gen1', 'img1.movetmp.img5.gen', 'img1.movetmp.img5.gen1x',
    'img1.movetmp.img5.gen1.2.3', 'img1.movetmp.old', 'img1.movetmp.gen1', 'img1.movetmp.img5', 'img1.movetmpimg5.gen1', 'img1.bak',
    "img1.movetmp.img5.gen1\n"
];
$ssh->names = ['10.9.0.1' => array_merge($others, $copies)];
fdrRun($ssh, $log);
$want = array_map(function ($name) {
    return '10.9.0.1 /images/' . $name;
}, array_merge(['img1'], $copies));
$got = preg_grep('/^10\.9\.0\.1 /', $ssh->deleted);
sort($want);
sort($got);
$t->check('(i) exactly the copies of the image are deleted with it (' . json_encode($got) . ')', $want === $got && '4' === fdrState($pdo));
// An image has the name of a copy as its own path.
fdrSeed($pdo);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (8, 'odd', 'img1.movetmp.img5.gen0')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (8, 1, 1)');
$ssh->names = ['10.9.0.1' => ['img1.movetmp.img5.gen0', 'img1.movetmp.img5.gen1']];
$text = fdrRun($ssh, $log);
$t->check(
    '(i) the folder of an image with such a path stays, and the log names it',
    in_array('10.9.0.1 /images/img1.movetmp.img5.gen1', $ssh->deleted, true)
        && !in_array('10.9.0.1 /images/img1.movetmp.img5.gen0', $ssh->deleted, true)
        && false !== strpos($text, 'img1.movetmp.img5.gen0 on n1: image odd (id 8) still uses it.')
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 8');
// The image folder is gone already, and its copies are not.
fdrSeed($pdo);
$ssh->absent = ['10.9.0.1'];
fdrRun($ssh, $log);
$t->check('(i) the image folder is gone: its copies still go', in_array('10.9.0.1 /images/img1.movetmp.img5.gen1', $ssh->deleted, true));
$ssh->absent = [];
// Image 9 had this path before and has another one now: the image that took
// the path is deleted, and the copies of image 9 stay.
fdrSeed($pdo);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (9, 'moved', 'elsewhere')");
$ssh->names = ['10.9.0.1' => ['img1.movetmp.img9.gen1', 'img1.movetmp.img9.gen2.drop', 'img1.movetmp.img5.gen1']];
$text = fdrRun($ssh, $log);
$t->check(
    '(i) the copies of an image that has another path now stay, the deleted one\'s go, and the row is done',
    ['10.9.0.1 /images/img1', '10.9.0.1 /images/img1.movetmp.img5.gen1'] === array_values(preg_grep('/^10\.9\.0\.1 /', $ssh->deleted))
        && false !== strpos($text, 'img1.movetmp.img9.gen1 on n1: image moved (id 9) still uses it.') && '4' === fdrState($pdo)
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 9');
// The folder cannot be listed: that is no answer.
fdrSeed($pdo);
$ssh->noList = ['10.9.0.1'];
$text = fdrRun($ssh, $log);
$t->check(
    '(i) the folder cannot be listed: the row stays queued, and the log says so',
    '1' === fdrState($pdo) && false !== strpos($text, 'Cannot list /images on n1')
);
$ssh->noList = [];
$ssh->names = [];

// (j) another image has its folder inside the deleted one (#3531).
fdrSeed($pdo);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (10, 'inner', '/Img1//win11/')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)');
$text = fdrRun($ssh, $log);
$t->check(
    '(j) the folder of an image that holds another image stays, and the log names that one',
    [] === $ssh->deleted && false !== strpos($text, 'Not deleting image folder img1 on n1: image inner (id 10) still uses it.')
);

// (k) a kept copy in the deleted folder. Image 10 is not in that folder now.
$pdo->exec("UPDATE `images` SET `imagePath` = 'elsewhere' WHERE `imageID` = 10");
$ssh->names = [];
$copy = '/images/img1/sub/old.movetmp.img10.gen2';
$ssh->folders = ['/images/img1' => ['d1p1.img', 'sub'], '/images/img1/sub' => [basename($copy)], $copy => []];
fdrSeed($pdo);
$text = fdrRun($ssh, $log);
$t->check(
    "(k) a folder with a kept copy of another image stays, and the log says why ($text)",
    [] === $ssh->deleted
        && false !== strpos($text, "Not deleting image folder img1 on n1: $copy in it is a kept copy of image inner (id 10).")
);
$t->check('(k) and the row is complete', '4' === fdrState($pdo));
fdrSeed($pdo);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 10');
fdrRun($ssh, $log);
$t->check('(k) with that image gone, the folder goes', in_array('10.9.0.1 /images/img1', $ssh->deleted, true));

// (t) the same copy, and image 10 is in Recently Deleted (#3735).
$one = '/images/img1/old.movetmp.img10.gen2';
$end = [
    'purged' => ['DO 0', ['10.9.0.1 /images/img1', '10.9.0.2 /images/img1'], 'successfully removed'],
    'restored' => ["INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (10, 'inner', 'elsewhere')", [], 'image inner (id 10).']
];
$two = $ssh->folders;
foreach (['one level' => ['/images/img1' => [basename($one)], $one => []], 'two levels' => $two] as $deep => $folders) {
    $ssh->folders = $folders;
    $at = 'one level' === $deep ? $one : $copy;
    foreach ($end as $what => list($sql, $gone, $says)) {
        fdrSeed($pdo);
        binImage($pdo, 10, 'inner', 'elsewhere');
        foreach (['first', 'second'] as $pass) {
            $text = fdrRun($ssh, $log);
            $t->check(
                "(t) $deep deep, $pass pass: the folder stays, the row waits, and the log says why ($text)",
                [] === $ssh->deleted && '1' === fdrState($pdo) && false !== strpos(
                    $text,
                    "Not deleting image folder img1 on n1: $at in it is a kept copy of image inner (id 10), which is in Recently Deleted."
                )
            );
        }
        $pdo->exec('DELETE FROM `deletedObjects`');
        $pdo->exec($sql);
        $text = fdrRun($ssh, $log);
        $t->check(
            "(t) $deep deep, then the image is $what: the row is done (" . json_encode($ssh->deleted) . ')',
            $gone === $ssh->deleted && '4' === fdrState($pdo) && false !== strpos($text, $says)
        );
        $pdo->exec('DELETE FROM `images` WHERE `imageID` = 10');
    }
}
$ssh->folders = $two;
// Recently Deleted cannot be read when the copy is found: node 1 reads it for
// the folder first. Node 2 is off: its own check would keep the row too.
fdrSeed($pdo);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
BinReadStatement::arm($pdo, 1, static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `deletedObjects` TO `gone_deletedObjects`');
});
$text = fdrRun($ssh, $log);
$ran = BinReadStatement::disarm();
if ($ran) {
    $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
}
$t->check(
    "(t) Recently Deleted cannot be read: nothing is deleted and the row waits ($text)",
    $ran && [] === $ssh->deleted && '1' === fdrState($pdo) && false !== strpos($text, 'could not check whether another image uses it')
);
$ssh->folders['/images/img1/sub'] = null;
fdrSeed($pdo);
$text = fdrRun($ssh, $log);
$t->check(
    '(k) a folder that cannot be read stays, and is retried',
    [] === $ssh->deleted && '1' === fdrState($pdo) && false !== strpos($text, 'The folder /images/img1/sub cannot be read.')
);
$ssh->folders = [];

// (l) the service stopped after it claimed the row (#3651).
fdrSeed($pdo);
$claimed = (new \FOG\Managers\FileDeleteQueueManager())->claim((int)$pdo->query('SELECT `fdqID` FROM `fileDeleteQueue`')->fetchColumn());
$t->check('(l) a claimed row is in progress (' . fdrState($pdo) . ')', $claimed && '3' === fdrState($pdo));
fdrRun($ssh, $log);
$t->check(
    '(l) the next pass deletes the files on every node (' . json_encode($ssh->deleted) . ')',
    ['10.9.0.1 /images/img1', '10.9.0.2 /images/img1'] === $ssh->deleted
);
$t->check('(l) and completes the row (' . fdrState($pdo) . ')', '4' === fdrState($pdo));
// A node that refuses the delete of such a row keeps it queued, as in (a).
fdrSeed($pdo);
$pdo->exec('UPDATE `fileDeleteQueue` SET `fdqState` = 3');
$ssh->failDelete = ['10.9.0.2'];
fdrRun($ssh, $log);
$t->check('(l) a node that still holds the file keeps the row queued', '1' === fdrState($pdo) && [2] === fdrNodes($pdo));
$ssh->failDelete = [];
fdrRun($ssh, $log);
$t->check('(l) and the retry completes it', '4' === fdrState($pdo) && [] === fdrNodes($pdo));

// (m) Recently Deleted holds a row that was left in progress: nothing is
// deleted. When the entry goes, the files go.
fdrSeed($pdo);
$pdo->exec(
    'INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`)'
    . " VALUES (7, 'image', 1, 'held', '2000-01-01 00:00:00', '{}')"
);
$pdo->exec('UPDATE `fileDeleteQueue` SET `fdqState` = 3, `fdqHoldDoID` = 7');
$text = fdrRun($ssh, $log);
$t->check(
    '(m) a held row left in progress deletes nothing, and the log says it waits (' . fdrState($pdo) . ')',
    [] === $ssh->deleted && '1' === fdrState($pdo) && false !== strpos($text, '1 item waits while')
);
$pdo->exec('UPDATE `fileDeleteQueue` SET `fdqHoldDoID` = NULL');
$pdo->exec('DELETE FROM `deletedObjects`');
fdrRun($ssh, $log);
$t->check('(m) released, its files go', 2 === count($ssh->deleted) && '4' === fdrState($pdo));

// (n) a row that is complete or canceled is not put back.
foreach (['complete' => '4', 'canceled' => '5'] as $what => $state) {
    fdrSeed($pdo);
    $pdo->exec("UPDATE `fileDeleteQueue` SET `fdqState` = $state");
    fdrRun($ssh, $log);
    $t->check("(n) a $what row stays $what", [] === $ssh->deleted && $state === fdrState($pdo));
}

// (o) node 1 accepts the login, and its SFTP does not open, on every pass.
// Its row waits, node 2 is done, and so is the next row.
fdrSeed($pdo);
$pdo->exec(
    'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
    . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES '
    . "('img2', 1, '2000-01-01 00:00:00', 'tester', 1, 'Image')"
);
$ssh->noSftp = ['10.9.0.1 /images/img1'];
foreach (['first', 'second'] as $pass) {
    $text = fdrRun($ssh, $log);
    $states = $pdo->query('SELECT `fdqPathName`, `fdqState` FROM `fileDeleteQueue`')->fetchAll(\PDO::FETCH_KEY_PAIR);
    $t->check(
        "(o) $pass pass: the row of that node waits, and the next row is done (" . json_encode($states) . ')',
        ['img1' => '1', 'img2' => '4'] === array_map('strval', $states)
    );
    $t->check("(o) $pass pass: the other node is done", in_array('10.9.0.2 /images/img1', $ssh->deleted, true));
    $t->check("(o) $pass pass: the log names the node and the error", 1 === preg_match('/Node Named: n1\.\s+- no SFTP/', $text));
    $t->check("(o) $pass pass: every session is closed", 0 === $ssh->open);
}
$ssh->noSftp = [];
fdrRun($ssh, $log);
$t->check('(o) with SFTP back, the row is done', 0 === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqState` <> 4')->fetchColumn());

// (q) the "is it still used" read fails on one pass (#3663). Nothing is
// deleted and the row waits; the next pass does it.
fdrSeed($pdo);
$pdo->exec('RENAME TABLE `images` TO `images_away`');
$text = fdrRun($ssh, $log);
$pdo->exec('RENAME TABLE `images_away` TO `images`');
$t->check('(q) the log says it could not check', false !== strpos($text, 'could not check whether another image uses it'));
$t->check('(q) the files stay', [] === $ssh->deleted && [1, 2] === fdrNodes($pdo));
$t->check('(q) the row stays queued', '1' === fdrState($pdo));
fdrRun($ssh, $log);
$t->check('(q) the next pass deletes the files', ['10.9.0.1 /images/img1', '10.9.0.2 /images/img1'] === $ssh->deleted);
$t->check('(q) and completes the row', '4' === fdrState($pdo) && [] === fdrNodes($pdo));

// (p) with the service disabled, a pass changes no row.
fdrSeed($pdo);
$pdo->exec('UPDATE `fileDeleteQueue` SET `fdqState` = 3');
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'FILEDELETEQUEUEGLOBALENABLED'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
fdrRun($ssh, $log);
$t->check('(p) a disabled service leaves the row as it is', [] === $ssh->deleted && '3' === fdrState($pdo));

$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '1' WHERE `settingKey` = 'FILEDELETEQUEUEGLOBALENABLED'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);

// (r) the image disk of node 1 is not mounted: its mount point is an empty
// folder with no .mntcheck (#3682). A folder with that name is no marker.
$waits = 'No /images/.mntcheck on n1 (is the image disk mounted?), so FOG cannot tell whether /images/img1 is gone.';
foreach (['is missing' => false, 'is a folder' => ['mode' => 0040775]] as $what => $marker) {
    fdrSeed($pdo);
    // A snapin folder has no .mntcheck, so a snapin that is gone is done.
    $pdo->exec(
        'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
        . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES '
        . "('f.exe', 1, '2000-01-01 00:00:00', 'tester', 1, 'Snapin')"
    );
    $ssh->marker = ['10.9.0.1' => $marker];
    $ssh->absent = ['10.9.0.1'];
    $text = fdrRun($ssh, $log);
    $states = $pdo->query('SELECT `fdqPathName`, `fdqState` FROM `fileDeleteQueue`')->fetchAll(\PDO::FETCH_KEY_PAIR);
    $t->check(
        "(r) .mntcheck $what: the image waits, and the next row is done (" . json_encode($states) . ')',
        ['img1' => '1', 'f.exe' => '4'] === array_map('strval', $states)
    );
    $t->check("(r) .mntcheck $what: that node keeps its hash rows, the other one is done", [1] === fdrNodes($pdo));
    $t->check("(r) .mntcheck $what: one log line names the node and the file", 1 === substr_count($text, $waits));
    $t->check(
        "(r) .mntcheck $what: only the snapin is logged as not there",
        1 === substr_count($text, 'Nothing to do') && false !== strpos($text, 'should have been: /opt/fog/snapins/f.exe')
    );
}
// The disk is mounted again: the next pass deletes the files.
$ssh->marker = $ssh->absent = [];
fdrRun($ssh, $log);
$t->check(
    '(r) with the disk back, the files go and the row is done',
    in_array('10.9.0.1 /images/img1', $ssh->deleted, true) && '4' === fdrState($pdo) && [] === fdrNodes($pdo)
);
// The files are there: the delete does not need the marker.
fdrSeed($pdo);
$ssh->marker = ['10.9.0.1' => false];
$text = fdrRun($ssh, $log);
$t->check(
    '(r) no .mntcheck and the files are there: they go and the row is done',
    in_array('10.9.0.1 /images/img1', $ssh->deleted, true) && '4' === fdrState($pdo) && [] === fdrNodes($pdo)
        && false === strpos($text, '.mntcheck')
);
// A new image takes the name while the row waits.
fdrSeed($pdo);
$ssh->absent = ['10.9.0.1'];
fdrRun($ssh, $log);
$waited = fdrState($pdo);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (11, 'again', 'img1')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (11, 1, 1)');
$ssh->marker = $ssh->absent = [];
$text = fdrRun($ssh, $log);
$t->check(
    "(r) a new image has the name of a row that waited ($waited): its files stay and the row is done",
    '1' === $waited && [] === $ssh->deleted && '4' === fdrState($pdo)
        && false !== strpos($text, 'Not deleting image folder img1 on n1: image again (id 11) still uses it.')
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 11');

// (s) the image folder of node 1 is "/", for an SFTP user that is locked into
// one folder. The parent of the image is an empty path there (#3682). That
// FOGSSH::listDir() lists "/" for it is in fogssh-scanfilesystem.test.php.
fdrSeed($pdo);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/' WHERE `ngmID` = 1");
$ssh->names = ['10.9.0.1' => ['img1.movetmp.img5.gen1']];
fdrRun($ssh, $log);
$t->check(
    '(s) the image and its copies go from "/", and the row is done (' . json_encode($ssh->deleted) . ')',
    ['10.9.0.1 /img1', '10.9.0.1 /img1.movetmp.img5.gen1'] === array_values(preg_grep('/^10\.9\.0\.1 /', $ssh->deleted))
        && '4' === fdrState($pdo)
);
fdrSeed($pdo);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/' WHERE `ngmID` = 1");
$ssh->noList = ['10.9.0.1'];
$text = fdrRun($ssh, $log);
$t->check(
    '(s) a "/" that cannot be listed: the row stays queued, and the log names "/"',
    '1' === fdrState($pdo) && false !== strpos($text, 'Cannot list / on n1')
);
fdrSeed($pdo);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/' WHERE `ngmID` = 1");
$ssh->noList = $ssh->names = [];
$ssh->absent = ['10.9.0.1'];
$ssh->marker = ['10.9.0.1' => false];
$text = fdrRun($ssh, $log);
$t->check(
    '(s) no .mntcheck in "/": the image waits, and the log names the file',
    '1' === fdrState($pdo) && false !== strpos($text, 'No /.mntcheck on n1 ')
);
$ssh->marker = $ssh->absent = [];

// (v) image 12 is in group 2, whose node has another address. Both nodes can
// use one share, and nothing in the database says so (#4176).
$addOther = static function ($path, $group = 2) use ($pdo) {
    fdrSeed($pdo);
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'g2')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`,'
        . ' `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`)'
        . " VALUES (3, 'n3', 2, '/images', '/images', '/opt/fog/snapins', '1', '10.9.0.3', 'u', 'p')"
    );
    $pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 12');
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 12');
    if (null !== $path) {
        $pdo->prepare("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (12, 'shared', ?)")->execute([$path]);
        $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (12, $group, 1)");
    }
};
$bothGone = ['10.9.0.1 /images/img1', '10.9.0.2 /images/img1'];
foreach ([
    'the same folder' => ['img1', 'img1', 2],
    'the same folder in another spelling' => ['img1', '/Img1//', 2],
    'a folder inside it' => ['img1', 'img1/win11', 2],
    'a folder around it' => ['img1/win11', 'img1', 2],
    'a folder around it, in the same group' => ['img1/win11', 'img1', 1]
] as $what => list($queued, $path, $group)) {
    $addOther($path, $group);
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqPathName` = ?')->execute([$queued]);
    $text = fdrRun($ssh, $log);
    $t->check(
        "(v) another image has $what: the files stay (" . json_encode($ssh->deleted) . ')',
        [] === $ssh->deleted && [1, 2] === fdrNodes($pdo)
    );
    $t->check("(v) another image has $what: the row is done", '4' === fdrState($pdo));
    $t->check(
        "(v) another image has $what: the log names the folder, the node, the image and the check to make ($text)",
        false !== strpos($text, "Not deleting image folder /images/$queued on n1: image shared (id 12) has the image path $path.")
            && false !== strpos($text, "Not deleting image folder /images/$queued on n2: ")
            && false !== strpos($text, 'check that the storage nodes of that image do not use the same folder.')
    );
}
// What must still go. The last image has no folder name.
foreach (['img1_gen3', 'img10', 'other/img1', 'img1.bak', '/'] as $path) {
    $addOther($path);
    fdrRun($ssh, $log);
    $t->check(
        "(v) another image has the path $path: the files go (" . json_encode($ssh->deleted) . ')',
        $bothGone === $ssh->deleted && '4' === fdrState($pdo)
    );
}
// An edition of a WIM file has a path of its own, with no files there.
$addOther('wim-edition-0123456789abcdef');
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 12');
fdrRun($ssh, $log);
$t->check('(v) an edition of a WIM file keeps no folder (' . json_encode($ssh->deleted) . ')', $bothGone === $ssh->deleted && '4' === fdrState($pdo));
// One deleted image with copies in both groups has a queue row for each.
$addOther(null);
$pdo->exec(
    'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
    . " `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES ('img1', 2, '2000-01-01 00:00:00', 'tester', 1, 'Image')"
);
fdrRun($ssh, $log);
$t->check(
    '(v) one image on the nodes of two groups: every copy goes (' . json_encode($ssh->deleted) . ')',
    array_merge($bothGone, ['10.9.0.3 /images/img1']) === $ssh->deleted
);
// A kept copy of the deleted image has the path of the other image.
$addOther('img1.movetmp.img5.gen1');
$ssh->names = ['10.9.0.1' => ['img1.movetmp.img5.gen1', 'img1.movetmp.img5.gen2']];
$text = fdrRun($ssh, $log);
$t->check(
    '(v) another image has the path of a kept copy: that copy stays, and the rest goes (' . json_encode($ssh->deleted) . ')',
    ['10.9.0.1 /images/img1', '10.9.0.1 /images/img1.movetmp.img5.gen2', '10.9.0.2 /images/img1'] === $ssh->deleted
        && false !== strpos($text, 'Not deleting image folder /images/img1.movetmp.img5.gen1 on n1: image shared (id 12) has ')
);
$ssh->names = [];
// The folder stays, so its older copies stay: the log names them on one line.
// Not those of image 12, one with no ID, and what is no copy.
$older = 'Older copies that belong to no image any more stay on n1 too: ';
foreach (['img1' => '', 'sub/img1' => 'sub/'] as $path => $parent) {
    $addOther($path);
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqPathName` = ?')->execute([$path]);
    $ssh->names = ['10.9.0.1' => [
        'img1', 'img1.movetmp', 'img1.movetmp.img5.gen1', 'img1.movetmp.img12.gen1', 'img10.movetmp.img5.gen1', 'img1.movetmp.img6.gen2.drop'
    ]];
    $text = fdrRun($ssh, $log);
    $t->check(
        "(v) $path stays: the log names its older copies on one line ($text)",
        false !== strpos($text, "$older/images/{$parent}img1.movetmp.img5.gen1, /images/{$parent}img1.movetmp.img6.gen2.drop\n")
            && 1 === substr_count($text, 'Older copies') && [] === $ssh->deleted && '4' === fdrState($pdo) && 0 === $ssh->open
    );
}
foreach (['noList', 'failConnect', 'dropped'] as $fault) {
    $addOther('img1');
    $ssh->$fault = ['10.9.0.1'];
    $text = fdrRun($ssh, $log);
    $ssh->$fault = [];
    $t->check(
        "(v) $fault: the copies cannot be listed, and the row is done all the same ($text)",
        false === strpos($text, 'Older copies') && [] === $ssh->deleted && '4' === fdrState($pdo) && 0 === $ssh->open
    );
}
$ssh->names = [];
// The path of an image says nothing about a snapin file.
$addOther('img1');
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathType` = 'Snapin'");
fdrRun($ssh, $log);
$t->check(
    '(v) a snapin file with the name of an image folder goes (' . json_encode($ssh->deleted) . ')',
    ['10.9.0.1 /opt/fog/snapins/img1', '10.9.0.2 /opt/fog/snapins/img1'] === $ssh->deleted
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 12');

// (w) image 12 is in Recently Deleted, in group 2. Its files are not on these
// nodes as far as FOG knows, and it can need them all the same.
foreach ([
    'the same folder' => ['img1', '/Img1//'],
    'a folder inside it' => ['img1', 'img1/win11'],
    'a folder around it' => ['img1/win11', 'img1'],
    'the image of a kept copy with no ID' => ['img1.movetmp', 'img1']
] as $what => list($queued, $path)) {
    $addOther(null);
    binImage($pdo, 12, 'binned', $path, 2);
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqPathName` = ?')->execute([$queued]);
    $ssh->names = ['10.9.0.1' => ['img1.movetmp.img5.gen1']];
    $text = fdrRun($ssh, $log);
    $t->check(
        "(w) Recently Deleted has $what: the files stay, and the row waits (" . json_encode($ssh->deleted) . ')',
        [] === $ssh->deleted && '1' === fdrState($pdo) && [1, 2] === fdrNodes($pdo)
    );
    $t->check(
        "(w) Recently Deleted has $what: the log says what the row waits for ($text)",
        false !== strpos($text, "Not deleting image folder /images/$queued on n1: image binned (id 12) in Recently Deleted has the image path $path.")
            && false !== strpos($text, "/images/$queued on n2: ")
            && false !== strpos($text, 'The delete waits until that image is restored or deleted for good.')
            && false === strpos($text, 'Older copies')
    );
    // The restore, then the purge.
    $pdo->exec('DELETE FROM `deletedObjects`');
    $pdo->prepare("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (12, 'restored', ?)")->execute([$path]);
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (12, 2, 1)');
    fdrRun($ssh, $log);
    $t->check("(w) that image is restored ($what): the files stay, and the row is done", [] === $ssh->deleted && '4' === fdrState($pdo));
    $addOther(null);
    $pdo->prepare('UPDATE `fileDeleteQueue` SET `fdqPathName` = ?')->execute([$queued]);
    $ssh->names = [];
    fdrRun($ssh, $log);
    $t->check(
        "(w) that image is deleted for good ($what): the files go (" . json_encode($ssh->deleted) . ')',
        ["10.9.0.1 /images/$queued", "10.9.0.2 /images/$queued"] === $ssh->deleted && '4' === fdrState($pdo)
    );
}
foreach (['img10', 'other/img1', '/'] as $path) {
    $addOther(null);
    $pdo->exec('DELETE FROM `deletedObjects`');
    binImage($pdo, 12, 'binned', $path, 2);
    fdrRun($ssh, $log);
    $t->check("(w) Recently Deleted has the path $path: the files go", $bothGone === $ssh->deleted && '4' === fdrState($pdo));
}
// It comes back between the read of the live images and that of the entries.
// The first read is the one for the machine of the node.
foreach ([0, 1] as $read) {
    $addOther(null);
    $pdo->exec('DELETE FROM `deletedObjects`');
    BinReadStatement::arm($pdo, $read, static function () use ($pdo) {
        $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (12, 'restored', 'img1')");
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (12, 2, 1)');
    });
    fdrRun($ssh, $log);
    $ran = BinReadStatement::disarm();
    $t->check("(w) a restore during the check, before read $read: the files stay", $ran && [] === $ssh->deleted && '4' === fdrState($pdo));
}
// An older copy of an image in Recently Deleted is not one of no image.
$addOther('img1');
binImage($pdo, 5, 'its owner', 'elsewhere', 2);
$ssh->names = ['10.9.0.1' => ['img1.movetmp.img5.gen1', 'img1.movetmp.img6.gen1']];
$text = fdrRun($ssh, $log);
$t->check(
    "(w) the older copy of an image in Recently Deleted is not named ($text)",
    false !== strpos($text, 'stay on n1 too: /images/img1.movetmp.img6.gen1' . "\n")
);
$ssh->names = [];
$pdo->exec('DELETE FROM `deletedObjects`');
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 12');

// (u) the log names when an item that waits is due (#3772). Each case is
// [the wait, how long ago the item was queued, what the log says], in
// seconds. The 30 seconds of margin keep a slow run from rounding down.
foreach ([
    'queued an hour ago with a wait of four' => [14400, 3570, 'in 3 hours from now'],
    'due on another day' => [176400, 60, 'in 2 days from now'],
    'due in under a minute' => [3600, 3570, 'moments from now']
] as $what => list($wait, $ago, $due)) {
    fdrSeed($pdo);
    FogTestHarness::setStatic('FOGService', 'zzz', $wait);
    fdrQueuedAgo($pdo, $ago);
    $text = fdrRun($ssh, $log);
    $t->check("(u) $what: the log says \"$due\" ($text)", false !== strpos($text, "we will wait on completing $due."));
    $t->check("(u) $what: the item still waits", [] === $ssh->deleted && '1' === fdrState($pdo));
}
fdrSeed($pdo);
FogTestHarness::setStatic('FOGService', 'zzz', 14400);
fdrQueuedAgo($pdo, 14460);
fdrRun($ssh, $log);
$t->check('(u) an item past its time is deleted', [] !== $ssh->deleted && '4' === fdrState($pdo));

// img2 falls due while the pass deletes img1, which takes 11 seconds here.
// This pass still waits on img2, and must not name a past time for it.
fdrSeed($pdo);
$pdo->exec(
    'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqCreateDate`,'
    . ' `fdqCreateBy`, `fdqState`, `fdqPathType`) VALUES '
    . "('img2', 1, '2000-01-01 00:00:00', 'tester', 1, 'Image')"
);
fdrQueuedAgo($pdo, 14390);
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqCreateDate` = '2000-01-01 00:00:00' WHERE `fdqPathName` = 'img1'");
$ssh->during = function () use ($ssh) {
    $ssh->during = null;
    sleep(11);
};
$text = fdrRun($ssh, $log);
$ssh->during = null;
$t->check(
    "(u) an item that fell due during the pass is \"moments from now\" ($text)",
    false !== strpos($text, 'we will wait on completing moments from now.')
        && [] === preg_grep('/img2/', $ssh->deleted)
);

fdrSeed($pdo);
FogTestHarness::setStatic('FOGService', 'zzz', 0);
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID)
    VALUES (1001, 1, '/pool/a', '/sftp/a', 1, 0, 'test-a'), (1002, 2, '/pool/b', '/sftp/b', 1, 1, 'test-b')");
$queueID = (int)$pdo->query('SELECT fdqID FROM fileDeleteQueue')->fetchColumn();
$pdo->exec("UPDATE fileDeleteQueue SET fdqTargetsBound = 1 WHERE fdqID = $queueID");
\FOG\Util\StoragePaths::bindDeleteTargets($queueID, 0, 1);
$t->check('each bound target records its original pool and root', [
    '1:1001:test-a:/sftp/a',
    '2:1002:test-b:/sftp/b',
] === $pdo->query("SELECT CONCAT_WS(':', fdtNodeID, fdtPoolID, fdtUUID, fdtRoot)
    FROM fileDeleteTargets ORDER BY fdtNodeID")->fetchAll(\PDO::FETCH_COLUMN));
$ssh->verifiedPools = ['/pool/a' => ['/sftp/a', 'test-a'], '/pool/b' => ['/sftp/b', 'wrong-uuid']];
$text = fdrRun($ssh, $log);
$t->check('a mounted disabled pool finishes while the wrong UUID keeps its target queued',
    ['10.9.0.1 /sftp/a/img1'] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, '/pool/b'));
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/replacement' WHERE snpID = 1002");
$ssh->verifiedPools['/pool/b'] = ['/sftp/b', 'test-b'];
$text = fdrRun($ssh, $log);
$t->check('a changed alias prevents the retry and the completed target is left alone',
    [] === $ssh->deleted && '1' === fdrState($pdo));
$t->check("the log names the image, the node and the folder, and says that the delete can be canceled ($text)",
    false !== strpos($text, 'Not deleting image folder img1 on n2: the storage folder /sftp/b ')
    && false !== strpos($text, 'You can cancel the queued delete') && false === strpos($text, '1002'));
$pdo->exec("UPDATE storageNodePaths SET snpFtpPath = '/sftp/b' WHERE snpID = 1002");
fdrRun($ssh, $log);
$t->check('the retry uses only the restored original target and completion drops both bindings',
    ['10.9.0.2 /sftp/b/img1'] === $ssh->deleted && '4' === fdrState($pdo)
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM fileDeleteTargets')->fetchColumn());

// The pools of the checks below: node 1 has /pool/a as its default and
// /pool/c, node 2 has /pool/b as its default.
$poolC = "INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)
    VALUES (1003, 1, '/pool/c', '/sftp/c', 1, 'test-c')";
$pdo->exec($poolC);
$ssh->verifiedPools['/pool/c'] = ['/sftp/c', 'test-c'];
$targets = static function () use ($pdo): array {
    return $pdo->query("SELECT CONCAT_WS(':', fdtNodeID, fdtPoolID, fdtUUID, fdtRoot)
        FROM fileDeleteTargets ORDER BY fdtNodeID")->fetchAll(\PDO::FETCH_COLUMN);
};
// Seeds the queued row of img1 again, with its targets, and no image.
$bound = static function (bool $withTargets = true) use ($pdo): int {
    fdrSeed($pdo);
    foreach (['fileDeleteTargets', 'images', 'imageGroupAssoc', 'imageOnNode', 'deletedObjects'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $id = (int)$pdo->query('SELECT fdqID FROM fileDeleteQueue')->fetchColumn();
    $pdo->exec("UPDATE fileDeleteQueue SET fdqTargetsBound = 1 WHERE fdqID = $id");
    if ($withTargets) {
        \FOG\Util\StoragePaths::bindDeleteTargets($id, 0, 1);
    }
    return $id;
};
$image = static function (int $id, string $name, int $group, ?int $pool = null) use ($pdo): void {
    $pdo->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES ($id, '$name', 'img1')");
    $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES ($id, $group, 1)");
    if (null !== $pool) {
        $pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES ($id, 1, $pool)");
    }
};

// Node 1 is in another group since the delete was queued. Its new group has an
// image with that path, so the folder in the pool of node 2 stays too (#4176).
$bound();
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'g2')");
$pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 1');
$image(12, 'twin', 2);
$text = fdrRun($ssh, $log);
$t->check("a node that moved: the folder of a live image of its new group stays ($text)",
    [] === $ssh->deleted && '4' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image twin (id 12) still uses it.')
    && false !== strpos($text, 'Not deleting image folder /sftp/b/img1 on n2: image twin (id 12) has the image path img1.'));
$bound();
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'g2')");
$pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 1');
binImage($pdo, 12, 'twin', 'img1', 2);
$text = fdrRun($ssh, $log);
$t->check("a node that moved: the folder of an image of its new group in Recently Deleted stays, and the row waits ($text)",
    [] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, 'on n1: image twin (id 12) in Recently Deleted still needs it.'));
$pdo->exec('DELETE FROM deletedObjects');
fdrRun($ssh, $log);
$t->check('a node that moved: with nothing in its new group the folder goes',
    ['10.9.0.1 /sftp/a/img1', '10.9.0.2 /sftp/b/img1'] === $ssh->deleted && '4' === fdrState($pdo));

// The same with an image that has another pool there, or none of its own on a
// default that changed: nothing proves that its files are not in this folder.
foreach ([1003, null] as $pool) {
    $bound();
    $pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'g2')");
    $pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 1');
    $image(12, 'twin', 2, $pool);
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = 1001');
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 1003');
    $text = fdrRun($ssh, $log);
    $t->check("a node that moved: an image of its new group in another pool keeps the folder, and the row waits ($text)",
        [] === $ssh->deleted && '1' === fdrState($pdo)
        && false !== strpos($text, 'Not deleting image folder img1 on n1: image twin (id 12) still uses it.'));
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = 1003');
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 1001');
}

// Another storage node record of the machine of node 1, with a pool of its own
// that is not this folder: an image of its group keeps the folder too.
$bound();
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'g2')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmHostname, ngmRootPath, ngmFTPPath, ngmIsEnabled)
    VALUES (9, 'n1again', 2, '10.9.0.1', '/other', '/other', '0')");
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID)
    VALUES (1009, 9, '/pool/d', '/sftp/d', 1, 1, 'test-d')");
$image(12, 'twin', 2);
$text = fdrRun($ssh, $log);
$t->check("a second record of the machine: an image of its group keeps the folder, and the row waits ($text)",
    [] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image twin (id 12) still uses it.'));
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = 1009');
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 9');

// A new image has the same path in another pool of node 1. On node 2 it has
// the same pool as the deleted one.
$bound();
$image(13, 'again', 1, 1003);
$ssh->names = ['10.9.0.1' => ['img1.movetmp']];
$text = fdrRun($ssh, $log);
$t->check("an image in another pool: its path stays in the old pool, and the row waits ($text)",
    [] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image again (id 13) still uses it.')
    && false !== strpos($text, 'Not deleting image folder img1 on n2: image again (id 13) still uses it.'));
$pdo->exec('DELETE FROM images');
fdrRun($ssh, $log);
$t->check('the folder and its copy in the old pool go when that image is gone',
    in_array('10.9.0.1 /sftp/a/img1', $ssh->deleted, true)
    && in_array('10.9.0.1 /sftp/a/img1.movetmp', $ssh->deleted, true) && '4' === fdrState($pdo));
$ssh->names = [];
$bound();
$image(13, 'again', 1, 1003);
$image(14, 'behind', 1, 1001);
$text = fdrRun($ssh, $log);
$t->check("a second image with the path in the old pool keeps the folder ($text)",
    [] === $ssh->deleted && '4' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image behind (id 14) still uses it.'));
$bound();
$image(13, 'again', 1, 1003);
$image(14, 'behind', 1, 1003);
$pdo->exec('UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = 14');
$text = fdrRun($ssh, $log);
$t->check("a second image whose pool is not known keeps the folder, and the row waits ($text)",
    [] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image again (id 13) still uses it.'));
// Not proven to be elsewhere: an image with no pool of its own, for the
// default can change after its capture, and a pool on the same filesystem,
// which can be the same folder by another name.
$bound();
$image(13, 'again', 1);
$pdo->exec('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = 1001');
$pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 1003');
$text = fdrRun($ssh, $log);
$t->check("an image on a default that changed keeps the folder, and the row waits ($text)",
    [] === $ssh->deleted && '1' === fdrState($pdo)
    && false !== strpos($text, 'Not deleting image folder img1 on n1: image again (id 13) still uses it.'));
$pdo->exec('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = 1003');
$pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 1001');
foreach (["'test-a'" => 'on the same filesystem', 'NULL' => 'with no recorded filesystem'] as $uuid => $what) {
    $bound();
    $image(13, 'again', 1, 1003);
    $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = $uuid WHERE snpID = 1003");
    $text = fdrRun($ssh, $log);
    $t->check("an image in a pool $what keeps the folder, and the row waits ($text)",
        [] === $ssh->deleted && '1' === fdrState($pdo)
        && false !== strpos($text, 'Not deleting image folder img1 on n1: image again (id 13) still uses it.'));
}
$pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = 'test-c' WHERE snpID = 1003");
// A target in the node's own folder names no pool: as before.
$id = $bound(false);
$pdo->exec("INSERT INTO fileDeleteTargets (fdtQueueID, fdtNodeID, fdtRoot) VALUES ($id, 1, '/images')");
$image(13, 'again', 1, 1003);
fdrRun($ssh, $log);
$t->check('a target in the folder of the node: an image with the path in a pool keeps it',
    [] === $ssh->deleted && '4' === fdrState($pdo));

// A queued delete keeps its pool until it ends.
$removal = static function (): string {
    try {
        \FOG\Util\StoragePaths::removePool(1, 1003);
        return '';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};
$hasPool = static function () use ($pdo): bool {
    return 1 === (int)$pdo->query('SELECT COUNT(*) FROM storageNodePaths WHERE snpID = 1003')->fetchColumn();
};
foreach (['completes', 'is canceled'] as $end) {
    $id = $bound(false);
    $pdo->exec("INSERT INTO fileDeleteTargets (fdtQueueID, fdtNodeID, fdtPoolID, fdtUUID, fdtRoot)
        VALUES ($id, 1, 1003, 'test-c', '/sftp/c')");
    $pdo->exec("UPDATE fileDeleteQueue SET fdqHoldDoID = 7 WHERE fdqID = $id");
    $text = $removal();
    $t->check("a held delete refuses the removal of its pool and names Recently Deleted ($text)",
        false !== strpos($text, 'Restore the image or delete it permanently in Recently Deleted')
        && false !== strpos($text, 'img1') && $hasPool());
    $pdo->exec("UPDATE fileDeleteQueue SET fdqHoldDoID = NULL WHERE fdqID = $id");
    $text = $removal();
    $t->check("a released delete refuses it too, and says where it is and that it runs by itself ($text)",
        false !== strpos($text, 'The files of the image img1 are in this storage pool') && false !== strpos($text, 'It runs by itself.')
        && false !== strpos($text, 'Task Management, tab Queued Path Deletions') && $hasPool());
    if ('completes' === $end) {
        fdrRun($ssh, $log);
        $t->check('the delete completes in that pool', ['10.9.0.1 /sftp/c/img1'] === $ssh->deleted && '4' === fdrState($pdo));
    } else {
        (new \FOG\Managers\FileDeleteQueueManager())->cancel([$id]);
        $t->check('a cancel drops the targets', [] === $targets() && '5' === fdrState($pdo));
    }
    $text = $removal();
    $t->check("the pool can go when the delete $end ($text)", '' === $text && !$hasPool());
    $pdo->exec($poolC);
}

// The flag, not the number of targets, says that a row is bound.
$bound(false);
fdrRun($ssh, $log);
$t->check('a bound row with no target left deletes nothing and is done', [] === $ssh->deleted && '4' === fdrState($pdo));

// A bound row cannot be edited to name other files.
$id = $bound();
foreach (['path' => 'img2', 'storagegroupID' => 2, 'pathtype' => 'Snapin', 'stateID' => 4] as $field => $value) {
    $code = 0;
    try {
        (new \FOG\Items\FileDeleteQueue($id))->set($field, $value)->save();
    } catch (\RuntimeException $e) {
        $code = $e->getCode();
    }
    $t->check("save() refuses another $field of a bound row ($code)", 409 === $code && '1:img1:Image:1' === $pdo->query(
        "SELECT CONCAT_WS(':', fdqStorageGroupID, fdqPathName, fdqPathType, fdqState) FROM fileDeleteQueue"
    )->fetchColumn());
}

// The delete of an image binds the pool that is set for it.
$bound(false);
$image(15, 'placed', 1, 1003);
\FOG\Items\FileDeleteQueue::queueHeld('Image', 'img1', 1, 7, 15);
$t->check('queueHeld() binds the pool set for the image, and the default on the other node (' . implode(' ', $targets()) . ')',
    ['1:1003:test-c:/sftp/c', '2:1002:test-b:/sftp/b'] === $targets());

// A node that is off, or gone, since the delete was queued.
$bound();
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 2");
fdrRun($ssh, $log);
$t->check('a disabled node is left alone and the row is done',
    ['10.9.0.1 /sftp/a/img1'] === $ssh->deleted && '4' === fdrState($pdo));
$bound();
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
\FOG\Router\Route::deletemass('storagenode', ['id' => [2]]);
$t->check('the delete of a node drops its target', ['1:1001:test-a:/sftp/a'] === $targets());
fdrRun($ssh, $log);
$t->check('a removed node does not hold up the row',
    ['10.9.0.1 /sftp/a/img1'] === $ssh->deleted && '4' === fdrState($pdo));

// A second run of the schema step changes nothing. Last: it adds the keys.
$bound();
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-file-delete-targets.php';
$seen = [];
foreach (['first', 'second'] as $run) {
    \FOG\Db\DatabaseManager::forgetTableColumns();
    foreach ($step['run']() as $statement) {
        is_callable($statement) ? $statement() : $pdo->exec($statement);
    }
    $seen[$run] = [$targets()];
    foreach (['fileDeleteQueue', 'fileDeleteTargets'] as $table) {
        $seen[$run][] = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(\PDO::FETCH_NUM)[1];
        $seen[$run][] = $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }
}
$t->check('a second run of the schema step changes nothing',
    $seen['first'] === $seen['second'] && 3 === substr_count($seen['first'][3], 'FOREIGN KEY') && 2 === count($seen['first'][0]));

$t->finish();
