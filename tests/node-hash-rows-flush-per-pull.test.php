<?php
/**
 * The hash rows of a storage node reach the main server within the pass
 * (#2988, ADR 0062).
 *
 * The replicator and the image pull run for hours in one process. A row held
 * in a manager that nobody flushes would wait for the shutdown of that
 * process. The test drives ImagePull the way the pull does:
 *  - two rows stored by ImagePull::storeHash() are held, not sent, and one
 *    manager holds both of them (a manager made for each row would hold one
 *    row for itself and never send it);
 *  - pullImage() sends both rows in one hashStore request before it returns,
 *    whichever way the pull ends;
 *  - the main server (not a node) writes the rows directly and sends nothing;
 *  - FOGReplicator ends a cycle with FileHashCache::flush(), before the stamp
 *    of the cycle end (source check: the cycle is a daemon loop).
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_hf_<pid>.
 *
 * Usage: php tests/node-hash-rows-flush-per-pull.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node hash rows flush per pull: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Service\ImagePull;
use FOG\Service\ImagePullSource;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;

$pdo = nodeReportRigOpen('hf');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-hf-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$keyFile = $dir . '/node.key';
NodeIdentity::ensureKey($keyFile);
nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');

$sent = [];
$client = new NodeReportClient(
    [1],
    [
        'keyFile' => function () use ($keyFile) {
            return $keyFile;
        },
        'url' => function () {
            return 'https://10.0.0.9/fog/service/nodereport.php';
        },
        'pin' => function () {
            return str_repeat('a', 64);
        },
        'now' => function () {
            return 1800000000;
        },
        'log' => function ($line) {
        },
        'post' => function ($url, $headers, $body, $pin) use (&$sent) {
            $doc = json_decode($body, true);
            $sent[] = $doc['ops'];
            $results = [];
            foreach ($doc['ops'] as $_) {
                $results[] = ['ok' => true, 'changed' => true];
            }
            return [200, json_encode(['results' => $results])];
        },
    ]
);

/** An ImagePull with its two seams open and an image that does not exist. */
class HfPull extends ImagePull
{
    public function store(int $node, string $key, array $stat): void
    {
        $this->storeHash($node, $key, $stat);
    }

    protected function imageRow(int $imageID): ?array
    {
        return null;
    }
}

$pull = new HfPull(null, null, [], null, function () {
});
$stat = ['size' => 1, 'mtime' => 2, 'ctime' => 3, 'sha256' => str_repeat('b', 64)];
$rows = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `fileHashes`')->fetchColumn();
};

// A storage node: held until the pull ends.
NodeWrites::useForTest($client, true);
$pull->store(1, '/images/a/one', $stat);
$pull->store(1, '/images/a/two', $stat);
$sentCount = static function () use (&$sent) {
    return count($sent);
};
$t->check('a node holds the rows of a pull until it ends', 0 === $sentCount() && 0 === $rows());
// The image does not exist, so the source is never asked.
$src = new class implements ImagePullSource {
    public function request(string $op, string $path, callable $onBody, array $extra = []): array
    {
        return [];
    }

    public function checkManifest(string $body): ?string
    {
        return null;
    }

    public function eligible(): bool
    {
        return false;
    }

    public function keepsLocalFiles(): bool
    {
        return false;
    }

    public function foundLocalFiles(): void
    {
    }

    public function waiting(string $message): void
    {
    }

    public function wimEdition(): ?array
    {
        return null;
    }

    public function beforeMove(bool $changes): bool
    {
        return false;
    }

    public function done(int $generation, array $files, array $stats): string
    {
        return 'done';
    }

    public function failed(string $message, int $generation, int $started): string
    {
        return 'failed';
    }

    public function cut(string $message, int $generation, int $started): string
    {
        return 'cut';
    }

    public function pausesOnCut(): bool
    {
        return false;
    }
};
$result = $pull->pullImage((object)['id' => 1], $src, 5);
$t->check('pullImage ends', 'stopped' === $result);
$flat = [];
foreach ($sent as $ops) {
    foreach ($ops as $op) {
        $flat[] = $op;
    }
}
$t->check(
    'and it has sent both rows in one hashStore request',
    1 === count($sent) && 1 === count($flat) && 'hashStore' === $flat[0]['op'] && 2 === count($flat[0]['rows'])
);
$t->check('the node wrote no row itself', 0 === $rows());

// The main server: written at once, nothing sent.
$sent = [];
NodeWrites::useForTest($client, false);
$pull->store(1, '/images/a/three', $stat);
$pull->pullImage((object)['id' => 1], $src, 5);
$t->check('the main server writes the row directly and sends nothing', 0 === $sentCount() && 1 === $rows());
NodeWrites::useForTest();

// The replicator cycle flushes before it stamps the end.
$rep = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/FOGReplicator.php');
$flush = strpos($rep, 'FileHashCache::flush()');
$end = strpos($rep, "_stampCycle(\$StorageNodes, 'ngmSyncCycleEnd')");
$t->check('the replicator flushes the hash rows before the cycle end stamp', false !== $flush && false !== $end && $flush < $end);

$t->finish();
