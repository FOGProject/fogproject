<?php
/**
 * The proof that an image is in one folder on two nodes (#4248, ADR 0076).
 *
 * THE RISK. A "yes" makes the replicator skip the copy of an image. So a wrong
 * yes leaves a node with old files, and a probe file that stays could be counted
 * or copied as a file of the image. An attachment on record is no proof: a disk
 * can change behind the same path.
 *
 * The real StoreProof and StorePlaces run on a real database and real folders.
 * The session is the real FOGFTP::exists() on the lines of a folder of this
 * machine. The storage account is a script that opens the folder first.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-proof-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store proof DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Service\NodeWrites;
use FOG\Util\StoreId;
use FOG\Util\StorePlaces;
use FOG\Util\StoreProof;
use FOG\Util\StoreUser;

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('store-proof');
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
NodeWrites::useForTest(null, false);
StoreId::$waitMicroseconds = 20000;

/** The session of the target: it shows a folder of this machine. */
class StoreProofFtp extends \FOG\Net\FOGFTP
{
    /** @var string[] the folders that were asked for */
    public static $asked = [];
    /** @var callable|null runs before each answer, with the number of the question */
    public static $onAsk = null;

    public function __construct()
    {
    }

    public function rawlist($arg)
    {
        self::$asked[] = $arg;
        if (self::$onAsk) {
            (self::$onAsk)(count(self::$asked));
        }
        $lines = [];
        foreach (scandir(substr($arg, 3)) as $name) {
            $lines[] = sprintf('-rw-r--r--    1 1000     1000     %8d Dec 23 09:44 %s', 0, $name);
        }
        return $lines;
    }
}

$work = (string)tempnam(sys_get_temp_dir(), 'fog-proof-');
unlink($work);
mkdir("$work/nas/win11", 0777, true);
mkdir("$work/apart/win11", 0777, true);
symlink("$work/nas", "$work/mount");
$creator = getmypid();
register_shutdown_function(static function () use ($work, $creator): void {
    if (getmypid() === $creator) {
        exec('chmod -R u+rwX ' . escapeshellarg($work) . '; rm -rf ' . escapeshellarg($work));
    }
});
$faults = FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faults, 0700, true);
$faults .= '/faults-service.log';

$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`)'
    . " VALUES (1, 'node1', 1, '10.9.0.1'), (2, 'node2', 1, '10.9.0.2'), (3, 'node3', 1, '10.9.0.3')"
);
$pdo->exec(
    "INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (1, '', REPEAT('a', 32), NOW()),"
    . " (2, '', REPEAT('b', 32), NOW())"
);
/** Attaches folders: [[node, folder, store or null], ...]. */
$attach = static function (array $places) use ($pdo): void {
    $pdo->exec('DELETE FROM `imageStorePlaces`');
    foreach ($places as list($node, $folder, $store)) {
        StorePlaces::store($node, $folder, str_repeat(2 === $store ? 'b' : 'a', 32));
        $pdo->prepare('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = ? WHERE `ispNodeID` = ? AND `ispPath` = ?')->execute([$store, $node, $folder]);
    }
};
/** The storage account: it can write into a folder that is closed for this process. */
$account = ['/bin/sh', '-c', 'chmod 0700 "$0"; "$@"; echo "$1" >> "$LOG"; chmod 0500 "$0"', "$work/nas/win11"];
$log = "$work/account.log";
/** Asks for the image win11. */
$ask = static function (string $there = 'mount', ?array $asAccount = null, string $image = 'win11', string $front = '') use ($work, $log, $account): bool {
    StoreProofFtp::$asked = [];
    file_put_contents($log, '');
    return StoreProof::isSame(
        new StoreProofFtp(),
        1,
        "$work/nas",
        "$work/nas/$image",
        2,
        "$work/$there",
        "$front$work/$there/$image",
        $asAccount ?? $account,
        ['PATH' => '/usr/bin:/bin', 'LOG' => $log]
    );
};
/** The probe files that are left. */
$left = static function () use ($work): array {
    return array_merge(glob("$work/*/.fogstore-*"), glob("$work/*/*/.fogstore-*"));
};
/** How many lines of the fault log have a text. */
$logged = static function (string $text = '') use ($faults): int {
    return count(array_filter(explode("\n", (string)@file_get_contents($faults)), static function ($line) use ($text) {
        return '' !== $line && ('' === $text || false !== strpos($line, $text));
    }));
};
/** Forgets what was logged, on disk and in the process. */
$forget = static function () use ($faults): void {
    file_put_contents($faults, '');
    FogTestHarness::setStatic(StoreProof::class, '_logged', []);
};
/** Whether the folder of the image was not touched since $still(true). */
$still = static function (bool $start = false) use ($work): bool {
    $start && touch("$work/nas/win11", 1700000000);
    clearstatcache();
    return 1700000000 === filemtime("$work/nas/win11");
};
const UNSEEN = 'was not seen in that folder on node2';
const UNENDED = 'could not finish the check whether both nodes have the same folder';
const UNWRITTEN = 'could not write a file into the folder of an image on node1';

// ---- the record ------------------------------------------------------------------------------------
$both = [[1, "$work/nas", 1], [2, "$work/mount", 1]];
$isTogether = static function (string $a = 'nas', string $b = 'mount') use ($work): bool {
    return StorePlaces::isAttachedTogether(1, "$work/$a", 2, "$work/$b");
};
$attach($both);
$t->check('two folders with one store are attached together', $isTogether());
$t->check('another spelling of the folder is the same one', $isTogether('/nas/', './mount//'));
$t->check('a folder with no record is not', !$isTogether('nas', 'apart') && !$isTogether('apart', 'mount'));
$t->check('and the folder of another node is not', !StorePlaces::isAttachedTogether(3, "$work/nas", 2, "$work/mount"));
foreach ([
    'attached to two stores' => [[1, "$work/nas", 1], [2, "$work/mount", 2]],
    'no attachment for one, with one ID' => [[1, "$work/nas", 1], [2, "$work/mount", null]],
    'no attachment for both, with one ID' => [[1, "$work/nas", null], [2, "$work/mount", null]],
    'no record at all' => []
] as $label => $places) {
    $attach($places);
    $still(true);
    $t->check("$label: no, with no probe file, no question and no log line", !$isTogether() && !$ask() && $still()
        && [] === StoreProofFtp::$asked && '' === file_get_contents($log) && 0 === $logged());
}

// ---- the probe ---------------------------------------------------------------------------------------
$attach($both);
$still(true);
$t->check('one folder: yes, with one question', $ask() && 1 === count(StoreProofFtp::$asked) && !$still());
$t->check('the probe file is gone, and the log is empty', [] === $left() && 0 === $logged() && '' === file_get_contents($log));
$t->check('a folder on the target that starts with // is found', $ask('mount', null, 'win11', '/') && [] === $left());
$name = '';
StoreProofFtp::$onAsk = static function (int $n) use ($work, &$name): void {
    // A NAS client shows a new file late: not in the first answer.
    if (1 === $n) {
        $name = basename((string)(glob("$work/nas/win11/.fogstore-*")[0] ?? ''));
        rename("$work/nas/win11/$name", "$work/late");
    } else {
        rename("$work/late", "$work/nas/win11/$name");
    }
};
$t->check('a file that shows late is seen by the second question', $ask() && 2 === count(StoreProofFtp::$asked) && [] === $left());
$t->check('the file is in the folder of the image, with a name that FOG knows', StoreId::isProbeName($name));
StoreProofFtp::$onAsk = null;

// ---- two folders -------------------------------------------------------------------------------------
$attach([[1, "$work/nas", 1], [2, "$work/apart", 1]]);
$forget();
$t->check('another folder: no, after two questions', !$ask('apart') && 2 === count(StoreProofFtp::$asked) && [] === $left());
mkdir("$work/nas/win10");
mkdir("$work/apart/win10");
$t->check('the log has one line for two images', !$ask('apart', null, 'win10') && 1 === $logged() && 1 === $logged(UNSEEN));
$t->check('it names the two nodes and the two stores', 1 === $logged("The folder $work/nas of the storage node node1 and the folder $work/apart of the storage node node2"));
file_put_contents($faults, str_repeat("another line\n", 8000), FILE_APPEND);
$ask('apart');
$t->check('a long log gives no second line in the same process', 1 === $logged(UNSEEN));
FogTestHarness::setStatic(StoreProof::class, '_logged', []);
file_put_contents($faults, preg_replace('/\d{4}-\d\d-\d\d/', '2020-01-01', (string)file_get_contents($faults)));
$ask('apart');
$t->check('another day gives one more', 2 === $logged(UNSEEN));

// ---- an error ----------------------------------------------------------------------------------------
$attach($both);
$forget();
StoreProofFtp::$onAsk = static function (): void {
    throw new \RuntimeException('the session is closed');
};
$t->check('an exception of the session: no, after one question, the file is gone and the log says that there was no answer', !$ask()
    && 1 === count(StoreProofFtp::$asked) && [] === $left() && 1 === $logged(UNENDED) && 1 === $logged());
StoreProofFtp::$onAsk = null;
$forget();
$t->check('a folder that is not there: no, with no exception', !$ask('mount', null, 'gone') && 1 === $logged(UNWRITTEN));

// ---- a folder that takes no file from the service ------------------------------------------------------
if (0 !== posix_geteuid()) {
    $forget();
    chmod("$work/nas/win11", 0500);
    $t->check('the storage account makes the file and removes it: yes', $ask() && [] === $left() && 0 === $logged()
        && "touch\nrm\n" === file_get_contents($log));
    $t->check('the account takes no file either: no', !$ask('mount', ['/usr/bin/env']) && 1 === $logged(UNWRITTEN) && 1 === $logged() && [] === $left());
    $t->check('a command that does not start: no, and still one line', !$ask('mount', ["$work/gone"]) && 1 === $logged() && [] === $left());
    chmod("$work/nas/win11", 0700);
}

// ---- what a killed service left --------------------------------------------------------------------------
/** Makes probe files of an age: [name => seconds]. */
$leave = static function (array $ages) use ($work): void {
    foreach ($ages as $name => $age) {
        touch("$work/nas/win11/$name", time() - $age);
    }
};
/** Whether these are the files of the image. */
$names = static function (string ...$names) use ($work): bool {
    sort($names);
    return $names === array_values(array_diff(scandir("$work/nas/win11"), ['.', '..']));
};
$old = StoreId::probeName();
$new = StoreId::probeName();
$leave([$old => 7200, $new => 600, '.fogstore-x' => 7200, 'd1.img' => 7200]);
$t->check('an old probe file is removed, a new one and other names stay', $ask() && $names($new, '.fogstore-x', 'd1.img'));
if (0 !== posix_geteuid()) {
    $leave([$old => 7200]);
    chmod("$work/nas/win11", 0500);
    $t->check('the storage account removes an old one too', $ask() && $names($new, '.fogstore-x', 'd1.img')
        && "rm\ntouch\nrm\n" === file_get_contents($log));
    chmod("$work/nas/win11", 0700);
}
array_map('unlink', glob("$work/nas/win11/.fogstore-*"));

// ---- whose file it is --------------------------------------------------------------------------------------
$probe = StoreId::probeName();
foreach ([$probe => $probe, "sub/$probe" => "sub/$probe", "$probe/x" => $probe, '.fogstore-x' => null, "{$probe}0" => null, "x$probe" => null,
    '.fogstore-' . str_repeat('g', 32) => null, 'xfogstore-' . substr($probe, 10) => null] as $name => $part) {
    $t->check("the part of $name that is not the image's: " . json_encode($part), $part === Image::insideFolder((string)$name, []));
}

// ---- a pull: root opens nothing in the folder ----------------------------------------------------------------
$forget();
$attach($both);
/** Asks as a pull does: [the answer, the commands that ran]. */
$askPull = static function (?array $asAccount = null, string $there = 'mount') use ($work, $log, $account): array {
    StoreProofFtp::$asked = [];
    file_put_contents($log, '');
    $answer = StoreProof::ask(
        new StoreProofFtp(),
        1,
        "$work/nas",
        "$work/nas/win11",
        2,
        "$work/$there",
        "$work/$there/win11",
        $asAccount ?? $account,
        ['PATH' => '/usr/bin:/bin', 'LOG' => $log]
    );
    return [$answer, file_get_contents($log)];
};
$all = "find\ntouch\nfind\nrm\n";
chmod("$work/nas/win11", 0500);
$got = $askPull();
$t->check('a pull: the storage account makes the file and removes it: ' . json_encode($got), [StoreProof::SEEN, $all] === $got
    && 1 === count(StoreProofFtp::$asked) && [] === $left() && 0 === $logged());
if (0 !== posix_geteuid()) {
    // As root on a share with root_squash: only the account can look inside.
    $hidden = ['/bin/sh', '-c', 'chmod 0700 "$0"; "$@"; echo "$1" >> "$LOG"; chmod 0000 "$0"', "$work/nas/win11"];
    StoreProofFtp::$onAsk = static function () use ($work): void {
        chmod("$work/nas/win11", 0700);
    };
    chmod("$work/nas/win11", 0000);
    $got = $askPull($hidden);
    $t->check('a pull: the service cannot see into the folder, and the target is asked: ' . json_encode($got), [StoreProof::SEEN, $all] === $got);
    StoreProofFtp::$onAsk = null;
}
chmod("$work/nas/win11", 0700);
$still(true);
$t->check('a pull: only the service can write there', [StoreProof::UNWRITTEN, ''] === $askPull(['/bin/false']) && $still()
    && [] === StoreProofFtp::$asked && 1 === $logged(UNWRITTEN));
$forget();
$t->check('a pull: another folder is not seen', StoreProof::UNSEEN === $askPull(['/usr/bin/env'], 'apart')[0] && 2 === count(StoreProofFtp::$asked)
    && 0 === $logged());
foreach ([StoreProof::REFUSED => new \DomainException('no'), StoreProof::UNKNOWN => new \RuntimeException('busy')] as $want => $error) {
    $forget();
    StoreProofFtp::$onAsk = static function () use ($error): void {
        throw $error;
    };
    $t->check("a pull: $want is told apart, after one question", $want === $askPull(['/usr/bin/env'])[0] && 1 === count(StoreProofFtp::$asked)
        && [] === $left() && 1 === $logged(UNENDED));
    StoreProofFtp::$onAsk = null;
}
$forget();
$attach([[1, "$work/nas", null], [2, "$work/mount", null]]);
$t->check('a pull: it asks with no attachment too, and logs nothing about a store', StoreProof::SEEN === $askPull(['/usr/bin/env'])[0]
    && StoreProof::UNWRITTEN === $askPull(['/bin/false'])[0] && 0 === $logged());
$isApart = static function () use ($work): bool {
    return StorePlaces::isAttachedApart(1, "$work/nas", 2, "$work/mount");
};
foreach ([[null, null, false], [1, null, false], [null, 2, false], [1, 1, false], [1, 2, true]] as list($a, $b, $want)) {
    $attach([[1, "$work/nas", $a], [2, "$work/mount", $b]]);
    $t->check('two stores on record: ' . json_encode([$a, $b, $want]), $want === $isApart());
}
$attach([[1, "$work/nas", 1]]);
$t->check('and no record is no other store', !$isApart());
$attach($both);
$old = StoreId::probeName();
$new = StoreId::probeName();
$leave([$old => 7200, $new => 600, '.fogstore-x' => 7200, 'd1.img' => 7200]);
mkdir("$work/nas/win11/sub", 0700);
touch("$work/nas/win11/sub/$old", time() - 7200);
rename("$work/nas/win11", "$work/nas/real");
symlink("$work/nas/real", "$work/nas/win11");
$got = $askPull()[0];
unlink("$work/nas/win11");
chmod("$work/nas/real", 0700);
rename("$work/nas/real", "$work/nas/win11");
$t->check('a pull: an old probe file goes, also when the folder of the image is a link', StoreProof::SEEN === $got && $names($new, '.fogstore-x', 'd1.img', 'sub')
    && is_file("$work/nas/win11/sub/$old"));
unlink("$work/nas/win11/sub/$old");
unlink("$work/nas/win11/.fogstore-x");
rmdir("$work/nas/win11/sub");
unlink("$work/nas/win11/$new");
/** An account whose command does its work and then hangs, for one command. */
$hangs = static function (string $command): array {
    return ['/bin/sh', '-c', 'echo "$1" >> "$LOG"; "$@"; [ "$1" != "$0" ] || exec sleep 60', $command];
};
foreach (['find' => "find\n", 'touch' => "find\ntouch\nrm\n", 'rm' => $all] as $command => $ran) {
    $forget();
    $got = $askPull($hangs($command));
    // The file is there after touch. No look at it follows: it could hang too.
    $t->check("a pull: not known when $command does not end: " . json_encode($got), [StoreProof::UNKNOWN, $ran] === $got
        && ('rm' === $command ? 1 : 0) === count(StoreProofFtp::$asked) && [] === $left() && 1 === $logged(UNENDED) && 1 === $logged());
}
$forget();

// ---- a storage node, and a database without the records -------------------------------------------------------
$mainDb = (string)FogTestHarness::getStatic(PDODB::class, '_dbName');
$nodeDb = NodeReadSchema::nodeDb($mainDb);
$main = efdConnect($mainDb);
register_shutdown_function(static function () use ($nodeDb, $main, $creator): void {
    getmypid() === $creator && $main->exec("DROP DATABASE IF EXISTS `$nodeDb`");
});
NodeReadSchema::rebuild($main, $mainDb);
NodeWrites::useForTest(null, true);
FogTestHarness::setStatic(PDODB::class, '_link', efdConnect($nodeDb));
FogTestHarness::setStatic(PDODB::class, '_dbName', $nodeDb);
$t->check('on a storage node, with its own database, it is yes too', $isTogether() && $ask() && [] === $left() && 0 === $logged());
// The view has no IDs. An empty one must never read as "nobody uses the folder",
// which a delete asks first.
$binNeeds = [];
foreach ([
    'recorded()' => static function (): array {
        return StorePlaces::recorded();
    },
    'the check before a delete' => static function () use ($work, &$binNeeds): ?array {
        return StoreUser::folderUser(1, '10.9.0.1', 22, "$work/nas", 'win11', 0, $binNeeds);
    }
] as $label => $read) {
    try {
        $got = json_encode($read());
    } catch (\LogicException $e) {
        $got = $e->getMessage();
    }
    $t->check("a storage node has no answer for $label: $got", 'Only the main server reads the IDs of the image stores' === $got);
}
FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $mainDb);
NodeWrites::useForTest(null, false);
$pdo->exec('ALTER TABLE `imageStorePlaces` DROP COLUMN `ispAttachedStoreID`');
$still(true);
$t->check('no column: no, and nothing else', !$isTogether() && !$ask() && $still() && 0 === $logged());
$pdo->exec('DROP TABLE `imageStorePlaces`');
$t->check('no table: no, and nothing else', !$isTogether() && !$ask() && $still() && 0 === $logged());

$t->finish();
