<?php
/**
 * Keep storage-node image roots in the shared resolver or the temporary
 * consumer inventory. Shrink the budgets as a unit converts its callers.
 *
 * PHP version 7.4+
 */

$web = ($argv[1] ?? dirname(__DIR__)) . '/packages/web/';
$allow = [
    // Image-less menu roots remain legacy. The imaging handoffs move in unit 1.
    'src/Boot/BootMenuBase.php' => ['path' => 2],
    'src/Boot/IpxeBootMenu.php' => ['path' => 2],
    'src/Boot/UbootBootMenu.php' => ['path' => 1],
    'src/TaskHandling/TaskQueue.php' => ['ftppath' => 7], // Unit 1 capture and checkout.
    'src/Service/MulticastManager.php' => ['path' => 1], // Unit 2 sender listing.
    'src/Net/UploadToken.php' => ['ftppath' => 2, 'path' => 1], // Unit 3 staging and alias check.
    'src/Util/ImagingEngine.php' => ['ftppath' => 1, 'path' => 1], // Unit 3 WIM capture.
    'src/Items/StorageNode.php' => ['ftppath' => 1, 'path' => 2], // Node-wide file/status listing.
    'src/Util/FosScriptImport.php' => ['path' => 1], // Image-less legacy FOS scripts.
    'src/Pages/ImageManagement.php' => ['path' => 2], // Legacy path prefixes until Phase 5.
    'src/Items/SyncPath.php' => ['ftppath' => 1], // Phase 4 sync placement.
    'src/Service/FOGItemScanner.php' => ['ftppath' => 1], // Phase 4 sizing.
    'src/Service/FileDeleter.php' => ['ftppath' => 1], // Phase 4 file deletion.
    'src/Service/ImagePull.php' => ['ftppath' => 4], // Phase 4 replication.
    'src/Service/ImageSize.php' => ['ftppath' => 1], // Phase 4 sizing.
    'src/Service/ImageVerify.php' => ['ftppath' => 7], // Phase 4 verification and archives.
];

$failures = [];
$seen = [];
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    $relative = substr($path, strlen($web));
    if ('php' !== $file->getExtension()
        || 0 === strpos($relative, 'vendor/')
        || 0 === strpos($relative, 'lib/plugins/')
        || 'src/Util/StoragePaths.php' === $relative
    ) {
        continue;
    }

    $source = '';
    foreach (token_get_all((string)file_get_contents($path)) as $token) {
        if (is_string($token)) {
            $source .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
            // Only literal path fields matter. Mask other strings and inline HTML.
            if (T_CONSTANT_ENCAPSED_STRING === $token[0]) {
                $field = strtolower(substr($token[1], 1, -1));
                $source .= in_array($field, ['path', 'ftppath'], true) ? "'$field'" : "''";
            } elseif (!in_array($token[0], [T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE], true)) {
                $source .= $token[1];
            }
        }
    }
    $receiver = 'src/Items/StorageNode.php' === $relative
        ? '(?:[a-z0-9_]*(?:node|master)[a-z0-9_]*|sn|this)'
        : '(?:[a-z0-9_]*(?:node|master)[a-z0-9_]*|sn)';
    preg_match_all(
        "~(?:\\$|->)$receiver\\??->(?:get\\('((?:ftp)?path)'\\)|((?:ftp)?path)(?![a-z0-9_(]))~i",
        $source,
        $matches,
        PREG_SET_ORDER
    );
    $counts = [];
    foreach ($matches as $match) {
        $field = strtolower($match[1] ?: $match[2]);
        $counts[$field] = ($counts[$field] ?? 0) + 1;
    }
    if ($counts) {
        $seen[$relative] = $counts;
    }
}

foreach (array_unique(array_merge(array_keys($allow), array_keys($seen))) as $file) {
    foreach (['path', 'ftppath'] as $field) {
        $count = $seen[$file][$field] ?? 0;
        $budget = $allow[$file][$field] ?? 0;
        if ($count !== $budget) {
            $failures[] = "$file has $count direct reads of $field, expected $budget. Resolve the image or update the allowlist when converting a consumer.";
        }
    }
}
if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Storage-node image path source gate passed.\n";
