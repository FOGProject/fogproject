<?php
/**
 * Where WinPE boot media lives on the storage host, and how a file gets
 * there (#2914).
 *
 * PHP version 7.4+
 *
 * @category WinpeStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGCore;
use FOG\Net\FOGSSH;

/**
 * The one writer of WinPE media files.
 *
 * TRUST RULES (approved 2026-12-16):
 *  - A file is stored only at <FOG_BASE_DIR>/winpe/<id>/<name>, where <id> is
 *    the integer id of the media row and <name> is one of bcd, boot.sdi and
 *    boot.wim. path() is the only place that builds such a path, and it takes
 *    a key (bcd, sdi or wim), never a file name.
 *  - The name the browser sent for an upload is never read. collectUploads()
 *    looks at the temporary file only.
 *  - A file is accepted by its first bytes, not by its name.
 *  - Nothing else is ever written in that folder. A temporary name is the
 *    fixed path plus a suffix, and install() renames or removes it before it
 *    returns. If a removal fails, install() logs a warning that names the
 *    leftover path. The leftover is never served: only the three fixed names
 *    are read.
 *
 * @category WinpeStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class WinpeStore
{
    /**
     * The file keys, in the order they are uploaded.
     *
     * @var string[]
     */
    const KEYS = ['bcd', 'sdi', 'wim'];
    /**
     * The fixed file name of each key. The only names ever written.
     *
     * @var array
     */
    const FILENAMES = [
        'bcd' => 'bcd',
        'sdi' => 'boot.sdi',
        'wim' => 'boot.wim'
    ];
    /**
     * The first bytes of each file. A BCD store is a Windows registry hive.
     * boot.sdi and boot.wim have a signature of 8 bytes.
     *
     * @var array
     */
    const MAGIC = [
        'bcd' => 'regf',
        'sdi' => '$SDI0001',
        'wim' => "MSWIM\0\0\0"
    ];
    /**
     * The form field of each key.
     *
     * @var array
     */
    const FIELDS = [
        'bcd' => 'winpebcd',
        'sdi' => 'winpesdi',
        'wim' => 'winpewim'
    ];
    /**
     * The accept filter of each form field. A browser help only: refusal()
     * still checks every file. BCD has none, because the file has no
     * extension and accept cannot name that.
     *
     * @var array
     */
    const ACCEPT = [
        'bcd' => '',
        'sdi' => '.sdi',
        'wim' => '.wim'
    ];
    /**
     * The exception code of install() when it could not put the old files
     * back. The caller marks the media incomplete.
     *
     * @var int
     */
    const ROLLBACK_FAILED = 2;
    /**
     * A test replaces the SFTP session with this.
     *
     * @var callable|null
     */
    private static $_factory = null;
    /**
     * A test replaces the warning log with this.
     *
     * @var callable|null
     */
    private static $_logger = null;
    /**
     * Replaces the log that warns about a leftover file. For tests.
     *
     * @param callable|null $logger receives the log line, or null to restore
     *                              the default
     *
     * @return void
     */
    public static function useLogger(?callable $logger): void
    {
        self::$_logger = $logger;
    }
    /**
     * Replaces the way transport() opens a session. For tests.
     *
     * @param callable|null $factory returns a WinpeTransport, or null to
     *                               restore the default
     *
     * @return void
     */
    public static function useTransport(?callable $factory): void
    {
        self::$_factory = $factory;
    }
    /**
     * Opens the SFTP session of the Kernel Update path.
     *
     * @throws \Exception when the session cannot open
     *
     * @return WinpeTransport
     */
    public static function transport(): WinpeTransport
    {
        if (null !== self::$_factory) {
            return (self::$_factory)();
        }
        return new WinpeSshTransport((new FOGSSH())->connectTftp());
    }
    /**
     * The base directory, as SoftwareCache reads it.
     *
     * @return string
     */
    public static function baseDir(): string
    {
        return defined('FOG_BASE_DIR') ? (string)FOG_BASE_DIR : '/opt/fog';
    }
    /**
     * The folder of one media row.
     *
     * @param string $base the base directory
     * @param int    $id   the media id
     *
     * @throws \InvalidArgumentException for an id below 1
     *
     * @return string
     */
    public static function mediaDir(string $base, int $id): string
    {
        if ($id < 1) {
            throw new \InvalidArgumentException('Invalid WinPE media id');
        }
        return rtrim($base, '/') . '/winpe/' . $id;
    }
    /**
     * The path of one file of one media row.
     *
     * @param string $base the base directory
     * @param int    $id   the media id
     * @param string $key  bcd, sdi or wim
     *
     * @throws \InvalidArgumentException for an unknown key
     *
     * @return string
     */
    public static function path(string $base, int $id, string $key): string
    {
        if (!isset(self::FILENAMES[$key])) {
            throw new \InvalidArgumentException('Invalid WinPE file key');
        }
        return self::mediaDir($base, $id) . '/' . self::FILENAMES[$key];
    }
    /**
     * The words that name a file in a message.
     *
     * @param string $key bcd, sdi or wim
     *
     * @return string
     */
    public static function label(string $key): string
    {
        switch ($key) {
            case 'bcd':
                return _('BCD store (bcd)');
            case 'sdi':
                return _('boot.sdi');
        }
        return _('boot.wim');
    }
    /**
     * Why a local file is not the file its key names, or null when it is.
     *
     * The check reads the first bytes. The name of the file is never used.
     *
     * @param string $key   bcd, sdi or wim
     * @param string $local the local file
     *
     * @return string|null the refusal, or null
     */
    public static function refusal(string $key, string $local): ?string
    {
        if (!isset(self::MAGIC[$key])) {
            return _('Unknown file.');
        }
        $magic = self::MAGIC[$key];
        $head = '';
        if (is_file($local)) {
            $fh = @fopen($local, 'rb');
            if (false !== $fh) {
                $head = (string)fread($fh, strlen($magic));
                fclose($fh);
            }
        }
        if ($head === $magic) {
            return null;
        }
        return sprintf(
            _('The file for %s is not the right kind of file. Its first bytes do not match.'),
            self::label($key)
        );
    }
    /**
     * The SHA-256 and the size of a local file.
     *
     * @param string $local the local file
     *
     * @throws \RuntimeException when the file cannot be read
     *
     * @return array [string $sha256, int $size]
     */
    public static function describe(string $local): array
    {
        $sha = @hash_file('sha256', $local);
        $size = @filesize($local);
        if (false === $sha || false === $size) {
            throw new \RuntimeException(_('Failed to read the uploaded file.'));
        }
        return [$sha, (int)$size];
    }
    /**
     * Reads the upload fields of a request and validates them.
     *
     * Only the temporary file of each field is used. The name the browser
     * sent is ignored, so it can never reach a path. A field with no file is
     * skipped. A field with a broken upload, a file that PHP did not
     * receive, or a file with the wrong first bytes is refused.
     *
     * @param array         $files      the $_FILES array
     * @param callable|null $isUploaded decides whether a temporary file came
     *                                  from this request; defaults to
     *                                  is_uploaded_file
     *
     * @throws \InvalidArgumentException with the refusal
     *
     * @return array key => local temporary path
     */
    public static function collectUploads(array $files, ?callable $isUploaded = null): array
    {
        $isUploaded = $isUploaded ?? 'is_uploaded_file';
        $found = [];
        foreach (self::KEYS as $key) {
            $entry = $files[self::FIELDS[$key]] ?? null;
            if (!is_array($entry)) {
                continue;
            }
            $error = $entry['error'] ?? UPLOAD_ERR_NO_FILE;
            if (UPLOAD_ERR_NO_FILE === $error) {
                continue;
            }
            if (UPLOAD_ERR_INI_SIZE === $error) {
                throw new \InvalidArgumentException(
                    UploadLimit::fileTooLargeMessage(self::label($key))
                );
            }
            if (UPLOAD_ERR_OK !== $error) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The upload of %s failed. The file may be larger than the server accepts.'),
                        self::label($key)
                    )
                );
            }
            $tmp = $entry['tmp_name'] ?? '';
            if (!is_string($tmp)
                || '' === $tmp
                || false !== strpos($tmp, "\0")
                || !$isUploaded($tmp)
            ) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The file for %s was not received as an upload.'),
                        self::label($key)
                    )
                );
            }
            $refusal = self::refusal($key, $tmp);
            if (null !== $refusal) {
                throw new \InvalidArgumentException($refusal);
            }
            $found[$key] = $tmp;
        }
        return $found;
    }
    /**
     * Puts files in the folder of one media row.
     *
     * Each file goes up under a temporary name beside its fixed path. When
     * all of them are up, each is renamed into place. An existing file is
     * first renamed aside, and put back if a later step fails, so a failure
     * leaves the previous files, or none. The caller writes the hashes of
     * the row only after this returns.
     *
     * $beforeSwap runs once, after every file is uploaded and before the
     * first rename. The caller uses it to empty the hashes of the row, so
     * the row is never complete while the folder holds a mixed set. If it
     * throws, nothing was swapped and the temporary files are removed.
     *
     * @param WinpeTransport $t          the SFTP session
     * @param string         $base       the base directory
     * @param int            $id         the media id
     * @param array          $local      key => local file, a subset of KEYS
     * @param callable|null  $beforeSwap runs before the first rename
     *
     * @throws \InvalidArgumentException when no known key is given
     * @throws \RuntimeException         when a step failed; the code is
     *                                   ROLLBACK_FAILED when the old files
     *                                   could not be restored
     *
     * @return void
     */
    public static function install(
        WinpeTransport $t,
        string $base,
        int $id,
        array $local,
        ?callable $beforeSwap = null
    ): void {
        $keys = array_values(array_intersect(self::KEYS, array_keys($local)));
        if (!count($keys)) {
            throw new \InvalidArgumentException(_('No file was given.'));
        }
        $dir = self::mediaDir($base, $id);
        if (!$t->exists($dir) && !$t->mkdir($dir)) {
            throw new \RuntimeException(
                _('Failed to create the media folder on the storage host.')
            );
        }
        $rand = bin2hex(random_bytes(6));
        $tmp = [];
        $aside = [];
        $swapped = [];
        try {
            foreach ($keys as $key) {
                $tmp[$key] = self::path($base, $id, $key) . '.fogupload-' . $rand;
                $t->put((string)$local[$key], $tmp[$key]);
                if (!$t->chmod($tmp[$key], 0644)) {
                    throw new \RuntimeException(
                        _('Failed to set the mode of an uploaded file.')
                    );
                }
            }
            if (null !== $beforeSwap) {
                $beforeSwap();
            }
            foreach ($keys as $key) {
                $dest = self::path($base, $id, $key);
                $aside[$key] = null;
                if ($t->exists($dest)) {
                    $old = $dest . '.fogold-' . $rand;
                    if (!$t->rename($dest, $old)) {
                        throw new \RuntimeException(
                            _('Failed to move the existing file aside.')
                        );
                    }
                    $aside[$key] = $old;
                }
                $swapped[] = $key;
                if (!$t->rename($tmp[$key], $dest)) {
                    throw new \RuntimeException(
                        _('Failed to move an uploaded file into place.')
                    );
                }
                unset($tmp[$key]);
            }
        } catch (\Throwable $e) {
            $restored = true;
            foreach (array_reverse($swapped) as $key) {
                $dest = self::path($base, $id, $key);
                // A key still in $tmp never reached its fixed path.
                if (!isset($tmp[$key]) && !$t->unlink($dest)) {
                    $restored = false;
                }
                if (null !== $aside[$key] && !$t->rename($aside[$key], $dest)) {
                    $restored = false;
                }
            }
            foreach ($tmp as $path) {
                self::_unlinkOrWarn($t, $path);
            }
            throw new \RuntimeException(
                $e->getMessage(),
                $restored ? 0 : self::ROLLBACK_FAILED,
                $e
            );
        }
        foreach ($aside as $old) {
            if (null !== $old) {
                self::_unlinkOrWarn($t, $old);
            }
        }
    }
    /**
     * Removes a leftover remote file. A failure is logged with the path, so
     * the admin can remove it. It is never served: only the three fixed
     * names are read.
     *
     * @param WinpeTransport $t    the SFTP session
     * @param string         $path the remote path
     *
     * @return void
     */
    private static function _unlinkOrWarn(WinpeTransport $t, string $path): void
    {
        if (!$t->unlink($path)) {
            $line = 'WinPE media: could not remove the leftover file ' . $path;
            if (null !== self::$_logger) {
                (self::$_logger)($line);
            } else {
                FOGCore::error($line);
            }
        }
    }
    /**
     * Removes the folder of one media row.
     *
     * @param WinpeTransport $t    the SFTP session
     * @param string         $base the base directory
     * @param int            $id   the media id
     *
     * @return bool true when the folder is gone
     */
    public static function remove(WinpeTransport $t, string $base, int $id): bool
    {
        $dir = self::mediaDir($base, $id);
        if (!$t->exists($dir)) {
            return true;
        }
        return $t->removeTree($dir);
    }
}
