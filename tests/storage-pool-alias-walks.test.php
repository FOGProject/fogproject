<?php
/**
 * Keep the storage walker census and the NFSv4 alias exclusions together.
 *
 * An alias is a whole storage pool, mounted a second time below the image
 * store. Code that walks the store from the top must skip it. So every file
 * that lists a folder is in one of the two lists here: it skips the aliases, or
 * a line says why it never starts at the top of the store. A new walk changes a
 * count, and a new file is in no list. Decide which list it belongs to.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storage-pool-alias-walks');
$t = new FogChecks();
$root = dirname(__DIR__);
// These walk the store: file => [listings, methods that skip the aliases].
$walks = [
    'packages/web/src/Base/FOGBase.php' => [2, ['getFilesize']],
    'packages/web/src/Net/FOGFTP.php' => [6, ['_listFrom']],
    'packages/web/src/Net/FOGSSH.php' => [6, ['scanFilesystem', '_deleteTree']],
    'packages/web/src/Service/FOGService.php' => [6, ['syncLocalFiles', '_unreadableByAccount', 'replicateItems']],
    'packages/web/src/Service/ImageSize.php' => [1, ['remoteSize', '_sumRemote']],
    'packages/web/src/Util/ImageChunker.php' => [2, ['_sweepDir', '_relPath', '_realRoot']],
    'utils/FOGBackup/FOGBackup.sh' => [5, []]
];
// These do not: file => [listings, why].
$allowed = [
    'packages/service/FOGSyncReplicator/imagepull.php' => [8, 'one image folder, .fog-pull and the snapin folder'],
    'packages/service/lib/service_lib.php' => [1, 'the code folder of the root services'],
    'packages/web/src/Agent/SoftwareCache.php' => [1, 'the software cache'],
    'packages/web/src/Base/FOGPage.php' => [3, 'the boot folder, its kept copies and temporary uploads'],
    'packages/web/src/Boot/IpxeBootMenu.php' => [1, 'a GRUB command of a boot menu'],
    'packages/web/src/Items/Image.php' => [1, 'one image folder'],
    'packages/web/src/Items/Plugin.php' => [9, 'the plugin folders'],
    'packages/web/src/Items/Schema.php' => [1, 'the schema steps'],
    'packages/web/src/Items/StorageNode.php' => [2, 'the names at the top only, and none with a dot goes on'],
    'packages/web/src/Net/ContentEndpoint.php' => [2, 'one upload staging folder, and /proc'],
    'packages/web/src/Net/FirmwareCache.php' => [5, 'the firmware cache'],
    'packages/web/src/Net/NodeSshHostKeys.php' => [1, '/etc/ssh'],
    'packages/web/src/Net/UploadToken.php' => [1, 'one upload staging folder'],
    'packages/web/src/Pages/KernelManagement.php' => [1, 'the boot folder'],
    'packages/web/src/Router/RouteSystem.php' => [1, 'the network interfaces'],
    'packages/web/src/Service/BootFileProbe.php' => [1, 'a private CA folder'],
    'packages/web/src/Service/FileDeleter.php' => [2, 'names only, for the kept copies of one image'],
    'packages/web/src/Service/ImageVerify.php' => [5, 'one image folder'],
    'packages/web/src/Service/MulticastTask.php' => [9, 'one image folder'],
    'packages/web/src/Service/NetworkServiceRunner.php' => [2, 'the network service configuration'],
    'packages/web/src/Service/PluginRunner.php' => [1, 'the plugin tasks'],
    'packages/web/src/Service/ReplicaFileHash.php' => [6, 'the hash queue'],
    'packages/web/src/TaskHandling/TaskQueue.php' => [4, 'one image folder, the names beside it, and the two upload folders of one PC'],
    'packages/web/src/Util/CaptureLeftovers.php' => [2, 'the names in the upload staging folder, and one folder there'],
    'packages/web/src/Util/FosScriptImport.php' => [2, 'the FOS script folder'],
    'packages/web/src/Util/FosScriptStore.php' => [1, 'one group folder of the FOS script store'],
    'packages/web/src/Util/ImageArchiveStore.php' => [3, 'one image folder and .chunks'],
    'packages/web/src/Util/ImageEngineChange.php' => [2, 'one image folder, and the names beside it'],
    'packages/web/src/Util/ImageMoveFiles.php' => [2, 'one image folder, and the names in .chunks'],
    'packages/web/src/Util/ScriptTree.php' => [1, 'the FOS script folder'],
    'packages/web/src/Util/StoragePaths.php' => [1, '/dev/disk/by-uuid'],
    'packages/web/src/Util/StoragePools.php' => [5, 'the names in the upload staging folder, one folder there, a folder that is no pool yet, and the folder of this server in .chunks with its moves'],
    'packages/web/src/Util/StoreIdPass.php' => [1, 'the names at the top of an image store, for old probe files'],
    'packages/web/src/Util/StoreProof.php' => [3, 'the names in one image folder, for old probe files, as root and as the storage account, and one probe file by its name'],
    'packages/web/src/Util/StoreUser.php' => [1, 'one image folder, before its delete'],
    'packages/web/src/Util/StoredSecret.php' => [1, 'the plugin models'],
    'packages/web/src/Util/UpdateInformation.php' => [1, 'the boot folder'],
    'packages/web/src/Util/UpdateStatus.php' => [1, 'whether an update file is gone from its folder'],
    'packages/web/src/Util/WimImport.php' => [1, 'one image folder'],
    'utils/FOGUpdater/fogupdater.sh' => [1, 'the downloaded release'],
];
$phpListing = '/\b(?:glob|scandir|opendir|readdir|listDir|rawlist|(?:Recursive)?DirectoryIterator|FilesystemIterator'
    . '|GlobIterator|RecursiveIteratorIterator)\s*\(|(?<![>:$\w])dir\s*\('
    . '|[\'"](?:find|du|ls|lftp|rsync|cp|tar)(?=[\'" ])/';
$shellListing = '/(?:^|[|;&({`!]|\bif|\bthen|\bdo)[ \t]*(?:sudo )?(?:find|du|ls|lftp|rsync|cp|tar)[ \t]'
    . '|\b(?:chown|chmod|chgrp|restorecon) -\w*R|\bGet-ChildItem\b/m';

/**
 * The folder listings in a file, without its comments.
 *
 * @param string $path         The file.
 * @param string $phpListing   The pattern for PHP.
 * @param string $shellListing The pattern for the rest.
 *
 * @return int
 */
$count = static function (string $path) use ($phpListing, $shellListing): int {
    $text = (string)file_get_contents($path);
    if (1 !== preg_match('/\A(?:#![^\n]*\n)?<\?php/', $text)) {
        return (int)preg_match_all($shellListing, (string)preg_replace('/^[ \t]*#.*$/m', '', $text));
    }
    $code = '';
    foreach (token_get_all($text) as $token) {
        if (is_string($token)) {
            $code .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= $token[1];
        }
    }
    return (int)preg_match_all($phpListing, $code);
};

$found = [];
foreach (['packages/web/src', 'packages/service', 'utils'] as $tree) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator("$root/$tree", \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        $listings = $count($file->getPathname());
        if ($listings > 0) {
            $found[substr($file->getPathname(), strlen($root) + 1)] = $listings;
        }
    }
}
ksort($found);
$t->check('the scan reads the three trees', isset($found['utils/FOGBackup/FOGBackup.sh'], $found['packages/service/lib/service_lib.php']));
foreach ($found as $file => $listings) {
    $expected = $walks[$file][0] ?? $allowed[$file][0] ?? null;
    $t->check(
        "$file: $listings folder listings, and this census has " . ($expected ?? 'no line for it'),
        $expected === $listings
    );
}
foreach (array_diff_key($walks + $allowed, $found) as $file => $unused) {
    $t->check("$file: this census names it, and it lists no folder", false);
}
foreach ($walks as $file => [, $methods]) {
    foreach ($methods as $method) {
        $body = FogTestHarness::liftMethod("$root/$file", $method);
        $t->check(
            "$file::$method skips the reserved pool alias paths",
            false !== strpos($body, 'isPoolAliasPath(') || false !== strpos($body, '::POOL_ALIAS_PREFIX')
        );
    }
}

$t->finish();
