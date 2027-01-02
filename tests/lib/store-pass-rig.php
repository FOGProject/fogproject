<?php
/**
 * The database, the sshd and the three storage nodes for the tests of
 * StoreIdPass (#4177). Each requires it once, at its top level, and uses its
 * variables.
 *
 * Each node has an address of its own. Node 1 (group 1) has the store nas. Node
 * 2 (group 2) has the store mount/images, which is a link to nas/images. Node 3
 * (group 3) is a separate one. After $reset() each has a .mntcheck and no ID,
 * and FOG has no record.
 *
 * A test that requires this file must name FOG_TEST_DSN in its own source
 * (the runner finds database tests by that name) and skip before requiring.
 */

use FOG\Base\FOGBase;
use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;
use FOG\Util\StoreId;
use FOG\Util\StoreIdPass;
use FOG\Util\StoreNodes;
use FOG\Util\StorePlaces;
use FOG\Util\StoreUser;

require_once __DIR__ . '/edit-field-db.php';
$pdo = efdBoot('store-pass');
require_once __DIR__ . '/store-sshd-rig.php';
// The sshd of a node can make files that only its own user can read.
$umask = umask(077);
[$work, $port, $user] = storeSshdStart('store ID pass DB');
umask($umask);
NodeWrites::useForTest(null, false);
StoreId::$waitMicroseconds = 20000;
// A node that is off makes FOGSSH::connect() write a notice.
error_reporting(E_ALL & ~E_USER_NOTICE);
ini_set('error_log', "$work/php.log");
$t = new FogChecks();

$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3'), (4, 'g4')");
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new StoreIdSsh());
$log = "$work/deleter.log";
FogTestHarness::setStatic('FOGService', 'log', $log);
$closed = storeSshdClosedPort();
$faults = FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faults, 0700, true);
$faults .= '/faults-service.log';

/** The service, with no start-up. */
class StorePassService extends FileDeleter
{
    public function __construct()
    {
    }
}

const OLD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const OTHER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

$disk = "$work/disk";
/**
 * Makes a folder a store: .mntcheck, the dev folder as the installer makes it,
 * and .fog-store-id with a text. None for null.
 */
$mark = static function (string $folder, ?string $text) use ($disk): void {
    @mkdir("$disk/$folder/dev", 0700, true);
    touch("$disk/$folder/.mntcheck");
    touch("$disk/$folder/dev/.mntcheck");
    @unlink("$disk/$folder/.fog-store-id");
    if (null !== $text) {
        file_put_contents("$disk/$folder/.fog-store-id", $text);
    }
};
/** The ID in the first line of the ID file of a folder, or all of its text when there is none. Null for no file. */
$text = static function (string $folder, string $file = '.fog-store-id') use ($disk): ?string {
    // The realpath cache too: the file is a link in some tests.
    clearstatcache(true);
    $all = is_file("$disk/$folder/$file") ? (string)file_get_contents("$disk/$folder/$file") : null;
    return 1 === preg_match('/\A([0-9a-f]{32})\n/', (string)$all, $found) ? $found[1] : $all;
};
/** What is in the second copy of the ID, null for none. */
$copied = static function (string $folder) use ($text): ?string {
    return $text($folder, '.fog-store-id.copy');
};
$addNode = static function (int $id, string $path) use ($pdo, $disk, $user, $port): void {
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmSshPort`)'
        . " VALUES (?, ?, ?, '1', ?, ?, '/snapins', '1', ?, ?, 'p', ?)"
    )->execute([$id, "node$id", $id, "$disk/$path", "$disk/$path", "10.9.0.$id", $user, $port]);
};
$addPool = static function (int $nodeID, string $path) use ($pdo, $disk): void {
    $pdo->prepare('INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (?, ?, ?)')
        ->execute([$nodeID, "$disk/$path", "$disk/$path"]);
};
$addImage = static function (int $id, string $path, int $group) use ($pdo): void {
    $pdo->prepare('INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (?, ?, ?)')->execute([$id, "image$id", $path]);
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, $group, 1)");
};
/** Sets a column of a node. */
$setNode = static function (int $id, string $column, $value) use ($pdo): void {
    $pdo->prepare("UPDATE `nfsGroupMembers` SET `$column` = ? WHERE `ngmID` = ?")->execute([$value, $id]);
};
$reset = static function () use ($pdo, $disk, $mark, $addNode, $faults): void {
    exec('chmod -R u+rwX ' . escapeshellarg($disk) . ' 2>/dev/null; rm -rf ' . escapeshellarg($disk));
    foreach (['nfsGroupMembers', 'storageNodePaths', 'images', 'imageGroupAssoc', 'imageOnNode', 'imageStorePlaces', 'imageStores'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // mount/images is a folder in some tests and a link in others.
    clearstatcache(true);
    StoreUser::clear();
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreIdSsh::forget();
    StoreIdSsh::$before = null;
    file_put_contents($faults, '');
    foreach (['nas', 'nas/images', 'apart'] as $folder) {
        $mark($folder, null);
    }
    mkdir("$disk/mount");
    symlink("$disk/nas/images", "$disk/mount/images");
    foreach ([1 => 'nas', 2 => 'mount/images', 3 => 'apart'] as $id => $path) {
        $addNode($id, $path);
    }
};
/** The records: 'node path' => ID. */
$records = static function () use ($pdo, $disk): array {
    $records = [];
    foreach ($pdo->query('SELECT * FROM `imageStorePlaces` ORDER BY `ispNodeID`, `ispPath`') as $row) {
        $records[$row['ispNodeID'] . ' ' . str_replace("$disk/", '', $row['ispPath'])] = $row['ispStoreID'];
    }
    return $records;
};
$record = static function (int $nodeID, string $path, string $id) use ($disk): void {
    StorePlaces::store($nodeID, "$disk/$path", $id);
};
/** Writes the second copy of the ID of a store. */
$copy = static function (string $folder, string $text) use ($disk): void {
    file_put_contents("$disk/$folder/.fog-store-id.copy", $text);
};
/** Whether no probe file is left in the stores. */
$isClean = static function () use ($disk): bool {
    return [] === array_merge(...array_map('glob', ["$disk/*/.fogstore-*", "$disk/*/*/.fogstore-*"]));
};
/** One pass, as the service starts it. */
$pass = static function (): void {
    StoreUser::clear();
    StoreIdSsh::forget();
    StoreIdPass::run();
};
/** The whole service: its log. */
$service = static function () use ($log): string {
    file_put_contents($log, '');
    FogTestHarness::setStatic('FOGBase', '_settingsCache', array_map(static function (string $value): array {
        return ['value' => $value, 'ts' => time() + 600];
    }, ['FILEDELETEQUEUEGLOBALENABLED' => '1', 'FILEDELETEQUEUESLEEPTIME' => '14400', 'SERVICE_LOG_SIZE' => '0']));
    (new StorePassService())->serviceRun();
    return (string)file_get_contents($log);
};
/** The lines in the fault log that have a text. */
$logged = static function (string $has) use ($faults): int {
    return count(preg_grep('/' . preg_quote($has, '/') . '/', explode("\n", (string)file_get_contents($faults))));
};
/** A delete by the queue, with $isNew false one of the same run as the pass before. */
$delete = static function (int $nodeID, string $path, bool $isNew = true) use ($pdo): array {
    $row = $pdo->query("SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = $nodeID")->fetch(\PDO::FETCH_ASSOC);
    $binNeeds = [];
    if ($isNew) {
        StoreUser::clear();
    }
    return FileDeleter::deleteOnNode('Image', $path, (int)$row['ngmGroupID'], (object)[
        'id' => $nodeID, 'name' => $row['ngmMemberName'], 'ip' => $row['ngmHostname'], 'user' => $row['ngmUser'],
        'pass' => $row['ngmPass'], 'ftppath' => $row['ngmFTPPath'], 'snapinpath' => $row['ngmSnapinPath'],
        'sshport' => $row['ngmSshPort']
    ], $binNeeds);
};
/** An image of node 2 in the inner store. */
$image = static function () use ($disk, $addImage): void {
    mkdir("$disk/nas/images/win");
    file_put_contents("$disk/nas/images/win/d1p1.img", 'data');
    $addImage(5, 'win', 2);
};

return [
    'pdo' => $pdo, 'work' => $work, 'port' => $port, 'user' => $user, 't' => $t, 'closed' => $closed, 'faults' => $faults,
    'disk' => $disk, 'mark' => $mark, 'text' => $text, 'copied' => $copied, 'addNode' => $addNode, 'addPool' => $addPool,
    'addImage' => $addImage, 'setNode' => $setNode, 'reset' => $reset, 'records' => $records, 'record' => $record,
    'copy' => $copy, 'isClean' => $isClean, 'pass' => $pass, 'service' => $service, 'logged' => $logged,
    'delete' => $delete, 'image' => $image
];
