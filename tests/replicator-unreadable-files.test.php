<?php
/**
 * What the replicator cannot read costs no copy, and names are text (#3475).
 *
 *  - A file the source cannot read is logged and skipped. Its copy on the
 *    target stays, it starts no transfer, and lftp leaves it out when
 *    another file starts one: lftp removes a larger target file before it
 *    opens the source.
 *  - The names 01, 1, 1e3, 1000 and 0 are five files.
 *  - A target folder that cannot be listed deletes nothing and sends nothing.
 *    An empty folder and a folder that is not there yet are no failure.
 *  - A symlink whose target cannot be read is logged by its name.
 *  - An owner or a group name with a space is read from the listing.
 *  - A sync item keeps the target's file in the place of a symlink, and is
 *    not in sync when its folder was not read in full.
 *  - A storage node reads the login of a target again when it is refused
 *    (#3481).
 *
 * This runs the REAL replicateItems() (lifted by tests/lib/replicate-items-
 * harness.php), syncLocalFiles(), getHash() and listrecursive() on two real
 * folders. rawlist() answers what vsftpd 3.0.5 was seen to answer: a folder it
 * cannot read lists as its own line, and one that is not there lists nothing,
 * both with reply 226.
 *
 * Usage: php tests/replicator-unreadable-files.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicator-unreadable-files');

ReplicateItemsHarness::load(
    <<<'PHP'
    public static $owner = '1000     1000    ';
    // Folders the server cannot open, and folders whose LIST fails.
    public static $closed = [];
    public static $broken = [];
    // Passwords the server refuses.
    public static $refused = [];
    // What size() answers in place of the size.
    public static $size = null;
    public $logins = [];
    public $failure = '';
    public $deleted = [];
    public $cwd = '';
    public $_link;
    public function connect() {
        $this->_link = $this;
        $this->logins[] = $this->username . ':' . $this->password;
        $this->failure = in_array($this->password, self::$refused, true) ? 'login' : '';
        return '' === $this->failure;
    }
    public function lastFailure() { return $this->failure; }
    public function chdirStub($p) { $this->cwd = $p; return true; }
    public function pwdStub() { return $this->cwd; }
    public function size($p) { return null !== self::$size ? self::$size : (is_file($p) ? filesize($p) : 0); }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; }
    public function rawlist($arg) {
        $all = 0 === strpos($arg, '-a ');
        $dir = $all ? substr($arg, 3) : $arg;
        if (in_array($dir, self::$broken, true)) { return false; }
        if (in_array($dir, self::$closed, true)) {
            return ['d---------    1 ' . self::$owner . '        2 Dec 23 12:34 ' . basename($dir)];
        }
        $lines = [];
        foreach (is_dir($dir) ? \scandir($dir) : [] as $name) {
            if (!$all && '.' === $name[0]) { continue; }
            $full = $dir . '/' . $name;
            $lines[] = sprintf(
                '%s    1 %s %8d Dec 23 12:34 %s',
                is_link($full) ? 'lrwxrwxrwx' : (is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--'),
                self::$owner,
                lstat($full)['size'],
                $name . (is_link($full) ? ' -> ' . readlink($full) : '')
            );
        }
        return $lines;
    }
PHP
);
// A file or a folder that this machine cannot read. The checks also run as
// root, who reads every file, so the mode cannot do it.
eval(
    <<<'PHP'
namespace FOGTest;
class Disk {
    public static $noOpen = [];
    public static $noRead = [];
    public static $noScan = [];
}
function fopen($p, $m) { return in_array($p, Disk::$noOpen, true) ? false : \fopen($p, $m); }
function fread($h, $n) {
    return in_array(stream_get_meta_data($h)['uri'], Disk::$noRead, true) ? false : \fread($h, $n);
}
// The hash of a target file, read over ftp:// in production.
function hash_file($algo, $p) { return @\hash_file($algo, preg_replace('~^ftp://[^/]*~', '', $p)); }
function scandir($p) { return in_array($p, Disk::$noScan, true) ? false : \scandir($p); }
PHP
);

use FOGTest\Disk;
use FOGTest\Ftp;
use FOGTest\NodeCredsCache;
use FOGTest\Svc;

$work = sys_get_temp_dir() . '/fog-runr-' . getmypid();
$mdir = $work . '/m-ftp';
$tdir = $work . '/t-ftp';
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});

/**
 * Runs the real method for one pair of folders.
 *
 * @param array         $here  The files of this node, name => bytes.
 * @param array|null    $there The files of the target; null for no folder.
 * @param callable|null $extra Changes the two folders before the run.
 * @param string        $type  Image or SyncPath.
 * @param bool          $delete Delete a file that only the target has.
 *
 * @return array starts, deleted, missing, log, stdin, ftp, state, error
 */
function run(array $here, $there, $extra = null, $type = 'Image', $delete = true)
{
    global $mdir, $tdir;
    foreach ([$mdir => $here, $tdir => $there] as $root => $files) {
        exec('rm -rf ' . escapeshellarg($root));
        mkdir(null === $files ? $root : "$root/img1", 0777, true);
        foreach ((array)$files as $name => $bytes) {
            @mkdir(dirname("$root/img1/$name"), 0777, true);
            file_put_contents("$root/img1/$name", $bytes);
            touch("$root/img1/$name", 1700000000);
        }
    }
    FileHashFakes::$rows = [];
    Disk::$noOpen = Disk::$noRead = Disk::$noScan = [];
    Ftp::$closed = Ftp::$broken = Ftp::$refused = [];
    Ftp::$size = null;
    clearstatcache(true);
    if ($extra) {
        $extra("$mdir/img1", "$tdir/img1");
    }
    clearstatcache(true);
    $mk = function ($id, $master, $path) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $path, 'snapinpath' => $path
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true, $mdir), 2 => $mk(2, false, $tdir)];
    $ftp = new Ftp();
    Svc::$FOGFTP = $ftp;
    Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    Svc::$out = [];
    Svc::$syncCalls = 0;
    \FOGTest\SyncStateManager::$rows = [];
    $svc = new Svc();
    $item = new \FOGTest\Item($type, ['id' => 7, 'name' => 'img1', 'path' => 'img1']);
    $error = '';
    try {
        @$svc->replicateItems(1, 1, $item, false, $delete);
    } catch (\Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    $gone = str_replace("$tdir/img1/", '', $ftp->deleted);
    sort($gone, SORT_STRING);
    $log = implode("\n", Svc::$out);
    preg_match_all('/File does not exist (.*)\(node2\)/', $log, $m);
    sort($m[1], SORT_STRING);
    return [
        'starts' => count($svc->started),
        'deleted' => $gone,
        'missing' => $m[1],
        'log' => $log,
        'synced' => false !== strpos($log, 'All files synced'),
        'stdin' => (string)($svc->startedStdin[0] ?? ''),
        'ftp' => $ftp,
        'state' => \FOGTest\SyncStateManager::$rows['syncpath|7|2'][0] ?? null,
        'error' => $error
    ];
}

$t = new FogChecks();

// ---------------------------------------------------------------------------
// A file the source cannot read.
// ---------------------------------------------------------------------------
$cases = [
    'the same size' => ['bbbb', 'BBBB'],
    'another size' => ['bbbb', 'BBBBBBBB'],
    'no copy on the target' => ['bbbb', null],
    'no byte here or there' => ['', '']
];
foreach (['noOpen' => 'cannot be opened', 'noRead' => 'gives a read error'] as $how => $what) {
    foreach ($cases as $case => $bytes) {
        if ('noRead' === $how && '' === $bytes[0]) {
            continue;
        }
        foreach (['Image', 'SyncPath'] as $type) {
            $there = ['a.img' => 'aaaa'] + (null === $bytes[1] ? [] : ['sub/b.img' => $bytes[1]]);
            $r = run(
                ['a.img' => 'aaaa', 'sub/b.img' => $bytes[0]],
                $there,
                function ($here) use ($how) {
                    Disk::${$how} = ["$here/sub/b.img"];
                },
                $type
            );
            $t->check(
                "$type, a source file that $what, $case: logged by name, nothing deleted or sent, not in sync",
                '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
                    && !$r['synced'] && 1 === substr_count($r['log'], 'cannot read sub/b.img on this node')
                    && ('Image' === $type || 'pending' === $r['state'])
            );
        }
    }
}
// Another file starts lftp: the name is left out, and only that name.
$odd = 'sub/b[1]+(x)^$|{2}*?.img';
$r = run(
    ['a.img' => 'new!', $odd => 'bbbb', "n\xff\nx" => 'cccc'],
    ['a.img' => 'aaaa', $odd => 'BBBBBBBB', "n\xff\nx" => 'CCCCCCCC'],
    function ($here) use ($odd) {
        Disk::$noOpen = ["$here/$odd", "$here/n\xff\nx"];
    }
);
preg_match_all('/--exclude "(\^(?:[^"\\\\]|\\\\.)*\$)" /', $r['stdin'], $m);
$excludes = array_map('stripslashes', $m[1]);
sort($excludes, SORT_STRING);
$matches = function ($name) use ($excludes) {
    foreach ($excludes as $regex) {
        if (preg_match('~' . $regex . '~s', $name)) {
            return true;
        }
    }
    return false;
};
$t->check(
    'an unreadable file beside a changed one: only the changed one is deleted, and lftp runs',
    1 === $r['starts'] && ['a.img'] === $r['deleted']
);
$t->check(
    'lftp leaves out each unreadable file by its whole name, and no other file',
    2 === count($excludes) && $matches($odd) && $matches("n\xff\nx")
        && !$matches('a.img') && !$matches("x$odd") && !$matches($odd . 'x')
);
$r = run(['a.img' => 'new!'], ['a.img' => 'aaaa']);
$t->check(
    'every file readable: lftp gets no extra --exclude',
    1 === $r['starts'] && 1 === substr_count($r['stdin'], '--exclude')
);
// The size of the target is not known: its listing failed.
$r = run(
    ['a.img' => 'aaaa'],
    ['a.img' => 'aaaa'],
    function () {
        Ftp::$size = false;
    }
);
$t->check(
    'a target size that is not known: nothing deleted or sent, not in sync',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
);

// ---------------------------------------------------------------------------
// Names are text.
// ---------------------------------------------------------------------------
$pairs = [['1e3', '1000'], ['01', '1'], ['0', '00'], ['1.0', '1'], ['+1', '1']];
foreach ($pairs as $pair) {
    foreach ([$pair, array_reverse($pair)] as list($a, $b)) {
        $r = run([$a => 'same', 'z' => 'z'], [$b => 'same', 'z' => 'z']);
        $t->check(
            "'$a' here and '$b' there are two files",
            '' === $r['error'] && [$a] === $r['missing'] && [$b] === $r['deleted'] && 1 === $r['starts']
        );
    }
}
$all = ['0' => 'v', '00' => 'w', '01' => 'x', '1' => 'y', '1e3' => 'z', '1000' => 'q'];
$r = run($all, $all);
$t->check(
    'the same number-like names on both sides are in sync, and each one is compared',
    $r['synced'] && 0 === $r['starts'] && [] === $r['deleted']
        && 6 === substr_count($r['log'], 'No need to sync')
);
$r = run(['a' => 'a', '0' => 'x'], ['a' => 'a']);
$t->check(
    'a file named 0 that the target lacks is missing',
    ['0'] === $r['missing'] && 1 === $r['starts']
);

// ---------------------------------------------------------------------------
// A target folder that cannot be listed.
// ---------------------------------------------------------------------------
$here = ['a.img' => 'new!', 'sub/b.img' => 'bbbb'];
$there = ['a.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'old.img' => 'x'];
foreach (['broken' => 'whose LIST fails', 'closed' => 'that the server cannot read'] as $how => $what) {
    foreach (['' => 'the item folder', '/sub' => 'a folder below it'] as $rel => $which) {
        $r = run(
            $here,
            $there,
            function ($h, $target) use ($how, $rel) {
                Ftp::${$how} = [$target . $rel];
            }
        );
        $t->check(
            "$which $what: logged, no error, nothing deleted or sent, not in sync",
            '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
                && 1 === substr_count($r['log'], "img1$rel cannot be listed.")
        );
    }
}
// The folder above the item: the item reads as nothing.
$r = run(
    $here,
    null,
    function ($h, $target) {
        Ftp::$closed = [dirname($target)];
    }
);
$t->check(
    'no line for the item, and the folder above cannot be read: nothing sent',
    '' === $r['error'] && 0 === $r['starts'] && false !== strpos($r['log'], 'cannot be listed.')
);
foreach (['an empty target folder' => [], 'no target folder yet' => null] as $what => $files) {
    $r = run($here, $files);
    $t->check(
        "$what is no failure: the first copy starts",
        '' === $r['error'] && 1 === $r['starts'] && ['a.img', 'sub/b.img'] === $r['missing']
    );
}
$r = run(
    ['a.img' => 'aaaa'],
    ['a.img' => 'aaaa'],
    function ($h, $target) {
        mkdir("$target/empty");
        mkdir("$h/empty");
    }
);
$t->check('an empty folder below the item is no failure', $r['synced'] && 0 === $r['starts']);
$r = run(['img1' => 'aaaa'], ['img1' => 'aaaa']);
$t->check('a folder with one file of its own name is no failure', $r['synced'] && 0 === $r['starts']);

// ---------------------------------------------------------------------------
// Owner and group names with a space.
// ---------------------------------------------------------------------------
$same = ['a b.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'sub/x 12:34 y' => 'cc'];
foreach (['0        domain users', 'domain admins domain users', 'domain users 1000    ', 'svc.fog  fog-users'] as $owner) {
    Ftp::$owner = $owner;
    $r = run($same, $same + ['old.img' => 'x']);
    $t->check(
        "a listing with the owner and group '$owner' names every file",
        '' === $r['error'] && [] === $r['missing'] && ['old.img'] === $r['deleted'] && 0 === $r['starts']
    );
}
Ftp::$owner = '1000     1000    ';

// ---------------------------------------------------------------------------
// Symlinks, and a source folder that cannot be read.
// ---------------------------------------------------------------------------
$r = run(
    ['a.img' => 'aaaa'],
    ['a.img' => 'aaaa'],
    function ($h) {
        symlink('/nowhere/at/all', "$h/dangling.img");
    }
);
$t->check(
    'a symlink of an image whose target is gone is logged by its name, and the image is not in sync',
    !$r['synced'] && 0 === $r['starts']
        && 1 === preg_match('~The target of the symlink \S*/img1/dangling\.img cannot be read\.~', $r['log'])
);
$r = run(
    ['a.pem' => 'aaaa', 'real/x.pem' => 'xx'],
    ['a.pem' => 'aaaa', 'real/x.pem' => 'xx', 'link.pem' => 'keep', 'dir/f.pem' => 'keep', 'old.pem' => 'x'],
    function ($h) {
        symlink('a.pem', "$h/link.pem");
        symlink('real', "$h/dir");
    },
    'SyncPath'
);
$t->check(
    "a sync item with delete on keeps the target's files in the place of a symlink, and deletes the others",
    '' === $r['error'] && ['old.pem'] === $r['deleted'] && 0 === $r['starts']
);
$r = run(
    ['a.pem' => 'aaaa'],
    ['a.pem' => 'aaaa'],
    function ($h) {
        symlink('a.pem', "$h/link.pem");
    },
    'SyncPath'
);
$t->check('a symlink in a sync item does not hold it back', $r['synced'] && 'insync' === $r['state']);
foreach ([true, false] as $delete) {
    $r = run(
        ['a.pem' => 'aaaa', 'sub/b.pem' => 'bbbb'],
        ['a.pem' => 'aaaa', 'sub/b.pem' => 'bbbb'],
        function ($h) {
            Disk::$noScan = ["$h/sub"];
        },
        'SyncPath',
        $delete
    );
    $t->check(
        'a sync item with delete ' . ($delete ? 'on' : 'off')
            . ' and a source folder that cannot be read is not in sync',
        !$r['synced'] && 'pending' === $r['state'] && [] === $r['deleted'] && 0 === $r['starts']
    );
}

// ---------------------------------------------------------------------------
// A refused login on a storage node (#3481).
// ---------------------------------------------------------------------------
$refuse = function (array $passwords) {
    return function () use ($passwords) {
        Ftp::$refused = $passwords;
    };
};
$hint = 'Check the password stored for this node';
Svc::$isNode = true;
NodeCredsCache::$renewed = [2 => ['user' => 'u2', 'pass' => 'new,pass']];
NodeCredsCache::$asked = [];
$r = run(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'a refused login: the credentials are read again, and the second login and lftp use them',
    ['u:p', 'u2:new,pass'] === $r['ftp']->logins && [2] === NodeCredsCache::$asked
        && 1 === $r['starts'] && false !== strpos($r['stdin'], 'open -u "u2,new,pass" ')
);
$t->check(
    'and no log line has a hint about the password, or the password',
    false === strpos($r['log'], $hint) && false === strpos($r['log'], 'new,pass')
);
$r = run(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p', 'new,pass']));
$t->check(
    'both logins refused: one retry, then the hint, and nothing sent',
    2 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint) && 0 === $r['starts']
        && false === strpos($r['log'], 'new,pass')
);
NodeCredsCache::$renewed = [];
$r = run(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'nothing new to try: no second login, then the hint',
    1 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint)
);
Svc::$isNode = false;
NodeCredsCache::$renewed = [2 => ['user' => 'u2', 'pass' => 'new,pass']];
NodeCredsCache::$asked = [];
$r = run(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'the main server reads nothing again: it has the stored password',
    [] === NodeCredsCache::$asked && 1 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint)
);

$t->finish();
