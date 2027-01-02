<?php
/**
 * A node that pulls leaves an image alone when its folder is the one of its
 * master (#4248, ADR 0076).
 *
 * THE RISK. A node and its master mount one NAS. The pull deletes what the
 * manifest does not name, and it removes a link in the folder while it makes its
 * list. Those are the files of the master too, attached to a store or not. The
 * other risk is the skip: when the two folders are not one folder, the node keeps
 * old files. So only a clear "not seen" of the master lets the pull change files.
 * Without an answer it fails with a reason, and nothing in the folder changes.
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
use FOG\Service\FOGService;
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
    /** @var array the next answers of eligible(), then always true. A closure runs and is a yes */
    public static $answers = [];
    /** @var int[]|null the IDs of the node records, null to read them */
    public static $nodeIDs;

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
        $answer = self::$answers ? array_shift(self::$answers) : true;
        if ($answer instanceof \Closure) {
            $answer();
            return true;
        }
        return $answer;
    }
    protected function nodeIDs(): array
    {
        return self::$nodeIDs ?? parent::nodeIDs();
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
    public function asks($target, $src, int $imageID, string $folder): array
    {
        return $this->askMaster($target, $src, $imageID, $folder);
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
$pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (1, '', REPEAT('a', 32), NOW()), (2, '', REPEAT('b', 32), NOW())");

$commands = "$root/commands";
// The file "full" is a full disk: touch makes nothing. The file "hidden" is a share
// that only the storage account can see into, until its first command.
file_put_contents("$root/setpriv", "#!/bin/sh\nwhile [ \"\$1\" != -- ]; do shift; done\nshift\necho \"\$(basename \"\$1\")\" >> '$commands'\n"
    . "[ ! -e '$root/hidden' ] || chmod 0755 '$root/n2'\n[ \"\$1\" != touch ] || [ ! -e '$root/full' ] || exit 1\nexec \"\$@\"\n");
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
    exec('rm -rf ' . escapeshellarg("$root/n1") . ' ' . escapeshellarg("$root/n2") . ' ' . escapeshellarg("$root/full") . ' ' . escapeshellarg("$root/hidden"));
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
// Whether the master sees node 2 as one that pulls.
$isPulling = true;
/** What the master says to a signed op=probe. */
$answerProbe = static function (array $q, array $opt) use ($root, &$isPulling): array {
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
        'pulls' => static function () use (&$isPulling): bool {
            return $isPulling;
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
    // With true: PHP also keeps where a link led, and would read the old file.
    clearstatcache(true);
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
// The proof is for one version and one folder (the review of #4679).
foreach ([
    'the image gets a new version, Verified on the master' => ['`imageGeneration` = 4', 4, '`imageGeneration` = 3'],
    'the image gets another folder' => ["`imagePath` = 'other'", 3, "`imagePath` = 'win11'"]
] as $label => list($change, $generation, $back)) {
    $reset();
    $got = $pull(FILES, static function () use ($pdo, $rows, $change, $generation): array {
        $pdo->exec("UPDATE `images` SET $change WHERE `imageID` = 10");
        $rows->record(10, 1, ['generation' => $generation]);
        // The master saw the file before the change.
        return [200, '{"seen":true}', ''];
    });
    $t->check("$label during the question: the node takes nothing: " . json_encode([$row(), $got]), null === $row());
    $pdo->exec("UPDATE `images` SET $back WHERE `imageID` = 10");
}
$reset();
SameStorePull::$answers = [true, false];
$t->check('a node that stopped to pull the image in the meantime gets no row', $isSkipped($pull()) && null === $row());

// ---- the question of Image Verify, from a node that pulls nothing (#4248) -------------------------------------
$isPulling = false;
$asked = 0;
$isOfMaster = static function () use ($root, $answerProbe, &$asked): bool {
    $asked = 0;
    ImagePull::$fetcher = static function (string $url, array $opt, callable $onBody) use ($answerProbe, &$asked): array {
        $asked++;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        list($status, $body) = $answerProbe($q, $opt);
        $onBody($body, $status);
        return ['status' => $status, 'error' => '', 'errno' => 0];
    };
    return (new SameStorePull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'],
        "$root/setpriv",
        ['PATH' => '/usr/bin:/bin'],
        '',
        static function (): void {
        }
    ))->isFolderOfMaster(
        (object)['id' => 2, 'name' => 'node2', 'ip' => '10.9.0.2', 'ftppath' => "$root/n2", 'storagegroupID' => 1],
        10,
        "$root/n2/win11"
    );
};
$reset();
$t->check('one folder: the real master answers a node that pulls nothing', $isOfMaster() && 1 === $asked);
$reset(FILES);
$isSame = $isOfMaster();
$t->check("a copy of the folder, with the same records: no, after $asked questions", !$isSame && 1 <= $asked);
$reset();
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL WHERE `ispNodeID` = 2');
$t->check('a folder that is not attached: the master refuses', !$isOfMaster() && 1 === $asked);
$reset();
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 1');
$t->check('a master that does not serve over HTTPS is not asked', !$isOfMaster() && 0 === $asked);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 1 WHERE `ngmID` = 1');
$isPulling = true;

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
$t->check("with the database of a node: the same, and the main server is asked: $sent", $isSkipped($got) && null === $row()
    && false !== strpos($sent, '"kind":"inherit","image":10,"node":2,"master":1,"generation":3,'));

/** Attaches the folders of the two nodes: each to a store, or null for none. */
$attach = static function (?int $master, ?int $node) use ($pdo): void {
    foreach ([1 => $master, 2 => $node] as $id => $store) {
        $pdo->prepare('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = ? WHERE `ispNodeID` = ?')->execute([$store, $id]);
    }
};
/** What $tree() has, without the temporary files of a pull. */
$stays = static function () use ($tree): array {
    return array_filter($tree(), static function (string $path): bool {
        return false === strpos($path, '/.fog-pull');
    }, ARRAY_FILTER_USE_KEY);
};
/** Whether the pull failed, and both its line and the row of the node say why. */
$isFailed = static function (array $got, string $why) use ($pdo): bool {
    $found = $pdo->query('SELECT `ivState`, `ivMessage` FROM `imageVerifications` WHERE `ivNodeID` = 2')->fetchAll(\PDO::FETCH_NUM);
    return ImageIntegrity::FAILED === ($found[0][0] ?? null) && false !== strpos($found[0][1], $why)
        && false !== strpos($got['log'], 'pull failed') && false !== strpos($got['log'], $why);
};
const ATTACHED = ['attached to one store' => [1, 1], 'not attached' => [null, null], 'only the master is attached' => [1, null]];
const APART = [1, 2];

// ---- another folder ----------------------------------------------------------------------------------------------
$old = ['d1.img' => 'old', 'gone.img' => 'x'];
foreach (ATTACHED + ['two stores' => APART] as $label => $stores) {
    $reset($old);
    $attach(...$stores);
    symlink('gone.img', "$root/n2/win11/d2.img");
    symlink('gone.img', "$root/n2/win11/extra.img");
    $got = $pull();
    // A NAS shows a new file late, so "not seen" is asked again.
    $asked = count(array_keys($got['requests'], 'probe', true));
    // With a link for a needed file, the others are asked about before the fetch.
    $first = [1, 1] === $stores ? ['probe', 'probe', 'manifest'] : ['manifest', 'probe', 'probe'];
    $t->check("another disk, $label: asked before the move, and once before the fetch, and the copy of 1.9: " . json_encode($got),
        4 === $asked
        && $first === array_slice($got['requests'], 0, count($first)) && ['probe', 'probe'] === array_slice($got['requests'], -2)
        && FILES === $has() && !is_link("$root/n2/win11/d2.img") && ImageIntegrity::VERIFIED === $row()[0] && READ !== $row()[2]
        && (APART !== $stores && [1, 1] === $stores ? 1 : 0) === $logged('was not seen in that folder'));
}
$reset([]);
rmdir("$root/n2/win11");
$got = $pull();
$t->check('a node with no folder of the image: one question, before the move', 'manifest' === $got['requests'][0]
    && ['probe', 'probe'] === array_slice($got['requests'], -2) && 2 === count(array_keys($got['requests'], 'probe', true)) && FILES === $has());
$reset([]);
rmdir("$root/n2/win11");
$pull([]);
$t->check('and no line that the folder takes no file', 0 === $logged());
$reset(FILES);
$got = $pull();
$t->check('nothing to move: no second question', ['probe', 'probe', 'manifest'] === $got['requests'] && FILES === $has());
foreach (array_slice(ATTACHED, 1) + ['two stores' => APART] as $label => $stores) {
    $reset(FILES);
    $attach(...$stores);
    $got = $pull();
    $t->check("an unchanged image on another disk, $label: no question at all: " . json_encode($got), ['manifest'] === $got['requests'] && FILES === $has()
        && ImageIntegrity::VERIFIED === $row()[0]);
}

// ---- one folder that FOG did not attach yet ------------------------------------------------------------------------
$newer = ['d1.img' => 'zzzz'] + FILES;
foreach (ATTACHED + ['two stores' => APART] as $label => $stores) {
    $reset();
    $attach(...$stores);
    $put("$root/n1/win11", ['extra.img' => 'not in the manifest']);
    symlink('d1.img', "$root/n1/win11/link.img");
    rename("$root/n1/win11/d2.img", "$root/n1/kept.img");
    symlink('../kept.img', "$root/n1/win11/d2.img");
    $before = $tree();
    $got = $pull($newer);
    $isEnd = [1, 1] === $stores ? $isSkipped($got) : 'probe' === end($got['requests']) && 1 === count(array_keys($got['requests'], 'probe', true))
        && 1 === substr_count($got['log'], SKIPPED);
    $t->check("one folder, $label: nothing is deleted, replaced or unlinked: " . json_encode($got), $isEnd && $before === $stays() && $verified === $row());
}

// ---- no usable answer ------------------------------------------------------------------------------------------------
$reasons = [
    'a master that is busy' => [[503, 'unavailable', ''], 'HTTP 503'],
    'a request that the master cannot check' => [[401, 'unauthorized', ''], 'HTTP 401'],
    'no answer' => [[0, '', 'timed out'], 'timed out'],
    'a cut after the body' => [[200, '{"seen":false}', 'timed out'], 'timed out'],
    'another false' => [[200, '{"seen":0}', ''], 'HTTP 200'],
    'a no that is no object' => [[200, 'false', ''], 'HTTP 200'],
    'another status' => [[201, '{"seen":false}', ''], 'HTTP 201'],
    'a long body' => [[200, '{"seen":false}' . str_repeat(' ', 1024), ''], 'no usable answer']
];
foreach ($reasons as $label => list($said, $why)) {
    foreach (ATTACHED + ['two stores' => APART] as $how => $stores) {
        // One folder, and two: the node cannot know which.
        foreach ([null, $old] as $own) {
            $reset($own);
            $attach(...$stores);
            $put("$root/n2/win11", ['extra.img' => 'not in the manifest']);
            $before = $tree();
            $got = $pull($newer, static function () use ($said): array {
                return $said;
            });
            $t->check("$label, $how, " . (null === $own ? 'one folder' : 'two') . ': nothing changes, and the reason is recorded: ' . json_encode($got), $isFailed($got, $why)
                && $isFailed($got, 'got no usable answer') && $before === $stays() && ([1, 1] === $stores ? 2 : 1) === count(array_keys($got['requests'], 'probe', true)));
        }
    }
}
$got = $pull($newer, static function (): array {
    return [503, 'unavailable', ''];
});
$t->check('the next pass only asks again, and fetches nothing once more: ' . json_encode($got), ['manifest', 'probe'] === $got['requests'] && $before === $stays());
$got = $pull($newer);
$t->check('and when the master answers, it goes on with what it has: ' . json_encode($got), !in_array('file', $got['requests'], true) && $newer === $has()
    && ImageIntegrity::VERIFIED === $row()[0]);
$reset($old);
$before = $tree();
$got = $pull(FILES, static function (int $n): ?array {
    return $n < 3 ? null : [503, 'unavailable', ''];
});
$t->check('a clear no, and no answer before the move: nothing changes: ' . json_encode($got), $isFailed($got, 'HTTP 503') && $before === $stays());

// ---- a link in the way -------------------------------------------------------------------------------------------------
foreach ([[503, 'unavailable', ''], [404, 'not found', '']] as $said) {
    foreach (['a file' => 'win11/d2.img', 'the folder' => 'win11'] as $what => $path) {
        $reset(['d1.img' => 'aaaa']);
        $attach(null, null);
        rename("$root/n2/win11" . ('win11' === $path ? '' : '/d1.img'), "$root/n2/real");
        symlink('win11' === $path ? 'real' : '../real', "$root/n2/$path");
        $before = $tree();
        $got = $pull(FILES, static function () use ($said): array {
            return $said;
        });
        $t->check("HTTP $said[0], and $what is a link: it stays, and the pull says why: " . json_encode($got), $isFailed($got, "HTTP $said[0]")
            && $before === $stays() && is_link("$root/n2/$path"));
        $got = $pull();
        $t->check("$what is a link on another disk: it goes, and what is behind it stays: " . json_encode([$got, $has(), $row()]), FILES === $has()
            && !is_link("$root/n2/$path") && 'aaaa' === file_get_contents("$root/n2/real" . ('win11' === $path ? '/d1.img' : ''))
            && ImageIntegrity::VERIFIED === $row()[0]);
    }
}

// ---- a link above the image folder ---------------------------------------------------------------------------------------
$pdo->exec("UPDATE `images` SET `imagePath` = 'win/w11' WHERE `imageID` = 10");
/** What the image folder of the node has now. */
$below = static function () use ($root): array {
    $found = [];
    foreach (array_diff((array)@scandir("$root/n2/win/w11"), ['.', '..', false]) as $name) {
        $found[$name] = file_get_contents("$root/n2/win/w11/$name");
    }
    return $found;
};
/** n2/win is a link to n2/real, and the master has the image. $own: the files behind the link, null for no folder. */
$linked = static function (?array $own) use ($reset, $attach, $put, $root): void {
    $reset([]);
    $attach(null, null);
    $put("$root/n1/win/w11", FILES);
    $put("$root/n2/real" . (null === $own ? '' : '/w11'), $own ?? []);
    symlink('real', "$root/n2/win");
};
foreach (['a new image' => null, 'an image behind the link' => ['d1.img' => 'old']] as $label => $own) {
    $linked($own);
    $got = $pull();
    $t->check("$label, a link above it on another disk: as in 1.9: " . json_encode($got), FILES === $below() && !is_link("$root/n2/win")
        && (null === $own ? ['manifest', 'file', 'file'] : ['manifest', 'probe', 'probe', 'file', 'file']) === array_slice($got['requests'], 0, null === $own ? 3 : 5) && ImageIntegrity::VERIFIED === $row()[0]
        && (null === $own ? ['.', '..'] === scandir("$root/n2/real") : 'old' === file_get_contents("$root/n2/real/w11/d1.img")));
    foreach ([
        'no answer' => [static function (): array {
            return [503, 'unavailable', ''];
        }, 'HTTP 503'],
        'a full disk' => [null, "could not write a test file into the folder $root/n2"]
    ] as $how => list($answer, $why)) {
        $linked($own);
        $answer || touch("$root/full");
        $before = $tree();
        $got = $pull(FILES, $answer);
        $t->check("$label, a link above it, and $how: nothing changes, nothing is stored behind the link, and the text says why: " . json_encode($got),
            (null !== $own || $isFailed($got, '/n2/win is a symlink on the way')) && $isFailed($got, $why) && $before === $stays());
    }
}
// The two questions fail in different ways: the first reason counts, and a good second answer does not end it.
foreach (['HTTP 404 for the link' => [404, 'not found', ''], 'a clear no for the link' => null] as $how => $said) {
    $linked(['d1.img' => 'old']);
    $before = $tree();
    $got = $pull(FILES, static function () use ($said, $root): ?array {
        return glob("$root/n2/" . StoreId::PROBE . '*') ? $said : [503, 'unavailable', ''];
    });
    $t->check("no answer about the folder behind the link, and $how: nothing changes: " . json_encode($got), $isFailed($got, 'HTTP 503')
        && false === strpos($got['log'], 'HTTP 404') && $before === $stays());
}
// One NAS, and its link leads each machine to a disk of its own: what is behind it is not shared, but the link is.
$reset();
$attach(null, null);
$put("$root/n1/real/w11", FILES);
symlink('real', "$root/n1/win");
$before = $tree();
$got = $pull(FILES, static function (int $n): ?array {
    return $n < 5 ? [200, '{"seen":false}', ''] : null;
});
$t->check('the link is also the one of the master: it stays: ' . json_encode($got), $isFailed($got, 'The master uses the same symlink') && $before === $stays());
$got = $pull(['d1.img' => 'zzzz'] + FILES);
$t->check('the link and what is behind it are of the master: the same store: ' . json_encode($got), 1 === substr_count($got['log'], SKIPPED) && $before === $stays());
if (0 !== posix_geteuid()) {
    $reset();
    $attach(null, null);
    $put("$root/n1/real/w11", FILES);
    symlink('real', "$root/n1/win");
    $before = $tree();
    $pull(FILES, static function (): array {
        return [503, 'unavailable', ''];
    });
    // Every file is staged now. From the last check on, root cannot see into the share.
    SameStorePull::$answers = [true, static function () use ($root): void {
        touch("$root/hidden");
        chmod("$root/n2", 0000);
    }];
    $got = $pull();
    chmod("$root/n2", 0755);
    $t->check('root cannot see the folder behind the link, and the child can: the same store: ' . json_encode($got), ['manifest', 'probe'] === $got['requests']
        && 1 === substr_count($got['log'], SKIPPED) && $before === $stays());
}
foreach (['above the image folder' => 'win', 'to a file of it' => 'win/w11/d2.img'] as $label => $path) {
    $reset();
    $attach(null, null);
    $put("$root/n1/win/w11", FILES);
    rename("$root/n1/$path", "$root/n1/real");
    symlink("$root/n1/real", "$root/n1/$path");
    $before = $tree();
    $got = $pull();
    $t->check("one folder, not attached, with a link $label: an unchanged image is not fetched: " . json_encode($got), ['manifest', 'probe'] === $got['requests']
        && 1 === substr_count($got['log'], SKIPPED) && $before === $stays());
}
$pdo->exec("UPDATE `images` SET `imagePath` = 'win11' WHERE `imageID` = 10");

// ---- a definite refusal, and a file that cannot be written ---------------------------------------------------------------
$full = static function () use ($root): void {
    touch("$root/full");
};
foreach ([
    'a node with no approved key' => [[403, 'forbidden', ''], 'HTTP 403', null],
    'a master that does not know op=probe' => [[404, 'not found', ''], 'HTTP 404', null],
    'a master that does not know the name' => [[400, 'bad request', ''], 'HTTP 400', null],
    'a full disk' => [[500, 'nobody asks', ''], 'could not write a test file', $full]
] as $label => list($said, $why, $prepare)) {
    $answer = static function () use ($said): array {
        return $said;
    };
    $asks = $prepare ? 0 : 1;
    foreach (ATTACHED as $how => $stores) {
        $reset();
        $attach(...$stores);
        $put("$root/n1/win11", ['extra.img' => 'not in the manifest']);
        $prepare && $prepare();
        $before = $tree();
        $got = $pull($newer, $answer);
        $t->check("$label, $how: nothing changes, and the reason is recorded: " . json_encode($got), $isFailed($got, $why) && $before === $stays()
            && $asks * ([1, 1] === $stores ? 2 : 1) === count(array_keys($got['requests'], 'probe', true)));
    }
    $reset($old);
    $attach(...APART);
    $prepare && $prepare();
    $got = $pull(FILES, $answer);
    $t->check("$label, and two stores on record: the copy of 1.9: " . json_encode($got), FILES === $has() && ImageIntegrity::VERIFIED === $row()[0]);
}
if (0 !== posix_geteuid()) {
    foreach (['sub/extra.img' => false, 'sub/d3.img' => true] as $name => $isNamed) {
        $files = FILES + ['sub/d3.img' => 'cccc'];
        $reset();
        $attach(null, null);
        $put("$root/n1/win11/sub", ['d3.img' => 'cccc']);
        $isNamed || $put("$root/n1/win11/sub", ['extra.img' => 'x']);
        chmod("$root/n1/win11", 0555);
        $before = $tree();
        $got = $pull($files);
        $t->check(($isNamed ? 'nothing to change in a read-only folder: Verified: ' : 'a folder below a read-only one keeps its file: ') . json_encode($got), $before === $stays()
            && ($isNamed ? ImageIntegrity::VERIFIED === $row()[0] : $isFailed($got, 'could not write a test file')) && !in_array('probe', $got['requests'], true));
        chmod("$root/n1/win11", 0755);
    }
    // ---- a share that root cannot see into ---------------------------------------------------------------------------
    $reset($old);
    $attach(null, null);
    // Two mounts of one share: a link would show it to this process.
    exec('rm -rf ' . escapeshellarg("$root/n1/win11"));
    symlink("$root/n2/win11", "$root/n1/win11");
    $before = $tree();
    touch("$root/hidden");
    chmod("$root/n2", 0000);
    $got = $pull();
    $t->check('the folder seems absent to root: no first question, and the same store before the move: ' . json_encode($got), 'manifest' === $got['requests'][0]
        && 1 === count(array_keys($got['requests'], 'probe', true)) && 1 === substr_count($got['log'], SKIPPED) && $before === $stays());
    chmod("$root/n2", 0755);
}

// ---- the folder of the master --------------------------------------------------------------------------------------------
foreach (['is not there' => 'rename', 'cannot be read' => 'chmod'] as $label => $how) {
    if ('chmod' === $how && 0 === posix_geteuid()) {
        continue;
    }
    $reset($old);
    $attach(null, null);
    'rename' === $how ? rename("$root/n1/win11", "$root/n1/away") : chmod("$root/n1/win11", 0000);
    $got = $pull();
    chmod("$root/n1/" . ('rename' === $how ? 'away' : 'win11'), 0755);
    $t->check("the folder of the master $label: HTTP 503, and nothing is deleted: " . json_encode($got), $isFailed($got, 'HTTP 503') && $old === $has());
}

// ---- a file that comes in after the list --------------------------------------------------------------------------------
$reset();
$attach(null, null);
SameStorePull::$answers = [true, static function () use ($put, $root): void {
    $put("$root/n1/win11", ['late.img' => 'a capture writes it now']);
}];
$got = $pull(FILES, static function (): array {
    return [503, 'unavailable', ''];
});
$t->check('nothing to change, and then a file comes in: it stays: ' . json_encode($got), ['manifest'] === $got['requests']
    && isset($has()['late.img']) && ImageIntegrity::VERIFIED === $row()[0]);

// ---- a no before the manifest, and a yes before the move -------------------------------------------------------------
$reset();
$put("$root/n1/win11", ['extra.img' => 'not in the manifest']);
$before = $tree();
$got = $pull(['d1.img' => 'zzzz'] + FILES, static function (int $n): ?array {
    return $n < 2 ? [503, 'unavailable', ''] : null;
});
// The pull staged a file there. The sweep of the pass took it away again.
$t->check('a yes before the move: nothing is moved or deleted: ' . json_encode($got), 2 === count(array_keys($got['requests'], 'probe', true))
    && $got['child'] && 1 === substr_count($got['log'], SKIPPED) && $before === $stays() && $verified === $row());

// ---- the temporary folders on a shared NAS ------------------------------------------------------------------------
// A storage node install connects as this user (FOGService::isStorageNodeInstall()).
define('DATABASE_USERNAME', FOGService::STORAGE_NODE_DB_USER);
/** Puts one staged file for each of these temporary folders, and says which are left. */
$stage = static function (array $names) use ($root): void {
    foreach ($names as $name) {
        is_dir("$root/n2/.fog-pull") || mkdir("$root/n2/.fog-pull", 0700);
        mkdir("$root/n2/.fog-pull/$name", 0700);
        // A name that the clean-up of a pull removes, and one that only the sweep does.
        touch("$root/n2/.fog-pull/$name/x.part");
        touch("$root/n2/.fog-pull/$name/x.ok");
    }
};
$left = static function () use ($root): array {
    $found = [];
    foreach (glob("$root/n2/.fog-pull/*/x.*") as $file) {
        $found[] = basename(dirname($file)) . '/' . basename($file);
    }
    return $found;
};
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmHostname`) VALUES (3, 'node3', 1, '0', '10.9.0.3')");
$theirs = ['10.3/x.ok', '10.3/x.part', '10/x.ok', '10/x.part', '99/x.ok', '99/x.part'];
foreach (ATTACHED + ['two stores' => APART] as $label => $stores) {
    $reset();
    $attach(...$stores);
    // Node 77 has no record any more.
    $stage(['10', '10.3', '10.77', '99', '99.2']);
    $got = $pull($newer);
    $isOwn = APART === $stores;
    $t->check("one NAS, $label: a pull and the sweep of a node keep the staged files of other machines: " . json_encode($left()),
        ($isOwn ? ['10.3/x.ok', '10.3/x.part'] : $theirs) === $left() && 1 === substr_count($got['log'], SKIPPED));
}
$reset($old);
$attach(1, 1);
$stage(['10', '10.3', '99', '99.2']);
$got = $pull($newer, static function (): array {
    return [503, 'unavailable', ''];
});
$t->check('with no answer too, and its own files wait for the next pass: ' . json_encode($left()), $theirs === $left()
    && 2 === count(glob("$root/n2/.fog-pull/10.2/*.ok")));

$reset();
$stage(['10.77']);
SameStorePull::$nodeIDs = [];
$pull();
SameStorePull::$nodeIDs = null;
$t->check('the node records cannot be read: the folder of an unknown node stays', ['10.77/x.ok', '10.77/x.part'] === $left());

// ---- what cannot be asked -----------------------------------------------------------------------------------------
$reset($old);
$pdo->exec("INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, 1, '/pool', '/pool', 1)");
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES (10, 1, 1, 1)');
$before = $tree();
$got = $pull();
$t->check('the pool of the master cannot be used: no question, and nothing changes: ' . json_encode($got), !in_array('probe', $got['requests'], true)
    && $before === $stays() && $isFailed($got, 'cannot find the folder of the image on the master'));
$reset();
ImagePull::$fetcher = static function (): array {
    throw new \LogicException('a request was sent');
};
$remote = (new \ReflectionClass(ImagePullRemoteSource::class))->newInstanceWithoutConstructor();
$pullNow = new SameStorePull(['uid' => 4242, 'gid' => 4343, 'name' => 'f', 'dir' => '/'], "$root/setpriv", [], 'x', static function ($line): void {
});
file_put_contents($commands, '');
$t->check('a pull from an independent FOG server asks nothing', [StoreProof::UNSEEN, ''] === $pullNow->asks((object)['id' => 2], $remote, 10, "$root/n2/win11")
    && '' === file_get_contents($commands));

$t->finish();
