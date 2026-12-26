<?php
/**
 * Pool availability for the native storage-node image listing (#3128).
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node pool listing: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\StorageNode;
use FOG\Util\StoragePaths;

$db = efdBoot('pool_listing');
$checks = new FogChecks();
$scratch = sys_get_temp_dir() . '/fog-pool-listing-' . getmypid() . '-' . bin2hex(random_bytes(5));
mkdir($scratch, 0700);
$scratch = realpath($scratch);
register_shutdown_function(static function () use ($scratch): void {
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($scratch, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($scratch);
});
foreach (['legacy', 'extra', 'disabled', 'wrong-uuid', 'unmounted', 'remote', 'bin'] as $name) {
    mkdir($scratch . '/' . $name);
    file_put_contents($scratch . '/' . $name . '/image-' . $name, 'fixture');
}
mkdir($scratch . '/extra/dev');
file_put_contents($scratch . '/extra/.mntcheck', '');

// Model findmnt's node-local replies. The paths in this fixture all exist,
// including the path where no pool is mounted.
$bin = $scratch . '/bin/findmnt';
file_put_contents($bin, <<<'SH'
#!/bin/sh
case "$5" in
    */extra|*/disabled) printf '%s\n' abcd-1234 ;;
    */wrong-uuid) printf '%s\n' abcd-9999 ;;
    *) exit 1 ;;
esac
SH
);
chmod($bin, 0755);
$path = getenv('PATH');
putenv('PATH=' . $scratch . '/bin:' . $path);
register_shutdown_function(static function () use ($path): void {
    putenv('PATH=' . $path);
});

$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
$insertNode = $db->prepare(
    'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath,'
    . " ngmHostname, ngmIsExternal, ngmUser, ngmPass, ngmWebroot) VALUES (?, ?, 1, ?, ?, ?, ?, 'test', 'fixture', 'fog')"
);
foreach ([[1, '127.0.0.1', 0], [2, '2001:db8::12', 0], [3, '127.0.0.1', 1], [4, '127.0.0.1', 0]] as [$node, $ip, $external]) {
    $insertNode->execute([$node, 'node-' . $node, $scratch . '/legacy', $scratch . '/legacy', $ip, $external]);
}
$pool = $db->prepare(
    'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpEnabled)'
    . ' VALUES (?, ?, ?, ?, ?, ?)'
);
foreach ([
    [1, 1, 'legacy', null, 1],
    [22, 1, 'extra', 'abcd-1234', 1],
    [23, 1, 'disabled', 'abcd-1234', 0],
    [24, 1, 'wrong-uuid', 'abcd-1234', 1],
    [25, 1, 'unmounted', 'abcd-1234', 1],
    [26, 2, 'remote', 'abcd-1234', 1],
    [27, 4, 'legacy', null, 1],
] as [$id, $node, $name, $uuid, $enabled]) {
    $root = $scratch . '/' . $name;
    $pool->execute([$id, $node, $root, $root, $uuid, $enabled]);
}

// Other test scripts define their own StorageNode. Invoke the method on the
// real class loaded by this database fixture.
$listImages = new \ReflectionMethod(StorageNode::class, 'verifiedImageListing');
$listing = $listImages->invoke(null, 1);
$checks->check(
    'only the legacy and UUID-verified enabled pools provide images: ' . json_encode($listing, JSON_INVALID_UTF8_SUBSTITUTE),
    $listing === [
        'pools' => [1 => true, 22 => true, 23 => false, 24 => false, 25 => false],
        'files' => [$scratch . '/legacy/image-legacy', $scratch . '/extra/image-extra'],
    ]
);
$checks->check(
    'a request cannot list a record belonging to another machine or an external node',
    null === $listImages->invoke(null, 2) && null === $listImages->invoke(null, 3)
);
$checks->check(
    'a legacy-only node still uses the original listing protocol',
    [] === StoragePaths::imageListingRoots(4) && [] === StoragePaths::imageListingRoots(3)
);
$checks->check(
    'the client selects the managed listing without verifying a remote filesystem locally',
    [1 => null, 22 => null, 23 => null, 24 => null, 25 => null] === StoragePaths::imageListingRoots(1)
);
$checks->finish();
