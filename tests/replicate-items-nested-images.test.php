<?php
/**
 * The FTP push of an image leaves the images inside its folder alone (#3549).
 *
 * The path of image `lab/win11` is a folder inside the folder of image `lab`.
 * The push of `lab` took it for a part of `lab`: it sent the files of
 * `lab/win11`, and it deleted them on a target when the source had none.
 *
 * This runs the REAL replicateItems() (lifted by tests/lib/replicate-items-
 * harness.php), Image::foldersInside(), Image::insideFolder() and
 * listrecursive() on two real folders. rawlist() answers the lines of the
 * target's folder. lftp does not run: its commands are read, and each
 * --exclude is matched against the names as lftp does (a slash after the name
 * of a folder, the regex not anchored).
 *
 * Usage: php tests/replicate-items-nested-images.test.php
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

FogTestHarness::boot('replicate-items-nested-images');

ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $_link;
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; }
    public function rawlist($arg) {
        $dir = 0 === strpos($arg, '-a ') ? substr($arg, 3) : $arg;
        $lines = [];
        foreach (is_dir($dir) ? array_diff(scandir($dir), ['.', '..']) : [] as $name) {
            $full = $dir . '/' . $name;
            $lines[] = sprintf(
                '%s    1 1000     1000     %8d Dec 23 09:44 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                filesize($full),
                $name
            );
        }
        return $lines;
    }
PHP
);

$reserved = (string)tempnam(sys_get_temp_dir(), 'fog-rni-');
$work = $reserved . '.d';
$mdir = $work . '/m-ftp';
$tdir = $work . '/t-ftp';
mkdir($mdir, 0777, true);
mkdir($tdir, 0777, true);
register_shutdown_function(function () use ($work, $reserved) {
    exec('rm -rf ' . escapeshellarg($work));
    @unlink($reserved);
});

/**
 * Pushes image 10, `lab`, from one real folder to another.
 *
 * @param array $here  The files of `lab` on this node, name => bytes.
 * @param array $there The files on the target, name => bytes.
 * @param array $paths The other images, image ID => image path.
 * @param bool  $throw Whether the read of the images fails.
 * @param string $path The image path of image 10.
 *
 * @return array [count of lftp runs, deleted names, missing names, the lftp
 *               commands]; the log is in FOGTest\Svc::$out
 */
function push(array $here, array $there, array $paths, bool $throw = false, string $path = 'lab')
{
    global $mdir, $tdir;
    FileHashFakes::$rows = [];
    foreach ([$mdir => $here, $tdir => $there] as $root => $files) {
        exec('rm -rf ' . escapeshellarg("$root/lab"));
        mkdir("$root/lab");
        foreach ($files as $name => $bytes) {
            @mkdir(dirname("$root/lab/$name"), 0777, true);
            file_put_contents("$root/lab/$name", $bytes);
            touch("$root/lab/$name", 1700000000);
        }
    }
    foreach ($there as $name => $bytes) {
        FileHashFakes::$rows[FileHashFakes::key(2, "$tdir/lab/$name")] = [
            'size' => strlen($bytes), 'mtime' => 1700000000, 'sha256' => hash('sha256', $bytes)
        ];
    }
    clearstatcache(true);
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $ftp
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true, $mdir), 2 => $mk(2, false, $tdir)];
    \FOGTest\Image::$paths = [10 => $path] + $paths;
    \FOGTest\Image::$throw = $throw;
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    $svc = new \FOGTest\Svc();
    $svc->replicateItems(1, 1, new \FOGTest\Item('Image', ['id' => 10, 'name' => 'lab', 'path' => $path]));
    $gone = str_replace("$tdir/lab/", '', $ftp->deleted);
    sort($gone);
    $missing = [];
    foreach (\FOGTest\Svc::$out as $line) {
        if (preg_match('/File does not exist (.*)\(node2\)/', $line, $m)) {
            $missing[] = $m[1];
        }
    }
    sort($missing);
    return [count($svc->started), $gone, $missing, (string)($svc->startedStdin[0] ?? '')];
}

/**
 * How many log lines match.
 *
 * @param string $regex The pattern.
 *
 * @return int
 */
function logged($regex)
{
    return count(preg_grep($regex, \FOGTest\Svc::$out));
}

/**
 * The names an --exclude of the commands leaves out.
 *
 * @param string   $script The lftp commands.
 * @param string[] $names  The names, a folder with a slash after it.
 *
 * @return string[]
 */
function left($script, array $names)
{
    preg_match_all('/--exclude "((?:[^"\\\\]|\\\\.)*)"/', $script, $m);
    return array_values(array_filter($names, function ($name) use ($m) {
        foreach ($m[1] as $quoted) {
            if (preg_match('~' . stripslashes($quoted) . '~', $name)) {
                return true;
            }
        }
        return false;
    }));
}

$t = new FogChecks();
$lab = ['a.img' => 'aaaa', 'sub/b.img' => 'bbbb'];
$win = ['win11/d1.img' => 'wwww', 'win11/deep/d2.img' => 'xxxx'];
$inner = [11 => 'lab/win11'];

// ---------------------------------------------------------------------------
// The files of the inner image: on the target only, on the source only.
// ---------------------------------------------------------------------------
$t->check(
    'the inner image is only on the target: nothing is deleted, and lab is in sync',
    [0, [], [], ''] === push($lab, $lab + $win, $inner) && 1 === logged('/All files synced/')
);
$t->check(
    'the inner image is only on the source: it is not missing on the target, and lab is in sync',
    [0, [], [], ''] === push($lab + $win, $lab, $inner) && 1 === logged('/All files synced/')
);
$t->check(
    'one log line names the folder, and no line names a file in it',
    1 === logged('/lab: these folders inside its folder belong to other images, so they are left out: win11$/')
        && 0 === logged('/win11\//')
);
$t->check(
    'the inner image differs on both nodes: it is not replaced',
    [0, [], [], ''] === push($lab + $win, $lab + ['win11/d1.img' => 'zz'], $inner)
);

// ---------------------------------------------------------------------------
// The files of lab itself, beside the inner image.
// ---------------------------------------------------------------------------
$got = push($lab + $win, ['sub/b.img' => 'bbbb', 'old.img' => 'x', 'sub/win11/x' => 'x'] + $win, $inner);
$t->check(
    'a real extra file of lab is deleted, and a missing one is sent: ' . json_encode($got),
    [1, ['old.img', 'sub/win11/x'], ['a.img']] === array_slice($got, 0, 3)
);
$t->check(
    'the lftp commands exclude the inner folder, and only that one',
    ['win11/'] === left($got[3], ['a.img', 'sub/', 'win11/', 'win11-old/', 'win11.img', 'xwin11/', 'sub/win11/', 'sub/b.img'])
);
$old = ['win11-old/n.img' => 'nnnn'];
$got = push($lab + $win + $old, $lab + $win + ['win11-old/gone.img' => 'x'], $inner);
$t->check(
    'a folder with the same start of its name is still copied and cleaned: ' . json_encode($got),
    [1, ['win11-old/gone.img'], ['win11-old/n.img']] === array_slice($got, 0, 3)
        && ['win11/'] === left($got[3], ['win11/', 'win11-old/', 'win11-old/n.img'])
);

// ---------------------------------------------------------------------------
// An image store in the folder of the image: its ID is not copied (#4177).
// ---------------------------------------------------------------------------
$ids = ['.fog-store-id', 'sub/.fog-store-id', '.fog-store-id.copy', 'sub/.fog-store-id.copy'];
$got = push($lab + array_fill_keys($ids, 'here'), ['a.img' => 'aaaa', 'sub/.fog-store-id' => 'there', '.fog-store-id.copy' => 'there'], []);
$t->check(
    'the ID file of a store is not sent, and the one on the target stays: ' . json_encode($got),
    [1, [], ['sub/b.img']] === array_slice($got, 0, 3)
        && $ids === left($got[3], array_merge($ids, ['.fog-store-id2', 'x.fog-store-id', '.fog-store-id.copy2', '.fog-store-id-copy', 'sub/b.img']))
);

// ---------------------------------------------------------------------------
// The probe file of StoreProof (#4248), and names that only start like it.
// ---------------------------------------------------------------------------
$probe = '.fogstore-' . str_repeat('0123456789abcdef', 2);
$alike = ['.fogstore-', '.fogstore-x', $probe . '0', 'x' . $probe, 'xfogstore-' . substr($probe, 10), '.fogstore-' . str_repeat('g', 32)];
$got = push($lab + [$probe => '', "sub/$probe" => ''], ['a.img' => 'aaaa'], []);
$t->check(
    'a probe file is not sent, in no folder of the image, and no other name is left out: ' . json_encode($got),
    [1, [], ['sub/b.img']] === array_slice($got, 0, 3)
        && [$probe, "sub/$probe"] === left($got[3], array_merge([$probe, "sub/$probe", 'sub/b.img'], $alike))
);

// ---------------------------------------------------------------------------
// Two levels down, a name with regex characters, letter case.
// ---------------------------------------------------------------------------
$got = push(
    $lab + ['x/y/i.img' => 'iiii', 'x/own.img' => 'oooo'],
    $lab + ['x/y/other.img' => 'x', 'x/gone.img' => 'x'],
    [11 => '/lab//x/y/']
);
$t->check(
    'an image two folders down: its files stay, the files beside it are lab\'s: ' . json_encode($got),
    [1, ['x/gone.img'], ['x/own.img']] === array_slice($got, 0, 3)
        && ['x/y/'] === left($got[3], ['x/', 'x/own.img', 'x/y/', 'y/', 'x/yy/'])
);
$got = push($lab + ['w.1+/i.img' => 'i', 'wx1/o.img' => 'o'], $lab, [11 => 'lab/w.1+']);
$t->check(
    'a name with regex characters is excluded as text: ' . json_encode($got),
    [1, [], ['wx1/o.img']] === array_slice($got, 0, 3) && ['w.1+/'] === left($got[3], ['w.1+/', 'wx1/', 'w.11/'])
);
$got = push(['a.img' => 'aaaa'] + $win, ['WIN11/t.img' => 'x'], [11 => 'LAB/Win11']);
$t->check(
    'letter case does not matter, and lftp gets the spelling of the source: ' . json_encode($got),
    [1, [], ['a.img']] === array_slice($got, 0, 3) && ['win11/'] === left($got[3], ['win11/', 'a.img'])
);

// ---------------------------------------------------------------------------
// The copies a capture kept beside the inner image (Image::keptName()).
// ---------------------------------------------------------------------------
$kept = [
    'win11.movetmp.img11.gen3/d1.img' => 'k3',
    'win11.movetmp.img11.gen12.2/deep/d2.img' => 'k12',
    'win11.movetmp.img11.gen4.drop/d1.img' => 'k4',
    // The copy while a new one lands: it names no image.
    'win11.movetmp/d1.img' => 'k5',
    'win11.movetmp.drop/deep/d2.img' => 'k6',
    // The copy of another image, whose path was win11 before.
    'win11.movetmp.img12.gen3/o.img' => 'k7'
];
$t->check(
    'the kept copies are only on the target: nothing is deleted, and lab is in sync',
    [0, [], [], ''] === push($lab, $lab + $win + $kept, $inner) && 1 === logged('/All files synced/')
);
$t->check(
    'the kept copies are only on the source: they are not missing on the target, and lab is in sync',
    [0, [], [], ''] === push($lab + $win + $kept, $lab, $inner) && 1 === logged('/All files synced/')
);
$alike = [
    'win11.movetmp.img7.txt' => 'o1',
    'win11.movetmp.img11.gen3x/o.img' => 'o2',
    'win11.movetmp.txt' => 'o3',
    'sub/win11.movetmp/o.img' => 'o4'
];
$names = array_keys($alike);
sort($names);
$got = push($lab, $lab + $kept + $alike, $inner);
$t->check(
    'a name that only looks alike is a file of lab, so it is deleted: ' . json_encode($got),
    $names === $got[1]
);
$got = push($lab + $kept + $alike, $lab, $inner);
$t->check(
    'and it is sent, and lftp leaves out the kept copies only: ' . json_encode($got),
    [1, [], $names] === array_slice($got, 0, 3)
        && [
            'win11/',
            'win11.movetmp/',
            'win11.movetmp.drop/',
            'win11.movetmp.img11.gen3/',
            'win11.movetmp.img11.gen99.1.drop/',
            'sub/win11.movetmp.img11.gen3/',
            'win11.movetmp.img12.gen3/',
            'xwin11.movetmp.img11.gen3/'
        ] === left($got[3], [
            'win11/',
            'win11.movetmp/',
            'win11.movetmp.drop/',
            'win11.movetmp2/',
            'win11.movetmp.dropx/',
            'xwin11.movetmp/',
            'sub/win11.movetmp/',
            'win11.movetmp.img11.gen3/',
            'win11.movetmp.img11.gen99.1.drop/',
            'win11.movetmp.img11.gen3x/',
            'win11.movetmp.img11.gen/',
            'win11xmovetmp.img11.gen3/',
            'sub/win11.movetmp.img11.gen3/',
            'win11.movetmp.img12.gen3/',
            'win11.movetmp.txt',
            'win11.movetmp.img7.txt',
            'xwin11.movetmp.img11.gen3/'
        ])
);
$differ = [];
foreach (['', '.movetmp', '.MOVETMP.img11.gen1'] as $start) {
    foreach (['', '.img11', '.img11.gen', '.img11.gen0', '.img12.gen5', '.img11.gen5.', '.img11.gen5.7'] as $middle) {
        foreach (['', '.drop', '.dropx', 'x'] as $end) {
            $name = 'win11' . $start . $middle . $end;
            $copy = \FOGTest\Image::keptName($name, 'win11');
            foreach ([[], ['win11']] as $folders) {
                $is = $copy && $copy['image'] > 0 || $folders && ($copy || 'win11' === $name);
                if ($is !== ($name ===\FOGTest\Image::insideFolder($name . '/f', $folders))) {
                    $differ[] = [$name, $folders];
                }
            }
        }
    }
}
$t->check('insideFolder() and keptName() agree on which names are kept copies: ' . json_encode($differ), [] === $differ);
// A caller cuts a name at .movetmp, so it asks with no image folder for every
// other name (#3781). PHP 7.4 warns about an empty needle.
$warned = '';
set_error_handler(static function ($level, $text) use (&$warned) {
    $warned .= $text;
    return true;
});
$none = [\FOGTest\Image::keptName('win11', ''), \FOGTest\Image::keptName('.movetmp.img11.gen1', '')];
restore_error_handler();
$t->check("keptName() with no image folder: no kept copy, and no warning ($warned)", [null, null] === $none && '' === $warned);

// A path change moves no files, so the image of a copy can be anywhere.
$moved = [
    'win11.movetmp.img7.gen3/d1.img' => 'm1',
    'x/y/old.movetmp.img8.gen1.2.drop/deep/d2.img' => 'm2'
];
$other = ['win11.movetmp.img7.txt' => 'o1', 'win11.movetmp/o.img' => 'o2', 'x/y/own.img' => 'o3'];
$names = array_keys($other);
sort($names);
foreach (['no image is inside lab' => [], 'another image is inside lab' => [11 => 'lab/z']] as $what => $paths) {
    $t->check(
        "$what: a kept copy on the target only is not deleted, at any depth",
        [0, [], [], ''] === push($lab, $lab + $moved, $paths) && 1 === logged('/All files synced/')
    );
    $t->check(
        "$what: a kept copy on the source only is not missing",
        [0, [], [], ''] === push($lab + $moved, $lab, $paths) && 1 === logged('/All files synced/')
    );
    $got = push($lab, $lab + $moved + $other, $paths);
    $t->check("$what: the look-alikes are deleted: " . json_encode($got), $names === $got[1]);
    $got = push($lab + $moved + $other, $lab, $paths);
    $t->check(
        "$what: the look-alikes are sent, and lftp leaves out the kept copies: " . json_encode($got),
        [1, [], $names] === array_slice($got, 0, 3)
            && ['win11.movetmp.img7.gen3/', 'x/y/old.movetmp.img8.gen1.2.drop/', 'x/new.movetmp.img9.gen9/']
            === left($got[3], [
                'win11.movetmp.img7.gen3/',
                'x/y/old.movetmp.img8.gen1.2.drop/',
                'x/new.movetmp.img9.gen9/',
                'x/',
                'win11.movetmp.img7.txt',
                'win11.movetmp/',
                'x/y/own.img'
            ])
    );
}

// ---------------------------------------------------------------------------
// An image at the store root: every other image would be a part of it.
// ---------------------------------------------------------------------------
foreach (['', '/', './', ' ', 'lab/..', '../images'] as $path) {
    $t->check(
        "the image path \"$path\" is the store itself: nothing is deleted or sent, and the log says why",
        [0, [], [], ''] === push($lab, ['gone.img' => 'x'], [11 => 'lab'], false, $path)
            && 1 === logged('/lab: not replicated: its image path names no folder of its own/')
    );
}

// ---------------------------------------------------------------------------
// Images that are not inside lab change nothing.
// ---------------------------------------------------------------------------
$got = push($lab + $win, $lab + ['win11/gone.img' => 'x'], [11 => 'lab', 12 => 'lab2/win11', 13 => 'win11', 14 => '']);
$t->check(
    'the same path, and paths outside lab: win11 is a folder of lab, copied and cleaned: ' . json_encode($got),
    [1, ['win11/gone.img'], array_keys($win)] === array_slice($got, 0, 3)
        && [] === left($got[3], ['win11/', 'win11/d1.img']) && 0 === logged('/belong to other images/')
);

// ---------------------------------------------------------------------------
// An empty source, and a failed read.
// ---------------------------------------------------------------------------
$t->check(
    'a source folder that holds only the inner image is empty: the copy on the target stays',
    [0, [], [], ''] === push($win, $lab + $win, $inner) && 1 === logged('/the folder on this node holds no file/')
);
$t->check(
    'the read of the images fails: nothing is deleted or sent, and the log says why',
    [0, [], [], ''] === push(['a.img' => 'new'] + $win, $lab + ['old.img' => 'x'], $inner, true)
        && 1 === logged('/lab: nothing is deleted or copied in this pass: .*images table is gone/')
);

$t->finish();
