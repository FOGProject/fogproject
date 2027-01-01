<?php
/**
 * A node that pulls leaves an image alone when its folder is the one of its
 * master (#4248, ADR 0076).
 *
 * THE RISK. A node and its master mount one NAS. The pull deletes what the
 * manifest does not name, and it removes a link in the folder while it makes its
 * list. Those are the files of the master too. The other risk is the skip: when
 * the two folders are not one folder, the node keeps old files. So without a live
 * proof the pull does what it did before.
 *
 * The real ImagePull runs with its real child, StoreProof and StorePlaces, on a
 * real database and real folders. op=probe is answered by the real
 * ContentEndpoint, from a request that the node signed with its key. The manifest
 * and the files come from a double. The setpriv is a script that notes each
 * command of the storage account and runs it.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-pull-same-store-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image pull same store DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;
use FOG\Service\ImagePull;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoreId;
use FOG\Util\StorePlaces;
use FOG\Util\StoreProof;

$root = (string)tempnam(sys_get_temp_dir(), 'fog-pull-same-');
unlink($root);
mkdir("$root/pki/node", 0700, true);
define('FOG_PKI_DIR', "$root/pki");
$creator = getmypid();
register_shutdown_function(static function () use ($root, $creator): void {
    if (getmypid() === $creator) {
        exec('rm -rf ' . escapeshellarg($root));
    }
});

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('pull-same-store');
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
NodeWrites::useForTest(null, false);
StoreId::$waitMicroseconds = 20000;

/** The pull, with the hash rows and the rule of who pulls in the hands of the test. */
class SameStorePull extends ImagePull
{
    /** @var bool[] the next answers of eligible(), then always true */
    public static $answers = [];

    protected function remotePass(): void
    {
    }
    protected function remoteKeep(string $root): array
    {
        return [];
    }
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return self::$answers ? array_shift(self::$answers) : true;
    }
    protected function secret(): string
    {
        return '';
    }
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return null;
    }
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
    }
    protected function flushHashes(): void
    {
    }
    public function asks($target, $src, int $imageID, string $folder): bool
    {
        return $this->isSameStore($target, $src, $imageID, $folder);
    }
}

/** The main server, as a storage node reaches it: it keeps what was sent. */
class SameStoreClient extends NodeReportClient
{
    /** @var array[] */
    public static $ops = [];

    public function send(array $ops, array $ok = []): ?array
    {
        self::$ops = array_merge(self::$ops, $ops);
        return array_fill(0, count($ops), ['ok' => true]);
    }
}

const FILES = ['d1.img' => 'aaaa', 'd2.img' => 'bbbb'];
const SKIPPED = 'Image win11: this node uses the same image store as its master, so nothing is pulled';
const READ = '2026-12-20 01:02:03';

NodeIdentity::ensureKey(NodeIdentity::keyFile());
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'A')");
foreach ([1 => 1, 2 => 0] as $id => $isMaster) {
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
        . ' `ngmIsEnabled`, `ngmHostname`, `ngmWebroot`, `ngmServeHttps`, `ngmTlsPin`, `ngmPullHttps`)'
        . " VALUES (?, ?, 1, ?, ?, ?, '1', ?, 'fog', 1, 'pin', 1)"
    )->execute([$id, "node$id", (string)$isMaster, "$root/n$id", "$root/n$id", "10.9.0.$id"]);
}
NodeIdentity::enroll([2], NodeIdentity::ensureKey(NodeIdentity::keyFile()));
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows 10')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageGeneration`)'
    . " VALUES (10, 'win11', 'win11', 1, 1, 9, 3)"
);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)');
$pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (1, '', REPEAT('a', 32), NOW())");

$commands = "$root/commands";
file_put_contents("$root/setpriv", "#!/bin/sh\nwhile [ \"\$1\" != -- ]; do shift; done\nshift\necho \"\$(basename \"\$1\")\" >> '$commands'\nexec \"\$@\"\n");
chmod("$root/setpriv", 0755);
$rows = new ImageVerificationManager();
$faults = FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faults, 0700, true);
$faults .= '/faults-service.log';

/** Writes files below a folder. */
$put = static function (string $folder, array $files): void {
    is_dir($folder) || mkdir($folder, 0777, true);
    foreach ($files as $name => $text) {
        file_put_contents("$folder/$name", $text);
        touch("$folder/$name", 1700000000);
    }
};
/**
 * The master has the image, and a check read it at READ. The node has the same
 * folder (null), or its own one with these files. Both are on one store.
 */
$reset = static function (?array $own = null) use ($pdo, $root, $put, $rows, $faults): void {
    exec('rm -rf ' . escapeshellarg("$root/n1") . ' ' . escapeshellarg("$root/n2"));
    // PHP 7.4 does not see that a command removed a folder that is_dir() saw.
    clearstatcache(true);
    $put("$root/n1/win11", FILES);
    null === $own ? symlink("$root/n1", "$root/n2") : $put("$root/n2/win11", $own);
    clearstatcache(true);
    foreach (['imageStorePlaces', 'imageVerifications', 'imageOnNode'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([1, 2] as $id) {
        StorePlaces::store($id, "$root/n$id", str_repeat('a', 32));
    }
    $pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 1');
    $rows->record(10, 1, [
        'generation' => 3, 'state' => ImageIntegrity::VERIFIED, 'failures' => '[]', 'message' => '', 'readAt' => READ,
        'requested' => 0
    ]);
    SameStorePull::$answers = [];
    file_put_contents($faults, '');
    FogTestHarness::setStatic(StoreProof::class, '_logged', []);
};
/** How many lines of the fault log have a text. */
$logged = static function (string $text = "\n") use ($faults): int {
    return substr_count((string)file_get_contents($faults), $text);
};
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
/** What the master says to a signed op=probe. */
$answerProbe = static function (array $q, array $opt) use ($root): array {
    $headers = [];
    foreach ($opt[CURLOPT_HTTPHEADER] as $line) {
        list($name, $value) = explode(': ', $line, 2);
        $headers[$name] = $value;
    }
    $_SERVER['FOG_SEND_ROOT'] = "$root/n1";
    $said = ContentEndpoint::handle(null, $q, [
        'rows' => [ContentToken::class, 'rows'],
        'readPool' => static function () use ($root): string {
            return "$root/n1";
        },
        'isLocal' => static function (string $host): bool {
            return '10.9.0.1' === $host;
        },
        'secret' => static function (): string {
            return 'test-only';
        },
        'now' => static function (): int {
            return time();
        },
        'pulls' => static function (): bool {
            return true;
        }
    ], [
        'id' => $headers['X-FOG-Node-Id'],
        'time' => $headers['X-FOG-Node-Time'],
        'mac' => $headers['X-FOG-Node-Mac'] ?? null,
        'sig' => $headers['X-FOG-Node-Sig'] ?? null,
        'addr' => $opt[CURLOPT_INTERFACE]
    ]);
    return [$said['status'], $said['body'], ''];
};
/**
 * One pass of node 2.
 *
 * @param array         $files  what the manifest names: path => text
 * @param callable|null $answer gets the number of the probe: [status, body,
 *                              error], or null for the real answer
 *
 * @return array requests (the operations), log, child (whether one ran for the image)
 */
$pull = static function (array $files = FILES, ?callable $answer = null) use ($root, $commands, $answerProbe): array {
    $requests = [];
    ImagePull::$fetcher = static function (string $url, array $opt, callable $onBody) use ($files, $answer, $answerProbe, &$requests): array {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $requests[] = $q['op'];
        if ('probe' === $q['op']) {
            $said = ($answer ? $answer(count(array_keys($requests, 'probe', true))) : null) ?? $answerProbe($q, $opt);
        } elseif ('manifest' === $q['op']) {
            $list = [];
            foreach ($files as $name => $text) {
                $list[] = ['path' => $name, 'size' => strlen($text), 'sha256' => hash('sha256', $text)];
            }
            $said = [200, (string)json_encode(['image' => 10, 'generation' => 3, 'files' => $list]), ''];
        } else {
            $said = isset($files[$q['path']]) && 'file' === $q['op'] ? [200, $files[$q['path']], ''] : [404, 'not found', ''];
        }
        list($status, $body, $error) = $said;
        $isTaken = '' === $body || $onBody($body, $status);
        return ['status' => $status, 'error' => $isTaken ? $error : 'Failure writing output to destination', 'errno' => 0];
    };
    file_put_contents($commands, '');
    $log = '';
    (new SameStorePull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'],
        "$root/setpriv",
        ['PATH' => '/usr/bin:/bin'],
        dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php',
        static function ($line) use (&$log): void {
            $log .= $line . "\n";
        }
    ))->run([(object)['id' => 2, 'name' => 'node2', 'ip' => '10.9.0.2', 'ftppath' => "$root/n2", 'storagegroupID' => 1]]);
    clearstatcache();
    // Each pass ends with a child that empties the temporary folders.
    $children = count(array_keys(file($commands, FILE_IGNORE_NEW_LINES), basename(PHP_BINARY), true));
    return ['requests' => $requests, 'log' => $log, 'child' => 1 !== $children];
};
/** Everything below the folders of the nodes: path => type, time, inode, text. */
$tree = static function () use ($root): array {
    $found = [];
    foreach (["$root/n1", "$root/n2"] as $top) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($top, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $path = $file->getPathname();
            $stat = lstat($path);
            // The time of a folder changes with the probe file.
            $found[$path] = [$stat['mode'], $stat['ino']] + (is_dir($path) ? [] : [2 => $stat['mtime'], 3 => file_get_contents($path)]);
        }
    }
    ksort($found);
    return $found;
};
/** The files of the image on the node, hidden ones too. */
$has = static function () use ($root): array {
    $found = [];
    foreach (array_diff(scandir("$root/n2/win11"), ['.', '..']) as $name) {
        $found[$name] = file_get_contents("$root/n2/win11/$name");
    }
    return $found;
};
/** The row of the node: [state, generation, read time, problems], null for none. */
$row = static function () use ($pdo): ?array {
    $found = $pdo->query('SELECT `ivState`, `ivGeneration`, `ivReadAt`, `ivFailures` FROM `imageVerifications` WHERE `ivNodeID` = 2')->fetchAll(\PDO::FETCH_NUM);
    return $found ? [$found[0][0], (int)$found[0][1], $found[0][2], $found[0][3]] : null;
};
$verified = [ImageIntegrity::VERIFIED, 3, READ, null];
/** Whether a pass asked once and left everything alone. */
$isSkipped = static function (array $got): bool {
    return ['probe'] === $got['requests'] && !$got['child'] && 1 === substr_count($got['log'], SKIPPED);
};

// ---- one folder --------------------------------------------------------------------------------------------
$reset();
$before = $tree();
$got = $pull();
$t->check('one folder: one question, no manifest and no child: ' . json_encode($got), $isSkipped($got));
$t->check('nothing in the folder changed, and no probe file is left', $before === $tree());
$t->check('the node gets the Verified result of the master, with its read time: ' . json_encode($row()), $verified === $row());
$t->check('the next pass leaves the row alone', $isSkipped($pull()) && $verified === $row());

$reset([]);
rmdir("$root/n2/win11");
symlink("$root/n1/win11", "$root/n2/win11");
$before = $tree();
$got = $pull();
$t->check('the image folder of the node is a link to the one of the master: nothing changes: ' . json_encode($got), $isSkipped($got)
    && $before === $tree() && is_link("$root/n2/win11"));

$reset();
rename("$root/n1/win11/d2.img", "$root/n1/kept.img");
symlink('../kept.img', "$root/n1/win11/d2.img");
$before = $tree();
$got = $pull();
$t->check('a file of the image is a link: it stays', $isSkipped($got) && $before === $tree() && is_link("$root/n1/win11/d2.img"));

// ---- the verified mark ---------------------------------------------------------------------------------------
foreach ([
    'the master was not checked at this generation' => ['generation' => 2],
    'the master waits for a check' => ['requested' => ImageIntegrity::DUE],
    'a check of the master failed' => ['state' => 'failed'],
    'it is not known when the files of the master were read' => ['readAt' => null]
] as $label => $values) {
    $reset();
    $rows->record(10, 1, $values);
    $t->check("$label: the pull skips, and writes no row: " . json_encode($row()), $isSkipped($pull()) && null === $row());
}
$reset();
$problems = '{"count":1,"items":[{"path":"d1.img","reason":"wrong hash"}]}';
$rows->record(10, 2, ['generation' => 3, 'state' => 'failed', 'failures' => $problems, 'message' => 'one file is wrong']);
$t->check('a check found problems on this node: it keeps them', $isSkipped($pull()) && ['failed', 3, null, $problems] === $row());
$rows->record(10, 2, ['generation' => 2]);
$t->check('problems of an older generation do not count', $isSkipped($pull()) && $verified === $row());
foreach (['stopped, such as no free space' => ImageVerificationManager::STOPPED, 'refused' => ImageVerificationManager::REFUSED] as $label => $failures) {
    $reset();
    $rows->record(10, 2, ['generation' => 3, 'state' => 'failed', 'failures' => $failures, 'message' => 'no']);
    $t->check("the last pull was $label: the node is Verified now", $isSkipped($pull()) && $verified === $row());
}
$reset();
$rows->record(10, 2, ['generation' => 3, 'state' => ImageIntegrity::VERIFIED, 'failures' => '[]', 'readAt' => '2026-12-31 00:00:00', 'requested' => 0]);
$t->check('a node with its own Verified result keeps it', $isSkipped($pull()) && '2026-12-31 00:00:00' === $row()[2]);
$reset();
SameStorePull::$answers = [true, false];
$t->check('a node that stopped to pull the image in the meantime gets no row', $isSkipped($pull()) && null === $row());

// ---- a storage node, which reads views and writes through the main server ------------------------------------------
$reset();
$mainDb = (string)FogTestHarness::getStatic(PDODB::class, '_dbName');
$nodeDb = NodeReadSchema::nodeDb($mainDb);
$main = efdConnect($mainDb);
register_shutdown_function(static function () use ($nodeDb, $main, $creator): void {
    getmypid() === $creator && $main->exec("DROP DATABASE IF EXISTS `$nodeDb`");
});
NodeReadSchema::rebuild($main, $mainDb);
NodeWrites::useForTest(new SameStoreClient([]), true);
FogTestHarness::setStatic(PDODB::class, '_link', efdConnect($nodeDb));
FogTestHarness::setStatic(PDODB::class, '_dbName', $nodeDb);
$got = $pull();
FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $mainDb);
NodeWrites::useForTest(null, false);
$sent = json_encode(SameStoreClient::$ops);
$t->check("with the database of a node: the same, and the row goes to the main server: $sent", $isSkipped($got) && null === $row()
    && false !== strpos($sent, '"readAt":"' . READ . '"') && false !== strpos($sent, '"state":"verified"'));

// ---- no proof ------------------------------------------------------------------------------------------------
$old = ['d1.img' => 'old', 'gone.img' => 'x'];
$copies = ['manifest', 'file', 'file'];
$reset($old);
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL WHERE `ispNodeID` = 2');
$got = $pull();
$t->check('a node on another store: no question, and the copy of before: ' . json_encode($got), $copies === array_values(array_diff($got['requests'], ['index']))
    && $got['child'] && FILES === $has() && ImageIntegrity::VERIFIED === $row()[0] && READ !== $row()[2]);
$reset([]);
rmdir("$root/n2/win11");
$got = $pull();
$t->check('a node with no folder of the image: no question before the manifest', 'manifest' === $got['requests'][0] && FILES === $has());
$reset([]);
rmdir("$root/n2/win11");
$pull([]);
$t->check('and no line that the folder takes no file', 0 === $logged());
foreach ([
    'another folder' => null,
    'a master that does not know op=probe' => [404, 'not found', ''],
    'a master that is busy' => [503, 'unavailable', ''],
    'no answer' => [0, '', 'timed out'],
    'a cut after the body' => [200, '{"seen":true}', 'timed out'],
    'another true' => [200, '{"seen":1}', ''],
    'a yes that is no object' => [200, 'true', ''],
    'another status' => [201, '{"seen":true}', ''],
    'a long body' => [200, '{"seen":true}' . str_repeat(' ', 1024), '']
] as $label => $said) {
    $reset($old);
    $got = $pull(FILES, static function () use ($said): ?array {
        return $said;
    });
    // A NAS shows a new file late, so "not seen" is asked again. No answer is not.
    $asked = array_fill(0, null === $said ? 2 : 1, 'probe');
    $t->check("$label: no, asked before the manifest and before the move, and the copy of before: " . json_encode($got), array_merge($asked, ['manifest']) === array_slice($got['requests'], 0, count($asked) + 1)
        && $asked === array_slice($got['requests'], -count($asked)) && 2 * count($asked) === count(array_keys($got['requests'], 'probe', true))
        && 1 === $logged() && 1 === $logged(null === $said ? 'was not seen in that folder' : 'could not finish the check')
        &&FILES === $has() && false === strpos($got['log'], SKIPPED) && ImageIntegrity::VERIFIED === $row()[0] && READ !== $row()[2]);
}
$reset(FILES);
$got = $pull();
$t->check('nothing to move: no second question', ['probe', 'probe', 'manifest'] === $got['requests'] && FILES === $has());

// ---- a no before the manifest, and a yes before the move -------------------------------------------------------------
$reset();
$put("$root/n1/win11", ['extra.img' => 'not in the manifest']);
$before = $tree();
$got = $pull(['d1.img' => 'zzzz'] + FILES, static function (int $n): ?array {
    return $n < 2 ? [503, 'unavailable', ''] : null;
});
// The pull staged a file there. The sweep of the pass took it away again.
$now = array_filter($tree(), static function (string $path): bool {
    return false === strpos($path, '/.fog-pull');
}, ARRAY_FILTER_USE_KEY);
$t->check('a yes before the move: nothing is moved or deleted: ' . json_encode($got), 2 === count(array_keys($got['requests'], 'probe', true))
    && $got['child'] && 1 === substr_count($got['log'], SKIPPED) && $before === $now && $verified === $row());

// ---- what cannot be asked -----------------------------------------------------------------------------------------
$reset($old);
$pdo->exec("INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, 1, '/pool', '/pool', 1)");
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES (10, 1, 1, 1)');
$got = $pull();
$t->check('the pool of the master cannot be used: no question, and the pass goes on: ' . json_encode($got), !in_array('probe', $got['requests'], true) && FILES === $has());
$reset();
ImagePull::$fetcher = static function (): array {
    throw new \LogicException('a request was sent');
};
$remote = (new \ReflectionClass(ImagePullRemoteSource::class))->newInstanceWithoutConstructor();
$pullNow = new SameStorePull(['uid' => 4242, 'gid' => 4343, 'name' => 'f', 'dir' => '/'], "$root/setpriv", [], 'x', static function ($line): void {
});
file_put_contents($commands, '');
$t->check('a pull from an independent FOG server asks nothing', !$pullNow->asks((object)['id' => 2], $remote, 10, "$root/n2/win11")
    && '' === file_get_contents($commands));

$t->finish();
