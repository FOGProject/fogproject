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
use FOG\Items\Snapin;
use FOG\Items\StorageNode;
use FOG\Managers\FileDeleteQueueManager;
use FOG\Router\Route;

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
     * Says why an image folder must stay: an image or an image store of the
     * same machine uses it, or another image has a path that overlaps it.
     *
     * The second one counts on any storage node (#4176). Two nodes with
     * different addresses can use one share, and FOG cannot tell. So the log
     * names the full folder, and an admin can delete it by hand after a check
     * of the storage nodes.
     *
     * @param string $path        the folder, relative to the node's ftppath
     * @param string $shown       the folder as the log line names it
     * @param int    $groupId     the group of the queue row
     * @param object $StorageNode the node
     *
     * @throws \Exception when that cannot be told, so the caller keeps the folder
     *
     * @return string|null the log line, or null to delete the folder
     */
    private static function _usedText($path, $shown, $groupId, $StorageNode)
    {
        $root = (string)$StorageNode->ftppath;
        $other = Image::folderUsedAt($path, $groupId, (string)$StorageNode->ip, $root);
        if (null !== $other) {
            return sprintf(
                0 === $other['id']
                    ? _('Not deleting image folder %1$s on %2$s: it is, or holds, the image store of storage node %3$s.')
                    : _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) still uses it.'),
                $shown,
                $StorageNode->name,
                $other['name'],
                $other['id']
            );
        }
        $other = Image::pathOverlap($path);
        return null === $other ? null : sprintf(
            _('Not deleting image folder %1$s on %2$s: image %3$s (id %4$d) has the image path %5$s. It can use these files, because two storage nodes can use the same folder. Before you delete the folder by hand, check that the storage nodes of that image do not use the same folder.'),
            rtrim($root, '/') . '/' . ltrim($path, '/'),
            $StorageNode->name,
            $other['name'],
            $other['id'],
            $other['path']
        );
    }
    /**
     * The same for a snapin file: another snapin names it at the address of
     * the node (#2949), or on any storage node (#4176).
     *
     * @param string $file        the file, relative to the node's snapinpath
     * @param int    $groupId     the group of the queue row
     * @param object $StorageNode the node
     *
     * @throws \Exception when that cannot be told, so the caller keeps the file
     *
     * @return string|null the log line, or null to delete the file
     */
    private static function _namedText($file, $groupId, $StorageNode)
    {
        $root = (string)$StorageNode->snapinpath;
        // 0: the queue row carries no object ID, so every snapin is another.
        $other = Snapin::fileNamedByOtherAt($file, 0, $groupId, (string)$StorageNode->ip, trim($root, '/'));
        if (null !== $other) {
            return sprintf(
                _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) still names it.'),
                $file,
                $StorageNode->name,
                $other['name'],
                $other['id']
            );
        }
        $other = Snapin::fileNamedAnywhere($file);
        return null === $other ? null : sprintf(
            _('Not deleting snapin file %1$s on %2$s: snapin %3$s (id %4$d) names the file %5$s. It can use this file, because two storage nodes can use the same folder. Before you delete the file by hand, check that the storage nodes of that snapin do not use the same folder.'),
            rtrim($root, '/') . '/' . ltrim($file, '/'),
            $StorageNode->name,
            $other['name'],
            $other['id'],
            $other['file']
        );
    }
    /**
     * Opens the SSH session to a node.
     *
     * @param object $StorageNode the node
     *
     * @return bool
     */
    private static function _connect($StorageNode)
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
     * the one of no image. This only logs: a node that cannot be read changes
     * nothing for the queue row.
     *
     * @param string $path        the image folder, relative to the ftppath
     * @param int    $groupId     the group of the queue row
     * @param object $StorageNode the node
     *
     * @return void
     */
    private static function _logLeftCopies($path, $groupId, $StorageNode)
    {
        $root = rtrim((string)$StorageNode->ftppath, '/') . '/';
        $path = trim($path, '/');
        $slash = strrpos($path, '/');
        $parent = false === $slash ? '' : substr($path, 0, $slash + 1);
        $left = [];
        try {
            if (!self::_connect($StorageNode)) {
                return;
            }
            foreach ((array)self::$FOGSSH->listDir(rtrim($root . $parent, '/')) as $name) {
                $copy = Image::keptName((string)$name, substr($path, strlen($parent)));
                if ($copy && $copy['image'] > 0
                    && null === Image::folderUsedAt($parent . $name, $groupId, (string)$StorageNode->ip, $root)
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
     * Deletes the copies that captures kept beside a deleted image folder on
     * a node (#3494). The folder that holds the image is listed, and only a
     * name that Image::keptName() knows goes. The queue row has no image ID,
     * so the ID in the name decides: a copy of an image that is still there
     * stays, whatever path it has now. So does a folder that an image has as
     * its own path.
     *
     * @param object $filedelete  the queue row
     * @param object $StorageNode the node; the session to it is open
     * @param string $deleteFile  the absolute path of the image folder
     *
     * @return bool false when one is still there or that cannot be told: the
     *              row stays queued
     */
    private function _deleteKept($filedelete, $StorageNode, $deleteFile)
    {
        $deleteFile = rtrim($deleteFile, '/');
        $slash = (int)strrpos($deleteFile, '/');
        $parent = substr($deleteFile, 0, $slash);
        $names = self::$FOGSSH->listDir($parent);
        if (null === $names) {
            if (self::$FOGSSH->isGone($parent)) {
                return true;
            }
            self::outall(
                sprintf(
                    _('Cannot list %1$s on %2$s, so FOG cannot tell whether older copies of the image are there. Will retry on the next cycle.'),
                    '' === $parent ? '/' : $parent,
                    $StorageNode->name
                )
            );
            return false;
        }
        $root = rtrim((string)$StorageNode->ftppath, '/') . '/';
        $done = true;
        foreach ($names as $name) {
            if (null === Image::keptName((string)$name, substr($deleteFile, $slash + 1))) {
                continue;
            }
            $copy = $parent . '/' . $name;
            try {
                $used = self::_usedText(substr($copy, strlen($root)), $copy, (int)$filedelete->storagegroupID, $StorageNode);
            } catch (\Throwable $e) {
                // Fail closed: no check, no delete.
                self::outall(
                    sprintf(
                        _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                        $copy,
                        $StorageNode->name,
                        $e->getMessage()
                    )
                );
                $done = false;
                continue;
            }
            if (null !== $used) {
                self::outall($used);
                continue;
            }
            $gone = self::$FOGSSH->delete($copy);
            self::outall(
                sprintf(
                    $gone
                        ? _('Older copy of the image removed from %1$s: %2$s')
                        : _('Failed to remove an older copy of the image from %1$s: %2$s. Will retry on the next cycle.'),
                    $StorageNode->name,
                    $copy
                )
            );
            $done = $done && $gone;
        }
        return $done;
    }
    /**
     * Says why an image folder must stay: it holds a kept copy of an image
     * that still exists (Image::keptCopyInside(), #3531).
     *
     * @param object $StorageNode the node, with the SSH session open
     * @param string $queued      the path of the queue row
     * @param string $deleteFile  the full path of the folder
     *
     * @return array|null ['text' => the log line, 'retry' => bool, true when
     *                    the folder could not be read]; null to delete it
     */
    private function _copyInside($StorageNode, $queued, $deleteFile)
    {
        try {
            $copy = Image::keptCopyInside(self::$FOGSSH, $deleteFile);
        } catch (\Throwable $e) {
            // Fail closed: no check, no delete.
            return [
                'text' => sprintf(
                    _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                    $queued,
                    $StorageNode->name,
                    $e->getMessage()
                ),
                'retry' => true
            ];
        }
        return null === $copy ? null : [
            'text' => sprintf(
                _('Not deleting image folder %1$s on %2$s: %3$s in it is a kept copy of image %4$s (id %5$d).'),
                $queued,
                $StorageNode->name,
                $copy['path'],
                $copy['name'],
                $copy['id']
            ),
            'retry' => false
        ];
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
    private function _missingMarker($StorageNode)
    {
        $marker = rtrim((string)$StorageNode->ftppath, '/') . '/.mntcheck';
        $stat = @self::$FOGSSH->sftp_stat($marker);
        $isFile = is_array($stat) && 0100000 === ((int)($stat['mode'] ?? 0) & 0170000);
        return $isFile ? null : $marker;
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
            $currTime = time();
            $open = array_map(
                'intval',
                array_merge((array)self::getQueuedStates(), [self::getProgressState()])
            );
            foreach ($filedeletes->data as $filedelete) {
                // The list was read once, before the first delete. A row that
                // was removed, canceled or finished since is left alone: its
                // save would throw and end the pass (#3489), and its file is
                // no longer to be deleted.
                $Queued = new FileDeleteQueue($filedelete->id);
                if (!$Queued->isValid()
                    || !in_array((int)$Queued->get('stateID'), $open, true)
                ) {
                    continue;
                }
                $stored = (string)$Queued->get('createdTime');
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
                // Only while the row is still open: an upload of a file with
                // this name can cancel it after the read above, and a plain
                // save would undo that and delete the new file.
                if (!(new FileDeleteQueueManager())->claim((int)$filedelete->id)) {
                    continue;
                }
                // Read again: a model saves only what differs from what it read,
                // so the row could not go back to queued below.
                $Task = new FileDeleteQueue($filedelete->id);
                $StorageNodes = Route::getList(
                    'storagenode',
                    [
                        'storagegroupID' => $filedelete->storagegroupID,
                        'isEnabled' => 1
                    ]
                );
                // A node that still holds the file keeps the row queued (#3007).
                $unfinished = false;
                foreach ($StorageNodes as $StorageNode) {
                    switch ($filedelete->pathtype) {
                        case 'Image':
                        case 'image':
                            $filepath = $StorageNode->ftppath;
                            break;
                        case 'Snapin':
                        case 'snapin':
                            $filepath = $StorageNode->snapinpath;
                            break;
                    }
                    $filepath = rtrim(
                        $filepath,
                        DS
                    );
                    $queued = str_replace('\\', '/', trim((string)$filedelete->path));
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
                    if ($queued === ''
                        || preg_match('#^/#', $queued)
                        || preg_match('#(^|/)\\.\\.?(/|$)#', $queued)
                    ) {
                        self::outall(_('Skipping unsafe queued delete path'));
                        continue;
                    }
                    // Another snapin may name this file (#2949), or another
                    // image use this folder, on this node or through another
                    // one (#4176). Deleting it would leave that one with no
                    // file. The queue row carries no object id, so every row
                    // counts as another one. The row is still completed below:
                    // skipping is the answer.
                    $isSnapin = 'snapin' === strtolower((string)$filedelete->pathtype);
                    try {
                        $used = $isSnapin
                            ? self::_namedText($queued, (int)$filedelete->storagegroupID, $StorageNode)
                            : self::_usedText($queued, $queued, (int)$filedelete->storagegroupID, $StorageNode);
                    } catch (\Throwable $e) {
                        // Fail closed: no check, no delete.
                        self::outall(
                            sprintf(
                                $isSnapin
                                    ? _('Not deleting snapin file %1$s on %2$s: could not check whether another snapin names it: %3$s')
                                    : _('Not deleting image folder %1$s on %2$s: could not check whether another image uses it: %3$s'),
                                $queued,
                                $StorageNode->name,
                                $e->getMessage()
                            )
                        );
                        // The row is tried again (#3158).
                        $unfinished = true;
                        continue;
                    }
                    if (null !== $used) {
                        self::outall($used);
                        if (!$isSnapin) {
                            self::_logLeftCopies($queued, (int)$filedelete->storagegroupID, $StorageNode);
                        }
                        continue;
                    }
                    $deleteFile = rtrim($filepath, DS) . DS . ltrim($queued, '/');
                    try {
                        if (!self::_connect($StorageNode)) {
                            self::outall(
                                sprintf(
                                    "%s: %s.\n\t - %s.",
                                    _('Failed to SSH to Storage Node Named'),
                                    $StorageNode->name,
                                    _('Will retry on the next cycle')
                                )
                            );
                            $unfinished = true;
                            continue;
                        } elseif (!$isSnapin
                            && null !== ($marker = $this->_missingMarker($StorageNode))
                            && self::$FOGSSH->isGone($deleteFile)
                        ) {
                            self::outall(
                                sprintf(
                                    _('No %1$s on %2$s (is the image disk mounted?), so FOG cannot tell whether %3$s is gone. Will retry on the next cycle.'),
                                    $marker,
                                    $StorageNode->name,
                                    $deleteFile
                                )
                            );
                            $unfinished = true;
                        } elseif (self::$FOGSSH->isGone($deleteFile)) {
                            // isGone(), not exists(): exists() follows a link, so
                            // a dangling one read as absent and was never removed
                            // (#2613). A dropped session is not "gone" either: the
                            // delete below fails, and the row is retried (#3494).
                            self::outall(
                                sprintf(
                                    "%s: %s.\n\t - %s: %s.\n\t - %s.",
                                    _('Nothing to do on Storage Node Named'),
                                    $StorageNode->name,
                                    _('File Path did not exist, but should have been'),
                                    $deleteFile,
                                    _('Skipping as there is nothing to do')
                                )
                            );
                            // The file is gone on this node: so are its hashes.
                            // A snapin is keyed by the realpath of snapinpath, so
                            // a symlinked snapinpath keeps its rows (out of scope).
                            FileHashCache::forgetUnder(
                                $StorageNode->id,
                                $deleteFile
                            );
                        } elseif (!$isSnapin
                            && null !== ($inside = $this->_copyInside($StorageNode, $queued, $deleteFile))
                        ) {
                            self::outall($inside['text']);
                            $unfinished = $unfinished || $inside['retry'];
                        } elseif (!self::$FOGSSH->delete($deleteFile)) {
                            // This branch was unreachable until FOGSSH::delete()
                            // started answering with a bool: it returned $this,
                            // which is always truthy, so every failed removal was
                            // reported below as a successful one and the path was
                            // dequeued regardless.
                            self::outall(
                                sprintf(
                                    "%s: %s.\n\t -  %s: %s.\n\t - %s.",
                                    _('Failed to remove File Path from Storage Node Named'),
                                    $StorageNode->name,
                                    _('File Path to delete was'),
                                    $deleteFile,
                                    _('Will retry on the next cycle')
                                )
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
                            $unfinished = true;
                        } else {
                            self::outall(
                                sprintf(
                                    "%s: %s.\n\t - %s: %s.",
                                    _('File Path successfully removed from Storage Node Named'),
                                    $StorageNode->name,
                                    _('File Path removed was'),
                                    $deleteFile
                                )
                            );
                            FileHashCache::forgetUnder(
                                $StorageNode->id,
                                $deleteFile
                            );
                        }
                        if (!$isSnapin && !$this->_deleteKept($filedelete, $StorageNode, $deleteFile)) {
                            $unfinished = true;
                        }
                        if (!self::$FOGSSH->disconnect()) {
                            continue;
                        }
                    } catch (\Throwable $e) {
                        // One node that fails (SSH answers, SFTP does not)
                        // must not end the pass: the next pass takes this row
                        // first again, so no row after it would ever be done
                        // (#3651).
                        self::outall(
                            sprintf(
                                "%s: %s.\n\t - %s\n\t - %s.",
                                _('Failed to remove File Path from Storage Node Named'),
                                $StorageNode->name,
                                $e->getMessage(),
                                _('Will retry on the next cycle')
                            )
                        );
                        // Close the session, or the next node would get the
                        // SFTP handle of this one.
                        self::$FOGSSH->disconnect();
                        $unfinished = true;
                    }
                }
                // The deletes take time. A row removed meanwhile stays gone, and
                // one canceled meanwhile does not go back to the queue.
                $Now = new FileDeleteQueue($filedelete->id);
                if (!$Now->isValid()
                    || ($unfinished && (int)$Now->get('stateID') !== (int)self::getProgressState())
                ) {
                    continue;
                }
                if ($unfinished) {
                    // The next cycle retries. A node already cleaned answers
                    // "Nothing to do", or waits for its .mntcheck (#3682).
                    self::outall(
                        _(' * Kept in the queue: at least one storage node still holds the file.')
                    );
                    $Task
                        ->set('stateID', self::getQueuedState())
                        ->save();
                    continue;
                }
                $Task
                    ->set('completedTime', self::storageNow())
                    ->set('stateID', self::getCompleteState())
                    ->save();
            }
        } catch (\Exception $e) {
            self::outall($e->getMessage());
        }
    }
    /**
     * Runs the service
     *
     * @return void
     */
    public function serviceRun()
    {
        $this->_commonOutput();
        parent::serviceRun();
    }
}
