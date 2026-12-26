<?php
/**
 * Keep the storage walker census and the NFSv4 alias exclusions together.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storage-pool-alias-walks');
$t = new FogChecks();
$root = dirname(__DIR__);
$sources = $root . '/packages/web/src/';
$walks = [
    'Base/FOGBase.php' => [2, ['getFilesize']],
    'Net/FOGFTP.php' => [6, ['_listFrom']],
    'Net/FOGSSH.php' => [6, ['scanFilesystem', '_deleteTree']],
    'Service/FOGService.php' => [5, ['syncLocalFiles', '_unreadableByAccount', 'replicateItems']],
    'Service/ImageSize.php' => [1, ['remoteSize', '_sumRemote']],
    'Util/ImageChunker.php' => [2, ['_sweepDir', '_relPath', '_realRoot']]
];
foreach ($walks as $file => [$expected, $methods]) {
    $path = $sources . $file;
    $code = '';
    foreach (token_get_all((string)file_get_contents($path)) as $token) {
        if (is_string($token)) {
            $code .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= $token[1];
        }
    }
    $entries = preg_match_all(
        '/\b(?:glob|scandir|opendir|readdir|listDir|rawlist|RecursiveDirectoryIterator|RecursiveIteratorIterator)\s*\(/',
        $code
    );
    $t->check("$file: account for any new directory walk before expanding this census", $expected === $entries);
    foreach ($methods as $method) {
        $body = FogTestHarness::liftMethod($path, $method);
        $t->check(
            "$file::$method skips the reserved pool alias paths",
            false !== strpos($body, 'isPoolAliasPath(') || false !== strpos($body, '::POOL_ALIAS_PREFIX')
        );
    }
}

$t->finish();
