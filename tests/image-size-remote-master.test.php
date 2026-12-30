<?php
/**
 * An image on a group mastered by another machine gets its size measured.
 *
 * Since #2998 ImageSize runs only on the main server, and it scanned only the
 * groups whose master is that machine. A group mastered by a separate storage
 * node, or by a NAS with no FOG software, never had images.imageServerSize
 * re-measured: only a capture set it. The scanner now reads the size over
 * SFTP for every master it does not run on. This pins the pure pieces: which
 * masters are remote, which path is measured, and that a read failure writes
 * nothing (the image keeps its last known size, never 0; #3257).
 *
 * Usage: php tests/image-size-remote-master.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-size-remote-master');

$t = new FogChecks();

/**
 * A fake SFTP connection. Return shapes match the real calls:
 * FOGSSH::sftp_stat() is ssh2_sftp_stat() through __call (an array with
 * 'size' and 'mode', or false), and FOGSSH::listDir() is a list of child
 * names (without . and ..), or null when the listing fails.
 */
class FakeRemoteFs
{
    /** @var array path => int size (a file) */
    public $files = [];
    /** @var array path => string[] child names (a directory) */
    public $dirs = [];
    /** @var string[] directories whose listing fails (null) */
    public $failList = [];
    /** @var string[] paths whose stat fails */
    public $failStat = [];
    /** @var string[] paths that are symlinks (stat follows, lstat does not) */
    public $links = [];
    /** @var string[] every path sftp_stat() or sftp_lstat() saw */
    public $asked = [];

    public function sftp_stat($path)
    {
        $this->asked[] = $path;
        if (in_array($path, $this->failStat, true)) {
            return false;
        }
        if (isset($this->dirs[$path])) {
            return ['size' => 4096, 'mode' => 0040755];
        }
        if (isset($this->files[$path])) {
            return ['size' => $this->files[$path], 'mode' => 0100644];
        }
        return false;
    }

    public function sftp_lstat($path)
    {
        if (in_array($path, $this->links, true)) {
            $this->asked[] = $path;
            return ['size' => 12, 'mode' => 0120777];
        }
        return $this->sftp_stat($path);
    }

    public function listDir($path)
    {
        if (in_array($path, $this->failList, true)) {
            return null;
        }
        return $this->dirs[$path] ?? null;
    }
}

/*
 * 1. Masters this machine runs are not remote; the rest are, as sorted,
 *    unique integers.
 */
$t->check(
    'local ids are excluded, ids are cast, de-duplicated and sorted',
    [3, 9, 12] === \FOG\Service\FOGItemScanner::remoteMasterIDs(
        ['12', 3, '9', 3, 5, '12'],
        ['5']
    )
);
$t->check(
    'every master local: nothing remote',
    [] === \FOG\Service\FOGItemScanner::remoteMasterIDs([1, 2], [2, 1])
);
$t->check(
    'no local master: every master is remote',
    [1, 2] === \FOG\Service\FOGItemScanner::remoteMasterIDs(['2', '1'], [])
);

/*
 * 2. The path comes from one function: ftppath + / + the whole stored path (#4366).
 */
$t->check(
    'remoteImagePath joins ftppath and the name',
    '/mnt/nas/images/win11'
        === \FOG\Service\ImageSize::remoteImagePath('/mnt/nas/images', 'win11')
);
$t->check(
    'a trailing slash on ftppath is dropped and a subfolder is kept',
    '/mnt/nas/images/win/11'
        === \FOG\Service\ImageSize::remoteImagePath('/mnt/nas/images/', '/win/11/')
);
$fs = new FakeRemoteFs();
$fs->files = ['/mnt/nas/images/11' => 7, '/mnt/nas/images/win/11' => 9];
$t->check(
    'an image in a subfolder gets its own size, not the size of its last name',
    9 === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win/11')
);
$t->check(
    'an empty path and a path with .. are not read',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', '')
        && null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win/../11')
);

/*
 * 3. A directory image is the sum of its files; a single-file image is its
 *    own size.
 */
$dir = '/mnt/nas/images/win11';
$fs = new FakeRemoteFs();
$fs->dirs = [$dir => ['d1p1.img', 'd1p2.img']];
$fs->files = [$dir . '/d1p1.img' => 1000, $dir . '/d1p2.img' => 27826391000];
$t->check(
    'a directory image sums its files',
    27826392000 === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);
$t->check(
    'the image path is the first one asked',
    $dir === ($fs->asked[0] ?? null)
);
$fs = new FakeRemoteFs();
$fs->files = ['/mnt/nas/images/old.img' => 42];
$t->check(
    'a single-file image is its own size',
    42 === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'old.img')
);

/*
 * 4. Nothing to write (null), never 0: the image keeps its last size.
 */
$fs = new FakeRemoteFs();
$t->check(
    'a missing image answers null, not 0',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'gone')
);
$fs = new FakeRemoteFs();
$fs->dirs = [$dir => ['d1p1.img', 'd1p2.img']];
$fs->files = [$dir . '/d1p1.img' => 1000, $dir . '/d1p2.img' => 5000];
$fs->failStat = [$dir . '/d1p2.img'];
$t->check(
    'one failed file stat answers null, not a smaller sum',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);
$fs = new FakeRemoteFs();
$fs->dirs = [$dir => []];
$t->check(
    'a directory whose listing comes back empty answers null',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);

$fs = new FakeRemoteFs();
$fs->dirs = [$dir => ['d1p1.img', 'sub'], $dir . '/sub' => ['a.img', 'b.img']];
$fs->files = [
    $dir . '/d1p1.img' => 1000,
    $dir . '/sub/a.img' => 200,
    $dir . '/sub/b.img' => 30,
];
$t->check(
    'a nested subdirectory is summed',
    1230 === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);
$fs->failList = [$dir . '/sub'];
$t->check(
    'a nested subdirectory whose listing fails answers null',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);

/*
 * 5. Links: a link below the image root answers null (no loop, no write);
 *    an image root that is a link is followed.
 */
$fs = new FakeRemoteFs();
// The link has a target, so a stat() that followed it would sum 1000 + 50:
// only lstat() on the children answers null here.
$fs->dirs = [$dir => ['d1p1.img', 'loop'], $dir . '/loop' => ['x.img']];
$fs->files = [$dir . '/d1p1.img' => 1000, $dir . '/loop/x.img' => 50];
$fs->links = [$dir . '/loop'];
$t->check(
    'a link inside the image answers null, not a loop or a partial sum',
    null === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);
$fs = new FakeRemoteFs();
$fs->dirs = [$dir => ['d1p1.img']];
$fs->files = [$dir . '/d1p1.img' => 1000];
$fs->links = [$dir];
$t->check(
    'an image root that is a link is followed',
    1000 === \FOG\Service\ImageSize::remoteSize($fs, '/mnt/nas/images', 'win11')
);

$t->finish();
