<?php
/**
 * WinpeTransport over the SFTP session of the Kernel Update path (#2914).
 *
 * PHP version 7.4+
 *
 * @category WinpeSshTransport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Net\FOGSSH;

/**
 * Wraps an open FOGSSH session. The session is the one
 * FOGPage::connectTftpSsh() opens: SFTP as FOG_TFTP_FTP_USERNAME to
 * FOG_TFTP_HOST.
 *
 * @category WinpeSshTransport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class WinpeSshTransport implements WinpeTransport
{
    /**
     * The open session.
     *
     * @var FOGSSH
     */
    private $_ssh;
    /**
     * Wraps a connected session.
     *
     * @param FOGSSH $ssh the connected session
     */
    public function __construct(FOGSSH $ssh)
    {
        $this->_ssh = $ssh;
    }
    /**
     * Whether the remote path exists.
     *
     * @param string $path the remote path
     *
     * @return bool
     */
    public function exists(string $path): bool
    {
        return (bool)$this->_ssh->exists($path);
    }
    /**
     * Makes one remote directory.
     *
     * @param string $path the remote directory
     *
     * @return bool
     */
    public function mkdir(string $path): bool
    {
        return (bool)$this->_ssh->sftp_mkdir($path, 0755, false);
    }
    /**
     * Copies a local file to a remote path.
     *
     * @param string $local  the local file
     * @param string $remote the remote path
     *
     * @return void
     */
    public function put(string $local, string $remote): void
    {
        $this->_ssh->put($local, $remote);
    }
    /**
     * Sets the mode of a remote file.
     *
     * @param string $path the remote path
     * @param int    $mode the mode
     *
     * @return bool
     */
    public function chmod(string $path, int $mode): bool
    {
        return (bool)$this->_ssh->sftp_chmod($path, $mode);
    }
    /**
     * Renames a remote file.
     *
     * @param string $from the remote path
     * @param string $to   the new remote path
     *
     * @return bool
     */
    public function rename(string $from, string $to): bool
    {
        return (bool)$this->_ssh->sftp_rename($from, $to);
    }
    /**
     * Removes one remote file.
     *
     * @param string $path the remote path
     *
     * @return bool
     */
    public function unlink(string $path): bool
    {
        return (bool)$this->_ssh->unlinkFile($path);
    }
    /**
     * Removes a remote directory and the files in it.
     *
     * @param string $path the remote directory
     *
     * @return bool
     */
    public function removeTree(string $path): bool
    {
        return (bool)$this->_ssh->delete($path);
    }
    /**
     * Closes the session.
     *
     * @return void
     */
    public function close(): void
    {
        $this->_ssh->disconnect();
    }
}
