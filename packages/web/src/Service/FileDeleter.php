<?php
/**
 * Handles file deletetion queued tasks.
 *
 * PHP version 7.4+
 *
 * @category FileDeleter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Items\FileDeleteQueue;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\Snapin;
use FOG\Items\StorageNode;
use FOG\Managers\FileDeleteQueueManager;
use FOG\Router\Route;
use FOG\Util\ImageEngineJob;
use FOG\Util\ImageMoveJob;
use FOG\Util\ImageMoveFiles;
use FOG\Util\StoragePaths;
use FOG\Util\StoreIdPass;
use FOG\Util\StoreUser;

/**
 * Handles file deletetion queued tasks.
 *
 * @category FileDeleter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileDeleter extends FOGService
{
    /**
     * What deleteOnNode() answers: it deleted the path, the path was already
     * gone, something still uses it, or the delete or a check of it failed.
     *
     * @var string
     */
    public const DELETED = 'deleted';
    public const GONE = 'gone';
    public const USED = 'used';
    public const FAILED = 'failed';
    /**
     * Seconds between two looks for a job of ImageEngineJob.
     *
     * @var int
     */
    const ENGINE_JOB_TICK = 60;
    /**
     * When the next look for a job of ImageEngineJob is due (unix time).
     *
     * @var int
     */
    private $_nextEngineTick = 0;
    /**
     * Is this a storage node install, as the last pass read it? The wait has
     * no database connection to read it with. null before the first pass.
     *
     * @var bool|null
     */
    private $_onNode = null;
    /**
     * Is the host lookup/ping enabled
     *
     * @var int
     */
    private static $_schedOn = 0;
    /**
     * Contains the string holding the service's sleep cycle
     *
     * @var string
     */
    public static $sleeptime = 'FILEDELETEQUEUESLEEPTIME';
    /**
     * Runs on the main server only: it writes the delete queue (#2999).
     *
     * @var bool
     */
    protected static $masterOnly = true;
    /**
     * Fallback sleep when the globalSetting above is unset.
     *
     * @var int
     */
    public static $sleepdefault = 60;
    /**
     * Initializes The services environment
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $schedulerkeys = [
            'FILEDELETEQUEUEDEVICEOUTPUT',
            'FILEDELETEQUEUELOGFILENAME',
            self::$sleeptime
        ];
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting($schedulerkeys);
        static::$log = self::serviceLogFile('FILEDELETEQUEUELOGFILENAME', $log);
        // GH-497: the log used to be deleted here on every start, which threw
        // away the run that led up to a restart -- exactly the one worth
        // reading -- and made `tail -f` useless across a service restart. The
        // file is now appended to, and wlog() rotates it on size instead.
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty3'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            14400
        );
    }
    /**
     * Return more human friendly time.
     *
     * @param int    $diff the difference passed
     * @param string $unit the unit of time (minute, hour, etc...)
     *
     * @throws Exception
     *
     * @return string
     */
    private static function humanifyRun($diff, $unit)
    {
        if (!is_numeric($diff)) {
            throw new \Exception(_('Diff parameter must be numeric'));
        }
        if (!is_string($unit)) {
            throw new \Exception(_('Unit of time must be a string'));
        }
        $before = $after = '';
        if ($diff < 0) {
            $before = sprintf('%s ', _('in'));
        }
        if ($diff < 0) {
            $after = sprintf(' %s', _('from now'));
        }
        $diff = floor(abs($diff));
        if ($diff != 1) {
            $unit .= 's';
        }

        return sprintf(
            '%s%d %s%s',
            $before,
            $diff,
            $unit,
            $after
        );
    }
    private static function formatRunTime($time)
    {
        if (!$time instanceof \DateTime) {
            $time = self::niceDate($time);
        }
        $now = self::niceDate('now');
        $diff = $now->format('U') - $time->format('U');
        $absolute = abs($diff);
        if (is_nan($diff)) {
            return _('Not a number');
        }
        if (!self::validDate($time)) {
            return _('No Data');
        }
        // A time on another day is named too (#3772). $diff is negative for
        // a time that is still to come. Only an item that waits is named, so
        // a time that passed while this pass ran is "moments from now" too.
        if ($diff > -60) {
            return _('moments from now');
        } elseif ($absolute <= 3600) {
            return self::humanifyRun($diff / 60, 'minute');
        } elseif ($absolute <= 86400) {
            return self::humanifyRun($diff / 60 / 60, 'hour');
        }
        return self::humanifyRun($diff / 60 / 60 / 24, 'day');
    }
    /**
     * When an item was queued. Never too early, because a file is deleted.
     *
     * The stored time is right, except for a row from before the storage
     * epoch, which is in the old zone. The time of the list is right for that
     * row. The later of the two never shortens the wait. An item with no
     * time does not wait.
     *
     * @param string $stored the column, in the storage zone
     * @param string $shown  the time of the list, in the viewer's zone
     *
     * @return \DateTime
     */
    private static function _queuedAt($stored, $shown)
    {
        $queued = self::niceDate($stored);

        return self::validDate($stored) ? max($queued, self::viewerDate($shown)) : $queued;
    }
    /**
     * Deletes the copies that captures kept beside a deleted image folder on
     * a node (#3494). The folder that holds the image is listed, and only a
     * name that Image::keptName() knows goes. The queue row has no image ID,
     * so the ID in the name decides: a copy of an image that is still there
     * stays, whatever path it has now. So does a folder that _folderUser()
     * names a user of, and one that holds a kept copy of another image, also
     * when that image is in Recently Deleted (_copyInside()).
     *
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node; the session to it is open
     * @param string $deleteFile     the absolute path of the image folder
     * @param array  $binNeeds       what the items in Recently Deleted need, as
     *                               the main check read it in this pass
     * @param int    $exceptImageID  an image whose own copies go too, 0 for none
     * @param bool   $touched        set to true before the first delete
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}|null the first
     *         one that must be tried again: the row stays queued. null when
     *         there is none. A copy that stays for a live image is only logged
     */
    private static function _deleteKept(
        int $storagegroupID,
        $StorageNode,
        $deleteFile,
        array &$binNeeds,
        int $exceptImageID,
        bool &$touched
    ): ?array {
        $deleteFile = rtrim($deleteFile, '/');
        $slash = (int)strrpos($deleteFile, '/');
        $parent = substr($deleteFile, 0, $slash);
        $names = self::$FOGSSH->listDir($parent);
        if (null === $names) {
            if (self::$FOGSSH->isGone($parent)) {
                return null;
            }
            return self::_outcome(
                self::FAILED,
                sprintf(
                    _('Cannot list %1$s on %2$s, so FOG cannot tell whether older copies of the image are there. Will retry on the next cycle.'),
                    '' === $parent ? '/' : $parent,
                    $StorageNode->name
                ),
                true
            );
        }
        $root = rtrim((string)$StorageNode->ftppath, '/') . '/';
        $left = null;
        foreach ($names as $name) {
            if (null === Image::keptName((string)$name, substr($deleteFile, $slash + 1))) {
                continue;
            }
            $copy = $parent . '/' . $name;
            try {
                $other = self::_folderUser(substr($copy, strlen($root)), $storagegroupID, $StorageNode, $exceptImageID, $binNeeds);
            } catch (\Throwable $e) {
                // Fail closed: no check, no delete.
                $outcome = self::_outcome(
                    self::FAILED,
                    sprintf(
                        _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                        $copy,
                        $StorageNode->name,
                        $e->getMessage()
                    ),
                    true
                );
                $left = $left ?? $outcome;
                continue;
            }
            if (null !== $other) {
                $outcome = self::_folderUsed($copy, $StorageNode, $other);
                // As for the image folder itself: tried again (#3158).
                $left = $left ?? ($outcome['retry'] ? $outcome : null);
                continue;
            }
            // It was an image folder, so a copy of another image can be in it.
            $inside = self::_copyInside($storagegroupID, $StorageNode, $copy, $copy, $binNeeds, $exceptImageID);
            if (null !== $inside) {
                $left = $left ?? ($inside['retry'] ? $inside : null);
                continue;
            }
            $gone = self::_delete($copy, $touched);
            $outcome = self::_outcome(
                $gone ? self::DELETED : self::FAILED,
                sprintf(
                    $gone
                        ? _('Older copy of the image removed from %1$s: %2$s')
                        : _('Failed to remove an older copy of the image from %1$s: %2$s. Will retry on the next cycle.'),
                    $StorageNode->name,
                    $copy
                ),
                !$gone
            );
            $left = $left ?? ($gone ? null : $outcome);
        }
        return $left;
    }
    /**
     * Who needs an image folder on a node: an image that exists, one in
     * Recently Deleted, or another image store in the folder. It asks for the
     * group and the store of the node, and for every other storage node record
     * and pool of the same machine (StoragePaths::folderNeededBy(), #3643).
     * Then for a path that overlaps it on any storage node (userAnywhere()).
     * When all of them say nobody, it asks the nodes for the ID of their image
     * stores (StoreUser::folderUser(), #4177).
     *
     * @param string $path           the path, relative to the node's folder
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node
     * @param int    $exceptImageID  an image that does not count, 0 for none
     * @param array  $binNeeds       as deleteOnNode()
     *
     * @throws \Exception when a read fails, so the caller keeps the folder
     *
     * @return array|null as StoragePaths::folderNeededBy(), userAnywhere() or
     *                    StoreUser::folderUser()
     */
    private static function _folderUser(
        string $path,
        int $storagegroupID,
        $StorageNode,
        int $exceptImageID,
        array &$binNeeds,
        ?array $move = null
    ): ?array {
        $ip = (string)$StorageNode->ip;
        $store = (string)$StorageNode->ftppath;
        $node = (object)[
            'id' => (int)$StorageNode->id, 'name' => $StorageNode->name, 'ip' => $ip,
            'storagegroupID' => $storagegroupID, 'ftppath' => $store
        ];
        $poolRoot = (string)($StorageNode->poolRoot ?? '');
        if (null !== $move) {
            $names = array_values(array_filter([$store, $poolRoot], static fn(string $name): bool => $name !== ''));
            $check = static function () use ($node, $names, $move, $path, $store, &$binNeeds): ?array {
                if (!StoragePaths::moveCleanupMatches((int)$node->id, $names, $move)
                    || StoragePaths::currentMovePool((int)$node->id, $move['poolID']) !== $move['destination']
                ) {
                    throw new \RuntimeException(_('The moved image no longer has the verified destination placement.'));
                }
                return StoragePaths::poolFolderUser($node, $path, $names, 0, $move)
                    ?? StoragePaths::folderNeededBy($node, $store, $path, 0, $binNeeds)
                    ?? RecycleBin::itemNeedingAt('image', $path, (int)$node->storagegroupID, $node->ip, $store, $binNeeds)
                    ?? RecycleBin::itemOverlapping('image', $path, $binNeeds)
                    ?? Image::pathOverlap($path, 0, static function (int $id, string $found) use ($move, $path): bool {
                        // This last lookup has no node information. The actual
                        // node references of this image are checked by StoreUser.
                        return $id !== $move['imageID'] || $found !== StorageNode::plainPath($path);
                    });
            };
            $other = $check()
                ?? StoreUser::folderUser($node->id, $ip, (int)($StorageNode->sshport ?? 0), $store, $path, 0, $binNeeds, false, $move)
                ?? $check();
            return null === $other ? null : ['retry' => true] + $other;
        }
        $look = static function () use ($path, $storagegroupID, $node, $exceptImageID, $ip, $store, $poolRoot, &$binNeeds): ?array {
            // A queued delete that names a pool (#3128).
            $named = '' === $poolRoot ? null : StoragePaths::poolFolderUser($node, $path, [$store, $poolRoot], $exceptImageID);
            if (null !== $named) {
                return $named;
            }
            $used = Image::folderUsedAt($path, $storagegroupID, $ip, $store, true, $exceptImageID);
            return null === $used
                ? StoragePaths::folderNeededBy($node, $store, $path, $exceptImageID, $binNeeds)
                : $used + ['retry' => StoragePaths::isPlaceUnknown($node, $used['id'])];
        };
        $inDatabase = static function () use ($look, $path, $storagegroupID, $exceptImageID, $ip, $store, &$binNeeds): ?array {
            $other = $look();
            if (null !== $other) {
                return $other;
            }
            $binned = RecycleBin::itemNeedingAt('image', $path, $storagegroupID, $ip, $store, $binNeeds);
            // Again: a restore between the reads is in none of them.
            return null !== $binned
                ? $binned + ['deleted' => true]
                : $look() ?? self::userAnywhere('image', $path, $exceptImageID, $binNeeds);
        };
        // The database again at the end: the nodes can take long to answer,
        // and an image can be made or restored in that time.
        return $inDatabase()
            ?? StoreUser::folderUser($node->id, $ip, (int)($StorageNode->sshport ?? 0), $store, $path, $exceptImageID, $binNeeds)
            ?? $inDatabase();
    }
    /**
     * Who can need an image folder or a snapin file through another storage
     * node (#4176). Two nodes with different addresses can use one share, and
     * nothing in the database says so. So only the paths are compared, for
     * each image or snapin, whatever its storage group or pool is. The live
     * ones come first, then those in Recently Deleted.
     *
     * Only a delete asks this. A capture keeps its rules.
     *
     * @param string $type          image or snapin
     * @param string $path          the path, relative to the node's folder
     * @param int    $exceptImageID an image that does not count, 0 for none
     * @param array  $binNeeds      as deleteOnNode()
     *
     * @throws \Exception when a read fails, so the caller keeps the files
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string, as
     *                    stored, 'deleted' => bool]
     */
    public static function userAnywhere(string $type, string $path, int $exceptImageID, array &$binNeeds): ?array
    {
        $look = static function () use ($type, $path, $exceptImageID): ?array {
            return 'snapin' === $type ? Snapin::fileNamedAnywhere($path) : Image::pathOverlap($path, $exceptImageID);
        };
        $other = $look();
        if (null === $other) {
            $binned = RecycleBin::itemOverlapping($type, $path, $binNeeds);
            if (null !== $binned) {
                return $binned + ['deleted' => true];
            }
            // Again: a restore between the two reads is in neither.
            $other = $look();
        }
        return null === $other ? null : [
            'id' => $other['id'], 'name' => $other['name'], 'path' => $other['path'] ?? $other['file'], 'deleted' => false
        ];
    }
    /**
     * The answer for an image folder that _folderUser() names a user of. It
     * is tried again for one in Recently Deleted: a purge of that entry lets it
     * delete, and a restore ends the row (#3158). And when the use can end: an
     * image that moves to another pool, one whose pool is not known, or an
     * image store in the folder ('retry').
     *
     * For one that only has a path that overlaps it, the log names the full
     * folder: FOG cannot tell whether the files are shared (#4176), so an
     * admin can delete it by hand after a check of the storage nodes.
     *
     * @param string $shown       the folder as the log line names it
     * @param object $StorageNode the node
     * @param array  $other       the answer of _folderUser()
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}
     */
    private static function _folderUsed(string $shown, $StorageNode, array $other): array
    {
        $isBinned = $other['deleted'] ?? false;
        $text = $isBinned
            ? _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) in Recently Deleted still needs it.')
            : _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) still uses it.');
        $what = $other['id'];
        if (isset($other['path'])) {
            $text = $isBinned
                ? _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) in Recently Deleted has the image path %5$s. It can use these files, because two storage nodes can use the same folder. The delete waits until that image is restored or deleted for good.')
                : _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) has the image path %5$s. It can use these files, because two storage nodes can use the same folder. Before you delete the folder by hand, check that the storage nodes of that image do not use the same folder.');
            $shown = '/' === $shown[0] ? $shown : rtrim((string)$StorageNode->ftppath, '/') . '/' . $shown;
        }
        if (isset($other['store'])) {
            $text = _('Not deleting image folder %1$s on %2$s: it holds the image store %4$s of the storage node %3$s.');
            $what = $other['store'];
        }
        if (isset($other['limit'])) {
            $text = _('Not deleting image folder %1$s on %2$s: it has too many folders or folder levels in it, so FOG cannot check that it holds no image store. Before you delete the folder by hand, check that no storage node uses a folder in it.');
        }
        return self::_outcome(self::USED, sprintf($text, $shown, $StorageNode->name, $other['name'], $what, $other['path'] ?? ''), $isBinned || ($other['retry'] ?? false));
    }
    /**
     * The answer when an image folder stays as a whole. A row that is done is
     * not looked at again, so the log names the older copies that stay with it.
     *
     * @param string $queued         the folder, relative to the ftppath
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node
     * @param int    $exceptImageID  as deleteOnNode()
     * @param array  $binNeeds       as deleteOnNode()
     * @param array  $other          the answer of _folderUser()
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}
     */
    private static function _folderStays(
        string $queued,
        int $storagegroupID,
        $StorageNode,
        int $exceptImageID,
        array &$binNeeds,
        array $other
    ): array {
        $outcome = self::_folderUsed($queued, $StorageNode, $other);
        // The copies of a live image that loses its files belong to it.
        if (!$outcome['retry'] && $exceptImageID < 1) {
            self::_logLeftCopies($queued, $storagegroupID, $StorageNode, $binNeeds);
        }
        return $outcome;
    }
    /**
     * Opens the SSH session to a node.
     *
     * @param object $StorageNode the node
     *
     * @return bool
     */
    private static function _connect($StorageNode): bool
    {
        self::$FOGSSH->username = $StorageNode->user;
        self::$FOGSSH->password = $StorageNode->pass;
        self::$FOGSSH->host = $StorageNode->ip;
        // A router row, not a StorageNode: resolve the node's own SSH port
        // here.
        return (bool)self::$FOGSSH->connect('', StorageNode::resolveSshPort($StorageNode->sshport ?? 0));
    }
    /**
     * Names the older copies of a deleted image that stay with its folder, so
     * an admin can find them (#4176). A copy counts when the ID in its name is
     * the one of no image, also not of one in Recently Deleted. This only
     * logs: a node that cannot be read changes nothing for the queue row.
     *
     * @param string $path           the image folder, relative to the ftppath
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node
     * @param array  $binNeeds       as deleteOnNode()
     *
     * @return void
     */
    private static function _logLeftCopies(string $path, int $storagegroupID, $StorageNode, array &$binNeeds): void
    {
        $root = rtrim((string)$StorageNode->ftppath, '/') . '/';
        $path = trim($path, '/');
        $slash = strrpos($path, '/');
        $parent = false === $slash ? '' : substr($path, 0, $slash + 1);
        $ip = (string)$StorageNode->ip;
        $left = [];
        try {
            if (!self::_connect($StorageNode)) {
                return;
            }
            foreach ((array)self::$FOGSSH->listDir(rtrim($root . $parent, '/')) as $name) {
                $copy = Image::keptName((string)$name, substr($path, strlen($parent)));
                if ($copy && $copy['image'] > 0
                    && null === Image::folderUsedAt($parent . $name, $storagegroupID, $ip, $root)
                    && null === RecycleBin::itemNeedingAt('image', $parent . $name, $storagegroupID, $ip, $root, $binNeeds)
                ) {
                    $left[] = $root . $parent . $name;
                }
            }
        } catch (\Throwable $e) {
            // Only a log line is lost.
            unset($e);
        }
        self::$FOGSSH->disconnect();
        if ($left) {
            self::outall(
                sprintf(
                    _('Older copies that belong to no image any more stay on %1$s too: %2$s'),
                    $StorageNode->name,
                    implode(', ', $left)
                )
            );
        }
    }
    /**
     * Says why an image folder must stay: it holds a kept copy of an image
     * that still exists or is in Recently Deleted (Image::keptCopyInside(),
     * #3531, #3735).
     *
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node, with the SSH session open
     * @param string $shown          the folder as the log line names it
     * @param string $deleteFile     the full path of the folder
     * @param array  $binNeeds       what the items in Recently Deleted need, as
     *                               the main check read it in this pass
     * @param int    $exceptImageID  an image whose own copies do not count, 0
     *                               for none
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}|null
     *         retry is true when the check failed, or the image is in Recently
     *         Deleted. null to delete the folder
     */
    private static function _copyInside(
        int $storagegroupID,
        $StorageNode,
        $shown,
        $deleteFile,
        array &$binNeeds,
        int $exceptImageID
    ): ?array {
        try {
            $copy = Image::keptCopyInside(
                self::$FOGSSH,
                $deleteFile,
                $storagegroupID,
                (string)$StorageNode->ip,
                (string)$StorageNode->ftppath,
                $exceptImageID,
                $binNeeds
            );
        } catch (\Throwable $e) {
            // Fail closed: no check, no delete.
            return self::_outcome(
                self::FAILED,
                sprintf(
                    _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                    $shown,
                    $StorageNode->name,
                    $e->getMessage()
                ),
                true
            );
        }
        return null === $copy ? null : self::_outcome(
            self::USED,
            sprintf(
                $copy['binned']
                    ? _('Not deleting image folder %1$s on %2$s: %3$s in it is a kept copy of image %4$s (id %5$d), which is in Recently Deleted.')
                    : _('Not deleting image folder %1$s on %2$s: %3$s in it is a kept copy of image %4$s (id %5$d).'),
                $shown,
                $StorageNode->name,
                $copy['path'],
                $copy['name'],
                $copy['id']
            ),
            // Tried again: a purge of that entry lets it delete (#3158).
            $copy['binned']
        );
    }
    /**
     * Looks for the .mntcheck file in the image folder of a node (#3682).
     *
     * The installer makes that file, and FOS and ImageVerify need it too. The
     * mount point of a disk that is not mounted is an empty folder, so every
     * image looks gone there, and only the missing file tells the difference.
     *
     * @param object $StorageNode the node, with the SSH session open
     *
     * @return string|null the full path when no such file is there, else null
     */
    private static function _missingMarker($StorageNode)
    {
        $marker = rtrim((string)$StorageNode->ftppath, '/') . '/.mntcheck';
        $stat = @self::$FOGSSH->sftp_stat($marker);
        $isFile = is_array($stat) && 0100000 === ((int)($stat['mode'] ?? 0) & 0170000);
        return $isFile ? null : $marker;
    }
    /**
     * Runs the jobs that change the imaging engine of an image (#3643). An
     * error here never stops the delete queue.
     *
     * @return void
     */
    private function _runEngineJobs()
    {
        try {
            // With the queue turned off too: an admin can cancel then.
            ImageEngineJob::clearLeft();
        } catch (\Throwable $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        try {
            if ((int)self::getSetting('FILEDELETEQUEUEGLOBALENABLED') >= 1) {
                ImageEngineJob::runAll();
            }
        } catch (\Throwable $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        try {
            ImageMoveJob::runAll();
        } catch (\Throwable $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        // From the end: a pass that took minutes is not run again at once.
        $this->_nextEngineTick = time() + self::ENGINE_JOB_TICK;
    }
    /**
     * Idles as every service does, and looks for a job of ImageEngineJob each
     * minute: the passes of the delete queue are 4 hours apart by default,
     * and an admin waits for the job. The queue keeps its own interval.
     *
     * A storage node never looks: it would open a connection to the main
     * server's database every minute for nothing (forum 18345).
     *
     * @param \DateTime $nextrun When the next pass is due.
     *
     * @return void
     */
    protected function waitUntilDue($nextrun)
    {
        parent::waitUntilDue($nextrun);
        if (time() < $this->_nextEngineTick || ($this->_onNode ?? NodeWrites::active())) {
            return;
        }
        // The wait released the database connection; the look needs it.
        $this->waitDbReady();
        $this->_runEngineJobs();
        $this->releaseDbWhileIdle();
    }
    /**
     * Makes the output for this service
     *
     * @return void
     */
    private function _commonOutput()
    {
        try {
            self::$_schedOn = (int) self::getSetting('FILEDELETEQUEUEGLOBALENABLED');
            if (self::$_schedOn < 1) {
                throw new \Exception(_(' * File delete queue is globally disabled'));
            }
            // This service claims one row at a time, on the main server only.
            // So a row in progress here is left from a pass that stopped in
            // the middle. Back to queued, or claim() refuses it on every pass
            // (#3651).
            (new FileDeleteQueueManager())->update(
                ['stateID' => self::getProgressState()],
                '',
                ['stateID' => self::getQueuedState()]
            );
            // asValue(), not getList(): the count below comes off the
            // envelope, so the envelope has to survive. What this buys is the
            // other half -- a failure raises instead of ending the daemon.
            $filedeletes = Route::asValue(
                function () {
                    Route::active('filedeletequeue');
                }
            );

            $taskCount = $filedeletes->recordsFiltered;

            self::outall(
                sprintf(
                    " * %s %s to delete found.",
                    $taskCount,
                    $taskCount === 1 ? _('item') : _('items')
                )
            );
            unset($taskCount);
            // A row that Recently Deleted holds waits for its entry to go
            // (#3158): a restore cancels it, a purge or the retention sweep
            // releases it. When the hold cannot be read, nothing is deleted
            // this cycle (fails closed).
            $queue = new FileDeleteQueueManager();
            try {
                $held = $queue->heldIDs(array_column((array)$filedeletes->data, 'id'));
            } catch (\Throwable $e) {
                throw new \Exception(
                    sprintf(
                        ' * %s: %s',
                        _('Nothing deleted: cannot read which items Recently Deleted holds'),
                        $e->getMessage()
                    )
                );
            }
            if ($held) {
                self::outall(
                    sprintf(
                        ' * %s',
                        sprintf(
                            ngettext(
                                '%d item waits while its image or snapin is in Recently Deleted.',
                                '%d items wait while their image or snapin is in Recently Deleted.',
                                count($held)
                            ),
                            count($held)
                        )
                    )
                );
            }
            $currTime = time();
            // What the items in Recently Deleted need, read once per pass.
            $binNeeds = [];
            foreach ($filedeletes->data as $filedelete) {
                if (isset($held[(int)$filedelete->id])) {
                    continue;
                }
                $stored = (string)(new FileDeleteQueue($filedelete->id))->get('createdTime');
                $createdTime = self::_queuedAt($stored, (string)$filedelete->createdTime);
                $timediff = $currTime - $createdTime->getTimestamp();
                $toRunTime = self::$zzz - $timediff;
                $timeDiff = clone $createdTime;
                // Due the wait after it was queued (#3772).
                $timeDiff->modify('+' . self::$zzz . ' seconds');
                if ($toRunTime > 0) {
                    self::outall(
                        sprintf(
                            "%s %s.\n\t - %s: %s\n\t - %s: %s\n\t - %s: %s",
                            _('Found an item that we will wait on completing'),
                            self::formatRunTime($timeDiff),
                            _('File Path Type'),
                            $filedelete->pathtype,
                            _('File Path Basename'),
                            $filedelete->path,
                            _('Created Time'),
                            $filedelete->createdTime
                        )
                    );
                    continue;
                }
                // The claim is one statement: a row that was held, canceled
                // or taken since the list was read is not deleted.
                try {
                    $claimed = $queue->claim((int)$filedelete->id);
                } catch (\Throwable $e) {
                    self::outall(
                        sprintf(
                            ' * %s: %s: %s',
                            _('Not deleting, cannot read whether Recently Deleted holds it'),
                            $filedelete->path,
                            $e->getMessage()
                        )
                    );
                    continue;
                }
                if (!$claimed) {
                    continue;
                }
                self::outall(
                    sprintf(
                        "%s.\n\t - %s: %s\n\t - %s: %s\n\t - %s: %s",
                        _('Found an item that we will get deleted'),
                        _('File Path Type'),
                        $filedelete->pathtype,
                        _('File Path Basename'),
                        $filedelete->path,
                        _('Created Time'),
                        $filedelete->createdTime
                    )
                );
                $targets = $queue->pendingTargets((int)$filedelete->id);
                $StorageNodes = [] === $targets ? [] : Route::getList(
                    'storagenode',
                    null === $targets ? [
                        'storagegroupID' => $filedelete->storagegroupID,
                        'isEnabled' => 1
                    ] : ['id' => array_column($targets, 'fdtNodeID')]
                );
                $byNode = null === $targets ? [] : array_column($targets, null, 'fdtNodeID');
                $move = ImageMoveJob::cleanupPlacement((int)$filedelete->id);
                // A node that still holds the file keeps the row queued (#3007).
                $unfinished = null !== $targets && count($targets) !== count($StorageNodes);
                foreach ($StorageNodes as $StorageNode) {
                    $target = $byNode[(int)$StorageNode->id] ?? null;
                    if (null !== $targets && null === $target) {
                        $unfinished = true;
                        continue;
                    }
                    if (null !== $target && !(int)$StorageNode->isEnabled) {
                        if ($move !== null) {
                            $unfinished = true;
                            continue;
                        }
                        $queue->finishTarget((int)$filedelete->id, (int)$StorageNode->id);
                        continue;
                    }
                    $outcome = self::deleteOnNode(
                        (string)$filedelete->pathtype,
                        (string)$filedelete->path,
                        (int)$filedelete->storagegroupID,
                        $StorageNode,
                        $binNeeds,
                        0,
                        $target,
                        $move
                    );
                    if (null !== $target && !$outcome['retry']) {
                        $queue->finishTarget((int)$filedelete->id, (int)$StorageNode->id);
                    }
                    $unfinished = $unfinished || $outcome['retry'];
                }
                if ($unfinished) {
                    // The next cycle retries. A node already cleaned answers
                    // "Nothing to do", or waits for its .mntcheck (#3682).
                    self::outall(
                        _(' * Kept in the queue: at least one storage node still holds the file.')
                    );
                    // Written as a new manager, not $queue, so the write
                    // scan in node-side-code-writes-nothing sees it.
                    (new FileDeleteQueueManager())->update(
                        // One canceled during its own delete stays canceled.
                        ['id' => [(int)$filedelete->id], 'stateID' => self::getProgressState()],
                        '',
                        ['stateID' => self::getQueuedState()]
                    );
                    continue;
                }
                // The state only, not a save(): save() refuses a row with an
                // unsafe path, and that refusal ended the whole pass, so no
                // row after it was ever deleted.
                $queue->complete([(int)$filedelete->id]);
            }
        } catch (\Exception $e) {
            self::outall($e->getMessage());
        }
    }
    /**
     * Writes a log line and makes the answer of deleteOnNode() from it.
     *
     * @param string $result one of the constants above
     * @param string $text   the log line
     * @param bool   $retry  whether a later pass must try again
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}
     *         touched is false: deleteOnNode() sets it at its end
     */
    private static function _outcome(string $result, string $text, bool $retry): array
    {
        self::outall($text);
        return ['result' => $result, 'text' => $text, 'retry' => $retry, 'touched' => false];
    }
    /**
     * Deletes a path on the node of the open session, and notes first that it
     * did: a delete that fails or throws can have removed a part.
     *
     * @param string $path    the absolute path
     * @param bool   $touched set to true
     *
     * @return bool what FOGSSH::delete() says
     */
    private static function _delete(string $path, bool &$touched): bool
    {
        $touched = true;
        return (bool)self::$FOGSSH->delete($path);
    }
    /**
     * Deletes an image folder or a snapin file on one node, when nothing else
     * uses it. For an image also the copies that captures kept beside it. The
     * file hashes of what is gone go too.
     *
     * An image folder is in use when another image needs it through any
     * storage node record or pool of the machine, or when it holds an image
     * store (_folderUser()). An image or a snapin of any storage node with the
     * same path counts too, for two nodes can use one share (userAnywhere()).
     *
     * It needs no queue row and no running service. The caller decides which
     * node, and what the answer means for its own work.
     *
     * USED and FAILED can come after a delete: a folder that went only in
     * part, or a kept copy that stays when the folder is gone. Read 'touched'
     * to know whether this call can have removed files. It says nothing of an
     * earlier call: the next one answers GONE with 'touched' false, and the
     * files are missing all the same. A caller that must know this later
     * stores "delete started" before it calls.
     *
     * It takes no lock. A caller that deletes the files of a live image must
     * hold StorageNode::lockImageFiles() for the whole call.
     *
     * It uses the shared $FOGSSH: a session that the caller has open there is
     * replaced, and it is closed when this returns.
     *
     * @param string $pathtype       Image or Snapin
     * @param string $path           the path, relative to the node's folder
     * @param int    $storagegroupID the node's group
     * @param object $StorageNode    the node, a row of the storagenode list
     * @param array  $binNeeds       what the items in Recently Deleted need;
     *                               pass the same array for each call of a pass
     * @param int    $exceptImageID  an image that does not count as a user of
     *                               the folder, and whose own kept copies go
     *                               with it. For a live image that loses its
     *                               files. 0 for none
     *
     * @return array{result: string, text: string, retry: bool, touched: bool}
     *         result: DELETED or GONE (it was not there) only when nothing is
     *         left to delete; USED or FAILED otherwise. One exception: a copy
     *         beside the folder stays when a live image uses it or has a kept
     *         copy in it, and only the log says so.
     *         text: the log line, which says why.
     *         retry: true when the queue must try the row again.
     *         touched: true from just before the first delete of anything on
     *         the node in this call, so data can be gone whatever the result
     *         is.
     */
    public static function deleteOnNode(
        string $pathtype,
        string $path,
        int $storagegroupID,
        $StorageNode,
        array &$binNeeds,
        int $exceptImageID = 0,
        ?array $target = null,
        ?array $move = null
    ): array {
        if (null === $move) {
            return self::_deleteOnNode($pathtype, $path, $storagegroupID, $StorageNode, $binNeeds, $exceptImageID, $target, null);
        }
        if (null === $target || (int)$StorageNode->id !== $move['nodeID'] || $path !== $move['path']
            || (int)$target['fdtPoolID'] !== $move['source']['id']
        ) {
            return self::_outcome(self::FAILED, _('The queued move source no longer matches the operation.'), true);
        }
        $release = StorageNode::lockImageFiles($move['imageID'], (string)$StorageNode->ip,
            rtrim((string)$target['fdtRoot'], '/') . '/' . $path, 0);
        if (null === $release) {
            return self::_outcome(self::FAILED, _('Another operation is using the image files. Try again.'), true);
        }
        try {
            return self::_deleteOnNode($pathtype, $path, $storagegroupID, $StorageNode, $binNeeds, 0, $target, $move);
        } finally {
            $release();
        }
    }

    private static function _deleteOnNode(
        string $pathtype,
        string $path,
        int $storagegroupID,
        $StorageNode,
        array &$binNeeds,
        int $exceptImageID,
        ?array $target,
        ?array $move
    ): array {
        $poolRoot = '';
        if (null !== $target) {
            $poolID = null === $target['fdtPoolID'] ? null : (int)$target['fdtPoolID'];
            try {
                $poolRoot = StoragePaths::deleteTargetPath(
                    $StorageNode,
                    $path,
                    $poolID,
                    (string)$target['fdtRoot'],
                    $target['fdtUUID']
                );
            } catch (\RuntimeException $e) {
                return self::_outcome(self::FAILED, $e->getMessage(), true);
            }
            $StorageNode = clone $StorageNode;
            $StorageNode->ftppath = (string)$target['fdtRoot'];
            // For _folderUser(). Empty for a target in the node's own folder.
            $StorageNode->poolRoot = $poolRoot;
        }
        switch ($pathtype) {
            case 'Image':
            case 'image':
                $folder = (string)$StorageNode->ftppath;
                break;
            case 'Snapin':
            case 'snapin':
                $folder = (string)$StorageNode->snapinpath;
                break;
            default:
                // An unknown type has no folder on the node (#3643).
                return self::_outcome(self::FAILED, _('Skipping unsafe queued delete path'), false);
        }
        $filepath = rtrim(
            $folder,
            DS
        );
        $queued = str_replace('\\', '/', trim($path));
        // \.\.? matches a path component that is exactly
        // '.' or exactly '..'. The bare '.' case was the
        // gap: a snapin row could be persisted with
        // file='.' (snapinfileexist took any value), and
        // deleting it queued the snapin directory itself
        // for a root-level recursive delete on every
        // enabled node in the group (035 / 2.3.1).
        // Ordinary dotted names (pkg.tar.gz) are unaffected
        // -- the component must be only dots and bounded
        // by '/' or the string ends.
        $unsafe = $queued === ''
            || preg_match('#^/#', $queued)
            || preg_match('#(^|/)\\.\\.?(/|$)#', $queued);
        $isSnapin = 'snapin' === strtolower($pathtype);
        if (!$unsafe && !$isSnapin) {
            try {
                // A queue row can name a kept copy: a user with full access
                // can queue one, and an old image can have such a path. The
                // folder of a live image cannot be one.
                Image::assertNotReserved($queued, $exceptImageID > 0);
            } catch (\InvalidArgumentException $e) {
                $unsafe = true;
            }
        }
        if ($unsafe) {
            return self::_outcome(self::FAILED, _('Skipping unsafe queued delete path'), false);
        }
        // A node that holds only images can have no snapin folder. The image
        // folder is a required field.
        if ($isSnapin && '' === trim($folder)) {
            return self::_outcome(
                self::GONE,
                sprintf(_('Nothing to delete on %s: the storage node has no snapin folder.'), $StorageNode->name),
                false
            );
        }
        // The fault is in the node, not in the row: tried again when an admin
        // corrects the node. '/' is right for a chrooted SFTP user.
        if ('' === trim($folder) || in_array('..', StorageNode::pathParts($folder), true)) {
            return self::_outcome(
                self::FAILED,
                sprintf(
                    _('Not deleting %1$s on %2$s: the folder "%3$s" of the storage node is empty or has a .. part. Correct it in the settings of the node. Will retry on the next cycle.'),
                    $queued,
                    $StorageNode->name,
                    $folder
                ),
                true
            );
        }
        // Another snapin may name this file (#2949), or another
        // image use this folder, on this node or through another
        // one (#4176). Deleting it would leave that one with no
        // file. The queue row carries no object id, so every row
        // counts as another one. The row is still completed:
        // skipping is the answer.
        $live = static function () use ($queued, $storagegroupID, $StorageNode) {
            return Snapin::fileNamedByOtherAt(
                $queued,
                0,
                $storagegroupID,
                (string)$StorageNode->ip,
                trim((string)$StorageNode->snapinpath, '/')
            );
        };
        $binned = $anywhere = null;
        try {
            if ($isSnapin) {
                $other = $live();
                // One in Recently Deleted may need the files too.
                $binned = null !== $other ? null : RecycleBin::itemNeedingAt(
                    'snapin',
                    $queued,
                    $storagegroupID,
                    (string)$StorageNode->ip,
                    (string)$StorageNode->snapinpath,
                    $binNeeds
                );
                // Again: a restore between the two reads is in neither.
                $other = $other ?? $binned ?? $live()
                    ?? ($anywhere = self::userAnywhere('snapin', $queued, 0, $binNeeds));
            } else {
                $other = self::_folderUser($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $move);
            }
        } catch (\Throwable $e) {
            // Fail closed: no check, no delete. The row is tried
            // again (#3158).
            return self::_outcome(
                self::FAILED,
                sprintf(
                    $isSnapin
                        ? _('Not deleting snapin file %1$s on %2$s: could not check whether another snapin names it: %3$s')
                        : _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                    $queued,
                    $StorageNode->name,
                    $e->getMessage()
                ),
                true
            );
        }
        if (null !== $other && !$isSnapin) {
            return self::_folderStays($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $other);
        }
        if (null !== $anywhere) {
            return self::_outcome(
                self::USED,
                sprintf(
                    $anywhere['deleted']
                        ? _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) in Recently Deleted names the file %5$s. It can use this file, because two storage nodes can use the same folder. The delete waits until that snapin is restored or deleted for good.')
                        : _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) names the file %5$s. It can use this file, because two storage nodes can use the same folder. Before you delete the file by hand, check that the storage nodes of that snapin do not use the same folder.'),
                    $filepath . '/' . $queued,
                    $StorageNode->name,
                    $anywhere['name'],
                    $anywhere['id'],
                    $anywhere['path']
                ),
                $anywhere['deleted']
            );
        }
        if (null !== $binned) {
            // The row waits: a purge of that entry lets it
            // delete, and a restore ends it.
            return self::_outcome(
                self::USED,
                sprintf(
                    _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) in Recently Deleted still needs it.'),
                    $queued,
                    $StorageNode->name,
                    $binned['name'],
                    $binned['id']
                ),
                true
            );
        }
        if (null !== $other) {
            return self::_outcome(
                self::USED,
                sprintf(
                    _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) still names it.'),
                    $queued,
                    $StorageNode->name,
                    $other['name'],
                    $other['id']
                ),
                false
            );
        }
        $deleteFile = rtrim($filepath, DS) . DS . ltrim($queued, '/');
        $touched = false;
        try {
            if (!self::_connect($StorageNode)) {
                $why = self::$FOGSSH->failureText('');
                return self::_outcome(
                    self::FAILED,
                    sprintf(
                        "%s: %s.%s\n\t - %s.",
                        _('Failed to SSH to Storage Node Named'),
                        $StorageNode->name,
                        '' === $why ? '' : "\n\t - " . $why,
                        _('Will retry on the next cycle')
                    ),
                    true
                );
            }
            if ('' !== $poolRoot && !self::$FOGSSH->matchesCapturePool($poolRoot, rtrim($folder, '/'), (string)$target['fdtUUID'])) {
                throw new \RuntimeException(sprintf(_('Queued storage pool %s is unavailable or its UUID does not match.'), $poolRoot));
            }
            if ($move !== null) {
                $files = new ImageMoveFiles(self::$FOGSSH, static function (): void {});
                $facts = $files->poolFacts($move['source']);
                if ($facts['identity'] !== $move['sourceIdentity']) {
                    throw new \RuntimeException(_('The old storage pool identity changed after the move.'));
                }
                $destination = $files->poolFacts($move['destination']);
                if ($destination['identity'] !== $move['destinationIdentity']) {
                    throw new \RuntimeException(_('The new storage pool identity changed after the move.'));
                }
                if (!self::$FOGSSH->isGone($deleteFile)) {
                    self::$FOGSSH->assertCurrentMoveMounts($move['source']['path'], $move['source']['path'] . '/' . $queued);
                    $files->verifyCleanup($files->folder($move['source']['ftppath'], $queued), $move['manifest']);
                }
            }
            if (null !== $target
                && null !== ($other = self::_folderUser($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $move))
            ) {
                self::$FOGSSH->disconnect();
                return self::_folderStays($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $other);
            }
            if (!$isSnapin
                && null !== ($marker = self::_missingMarker($StorageNode))
                && self::$FOGSSH->isGone($deleteFile)
            ) {
                $outcome = self::_outcome(
                    self::FAILED,
                    sprintf(
                        _('No %1$s on %2$s (is the image disk mounted?), so FOG cannot tell whether %3$s is gone. Will retry on the next cycle.'),
                        $marker,
                        $StorageNode->name,
                        $deleteFile
                    ),
                    true
                );
            } elseif (self::$FOGSSH->isGone($deleteFile)) {
                // isGone(), not exists(): exists() follows a link, so
                // a dangling one read as absent and was never removed
                // (#2613). A dropped session is not "gone" either: the
                // delete below fails, and the row is retried (#3494).
                $outcome = self::_outcome(
                    self::GONE,
                    sprintf(
                        "%s: %s.\n\t - %s: %s.\n\t - %s.",
                        _('Nothing to do on Storage Node Named'),
                        $StorageNode->name,
                        _('File Path did not exist, but should have been'),
                        $deleteFile,
                        _('Skipping as there is nothing to do')
                    ),
                    false
                );
                // The file is gone on this node: so are its hashes.
                // A snapin is keyed by the realpath of snapinpath, so
                // a symlinked snapinpath keeps its rows (out of scope).
                FileHashCache::forgetUnder(
                    $StorageNode->id,
                    $deleteFile
                );
            } elseif (!$isSnapin
                && null !== ($inside = self::_copyInside($storagegroupID, $StorageNode, $queued, $deleteFile, $binNeeds, $exceptImageID))
            ) {
                $outcome = $inside;
            } elseif (null !== $target
                && null !== ($other = self::_folderUser($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $move))
            ) {
                self::$FOGSSH->disconnect();
                return self::_folderStays($queued, $storagegroupID, $StorageNode, $exceptImageID, $binNeeds, $other);
            } elseif (!self::_delete($deleteFile, $touched)) {
                // This branch was unreachable until FOGSSH::delete()
                // started answering with a bool: it returned $this,
                // which is always truthy, so every failed removal was
                // reported below as a successful one and the path was
                // dequeued regardless.
                $outcome = self::_outcome(
                    self::FAILED,
                    sprintf(
                        "%s: %s.\n\t -  %s: %s.\n\t - %s.",
                        _('Failed to remove File Path from Storage Node Named'),
                        $StorageNode->name,
                        _('File Path to delete was'),
                        $deleteFile,
                        _('Will retry on the next cycle')
                    ),
                    true
                );
                // delete() could not prove it gone, and it is not
                // seen either. This can stay so (a parent folder that
                // cannot be listed), so an admin must be able to tell
                // it from a refused delete and cancel the row (#3494).
                if (false === @self::$FOGSSH->sftp_lstat($deleteFile)) {
                    self::outall(
                        sprintf(
                            "\t - %s: %s.",
                            _('Cannot tell whether the path is gone'),
                            $deleteFile
                        )
                    );
                }
            } else {
                $outcome = self::_outcome(
                    self::DELETED,
                    sprintf(
                        "%s: %s.\n\t - %s: %s.",
                        _('File Path successfully removed from Storage Node Named'),
                        $StorageNode->name,
                        _('File Path removed was'),
                        $deleteFile
                    ),
                    false
                );
                FileHashCache::forgetUnder(
                    $StorageNode->id,
                    $deleteFile
                );
            }
            $stays = in_array($outcome['result'], [self::USED, self::FAILED], true);
            // The image of $exceptImageID is live: while its folder stays, so
            // do its kept copies.
            $kept = $isSnapin || ($stays && $exceptImageID > 0)
                ? null
                : self::_deleteKept($storagegroupID, $StorageNode, $deleteFile, $binNeeds, $exceptImageID, $touched);
            if (null !== $kept) {
                // The folder's own reason comes first, when it has one.
                $outcome = $stays ? ['retry' => true] + $outcome : $kept;
            }
            self::$FOGSSH->disconnect();
        } catch (\Throwable $e) {
            // One node that fails (SSH answers, SFTP does not)
            // must not end the pass: the next pass takes this row
            // first again, so no row after it would ever be done
            // (#3651).
            $outcome = self::_outcome(
                self::FAILED,
                sprintf(
                    "%s: %s.\n\t - %s\n\t - %s.",
                    _('Failed to remove File Path from Storage Node Named'),
                    $StorageNode->name,
                    $e->getMessage(),
                    _('Will retry on the next cycle')
                ),
                true
            );
            // Close the session, or the next node would get the
            // SFTP handle of this one.
            self::$FOGSSH->disconnect();
        }
        $outcome['touched'] = $touched;
        return $outcome;
    }
    /**
     * Runs the service
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->_onNode = NodeWrites::active();

        // What the last pass read about the image stores can be old.
        StoreUser::clear();
        // Before the queue, so a queue that is broken cannot skip it.
        $this->_runEngineJobs();
        try {
            // Before the queue too: its deletes ask for the IDs.
            StoreIdPass::run();
        } catch (\Throwable $e) {
            self::outall(sprintf(' * %s', $e->getMessage()));
        }
        $this->_commonOutput();
        // The next pass can be hours away, so leave no session open.
        StoreUser::clear();
        parent::serviceRun();
    }
}
