<?php
/**
 * Where a service log goes, and how a line is appended to it.
 *
 * PHP version 7.4+
 *
 * @category ServiceLog
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * Where a service log goes, and how a line is appended to it (#3924).
 *
 * Most FOG services run as root. Two things decided where root wrote: the
 * name in a *LOGFILENAME setting, and what the web user put in a log folder
 * it owns. So a name is one file name and never a path, and root appends
 * only to a real file in a folder that root owns.
 *
 * It reads no setting and no database: FOGBase::logFault() and
 * service_lib.php use it when the database is the thing that failed.
 *
 * @category ServiceLog
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ServiceLog
{
    /**
     * The log file of each service when its setting holds no file name.
     *
     * The services and the Log Viewer both read this list, so the viewer
     * looks for the file that the service writes.
     *
     * @var array
     */
    const DEFAULTS = [
        'AGENTRELEASESYNCLOGFILENAME' => 'fogagentreleasesync.log',
        'FILEDELETEQUEUELOGFILENAME' => 'fogfiledeletequeue.log',
        'FOGNETSERVICESLOGFILENAME' => 'fognetworkservices.log',
        'IMAGESIZELOGFILENAME' => 'fogimagesize.log',
        'IMAGEVERIFYLOGFILENAME' => 'fogimageverify.log',
        'MULTICASTLOGFILENAME' => 'multicast.log',
        'PINGHOSTLOGFILENAME' => 'pinghost.log',
        'PLUGINRUNNERLOGFILENAME' => 'fogpluginrunner.log',
        'RETENTIONRUNNERLOGFILENAME' => 'fogretentionrunner.log',
        'SCHEDULERLOGFILENAME' => 'fogscheduler.log',
        'SERVICEMASTERLOGFILENAME' => 'servicemaster.log',
        'SNAPINHASHLOGFILENAME' => 'fogsnapinhash.log',
        'SYNCREPLICATORLOGFILENAME' => 'fogsyncreplicator.log',
        'WEBHOOKSENDERLOGFILENAME' => 'fogwebhooksender.log',
    ];
    /**
     * Is this one plain file name, with no folder part?
     *
     * @param string $name the name
     *
     * @return bool
     */
    public static function isFileName($name): bool
    {
        $name = (string)$name;

        return '' !== $name
            && '.' !== $name
            && '..' !== $name
            && false === strpbrk($name, '/\\')
            && !SyncPathRules::hasControlChar($name);
    }
    /**
     * The log file name for a *LOGFILENAME setting.
     *
     * @param string      $setting a key of DEFAULTS
     * @param string|null $value   the stored value
     *
     * @return string the value, or the default name of that service when the
     *                value is not a plain file name
     */
    public static function fileName($setting, $value): string
    {
        return self::isFileName($value) ?
            (string)$value :
            self::DEFAULTS[$setting];
    }
    /**
     * Does this process run as root?
     *
     * No posix extension means no: every FOG service needs posix, so the
     * process without it is a web server worker.
     *
     * @return bool
     */
    public static function isRoot(): bool
    {
        return function_exists('posix_geteuid') && 0 === posix_geteuid();
    }
    /**
     * May this process append to this path?
     *
     * Never through a symbolic link. For root, the folder must be root's too:
     * the owner of a folder can put a link there at any time, so a check of
     * the file alone would not hold until the write.
     *
     * The folder must exist as it is written. fopen() works out a `..` in the
     * text of the path and lstat() asks the kernel, so for a path through a
     * folder that does not exist they name two different files.
     *
     * @param string $path the log path
     *
     * @return bool
     */
    public static function isSafe($path): bool
    {
        clearstatcache(true, (string)$path);
        $dir = @stat(dirname((string)$path));

        return false !== $dir
            && (!self::isRoot() || 0 === $dir['uid'])
            && !is_link((string)$path);
    }
    /**
     * Appends text to a log, when the log is a real file that is safe.
     *
     * PHP cannot open a file with O_NOFOLLOW. So a new file is made with 'x',
     * which never follows a link, and the opened file must be the one that
     * lstat() saw at the path. A log that another process rotates in between
     * is looked at again.
     *
     * @param string $path the log path
     * @param string $text the text, newline included
     *
     * @return bool true when the whole text was written
     */
    public static function append($path, $text): bool
    {
        for ($try = 0; $try < 3 && self::isSafe($path); $try++) {
            $seen = @lstat($path);
            if (false === $seen) {
                $new = @fopen($path, 'xb');
                if (false !== $new) {
                    fclose($new);
                }
                continue;
            }
            // A regular file: a pipe would block the service.
            if (0100000 !== ($seen['mode'] & 0170000)) {
                return false;
            }
            $handle = @fopen($path, 'ab');
            if (false === $handle) {
                return false;
            }
            $opened = fstat($handle);
            $written = false;
            if ($opened['ino'] === $seen['ino']
                && $opened['dev'] === $seen['dev']
            ) {
                $written = fwrite($handle, $text);
            }
            fclose($handle);
            if (false !== $written) {
                return strlen($text) === $written;
            }
        }

        return false;
    }
}
