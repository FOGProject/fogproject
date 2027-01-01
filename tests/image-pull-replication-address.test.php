<?php
/**
 * A node pulls its images over the replication network (#4248, ADR 0076).
 *
 * The real ImagePull with the real child, as tests/image-pull-https.test.php
 * runs them. The fetcher is a fake master that keeps each request. The database
 * is fake too, and answers the read of the replication settings.
 *
 * Covered:
 *
 *  1. which address the URL and CURLOPT_INTERFACE have: no address, one
 *     address, two families, both (IPv4 and IPv6), no columns, a failed read;
 *     the pin, the headers and the query stay;
 *  2. the fallback: which failures start it, and which never do; the rest of
 *     the image, the next image, a new time and signature;
 *  3. the message of errno 45;
 *  4. the log line of an address that is not used, once a day;
 *  5. `connected` of the real ImagePull::curlFetch().
 *
 * Usage: php tests/image-pull-replication-address.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-pull-replication-address');

use FOG\Service\ImagePull;

$t = new FogChecks();

/**
 * The daemon, with the outside world replaced.
 */
class ReplicationPull extends ImagePull
{
    public static $clock = 1800000000;
    public static $root = '';
    public static $master = [];
    public static $imageIDs = [10];
    public static $messages = [];

    // Another disk than the master. The question needs a database: see
    // tests/image-pull-same-store-db.test.php.
    protected function askMaster($target, \FOG\Service\ImagePullSource $src, int $imageID, string $folder): array
    {
        return [\FOG\Util\StoreProof::UNSEEN, ''];
    }
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }
    public function receiverRoot($node, int $imageID): string
    {
        return self::$root;
    }
    protected function remotePass(): void
    {
    }
    protected function remoteKeep(string $root): array
    {
        return [];
    }
    protected function now(): int
    {
        return self::$clock;
    }
    protected function folderRefusal($node, int $imageID, string $path, array $nested): ?string
    {
        return null;
    }
    protected function showRefused(int $imageID, int $nodeID, int $generation, ?string $why): void
    {
    }
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return true;
    }
    protected function masterRow(int $groupID): ?array
    {
        return self::$master;
    }
    protected function imageIDs(int $groupID): array
    {
        return self::$imageIDs;
    }
    protected function imageRow(int $imageID): ?array
    {
        return ['name' => 'Image' . $imageID, 'path' => 'image' . $imageID, 'generation' => 4];
    }
    protected function secret(): string
    {
        return 'lab-only-node-secret';
    }
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return null;
    }
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
    }
    protected function record(int $imageID, int $nodeID, array $values): void
    {
        if (isset($values['message'])) {
            self::$messages[] = $values['message'];
        }
    }
    protected function childCommand(): array
    {
        return [PHP_BINARY, dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php'];
    }
}

/**
 * The storage nodes as the database has them, and what the master answers.
 */
class ReplicationWorld
{
    /** @var bool whether the two columns are there */
    public static $hasColumns = true;
    /** @var string which read fails: columns, settings or none ('') */
    public static $failsRead = '';
    /** @var int how often the settings were read */
    public static $reads = 0;
    /** @var array node ID => [replication address, fallback] */
    public static $nodes = [];
    /** @var array host of the URL => the answer that replaces a good one */
    public static $broken = [];
    /** @var array each request: host, source, url, headers, opt */
    public static $requests = [];
}

$reserved = tempnam(sys_get_temp_dir(), 'fog-replication-');
if (false === $reserved) {
    exit(1);
}
$work = $reserved . '.d';
mkdir($work, 0755);
ReplicationPull::$root = $work;
$empty = static function (string $dir) use (&$empty): void {
    foreach (array_diff((array)scandir($dir), ['.', '..']) as $name) {
        $path = $dir . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            $empty($path);
            rmdir($path);
        } else {
            unlink($path);
        }
    }
};
register_shutdown_function(static function () use ($empty, $work, $reserved) {
    $empty($work);
    rmdir($work);
    unlink($reserved);
});

$db = FogTestHarness::fakeDb();
// No other image is in the database.
$db->pdo->rowCount = 0;
$db->responder = static function ($sql, $params) use ($db) {
    // As PDODB: each query clears the error of the one before.
    $db->error = false;
    if (false !== strpos($sql, 'information_schema') && false !== strpos($sql, 'ngmReplicationIP')) {
        // get() of the fake gives a list, and (int) of it is 0 only when it is empty.
        if ('columns' === ReplicationWorld::$failsRead) {
            $db->error = 'server has gone away';
            return false;
        }
        return ReplicationWorld::$hasColumns ? [['total' => 1]] : [];
    }
    if (false !== strpos($sql, '`ngmReplicationIP`')) {
        ReplicationWorld::$reads++;
        // PDODB does not throw: a query that fails has no rows, which is false.
        if ('settings' === ReplicationWorld::$failsRead || !ReplicationWorld::$hasColumns) {
            $db->error = 'server has gone away';
            return false;
        }
        $rows = [];
        foreach (ReplicationWorld::$nodes as $id => list($address, $fallback)) {
            $rows[] = ['ngmID' => $id, 'ngmReplicationIP' => $address, 'ngmReplicationFallback' => $fallback];
        }
        return $rows;
    }
    return [];
};

$files = ['d1.mbr' => str_repeat('M', 512), 'd1p1.img' => str_repeat('P', 3000)];
ImagePull::$fetcher = static function (string $url, array $opt, callable $onBody) use ($files): array {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    $host = (string)parse_url($url, PHP_URL_HOST);
    ReplicationWorld::$requests[] = [
        'host' => $host,
        'source' => $opt[CURLOPT_INTERFACE],
        'url' => $url,
        'headers' => $opt[CURLOPT_HTTPHEADER],
        'opt' => $opt,
        'op' => $query['op']
    ];
    $broken = ReplicationWorld::$broken[$host] ?? null;
    if (null !== $broken) {
        ReplicationPull::$clock += 5;
        return $broken;
    }
    $body = $files[$query['path'] ?? ''] ?? '';
    if ('manifest' === $query['op']) {
        $list = [];
        foreach ($files as $path => $bytes) {
            $list[] = ['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        $body = (string)json_encode(['image' => 10, 'generation' => 4, 'files' => $list]);
    }
    return $onBody($body, 200)
        ? ['status' => 200, 'error' => '', 'errno' => 0, 'headers' => [], 'connected' => true]
        : ['status' => 200, 'error' => 'aborted', 'errno' => 23, 'headers' => [], 'connected' => true];
};

// One pass of a new puller, as FOGService makes one. It answers the log lines
// but those of the files that came whole.
$pass = static function (array $nodes, array $broken = [], array $images = [10]) use ($empty, $work): array {
    ReplicationWorld::$nodes = $nodes;
    ReplicationWorld::$broken = $broken;
    ReplicationWorld::$requests = [];
    ReplicationWorld::$reads = 0;
    ReplicationPull::$imageIDs = $images;
    ReplicationPull::$messages = [];
    $empty($work);
    $log = [];
    $pull = new ReplicationPull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'],
        '/usr/bin/setpriv',
        [],
        'imagepull.php',
        static function (string $line) use (&$log): void {
            if (false === strpos($line, ' downloaded whole: ')) {
                $log[] = $line;
            }
        }
    );
    $pull->run([(object)['id' => 7, 'name' => 'node7', 'ip' => ' 10.255.20.2 ', 'ftppath' => $work, 'storagegroupID' => 1]]);
    return $log;
};
$masterAt = static function (string $ip): void {
    ReplicationPull::$master = [
        'ngmID' => 5, 'ngmHostname' => $ip, 'ngmWebroot' => 'fog', 'ngmTlsPin' => str_repeat('P', 43) . '='
    ];
};
$masterAt('10.255.20.1');
// What each request of the last pass used, as "host from source".
$used = static function (): array {
    return array_map(static function (array $request): string {
        return $request['host'] . ' from ' . $request['source'];
    }, ReplicationWorld::$requests);
};
$normal = '10.255.20.1 from 10.255.20.2';
$replication = '192.168.50.1 from 192.168.50.2';
$pulled = static function (array $log): bool {
    return 1 === count(preg_grep('/pulled over HTTPS, 2 fetched/', $log));
};

// ---------------------------------------------------------------------------
// 1. The address of each request.
// ---------------------------------------------------------------------------
$log = $pass([5 => ['', 0], 7 => ['', 0]]);
$before = ReplicationWorld::$requests;
$t->check('no address: the image is pulled, and nothing else is logged', $pulled($log) && 1 === count($log));
$t->check(
    'no address: every request uses the registered addresses: ' . implode(', ', array_unique($used())),
    count($before) >= 3 && [$normal] === array_values(array_unique($used()))
);

$same = static function () use (&$before): bool {
    return array_column($before, 'url') === array_column(ReplicationWorld::$requests, 'url')
        && array_column($before, 'source') === array_column(ReplicationWorld::$requests, 'source')
        && array_column($before, 'headers') === array_column(ReplicationWorld::$requests, 'headers');
};
$log = $pass([5 => ['192.168.50.1', 1], 7 => ['', 1]]);
$t->check('only the master has an address: the requests are as before, and nothing is logged', $same() && 1 === count($log));
ReplicationWorld::$hasColumns = false;
$log = $pass([5 => ['192.168.50.1', 1], 7 => ['192.168.50.2', 1]]);
$t->check('no columns: the requests are as before', $same() && $pulled($log) && 1 === count($log));
$t->check('no columns: no statement names them', 0 === ReplicationWorld::$reads);
ReplicationWorld::$hasColumns = true;
// Nobody knows then whether this node may use the normal network (#4248).
foreach (['columns', 'settings'] as $fails) {
    ReplicationWorld::$failsRead = $fails;
    ReplicationPull::$messages = [];
    $log = $pass([5 => ['192.168.50.1', 1], 7 => ['192.168.50.2', 0]]);
    $t->check("the read of the $fails fails: no request on any network", [] === ReplicationWorld::$requests && !$pulled($log));
    $t->check(
        "the read of the $fails fails: the pull fails with the reason: " . implode(' | ', ReplicationPull::$messages),
        1 === count(preg_grep('/replication settings of the storage nodes could not be read/', ReplicationPull::$messages))
    );
}
ReplicationWorld::$failsRead = '';
$log = $pass([5 => ['', 0], 7 => ['', 0]]);
$t->check('the next pass reads the settings again and pulls', $pulled($log));

$log = $pass([5 => ['192.168.50.1', 0], 7 => ['192.168.50.2', 0]]);
$t->check('both addresses: the image is pulled, and nothing else is logged', $pulled($log) && 1 === count($log));
$t->check('both addresses: they are read once for an image', 1 === ReplicationWorld::$reads);
$t->check(
    'both addresses: every request uses them: ' . implode(', ', array_unique($used())),
    count($before) === count($used()) && [$replication] === array_values(array_unique($used()))
);
$t->check(
    'both addresses: the path, the query and the headers are as before',
    array_column($before, 'url') === str_replace('192.168.50.1', '10.255.20.1', array_column(ReplicationWorld::$requests, 'url'))
    && array_column($before, 'headers') === array_column(ReplicationWorld::$requests, 'headers')
);
$pins = array_unique(array_map(static function (array $request) {
    return $request['opt'][CURLOPT_PINNEDPUBLICKEY] ?? '';
}, ReplicationWorld::$requests));
$t->check('both addresses: the pin of the master is set', ['sha256//' . str_repeat('P', 43) . '='] === array_values($pins));

$log = $pass([5 => ['fd00:50::1', 0], 7 => ['fd00:50::2', 0]]);
$t->check(
    'two IPv6 addresses: the URL has brackets, the source address has none: ' . implode(', ', array_unique($used())),
    $pulled($log) && ['[fd00:50::1] from fd00:50::2'] === array_values(array_unique($used()))
    && 0 === strpos(ReplicationWorld::$requests[0]['url'], 'https://[fd00:50::1]/fog/service/content.php?op=manifest')
);

// ---------------------------------------------------------------------------
// 2. The fallback.
// ---------------------------------------------------------------------------
// The master has the opposite setting, which does not count.
$both = static function (int $fallback): array {
    return [5 => ['192.168.50.1', 1 - $fallback], 7 => ['192.168.50.2', $fallback]];
};
$fault = static function (int $errno, bool $connected, int $status = 0): array {
    return ['status' => $status, 'error' => "curl error $errno", 'errno' => $errno, 'headers' => [], 'connected' => $connected];
};
foreach ([7 => 'cannot connect', 45 => 'cannot bind', 28 => 'a connect timeout'] as $errno => $what) {
    $clock = ReplicationPull::$clock;
    $log = $pass($both(1), ['192.168.50.1' => $fault($errno, false)]);
    $t->check(
        "fallback on, $what ($errno): one more request for the manifest, and each file goes to the normal network: " . implode(', ', $used()),
        array_merge([$replication], array_fill(0, count($before), $normal)) === $used()
        && ['manifest', 'manifest'] === array_slice(array_column(ReplicationWorld::$requests, 'op'), 0, 2)
    );
    $t->check("fallback on, $what ($errno): the image is pulled", $pulled($log));
    $t->check(
        "fallback on, $what ($errno): one line says so: " . $log[0],
        2 === count($log) && 0 === strpos(
            $log[0],
            ' * Storage node node7: no connection to the master at 192.168.50.1 on the replication network ('
        )
    );
    $t->check(
        "fallback on, $what ($errno): the second request has a new time and signature",
        in_array('X-FOG-Node-Time: ' . $clock, ReplicationWorld::$requests[0]['headers'], true)
        && in_array('X-FOG-Node-Time: ' . ($clock + 5), ReplicationWorld::$requests[1]['headers'], true)
        && end(ReplicationWorld::$requests[0]['headers']) !== end(ReplicationWorld::$requests[1]['headers'])
    );
    $pass($both(0), ['192.168.50.1' => $fault($errno, false)]);
    $t->check("fallback off, $what ($errno): no second request", [$replication] === $used());
    $t->check(
        "fallback off, $what ($errno): the failure names the replication network",
        1 === count(preg_grep('/no connection on the replication network: /', ReplicationPull::$messages))
    );
}

$log = $pass($both(1), ['192.168.50.1' => $fault(7, false)], [10, 11]);
$second = array_slice($used(), count($before) + 1);
$t->check(
    'the next image tries the replication network again: ' . implode(', ', $second),
    array_merge([$replication], array_fill(0, count($before), $normal)) === $second
    && 2 === count(preg_grep('/no connection to the master/', $log))
);

// Never for an answer of the master, a TLS or pin error, or a cut.
$never = [];
foreach ([401, 403, 404, 500] as $status) {
    $never["HTTP $status"] = ['status' => $status, 'error' => '', 'errno' => 0, 'headers' => [], 'connected' => true];
}
foreach ([90 => 'a pin error', 35 => 'a TLS error', 60 => 'a certificate error', 28 => 'a timeout', 56 => 'a cut'] as $errno => $what) {
    $never["$what ($errno) after the connection"] = $fault($errno, true);
}
$never['errno 7 of a fetcher that does not say connected'] = ['status' => 0, 'error' => 'x', 'errno' => 7];
$never['a failure of another kind with no connection'] = $fault(6, false);
foreach ($never as $what => $answer) {
    $pass($both(1), ['192.168.50.1' => $answer]);
    $t->check("fallback on, $what: no second request", [$replication] === $used());
}

// A connection that is lost after the manifest: the file falls back.
$calls = 0;
$good = ImagePull::$fetcher;
ImagePull::$fetcher = static function (string $url, array $opt, callable $onBody) use (&$calls, $good, $fault): array {
    ReplicationWorld::$broken = 0 === $calls++ ? [] : ['192.168.50.1' => $fault(7, false)];
    return $good($url, $opt, $onBody);
};
$log = $pass($both(1));
$t->check(
    'the network goes away after the manifest: one failed request, then the normal network: ' . implode(', ', $used()),
    $pulled($log) && array_merge([$replication, $replication], array_fill(0, count($before) - 1, $normal)) === $used()
);
ImagePull::$fetcher = $good;

// ---------------------------------------------------------------------------
// 3. The message of errno 45.
// ---------------------------------------------------------------------------
$pass($both(0), ['192.168.50.1' => $fault(45, false)]);
$t->check(
    'errno 45 names the replication address: ' . implode(' | ', ReplicationPull::$messages),
    1 === count(preg_grep('/cannot send from 192\.168\.50\.2, the replication address of this node,/', ReplicationPull::$messages))
);
$pass([5 => ['', 0], 7 => ['', 0]], ['10.255.20.1' => $fault(45, false)]);
$t->check(
    'errno 45 on the normal network still names the registered address',
    1 === count(preg_grep('/cannot send from 10\.255\.20\.2, the registered address of this node,/', ReplicationPull::$messages))
);

// ---------------------------------------------------------------------------
// 4. An address that is not used.
// ---------------------------------------------------------------------------
$unused = [
    'the master has none' => [[5 => ['', 0], 7 => ['192.168.50.2', 1]], 'the master of its storage group has none'],
    'two families' => [[5 => ['fd00:50::1', 0], 7 => ['192.168.50.2', 1]], 'are not both IPv4 or both IPv6'],
];
foreach ($unused as $what => list($nodes, $text)) {
    $lines = static function (array $log) use ($text): int {
        return count(array_filter($log, static function (string $line) use ($text): bool {
            return false !== strpos($line, 'node7') && false !== strpos($line, $text);
        }));
    };
    $first = $pass($nodes, [], [10, 11]);
    $t->check("$what: the registered addresses are used", [$normal] === array_values(array_unique($used())));
    $t->check("$what: two images give one line", 1 === $lines($first));
    $t->check("$what: a second pass gives none", 0 === $lines($pass($nodes)));
    ReplicationPull::$clock += 86399;
    $t->check("$what: one second before the day is over gives none", 0 === $lines($pass($nodes)));
    ReplicationPull::$clock += 1;
    $t->check("$what: 24 hours later there is a second line", 1 === $lines($pass($nodes)));
}

// The fallback is off: the node may not use the normal network for this either.
foreach ($unused as $what => list($nodes, $text)) {
    $nodes[7][1] = 0;
    ReplicationPull::$messages = [];
    $log = $pass($nodes);
    $t->check("$what, fallback off: no request on any network", [] === ReplicationWorld::$requests && !$pulled($log));
    $said = implode(' | ', ReplicationPull::$messages);
    $t->check(
        "$what, fallback off: the pull fails with the reason: $said",
        false !== strpos($said, $text) && false !== strpos($said, 'The fallback to the normal network is off')
    );
}

// ---------------------------------------------------------------------------
// 5. The real curl.
// ---------------------------------------------------------------------------
$ignore = static function (string $chunk, int $status): bool {
    return true;
};
$options = [CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20, CURLOPT_PROXY => ''];
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (false === $server) {
    $t->check("a listener on loopback: $error", false);
    $t->finish();
}
$port = (int)substr((string)strrchr((string)stream_socket_get_name($server, false), ':'), 1);
fclose($server);
$answer = ImagePull::curlFetch("https://127.0.0.1:$port/", $options, $ignore);
$t->check("curl, a closed port: errno 7 and not connected (got {$answer['errno']})", 7 === $answer['errno'] && false === $answer['connected']);
// TEST-NET-1 is never an address of this machine.
$answer = ImagePull::curlFetch("https://127.0.0.1:$port/", $options + [CURLOPT_INTERFACE => '192.0.2.1'], $ignore);
$t->check("curl, a foreign source address: errno 45 and not connected (got {$answer['errno']})", 45 === $answer['errno'] && false === $answer['connected']);

// The child accepts one connection and closes it.
$child = proc_open(
    [
        PHP_BINARY, '-r',
        '$s = stream_socket_server("tcp://127.0.0.1:0");'
        . 'echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1), "\n";'
        . '$c = stream_socket_accept($s, 30); fclose($c);'
    ],
    [1 => ['pipe', 'w']],
    $pipes
);
if (!is_resource($child)) {
    $t->check('a child that listens', false);
    $t->finish();
}
$port = (int)fgets($pipes[1]);
$answer = ImagePull::curlFetch("https://127.0.0.1:$port/", $options, $ignore);
$t->check(
    "curl, a server that accepts and closes: an error, and connected (got {$answer['errno']} {$answer['error']})",
    0 !== $answer['errno'] && true === $answer['connected']
);
fclose($pipes[1]);
proc_close($child);

$t->finish();
