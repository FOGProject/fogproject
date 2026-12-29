<?php
/**
 * The shared world of the remote pull database tests (ADR 0055, slice 3b).
 *
 * Included by tests/remote-pull-cut-db.test.php and
 * tests/remote-pull-pass-db.test.php after they have checked FOG_TEST_DSN. It
 * builds a scratch database from the manifest (efdBoot()), a storage root on
 * disk, a local image with live files, a remote server row and a linked
 * image, and it stands in for the SOURCE server: RpfWorld answers the list,
 * the grant and content.php at ImagePull::$fetcher, the one place the pull
 * meets the network. Everything else is real: the real pass, the real
 * source, the real database and the real child process.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

require_once __DIR__ . '/edit-field-db.php';

use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Service\ImagePull;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\RemotePull;

/** The API token of the source server, in the clear, as the pass reads it. */
const RPF_API_TOKEN = 'rpf-api-token';

/**
 * The source server, as the pull sees it.
 */
class RpfWorld
{
    /** @var array path => bytes of the source's current generation */
    public $files = [];
    /** @var int the source's generation */
    public $generation = 2;
    /** @var int the image's id on the source */
    public $remoteID = 41;
    /** @var string the image's name on the source */
    public $name = 'win11';
    /** @var bool the list's transferable flag */
    public $transferable = true;
    /** @var array optional fields the source adds to its listing */
    public $listFields = [];
    /** @var array[] more rows of the listing, for other images */
    public $listMore = [];
    /** @var bool whether the list names the image */
    public $listed = true;
    /** @var array class => the body of the source's /{class}/export */
    public $exports = [];
    /** @var string[] export classes the token may not read: the source answers 403 */
    public $exportDenied = [];
    /** @var bool whether the source's host export times out */
    public $hostExportTimesOut = false;
    /** @var bool the source is older than slice 3c: it ignores ?group= */
    public $ignoreGroupFilter = false;
    /** @var int the list's HTTP status */
    public $listStatus = 200;
    /** @var int the list's curl error number */
    public $listErrno = 0;
    /** @var string the list's curl error text */
    public $listError = '';
    /** @var bool the list answers 200 with a body past RemotePull::LIST_MAX */
    public $listOversize = false;
    /** @var int the grant's HTTP status */
    public $grantStatus = 201;
    /**
     * The image row the grant carries (#3050).
     *
     * @var array
     */
    public $imageRow = [];
    /** @var string the pin of the content server */
    public $pin;
    /** @var string the transfer token the last grant minted */
    public $token = '';
    /** @var int|null after this many file requests, the next ends in curl error 56 */
    public $cutAfterFiles = null;
    /** @var int how many file requests were served */
    public $fileCount = 0;
    /** @var list<array{0: string, 1: string, 2: string}> every request: [method, kind, detail] */
    public $log = [];
    /** @var list<string> the query string of every list and grant request (#3577) */
    public $queries = [];
    /** @var callable|null fn(string $kind) called before each answer */
    public $onRequest = null;

    /**
     * Forgets the recorded requests.
     *
     * @return void
     */
    public function forget(): void
    {
        $this->log = [];
        $this->queries = [];
    }

    public function __construct()
    {
        $this->pin = str_repeat('P', 43) . '=';
    }

    /**
     * @return string the manifest body the source serves
     */
    public function manifestBody(): string
    {
        $files = [];
        $paths = array_keys($this->files);
        sort($paths, SORT_STRING);
        foreach ($paths as $path) {
            $files[] = ['path' => (string)$path, 'size' => strlen($this->files[$path]), 'sha256' => hash('sha256', $this->files[$path])];
        }
        return json_encode(['generation' => $this->generation, 'files' => $files], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Counts the file requests of a path.
     *
     * @param string $path the manifest path
     *
     * @return int
     */
    public function fileRequests(string $path): int
    {
        $n = 0;
        foreach ($this->log as $entry) {
            if ('file' === $entry[1] && $path === $entry[2]) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * The fetcher: ImagePull::$fetcher.
     *
     * @param string   $url     the URL
     * @param array    $options the curl options
     * @param callable $onBody  fn($chunk, $status): bool
     *
     * @return array
     */
    public function handle($url, $options, $onBody): array
    {
        $parts = parse_url($url);
        $path = (string)($parts['path'] ?? '');
        parse_str((string)($parts['query'] ?? ''), $q);
        $method = (string)($options[CURLOPT_CUSTOMREQUEST] ?? 'GET');
        $bearer = '';
        foreach ((array)($options[CURLOPT_HTTPHEADER] ?? []) as $h) {
            if (0 === strpos($h, 'Authorization: Bearer ')) {
                $bearer = substr($h, strlen('Authorization: Bearer '));
            }
        }
        $deliver = function (string $body, int $status) use ($onBody): array {
            $ok = $onBody($body, $status);
            return ['status' => $status, 'error' => $ok ? '' : 'Failure writing output to destination', 'errno' => $ok ? 0 : 23, 'headers' => []];
        };
        if ('/api/v1/imagetransfer' === substr($path, -21)) {
            $this->log[] = [$method, 'list', ''];
            $this->queries[] = (string)($parts['query'] ?? '');
            $this->_hook('list');
            if (0 !== $this->listErrno) {
                return ['status' => 0, 'error' => $this->listError, 'errno' => $this->listErrno, 'headers' => []];
            }
            if ($this->listOversize) {
                // A 200 whose body runs past the cap: the callback stops it.
                return $deliver(str_repeat('x', \FOG\Service\RemotePull::LIST_MAX + 1), 200);
            }
            if (200 !== $this->listStatus || RPF_API_TOKEN !== $bearer) {
                return $deliver('x', 200 !== $this->listStatus ? $this->listStatus : 401);
            }
            $rows = $this->listed ? [[
                'id' => $this->remoteID, 'name' => $this->name, 'generation' => $this->generation,
                'size' => array_sum(array_map('strlen', $this->files)), 'transferable' => $this->transferable,
            ] + $this->listFields] : [];
            return $deliver(json_encode(['data' => array_merge($rows, $this->listMore),'page' => [], 'links' => []]), 200);
        }
        if (1 === preg_match('#/api/v1/imagetransfer/(\d+)$#', $path, $m)) {
            $this->log[] = [$method, 'grant', $m[1]];
            $this->queries[] = (string)($parts['query'] ?? '');
            $this->_hook('grant');
            if (RPF_API_TOKEN !== $bearer) {
                return $deliver('x', 401);
            }
            if (201 !== $this->grantStatus) {
                return $deliver('x', $this->grantStatus);
            }
            $this->token = bin2hex(random_bytes(32));
            return $deliver(
                json_encode(
                    [
                        'image' => $this->imageRow, 'generation' => $this->generation, 'manifest' => hash('sha256', $this->manifestBody()),
                        'url' => 'https://src.example.test/fog/service/content.php', 'pin' => $this->pin,
                        'token' => $this->token, 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
                    ]
                ),
                201
            );
        }
        // content.php
        $op = (string)($q['op'] ?? '');
        $file = (string)($q['path'] ?? '');
        $this->log[] = [$method, $op, $file];
        $this->_hook($op);
        if ($bearer !== $this->token || (string)$this->remoteID !== (string)($q['imageid'] ?? '')
            || 'sha256//' . $this->pin !== ($options[CURLOPT_PINNEDPUBLICKEY] ?? '')
        ) {
            return $deliver('unauthorized', 401);
        }
        if ('manifest' === $op) {
            return $deliver($this->manifestBody(), 200);
        }
        if ('file' === $op && isset($this->files[$file])) {
            if (null !== $this->cutAfterFiles && $this->fileCount >= $this->cutAfterFiles) {
                return ['status' => 0, 'error' => 'Recv failure: Connection reset by peer', 'errno' => 56, 'headers' => []];
            }
            $this->fileCount++;
            return $deliver($this->files[$file], 200);
        }
        return $deliver('not found', 404);
    }

    /**
     * @param string $kind the request kind
     *
     * @return void
     */
    private function _hook(string $kind): void
    {
        if (null !== $this->onRequest) {
            ($this->onRequest)($kind);
        }
    }
}

/**
 * A launcher for the child: argv = child file, free bytes or '-', 'kill' or
 * '-'. 'kill' ends the child with SIGKILL right after its first "moved" line.
 *
 * @param string $file where to write it
 *
 * @return void
 */
function rpfWriteLauncher(string $file): void
{
    file_put_contents(
        $file,
        <<<'PHP'
<?php
require $argv[1];
class KillOut
{
    public $context;
    private $_o;
    public function stream_open($path, $mode, $options, &$opened)
    {
        $this->_o = fopen('php://stdout', 'w');
        return true;
    }
    public function stream_write($data)
    {
        fwrite($this->_o, $data);
        fflush($this->_o);
        if (false !== strpos($data, '"moved"')) {
            posix_kill(posix_getpid(), SIGKILL);
        }
        return strlen($data);
    }
    public function stream_flush()
    {
        return true;
    }
}
stream_wrapper_register('killout', 'KillOut');
$out = 'kill' === $argv[3] ? fopen('killout://out', 'w') : STDOUT;
$child = new ImagePullChild(STDIN, $out);
if ('-' !== $argv[2]) {
    $free = (int)$argv[2];
    $child->freeOf = function () use ($free) {
        return $free;
    };
}
exit($child->run());
PHP
    );
}

/**
 * Builds the scratch database and the world around the pass.
 *
 * @param string $label the test's own name, used in the database name
 *
 * @return array pdo, root (the storage root), node (the local master), world
 *               (RpfWorld), work (the scratch folder)
 */
function rpfBoot(string $label): array
{
    $pdo = efdBoot($label);
    // The classes that extend FOG classes need the autoloader efdBoot() built.
    require_once __DIR__ . '/remote-pull-classes.php';
    $pdo->exec("SET SESSION sql_mode = ''");
    // The rows an image row joins to, so that Image::isValid() is true.
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
    $pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
    $pdo->exec(
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) "
        . "VALUES (1, 'Everything', 'all')"
    );
    $reserved = tempnam(sys_get_temp_dir(), 'fog-rpf-');
    $work = $reserved . '.d';
    mkdir($work . '/images', 0755, true);
    register_shutdown_function(function () use ($work, $reserved) {
        $rm = function ($dir) use (&$rm) {
            $st = @lstat($dir);
            if (false === $st) {
                return;
            }
            if (0040000 !== ($st['mode'] & 0170000)) {
                @unlink($dir);
                return;
            }
            @chmod($dir, 0700);
            foreach ((array)@scandir($dir) as $n) {
                if ('.' !== $n && '..' !== $n) {
                    $rm($dir . '/' . $n);
                }
            }
            @rmdir($dir);
        };
        $rm($work);
        @unlink($reserved);
    });
    $root = $work . '/images';
    $node = (object)['id' => 7, 'name' => 'master', 'ip' => '127.0.0.1', 'ftppath' => $root, 'storagegroupID' => 1];
    RpfRemote::$master = $node;
    RpfPull::$script = dirname(__DIR__, 2) . '/packages/service/FOGSyncReplicator/imagepull.php';
    $world = new RpfWorld();
    ImagePull::$fetcher = [$world, 'handle'];
    // The source's name resolves to a public address; no lookup leaves the box.
    RemotePull::$resolver = function ($host) {
        return 'src.example.test' === $host ? ['198.51.100.7'] : [];
    };
    RpfSource::$taskHook = null;
    RpfSource::$enabledAtCheck = [];
    return ['pdo' => $pdo, 'root' => $root, 'node' => $node, 'world' => $world, 'work' => $work];
}

/**
 * The local image: its row, its live files, its manifest and its verified row
 * on the local master.
 *
 * @param \PDO   $pdo     the connection
 * @param string $root    the storage root
 * @param int    $id      the image id
 * @param string $folder  the image path
 * @param array  $files   path => bytes
 * @param int    $gen     the generation
 * @param int    $enabled imageEnabled
 *
 * @return void
 */
function rpfLocalImage(\PDO $pdo, string $root, int $id, string $folder, array $files, int $gen, int $enabled): void
{
    foreach ($files as $path => $bytes) {
        $full = $root . '/' . $folder . '/' . $path;
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0755, true);
        }
        file_put_contents($full, $bytes);
    }
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, "
        . "`imageOSID`, `imageEnabled`, `imageGeneration`) VALUES ($id, 'win11', '$folder', 1, 1, 1, $enabled, $gen)"
    );
    $manifest = [];
    foreach ($files as $path => $bytes) {
        $manifest[$path] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }
    (new ImageManifestFileManager())->replace($id, $gen, $manifest);
    (new ImageVerificationManager())->record(
        $id,
        7,
        ['generation' => $gen, 'state' => 'verified', 'lastSuccess' => '2026-01-01 00:00:00', 'lastSuccessGeneration' => $gen]
    );
}

/**
 * The server row and the link of the local image.
 *
 * @param \PDO  $pdo   the connection
 * @param int   $id    the local image id
 * @param array $link  columns of remoteImages to set over the defaults
 * @param RpfWorld $world the source, for the pin
 *
 * @return void
 */
function rpfLink(\PDO $pdo, int $id, array $link, RpfWorld $world): void
{
    $pdo->exec(
        "INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsPin`, `rsTokenCipher`, `rsStorageGroupID`, `rsEnabled`) "
        . "VALUES (1, 'src', 'https://src.example.test/fog', '" . str_repeat('B', 43) . "=', 'cipher', 1, 1)"
    );
    $row = $link + [
        'riRemoteServerID' => 1, 'riRemoteImageID' => 41, 'riLocalImageID' => $id, 'riAuto' => 1,
        'riPullRequested' => 0, 'riWasEnabled' => 1, 'riState' => 'idle',
    ];
    $cols = array_keys($row);
    $pdo->prepare(
        'INSERT INTO `remoteImages` (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')'
    )->execute(array_values($row));
}

/**
 * The sha256 of the manifest body the local copy serves, as done() records it.
 *
 * @param int $id  the local image id
 * @param int $gen its generation
 *
 * @return string
 */
function rpfLocalManifestSha(int $id, int $gen): string
{
    $body = ContentEndpoint::manifestBody($id, $gen, ['rows' => [ContentToken::class, 'rows']]);
    return null === $body ? '' : hash('sha256', $body);
}

/**
 * @param \PDO   $pdo the connection
 * @param string $sql the query
 *
 * @return array the first row, or []
 */
function rpfRow(\PDO $pdo, string $sql): array
{
    $st = $pdo->query($sql);
    $row = $st ? $st->fetch(\PDO::FETCH_ASSOC) : false;
    return is_array($row) ? $row : [];
}

/**
 * The live files of a folder, path => bytes.
 *
 * @param string $dir the folder
 *
 * @return array
 */
function rpfLive(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[substr($f->getPathname(), strlen($dir) + 1)] = file_get_contents($f->getPathname());
        }
    }
    ksort($out);
    return $out;
}

/**
 * A new puller for one pass.
 *
 * @param string $log by reference, the lines it logs
 *
 * @return RpfPull
 */
function rpfPuller(string &$log): RpfPull
{
    return new RpfPull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'],
        '/usr/bin/setpriv',
        [],
        RpfPull::$script,
        function ($line) use (&$log) {
            $log .= $line . "\n";
        }
    );
}
