<?php
/**
 * The proof that an image is in one folder on two nodes (#4248).
 *
 * PHP version 7.4+
 *
 * @category StoreProof
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * Two nodes are attached to one store (StoreAttachments). That was true at the
 * moment of the attachment, and a disk can change later behind the same path.
 * So before FOG skips a copy, this class makes a file in the folder of the image
 * here and looks for it on the target.
 *
 * The file goes into the folder of the image, not into the top of the store: on
 * one of the nodes that folder can be a link, or a mount of its own. Then the
 * two stores are one and the two images are not. A link or a mount deeper inside
 * the folder is not seen. FOG makes no such folders.
 *
 * Every doubt is a no, and no answer is kept.
 *
 * @category StoreProof
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreProof extends FOGBase
{
    /**
     * Seconds after which a probe file is one that a killed service left.
     *
     * @var int
     */
    const OLD = 3600;
    /**
     * Seconds that one command of the storage account can take.
     *
     * @var int
     */
    const LIMIT = 10;
    /**
     * When this process logged each text. logFaultOnce() reads only the end of
     * the log.
     *
     * @var array<string, int>
     */
    private static $_logged = [];

    /**
     * Whether the folder of an image on this machine is the folder of the image
     * on a target, on one image store. It throws nothing.
     *
     * @param object   $session   the open FTP session of the target. Only its
     *                            exists() is used
     * @param int      $nodeA     this node
     * @param string   $storeA    the FTP folder of its store, for the record
     * @param string   $folderA   the folder of the image on this machine
     * @param int      $nodeB     the target
     * @param string   $storeB    the FTP folder of its store, for the record
     * @param string   $folderB   the folder of the image, as $session names it
     * @param string[] $asAccount the start of a command that runs as the storage
     *                            account, up to "--"
     * @param array    $env       the environment of that command
     *
     * @return bool true only when the file was seen on the target
     */
    public static function isSame(
        object $session,
        int $nodeA,
        string $storeA,
        string $folderA,
        int $nodeB,
        string $storeB,
        string $folderB,
        array $asAccount,
        array $env
    ): bool {
        $isWritten = false;
        try {
            if (!StorePlaces::isAttachedTogether($nodeA, $storeA, $nodeB, $storeB)) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
        try {
            self::_removeOld($folderA, $asAccount, $env);
            $name = StoreId::probeName();
            try {
                $isWritten = self::_make("$folderA/$name", $asAccount, $env);
                if ($isWritten && self::_isSeen($session, '/' . trim($folderB, '/') . '/' . $name)) {
                    return true;
                }
            } finally {
                self::_remove("$folderA/$name", $asAccount, $env);
            }
        } catch (\Throwable $e) {
            // No proof. The log line below has the step that failed.
        }
        self::_log($isWritten, $nodeA, $storeA, $nodeB, $storeB);
        return false;
    }

    /**
     * Removes the probe files that a killed service left in a folder.
     *
     * @return void
     */
    private static function _removeOld(string $folder, array $asAccount, array $env): void
    {
        foreach (@scandir($folder) ?: [] as $name) {
            if (!StoreId::isProbeName($name)) {
                continue;
            }
            $stat = @lstat("$folder/$name");
            if (false !== $stat && $stat['mtime'] < time() - self::OLD) {
                self::_remove("$folder/$name", $asAccount, $env);
            }
        }
    }

    /**
     * Makes an empty file. A NAS share with root_squash takes no file from root,
     * so the storage account tries it then.
     *
     * @return bool whether the file is there. The exit status of the command
     *              proves nothing: the daemon can reap the child first
     */
    private static function _make(string $file, array $asAccount, array $env): bool
    {
        $stream = @fopen($file, 'x');
        if (false !== $stream) {
            fclose($stream);
            return true;
        }
        self::_run(array_merge($asAccount, ['touch', $file]), $env);
        clearstatcache();
        return false !== @lstat($file);
    }

    /**
     * Removes a probe file. The storage account tries it too when root cannot,
     * also when root does not see the file: a command that was stopped can have
     * made it, and a share can hide it from root.
     *
     * @return void
     */
    private static function _remove(string $file, array $asAccount, array $env): void
    {
        if (!@unlink($file)) {
            self::_run(array_merge($asAccount, ['rm', '-f', $file]), $env);
        }
    }

    /**
     * Runs a command with no shell, for LIMIT seconds at most.
     *
     * @param string[] $command the command and its arguments
     * @param array    $env     its environment
     *
     * @return void
     */
    private static function _run(array $command, array $env): void
    {
        $null = ['file', '/dev/null', 'r+'];
        $proc = @proc_open($command, [$null, $null, $null], $pipes, '/', $env);
        if (!is_resource($proc)) {
            return;
        }
        $end = microtime(true) + self::LIMIT;
        while (proc_get_status($proc)['running']) {
            if (microtime(true) > $end) {
                // No proc_close(): it waits for a child that hangs on a share,
                // and that one ends at no signal.
                proc_terminate($proc, 9);
                return;
            }
            usleep(5000);
        }
    }

    /**
     * Whether the target has the file. A NAS client can show a new file late, so
     * a no is asked again once.
     *
     * @param string $file the file with one slash in front: exists() compares
     *                     the whole text
     *
     * @return bool
     */
    private static function _isSeen(object $session, string $file): bool
    {
        if ($session->exists($file)) {
            return true;
        }
        usleep(StoreId::$waitMicroseconds);
        return (bool)$session->exists($file);
    }

    /**
     * Logs once a day, for two stores and a reason, that there is no proof.
     *
     * @param bool $isWritten whether the file was made, so it was not seen
     *
     * @return void
     */
    private static function _log(bool $isWritten, int $nodeA, string $storeA, int $nodeB, string $storeB): void
    {
        try {
            // This service runs for weeks, and a node can get another name.
            StoreNodes::refresh();
            $text = sprintf(
                $isWritten
                    ? _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s are one image store. But a file that FOG made in the folder of an image on %2$s was not seen in that folder on %4$s. So FOG compares and copies the files as before. Check whether an image folder on one of the nodes is a link or a mount of its own.')
                    : _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s are one image store. But FOG could not write a file into the folder of an image on %2$s, so it cannot prove that both nodes have the same folder. So FOG compares and copies the files as before. Check that the storage account can write into the image folders on %2$s.'),
                $storeA,
                StoreNodes::name($nodeA),
                $storeB,
                StoreNodes::name($nodeB)
            );
            if (time() - (self::$_logged[$text] ?? 0) < StoreIdPass::DAY) {
                return;
            }
            self::logFaultOnce($text, StoreIdPass::DAY);
            self::$_logged[$text] = time();
        } catch (\Throwable $e) {
            // The copy goes on as before, with or without the line.
            return;
        }
    }
}
