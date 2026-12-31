<?php
/**
 * UploadToken::forTask() mints the capture upload token only when every
 * condition holds (#3028).
 *
 * The three variables fogcontentupurl, fogcontentuppin and fogcontentuptoken
 * carry a write credential to FOS, so a token exists only for a unicast
 * capture on the task's own node that takes captures, serves HTTPS and has a
 * pin, when FOS asked with contentup=1 and the main server made the staging
 * folder. This drives the real FOG\Net\UploadToken with fakes for the UPDATE,
 * the host MAC and the SFTP step. It checks that:
 *
 *  - every condition fails closed: the three values are empty and the task
 *    stores no hash;
 *  - the stored value is the sha256 of the token, never the token;
 *  - a call that asks and gets no offer clears an earlier hash, and a call
 *    that does not ask writes one UPDATE that is bound to the address that
 *    got the token (upload-token-new-boot-db.test.php runs it, #4130);
 *  - a node whose FTP path and root path differ gets no token;
 *  - the SFTP step gets the node and the host's folder name, a failed step
 *    gives no token, and the step empties the staging folder (a link, a
 *    directory or a failed delete gives no token);
 *  - the pin of a node on this machine is read live;
 *  - hostinfo.php sends the three values after the content values and
 *    before the report token, with contentup=1 as the ask;
 *  - Task keeps the hash out of every save() but the insert.
 *
 * Needs no database.
 *
 * Usage: php tests/upload-token.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('upload-token');
FogTestHarness::fakeDb();

use FOG\Net\ContentToken;
use FOG\Net\UploadToken;

$t = new FogChecks();

/**
 * A model stand-in: get() and set() over an array.
 */
class UploadTokenFakeModel
{
    /** @var array */
    public $f;

    public function __construct(array $f)
    {
        $this->f = $f;
    }

    public function get($k)
    {
        return $this->f[$k] ?? null;
    }

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }
}

/**
 * A task type stand-in.
 */
class UploadTokenFakeType
{
    public $capture;
    public $multicast;

    public function __construct($capture = true, $multicast = false)
    {
        $this->capture = $capture;
        $this->multicast = $multicast;
    }

    public function isCapture()
    {
        return $this->capture;
    }

    public function isMulticast()
    {
        return $this->multicast;
    }
}

$pin = base64_encode(hash('sha256', 'node key', true));
$livePin = base64_encode(hash('sha256', 'live key', true));

/**
 * One scenario. Returns [values, writes, task, prepared].
 *
 * @param array $o overrides: node, task, type, asked, ip, mac, local, live,
 *                 exec, prepare
 *
 * @return array
 */
$run = function (array $o = []) use ($pin, $livePin) {
    $node = new UploadTokenFakeModel(
        ($o['node'] ?? []) + [
            'id' => 7, 'ip' => '10.0.0.5', 'webroot' => 'fog',
            'path' => '/images', 'ftppath' => '/images',
            'serveHttps' => 1, 'acceptUpload' => 1, 'tlsPin' => $pin,
        ]
    );
    $task = $o['taskObj'] ?? new UploadTokenFakeModel(
        ($o['task'] ?? []) + ['id' => 99, 'hostID' => 4, 'storagenodeID' => 7, 'uploadTokenHash' => '']
    );
    $type = $o['type'] ?? new UploadTokenFakeType();
    $writes = [];
    $prepared = [];
    $io = [
        'exec' => function ($sql, $b) use (&$writes, $o) {
            $writes[] = ['sql' => $sql] + $b;
            return $o['exec'] ?? true;
        },
        'changed' => function ($sql, $b) use (&$writes, $o) {
            $writes[] = ['sql' => $sql] + $b;
            return ($o['exec'] ?? true) ? 1 : -1;
        },
        'who' => function () {
            return 'lab-4';
        },
        'log' => function () {
        },
        'ip' => function () use ($o) {
            return $o['ip'] ?? '10.0.0.50';
        },
        'mac' => function ($taskObj) use ($o) {
            return $o['mac'] ?? '00:11:22:33:44:55';
        },
        'isLocal' => function ($host) use ($o) {
            return $o['local'] ?? false;
        },
        'livePin' => function ($url) use ($o, $livePin) {
            return $o['live'] ?? $livePin;
        },
        'capturePool' => static function (int $node, int $pool) use ($o): array {
            if (7 !== $node || 23 !== $pool) {
                throw new \RuntimeException('unexpected capture pool');
            }
            return $o['pool'];
        },
        'prepare' => function ($n, $mac, $pool) use (&$prepared, $o) {
            $prepared[] = null === $pool ? [$n->get('id'), $mac] : [$n->get('id'), $mac, $pool];
            return $o['prepare'] ?? true;
        },
    ];
    $values = UploadToken::forTask($task, $type, $o['nodeNull'] ?? false ? null : $node, $o['asked'] ?? true, $io);
    return [$values, $writes, $task, $prepared];
};

$empty = ['fogcontentupurl' => '', 'fogcontentuppin' => '', 'fogcontentuptoken' => ''];

// The good case.
list($v, $w, $task, $prep) = $run();
$t->check(
    'a good capture gets the three values',
    ['fogcontentupurl', 'fogcontentuppin', 'fogcontentuptoken'] === array_keys($v)
    && 'https://10.0.0.5/fog/service/content.php' === $v['fogcontentupurl']
    && $pin === $v['fogcontentuppin']
    && 1 === preg_match('/^[0-9a-f]{64}$/', $v['fogcontentuptoken'])
);
$t->check(
    'every name starts with the content prefix, so the kernel line drops it',
    [] === array_filter(UploadToken::NAMES, function ($n) {
        return 0 !== strpos($n, ContentToken::PREFIX);
    })
);
$t->check(
    'one write stores the sha256 of the token, not the token, with the address of the requester',
    1 === count($w)
    && hash('sha256', $v['fogcontentuptoken']) === $w[0][':hash']
    && '10.0.0.50' === $w[0][':ip']
    && 99 === $w[0][':id']
    && !in_array($v['fogcontentuptoken'], $w[0], true)
    && hash('sha256', $v['fogcontentuptoken']) === $task->get('uploadTokenHash')
);
$t->check(
    'the SFTP step gets the node and the lowercase MAC without colons',
    [[7, '001122334455']] === $prep
);

$pinnedPool = ['path' => '/pool', 'ftppath' => '/pool-alias', 'uuid' => 'pool-id'];
$pinnedTask = ['capturePathID' => 23];
list($v, , , $prep) = $run([
    'node' => ['path' => '/pool', 'ftppath' => '/pool-alias'],
    'task' => $pinnedTask,
    'pool' => $pinnedPool,
]);
$t->check('HTTPS preparation uses the admitted store and its expected UUID',
    '' !== $v['fogcontentuptoken'] && [[7, '001122334455', $pinnedPool]] === $prep);
list($v, , , $prep) = $run(['task' => $pinnedTask, 'pool' => $pinnedPool]);
$t->check('a pinned task cannot prepare the legacy store', $empty === $v && [] === $prep);

// A second mint replaces the hash.
$task2 = new UploadTokenFakeModel(['id' => 99, 'hostID' => 4, 'storagenodeID' => 7, 'uploadTokenHash' => '']);
list($first) = $run(['taskObj' => $task2]);
$firstHash = $task2->get('uploadTokenHash');
list($second, $w2) = $run(['taskObj' => $task2]);
$t->check(
    'a second mint replaces the hash, so the first token stops matching',
    $first['fogcontentuptoken'] !== $second['fogcontentuptoken']
    && hash('sha256', $second['fogcontentuptoken']) === $task2->get('uploadTokenHash')
    && $firstHash !== $task2->get('uploadTokenHash')
    && 1 === count($w2)
);

// Every condition fails closed. The call that asks and mints nothing clears
// an earlier hash, because TaskQueue::_moveUpload() reads a stored hash as
// "the capture is in the staging folder".
$closed = [
    'a deploy task' => ['type' => new UploadTokenFakeType(false)],
    'a multicast task' => ['type' => new UploadTokenFakeType(true, true)],
    'no node' => ['nodeNull' => true],
    'a node with no id' => ['node' => ['id' => 0]],
    'a node that is not the task node' => ['task' => ['storagenodeID' => 8]],
    'acceptUpload off' => ['node' => ['acceptUpload' => 0]],
    'serveHttps off' => ['node' => ['serveHttps' => 0]],
    'no node address' => ['node' => ['ip' => '']],
    'no pin' => ['node' => ['tlsPin' => '']],
    'a pin of the wrong shape' => ['node' => ['tlsPin' => 'nope']],
    'a local node with no live pin' => ['local' => true, 'live' => ''],
    'no host MAC' => ['mac' => ''],
    'a host MAC of the wrong shape' => ['mac' => 'zz:11:22:33:44:55'],
    'an FTP path that is not the root path' => ['node' => ['ftppath' => '/other']],
    'a failed SFTP step' => ['prepare' => false],
];
$earlier = hash('sha256', 'earlier');
foreach ($closed as $label => $o) {
    $o['task'] = ($o['task'] ?? []) + ['uploadTokenHash' => $earlier];
    list($v, $w, $task, $prep) = $run($o);
    $t->check(
        "$label: the three values are empty and an earlier hash is cleared",
        $empty === $v && '' === $task->get('uploadTokenHash')
            && 1 === count($w) && '' === $w[0][':hash']
    );
}
// A call that does not ask only sets the mark, and only from the address that
// got the token (#4130).
list($v, $w, $task) = $run(['asked' => false, 'task' => ['uploadTokenHash' => $earlier]]);
$t->check(
    'FOS did not ask: the values are empty, the hash stays, and the one write sets the mark for the hash and the address',
    $empty === $v && $earlier === $task->get('uploadTokenHash')
    && 1 === count($w) && 0 === strpos($w[0]['sql'], 'UPDATE `tasks` SET `taskUploadIP` = :mark WHERE ')
    && [UploadToken::ASKED_AGAIN, 99, $earlier, '10.0.0.50'] === [$w[0][':mark'], $w[0][':id'], $w[0][':hash'], $w[0][':ip']]
);
$t->check('the mark is no address', false === filter_var(UploadToken::ASKED_AGAIN, FILTER_VALIDATE_IP));
$t->check('FOS did not ask and the task holds no token: no write', [] === $run(['asked' => false])[1]);
$t->check(
    'FOS did not ask and the request has no address: no write',
    [] === $run(['asked' => false, 'ip' => '', 'task' => ['uploadTokenHash' => $earlier]])[1]
);
// A failed write changes no answer. No token goes out that is not stored.
foreach ([
    'the mark' => ['asked' => false],
    'the token' => [],
    'the clear' => ['prepare' => false],
] as $what => $o) {
    $t->check(
        "a failed write of $what: the values are empty",
        $empty === $run($o + ['exec' => false, 'task' => ['uploadTokenHash' => $earlier]])[0]
    );
}
// The roots: a trailing slash is not a difference.
list($v) = $run(['node' => ['ftppath' => '/images/', 'path' => '/images']]);
$t->check('an FTP path and a root path that differ only by a trailing slash mint', '' !== $v['fogcontentuptoken']);
list($v, $w, $task, $prep) = $run(['node' => ['ftppath' => '/other']]);
$t->check('different roots: no token and no SFTP step', $empty === $v && [] === $prep);
// A later mint replaces the hash.
$task3 = new UploadTokenFakeModel(['id' => 99, 'hostID' => 4, 'storagenodeID' => 7, 'uploadTokenHash' => $earlier]);
list($minted) = $run(['taskObj' => $task3]);
$t->check('a call that asks and mints replaces it', hash('sha256', $minted['fogcontentuptoken']) === $task3->get('uploadTokenHash'));
// A failed SFTP step is never followed by a mint.
list($v, $w, $task, $prep) = $run(['prepare' => false]);
$t->check('a failed SFTP step mints nothing and asks once', $empty === $v && 1 === count($prep));
$t->check(
    'no SFTP step runs when an earlier condition fails',
    [] === $run(['node' => ['acceptUpload' => 0]])[3] && [] === $run(['asked' => false])[3]
);
// The pin of a node on this machine is read live.
list($v) = $run(['local' => true]);
$t->check('the pin of a node on this machine is read live', $livePin === $v['fogcontentuppin']);
// An IPv6 node is in brackets.
list($v) = $run(['node' => ['ip' => '2001:db8::5']]);
$t->check('an IPv6 node address is in brackets', 'https://[2001:db8::5]/fog/service/content.php' === $v['fogcontentupurl']);

// macDir().
$t->check('macDir() lowercases and strips colons, dashes and dots', '0a1b2c3d4e5f' === UploadToken::macDir('0A-1B:2C.3D4E5F'));
foreach (['', '../etc', '0011223344', '00112233445566', 'gg1122334455'] as $bad) {
    $t->check('macDir() refuses ' . json_encode($bad), '' === UploadToken::macDir($bad));
}

// primaryMac(): one lookup for the mint and the endpoint.
$seen = [];
$mac = UploadToken::primaryMac(4, function ($sql, $b) use (&$seen) {
    $seen[] = [$sql, $b];
    return [['hmMAC' => 'AA:BB:CC:DD:EE:FF']];
});
$t->check(
    'primaryMac() reads the primary MAC of the host through the seam',
    'AA:BB:CC:DD:EE:FF' === $mac && 1 === count($seen)
    && false !== strpos($seen[0][0], '`hmPrimary` = 1') && [':id' => 4] === $seen[0][1]
);
$t->check('primaryMac() answers "" when the host has none', '' === UploadToken::primaryMac(4, function ($sql, $b) {
    return [];
}));

// prepareFolder(): the staging folder has no committed file after it.
/**
 * An SFTP stand-in over an array of path => mode.
 */
class UploadTokenFakeSsh
{
    public $username;
    public $password;
    public $host;
    public $fs = [];
    public $failUnlink = '';
    public $listFails = false;
    public $unlinked = [];

    public function connect($a, $port)
    {
        return true;
    }

    public function disconnect()
    {
    }

    public function lastFailure()
    {
        return '';
    }

    public function failureText(string $text): string
    {
        return $text;
    }

    public function exists($p)
    {
        return isset($this->fs[$p]);
    }

    public function sftp_mkdir($p, $m)
    {
        $this->fs[$p] = 040755;
        return true;
    }

    public function sftp_chmod($p, $m)
    {
        return true;
    }

    public function listDir($d)
    {
        if ($this->listFails) {
            return null;
        }
        $out = [];
        foreach (array_keys($this->fs) as $p) {
            if (dirname($p) === $d) {
                $out[] = basename($p);
            }
        }
        return $out;
    }

    public function sftp_lstat($p)
    {
        return isset($this->fs[$p]) ? ['mode' => $this->fs[$p]] : false;
    }

    public function unlinkFile($p)
    {
        if ('' !== $this->failUnlink && substr($p, -strlen($this->failUnlink)) === $this->failUnlink) {
            return false;
        }
        $this->unlinked[] = $p;
        unset($this->fs[$p]);
        return true;
    }
}

/**
 * Sets the SFTP session that prepareFolder() uses.
 */
class UploadTokenProbe extends UploadToken
{
    public static function useSsh($ssh)
    {
        self::$FOGSSH = $ssh;
    }
}

$prepNode = new class(['id' => 7, 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.5']) extends UploadTokenFakeModel {
    public function sshPort()
    {
        return 22;
    }
};
$dir = '/images/dev-https/001122334455';
$runPrep = function (array $fs, array $opts = []) use ($prepNode) {
    $ssh = new UploadTokenFakeSsh();
    $ssh->fs = $fs;
    foreach ($opts as $k => $v) {
        $ssh->$k = $v;
    }
    UploadTokenProbe::useSsh($ssh);
    return [UploadToken::prepareFolder($prepNode, '001122334455'), $ssh];
};
list($ok, $ssh) = $runPrep([]);
$t->check('prepareFolder() makes both folders and leaves the second empty', $ok && isset($ssh->fs[$dir]) && [] === $ssh->listDir($dir));
list($ok, $ssh) = $runPrep([
    '/images/dev-https' => 040755,
    $dir => 040777,
    $dir . '/d1p2.img.000' => 0100664,
    $dir . '/old.part' => 0100664,
]);
$t->check(
    'a stale committed file is gone after the mint, and a .part file waits for the reset of the node (#4172)',
    $ok && ['old.part'] === $ssh->listDir($dir) && [$dir . '/d1p2.img.000'] === $ssh->unlinked
);
list($ok, $ssh) = $runPrep([
    '/images/dev-https' => 040755,
    $dir => 040777,
    $dir . '/a.img' => 0100664,
    $dir . '/b.img' => 0100664,
], ['failUnlink' => 'b.img']);
$t->check('a delete that fails gives no token', !$ok);
list($ok, $ssh) = $runPrep(['/images/dev-https' => 040755, $dir => 040777], ['listFails' => true]);
$t->check('a listing that fails gives no token', !$ok);
list($ok, $ssh) = $runPrep(['/images/dev-https' => 040755, $dir => 040777, $dir . '/link' => 0120777]);
$t->check('a symlink in the folder gives no token, and is not followed', !$ok && [] === $ssh->unlinked);
list($ok, $ssh) = $runPrep(['/images/dev-https' => 040755, $dir => 040777, $dir . '/sub' => 040755]);
$t->check('a directory in the folder gives no token', !$ok && [] === $ssh->unlinked);

// #4504: FOS then captures over NFS and says nothing, so the log says why.
$whole = ['/images/dev-https' => 040755, $dir => 040777];
foreach ([
    'the folder could not be listed' => [$whole, ['listFails' => true]],
    'the folder holds something that is not a file' => [$whole + [$dir . '/link' => 0120777], []],
    'an old file could not be deleted' => [$whole + [$dir . '/b.img' => 0100664], ['failUnlink' => 'b.img']],
] as $why => $run) {
    $log = FogTestHarness::errorLogOf(static function () use ($runPrep, $run) {
        $runPrep($run[0], $run[1]);
    });
    $t->check(
        "a folder that is not ready is logged once, with the node and the reason ($why): " . json_encode($log),
        ["Capture over HTTPS is off for this task: the staging folder on storage node 7 is not ready: $why"] === $log
    );
}
foreach ([
    'login' => 'the node refused the SSH login',
    'connect' => 'no SSH connection (the node did not answer, or PHP has no ssh2 extension)',
    'hostkey' => 'the host key is not the approved one',
    'throws' => 'no route to the node'
] as $how => $why) {
    UploadTokenProbe::useSsh(new class($how) extends UploadTokenFakeSsh {
        /** @var string */
        private $_how;

        public function __construct($how)
        {
            $this->_how = $how;
        }

        public function connect($a, $port)
        {
            if ('throws' === $this->_how) {
                throw new \RuntimeException('no route to the node');
            }
            return false;
        }

        public function lastFailure()
        {
            return $this->_how;
        }

        // As FOGSSH: its own text for a host key only.
        public function failureText(string $text): string
        {
            return 'hostkey' === $this->_how ? 'the host key is not the approved one' : $text;
        }
    });
    $log = FogTestHarness::errorLogOf(static function () use ($prepNode) {
        UploadToken::prepareFolder($prepNode, '001122334455');
    });
    $t->check(
        "a connection that fails ($how) is logged with its own cause: " . json_encode($log),
        1 === count($log) && $why === substr($log[0], -strlen($why)) && false !== strpos($log[0], 'storage node 7 is not ready: ')
    );
}
$real = new \ReflectionClass(\FOG\Net\FOGSSH::class);
$t->check('FOGSSH has the methods that this fake has', $real->hasMethod('lastFailure') && $real->hasMethod('failureText'));
$log = FogTestHarness::errorLogOf(static function () use ($runPrep, $whole) {
    $runPrep($whole);
});
$t->check('a folder that is ready writes no line', [] === $log);

// hostinfo.php: the order and the ask.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
$at = function (string $needle) use ($src) {
    return strpos($src, $needle);
};
$t->check(
    'hostinfo.php mints the upload token after the content values and before the report token',
    false !== $at('UploadToken::forTask(')
    && $at('ContentToken::forTask(') < $at('UploadToken::forTask(')
    && $at('UploadToken::forTask(') < $at('ReportToken::forTask(')
);
$t->check(
    'hostinfo.php passes contentup=1 from the request as the ask, and the node the reply names',
    1 === preg_match("/UploadToken::forTask\(\s*\\\$Task,\s*\\\$TaskType,\s*\\\$StorageNode \?\? null,\s*'1' === \(string\)FOGCore::requestParam\('contentup', ''\)/", $src)
);
$t->check('hostinfo.php sends every returned name', 1 === preg_match('/UploadToken::forTask\(.*?\) as \$key => \$val\) \{\s*\$repFields\[\$key\] = \$val;/s', $src));

// Task: the hash is written on insert only.
$taskSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Items/Task.php');
$t->check("Task maps uploadTokenHash to taskUploadTokenHash", false !== strpos($taskSrc, "'uploadTokenHash' => 'taskUploadTokenHash'"));
$t->check(
    'Task lists uploadTokenHash in the insert-only fields',
    1 === preg_match('/databaseFieldsInsertOnly = \[[^\]]*\'uploadTokenHash\'/s', $taskSrc)
);
// The node view keeps the hash, as content.php finds the task by it.
$readSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Db/NodeReadSchema.php');
$t->check('the node view exempts taskUploadTokenHash from the secret mask', false !== strpos($readSrc, "'tasks.taskUploadTokenHash'"));

$t->finish();
