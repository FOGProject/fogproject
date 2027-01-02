<?php
/**
 * Image size service for images.
 *
 * PHP version 7.4+
 *
 * @category ImageSize
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Net\FOGSSH;
use FOG\Router\Route;
use FOG\Util\ImageSource;
use FOG\Util\StoragePaths;
use FOG\Util\StorePlaces;
use FOG\Util\SyncPathRules;

/**
 * Image size service for images.
 *
 * The walk lives in FOGItemScanner, shared with SnapinHash. All that is here
 * is what genuinely differs: the table, and what to record about the file.
 *
 * The messages are literal _() calls rather than something the base builds
 * from a noun, and that is deliberate: gettext extracts msgids from the
 * source text, so _("Trying $noun size for") would never translate and would
 * never appear in the .pot -- silently, forever.
 *
 * @category ImageSize
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageSize extends FOGItemScanner
{
    /**
     * Where to get the services sleeptime
     *
     * @var string
     */
    public static $sleeptime = 'IMAGESIZESLEEPTIME';
    /**
     * Fallback sleep when the globalSetting above is unset.
     *
     * @var int
     */
    public static $sleepdefault = 3600;
    /**
     * Everything that differs from the other scanner.
     *
     * @return array
     */
    protected function descriptor()
    {
        return [
            'prefix' => 'IMAGESIZE',
            'dev' => '/dev/tty3',
            'zzz' => 3600,
            'route' => 'image',
            'model' => 'Image',
            'nodePathField' => 'path',
            'itemFileField' => 'path',
            'msg' => [
                'disabled' => _(' * Image size is globally disabled'),
                'starting' => _('Starting Image Size Service'),
                'finding' => _('Finding any images associated'),
                'none' => _('No images associated with this group as master'),
                'plural' => _('images'),
                'singular' => _('image'),
                'tail' => _('to update size values as needed'),
                'trying' => _('Trying image size for'),
                'getting' => _('Getting image size for')
            ]
        ];
    }
    /**
     * The images whose newest copy is in this group (#2961): the group a
     * capture landed in, else the primary group.
     *
     * @param int $groupID The storage group.
     *
     * @return int[]
     */
    protected function sourceItemIDs(int $groupID): array
    {
        return ImageSource::sourceImageIDs($groupID);
    }
    /**
     * Records the size of the image file.
     *
     * @param object $item     The image row.
     * @param string $filepath The file.
     *
     * @return void
     */
    protected function updateItem($item, $filepath)
    {
        $size = self::getFilesize($filepath);
        self::outall(
            sprintf(
                ' | %s: %s',
                _('Size'),
                $size
            )
        );
        self::getClass($this->modelClass(), $item->id)
            ->set('srvsize', $size)
            ->save();
    }
    /**
     * Images are also measured on a master that is another machine.
     *
     * A group mastered by a separate storage node or a NAS never has its
     * srvsize re-measured otherwise: only a fresh capture sets it.
     *
     * @return bool
     */
    protected function scansRemoteMasters()
    {
        return true;
    }

    /**
     * The other enabled nodes of the group: one of them can have the images on
     * the image store of the master (#4248, ADR 0076).
     */
    protected function standIns($master): array
    {
        $ids = array_map('intval', (array)Route::getIds(
            'storagenode',
            ['storagegroupID' => (int)$master->get('storagegroupID'), 'isEnabled' => 1]
        ));
        sort($ids, SORT_NUMERIC);
        $nodes = [];
        foreach ($ids as $id) {
            if ($id !== (int)$master->get('id') && StorePlaces::isOnStoreOf($id, (int)$master->get('id'))) {
                $nodes[] = new StorageNode($id);
            }
        }
        return $nodes;
    }

    protected function isOnOneStore($master, $other, $item): bool
    {
        return StorePlaces::isImageShared((int)$item->id, (int)$master->get('id'), (int)$other->get('id'));
    }

    protected function itemRoot($node, $item): string
    {
        return StoragePaths::resolve(
            new Image((int)$item->id),
            new StorageNode((int)$node->id),
            true
        )['path'];
    }
    /**
     * Where an image is on a remote master, as SFTP sees it.
     *
     * The caller resolves the node's SFTP alias for this image first. The
     * whole stored path, as FOGItemScanner::itemFile() (#4366).
     *
     * @param string $ftppath  The node's storage directory.
     * @param string $itemPath The image's path column.
     *
     * @return string|null null for an empty path or one with a `..` part
     */
    public static function remoteImagePath(string $ftppath, string $itemPath): ?string
    {
        $rel = trim($itemPath, '/');
        if ('' === $rel || in_array('..', explode('/', $rel), true)) {
            return null;
        }
        return rtrim($ftppath, '/') . '/' . $rel;
    }
    /**
     * The size of an image on a remote master, over SFTP.
     *
     * Null means "do not write": the image keeps its last known size. Over
     * SFTP a missing image and a failed stat look the same, and a NAS that is
     * waking a disk fails stats, so neither may write 0 (promised on #3257).
     * FOGSSH::size() and scanFilesystem() are not used: size() counts a file
     * whose stat fails as 0 bytes, and scanFilesystem() answers [] for a
     * subdirectory it cannot open. Both would store a size that is too small.
     * The tree is walked with listDir() and sftp_stat(), and any failure
     * anywhere makes the whole answer null.
     *
     * @param object $ssh      A connected FOGSSH, or a stand-in.
     * @param string $ftppath  The node's storage directory.
     * @param string $itemPath The image's path column.
     *
     * @return int|null The bytes, or null when any stat failed.
     */
    public static function remoteSize($ssh, string $ftppath, string $itemPath): ?int
    {
        if (SyncPathRules::isPoolAliasPath($ftppath) || SyncPathRules::isPoolAliasPath($itemPath)) {
            return null;
        }
        $path = self::remoteImagePath($ftppath, $itemPath);
        if (null === $path) {
            return null;
        }
        return $ssh instanceof FOGSSH && $ssh->isPoolAliasPath($path) ? null : self::_sumRemote($ssh, $path, true);
    }
    /**
     * Sums a remote tree: a file is its size, a directory the sum of its
     * children.
     *
     * The image path itself is stat()ed, so an image root that is a link
     * still measures what it points at. Everything below it is lstat()ed,
     * and a link there answers null: a directory link to an ancestor would
     * otherwise recurse until ELOOP, and two of them make the walk
     * exponential. FOG capture never writes a link into an image.
     *
     * @param object $ssh  A connected FOGSSH, or a stand-in.
     * @param string $path The remote path.
     * @param bool   $top  Whether $path is the image path itself.
     *
     * @return int|null The bytes, or null when any stat or listing failed.
     */
    private static function _sumRemote($ssh, string $path, bool $top = false): ?int
    {
        $stat = $top ? @$ssh->sftp_stat($path) : @$ssh->sftp_lstat($path);
        if (!is_array($stat) || !isset($stat['size'], $stat['mode'])) {
            return null;
        }
        $type = (int)$stat['mode'] & 0170000;
        // 0120000 is S_IFLNK: only lstat() reports it, so only below the top.
        if (0120000 === $type) {
            return null;
        }
        // 0040000 is S_IFDIR: a partclone image is a directory of files.
        if (0040000 !== $type) {
            return (int)$stat['size'];
        }
        $names = $ssh->listDir($path);
        // An image directory always holds files: an empty top-level answer
        // is a listing that failed, not an empty image.
        if (null === $names || ($top && empty($names))) {
            return null;
        }
        $total = 0;
        foreach ($names as $name) {
            if (SyncPathRules::isPoolAliasPath($name)) {
                continue;
            }
            $size = self::_sumRemote($ssh, rtrim($path, '/') . '/' . $name);
            if (null === $size) {
                return null;
            }
            $total += $size;
        }
        return $total;
    }
    /**
     * Records the size of the image on a remote master.
     *
     * @param object $ssh         The connected FOGSSH.
     * @param object $StorageNode The remote master node.
     * @param object $item        The image row.
     *
     * @return void
     */
    protected function updateItemRemote($ssh, $StorageNode, $item)
    {
        $placement = StoragePaths::resolve(new Image((int)$item->id), $StorageNode);
        $alias = $placement['ftppath'];
        $size = '' === trim($alias) ? null : self::remoteSize($ssh, $alias, (string)$item->path);
        if (null === $size) {
            // Keep the last known size; see remoteSize().
            self::outall(
                sprintf(
                    ' | %s: %s',
                    $item->name,
                    _('Size not read, keeping the last known size')
                )
            );
            return;
        }
        self::outall(
            sprintf(
                ' | %s: %s',
                _('Size'),
                $size
            )
        );
        self::getClass($this->modelClass(), $item->id)
            ->set('srvsize', $size)
            ->save();
    }
    /**
     * Records that the image file is not there.
     *
     * @param object $item The image row.
     *
     * @return void
     */
    protected function clearItem($item)
    {
        self::getClass($this->modelClass(), $item->id)
            ->set('srvsize', 0)
            ->save();
    }
}
