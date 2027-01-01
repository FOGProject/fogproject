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
 * Every doubt is a no for a skip, and no answer is kept. A pull also deletes
 * files, so it asks with ask(), which tells a no from no answer.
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
     * The target has the file: the two folders are one.
     *
     * @var string
     */
    const SEEN = 'seen';
    /**
     * The target says that it does not have the file.
     *
     * @var string
     */
    const UNSEEN = 'unseen';
    /**
     * The file could not be made here, so nobody was asked.
     *
     * @var string
     */
    const UNWRITTEN = 'unwritten';
    /**
     * The target does not answer this question.
     *
     * @var string
     */
    const REFUSED = 'refused';
    /**
     * No usable answer, or a command of the storage account did not end.
     *
     * @var string
     */
    const UNKNOWN = 'unknown';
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
        if (!self::_isAttached($nodeA, $storeA, $nodeB, $storeB)) {
            return false;
        }
        $answer = self::_answer($session, $folderA, $folderB, $asAccount, $env, true);
        if (self::SEEN === $answer) {
            return true;
        }
        self::_log($answer, $nodeA, $storeA, $nodeB, $storeB);
        return false;
    }

    /**
     * What is known about the two folders in a pull, attached or not. The pull
     * deletes files, so it must tell a no from no answer. Root opens nothing
     * below the storage folder there: the storage account does all of it. It
     * throws nothing.
     *
     * The parameters are those of isSame(). $session is what asks the master: its
     * exists() throws a \DomainException when the master refuses the question,
     * and another exception when it gives no usable answer.
     *
     * @return string SEEN, UNSEEN, UNWRITTEN, REFUSED or UNKNOWN
     */
    public static function ask(
        object $session,
        int $nodeA,
        string $storeA,
        string $folderA,
        int $nodeB,
        string $storeB,
        string $folderB,
        array $asAccount,
        array $env
    ): string {
        $answer = self::_answer($session, $folderA, $folderB, $asAccount, $env, false);
        if (self::SEEN !== $answer && self::_isAttached($nodeA, $storeA, $nodeB, $storeB)) {
            self::_log($answer, $nodeA, $storeA, $nodeB, $storeB);
        }
        return $answer;
    }

    /** Whether the records put the two stores together. An error is a no. */
    private static function _isAttached(int $nodeA, string $storeA, int $nodeB, string $storeB): bool
    {
        try {
            return StorePlaces::isAttachedTogether($nodeA, $storeA, $nodeB, $storeB);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Makes the file here, looks for it on the target and removes it.
     *
     * @return string SEEN, UNSEEN, UNWRITTEN, REFUSED or UNKNOWN
     */
    private static function _answer(
        object $session,
        string $folderA,
        string $folderB,
        array $asAccount,
        array $env,
        bool $asRoot
    ): string {
        try {
            self::_removeOld($folderA, $asAccount, $env, $asRoot);
            $name = StoreId::probeName();
            try {
                if (!self::_make("$folderA/$name", $asAccount, $env, $asRoot)) {
                    return self::UNWRITTEN;
                }
                return self::_isSeen($session, '/' . trim($folderB, '/') . '/' . $name) ? self::SEEN : self::UNSEEN;
            } finally {
                self::_remove("$folderA/$name", $asAccount, $env, $asRoot);
            }
        } catch (\DomainException $e) {
            return self::REFUSED;
        } catch (\Throwable $e) {
            // No proof, and it is not known what the target has.
            return self::UNKNOWN;
        }
    }

    /**
     * Removes the probe files that a killed service left in a folder.
     *
     * @return void
     */
    private static function _removeOld(string $folder, array $asAccount, array $env, bool $asRoot): void
    {
        if (!$asRoot) {
            // The slash: find enters a folder that is a link only with it.
            self::_run(array_merge($asAccount, [
                'find', "$folder/", '-maxdepth', '1', '-type', 'f', '-name', StoreId::PROBE . str_repeat('[0-9a-f]', 32),
                '-mmin', '+' . intdiv(self::OLD, 60), '-delete'
            ]), $env, true);
            return;
        }
        foreach (@scandir($folder) ?: [] as $name) {
            if (!StoreId::isProbeName($name)) {
                continue;
            }
            $stat = @lstat("$folder/$name");
            if (false !== $stat && $stat['mtime'] < time() - self::OLD) {
                self::_remove("$folder/$name", $asAccount, $env, $asRoot);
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
    private static function _make(string $file, array $asAccount, array $env, bool $asRoot): bool
    {
        if (!$asRoot) {
            self::_run(array_merge($asAccount, ['touch', $file]), $env, true);
            // The account looks too: root cannot see into each share. find
            // prints the name of a file that is there.
            return "$file\n" === self::_run(array_merge($asAccount, ['find', $file, '-maxdepth', '0']), $env, true);
        }
        $stream = @fopen($file, 'x');
        if (false !== $stream) {
            fclose($stream);
            return true;
        }
        self::_run(array_merge($asAccount, ['touch', $file]), $env, false);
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
    private static function _remove(string $file, array $asAccount, array $env, bool $asRoot): void
    {
        if (!$asRoot || !@unlink($file)) {
            self::_run(array_merge($asAccount, ['rm', '-f', $file]), $env, !$asRoot);
        }
    }

    /**
     * Runs a command with no shell, for LIMIT seconds at most.
     *
     * @param string[] $command the command and its arguments
     * @param array    $env     its environment
     * @param bool     $mustEnd whether a command that does not end is an error:
     *                          the next look at the folder would hang too
     *
     * @throws \RuntimeException when it must end and does not
     *
     * @return string what it printed, when it must end. Else ''
     */
    private static function _run(array $command, array $env, bool $mustEnd): string
    {
        $null = ['file', '/dev/null', 'r+'];
        // No command here prints more than one path, so the pipe never fills.
        $proc = @proc_open($command, [$null, $mustEnd ? ['pipe', 'w'] : $null, $null], $pipes, '/', $env);
        if (!is_resource($proc)) {
            return '';
        }
        $end = microtime(true) + self::LIMIT;
        while (proc_get_status($proc)['running']) {
            if (microtime(true) > $end) {
                // No proc_close(): it waits for a child that hangs on a share,
                // and that one ends at no signal.
                proc_terminate($proc, 9);
                if ($mustEnd) {
                    throw new \RuntimeException('a command of the storage account did not end');
                }
                return '';
            }
            usleep(5000);
        }
        return $mustEnd ? (string)stream_get_contents($pipes[1]) : '';
    }

    /**
     * Whether the target has the file. A NAS client can show a new file late, so
     * a no is asked again once. The session of a pull throws when it gets no
     * answer, and is not asked again. An FTP session says no then.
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
     * @param string $answer UNSEEN, UNWRITTEN, REFUSED or UNKNOWN
     *
     * @return void
     */
    private static function _log(string $answer, int $nodeA, string $storeA, int $nodeB, string $storeB): void
    {
        try {
            // This service runs for weeks, and a node can get another name.
            StoreNodes::refresh();
            if (in_array($answer, [self::REFUSED, self::UNKNOWN], true)) {
                $format = _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s are one image store. But FOG could not finish the check whether both nodes have the same folder of an image: %4$s gave no usable answer, or a command of the storage account on %2$s did not end. So FOG does not treat the two folders as one, and checks again in the next pass. Check that %4$s can be reached and has the same FOG version, that the image folders on %2$s can be read, and the fault log of the web server on %4$s.');
            } else {
                $format = self::UNSEEN === $answer
                    ? _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s are one image store. But a file that FOG made in the folder of an image on %2$s was not seen in that folder on %4$s. So FOG does not treat the two folders as one. Check that %4$s can be reached, and whether an image folder on one of the nodes is a link or a mount of its own.')
                    : _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s are one image store. But FOG could not write a file into the folder of an image on %2$s, so it cannot prove that both nodes have the same folder. So FOG does not treat the two folders as one. Check that the storage account can write into the image folders on %2$s.');
            }
            $text = sprintf(
                $format,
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
