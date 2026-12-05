<?php
/**
 * Builds or sweeps the chunk index of one storage node (#2487).
 *
 * FOGImageVerify starts this script through setpriv, as the storage account
 * (STORAGE_FTP_USERNAME), never as root:
 *
 *   php chunk-index.php <class file> <ftppath> index <image path> <file>...
 *   php chunk-index.php <class file> <ftppath> sweep
 *
 * <class file> is the absolute path of the installed ImageChunker.php, which
 * the root daemon resolved from its own autoloader. This script requires
 * that one file and nothing else: it boots no FOG, opens no database and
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
if ('sweep' === $command && 4 === count($args)) {
    $chunker->sweep();
} elseif ('index' === $command && count($args) > 5) {
    foreach (array_slice($args, 5) as $file) {
        $chunker->indexFile((string)$args[4], (string)$file);
    }
} else {
    fwrite(
        STDERR,
        'Usage: chunk-index.php <class file> <ftppath>'
        . " index <image path> <file>... | sweep\n"
    );
    exit(2);
}
exit($chunker->errorCount() > 0 ? 1 : 0);
