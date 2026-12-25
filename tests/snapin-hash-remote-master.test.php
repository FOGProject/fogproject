<?php
/**
 * A snapin on a group mastered by another machine gets its hash read.
 *
 * SnapinHash runs only on the main server (#2998) and hashed only the groups
 * whose master is that machine. A group mastered by a separate storage node,
 * or by a NAS with no FOG software, was never hashed again (#3259). The
 * scanner now hashes the file over SFTP for every master it does not run on.
 * This pins the path, the skip of an unchanged file, and that a failed or
 * unstable read writes nothing: the snapin keeps its last known hash.
 *
 * Usage: php tests/snapin-hash-remote-master.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-hash-remote-master');
// The daemon log writer reads the log size limit once the log exists.
FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * A stream whose second read fails, as a connection that breaks mid-file.
 */
class FailingStream
{
    /** @var resource|null set by PHP */
    public $context;
    /** @var int */
    private $_reads = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return true;
    }

    public function stream_read($length)
    {
        return 0 === $this->_reads++ ? str_repeat('x', $length) : false;
    }

    public function stream_eof()
    {
        return false;
    }

    public function stream_close()
    {
    }
}
stream_wrapper_register('fogfail', FailingStream::class);

/**
 * A fake SFTP connection. sftp_stat() answers as ssh2_sftp_stat() does: an
 * array with 'size', 'mtime' and 'mode', or false. sftpUrl() answers a url
 * fopen() can read, here a file in the test's own directory.
 */
class FakeSnapinFs
{
    /** @var string the directory that stands for the remote server */
    public $root = '';
    /** @var array path => int mtime */
    public $mtimes = [];
    /** @var array path => int size reported in place of the real one */
    public $sizes = [];
    /** @var string[] paths that are directories */
    public $dirs = [];
    /** @var string[] paths whose stat fails */
    public $failStat = [];
    /** @var string[] paths whose open fails */
    public $failOpen = [];
    /** @var string[] paths whose read fails part way */
    public $failRead = [];
    /** @var array path => stat override applied once the file was opened */
    public $afterOpen = [];
    /** @var string[] every path sftpUrl() was asked for */
    public $opened = [];

    public function put($path, $content, $mtime)
    {
        file_put_contents($this->root . '/' . md5($path), $content);
        $this->mtimes[$path] = $mtime;
    }

    public function sftp_stat($path)
    {
        if (in_array($path, $this->failStat, true)) {
            return false;
        }
        if (in_array($path, $this->dirs, true)) {
            return ['size' => 4096, 'mtime' => 1, 'mode' => 0040755];
        }
        if (!isset($this->mtimes[$path])) {
            return false;
        }
        clearstatcache();
        $stat = [
            'size' => $this->sizes[$path]
                ?? filesize($this->root . '/' . md5($path)),
            'mtime' => $this->mtimes[$path],
            'mode' => 0100644
        ];
        if (in_array($path, $this->opened, true)) {
            $stat = ($this->afterOpen[$path] ?? []) + $stat;
        }
        return $stat;
    }

    public function sftpUrl($path)
    {
        $this->opened[] = $path;
        if (in_array($path, $this->failOpen, true)) {
            return $this->root . '/no-such-file';
        }
        if (in_array($path, $this->failRead, true)) {
            return 'fogfail://broken';
        }
        return $this->root . '/' . md5($path);
    }
}

/**
 * Records what the scanner writes back to a snapin.
 */
class SnapinRecorder
{
    /** @var array[] one set of written fields per save */
    public static $saved = [];
    /** @var array */
    private $_fields = [];

    public function __construct($id = 0)
    {
        $this->_fields = ['id' => (int)$id];
    }

    public function set($key, $value)
    {
        $this->_fields[$key] = $value;
        return $this;
    }

    public function save()
    {
        self::$saved[] = $this->_fields;
        return $this;
    }

    /** Forgets the saves of an earlier run. */
    public static function reset()
    {
        self::$saved = [];
    }

    /** @return array<int, array<string, mixed>> */
    public static function saved()
    {
        return self::$saved;
    }
}

/**
 * The scanner with the record swapped for the recorder, and no daemon setup.
 */
class SnapinHashUnderTest extends \FOG\Service\SnapinHash
{
    public function __construct()
    {
    }

    protected function modelClass()
    {
        return 'SnapinRecorder';
    }

    public function remote($ssh, $node, $item)
    {
        $this->updateItemRemote($ssh, $node, $item);
    }

    public function scansRemote()
    {
        return $this->scansRemoteMasters();
    }
}

$root = tempnam(sys_get_temp_dir(), 'fogsnaphash');
unlink($root);
mkdir($root, 0700);
$log = $root . '/service.log';
SnapinHashUnderTest::$log = $log;

$node = new class {
    public function get($key)
    {
        return ['id' => 4, 'snapinpath' => '/mnt/nas/snapins/'][$key];
    }
};
$path = '/mnt/nas/snapins/app.exe';
$source = 'node:4:' . $path;

/*
 * One run over one snapin: what was written, and what was logged.
 */
$run = static function ($fs, array $stored = []) use ($node, $log) {
    SnapinRecorder::reset();
    file_put_contents($log, '');
    $item = (object)($stored + [
        'id' => 8,
        'name' => 'App',
        'file' => 'app.exe',
        'hash' => 'old',
        'size' => 3,
        'fileMtime' => 0,
        'fileSource' => ''
    ]);
    (new SnapinHashUnderTest())->remote($fs, $node, $item);
    return [SnapinRecorder::saved(), (string)file_get_contents($log)];
};
$fake = static function () use ($root) {
    $fs = new FakeSnapinFs();
    $fs->root = $root;
    return $fs;
};

$t->check(
    'the snapin scanner reads remote masters',
    true === (new SnapinHashUnderTest())->scansRemote()
);

/*
 * 1. The path comes from one function: snapinpath + / + the basename.
 */
$t->check(
    'remotePath drops a trailing slash and a directory part',
    $path === \FOG\Service\SnapinHash::remotePath(
        '/mnt/nas/snapins/',
        '/opt/fog/snapins/app.exe'
    )
);

/*
 * 2. The skip decision.
 */
$stored = [
    'hash' => 'abc',
    'size' => '3',
    'fileMtime' => '100',
    'fileSource' => $source
];
$stat = ['size' => 3, 'mtime' => 100];
$needs = static function (array $change, $from = null) use (
    $stored,
    $stat,
    $source
) {
    return \FOG\Service\SnapinHash::needsRehash(
        $change + $stored,
        $stat,
        $from ?? $source
    );
};
$t->check('same size, mtime and source is not read again', false === $needs([]));
$t->check('an empty stored hash is read', true === $needs(['hash' => '']));
$t->check('another size is read', true === $needs(['size' => 4]));
$t->check('another mtime is read', true === $needs(['fileMtime' => 99]));
$t->check(
    'another source with the same size and mtime is read',
    true === $needs([], 'node:5:' . $path)
);

/*
 * 3. A first read writes the hash, size, mtime and source.
 */
$fs = $fake();
$fs->put($path, 'fog', 100);
list($saved, $out) = $run($fs);
$t->check(
    'the hash, size, mtime and source are written',
    [[
        'id' => 8,
        'hash' => hash('sha512', 'fog'),
        'size' => 3,
        'fileMtime' => 100,
        'fileSource' => $source
    ]] === $saved
);
$t->check('the hash is logged', false !== strpos($out, hash('sha512', 'fog')));

/*
 * 4. An unchanged file is not opened and nothing is written.
 */
$fs = $fake();
$fs->put($path, 'fog', 100);
list($saved, $out) = $run($fs, $stored);
$t->check(
    'an unchanged file is not read and nothing is written',
    [] === $saved && [] === $fs->opened
        && false !== strpos($out, 'Unchanged, hash kept')
);
list($saved) = $run($fs, ['fileSource' => 'node:5:' . $path] + $stored);
$t->check(
    'the same size and mtime from another source is hashed again',
    $source === ($saved[0]['fileSource'] ?? null)
);
list($saved) = $run($fs, ['hash' => ''] + $stored);
$t->check(
    'an empty stored hash is hashed again',
    hash('sha512', 'fog') === ($saved[0]['hash'] ?? null)
);

/*
 * 5. A zero-byte file is a file: its hash is written.
 */
$fs = $fake();
$fs->put($path, '', 100);
list($saved) = $run($fs);
$t->check(
    'a zero-byte file is hashed and written',
    hash('sha512', '') === ($saved[0]['hash'] ?? null)
        && 0 === ($saved[0]['size'] ?? null)
);

/*
 * 6. A file larger than one chunk is hashed whole.
 */
$big = str_repeat('a', 1048576) . str_repeat('b', 1048576) . 'end';
$fs = $fake();
$fs->put($path, $big, 100);
list($saved) = $run($fs);
$t->check(
    'a file of several chunks is hashed whole',
    hash('sha512', $big) === ($saved[0]['hash'] ?? null)
        && strlen($big) === ($saved[0]['size'] ?? null)
);

/*
 * 7. Nothing is written when the file cannot be read, or changes under the
 *    read: the old hash stays.
 */
$kept = static function ($label, $fs, $message) use ($t, $run) {
    list($saved, $out) = $run($fs);
    $t->check(
        $label,
        [] === $saved && false !== strpos($out, 'App: ' . $message)
    );
};
$unread = 'Hash not read, keeping the last known hash';
$changed = 'Changed while hashing, keeping the last known hash';

$kept('a missing file keeps the hash', $fake(), $unread);
$fs = $fake();
$fs->dirs = [$path];
$kept('a directory at the path keeps the hash', $fs, $unread);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->failStat = [$path];
$kept('a failed stat keeps the hash', $fs, $unread);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->failOpen = [$path];
$kept('a failed open keeps the hash', $fs, $unread);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->failRead = [$path];
$fs->sizes = [$path => 1048576];
$t->check(
    'a read that fails part way answers null',
    null === \FOG\Service\SnapinHash::remoteHash($fs, $path)
);
$kept('a read that fails part way keeps the hash', $fs, $unread);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->sizes = [$path => 4000];
$kept('a stream that ends short of the size keeps the hash', $fs, $unread);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->afterOpen = [$path => ['mtime' => 101]];
$kept('another mtime after the read keeps the hash', $fs, $changed);
$fs = $fake();
$fs->put($path, 'fog', 100);
$fs->afterOpen = [$path => ['size' => 4]];
$kept('another size after the read keeps the hash', $fs, $changed);

/*
 * 8. The remote pass does not take an item the local pass took.
 */
$items = [(object)['id' => '1'], (object)['id' => 2], (object)['id' => 3]];
$left = \FOG\Service\FOGItemScanner::unscannedItems($items, [1, 3]);
$t->check(
    'items the local pass took are dropped',
    1 === count($left) && 2 === $left[0]->id
);

/*
 * 9. The whole pass, against the scanner stubs: a local master of group 3
 *    (node 7) and a remote master of group 4 (node 9). Item 11 is in both.
 */
$pass = static function (array $scenario) {
    $proc = proc_open(
        [
            PHP_BINARY,
            __DIR__ . '/lib/scanner-transcript.php',
            'SnapinHash',
            dirname(__DIR__) . '/packages/web/src/Service',
            json_encode($scenario)
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return $out;
};
$scenario = [
    'masterIDs' => [9],
    'remoteNodes' => [
        9 => ['ftppath' => '/images', 'name' => 'Nas', 'storagegroupID' => 4]
    ],
    'groupItems' => [3 => [11], 4 => [11, 22]]
];
$out = $pass($scenario);
$t->check(
    'the remote pass reads the item only the remote group holds',
    false !== strpos($out, '[updateItemRemote #22]')
);
$t->check(
    'the remote pass does not read the item the local pass took',
    false !== strpos($out, 'Trying Snapin hash for: item11')
        && false === strpos($out, '[updateItemRemote #11]')
);

/*
 * 10. An item whose read throws does not stop the next one.
 */
$out = $pass(
    ['groupItems' => [3 => [11], 4 => [22, 33]], 'throwFor' => [22]]
    + $scenario
);
$t->check(
    'the item after a failed one is read, and the connection is closed',
    false !== strpos($out, 'Cannot read item22 over SFTP')
        && false !== strpos($out, '[updateItemRemote #33]')
        && false !== strpos($out, '[disconnect]')
);

array_map('unlink', glob($root . '/*'));
rmdir($root);

$t->finish();
