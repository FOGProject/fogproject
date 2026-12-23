<?php
/**
 * Hashing service for snapins
 *
 * PHP version 7.4+
 *
 * @category SnapinHash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Items\Snapin;

/**
 * Hashing service for snapins
 *
 * The walk lives in FOGItemScanner, shared with ImageSize. All that is here
 * is what genuinely differs: the table, and what to record about the file.
 *
 * The messages are literal _() calls rather than something the base builds
 * from a noun, and that is deliberate: gettext extracts msgids from the
 * source text, so _("Trying $noun hash for") would never translate and would
 * never appear in the .pot -- silently, forever.
 *
 * @category SnapinHash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinHash extends FOGItemScanner
{
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'SNAPINHASHSLEEPTIME';
    /**
     * Everything that differs from the other scanner.
     *
     * @return array
     */
    protected function descriptor()
    {
        return [
            'prefix' => 'SNAPINHASH',
            'log' => 'fogsnapinhash.log',
            'dev' => '/dev/tty6',
            'zzz' => 1800,
            'route' => 'snapin',
            'model' => 'Snapin',
            'nodePathField' => 'snapinpath',
            'itemFileField' => 'file',
            'msg' => [
                'disabled' => _(' * Snapin hash is globally disabled'),
                'starting' => _('Starting Snapin Hashing Service'),
                'finding' => _('Finding any snapins associated'),
                'none' => _('No snapins associated with this group as master'),
                'plural' => _('snapins'),
                'singular' => _('snapin'),
                'tail' => _('to update hash values as needed'),
                'trying' => _('Trying Snapin hash for'),
                'getting' => _('Getting snapin hash and size for')
            ]
        ];
    }
    /**
     * The snapins this group is the primary group of.
     *
     * @param int $groupID The storage group.
     *
     * @return int[]
     */
    protected function sourceItemIDs(int $groupID): array
    {
        return Snapin::primarySnapinIDs($groupID);
    }
    /**
     * Records the hash and size of the snapin file.
     *
     * @param object $item     The snapin row.
     * @param string $filepath The file.
     *
     * @return void
     */
    protected function updateItem($item, $filepath)
    {
        $hash = hash_file('sha512', $filepath);
        $size = self::getFilesize($filepath);
        self::outall(
            sprintf(
                ' | %s: %s',
                _('Hash'),
                $hash
            )
        );
        // A hash of a local file has no remote source: a later move to a
        // remote master reads the file once (#3259).
        self::getClass($this->modelClass(), $item->id)
            ->set('hash', $hash)
            ->set('size', $size)
            ->set('fileMtime', 0)
            ->set('fileSource', '')
            ->save();
    }
    /**
     * Snapins are also hashed on a master that is another machine.
     *
     * A sha512 reads the whole file over the network, so an unchanged file is
     * not read again; see needsRehash().
     *
     * @return bool
     */
    protected function scansRemoteMasters()
    {
        return true;
    }
    /**
     * Where a snapin file is on a remote master, as SFTP sees it.
     *
     * @param string $snapinpath The node's snapin directory.
     * @param string $file       The snapin's file column.
     *
     * @return string
     */
    public static function remotePath(string $snapinpath, string $file): string
    {
        return rtrim($snapinpath, '/') . '/' . basename($file);
    }
    /**
     * Must the remote file be read again.
     *
     * @param array  $stored The snapin's hash, size, fileMtime, fileSource.
     * @param array  $stat   The file's size and mtime now.
     * @param string $source The node and path the file is read from.
     *
     * @return bool
     */
    public static function needsRehash(
        array $stored,
        array $stat,
        string $source
    ): bool {
        return '' === (string)$stored['hash']
            || (int)$stored['size'] !== (int)$stat['size']
            || (int)$stored['fileMtime'] !== (int)$stat['mtime']
            || (string)$stored['fileSource'] !== $source;
    }
    /**
     * The size and mtime of a regular file over SFTP.
     *
     * @param object $ssh  A connected FOGSSH, or a stand-in.
     * @param string $path The remote path.
     *
     * @return array|null Null when the stat failed or it is not a file.
     */
    public static function remoteStat($ssh, string $path): ?array
    {
        $stat = @$ssh->sftp_stat($path);
        // 0100000 is S_IFREG.
        if (!is_array($stat)
            || !isset($stat['size'], $stat['mtime'], $stat['mode'])
            || 0100000 !== ((int)$stat['mode'] & 0170000)
        ) {
            return null;
        }
        return ['size' => (int)$stat['size'], 'mtime' => (int)$stat['mtime']];
    }
    /**
     * The sha512 of a file over SFTP.
     *
     * The size and mtime are those after the read, so the caller can see a
     * file that changed while it was read. A connection that drops can end
     * the stream like a normal end of file, so the caller also compares the
     * bytes read with the size.
     *
     * @param object $ssh  A connected FOGSSH, or a stand-in.
     * @param string $path The remote path.
     *
     * @return array|null hash, size, mtime and read, or null when the open, a
     *                    read or the stat failed.
     */
    public static function remoteHash($ssh, string $path): ?array
    {
        $fh = @fopen($ssh->sftpUrl($path), 'rb');
        if (false === $fh) {
            return null;
        }
        $ctx = hash_init('sha512');
        $read = 0;
        while (!feof($fh)) {
            $chunk = @fread($fh, 1048576);
            if (false === $chunk) {
                fclose($fh);
                return null;
            }
            if ('' === $chunk) {
                break;
            }
            hash_update($ctx, $chunk);
            $read += strlen($chunk);
        }
        fclose($fh);
        $after = self::remoteStat($ssh, $path);
        if (null === $after) {
            return null;
        }
        return ['hash' => hash_final($ctx), 'read' => $read] + $after;
    }
    /**
     * Records the hash and size of the snapin file on a remote master.
     *
     * Any failure writes nothing: the snapin keeps its last known hash.
     *
     * @param object $ssh         The connected FOGSSH.
     * @param object $StorageNode The remote master node.
     * @param object $item        The snapin row.
     *
     * @return void
     */
    protected function updateItemRemote($ssh, $StorageNode, $item)
    {
        $path = self::remotePath(
            (string)$StorageNode->get('snapinpath'),
            (string)$item->file
        );
        $source = sprintf('node:%d:%s', $StorageNode->get('id'), $path);
        $before = self::remoteStat($ssh, $path);
        if (null !== $before
            && !self::needsRehash(
                [
                    'hash' => $item->hash,
                    'size' => $item->size,
                    'fileMtime' => $item->fileMtime,
                    'fileSource' => $item->fileSource
                ],
                $before,
                $source
            )
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $item->name,
                    _('Unchanged, hash kept')
                )
            );
            return;
        }
        $got = null === $before ? null : self::remoteHash($ssh, $path);
        // An upload that saves a new hash between this read and the save
        // below is overwritten. The next pass sees another mtime and reads
        // the file again, so it corrects itself.
        if (null !== $got
            && ($got['size'] !== $before['size']
            || $got['mtime'] !== $before['mtime'])
        ) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $item->name,
                    _('Changed while hashing, keeping the last known hash')
                )
            );
            return;
        }
        if (null === $got || $got['read'] !== $before['size']) {
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $item->name,
                    _('Hash not read, keeping the last known hash')
                )
            );
            return;
        }
        self::outall(
            sprintf(
                ' | %s: %s',
                _('Hash'),
                $got['hash']
            )
        );
        self::getClass($this->modelClass(), $item->id)
            ->set('hash', $got['hash'])
            ->set('size', $before['size'])
            ->set('fileMtime', $before['mtime'])
            ->set('fileSource', $source)
            ->save();
    }
    /**
     * Records that the snapin file is not there.
     *
     * Previously there was no such path at all: hash_file() was called on
     * whatever the record named, returned false when the file was missing
     * or the storage unmounted, and false was saved as the hash. A client
     * comparing against an empty hash fails the snapin every time, with
     * nothing in the log to say why. Clearing both columns says the file is
     * not currently there, which is true, and the next pass repairs it.
     *
     * @param object $item The snapin row.
     *
     * @return void
     */
    protected function clearItem($item)
    {
        self::getClass($this->modelClass(), $item->id)
            ->set('hash', '')
            ->set('size', 0)
            ->save();
    }
}
