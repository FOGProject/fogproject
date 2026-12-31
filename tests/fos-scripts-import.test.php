<?php
/**
 * The one-time import of the FOS scripts into the script store
 * (FOG\Util\FosScriptImport).
 *
 * This drives the real FosScriptImport::run() and importOne() and the real
 * FosScriptStore against a temp store. The outside world is replaced through
 * the io seams: the group list, the effective group, and an SFTP double that
 * implements the three calls the import makes (listDir, sftp_lstat,
 * readFile) over an in-memory tree with real mode bits. It checks:
 *
 *  - post-init comes from <path>/postinitscripts when that folder holds a
 *    regular fog.postinit, else from <path>/dev/postinitscripts;
 *  - post-download comes from <path>/postdownloadscripts;
 *  - the files arrive byte for byte, nested folders included, mode 0640;
 *  - a symlink, a FIFO, a device, a socket, a control-character name and a
 *    file over 16 MiB are skipped and counted, never read, and a symlink is
 *    never followed (readFile is not called for it);
 *  - a folder that is a symlink is not followed;
 *  - a tree over 1000 files or 64 MiB fails the group, with no folder left
 *    and the group in .import-pending;
 *  - a failed connection fails the group the same way, and the share double
 *    is never written;
 *  - an associated group that is not primary is not imported: its tree uses
 *    the primary's set;
 *  - a group with a folder is left alone; the .import-done marker stops a
 *    second run; the report file holds each file and its sha256;
 *  - a file whose newest revision differs is marked "changed outside the
 *    editor";
 *  - importOne() imports one group and clears its pending mark;
 *  - a failed and a good import change the list through
 *    FosScriptStore::changePending(), which writes nothing when the list
 *    already has the change.
 *
 * Usage: php tests/fos-scripts-import.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fos-scripts-import');

use FOG\Util\FosScriptImport;
use FOG\Util\FosScriptStore;

/**
 * An SFTP double over a map of path => [mode, size, data].
 */
class ImportFakeSsh
{
    /** @var array path => ['mode' => int, 'data' => string, 'size' => int] */
    public $nodes = [];
    /** @var string[] paths readFile() was called for */
    public $reads = [];
    /** @var string[] anything that tried to change the share */
    public $writes = [];

    /**
     * @param string $path The path.
     * @param string $data The content.
     *
     * @return void
     */
    public function file($path, $data)
    {
        $this->nodes[$path] = ['mode' => 0100644, 'data' => $data, 'size' => strlen($data)];
    }
    /**
     * @param string $path The path.
     * @param int    $size The size it claims.
     *
     * @return void
     */
    public function bigFile($path, $size)
    {
        $this->nodes[$path] = ['mode' => 0100644, 'data' => '', 'size' => $size];
    }
    /**
     * @param string $path The path.
     * @param int    $type The S_IF* bits.
     *
     * @return void
     */
    public function special($path, $type)
    {
        $this->nodes[$path] = ['mode' => $type | 0644, 'data' => '', 'size' => 0];
    }
    /**
     * @param string $path The folder.
     *
     * @return void
     */
    public function dir($path)
    {
        $this->nodes[$path] = ['mode' => 040755, 'data' => '', 'size' => 0];
    }
    /**
     * @param string $path The path.
     *
     * @return array|false
     */
    public function sftp_lstat($path)
    {
        return isset($this->nodes[$path])
            ? ['mode' => $this->nodes[$path]['mode'], 'size' => $this->nodes[$path]['size']]
            : false;
    }
    /**
     * @param string $dir The folder.
     *
     * @return array|null
     */
    public function listDir($dir)
    {
        if (!isset($this->nodes[$dir]) || 040000 !== ($this->nodes[$dir]['mode'] & 0170000)) {
            return null;
        }
        $out = [];
        foreach (array_keys($this->nodes) as $p) {
            if (0 === strpos($p, $dir . '/') && false === strpos(substr($p, strlen($dir) + 1), '/')) {
                $out[] = substr($p, strlen($dir) + 1);
            }
        }
        return $out;
    }
    /**
     * @param string $path The path.
     * @param int    $max  The most bytes.
     *
     * @return string|false
     */
    public function readFile($path, $max)
    {
        $this->reads[] = $path;
        return isset($this->nodes[$path]) ? substr($this->nodes[$path]['data'], 0, $max) : false;
    }
    /**
     * Any write to the share is a failure of the test.
     *
     * @param string $name The method.
     * @param array  $args The arguments.
     *
     * @return mixed
     */
    public function __call($name, $args)
    {
        $this->writes[] = $name;
        return false;
    }
}

$t = new FogChecks();

$base = sys_get_temp_dir() . '/fos-scripts-import-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
$rmTree = function (string $p) use (&$rmTree): void {
    if (is_link($p) || (file_exists($p) && !is_dir($p))) {
        @unlink($p);
        return;
    }
    if (!is_dir($p)) {
        return;
    }
    @chmod($p, 0700);
    foreach (scandir($p) ?: [] as $n) {
        if ('.' !== $n && '..' !== $n) {
            $rmTree($p . '/' . $n);
        }
    }
    @rmdir($p);
};
register_shutdown_function(function () use ($rmTree, $base) {
    $rmTree($base);
});
$fresh = function () use ($base): string {
    $s = $base . '/store-' . bin2hex(random_bytes(3));
    mkdir($s, 0777, true);
    FosScriptStore::useRoot($s);
    return $s;
};

// The share of the master node of every group: /images/ on the node.
$mkShare = function () {
    $s = new ImportFakeSsh();
    $s->dir('/images');
    $s->dir('/images/dev');
    $s->dir('/images/dev/postinitscripts');
    $s->file('/images/dev/postinitscripts/fog.postinit', "#!/bin/bash\necho init\n");
    $s->dir('/images/postdownloadscripts');
    $s->file('/images/postdownloadscripts/fog.postdownload', "#!/bin/bash\necho down\n");
    $s->dir('/images/postdownloadscripts/sub');
    $s->file('/images/postdownloadscripts/sub/helper.sh', "helper\x00binary\xff");
    return $s;
};
$ssh = $mkShare();
/**
 * The scenario state the seams read. Static, so that phpstan reads the
 * arrays as the open maps they are.
 */
class ImportWorld
{
    /** @var array<int, string> group id => the reason its connection fails */
    public static $connectFail = [];
    /** @var int the SFTP objects closed */
    public static $closed = 0;
    /** @var array<string, array<int, int>> tree => group id => the group whose set it uses */
    public static $effective = [];
    /** @var array<string, string> tree/name/group => the newest revision hash */
    public static $newest = [];
}
$io = function (array $groups) use (&$ssh) {
    return [
        'groups' => function () use ($groups): array {
            return $groups;
        },
        'effective' => function (int $g, string $tree): int {
            return ImportWorld::$effective[$tree][$g] ?? $g;
        },
        'connect' => function (int $g) use (&$ssh): array {
            if (isset(ImportWorld::$connectFail[$g])) {
                throw new \RuntimeException(ImportWorld::$connectFail[$g]);
            }
            return [$ssh, '/images/', 'node' . $g];
        },
        'close' => function ($s): void {
            ImportWorld::$closed++;
        },
        'newestHash' => function (string $tree, string $name, int $g): ?string {
            return ImportWorld::$newest[$tree . '/' . $name . '/' . $g] ?? null;
        },
        'now' => function (): int {
            return 1800000000;
        },
    ];
};

// ---------------------------------------------------------------------------
// The brief's case: only dev/postinitscripts exists.
// ---------------------------------------------------------------------------
$store = $fresh();
$r = FosScriptImport::run($io([1]));
$t->check('run() ran and imported group 1', $r['ran'] && [1] === $r['imported'] && [] === $r['failed']);
$t->check(
    'post-init comes from dev/postinitscripts when postinitscripts has no fog.postinit',
    "#!/bin/bash\necho init\n" === file_get_contents($store . '/1/postinit/fog.postinit')
);
$t->check(
    'post-download comes from postdownloadscripts, nested folders and binary bytes intact',
    "#!/bin/bash\necho down\n" === file_get_contents($store . '/1/postdownload/fog.postdownload')
    && "helper\x00binary\xff" === file_get_contents($store . '/1/postdownload/sub/helper.sh')
);
$t->check(
    'an imported file is mode 0640',
    0640 === (fileperms($store . '/1/postdownload/fog.postdownload') & 0777)
);
$t->check('the done marker is written', is_file($store . '/' . FosScriptStore::DONE));
$reports = glob($store . '/IMPORT-REPORT-*.txt');
$report = count($reports) > 0 ? (string)file_get_contents($reports[0]) : '';
$t->check(
    'the report names each file with its sha256 and the source folder',
    1 === count($reports)
    && false !== strpos($report, hash('sha256', "#!/bin/bash\necho init\n"))
    && false !== strpos($report, '/images/dev/postinitscripts')
    && false !== strpos($report, 'sub/helper.sh')
    && false !== strpos($report, '1 group(s) imported, 0 group(s) not imported')
);
$t->check('the share double saw no write', [] === $ssh->writes);
$t->check('the SFTP object was closed once per group', 1 === ImportWorld::$closed);
$t->check('no temporary import folder is left', [] === glob($store . '/.import-[0-9]*'));

// A second run does nothing.
$before = $ssh->reads;
$r = FosScriptImport::run($io([1, 2]));
$t->check(
    'a second run does nothing once the done marker exists',
    !$r['ran'] && !is_dir($store . '/2') && $before === $ssh->reads
);

// ---------------------------------------------------------------------------
// postinitscripts wins when it holds a regular fog.postinit.
// ---------------------------------------------------------------------------
$store = $fresh();
$ssh = $mkShare();
$ssh->dir('/images/postinitscripts');
$ssh->file('/images/postinitscripts/fog.postinit', 'top');
FosScriptImport::run($io([1]));
$t->check(
    'post-init comes from postinitscripts when it holds a regular fog.postinit',
    'top' === file_get_contents($store . '/1/postinit/fog.postinit')
);
$store = $fresh();
$ssh = $mkShare();
$ssh->dir('/images/postinitscripts');
$ssh->special('/images/postinitscripts/fog.postinit', 0120000);
FosScriptImport::run($io([1]));
$t->check(
    'a fog.postinit that is a symlink does not select postinitscripts',
    "#!/bin/bash\necho init\n" === file_get_contents($store . '/1/postinit/fog.postinit')
);

// ---------------------------------------------------------------------------
// Skipped kinds.
// ---------------------------------------------------------------------------
$store = $fresh();
$ssh = $mkShare();
$d = '/images/postdownloadscripts';
$ssh->special($d . '/link', 0120000);
$ssh->special($d . '/fifo', 0010000);
$ssh->special($d . '/chr', 0020000);
$ssh->special($d . '/blk', 0060000);
$ssh->special($d . '/sock', 0140000);
$ssh->file($d . '/bad' . "\x01" . 'name', 'x');
$ssh->bigFile($d . '/huge', 16777217);
$ssh->bigFile($d . '/exact', 16777216);
$ssh->nodes[$d . '/exact']['data'] = str_repeat('e', 16777216);
$r = FosScriptImport::run($io([1]));
$t->check(
    'every skipped kind is absent from the store',
    [] === array_diff(
        scandir($store . '/1/postdownload'),
        ['.', '..', 'fog.postdownload', 'sub', 'exact']
    )
);
$t->check('a file of exactly 16 MiB is imported', 16777216 === filesize($store . '/1/postdownload/exact'));
$t->check(
    'readFile was never called for a skipped entry',
    [] === array_intersect(
        $ssh->reads,
        [$d . '/link', $d . '/fifo', $d . '/chr', $d . '/blk', $d . '/sock', $d . '/huge', $d . '/bad' . "\x01" . 'name']
    )
);
$text = implode("\n", $r['lines']);
$t->check(
    'the report counts each skip by kind',
    false !== strpos($text, 'not imported:')
    && false !== strpos($text, '1 symlink') && false !== strpos($text, '1 FIFO')
    && false !== strpos($text, '1 character device') && false !== strpos($text, '1 block device')
    && false !== strpos($text, '1 socket') && false !== strpos($text, '1 name with a control character')
    && false !== strpos($text, '1 file over 16 MiB')
);

// A folder that is a symlink is not followed.
$store = $fresh();
$ssh = $mkShare();
$ssh->nodes[$d] = ['mode' => 0120777, 'data' => '', 'size' => 0];
foreach (array_keys($ssh->nodes) as $p) {
    if (0 === strpos($p, $d . '/')) {
        unset($ssh->nodes[$p]);
    }
}
$r = FosScriptImport::run($io([1]));
$t->check(
    'a postdownloadscripts folder that is a symlink is not followed: an empty tree, counted',
    [1] === $r['imported'] && [] === glob($store . '/1/postdownload/*')
    && false !== strpos(implode("\n", $r['lines']), '1 symlink')
    && [] === array_filter($ssh->reads, function ($p) use ($d) {
        return 0 === strpos($p, $d);
    })
);

// ---------------------------------------------------------------------------
// A missing folder gets the starter script.
// ---------------------------------------------------------------------------
$store = $fresh();
$ssh = new ImportFakeSsh();
$ssh->dir('/images');
FosScriptImport::run($io([1]));
$t->check(
    'a node with no script folders gets the starter scripts',
    FosScriptStore::starter('postinit') === file_get_contents($store . '/1/postinit/fog.postinit')
    && FosScriptStore::starter('postdownload') === file_get_contents($store . '/1/postdownload/fog.postdownload')
);

// ---------------------------------------------------------------------------
// Failures fail closed.
// ---------------------------------------------------------------------------
$store = $fresh();
$ssh = $mkShare();
ImportWorld::$connectFail = [2 => 'the SSH connection to 10.0.0.2 failed'];
$r = FosScriptImport::run($io([1, 2, 3]));
$t->check(
    'a group whose connection fails is not imported, the others are',
    [1, 3] === $r['imported'] && [2] === $r['failed'] && !file_exists($store . '/2')
);
$t->check('the failed group is listed in .import-pending', [2] === FosScriptStore::pending());
$t->check(
    'the report says what failed and how to retry, and names no password',
    false !== strpos(implode("\n", $r['lines']), 'Group 2 was not imported: the SSH connection to 10.0.0.2 failed')
    && false !== strpos(implode("\n", $r['lines']), 'Import from the master node')
);
ImportWorld::$connectFail = [];

// The cap: 1001 files fails the group.
$store = $fresh();
$ssh = $mkShare();
for ($i = 0; $i < 1001; $i++) {
    $ssh->file(sprintf('%s/f%04d', $d, $i), 'x');
}
$r = FosScriptImport::run($io([1]));
$t->check(
    'a tree over 1000 files fails the group: no folder, listed pending, no partial copy',
    [1] === $r['failed'] && !file_exists($store . '/1') && [] === glob($store . '/.import-[0-9]*')
    && [1] === FosScriptStore::pending()
);
$t->check(
    'the failure report holds one line for the group, and lists no file of a tree that did copy',
    2 === count($r['lines']) && false === strpos(implode("\n", $r['lines']), 'sha256')
);
// 64 MiB in total fails the group too.
$store = $fresh();
$ssh = $mkShare();
for ($i = 0; $i < 5; $i++) {
    $ssh->nodes[$d . '/p' . $i] = ['mode' => 0100644, 'data' => str_repeat('p', 15 * 1048576), 'size' => 15 * 1048576];
}
$r = FosScriptImport::run($io([1]));
$t->check('75 MiB in total fails the group', [1] === $r['failed'] && !file_exists($store . '/1'));

// A short read fails the group.
$store = $fresh();
$ssh = $mkShare();
$ssh->nodes[$d . '/fog.postdownload']['size'] = 99;
$r = FosScriptImport::run($io([1]));
$t->check('a file that reads short fails the group', [1] === $r['failed'] && !file_exists($store . '/1'));

// ---------------------------------------------------------------------------
// The per-tree effective group.
// ---------------------------------------------------------------------------
$store = $fresh();
$ssh = $mkShare();
// Group 3 is an associated, non-primary group for post-init (primary 2); for
// post-download every group uses its own set.
ImportWorld::$effective = ['postinit' => [3 => 2]];
$r = FosScriptImport::run($io([2, 3]));
$t->check(
    'a group that uses another set for a tree gets an empty folder for that tree, and its own for the other',
    [2, 3] === $r['imported']
    && [] === glob($store . '/3/postinit/*')
    && is_file($store . '/3/postdownload/fog.postdownload')
    && is_file($store . '/2/postinit/fog.postinit')
);
// A group that uses another group's set for both trees is not imported.
$store = $fresh();
ImportWorld::$effective = ['postinit' => [3 => 2], 'postdownload' => [3 => 2]];
$r = FosScriptImport::run($io([2, 3]));
$t->check(
    'a group that uses the primary set for both trees is left for the installer folders',
    [2] === $r['imported'] && !file_exists($store . '/3')
);
ImportWorld::$effective = [];

// A read of the set that failed (#4530): the own set would be a guess, so
// nothing is imported and the group stays pending.
$unread = ['effective' => function (int $g, string $tree): int {
    if ('postinit' === $tree) {
        throw new \RuntimeException('not read');
    }
    return 2;
}];
$store = $fresh();
$ssh = $mkShare();
try {
    $r = FosScriptImport::run($unread + $io([3]));
} catch (\RuntimeException $e) {
    $r = ['failed' => [], 'imported' => [], 'lines' => ['']];
}
$t->check(
    'a group whose set could not be read is not imported, and is listed pending',
    [3] === $r['failed'] && [] === $r['imported'] && !file_exists($store . '/3')
    && [3] === FosScriptStore::pending() && [] === $ssh->reads
    && false !== strpos($r['lines'][0], 'could not be read')
);
try {
    $r = FosScriptImport::importOne(3, $unread + $io([3]));
} catch (\RuntimeException $e) {
    $r = ['ok' => true];
}
$t->check(
    'importOne() does not import it either',
    !$r['ok'] && !file_exists($store . '/3') && [3] === FosScriptStore::pending()
);

// The real reads of the other seams, on a database that fails for one table.
$db = FogTestHarness::fakeDb();
$fails = 'no table yet';
$db->responder = function ($sql) use (&$fails) {
    if (false !== strpos($sql, $fails)) {
        FOG\Db\PDODB::$failedQueries++;
        return [];
    }
    return null;
};
$without = function (string $seam) use ($io): array {
    $all = $io([1]);
    unset($all[$seam]);
    return $all;
};
// The group list. import_fos_scripts.php exits 1 for ran=false with a line.
$store = $fresh();
$ssh = $mkShare();
$fails = '`nfsGroups`';
$r = FosScriptImport::run($without('groups'));
$t->check(
    'a failed read of the group list runs nothing, and says so in one line',
    !$r['ran'] && 1 === count($r['lines']) && false !== strpos($r['lines'][0], 'could not be read')
);
$t->check('and leaves the store as it was: no marker, no folder, no list', ['.', '..'] === scandir($store));
$r = FosScriptImport::run($io([1]));
$t->check('so the next run imports', $r['ran'] && [1] === $r['imported']);
// The master node, and the newest revision that the report compares with.
foreach (['connect' => '`nfsGroups`', 'newestHash' => 'storageScriptRevisions'] as $seam => $fails) {
    $store = $fresh();
    $ssh = $mkShare();
    $r = FosScriptImport::run($without($seam));
    $t->check(
        "a failed read in $seam fails the group, and names the database",
        [1] === $r['failed'] && [1] === FosScriptStore::pending() && !file_exists($store . '/1')
        && false !== strpos($r['lines'][0], 'database could not be read. The share')
    );
}
$db->responder = null;

// A group with a folder is left alone.
$store = $fresh();
mkdir($store . '/1/postinit', 0777, true);
mkdir($store . '/1/postdownload', 0777, true);
file_put_contents($store . '/1/postinit/mine.sh', 'mine');
$ssh = $mkShare();
$r = FosScriptImport::run($io([1]));
$t->check(
    'a group that already has a folder is not touched and not read',
    'mine' === file_get_contents($store . '/1/postinit/mine.sh') && [] === $ssh->reads && [] === $r['imported']
);

// A store that does not exist: nothing runs.
FosScriptStore::useRoot($base . '/nowhere');
$r = FosScriptImport::run($io([1]));
$t->check('a missing store runs nothing and says so', !$r['ran'] && false !== strpos($r['lines'][0], 'does not exist') && !file_exists($base . '/nowhere'));

// The editor line: a changed file is marked.
$store = $fresh();
$ssh = $mkShare();
ImportWorld::$newest = ['postdownload/fog.postdownload/1' => str_repeat('0', 64)];
$r = FosScriptImport::run($io([1]));
$marked = array_values(array_filter($r['lines'], function ($l) {
    return false !== strpos($l, 'changed outside the editor');
}));
$t->check(
    'a file whose newest revision hash differs is marked as changed outside the editor',
    1 === count($marked) && false !== strpos($marked[0], 'fog.postdownload')
);
ImportWorld::$newest = [];

// importOne().
$store = $fresh();
$ssh = $mkShare();
FosScriptStore::setPending([1, 4]);
$r = FosScriptImport::importOne(1, $io([1]));
$t->check(
    'importOne() imports one group and clears its pending mark only',
    $r['ok'] && is_file($store . '/1/postdownload/fog.postdownload') && [4] === FosScriptStore::pending()
);
$r = FosScriptImport::importOne(1, $io([1]));
$t->check('importOne() refuses a group that already has folders', !$r['ok'] && [] === $r['lines']);
ImportWorld::$connectFail = [5 =>'the group has no master node'];
$r = FosScriptImport::importOne(5, $io([5]));
$t->check(
    'importOne() of a failing group leaves no folder and lists it pending',
    !$r['ok'] && !file_exists($store . '/5') && in_array(5, FosScriptStore::pending(), true)
);

// A good and a failed import in one run, with other groups in the list. Then
// each of the three callers with a list that has the change already: the file
// stays the same file, so the change went through changePending().
$store = $fresh();
$ssh = $mkShare();
FosScriptStore::setPending([4, 9]);
ImportWorld::$connectFail = [5 => 'the group has no master node'];
FosScriptImport::run($io([1, 5]));
$t->check(
    'run() adds the failed group to the list and keeps the others in order',
    "4\n5\n9\n" === file_get_contents($store . '/' . FosScriptStore::PENDING)
);
$inode = function () use (&$store): int {
    clearstatcache();
    return (int)fileinode($store . '/' . FosScriptStore::PENDING);
};
$before = $inode();
FosScriptImport::importOne(5, $io([5]));
$t->check('importOne() of a failing group that is in the list writes no new list', $before === $inode());
$r = FosScriptImport::importOne(2, $io([2]));
$t->check('importOne() of a good group that is not in the list writes no new list', $r['ok'] && $before === $inode());
unlink($store . '/' . FosScriptStore::DONE);
$r = FosScriptImport::run($io([5]));
$t->check('run() with a failed group that is in the list writes no new list', [5] === $r['failed'] && $before === $inode());

// The import never opens a path it was not given: no write to the share at all.
$t->check('no case wrote to the share double', [] === $ssh->writes);

$t->finish();
