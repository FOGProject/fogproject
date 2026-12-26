<?php
/**
 * An upload on the web pages never replaces the file of a snapin in Recently
 * Deleted (#3910).
 *
 * THE RISK. A snapin is deleted and goes to Recently Deleted; its file stays on
 * the node. An upload of a file with the same name replaced it. A restore then
 * gave a snapin that runs the wrong file on the hosts.
 *
 * Runs the real addPost() (Create Snapin) and editPost() (the general tab) of
 * the snapin page on a real database. The SFTP session is a double on the local
 * disk, so each check reads the bytes that an upload leaves. The delete is
 * Route::deletemass() and the purge is RecycleBin::changeObject().
 * tests/api-duplicate-routes-db.test.php has the REST routes.
 *
 * For Create Snapin, for an edit with a new file name, and for an edit that
 * uploads the snapin's own file again:
 *
 *  1. A file that a deleted snapin needs: 409, the same bytes, no row changed.
 *  2. The text names the deleted snapin only to a user who may see it.
 *  3. A failed read refuses, and the cause is in the FOG error log.
 *  4. A free name works, and so does the name when the entry is gone for good.
 *  5. The place: another storage group whose node is the same machine, and one
 *     whose node has another snapin folder. A name in other letter case.
 *  6. A delete while the file is on its way, and a restore between two reads.
 *  7. A folder with the name of the upload, which can hold the snapin files of
 *     another storage group: 400, and the folder stays.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-upload-keeps-deleted-file-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\RecycleBin;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin upload keeps deleted file DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

$pdo = efdBoot('snapinkeep');
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();

/** The real snapin page, stubbed as EfdPageStub says. */
class SkdPage extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;
}

/** The node on the local disk. */
class SkdSsh extends LocalDiskSsh
{
    /** @var int how often a session was opened */
    public $connects = 0;
    /** @var callable|null what another user does while the file is on its way */
    public $duringPut = null;

    public function connect($a = '', $port = 22)
    {
        ++$this->connects;
        return true;
    }
    public function sftp()
    {
        return $this;
    }
    public function put($local, $remote)
    {
        copy($local, $remote);
        if ($this->duringPut) {
            ($this->duringPut)();
        }
    }
    public function unlinkFile($path)
    {
        return unlink($path);
    }
}

$root = sys_get_temp_dir() . '/skd-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($root);
register_shutdown_function(static function () use ($root) {
    LocalDiskSsh::remove($root);
});
$faultDir = FOG_LOG_DIR . DIRECTORY_SEPARATOR . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR;
is_dir($faultDir) || mkdir($faultDir, 0700, true);
$faults = static function () use ($faultDir): string {
    return implode('', array_map('file_get_contents', glob($faultDir . '/*') ?: []));
};

// Each node answers the probe that asks whether it is online.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = 80)
    {
        return [true];
    }
});

/** The bytes of the deleted snapin's file, and those of the upload. */
const SKD_OLD = 'the file of the deleted snapin';
const SKD_NEW = 'the uploaded file';

$files = static function () use ($root): array {
    clearstatcache();
    $found = [];
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        $found[$name] = file_get_contents("$root/$name");
    }
    ksort($found);
    return $found;
};
// The files without an upload that is on its way.
$kept = static function () use ($files): array {
    return array_filter($files(), static function (string $name): bool {
        return false === strpos($name, '.fogupload-');
    }, ARRAY_FILTER_USE_KEY);
};
$rows = static function () use ($pdo): array {
    return $pdo->query('SELECT `sID`, `sName`, `sFilePath`, `sHash` FROM `snapins` ORDER BY `sID`')->fetchAll(\PDO::FETCH_NUM);
};
$addSnapin = static function (int $id, string $name, string $file, int $group = 1) use ($pdo): void {
    $pdo->prepare("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`, `sHash`, `sRerunLimit`) VALUES (?, ?, ?, '', 'old', 5)")
        ->execute([$id, $name, $file]);
    $pdo->exec("INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES ($id, $group, 1)");
};
// Deletes a snapin as the list does. Its files stay for a restore.
$delete = static function (int $id) use ($pdo): int {
    Route::deletemass('snapin', ['id' => [$id]]);
    return (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'snapin' AND `doObjectID` = $id")->fetchColumn();
};
// A server with the snapin that the edits change (1, own.exe) and no other.
// Node 2 is in storage group 2, at $address with the snapin folder $folder.
$seed = static function (string $address = '192.0.2.2', string $folder = '/other') use ($pdo, $root, $addSnapin): void {
    foreach (['snapins', 'snapinGroupAssoc', 'nfsGroups', 'nfsGroupMembers', 'fileDeleteQueue', 'taskStates', 'deletedObjects'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one'), (2, 'two')");
    $node = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmRootPath`,'
        . " `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmSnapinPath`, `ngmHostname`) VALUES (?, ?, ?, '1', '1', '/images', '/images', 'u', 'p', ?, ?)"
    );
    $node->execute([1, 'node1', 1, $root, '127.0.0.1']);
    $node->execute([2, 'node2', 2, $folder, $address]);
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`) VALUES (1, 'Queued', 'queued')");
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        unlink("$root/$name");
    }
    $addSnapin(1, 'edited', 'own.exe');
    file_put_contents("$root/own.exe", SKD_OLD);
    file_put_contents("$root/setup.exe", SKD_OLD);
};
// Sends one of the two forms with a file. An edit leaves the name of the
// snapin as it is.
$upload = static function (string $page, string $file, ?callable $duringPut = null): array {
    $ssh = new SkdSsh();
    $ssh->duringPut = $duringPut;
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);
    $isCreate = 'create' === $page;
    efdRequest('snapin', $isCreate ? '' : 'snapin-general', [
        'snapin' => $isCreate ? 'created' : 'edited', 'storagegroup' => '1', 'packtype' => '0', 'isEnabled' => '1'
    ]);
    $local = tempnam(sys_get_temp_dir(), 'skdup');
    file_put_contents($local, SKD_NEW);
    $_FILES['snapinfile'] = ['name' => $file, 'type' => '', 'tmp_name' => $local, 'error' => 0, 'size' => strlen(SKD_NEW)];
    $status = 0;
    $error = '';
    try {
        $isCreate ? (new SkdPage())->addPost() : (new SkdPage())->editPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    } finally {
        unlink($local);
    }
    return ['status' => $status, 'error' => $error, 'connects' => $ssh->connects];
};

$rights = static function (array $rights): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $rights]);
};
$deny = 0;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$deny) {
        if ('snapin' === $arguments['node'] && $deny === (int)$arguments['id']) {
            $arguments['allowed'] = false;
        }
    }
);
$named = static function (string $file): string {
    return "The snapin \"Secret\" in Recently Deleted still needs the file $file. Delete it there for good, or use another file name."
        . ' The file is not replaced.';
};
$nameless = static function (string $file): string {
    return "A snapin in Recently Deleted still needs the file $file. Delete it there for good, or use another file name."
        . ' If you do not see it there, ask an administrator. The file is not replaced.';
};
$unread = static function (string $file): string {
    return "FOG could not check whether a snapin in Recently Deleted needs the file $file. The FOG error log has the cause."
        . ' The file is not replaced.';
};

$cases = [
    'Create Snapin' => ['create', 'setup.exe', 201],
    'an edit with a new file name' => ['edit', 'setup.exe', 202],
    'an edit with its own file name' => ['edit', 'own.exe', 202]
];
/** @var array $before the files and the rows that a refusal must leave */
$before = [];
foreach ($cases as $what => list($page, $file, $done)) {
    // Refused: the answer, no file changed, none left over and no row written.
    $refused = static function (string $case, array $got, string $text, ?int $connects = 0, int $status = 409) use ($t, $what, $files, $rows, &$before): void {
        $t->check(
            "$what, $case: refused with $status [{$got['status']} {$got['error']}]",
            $status === $got['status'] && $text === $got['error']
        );
        $t->check(
            "$what, $case: every file has the same bytes and no row changed " . json_encode($files()),
            $before === [$files(), $rows()]
        );
        $t->check("$what, $case: $connects sessions on the node [{$got['connects']}]", null === $connects || $connects === $got['connects']);
    };
    $bin = static function (int $group = 1, string $name = '') use ($addSnapin, $delete, $file, $kept, $rows, &$before): int {
        $addSnapin(9, 'Secret', '' === $name ? $file : $name, $group);
        $entry = $delete(9);
        $before = [$kept(), $rows()];
        return $entry;
    };
    $replaced = static function (string $case, array $got) use ($t, $what, $files, $rows, $file, $done): void {
        $hashes = array_column($rows(), 3, 2);
        $t->check(
            "$what, $case: the upload is in place [{$got['status']} {$got['error']}]",
            $done === $got['status'] && SKD_NEW === $files()[$file] && hash('sha512', SKD_NEW) === $hashes[$file] && 2 === count($files())
        );
    };

    // 1 and 2.
    foreach ([
        'every right' => [['*'], 0, $named($file)],
        'the right to view snapins' => [['snapin.view', 'snapin.create', 'snapin.edit'], 0, $named($file)],
        'no right to view snapins' => [['snapin.create', 'snapin.edit'], 0, $nameless($file)],
        'a snapin that a plugin hides' => [['snapin.view', 'snapin.create', 'snapin.edit'], 9, $nameless($file)]
    ] as $who => list($has, $deny, $text)) {
        $seed();
        $entry = $bin();
        $t->check("$what, $who: the snapin is in Recently Deleted", $entry > 0);
        $rights($has);
        $got = $upload($page, $file);
        $rights(['*']);
        $deny = 0;
        $refused("a user with $who", $got, $text);
    }

    // 3. No entry needs the file, and FOG cannot know that.
    $seed();
    $before = [$files(), $rows()];
    // Each case must write its own line: two cases use the same file name.
    array_map('unlink', glob($faultDir . '/*') ?: []);
    $pdo->exec('RENAME TABLE `deletedObjects` TO `deletedObjectsGone`');
    $got = $upload($page, $file);
    $pdo->exec('RENAME TABLE `deletedObjectsGone` TO `deletedObjects`');
    $refused('a failed read', $got, $unread($file));
    $t->check(
        "$what, a failed read: the FOG error log has the cause",
        1 === preg_match('/Check of Recently Deleted for the snapin file ' . preg_quote($file, '/') . ': .*deletedObjects/', $faults())
    );

    // 4. In the same run the entry refuses, and then it is gone for good.
    $seed();
    $replaced('a name that no snapin needs', $upload($page, $file));
    $seed();
    $entry = $bin();
    $refused('before the entry is deleted for good', $upload($page, $file), $named($file));
    RecycleBin::changeObject($entry, false);
    $replaced('an entry that was deleted for good', $upload($page, $file));

    // 5. Node 2 is this machine by another name: StorageNode::groupsAt() does
    // not see that, StoragePaths::snapinPlaces() does.
    $seed('localhost', $root);
    $bin(2);
    $refused('another storage group on the same machine', $upload($page, $file), $named($file));
    $seed('localhost', $root . '/other');
    $bin(2);
    $replaced('another storage group with another snapin folder', $upload($page, $file));
    $seed();
    $bin(1, strtoupper($file));
    $refused('a name in other letter case', $upload($page, $file), $named($file));

    // 6. Another user makes a snapin with this file and deletes it, while the
    // upload is on its way. Then FOG must not put the upload in place.
    $seed();
    $got = $upload($page, $file, static function () use ($bin): void {
        $bin();
    });
    $refused('a delete during the transfer', $got, $named($file), null);
    // A restore just before the read of Recently Deleted. The live snapins
    // were read before that, so only the read after it finds the snapin.
    $duplicate = 'create' === $page
        ? [400, 'Add snapin failed! The value of file is already in use']
        : [409, 'The value of file is already in use'];
    foreach (['before the transfer' => [0, 0], 'after the transfer' => [1, null]] as $when => list($skip, $connects)) {
        $seed();
        BinReadStatement::arm($pdo, $skip, static function () use ($addSnapin, $file, $kept, $rows, &$before): void {
            $addSnapin(9, 'Secret', $file);
            $before = [$kept(), $rows()];
        });
        $got = $upload($page, $file);
        $t->check("$what, a restore $when: it ran between the reads", BinReadStatement::disarm());
        $refused("a restore $when", $got, $duplicate[1], $connects, $duplicate[0]);
    }

    // 7. The snapin folder of another storage group inside this one.
    $seed();
    unlink("$root/$file");
    mkdir("$root/$file");
    file_put_contents("$root/$file/other.exe", SKD_OLD);
    $before = $rows();
    $got = $upload($page, $file);
    $t->check(
        "$what, a folder with this name: 400, and the folder stays [{$got['status']} {$got['error']}] " . json_encode(scandir($root)),
        400 === $got['status'] && false !== strpos($got['error'], "a folder with the name $file")
            && $before === $rows() && SKD_OLD === file_get_contents("$root/$file/other.exe")
            && [] === preg_grep('/\.fog(upload|old)-/', scandir($root))
    );
    LocalDiskSsh::remove("$root/$file");
}

$t->finish();
