<?php
/**
 * Builds or sweeps the chunk index of one storage node (#2487).
 *
 * FOGImageVerify starts this script through setpriv, as the storage account
 * (STORAGE_FTP_USERNAME), never as root:
 *
 *   php chunk-index.php <class file> <ftppath> index <image path> <file>...
 *   php chunk-index.php <class file> <ftppath> sweep
 *   php chunk-index.php <class file> <ftppath> archive-ingest <pending path> <image id> <generation>
 *   php chunk-index.php <class file> <ftppath> archive-sweep --keep <image id/generation>... --delete-pending <pending path>...
 *
 * The archive modes are the archive tier (#2331, S2): see ImageArchiveStore.
 *
 * <class file> is the absolute path of the installed ImageChunker.php, which
 * the root daemon resolved from its own autoloader. This script requires
 * that one file, and for an archive mode ImageArchiveStore.php beside it,
 * and nothing else: it boots no FOG, opens no database and
 * reads no FOG config (commons/config.class.php is the web account's, 0640,
 * and the storage account must never read it).
 *
 * Every refusal and error is one line on stderr; FOGImageVerify logs each.
 * The exit status is 0 when there was none, non-zero otherwise.
 *
 * PHP version 7.4+
 *
 * @category ChunkIndex
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

$args = (array)($_SERVER['argv'] ?? []);
$classFile = (string)($args[1] ?? '');
$suffix = '/src/Util/ImageChunker.php';
// Only the class file, by its installed name, and not a link to one.
if ('/' !== substr($classFile, 0, 1)
    || $suffix !== substr($classFile, -strlen($suffix))
    || is_link($classFile)
    || !is_file($classFile)
) {
    fwrite(STDERR, 'Chunk index class file refused: ' . $classFile . "\n");
    exit(2);
}
require $classFile;
// A19: root never writes inside the image tree, which the storage account
// owns. This is the first statement after the require, before any write.
if (\FOG\Util\ImageChunker::isRoot(
    function_exists('posix_geteuid') ? posix_geteuid() : 0
)) {
    fwrite(STDERR, "Chunk index refuses to run as root\n");
    exit(1);
}
if (!\FOG\Util\ImageChunker::isSupported()) {
    fwrite(STDERR, _('Chunk index needs 64-bit PHP') . "\n");
    exit(1);
}
$root = (string)($args[2] ?? '');
$command = (string)($args[3] ?? '');
$chunker = new \FOG\Util\ImageChunker($root);
// The archive modes (#2331, S2) take the archive class from beside the
// class file, by its installed name, and not a link to one.
$archive = null;
if (0 === strpos($command, 'archive-')) {
    $archiveFile = dirname($classFile) . '/ImageArchiveStore.php';
    if (is_link($archiveFile) || !is_file($archiveFile)) {
        fwrite(STDERR, 'Chunk index class file refused: ' . $archiveFile . "\n");
        exit(2);
    }
    require $archiveFile;
    $archive = new \FOG\Util\ImageArchiveStore($root);
}
// archive-sweep's lists: --keep <imageID/gen>... --delete-pending <path>...
$keepAt = array_search('--keep', $args, true);
$pendingAt = array_search('--delete-pending', $args, true);
if ('sweep' === $command && 4 === count($args)) {
    $chunker->sweep();
} elseif ('index' === $command && count($args) > 5) {
    foreach (array_slice($args, 5) as $file) {
        $chunker->indexFile((string)$args[4], (string)$file);
    }
} elseif (null !== $archive
    && 'archive-ingest' === $command
    && 7 === count($args)
    && ctype_digit((string)$args[5])
    && ctype_digit((string)$args[6])
) {
    $archive->ingest((string)$args[4], (int)$args[5], (int)$args[6]);
} elseif (null !== $archive
    && 'archive-sweep' === $command
    && 4 === $keepAt
    && is_int($pendingAt)
    && $pendingAt > $keepAt
) {
    $archive->sweep(
        array_map('strval', array_slice($args, 5, $pendingAt - 5)),
        array_map('strval', array_slice($args, $pendingAt + 1))
    );
} else {
    fwrite(
        STDERR,
        'Usage: chunk-index.php <class file> <ftppath>'
        . ' index <image path> <file>... | sweep'
        . ' | archive-ingest <pending path> <image id> <generation>'
        . " | archive-sweep --keep <image id/generation>... --delete-pending <pending path>...\n"
    );
    exit(2);
}
exit($chunker->errorCount() + (null === $archive ? 0 : $archive->errorCount()) > 0 ? 1 : 0);
