<?php
/**
 * Builds or sweeps the chunk index of one storage node (#2487).
 *
 * FOGImageVerify starts this script through setpriv, as the storage account
 * (STORAGE_FTP_USERNAME), never as root:
 *
 *   php chunk-index.php <class file> <ftppath> index <image path> <file>...
 *   php chunk-index.php <class file> <ftppath> index-checked <image path> <file>...   (asks the service on fd 3)
 *   php chunk-index.php <class file> <ftppath> sweep
 *   php chunk-index.php <class file> <ftppath> archive-ingest <server dir> <FOG_UUID> <pending path> <image id> <generation>
 *   php chunk-index.php <class file> <ftppath> archive-sweep <server dir> <FOG_UUID> --keep <image id/generation>... --delete-pending <pending path>... [--delete-restore <restore id>...]
 *   php chunk-index.php <class file> <ftppath> archive-restore <server dir> <FOG_UUID> <image id> <generation> <restore id>   (expected list as JSON on stdin)
 *   php chunk-index.php <class file> <ftppath> archive-move-copy <server dir> <FOG_UUID> <image id> <generation> <destination> <filesystem UUID or empty string>   (recorded manifest on stdin)
 *   php chunk-index.php <class file> <ftppath> archive-place <server dir> <FOG_UUID> <restore id> <new path>
 *   php chunk-index.php <class file> <ftppath> archive-claim <server dir> <FOG_UUID>
 *   php chunk-index.php <class file> <ftppath> capture-drop <host MAC>   (see CaptureLeftovers)
 *
 * The archive modes are the archive tier (#2331, S2, S3): see ImageArchiveStore.
 * <server dir> is the per-server folder below .chunks ("fog-<ID>"); the
 * archive reads, writes and deletes nothing outside it. FOGImageVerify
 * checks the claim on the folder before it starts either mode; each mode
 * claims the folder again here, and the first one writes the owner file
 * (this machine's id).
 *
 * <class file> is the absolute path of the installed ImageChunker.php, which
 * the root daemon resolved from its own autoloader. This script requires
 * that one file, and for an archive mode ImageArchiveStore.php beside it, or
 * for capture-drop CaptureLeftovers.php, and nothing else: it boots no FOG, opens no database and
 * reads no FOG config (commons/config.class.php is the web account's, 0640,
 * and the storage account must never read it).
 *
 * With FOG_POOL_UUID in the environment, <ftppath> is in a storage pool. Every
 * mode is refused when the filesystem there has another UUID (#3999).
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
// Every mode stops when the service worker that started it is gone: the
// supervisor forks a new worker with an empty child slot, and this child
// must not run beside the next one. Each long loop checks at a safe point.
$startPpid = function_exists('posix_getppid') ? (int)posix_getppid() : 0;
// One text for both stops; the tests match on "the service is gone".
$goneMessage = "Chunk index stopped: the service is gone\n";
// A worker that died before this line leaves init or a subreaper as the
// parent, and the later checks would never see a change. The service names
// its pid in FOG_CHUNK_PARENT: another parent now means it is gone already.
// setpriv execs this script, so the parent is the worker itself.
$named = getenv('FOG_CHUNK_PARENT');
if (false !== $named && '' !== $named && (int)$named !== $startPpid) {
    fwrite(STDERR, $goneMessage);
    exit(1);
}
$chunker->stopWithParent($startPpid);
// The disk of a pool can go away after the service looked at it. Its empty
// mount point is a folder too, on another filesystem. The rule is that of
// StoragePaths::filesystemUuid(), which needs a FOG that this script does not
// load. No shell: the locale here is C, and escapeshellarg() can drop the
// letters of a path that are not ASCII.
$matchesPool = static function (string $root, string $poolUuid): bool {
    $find = @proc_open(
        ['findmnt', '-rn', '-o', 'UUID', '--target', $root],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $mounted = '';
    if (is_resource($find)) {
        $mounted = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($find);
    }
    // Mounts on top of each other give one line each, the hidden one first, and
    // an empty one for a mount with no UUID. Each line must be the asked disk,
    // as in FOGSSH::matchesCapturePool().
    $lines = array_unique(explode("\n", strtolower((string)preg_replace('/\n\z/', '', $mounted))));
    return '' !== $poolUuid && [strtolower($poolUuid)] === $lines;
};
$poolUuid = getenv('FOG_POOL_UUID');
if (false !== $poolUuid && !$matchesPool($root, $poolUuid)) {
    fwrite(STDERR, _('The filesystem of the storage pool is not the recorded one') . ': ' . $root . "\n");
    exit(1);
}
// The files that a failed capture left. The service read the tasks just before
// it started this process; what is on the disk is judged again here.
if ('capture-drop' === $command && 5 === count($args)) {
    $leftoversFile = dirname($classFile) . '/CaptureLeftovers.php';
    if (is_link($leftoversFile) || !is_file($leftoversFile)) {
        fwrite(STDERR, 'Chunk index class file refused: ' . $leftoversFile . "\n");
        exit(2);
    }
    require $leftoversFile;
    $why = \FOG\Util\CaptureLeftovers::drop($root, (string)$args[4], [$chunker, 'parentGone']);
    if ('' !== $why) {
        fwrite(STDERR, $why . "\n");
        exit(1);
    }
    exit(0);
}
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
    $archive = new \FOG\Util\ImageArchiveStore($root, (string)($args[4] ?? ''));
    $archive->stopWithParent($startPpid);
}
// archive-sweep's lists: --keep <imageID/gen>... --delete-pending <path>...
$keepAt = array_search('--keep', $args, true);
$pendingAt = array_search('--delete-pending', $args, true);
$restoreAt = array_search('--delete-restore', $args, true);
if ('sweep' === $command && 4 === count($args)) {
    $chunker->sweep();
} elseif (in_array($command, ['index', 'index-checked'], true) && count($args) > 5) {
    $guard = 'index-checked' === $command ? @fopen('php://fd/3', 'r+') : null;
    if (false === $guard) {
        exit(1);
    }
    $current = true;
    // '?' before a read, '!' before the index is put in place.
    $ask = static function (string $question) use ($guard, $chunker, &$current): bool {
        $current = false;
        if (1 !== fwrite($guard, $question)) {
            return false;
        }
        // The service can hash another image for hours before it answers. This
        // child also holds the service's end of the socket, so a service that
        // died is no end of file here: parentGone() sees it.
        do {
            if ($chunker->parentGone()) {
                return false;
            }
            $read = [$guard];
            $none = null;
        } while (1 !== @stream_select($read, $none, $none, 1));
        $current = '+' === fread($guard, 1);
        return $current;
    };
    $isCurrent = null === $guard ? null : static function () use ($ask): bool {
        return $ask('!');
    };
    foreach (array_slice($args, 5) as $file) {
        if ($chunker->parentGone()) {
            fwrite(STDERR, $goneMessage);
            exit(1);
        }
        if (null !== $guard && !$ask('?')) {
            exit(1);
        }
        $chunker->indexFile((string)$args[4], (string)$file, $isCurrent);
        if (!$current) {
            exit(1);
        }
    }
} elseif (null !== $archive
    && in_array($command, ['archive-move-copy', 'archive-move-verify', 'archive-move-retire', 'archive-move-discard'], true)
    && 10 === count($args)
    && ctype_digit((string)$args[6])
    && ctype_digit((string)$args[7])
) {
    $targetRoot = (string)$args[8];
    $targetUuid = (string)$args[9];
    if (realpath($root) !== $root || realpath($targetRoot) !== $targetRoot
        || !is_file($root . '/.mntcheck') || !is_file($targetRoot . '/.mntcheck')
        || ('' !== $targetUuid && !$matchesPool($targetRoot, $targetUuid))
    ) {
        fwrite(STDERR, _('The filesystem of the storage pool is not the recorded one') . "\n");
        exit(1);
    }
    try {
        $limit = \FOG\Util\ImageArchiveStore::RESTORE_MAX;
        $payload = (string)stream_get_contents(STDIN, $limit + 1);
        $expected = strlen($payload) <= $limit ? json_decode($payload, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($expected)) {
            throw new \RuntimeException(_('Nothing to check against'));
        }
        $target = new \FOG\Util\ImageArchiveStore($targetRoot, (string)$args[4]);
        $target->stopWithParent($startPpid);
        $machine = \FOG\Util\ImageArchiveStore::localMachineId();
        $hostname = (string)gethostname();
        if (!$archive->claim((string)$args[5], $machine, $hostname)
            || !$target->claim((string)$args[5], $machine, $hostname)
        ) {
            exit(1);
        }
        $image = (int)$args[6];
        $generation = (int)$args[7];
        if ('archive-move-copy' === $command) {
            $archive->copyGeneration($image, $generation, $expected, $target);
        } elseif ('archive-move-verify' === $command) {
            $roots = \FOG\Util\ImageArchiveStore::assertDistinctMoveRoots($root, $targetRoot);
            $target->verifyMovedGeneration($image, $generation, $expected);
            if ($roots !== \FOG\Util\ImageArchiveStore::assertDistinctMoveRoots($root, $targetRoot)) {
                throw new \RuntimeException(_('A storage pool changed during the move.'));
            }
        } elseif ('archive-move-retire' === $command) {
            if (!$target->sweepMovedGeneration($image, $generation, $expected, $archive)) {
                exit(1);
            }
        } elseif (!$archive->sweepMovedGeneration($image, $generation, $expected, $target)) {
            exit(1);
        }
    } catch (\RuntimeException | \JsonException $error) {
        fwrite(STDERR, addcslashes($error->getMessage(), "\x00..\x1f\x7f") . "\n");
        exit(1);
    }
} elseif (null !== $archive
    && 'archive-ingest' === $command
    && 9 === count($args)
    && ctype_digit((string)$args[7])
    && ctype_digit((string)$args[8])
) {
    // The owner file first: the first archive work on a folder claims it,
    // and a folder another machine claimed is not touched. A refused path
    // goes straight to ingest(), which says so and writes nothing.
    if (!\FOG\Util\ImageArchiveStore::validPending((string)$args[4], (string)$args[6])
        || $archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())
    ) {
        $archive->ingest((string)$args[6], (int)$args[7], (int)$args[8]);
    }
} elseif (null !== $archive
    && 'archive-sweep' === $command
    && 6 === $keepAt
    && is_int($pendingAt)
    && $pendingAt > $keepAt
) {
    // A sweep claims the folder too: it deletes chunks, so it must be the
    // one machine that owns it. Another machine's folder is left alone.
    if ($archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())) {
        // --delete-restore <irID>... (S3) follows the pending list.
        $listEnd = is_int($restoreAt) && $restoreAt > $pendingAt ? $restoreAt : count($args);
        $archive->sweep(
            array_map('strval', array_slice($args, 7, $pendingAt - 7)),
            array_map('strval', array_slice($args, $pendingAt + 1, $listEnd - $pendingAt - 1)),
            is_int($restoreAt) && $restoreAt > $pendingAt
                ? array_map('strval', array_slice($args, $restoreAt + 1))
                : []
        );
    }
} elseif (null !== $archive
    && in_array($command, ['archive-restore', 'archive-deploy-prepare'], true)
    && (9 === count($args) || ('archive-restore' === $command && 10 === count($args)
        && ctype_digit((string)$args[9]) && (int)$args[9] > 0))
    && ctype_digit((string)$args[6])
    && ctype_digit((string)$args[7])
    && ctype_digit((string)$args[8])
) {
    // The expected list is JSON on stdin: [{"path", "size", "sha256"}].
    // size is null when the list comes from the ingest's .done, which holds
    // no sizes. This child opens no database.
    if ($archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())) {
        $list = json_decode((string)stream_get_contents(STDIN, \FOG\Util\ImageArchiveStore::RESTORE_MAX + 1), true);
        $expected = [];
        $valid = is_array($list) && count($list) > 0;
        foreach ($valid ? $list : [] as $entry) {
            if (!is_array($entry)
                || !is_string($entry['path'] ?? null)
                || '' === $entry['path']
                || isset($expected[$entry['path']])
                || !(null === ($entry['size'] ?? null) || (is_int($entry['size']) && $entry['size'] >= 0))
                || 1 !== preg_match('/^[0-9a-f]{64}$/D', (string)($entry['sha256'] ?? ''))
            ) {
                $valid = false;
                break;
            }
            $expected[$entry['path']] = ['size' => $entry['size'] ?? null, 'sha256' => (string)$entry['sha256']];
        }
        if (!$valid) {
            fwrite(
                STDERR,
                'archive-restore' === $command
                    ? "Archive restore refused the expected list\n"
                    : "Archive deployment refused the expected list\n"
            );
            exit(1);
        }
        if ('archive-restore' === $command) {
            $archive->restore(
                (int)$args[6],
                (int)$args[7],
                (int)$args[8],
                $expected,
                isset($args[9]) ? (int)$args[9] : null
            );
        } else {
            if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')
                || !pcntl_signal(SIGTERM, [$archive, 'stopDeployment'])
            ) {
                fwrite(STDERR, "Archive deployment preparation cannot handle cancellation\n");
                exit(1);
            }
            pcntl_async_signals(true);
            $archive->prepareDeployment((int)$args[6], (int)$args[7], (int)$args[8], $expected);
        }
    }
} elseif (null !== $archive
    && 'archive-deploy-drop' === $command
    && 7 === count($args)
    && ctype_digit((string)$args[6])
    && (int)$args[6] > 0
) {
    if (!$archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())
        || !$archive->dropDeployment((int)$args[6])
    ) {
        exit(1);
    }
} elseif (null !== $archive
    && 'archive-place' === $command
    && (8 === count($args) || (9 === count($args) && ctype_digit((string)$args[8]) && (int)$args[8] > 0))
    && ctype_digit((string)$args[6])
) {
    if ($archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())) {
        $archive->place((int)$args[6], (string)$args[7], isset($args[8]) ? (int)$args[8] : null);
    }
} elseif (null !== $archive
    && 'archive-claim' === $command
    && 6 === count($args)
) {
    // #2857: the node service claims the folder ahead of any capture. Only
    // a claim that wrote the owner file (or found this machine's) is an
    // exit 0; claim() logged the reason when it did not.
    if (!$archive->claim((string)$args[5], \FOG\Util\ImageArchiveStore::localMachineId(), (string)gethostname())) {
        exit(1);
    }
} else {
    fwrite(
        STDERR,
        'Usage: chunk-index.php <class file> <ftppath>'
        . ' index <image path> <file>... | sweep'
        . ' | archive-ingest <server dir> <FOG_UUID> <pending path> <image id> <generation>'
        . ' | archive-sweep <server dir> <FOG_UUID> --keep <image id/generation>... --delete-pending <pending path>... [--delete-restore <restore id>...]'
        . ' | archive-restore <server dir> <FOG_UUID> <image id> <generation> <restore id>'
        . ' | archive-move-copy <server dir> <FOG_UUID> <image id> <generation> <destination> <filesystem UUID or empty string>'
        . ' | archive-deploy-prepare <server dir> <FOG_UUID> <image id> <generation> <source id>'
        . ' | archive-deploy-drop <server dir> <FOG_UUID> <source id>'
        . ' | archive-place <server dir> <FOG_UUID> <restore id> <new path>'
        . ' | archive-claim <server dir> <FOG_UUID>'
        . " | capture-drop <host MAC>\n"
    );
    exit(2);
}
exit($chunker->errorCount() + (null === $archive ? 0 : $archive->errorCount()) > 0 ? 1 : 0);
