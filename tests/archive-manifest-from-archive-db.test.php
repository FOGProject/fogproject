<?php
/**
 * An archived generation gets its manifest from its archive (#3525).
 *
 * A generation that was archived before Image Verify recorded its files has no
 * imageManifestFiles rows. A deployment of it was accepted, and then failed
 * with "Nothing to check against". The archive has all the data: the checksums
 * in the .done file and the sizes in the recipes.
 *
 * This drives the real _archivePass() and _deploymentPass() of ImageVerify on
 * real archives made by ImageArchiveStore::ingest(), against a real database.
 * Only the start of the child process is a double.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its database is per run: nodeReportRigOpen() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/archive-manifest-from-archive-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\ApiArchiveWrites;
use FOG\Service\DbArchiveWrites;
use FOG\Service\ImageVerify;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageGenerations;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive manifest from archive: FOG_TEST_DSN not set\n";
    exit(0);
}
if (8 !== PHP_INT_SIZE) {
    echo "SKIP the chunker needs 64-bit PHP\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('archive_manifest');
$t = new FogChecks();

/**
 * ImageVerify with a recorded child start and a writer the test can choose.
 */
final class ArchiveManifestWorker extends ImageVerify
{
    /** @var array the children that would have started */
    private $starts = [];
    /** @var bool whether this machine is a storage node */
    public static $node = false;
    /** @var callable|null makes the writer; null for the one of the main server */
    public static $writes = null;

    protected static function isStorageNodeInstall()
    {
        return self::$node;
    }

    protected static function archiveWrites(array $nodeIDs)
    {
        return null === self::$writes ? new DbArchiveWrites() : (self::$writes)($nodeIDs);
    }

    protected function startChunkIndex($ftppath, array $args, array $log, $nodeID = 0, $imageID = 0, $job = null, $stdin = null)
    {
        if ('archive-deploy-prepare' === $args[0]) {
            $this->starts[] = (string)$stdin;
        }
        return true;
    }

    /**
     * The file lists of the preparations started since the last call.
     *
     * @phpstan-impure
     *
     * @return string[]
     */
    public function preparations(): array
    {
        $starts = $this->starts;
        $this->starts = [];
        return $starts;
    }
}

/**
 * The writer of the main server, with something that runs before the second
 * look at the manifest rows: after the recipes were read, before the write.
 */
final class ArchiveManifestRace extends DbArchiveWrites
{
    /** @var callable */
    private $between;

    public function __construct(callable $between)
    {
        $this->between = $between;
    }

    public function manifests($nodeID)
    {
        return new class($this->between) extends ImageManifestFileManager {
            /** @var callable */
            private $between;
            /** @var int */
            private $looks = 0;

            // Not the parent's: it looks for a model named after the class.
            public function __construct(callable $between)
            {
                $this->between = $between;
            }

            public function hasGeneration($imageID, $generation)
            {
                if (2 === ++$this->looks) {
                    ($this->between)();
                }
                return parent::hasGeneration($imageID, $generation);
            }
        };
    }
}

// ---- The fixture: node 1, image 10 at generation 90, a claimed folder. -----
$root = (string)tempnam(sys_get_temp_dir(), 'fogarcman');
unlink($root);
mkdir($root);
$root = (string)realpath($root);
register_shutdown_function(static function () use ($root) {
    exec('rm -rf ' . escapeshellarg($root));
});
touch($root . '/.mntcheck');
$uuid = 'archive-manifest';
$server = ImageArchiveStore::serverDir($uuid);
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
nodeReportRigNode($pdo, 1, 1, true);
$pdo->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmFTPPath = ?, ngmMaxClients = 10 WHERE ngmID = 1')
    ->execute([$root, $root]);
nodeReportRigImage($pdo, 10, 90, 1);
nodeReportRigImage($pdo, 11, 90, 1);
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1), (11, 1, 1)');
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', '$uuid'), ('IMAGEARCHIVEGENERATIONS', '500')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
$store = new ImageArchiveStore($root, $server);
$store->claim($uuid, ImageArchiveStore::localMachineId(), 'test');
$t->check('setup: the archive folder is claimed', ImageArchiveStore::ownerExists($root, $server));

/** @var \ArrayObject<int, array> $audits */
$audits = new \ArrayObject();
ImageVerify::$auditSink = static function (array $row) use ($audits) {
    $audits->append([$row['subjectID'], $row['subjectLabel'], $row['text']]);
};
$archiveDir = static function (int $generation, int $image = 10) use ($root, $server): string {
    return sprintf('%s/.chunks/%s/archive/%d/%d', $root, $server, $image, $generation);
};
// A generation ingested for real. $state 'pending': the row still waits for
// the pass. 'archived': an earlier release archived it.
$archive = static function (int $generation, array $files, string $state = 'archived', int $image = 10) use ($pdo, $root, $server, $store): bool {
    $pending = ImageArchiveStore::pendingPrefix($server) . "path$image.img$image.gen$generation";
    foreach ($files as $name => $bytes) {
        $file = "$root/$pending/$name";
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, $bytes);
    }
    $done = $store->ingest($pending, $image, $generation);
    $pdo->prepare(
        'INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState, iaPendingPath) VALUES (?, ?, 1, ?, ?)'
    )->execute([$image, $generation, $state, 'pending' === $state ? $pending : '']);
    return $done;
};
$rows = static function (int $generation, int $image = 10): array {
    $files = (new ImageManifestFileManager())->forGeneration($image, $generation);
    ksort($files, SORT_STRING);
    return $files;
};
$wanted = static function (array $files): array {
    $out = [];
    foreach ($files as $name => $bytes) {
        $out[$name] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }
    ksort($out, SORT_STRING);
    return $out;
};
$worker = (new \ReflectionClass(ArchiveManifestWorker::class))->newInstanceWithoutConstructor();
$call = static function (string $name) use (&$worker) {
    $method = new \ReflectionMethod(ImageVerify::class, $name);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $method->invoke($worker, [(object)['id' => 1, 'ftppath' => $GLOBALS['root']]]);
};
FogTestHarness::setStatic('ImageVerify', 'log', $root . '/imageverify.log');
$logged = static function (string $text) use ($root): int {
    return substr_count((string)@file_get_contents($root . '/imageverify.log'), $text);
};
$sourceState = static function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT idsState FROM imageDeploySources WHERE idsID = $id")->fetchColumn();
};
// A deployment of one generation that a task asked for.
$ask = static function (int $id, int $generation) use ($pdo, $root): void {
    $pdo->exec("INSERT INTO tasks (taskID, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSMemberID, taskArchiveGeneration)"
        . " VALUES ($id, $id, 10, 1, 1, 1, $generation)");
    $pdo->prepare(
        'INSERT INTO imageDeploySources (idsID, idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)'
        . " SELECT $id, iaID, 'task', $id, ?, '{\"engine\":\"partclone\"}', 'preparing' FROM imageArchive"
        . " WHERE iaImageID = 10 AND iaGeneration = $generation"
    )->execute([$root]);
};

// ---- 1. The pass that archives a generation records its manifest. ----------
$files = [
    'd1.fixed_size_partitions' => '',
    'd1p1.img' => str_repeat(hash('sha256', 'a', true), 20000),
    'sub/dir/d1p2.img' => 'nested',
];
$t->check('setup: generation 1 is ingested', $archive(1, $files, 'pending'));
$call('_archivePass');
$t->check('the generation is archived', 'archived' === $pdo->query('SELECT iaState FROM imageArchive WHERE iaGeneration = 1')->fetchColumn());
$t->check('its manifest has each file with its size and checksum, an empty and a nested file too', $wanted($files) === $rows(1));
$done = ImageArchiveStore::readDone($root, $server, 10, 1);
$t->check('the checksums are those of the .done', $done['files'] == array_map(static function ($f) {
    return $f['sha256'];
}, $rows(1)));
$t->check('one audit row names the image, the generation and the node',
    [[10, 'image10', 'Baseline built for generation 1 on node node1']] === $audits->getArrayCopy());
$listed = ImageGenerations::listFor(10)['generations'][0];
$t->check('the history shows the manifest and the space a restore needs',
    'manifest' === $listed['checked'] && '' !== $listed['restoreSize']);
$call('_archivePass');
$t->check('the next pass writes nothing again', 1 === count($audits) && 1 === $logged('Recorded the checksums'));
(new ImageManifestFileManager())->purgeOlder(10, 90);
$t->check('a later capture keeps the manifest of a generation in the history', $wanted($files) === $rows(1));

// ---- 2. Rows that exist stay as they are. ----------------------------------
$archive(2, ['d1p1.img' => 'two']);
$own = ['other.img' => ['size' => 5, 'sha256' => str_repeat('b', 64)]];
(new ImageManifestFileManager())->replace(10, 2, $own);
$call('_archivePass');
$t->check('a manifest that exists is not replaced', $own === $rows(2));

// ---- 3. Generations an earlier release archived, over 2 GiB too. -----------
$archive(3, ['d1p1.img' => 'three']);
$archive(4, ['big.img' => 'four']);
$idx = $archiveDir(4) . '/big.img.idx';
$header = json_decode((string)strtok((string)file_get_contents($idx), "\n"), true);
$header['size'] = 3 * 1073741824;
$text = json_encode($header, JSON_UNESCAPED_SLASHES) . "\n";
for ($i = 0; $i < 3; $i++) {
    $text .= $i * 1073741824 . ' 1073741824 ' . str_repeat('c', 64) . "\n";
}
file_put_contents($idx, $text);
$call('_archivePass');
$t->check('an archived generation with no manifest gets one', $wanted(['d1p1.img' => 'three']) === $rows(3));
$t->check('the size is the sum of the recipe, past 2 GiB', 3221225472 === ($rows(4)['big.img']['size'] ?? null));

// ---- 4. What cannot be recorded writes no rows and is logged once. ---------
$odd = "disk\u{1F600}.img";
$archive(5, ['d1.img' => 'one', $odd => 'odd']);
$archive(6, ['d1.img' => 'one', "caf\xE9.img" => 'odd']);
$archive(7, ['d1.img' => 'one', 'd2.img' => 'two']);
unlink($archiveDir(7) . '/d2.img.idx');
$call('_archivePass');
$call('_archivePass');
$t->check('a name above U+FFFF writes no rows', [] === $rows(5));
$t->check('and the log names the file, once', 1 === $logged(ImageVerify::shownName($odd)));
$t->check('a name that is not UTF-8 writes no rows', [] === $rows(6) && 1 === $logged('archived generation 6 of'));
$t->check('a missing recipe writes no rows', [] === $rows(7) && 1 === $logged('archived generation 7 of'));

// ---- 5. The .done or the rows change while the recipes are read. -----------
$archive(8, ['d1.img' => 'eight']);
$doneFile = $archiveDir(8) . '/.done';
$before = (string)file_get_contents($doneFile);
ArchiveManifestWorker::$writes = static function () use ($doneFile) {
    return new ArchiveManifestRace(static function () use ($doneFile) {
        file_put_contents($doneFile, json_encode(['bytes' => 1, 'files' => ['d1.img' => str_repeat('d', 64)]]));
    });
};
$call('_archivePass');
$t->check('a .done that changes during the pass writes no rows', [] === $rows(8) && 1 === $logged('changed while'));
file_put_contents($doneFile, $before);
$archive(9, ['d1.img' => 'nine']);
ArchiveManifestWorker::$writes = static function () use ($own) {
    return new ArchiveManifestRace(static function () use ($own) {
        (new ImageManifestFileManager())->replace(10, 9, $own);
    });
};
$call('_archivePass');
$t->check('a manifest that arrives during the pass is not replaced', $own === $rows(9));
ArchiveManifestWorker::$writes = null;

// ---- 6. A deployment records the manifest itself, and starts. --------------
$twelve = ['d1.empty' => '', 'sub/d1p1.img' => 'twelve'];
$archive(12, $twelve);
$ask(212, 12);
$call('_deploymentPass');
$started = $worker->preparations();
$t->check('a deployment of a generation with no manifest starts the preparation',
    1 === count($started) && 'preparing' === $sourceState(212));
$expected = [];
foreach ((array)json_decode($started[0] ?? '[]', true) as $file) {
    $expected[$file['path']] = ['size' => $file['size'], 'sha256' => $file['sha256']];
}
$t->check('it is checked against the files of the generation', $wanted($twelve) == $expected);
$t->check('the preparation accepts that list', $expected && $store->prepareDeployment(10, 12, 212, $expected));

// The HTTPS content reads the same rows.
$pdo->exec("UPDATE imageDeploySources SET idsState = 'ready' WHERE idsID = 212");
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $root;
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$io = [
    'isLocal' => static function (): bool {
        return true;
    },
    'livePin' => static function () use ($pin): string {
        return $pin;
    },
];
$token = ContentToken::forTask(new Task(212), new TaskType(1), new Image(10), new StorageNode(1), true, $io)['fogcontenttoken'];
$answer = ContentEndpoint::handle($token, ['op' => 'manifest', 'imageid' => '10', 'path' => ''], $io);
$body = json_decode((string)$answer['body'], true);
$t->check('the HTTPS manifest answers 200 with the sizes, got ' . $answer['status'],
    200 === $answer['status'] && [0, 6] === array_column($body['files'] ?? [], 'size'));

// With no archive to read, it still fails, with the reason in the log.
$archive(13, ['d1.img' => 'thirteen']);
unlink($archiveDir(13) . '/.done');
$ask(213, 13);
$call('_deploymentPass');
$t->check('a deployment with no manifest and no .done fails',
    'failed' === $sourceState(213) && [] === $worker->preparations() && $logged('Nothing to check against') > 0);

// ---- 7. One pass records a bounded number, the newest first. ---------------
for ($g = 1; $g <= ImageArchiveStore::MANIFESTS_PER_PASS + 2; $g++) {
    $archive($g, ['d1.img' => "bulk $g"], 'archived', 11);
}
$count = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(DISTINCT imfGeneration) FROM imageManifestFiles WHERE imfImageID = 11')->fetchColumn();
};
// Generation 13 of image 10 has no .done: it would take one of the places.
$pdo->exec('DELETE FROM imageArchive WHERE iaImageID = 10 AND iaGeneration = 13');
$call('_archivePass');
$t->check('one pass records at most ' . ImageArchiveStore::MANIFESTS_PER_PASS . ', got ' . $count(),
    $count() <= ImageArchiveStore::MANIFESTS_PER_PASS && $count() > 0
    && [] !== $rows(ImageArchiveStore::MANIFESTS_PER_PASS + 2, 11) && [] === $rows(1, 11));
$call('_archivePass');
$t->check('the next pass records the rest', ImageArchiveStore::MANIFESTS_PER_PASS + 2 === $count());

// ---- 8. A storage node reports it; the main server refuses an old one. -----
$archive(20, ['d1.img' => 'twenty']);
$ask(220, 20);
$key = $root . '/node.key';
NodeIdentity::enroll([1], (string)NodeIdentity::ensureKey($key));
$ops = new \ArrayObject();
ArchiveManifestWorker::$node = true;
ArchiveManifestWorker::$writes = static function (array $nodeIDs) use ($key, $ops) {
    return new ApiArchiveWrites($nodeIDs, [
        'keyFile' => static function () use ($key) {
            return $key;
        },
        'url' => static function () {
            return 'https://master.test/fog/service/nodereport.php';
        },
        'pin' => static function () {
            return str_repeat('A', 43) . '=';
        },
        'log' => static function ($line) {
            ArchiveManifestWorker::outall($line);
        },
        'post' => static function ($url, array $headers, $body) use ($ops) {
            $named = [];
            foreach ($headers as $line) {
                list($name, $value) = explode(': ', $line, 2);
                $named[strtolower($name)] = $value;
            }
            foreach (json_decode($body, true)['ops'] as $op) {
                $ops->append($op['op']);
            }
            list($code, $out) = NodeReportEndpoint::handle($named, 'POST', (string)parse_url($url, PHP_URL_PATH), $body, time());
            return [$code, (string)json_encode($out)];
        },
    ]);
};
$worker = (new \ReflectionClass(ArchiveManifestWorker::class))->newInstanceWithoutConstructor();
$baselines = static function () use ($ops): int {
    return count(array_keys($ops->getArrayCopy(), 'baseline', true));
};
$call('_archivePass');
$first = $baselines();
$call('_archivePass');
$t->check('a storage node reports each manifest as a baseline, once for each run of the service',
    $first > 0 && $first === $baselines());
$t->check('the main server takes none for an older generation',
    [] === $rows(20) && $logged('the generation is not the current one') > 0);
$call('_deploymentPass');
$t->check('a deployment from the storage node fails as before', 'failed' === $sourceState(220) && [] === $rows(20));
$t->finish();
