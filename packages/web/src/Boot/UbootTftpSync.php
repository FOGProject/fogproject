<?php
/**
 * Materializes UbootBootMenu's output as TFTP-served files
 *
 * PHP version 7.4+
 *
 * @category UbootTftpSync
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\TaskHandling\TaskOrder;

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\MACAddress;
use FOG\Router\Route;

/**
 * Materializes UbootBootMenu's output as TFTP-served files
 *
 * service/uboot/boot.php answers a board's HTTP GET the moment it asks --
 * computed live, nothing stored. A board whose U-Boot has no `wget` (no
 * CONFIG_CMD_WGET) cannot ask that question at all; the only thing it can do
 * is TFTP, and U-Boot's `pxe get` speaks a fixed, un-configurable convention
 * for that: fetch pxelinux.cfg/01-<mac, dash-separated, lowercase> from
 * whatever TFTP root it booted from. That is a real file that has to exist
 * before the board looks for it, which is the one thing FOG's live-computed
 * design was built to avoid -- see forums topic 18229 for the board that
 * made this necessary and UbootBootMenu's class doc for the design this
 * sits beside rather than inside.
 *
 * The write target is pxelinux.cfg under FOG_TFTP_ROOT_DIR -- the directory
 * tftpd actually serves (its chroot), NOT FOG_TFTP_PXE_KERNEL_DIR, which is
 * the HTTP-served kernel directory and invisible to a chrooted tftpd -- over
 * SSH/SFTP (FOG_TFTP_HOST + FOG_TFTP_FTP_USERNAME/PASSWORD), the same
 * mechanism FOGPage.php's kernel-upload action already uses for the same
 * reason: the TFTP root can be a remote storage node, not the web server.
 *
 * The kernel and init the file names go there too. U-Boot's pxe code
 * fetches every `kernel`/`initrd` line through the same TFTP getter as the
 * config, relative to the DHCP bootfile's directory; it has no HTTP path
 * at all (boot/pxe_utils.c). So the document is rendered with
 * fog-uboot/<name> paths, and the bytes those names resolve to are copied
 * from FOG_TFTP_PXE_KERNEL_DIR into fog-uboot/ beside pxelinux.cfg/. The
 * TFTP root itself is root-owned: the installer gives the storage account
 * only these two directories, so nothing here writes at the root. A file
 * is copied once, and again only when the size no longer matches, so a
 * kernel update from the web UI reaches wget-less boards on the next task
 * or reconcile.
 *
 * Two ways this gets called, both intentionally cheap for the common case
 * where nothing here is in use at all (no hosts with MACs, or a fleet with
 * no wget-less boards): a direct call at the moment a task is queued,
 * completed, or canceled (materialize()/remove(), and the *Many() batch
 * forms for a group action queuing or canceling many hosts at once, so
 * that queuing a 100-host group task opens one SSH session rather than
 * 100), and reconcile() -- run periodically by
 * Service/TaskScheduler.php -- which re-derives "who should have a file"
 * from the database the same way the boot menus do and corrects anything
 * the direct calls missed: a crash between a task save and the write, a
 * host deleted mid-task, a call site this file does not yet reach. The
 * direct calls are the latency fix; reconcile() is what makes staleness
 * bounded rather than permanent.
 *
 * Every public entry point catches its own failures and reports them
 * through self::logFault() rather than throwing. An unreachable TFTP host
 * must never break queuing, canceling, or completing a task -- those
 * matter far more than this file being current for the one fleet that
 * needs it, and reconcile() will catch up once the TFTP host is reachable
 * again.
 *
 * @category UbootTftpSync
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UbootTftpSync extends FOGBase
{
    /**
     * Filename this convention expects for a MAC, minus the directory.
     *
     * @var string
     */
    const NAME_PATTERN = '/^01(-[0-9a-f]{2}){6}$/';

    /**
     * Connects to the TFTP host and makes sure pxelinux.cfg/ exists there.
     *
     * @return string the remote pxelinux.cfg directory, no trailing slash
     *
     * @throws \Exception when the SSH connection fails
     */
    /**
     * Boot files already confirmed present in the TFTP root during this
     * connection, so reconcile() stats each once, not once per host.
     *
     * @var array<string, true>
     */
    private static $_staged = [];

    /**
     * Whether the fog-uboot directory is confirmed present during this
     * connection, so it is checked once, not once per file.
     *
     * @var bool
     */
    private static $_stageDirReady = false;

    /**
     * The hosts to sync at release(), or null when nothing is held (#3413).
     *
     * @var int[]|null
     */
    private static $_held = null;

    /**
     * Nested task and multicast locks can both defer work in one request.
     *
     * @var int
     */
    private static $_holdDepth = 0;

    /**
     * Holds the work of materializeMany() and removeMany() until release().
     *
     * For a caller with a database lock: a slow TFTP server must not make
     * the next caller wait for that lock (#3413).
     *
     * @return void
     */
    public static function hold()
    {
        ++self::$_holdDepth;
        self::$_held = self::$_held ?? [];
    }

    /**
     * Does the held work. removeMany() serves both kinds: it deletes the
     * file of each host and writes it again for a host with a live task.
     *
     * @return void
     */
    public static function release()
    {
        if (self::$_holdDepth > 0 && --self::$_holdDepth > 0) {
            return;
        }
        $hostIDs = (array)self::$_held;
        self::$_held = null;
        self::removeMany($hostIDs);
    }

    private static function _connect()
    {
        self::$_staged = [];
        self::$_stageDirReady = false;
        list($tftpHost, $tftpUser, $tftpPass, $tftpRoot) = self::getSetting(
            [
                'FOG_TFTP_HOST',
                'FOG_TFTP_FTP_USERNAME',
                'FOG_TFTP_FTP_PASSWORD',
                'FOG_TFTP_ROOT_DIR',
            ]
        );
        self::$FOGSSH->username = $tftpUser;
        self::$FOGSSH->password = $tftpPass;
        self::$FOGSSH->host = $tftpHost;
        if (!self::$FOGSSH->connect()) {
            throw new \Exception(
                self::$FOGSSH->failureText(_('Unable to connect to TFTP server over SSH'))
            );
        }
        $dir = '/' . trim((string)$tftpRoot, '/') . '/pxelinux.cfg';
        if (!self::$FOGSSH->exists($dir)) {
            self::$FOGSSH->sftp_mkdir($dir);
        }

        return $dir;
    }

    /**
     * Every pxelinux.cfg filename a host's registered MACs resolve to.
     *
     * More than one when a host has more than one NIC: whichever one it
     * boots from has to find a file, and they are all the same host with
     * the same task, so they all get the same content.
     *
     * @param Host $Host the host to name files for
     *
     * @return string[]
     */
    private static function _pxeFileNames(Host $Host)
    {
        $names = [];
        $macs = (array)$Host->getMyMacs();
        // A failed query also answers an empty list. Read as "this host has
        // no file", that would cost a host its file.
        if (false !== self::$DB->error) {
            throw new \Exception(_('Unable to list the MAC addresses of a host'));
        }
        foreach ($macs as $rawMac) {
            $mac = new MACAddress($rawMac);
            if (!$mac->isValid()) {
                continue;
            }
            $names[] = '01-' . strtolower(str_replace(':', '-', (string)$mac));
        }

        return array_values(array_unique($names));
    }

    /**
     * Writes one file's worth of content to the TFTP host.
     *
     * FOGSSH::put() reads from a local path, not a string, so this is a
     * temp-file-and-upload every time -- there is no smaller primitive for
     * "send these bytes" over the sftp wrapper the rest of FOG already
     * uses for this same TFTP host.
     *
     * chmod's 0644 afterward for the same reason FOGPage.php's kernel-upload
     * path already does: an SFTP PUT's resulting permissions follow the
     * server's own umask, not FOG's, and a TFTP daemon reading as a
     * different user than the SFTP login has no way to negotiate that --
     * it either has read access or it does not. Parity with the existing
     * upload path, not a confirmed fix for any specific report.
     *
     * @param string $remotePath the full remote path to write
     * @param string $content    the bytes to write there
     *
     * @return void
     */
    private static function _write($remotePath, $content)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'uboot-tftp-');
        file_put_contents($tmp, $content);
        try {
            self::$FOGSSH->put($tmp, $remotePath);
            self::$FOGSSH->sftp_chmod($remotePath, 0644);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Copies the kernel and init a rendered document names into fog-uboot/
     * under the TFTP root, when they are not already there at the same size.
     *
     * The files go to fog-uboot/ beside pxelinux.cfg/, not to the root,
     * because the TFTP root itself is root-owned: the installer gives the
     * storage account only those two directories.
     *
     * Reads the local copy from FOG_TFTP_PXE_KERNEL_DIR, which is where the
     * Kernel Update page and the installer put it. A setup whose kernel
     * directory is not on this web server has no local file to read, and
     * that throws rather than writing nothing: the callers already log
     * every failure here to the fault log, and a board finding
     * `File not found` for a kernel that FOG quietly never staged would be
     * the silent failure this class exists to avoid.
     *
     * Size is the change detector, not a hash: it is one sftp stat against
     * one local stat, and a kernel or init replaced by a different build is
     * a different size in practice. The cost of a false "unchanged" is one
     * stale kernel until the next upload; the cost of hashing 80 MB over
     * sftp on every task would be paid by every host, every time.
     *
     * @param string   $root  the TFTP root (parent of pxelinux.cfg/)
     * @param string[] $files basenames to stage
     *
     * @return void
     *
     * @throws \Exception when a named file is not in the local kernel dir
     */
    private static function _stageBootFiles($root, array $files)
    {
        $kernelDir = rtrim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'), '/');
        $remoteDir = $root . '/' . UbootBootMenu::TFTP_FILE_DIR;
        // Made here, as _connect() does for pxelinux.cfg, in case the
        // installer has not created it yet. Once per connection, not per file.
        if (!self::$_stageDirReady) {
            if (!self::$FOGSSH->exists($remoteDir)) {
                self::$FOGSSH->sftp_mkdir($remoteDir);
            }
            self::$_stageDirReady = true;
        }
        foreach ($files as $name) {
            if ('' === $name || isset(self::$_staged[$name])) {
                continue;
            }
            $local = $kernelDir . '/' . $name;
            if (!is_file($local)) {
                throw new \Exception(
                    sprintf(
                        _('U-Boot TFTP sync: %s is not in %s, so a board booting over TFTP cannot fetch it'),
                        $name,
                        $kernelDir
                    )
                );
            }
            $remote = $remoteDir . '/' . $name;
            $stat = self::$FOGSSH->exists($remote) ?
                self::$FOGSSH->sftp_stat($remote) :
                false;
            if (!is_array($stat) || ($stat['size'] ?? -1) !== filesize($local)) {
                self::$FOGSSH->put($local, $remote);
                self::$FOGSSH->sftp_chmod($remote, 0644);
            }
            self::$_staged[$name] = true;
        }
    }

    /**
     * Renders and writes (or removes) one host's pxelinux.cfg files.
     *
     * @param string $dir  the remote pxelinux.cfg directory
     * @param Host   $Host the host to sync
     *
     * @return void
     */
    private static function _syncOne($dir, Host $Host)
    {
        $names = self::_pxeFileNames($Host);
        if (!$names) {
            return;
        }
        if ($Host->isValid() && TaskOrder::next($Host)->isValid()) {
            // Render-only: the task keeps its recorded node (#2991).
            $built = UbootBootMenu::buildForHost($Host, true, true);
            self::_stageBootFiles(dirname($dir), $built['files']);
            foreach ($names as $name) {
                self::_write($dir . '/' . $name, $built['content']);
            }
        } else {
            self::_clear($dir, $names);
        }
    }

    /**
     * Syncs one host of a batch. A failure is logged with the host and does
     * not reach the caller, so it does not cost the other hosts their file
     * (#3413). The failed host is left with no file: an old one can describe
     * an ended task.
     *
     * @param string $dir    the remote pxelinux.cfg directory
     * @param int    $hostID the host to sync
     * @param string $caller the batch method, for the log line
     *
     * @return void
     */
    private static function _syncOrClear($dir, $hostID, $caller)
    {
        try {
            self::_syncOne($dir, new Host($hostID));
        } catch (\Throwable $e) {
            self::_logHostFault($caller, $hostID, $e);
            try {
                self::_clear($dir, self::_pxeFileNames(new Host($hostID)));
            } catch (\Throwable $e) {
                self::_logHostFault($caller, $hostID, $e);
            }
        }
    }

    /**
     * Logs why one host of a batch failed.
     *
     * @param string     $caller the batch method
     * @param int        $hostID the host
     * @param \Throwable $e      the failure
     *
     * @return void
     */
    private static function _logHostFault($caller, $hostID, \Throwable $e)
    {
        self::logFault(
            sprintf(
                'UbootTftpSync::%s: host %d: %s',
                $caller,
                $hostID,
                $e->getMessage()
            )
        );
    }

    /**
     * Deletes the named files that exist.
     *
     * @param string   $dir   the remote pxelinux.cfg directory
     * @param string[] $names the file names
     *
     * @return void
     */
    private static function _clear($dir, array $names)
    {
        foreach ($names as $name) {
            $path = $dir . '/' . $name;
            if (self::$FOGSSH->exists($path)) {
                self::$FOGSSH->unlinkFile($path);
            }
        }
    }

    /**
     * Materializes the current tasking for one host.
     *
     * @param Host $Host the host that was just tasked
     *
     * @return void
     */
    public static function materialize(Host $Host)
    {
        self::materializeMany([$Host->get('id')]);
    }

    /**
     * Removes one host's tasking files -- its task completed, failed, or
     * was canceled.
     *
     * @param Host $Host the host whose task just ended
     *
     * @return void
     */
    public static function remove(Host $Host)
    {
        self::removeMany([$Host->get('id')]);
    }

    /**
     * Materializes many hosts in one SSH session.
     *
     * The batched form a group task queue uses: queuing 100 hosts at once
     * opens one SSH connection here, not 100 inside the request that
     * queued them.
     *
     * @param int[] $hostIDs the hosts that were just tasked
     *
     * @return void
     */
    public static function materializeMany(array $hostIDs)
    {
        $hostIDs = array_values(array_unique(array_filter($hostIDs)));
        if (!$hostIDs) {
            return;
        }
        if (null !== self::$_held) {
            self::$_held = array_merge(self::$_held, $hostIDs);
            return;
        }
        try {
            $dir = self::_connect();
            foreach ($hostIDs as $hostID) {
                self::_syncOrClear($dir, $hostID, 'materializeMany');
            }
            self::$FOGSSH->disconnect();
        } catch (\Throwable $e) {
            self::logFault('UbootTftpSync::materializeMany: ' . $e->getMessage());
        }
    }

    /**
     * Removes many hosts' tasking files in one SSH session.
     *
     * A host has one file but can have more than one live task. When the
     * ended task was not its last, the file is written again for the one
     * that is left (#3406). It is not simply kept: it can describe the
     * ended task.
     *
     * @param int[] $hostIDs the hosts whose tasks just ended
     *
     * @return void
     */
    public static function removeMany(array $hostIDs)
    {
        $hostIDs = array_values(array_unique(array_filter($hostIDs)));
        if (!$hostIDs) {
            return;
        }
        if (null !== self::$_held) {
            self::$_held = array_merge(self::$_held, $hostIDs);
            return;
        }
        try {
            $dir = self::_connect();
            // Every read comes before the first delete: a failed one must
            // not cost a host with a live task its file.
            $names = [];
            foreach ($hostIDs as $hostID) {
                $names[] = self::_pxeFileNames(new Host($hostID));
            }
            // Plain SQL: Route::getIds() would add the caller's site scope.
            $live = self::$DB->query(
                'SELECT DISTINCT `taskHostID` FROM `tasks`'
                . ' WHERE `taskHostID` IN ('
                . implode(',', array_map('intval', $hostIDs)) . ')'
                . ' AND `taskStateID` IN ('
                . implode(
                    ',',
                    array_map(
                        'intval',
                        self::fastmerge(
                            self::getQueuedStates(),
                            (array)self::getProgressState()
                        )
                    )
                ) . ')'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (false !== self::$DB->error) {
                throw new \Exception(_('Unable to list the active tasks'));
            }
            self::_clear($dir, array_merge(...$names));
            foreach (array_column((array)$live, 'taskHostID') as $hostID) {
                self::_syncOrClear($dir, $hostID, 'removeMany');
            }
            self::$FOGSSH->disconnect();
        } catch (\Throwable $e) {
            self::logFault('UbootTftpSync::removeMany: ' . $e->getMessage());
        }
    }

    /**
     * Re-derives every pxelinux.cfg file from the database and corrects
     * whatever is wrong: writes what is missing, deletes what should not
     * be there. Run periodically by Service/TaskScheduler.php.
     *
     * This is the safety net under materialize()/remove(): anything they
     * missed (a crash between a task save and the write, a call site this
     * file does not reach, a host deleted mid-task) is wrong for at most
     * one reconcile cycle, not forever.
     *
     * @return void
     */
    public static function reconcile()
    {
        try {
            $dir = self::_connect();
            $activeHostIDs = array_values(
                array_unique(
                    Route::getIds(
                        'task',
                        [
                            'stateID' => self::fastmerge(
                                self::getQueuedStates(),
                                (array)self::getProgressState()
                            ),
                        ],
                        'hostID'
                    )
                )
            );
            // getIds() answers a failed query with an empty list. Read as
            // "no active task", that would delete the file of every host.
            if (false !== self::$DB->error) {
                throw new \Exception(_('Unable to list the active tasks'));
            }
            $keep = [];
            foreach ($activeHostIDs as $hostID) {
                // Outside the per-host catch: without this host's file names
                // the cleanup below cannot tell which files to leave.
                $Host = new Host($hostID);
                $names = self::_pxeFileNames($Host);
                if (!$names) {
                    continue;
                }
                // One host that cannot be rendered must not cost the others
                // their file (#3413). Its own is not in $keep, so the
                // cleanup below deletes it.
                try {
                    // Render-only: the task keeps its recorded node (#2991).
                    $built = UbootBootMenu::buildForHost($Host, true, true);
                    try {
                        self::_stageBootFiles(dirname($dir), $built['files']);
                    } catch (\Throwable $e) {
                        // The kernel is shared, so this fails for every host
                        // at once. The files already there still boot.
                        $keep += array_fill_keys($names, true);
                        throw $e;
                    }
                    foreach ($names as $name) {
                        self::_write($dir . '/' . $name, $built['content']);
                        $keep[$name] = true;
                    }
                } catch (\Throwable $e) {
                    self::_logHostFault('reconcile', $hostID, $e);
                }
            }
            foreach (self::$FOGSSH->scanFilesystem($dir) as $path) {
                $name = basename($path);
                // Only ever touch files this class's own naming convention
                // produced -- anything else in pxelinux.cfg/ is not ours to
                // judge, let alone delete. That includes a sub-folder: this
                // class writes only $dir/$name, and scanFilesystem() walks
                // the whole tree.
                if ($path !== rtrim($dir, '/') . '/' . $name) {
                    continue;
                }
                if (!preg_match(self::NAME_PATTERN, $name)) {
                    continue;
                }
                if (!isset($keep[$name])) {
                    self::$FOGSSH->unlinkFile($path);
                }
            }
            self::$FOGSSH->disconnect();
        } catch (\Throwable $e) {
            self::logFault('UbootTftpSync::reconcile: ' . $e->getMessage());
        }
    }
}
