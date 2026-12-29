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
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($scratch);
});
foreach (['legacy', 'extra', 'disabled', 'wrong-uuid', 'unmounted', 'remote', 'bin'] as $name) {
    mkdir($scratch . '/' . $name);
    file_put_contents($scratch . '/' . $name . '/image-' . $name, 'fixture');
}
mkdir($scratch . '/extra/dev');
symlink($scratch . '/legacy', $scratch . '/link');
file_put_contents($scratch . '/extra/.mntcheck', '');

// Model findmnt's node-local replies. The paths in this fixture all exist,
// including the path where no pool is mounted.
$bin = $scratch . '/bin/findmnt';
file_put_contents($bin, <<<'SH'
#!/bin/sh
case "$5" in
    */extra|*/disabled|*/link) printf '%s\n' abcd-1234 ;;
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
// Nodes whose own folder has a recorded filesystem, and is a symbolic link.
foreach ([5, 6, 7] as $node) {
    $insertNode->execute([$node, 'node-' . $node, $scratch . '/link', $scratch . '/link', '127.0.0.1', 0]);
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
    [28, 5, 'link', 'abcd-1234', 1],
    [29, 6, 'link', 'abcd-1234', 1],
    [30, 6, 'extra', 'abcd-1234', 1],
    [31, 7, 'link', 'abcd-1234', 0],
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
    'a node with only its own folder keeps the original protocol when the filesystem is recorded',
    [] === StoragePaths::imageListingRoots(5)
);
$linked = $listImages->invoke(null, 6);
$checks->check(
    'a symbolic link as the own folder of a node is available: ' . json_encode($linked),
    $linked === [
        'pools' => [29 => true, 30 => true],
        'files' => [$scratch . '/link/image-legacy', $scratch . '/extra/image-extra'],
    ]
);
$checks->check('a disabled own folder is not listed', [31 => null] === StoragePaths::imageListingRoots(7, true));
$answer = new \ReflectionMethod(StorageNode::class, 'imageNodeAnswer');
$checks->check(
    'the endpoint answers only a signed request with a valid ID of a node here',
    [403, null] === $answer->invoke(null, false, 1)
    && [400, null] === $answer->invoke(null, true, false)
    && [404, null] === $answer->invoke(null, true, 2)
    && [200, $listing] === $answer->invoke(null, true, 1)
);
// The server that asks. logFault() never creates its folder.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$logged = static function (): string {
    $text = '';
    foreach (glob(FOG_LOG_DIR . '/faults/*.log') ?: [] as $file) {
        $text .= file_get_contents($file);
        file_put_contents($file, '');
    }
    return $text;
};
$http = new class {
    public $answer = '';
    /** @var string[] */
    public $urls = [];
    public function isAvailable(): array
    {
        return [true];
    }
    public function process($url)
    {
        $this->urls[] = $url;
        return [$this->answer];
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $http);
$ask = static function (int $nodeID, string $answer) use ($http): array {
    $http->answer = $answer;
    $http->urls = [];
    $node = new StorageNode($nodeID);
    $node->set('online', true);
    $read = new \ReflectionMethod(StorageNode::class, '_getData');
    if (PHP_VERSION_ID < 80100) {
        $read->setAccessible(true);
    }
    return [$read->invoke($node, 'images'), substr((string)strstr(implode(' ', $http->urls), '?'), 0, 11)];
};
$checks->check(
    'a node with an additional pool is asked by its ID, and its files are the answer',
    [[$scratch . '/extra/image-extra'], '?imageNode='] === $ask(1, (string)json_encode([
        'pools' => [1 => true, 22 => true, 23 => false, 24 => true, 25 => true], 'files' => [$scratch . '/extra/image-extra', 7]
    ]))
);
$text = $logged();
$checks->check("a disabled pool is no fault ($text)", '' === $text);
$ask(1, (string)json_encode(['pools' => [1 => true, 22 => true, 23 => false, 24 => false], 'files' => []]));
$text = $logged();
$checks->check(
    "the log names the enabled pools that are off or not in the answer ($text)",
    false !== strpos($text, 'Storage node node-1 lists no images of its storage pools 24, 25:')
);
$checks->check(
    'an answer of an older node, and none, give no files',
    [[], '?imageNode='] === $ask(1, '"Invalid"') && [[], '?imageNode='] === $ask(1, '')
);
$text = $logged();
$checks->check(
    "each such answer is logged ($text)",
    2 === substr_count($text, 'Storage node node-1 did not list its images by storage pool.')
);
$own = $ask(5, (string)json_encode([$scratch . '/link/image-legacy']));
$checks->check(
    'a node with only its own folder is asked as before: ' . json_encode($own),
    [$scratch . '/link/image-legacy'] === $own[0] && 0 === strpos($own[1], '?path=')
);
$checks->check(
    'the client selects the managed listing without verifying a remote filesystem locally',
    [1 => null, 22 => null, 23 => null, 24 => null, 25 => null] === StoragePaths::imageListingRoots(1)
);
$checks->finish();
