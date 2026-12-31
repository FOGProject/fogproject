<?php
/**
 * The import of the FOS scripts from a share into the script store.
 *
 * PHP version 7.4+
 *
 * @category FosScriptImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Db\PDODB;
use FOG\Items\StorageGroup;
use FOG\Managers\StorageScriptRevisionManager;
use FOG\Router\Route;

/**
 * Copies the scripts FOS runs today from a group's master node into the
 * script store, once, at the upgrade (maintenance/import_fos_scripts.php),
 * and again for one group when an admin asks (the editor).
 *
 * This is the only code that reads a share. It takes the copy FOS runs
 * today: post-init from <path>/postinitscripts/ when that folder holds a
 * regular fog.postinit, else <path>/dev/postinitscripts/, and post-download
 * from <path>/postdownloadscripts/, under the node's NFS path, over SFTP
 * as the storage account. It uses lstat() before each read. It skips a
 * symlink, a device, a FIFO, a socket, a name that fails the path grammar
 * and a file over 16 MiB, and counts each skip. It never changes the share.
 *
 * Each group is written into a temporary folder in the store and renamed
 * into place, so a failure leaves no folder of that group. A failed group is
 * listed in .import-pending and stays not imported until its import
 * succeeds (fail closed). The file under a tree over 1000 files or 64 MiB
 * fails the group too.
 *
 * The network and the database go through $io, so a test needs neither. A
 * read that failed throws a \RuntimeException:
 *
 *  - groups(): int[], every storage group id;
 *  - effective(int, string): int, FosScriptStore::effectiveGroup();
 *  - connect(int): array [ssh, nfs path, label], throws on failure. The ssh
 *    object has listDir(), sftp_lstat() and readFile() (FOGSSH);
 *  - close(ssh): void;
 *  - newestHash(string, string, int): ?string, the newest revision hash;
 *  - now(): int.
 *
 * @category FosScriptImport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class FosScriptImport
{
    /**
     * The mode bits of the entry types the import skips by name.
     *
     * @var array
     */
    private const KINDS = [
        0120000 => 'symlink',
        0010000 => 'FIFO',
        0020000 => 'character device',
        0060000 => 'block device',
        0140000 => 'socket',
    ];
    /**
     * Imports every group that needs it, once.
     *
     * Does nothing when the store has the .import-done marker. A group that
     * already has a folder in the store is left alone. The marker is written
     * when the run ends, whatever the groups' results. When the list of the
     * groups could not be read, nothing runs and no marker is written.
     *
     * @param array $io The seams.
     *
     * @return array ran (bool), lines (string[]), failed (int[]), imported (int[])
     */
    public static function run(array $io = []): array
    {
        $io += self::_defaultIo();
        $root = FosScriptStore::root();
        $st = @lstat($root);
        if (false === $st || ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)) {
            return [
                'ran' => false,
                'lines' => ['The script store ' . $root . ' does not exist.'],
                'failed' => [],
                'imported' => [],
            ];
        }
        if (false !== @lstat($root . '/' . FosScriptStore::DONE)) {
            return ['ran' => false, 'lines' => [], 'failed' => [], 'imported' => []];
        }
        $lines = [];
        $failed = [];
        $imported = [];
        try {
            $groups = array_values(array_unique(array_map('intval', $io['groups']())));
        } catch (\RuntimeException $e) {
            // Not "no groups": the marker would end the import for good, and
            // the installer would then make an empty folder for each group.
            return [
                'ran' => false,
                'lines' => [
                    'The storage groups could not be read from the database. '
                    . 'Nothing was imported. Run the installer again.'
                ],
                'failed' => [],
                'imported' => [],
            ];
        }
        sort($groups);
        foreach ($groups as $gid) {
            if ($gid < 1 || null !== ScriptTree::lstatChain($root, [(string)$gid])) {
                continue;
            }
            $trees = self::_ownTrees($gid, $io);
            if (null !== $trees && count($trees) < 1) {
                continue;
            }
            $one = self::_importGroup($gid, $trees, $io);
            $lines = array_merge($lines, $one['lines']);
            if ($one['ok']) {
                $imported[] = $gid;
            } else {
                $failed[] = $gid;
            }
        }
        if (count($failed) > 0) {
            FosScriptStore::setPending(
                array_merge(FosScriptStore::pending(), $failed)
            );
        }
        $lines[] = sprintf(
            'FOS scripts import: %d group(s) imported, %d group(s) not imported.',
            count($imported),
            count($failed)
        );
        self::_report($root, $lines, (int)$io['now']());
        @file_put_contents($root . '/' . FosScriptStore::DONE, date('c', (int)$io['now']()) . "\n");
        return [
            'ran' => true,
            'lines' => $lines,
            'failed' => $failed,
            'imported' => $imported,
        ];
    }
    /**
     * Imports one group that is not in the store, for the editor button.
     *
     * Removes the group from .import-pending on success.
     *
     * @param int   $gid The group.
     * @param array $io  The seams.
     *
     * @return array ok (bool), reason (string), lines (string[])
     */
    public static function importOne(int $gid, array $io = []): array
    {
        $io += self::_defaultIo();
        $root = FosScriptStore::root();
        if ($gid < 1 || null !== ScriptTree::lstatChain($root, [(string)$gid])) {
            return [
                'ok' => false,
                'reason' => 'the group already has folders in the script store',
                'lines' => [],
            ];
        }
        $one = self::_importGroup($gid, self::_ownTrees($gid, $io), $io);
        if ($one['ok']) {
            FosScriptStore::setPending(
                array_diff(FosScriptStore::pending(), [$gid])
            );
        } else {
            FosScriptStore::setPending(
                array_merge(FosScriptStore::pending(), [$gid])
            );
        }
        self::_report($root, $one['lines'], (int)$io['now']());
        return $one;
    }
    /**
     * The seams, with the real database and the real SFTP connection.
     *
     * @return array
     */
    private static function _defaultIo(): array
    {
        return [
            'groups' => function (): array {
                return PDODB::readOrFail(static function (): array {
                    return (array)Route::getIds('storagegroup');
                });
            },
            'effective' => function (int $gid, string $tree): int {
                return FosScriptStore::effectiveGroup($gid, $tree);
            },
            'connect' => function (int $gid): array {
                [$node, $port] = PDODB::readOrFail(static function () use ($gid): array {
                    $node = (new StorageGroup($gid))->getMasterStorageNode();
                    return [$node, $node->sshPort()];
                });
                if (!$node->get('id') || !$node->get('isMaster')) {
                    throw new \RuntimeException('the group has no master node');
                }
                $ssh = $GLOBALS['FOGSSH'];
                $ssh->username = $node->get('user');
                $ssh->password = $node->get('pass');
                $ssh->host = $node->get('ip');
                if (!$ssh->connect('', $port)) {
                    throw new \RuntimeException(
                        'the SSH connection to ' . $node->get('ip') . ' failed'
                    );
                }
                $ssh->sftp();
                return [
                    $ssh,
                    '/' . trim((string)$node->get('path'), '/'),
                    (string)$node->get('name'),
                ];
            },
            'close' => function ($ssh): void {
                $ssh->disconnect();
            },
            'newestHash' => function (string $root, string $name, int $gid): ?string {
                $rows = PDODB::readOrFail(static function () use ($root, $name, $gid): array {
                    return (new StorageScriptRevisionManager())->history($root, $name, $gid);
                });
                return isset($rows[0]) ? (string)$rows[0]['ssrHash'] : null;
            },
            'now' => function (): int {
                return time();
            },
        ];
    }
    /**
     * The trees of a group that the group's own set serves.
     *
     * @param int   $gid The group.
     * @param array $io  The seams.
     *
     * @return string[]|null Null when that could not be read.
     */
    private static function _ownTrees(int $gid, array $io): ?array
    {
        $own = [];
        try {
            foreach (array_keys(FosScriptStore::TREES) as $tree) {
                if ((int)$io['effective']($gid, $tree) === $gid) {
                    $own[] = $tree;
                }
            }
        } catch (\RuntimeException $e) {
            return null;
        }
        return $own;
    }
    /**
     * Imports one group into a temporary folder, then renames it into place.
     *
     * @param int           $gid   The group.
     * @param string[]|null $trees The trees the group's own set serves. Null
     *                             fails the import: they could not be read.
     * @param array         $io    The seams.
     *
     * @return array ok (bool), reason (string), lines (string[])
     */
    private static function _importGroup(int $gid, ?array $trees, array $io): array
    {
        $root = FosScriptStore::root();
        $lines = [];
        $tmp = $root . '/.import-' . $gid . '-' . bin2hex(random_bytes(6));
        $ssh = null;
        try {
            if (null === $trees) {
                throw new \RuntimeException('the Storage Sync item of the scripts could not be read');
            }
            [$ssh, $nfs, $label] = $io['connect']($gid);
            if (!@mkdir($tmp, FosScriptStore::DIR_MODE) && !is_dir($tmp)) {
                throw new \RuntimeException('the temporary folder could not be created');
            }
            @chmod($tmp, FosScriptStore::DIR_MODE);
            foreach (array_keys(FosScriptStore::TREES) as $tree) {
                if (!@mkdir($tmp . '/' . $tree, FosScriptStore::DIR_MODE)) {
                    throw new \RuntimeException('a temporary folder could not be created');
                }
                @chmod($tmp . '/' . $tree, FosScriptStore::DIR_MODE);
            }
            foreach ($trees as $tree) {
                $lines = array_merge(
                    $lines,
                    self::_importTree($gid, $tree, $ssh, $nfs, $label, $tmp, $io)
                );
            }
            if (!@rename($tmp, $root . '/' . $gid)) {
                throw new \RuntimeException('the folder could not be moved into place');
            }
        } catch (\Throwable $e) {
            self::_rmTree($tmp);
            $reason = rtrim($e->getMessage(), '.');
            // The lines of a tree that did copy would mislead: nothing of
            // this group was imported.
            $lines = [];
            $lines[] = sprintf(
                'Group %d was not imported: %s. The share was not changed. '
                . 'Its scripts stay unavailable until the import succeeds. '
                . 'To retry, open Post-download Scripts in the web UI and use '
                . '"Import from the master node" for this group.',
                $gid,
                $reason
            );
            return ['ok' => false, 'reason' => $reason, 'lines' => $lines];
        } finally {
            if (null !== $ssh) {
                $io['close']($ssh);
            }
        }
        return ['ok' => true, 'reason' => '', 'lines' => $lines];
    }
    /**
     * Imports one tree of one group into the temporary folder.
     *
     * @param int    $gid   The group.
     * @param string $tree  postinit or postdownload.
     * @param mixed  $ssh   The SFTP object.
     * @param string $nfs   The node's NFS path.
     * @param string $label The node's name, for the report.
     * @param string $tmp   The temporary folder of the group.
     * @param array  $io    The seams.
     *
     * @throws \RuntimeException On a failure that fails the group.
     *
     * @return string[] The report lines.
     */
    private static function _importTree(
        int $gid,
        string $tree,
        $ssh,
        string $nfs,
        string $label,
        string $tmp,
        array $io
    ): array {
        $source = self::_source($tree, $ssh, $nfs);
        $dest = $tmp . '/' . $tree;
        $files = [];
        $skips = [];
        $total = 0;
        $sourceStat = self::_lstat($ssh, $source);
        $present = null !== $sourceStat;
        if ($present) {
            $type = $sourceStat['mode'] & ScriptTree::S_FMT;
            if (ScriptTree::S_DIR === $type) {
                self::_copy($ssh, $source, '', $dest, $files, $skips, $total);
            } else {
                // A link or a file where the folder belongs: never followed.
                self::_skip($skips, self::KINDS[$type] ?? 'file instead of a folder');
            }
        }
        $lines = [];
        if (!$present) {
            // The node has no folder for this tree: the starter script the
            // installer wrote into the share before the store.
            $entry = StorageScripts::ROOTS[$tree]['entry'];
            $text = FosScriptStore::starter($tree);
            self::_put($dest . '/' . $entry, $text);
            $files[] = [$entry, hash('sha256', $text)];
            $lines[] = sprintf(
                'Group %d %s: node %s has no %s folder; the starter script was created.',
                $gid,
                $tree,
                $label,
                $source
            );
        } else {
            $lines[] = sprintf(
                'Group %d %s: %d file(s) from %s on node %s.',
                $gid,
                $tree,
                count($files),
                $source,
                $label
            );
        }
        foreach ($files as [$path, $sha]) {
            $mark = '';
            if (false === strpos($path, '/')) {
                $newest = $io['newestHash']($tree, $path, $gid);
                if (null !== $newest && !hash_equals($newest, $sha)) {
                    $mark = '  changed outside the editor';
                }
            }
            $lines[] = sprintf('  %s  sha256 %s%s', $path, $sha, $mark);
        }
        if (count($skips) > 0) {
            ksort($skips);
            $parts = [];
            foreach ($skips as $kind => $n) {
                $parts[] = $n . ' ' . $kind;
            }
            $lines[] = '  not imported: ' . implode(', ', $parts);
        }
        return $lines;
    }
    /**
     * The folder on the node that FOS reads for a tree today.
     *
     * Post-init follows bin/fog in FOS: <path>/postinitscripts when it holds
     * a regular fog.postinit, else <path>/dev/postinitscripts.
     *
     * @param string $tree postinit or postdownload.
     * @param mixed  $ssh  The SFTP object.
     * @param string $nfs  The node's NFS path.
     *
     * @return string
     */
    private static function _source(string $tree, $ssh, string $nfs): string
    {
        if ('postdownload' === $tree) {
            return rtrim($nfs, '/') . '/postdownloadscripts';
        }
        $top = rtrim($nfs, '/') . '/postinitscripts';
        $st = self::_lstat($ssh, $top . '/fog.postinit');
        if (null !== $st && ScriptTree::S_REG === ($st['mode'] & ScriptTree::S_FMT)) {
            return $top;
        }
        return rtrim($nfs, '/') . '/dev/postinitscripts';
    }
    /**
     * The lstat() of a remote path, or null.
     *
     * @param mixed  $ssh  The SFTP object.
     * @param string $path The remote path.
     *
     * @return array|null
     */
    private static function _lstat($ssh, string $path): ?array
    {
        $st = @$ssh->sftp_lstat($path);
        return is_array($st) && isset($st['mode']) ? $st : null;
    }
    /**
     * Copies one remote folder into the temporary folder, with lstat() before
     * each read.
     *
     * @param mixed  $ssh   The SFTP object.
     * @param string $src   The remote folder.
     * @param string $rel   The path under the tree, '' at the top.
     * @param string $dest  The local folder of the tree.
     * @param array  $files The files copied: [path, sha256].
     * @param array  $skips The skipped entries, counted by kind.
     * @param int    $total The bytes copied so far.
     *
     * @throws \RuntimeException On a cap, a failed read or a failed write.
     *
     * @return void
     */
    private static function _copy(
        $ssh,
        string $src,
        string $rel,
        string $dest,
        array &$files,
        array &$skips,
        int &$total
    ): void {
        $names = $ssh->listDir($src);
        if (!is_array($names)) {
            throw new \RuntimeException('the folder ' . $src . ' could not be read');
        }
        sort($names);
        foreach ($names as $name) {
            $name = (string)$name;
            $remote = $src . '/' . $name;
            $relChild = '' === $rel ? $name : $rel . '/' . $name;
            $st = self::_lstat($ssh, $remote);
            $mode = null === $st ? 0 : ($st['mode'] & ScriptTree::S_FMT);
            if (null === $st) {
                self::_skip($skips, 'unreadable entry');
                continue;
            }
            if (isset(self::KINDS[$mode])) {
                self::_skip($skips, self::KINDS[$mode]);
                continue;
            }
            if (!ScriptTree::okName($name)) {
                self::_skip($skips, 'name with a control character');
                continue;
            }
            if (ScriptTree::S_DIR === $mode) {
                if (!@mkdir($dest . '/' . $relChild, FosScriptStore::DIR_MODE)) {
                    throw new \RuntimeException('a temporary folder could not be created');
                }
                @chmod($dest . '/' . $relChild, FosScriptStore::DIR_MODE);
                self::_copy($ssh, $remote, $relChild, $dest, $files, $skips, $total);
                continue;
            }
            if (ScriptTree::S_REG !== $mode) {
                self::_skip($skips, 'other entry');
                continue;
            }
            $size = (int)$st['size'];
            if ($size > ScriptTree::MAX_SIZE) {
                self::_skip(
                    $skips,
                    sprintf('file over %d MiB', ScriptTree::MAX_SIZE >> 20)
                );
                continue;
            }
            if (count($files) >= ScriptTree::MAX_FILES
                || $total + $size > ScriptTree::MAX_TOTAL
            ) {
                throw new \RuntimeException(
                    sprintf(
                        'the tree is over a cap (%d files, %d MiB in total)',
                        ScriptTree::MAX_FILES,
                        ScriptTree::MAX_TOTAL >> 20
                    )
                );
            }
            $bytes = (string)$ssh->readFile($remote, $size + 1);
            if (strlen($bytes) !== $size) {
                throw new \RuntimeException('the file ' . $remote . ' could not be read');
            }
            $sha = hash('sha256', $bytes);
            self::_put($dest . '/' . $relChild, $bytes);
            if (hash_file('sha256', $dest . '/' . $relChild) !== $sha) {
                throw new \RuntimeException('a file did not verify after it was written');
            }
            $total += $size;
            $files[] = [$relChild, $sha];
        }
    }
    /**
     * Counts one skipped entry.
     *
     * @param array  $skips The counts by kind.
     * @param string $kind  The kind.
     *
     * @return void
     */
    private static function _skip(array &$skips, string $kind): void
    {
        $skips[$kind] = ($skips[$kind] ?? 0) + 1;
    }
    /**
     * Writes one file into the temporary folder, mode 0640.
     *
     * @param string $file  The file.
     * @param string $bytes The content.
     *
     * @throws \RuntimeException On a failed write.
     *
     * @return void
     */
    private static function _put(string $file, string $bytes): void
    {
        if (strlen($bytes) !== @file_put_contents($file, $bytes)) {
            throw new \RuntimeException('a file could not be written to the script store');
        }
        @chmod($file, FosScriptStore::FILE_MODE);
    }
    /**
     * Writes the import report file of the store.
     *
     * @param string   $root  The store.
     * @param string[] $lines The report lines.
     * @param int      $now   The time.
     *
     * @return void
     */
    private static function _report(string $root, array $lines, int $now): void
    {
        $file = $root . '/IMPORT-REPORT-' . date('Ymd-His', $now) . '.txt';
        if (false !== @lstat($file)) {
            $file = $root . '/IMPORT-REPORT-' . date('Ymd-His', $now)
                . '-' . bin2hex(random_bytes(3)) . '.txt';
        }
        @file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX);
        @chmod($file, FosScriptStore::FILE_MODE);
    }
    /**
     * Removes a folder of the store without following a symlink.
     *
     * @param string $path The folder.
     *
     * @return void
     */
    private static function _rmTree(string $path): void
    {
        $st = @lstat($path);
        if (false === $st) {
            return;
        }
        if (ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)) {
            @unlink($path);
            return;
        }
        foreach ((array)@scandir($path) as $name) {
            if ('.' !== $name && '..' !== $name) {
                self::_rmTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
