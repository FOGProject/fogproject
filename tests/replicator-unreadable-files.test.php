<?php
/**
 * What the replicator cannot read costs no copy, and names are text (#3475).
 *
 *  - A file the source cannot read is logged and skipped. Its copy on the
 *    target stays, it starts no transfer, and lftp leaves it out when
 *    another file starts one: lftp removes a larger target file before it
 *    opens the source.
 *  - The names 01, 1, 1e3, 1000 and 0 are five files.
 *  - A single file that the target has under a name with a # is found there,
 *    and lftp sends it by exactly its name, a snapin or an image.
 *  - A value that lftp cannot get is refused before a file is deleted.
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
    // A folder whose LIST fails after this many good answers.
    public static $breakAfter = [];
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
        if ([] !== self::$breakAfter && $dir === self::$breakAfter[0] && 0 > --self::$breakAfter[1]) { return false; }
        if (in_array($dir, self::$closed, true)) {
            return ['d---------    1 ' . self::$owner . '        2 Dec 23 12:34 ' . basename($dir)];
        }
        $lines = [];
        foreach (is_dir($dir) ? \scandir($dir) : [] as $name) {
            if (!$all && '.' === $name[0]) { continue; }
            $full = $dir . '/' . $name;
            // FTP ends a line at a newline, in a name too.
            $line = sprintf(
                '%s    1 %s %8d Dec 23 12:34 %s',
                is_link($full) ? 'lrwxrwxrwx' : (is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--'),
                self::$owner,
                lstat($full)['size'],
                $name . (is_link($full) ? ' -> ' . readlink($full) : '')
            );
            array_push($lines, ...explode("\n", $line));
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
    public static $noHash = [];
}
function fopen($p, $m) { return in_array($p, Disk::$noOpen, true) ? false : \fopen($p, $m); }
function fread($h, $n) {
    return in_array(stream_get_meta_data($h)['uri'], Disk::$noRead, true) ? false : \fread($h, $n);
}
// The hash of a target file, read over ftp:// in production. PHP cuts the
// name at a # or a ?, writes _ for a control character, and does not decode it.
function hash_file($algo, $p) {
    if (0 === strpos($p, 'ftp://')) {
        $p = preg_replace(['~^ftp://[^/]*~', '~[#?].*~s', '~[\x00-\x1F\x7F]~'], ['', '', '_'], $p);
    }
    return in_array($p, Disk::$noHash, true) ? false : @\hash_file($algo, $p);
}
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
 * @param string        $type  Image, SyncPath or Snapin.
 * @param bool          $delete Delete a file that only the target has.
 * @param array         $fields Fields of the item in place of the usual ones.
 *
 * @return array starts, deleted, missing, log, stdin, ftp, state, error
 */
function runPair(array $here, $there, $extra = null, $type = 'Image', $delete = true, array $fields = [])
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
    Disk::$noOpen = Disk::$noRead = Disk::$noScan = Disk::$noHash = [];
    Ftp::$closed = Ftp::$broken = Ftp::$refused = Ftp::$breakAfter = [];
    Ftp::$size = null;
    Svc::$accountUnreadable = [];
    Svc::$accountAsked = [];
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
            'ftppath' => $path, 'snapinpath' => "$path/img1"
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
    $item = new \FOGTest\Item($type, $fields + ['id' => 7, 'name' => 'img1', 'path' => 'img1']);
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

/**
 * The names lftp is told to leave out, as the regexes it reads.
 *
 * @param string $stdin The text lftp gets.
 *
 * @return array
 */
function lftpExcludes($stdin)
{
    preg_match_all('/--exclude "(\^(?:[^"\\\\]|\\\\.)*\$)" /', $stdin, $m);
    return array_map('stripslashes', $m[1]);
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
            $r = runPair(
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
$r = runPair(
    ['a.img' => 'new!', $odd => 'bbbb', "n\xff\nx" => 'cccc'],
    ['a.img' => 'aaaa', $odd => 'BBBBBBBB', "n\xff\nx" => 'CCCCCCCC'],
    function ($here) use ($odd) {
        Disk::$noOpen = ["$here/$odd", "$here/n\xff\nx"];
    }
);
$excludes = lftpExcludes($r['stdin']);
$matches = function ($name) use (&$excludes) {
    foreach ($excludes as $regex) {
        if (preg_match('~' . str_replace('~', '\\~', $regex) . '~s', $name)) {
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
// A name that differs in one byte is another file.
$near = [
    "\xc3\xa9.img" => "\xc3\xa8.img", "t\tx" => "t\x0bx", "e\x1bx" => "e\x1ax", 'q.x' => 'qqx',
    'b\\"c' => 'b\\\\"c'
];
foreach ($near as $bad => $good) {
    $r = runPair(
        [$bad => 'bbbb', $good => 'new!!'],
        [$bad => 'BBBBBBBB', $good => 'old!'],
        function ($here) use ($bad) {
            Disk::$noOpen = ["$here/$bad"];
        }
    );
    $excludes = lftpExcludes($r['stdin']);
    $t->check(
        'unreadable ' . addcslashes($bad, "\0..\37\177..\377") . ': lftp still sends '
            . addcslashes($good, "\0..\37\177..\377") . ', which was deleted',
        1 === $r['starts'] && [$good] === $r['deleted'] && $matches($bad) && !$matches($good)
    );
}
// lftp puts ./ before a name that starts with ~, at the top of the item.
$r = runPair(
    ['~$doc.docx' => 'bbbb', 'a.img' => 'new!'],
    ['~$doc.docx' => 'BBBBBBBB', 'a.img' => 'aaaa'],
    function ($here) {
        Disk::$noOpen = ["$here/~\$doc.docx"];
    }
);
$excludes = lftpExcludes($r['stdin']);
$t->check(
    'an unreadable ~$doc.docx: lftp leaves it out by the name it uses, ./~$doc.docx',
    1 === $r['starts'] && ['a.img'] === $r['deleted'] && $matches('./~$doc.docx')
        && $matches('~$doc.docx') && !$matches('x/~$doc.docx')
);
$t->check(
    'lftp writes the bytes of a name as they are, to a UTF-8 server too',
    false !== strpos($r['stdin'], 'set ftp:use-utf8 no;')
);
// A name that the fixed --exclude matches: lftp never sends it.
$r = runPair(
    ['a.img' => 'new!', 'xsrvprivate' => 'aaaa', 'd/xsrvprivate/f' => 'aaaa', 'ysrvprivate' => 'y'],
    ['a.img' => 'aaaa', 'xsrvprivate' => 'BBBB', 'd/xsrvprivate/f' => 'BB', 'old/zsrvprivate' => 'z']
);
$t->check(
    'the daemon never deletes a target file that an --exclude stops lftp from sending',
    1 === $r['starts'] && ['a.img'] === $r['deleted'] && !$r['synced']
        && 3 === substr_count($r['log'], 'the transfer leaves out ')
);
$r = runPair(['a.img' => 'aaaa', 'ysrvprivate' => 'y'], ['a.img' => 'aaaa']);
$t->check('and such a file that is missing starts no transfer', 0 === $r['starts'] && !$r['synced']);

// ---------------------------------------------------------------------------
// A target hash that cannot be read, and a name that PHP cuts in ftp://.
// ---------------------------------------------------------------------------
$r = runPair(
    ['a.img' => 'aaaa'],
    ['a.img' => 'aaaa'],
    function ($h, $target) {
        Disk::$noHash = ["$target/a.img"];
    }
);
$t->check(
    'a target hash that cannot be read is not a mismatch: nothing deleted or sent, not in sync',
    0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
        && false !== strpos($r['log'], '1 file not yet confirmed')
);
foreach (['a#b', 'a?b', 'a#b/c.img'] as $name) {
    $r = runPair(['a' => 'aaaa', $name => 'bbbb'], ['a' => 'aaaa', $name => 'bbbb']);
    $t->check(
        "$name is not compared with the file a: nothing deleted or sent",
        0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
    );
}
foreach (["c\td", "c\x7fd", "d\te/f.img"] as $name) {
    $other = preg_replace('/[\t\x7f]/', '_', $name);
    $r = runPair([$other => 'aaaa', $name => 'bbbb'], [$other => 'aaaa', $name => 'bbbb']);
    $t->check(
        addcslashes($name, "\0..\37\177") . " is not compared with the file $other: nothing deleted or sent",
        '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
            && false !== strpos($r['log'], '1 file not yet confirmed')
    );
}
// ---------------------------------------------------------------------------
// An item that is one file.
// ---------------------------------------------------------------------------
$one = function ($name, $there, $extra = null) {
    return runPair(
        [$name => 'new!'],
        null === $there ? [] : [$name => $there],
        $extra,
        'Snapin',
        true,
        ['file' => $name, 'storagegroups' => [1]]
    );
};
$includes = function ($stdin, $name) {
    return 1 === preg_match('/ -i "((?:[^"\\\\]|\\\\.)*)" /', $stdin, $m)
        && 1 === preg_match('~' . str_replace('~', '\\~', stripslashes($m[1])) . '~D', $name);
};
$r = $one('~snap.exe', 'old!');
$t->check(
    'the snapin ~snap.exe: lftp includes it by the name it uses, ./~snap.exe, and no other file',
    1 === $r['starts'] && ['~snap.exe'] === $r['deleted'] && $includes($r['stdin'], './~snap.exe')
        && !$includes($r['stdin'], 'x~snap.exe') && !$includes($r['stdin'], '~snap.exe.bak')
        && !$includes($r['stdin'], './~snapxexe')
);
foreach (['s#1.exe', 's?1.exe'] as $name) {
    $r = $one($name, 'new!');
    $t->check(
        "the snapin $name that is on the target is not sent again",
        '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && [] === $r['missing']
    );
    $r = $one($name, null);
    $t->check("the snapin $name that is not on the target is sent", 1 === $r['starts'] && [$name] === $r['missing']);
}
$r = $one('s.exe', 'new!');
$t->check('a snapin that is the same on the target is in sync', $r['synced'] && 0 === $r['starts']);
// The symlink check lists the folder first and passes; the next listing fails.
$r = $one('s.exe', 'new!', function ($h, $target) {
    Ftp::$breakAfter = [$target, 1];
    Ftp::$size = false;
});
$t->check(
    'a snapin folder whose listing fails: nothing deleted or sent, and the reason is logged',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
        && false !== strpos($r['log'], 'nothing is deleted or copied on node2')
);
// The include of an image that is one file is its bare name, as a regex.
$r = runPair(
    [],
    [],
    function ($h, $target) {
        rmdir($h);
        rmdir($target);
        file_put_contents($h, 'new!');
        file_put_contents($target, 'older');
    }
);
$t->check(
    'an image that is one file is replaced',
    1 === $r['starts'] && 1 === count($r['deleted']) && $includes($r['stdin'], 'img1')
);
$r = runPair(
    [],
    [],
    function ($h, $target) {
        file_put_contents(dirname($h) . '/i+1', 'new!');
        file_put_contents(dirname($target) . '/i+1', 'older');
    },
    'Image',
    true,
    ['path' => 'i+1']
);
$t->check(
    'an image that is one file, with a regex character in its name, is replaced: ' . json_encode($r),
    '' === $r['error'] && 1 === $r['starts'] && 1 === count($r['deleted']) && $includes($r['stdin'], 'i+1')
        && !$includes($r['stdin'], 'xi+1.bak')
);
$r = runPair(
    [],
    [],
    function ($h, $target) {
        file_put_contents(dirname($h) . '/real', 'new!');
        symlink('real', dirname($h) . '/one');
        file_put_contents(dirname($target) . '/one', 'older');
    },
    'Image',
    true,
    ['path' => 'one']
);
$t->check(
    'an image that is a symlink to a file: the copy on the target stays, and the log says why',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
        && 1 === substr_count($r['log'], 'is a symlink, and a symlink is not copied')
);

// ---------------------------------------------------------------------------
// A value that lftp cannot get is refused before a file is deleted.
// ---------------------------------------------------------------------------
$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa'], null, 'Image', true, ['name' => "im\ng"]);
$t->check(
    'a control character in the log name: refused, and nothing is deleted',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
        && 1 === substr_count($r['log'], 'has a control character, so it is not sent')
);
$r = runPair(
    [],
    [],
    function ($h, $target) {
        foreach ([$h => 'new!', $target => 'aaaa'] as $dir => $bytes) {
            mkdir(dirname($dir) . "/i\tm");
            file_put_contents(dirname($dir) . "/i\tm/a.img", $bytes);
        }
    },
    'Image',
    true,
    ['path' => "i\tm"]
);
$t->check(
    'a control character in the item path: refused, and nothing is deleted',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
        && 1 === substr_count($r['log'], 'has a control character, so it is not sent')
);
Svc::$isNode = true;
NodeCredsCache::$renewed = [2 => ['user' => 'u2', 'pass' => "new\tpass"]];
$r = runPair(
    ['a.img' => 'new!'],
    ['a.img' => 'aaaa'],
    function () {
        Ftp::$refused = ['p'];
    }
);
Svc::$isNode = false;
$t->check(
    'a control character in the login: refused, nothing is deleted, and no line has the login',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
        && 1 === substr_count($r['log'], 'has a control character, so it is not sent')
        && false === strpos($r['log'], "new\tpass") && false === strpos($r['log'], 'new\\tpass')
);
$r = runPair(["x\tsrvprivate" => 'aaaa', 'b' => 'b'], ["x\tsrvprivate" => 'BB', 'b' => 'b']);
$t->check(
    'the line of a file the transfer leaves out has its name escaped',
    [] === $r['deleted'] && 1 === substr_count($r['log'], 'leaves out x\\tsrvprivate;')
);

// ---------------------------------------------------------------------------
// The skip checks cost one lookup for each file, not one for each pair.
// ---------------------------------------------------------------------------
$closed = [];
for ($n = 0; $n < 20000; $n++) {
    $closed[] = "sub/f$n";
}
$many = [];
for ($n = 0; $n < 1000; $n++) {
    $closed[] = "c$n";
    $many["c$n"] = 'BB';
    $many["old$n"] = 'x';
}
// The processor time of this process, not the time on the clock: other tests
// run beside this one.
$cpu = function () {
    $used = getrusage();
    return $used['ru_utime.tv_sec'] + $used['ru_utime.tv_usec'] / 1000000;
};
$began = $cpu();
$r = runPair(
    ['a.img' => 'aaaa'] + array_fill_keys(array_slice($closed, 20000), 'bbb'),
    ['a.img' => 'aaaa'] + $many,
    function () use ($closed) {
        Svc::$accountUnreadable = $closed;
    }
);
$took = $cpu() - $began;
$t->check(
    sprintf('21,000 unreadable files and 2,000 files to decide: under 5 processor seconds (%.2f)', $took),
    '' === $r['error'] && 0 === $r['starts'] && 1000 === count($r['deleted'])
        && 1000 === substr_count($r['log'], 'the storage account cannot read c') && $took < 5
);

$r = runPair([' lead' => 'x', 'lead' => 'y'], [' lead' => 'x', 'lead' => 'y']);
$t->check('a name with a leading space is in sync', $r['synced'] && [] === $r['deleted']);

// ---------------------------------------------------------------------------
// A name that FTP cannot carry.
// ---------------------------------------------------------------------------
foreach (["n\nx", "n\rx", "n\xffx", "d\ny/f"] as $name) {
    $shown = addcslashes($name, "\0..\37\177\377");
    foreach (['Image', 'SyncPath'] as $type) {
        $r = runPair(['a.img' => 'aaaa', $name => 'bbbb'], ['a.img' => 'aaaa'], null, $type);
        $t->check(
            "$type, $shown alone: logged once by name, no transfer, not in sync",
            '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
                && 1 === substr_count($r['log'], "FTP cannot carry the name $shown,")
                && [] === $r['missing']
        );
    }
    $r = runPair(['a.img' => 'new!', $name => 'bbbb'], ['a.img' => 'aaaa']);
    $excludes = lftpExcludes($r['stdin']);
    $t->check(
        "$shown beside a changed file: lftp leaves out this one name",
        1 === $r['starts'] && ['a.img'] === $r['deleted'] && $matches($name) && !$matches('a.img')
            && !$matches(strtr($name, "\n\r\xff", "\t\t\xfe"))
            && 2 === substr_count($r['stdin'], "\n") && false === strpos($r['stdin'], "\r")
    );
}
foreach (["n\nx", "n\rx", "n\xffx"] as $name) {
    $r = runPair(['a.img' => 'aaaa', $name => 'bbbb'], ['a.img' => 'aaaa', $name => 'bbbb']);
    $t->check(
        addcslashes($name, "\0..\37\177\377") . ' that is on the target stays there',
        '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted']
    );
}

$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa']);
$t->check(
    'every file readable: lftp gets only the fixed exclusions for an image',
    1 === $r['starts'] && 3 === substr_count($r['stdin'], '--exclude') && [] === lftpExcludes($r['stdin'])
        && false !== strpos($r['stdin'], '--exclude "(^|/)[.]fog-pools-[^/]*(/|$)"')
);
// ---------------------------------------------------------------------------
// A file that root reads and the storage account, which runs lftp, does not.
// ---------------------------------------------------------------------------
foreach (['Image', 'SyncPath'] as $type) {
    foreach (['another size' => 'BBBBBBBB', 'the same size' => 'BBBB', 'no copy on the target' => null] as $case => $bytes) {
        foreach (['sub/b.img' => 'the file', 'sub' => 'its folder'] as $entry => $what) {
            $r = runPair(
                ['a.img' => 'aaaa', 'sub/b.img' => 'bbbb'],
                ['a.img' => 'aaaa'] + (null === $bytes ? [] : ['sub/b.img' => $bytes]),
                function () use ($entry) {
                    Svc::$accountUnreadable = [$entry];
                },
                $type
            );
            $t->check(
                "$type, the storage account cannot read $what, $case: logged, nothing deleted or sent, not in sync",
                '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
                    && 1 === substr_count($r['log'], 'the storage account cannot read sub/b.img on this node')
            );
        }
    }
}
$r = runPair(
    ['a.img' => 'new!', 'sub/b.img' => 'bbbb', 'subx/c.img' => 'c'],
    ['a.img' => 'aaaa', 'sub/b.img' => 'BBBBBBBB', 'subx/c.img' => 'c'],
    function () {
        Svc::$accountUnreadable = ['sub', '.hidden'];
    }
);
$excludes = lftpExcludes($r['stdin']);
$t->check(
    'beside a changed file: only that one is deleted, and lftp leaves out the folder and a hidden file the compare does not list',
    1 === $r['starts'] && ['a.img'] === $r['deleted'] && $matches('sub/b.img') && $matches('sub/')
        && $matches('.hidden') && !$matches('subx/') && !$matches('subx/c.img') && !$matches('a.img')
);
$r = runPair(
    ['a.img' => 'new!', 'b.img' => 'b'],
    ['a.img' => 'aaaa', 'old.img' => 'x'],
    function () {
        Svc::$accountUnreadable = false;
    }
);
$t->check(
    'the check of what the account can read fails: logged, nothing deleted or sent, not in sync',
    '' === $r['error'] && 0 === $r['starts'] && [] === $r['deleted'] && !$r['synced']
        && false !== strpos($r['log'], 'it is not known which files the storage account can read')
);
// The real check. Root changes to the account "nobody" with the real setpriv.
// Another user cannot, so a script stands in for setpriv: it drops the
// options and runs the command.
$source = dirname(__DIR__) . '/packages/web/src/Service/FOGService.php';
if (false !== strpos((string)file_get_contents($source), 'function _unreadableByAccount(')) {
    eval(
        'namespace FOGTest; class RealCheck {'
        . str_replace('protected static', 'public static', \FogTestHarness::liftMethod($source, '_unreadableByAccount'))
        . \FogTestHarness::liftMethod($source, '_runAsEnv') . '}'
    );
    $tree = $work . '/tree x';
    mkdir("$tree/ok/deep", 0755, true);
    mkdir("$tree/closed", 0755, true);
    mkdir("$tree/list-only", 0755, true);
    foreach (['ok/a', 'ok/deep/b', 'ok/n' . "\xff\n" . 'x', 'closed/c', 'list-only/d', '0', '.hidden'] as $name) {
        file_put_contents("$tree/$name", 'x');
        chmod("$tree/$name", 0644);
    }
    symlink('/nowhere', "$tree/ok/dangling");
    chmod($work, 0755);
    $setpriv = $work . '/setpriv';
    file_put_contents($setpriv, "#!/bin/sh\nwhile [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
    chmod($setpriv, 0755);
    $nobody = posix_getpwnam('nobody');
    if (0 === posix_geteuid() && $nobody && is_executable('/usr/bin/setpriv')) {
        $setpriv = '/usr/bin/setpriv';
    }
    $as = [
        'uid' => $nobody['uid'] ?? 65534, 'gid' => $nobody['gid'] ?? 65534,
        'name' => 'nobody', 'dir' => '/'
    ];
    $ask = function ($path) use ($as, $setpriv) {
        $names = \FOGTest\RealCheck::_unreadableByAccount($path, $as, $setpriv);
        if (is_array($names)) {
            sort($names, SORT_STRING);
        }
        return $names;
    };
    $t->check('the real check: a tree the account can read has no entry', [] === $ask($tree));
    foreach (['ok/deep/b', 'ok/n' . "\xff\n" . 'x', 'closed', '0', '.hidden'] as $name) {
        chmod("$tree/$name", 0);
    }
    chmod("$tree/list-only", 0444);
    $want = ['.hidden', '0', 'closed', 'list-only', 'ok/deep/b', 'ok/n' . "\xff\n" . 'x'];
    $t->check(
        'the real check: each file, and each folder the account cannot list or enter, by its name',
        $want === $ask($tree)
    );
    $t->check(
        'the real check: one file, readable and not',
        [] === $ask("$tree/ok/a") && [''] === $ask("$tree/0")
    );
    $t->check(
        'the real check: a path the account cannot reach, no setpriv, and a command that ends early are failures',
        false === $ask("$tree/closed/c") && false === $ask("$tree/none")
            && false === \FOGTest\RealCheck::_unreadableByAccount($tree, $as, "$work/none")
            && false === \FOGTest\RealCheck::_unreadableByAccount($tree, $as, '/bin/true')
    );
    chmod("$tree/closed", 0755);
    chmod("$tree/list-only", 0755);
} else {
    $t->check('the real check of what the storage account can read is there', false);
}

// ---------------------------------------------------------------------------
// A folder below the item that has the item's own path in its name.
// ---------------------------------------------------------------------------
$deep = ltrim("$mdir/img1", '/') . '/c.img';
$r = runPair(['x' => 'x', "d/$deep" => 'cccc'], ['x' => 'x', "d/$deep" => 'cccc']);
$t->check(
    "a path below the item that repeats the item's path is stripped only at the front",
    '' === $r['error'] && $r['synced'] && [] === $r['deleted'] && 0 === $r['starts']
        && false !== strpos($r['log'], "d/$deep")
);

// The size of the target is not known: its listing failed.
$r = runPair(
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
        $r = runPair([$a => 'same', 'z' => 'z'], [$b => 'same', 'z' => 'z']);
        $t->check(
            "'$a' here and '$b' there are two files",
            '' === $r['error'] && [$a] === $r['missing'] && [$b] === $r['deleted'] && 1 === $r['starts']
        );
    }
}
$all = ['0' => 'v', '00' => 'w', '01' => 'x', '1' => 'y', '1e3' => 'z', '1000' => 'q'];
$r = runPair($all, $all);
$t->check(
    'the same number-like names on both sides are in sync, and each one is compared',
    $r['synced'] && 0 === $r['starts'] && [] === $r['deleted']
        && 6 === substr_count($r['log'], 'No need to sync')
);
$r = runPair(['a' => 'a', '0' => 'x'], ['a' => 'a']);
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
        $r = runPair(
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
$r = runPair(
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
    $r = runPair($here, $files);
    $t->check(
        "$what is no failure: the first copy starts",
        '' === $r['error'] && 1 === $r['starts'] && ['a.img', 'sub/b.img'] === $r['missing']
    );
}
$r = runPair(
    ['a.img' => 'aaaa'],
    ['a.img' => 'aaaa'],
    function ($h, $target) {
        mkdir("$target/empty");
        mkdir("$h/empty");
    }
);
$t->check('an empty folder below the item is no failure', $r['synced'] && 0 === $r['starts']);
$r = runPair(['img1' => 'aaaa'], ['img1' => 'aaaa']);
$t->check('a folder with one file of its own name is no failure', $r['synced'] && 0 === $r['starts']);

// ---------------------------------------------------------------------------
// Owner and group names with a space.
// ---------------------------------------------------------------------------
$same = ['a b.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'sub/x 12:34 y' => 'cc'];
foreach (['0        domain users', 'domain admins domain users', 'domain users 1000    ', 'svc.fog  fog-users'] as $owner) {
    Ftp::$owner = $owner;
    $r = runPair($same, $same + ['old.img' => 'x']);
    $t->check(
        "a listing with the owner and group '$owner' names every file",
        '' === $r['error'] && [] === $r['missing'] && ['old.img'] === $r['deleted'] && 0 === $r['starts']
    );
}
Ftp::$owner = '1000     1000    ';

// ---------------------------------------------------------------------------
// Symlinks, and a source folder that cannot be read.
// ---------------------------------------------------------------------------
$r = runPair(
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
$r = runPair(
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
$r = runPair(
    ['a.pem' => 'aaaa'],
    ['a.pem' => 'aaaa'],
    function ($h) {
        symlink('a.pem', "$h/link.pem");
    },
    'SyncPath'
);
$t->check('a symlink in a sync item does not hold it back', $r['synced'] && 'insync' === $r['state']);
foreach ([true, false] as $delete) {
    $r = runPair(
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
$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'a refused login: the credentials are read again, and the second login and lftp use them',
    ['u:p', 'u2:new,pass'] === $r['ftp']->logins && [2] === NodeCredsCache::$asked
        && 1 === $r['starts'] && false !== strpos($r['stdin'], 'open -u "u2,new,pass" ')
);
$t->check(
    'and no log line has a hint about the password, or the password',
    false === strpos($r['log'], $hint) && false === strpos($r['log'], 'new,pass')
);
$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p', 'new,pass']));
$t->check(
    'both logins refused: one retry, then the hint, and nothing sent',
    2 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint) && 0 === $r['starts']
        && false === strpos($r['log'], 'new,pass')
);
NodeCredsCache::$renewed = [];
$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'nothing new to try: no second login, then the hint',
    1 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint)
);
Svc::$isNode = false;
NodeCredsCache::$renewed = [2 => ['user' => 'u2', 'pass' => 'new,pass']];
NodeCredsCache::$asked = [];
$r = runPair(['a.img' => 'new!'], ['a.img' => 'aaaa'], $refuse(['p']));
$t->check(
    'the main server reads nothing again: it has the stored password',
    [] === NodeCredsCache::$asked && 1 === count($r['ftp']->logins) && 1 === substr_count($r['log'], $hint)
);

$t->finish();
