<?php
/**
 * The file operations WinpeStore needs on the storage host (#2914).
 *
 * PHP version 7.4+
 *
 * @category WinpeTransport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * The boundary between WinpeStore and the SFTP session. The real one is
 * WinpeSshTransport. A test hands WinpeStore a fake one, so the swap logic
 * runs with no server.
 *
 * Every path is a remote path that WinpeStore built from <FOG_BASE_DIR>, the
 * word winpe, an integer id and a fixed name (and a temporary suffix).
 *
 * @category WinpeTransport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
interface WinpeTransport
{
    /**
     * Whether the remote path exists.
     *
     * @param string $path the remote path
     *
     * @return bool
     */
    public function exists(string $path): bool;
    /**
     * Makes one remote directory. The parent must exist.
     *
     * @param string $path the remote directory
     *
     * @return bool
     */
    public function mkdir(string $path): bool;
    /**
     * Copies a local file to a remote path.
     *
     * @param string $local  the local file
     * @param string $remote the remote path
     *
     * @throws \Exception when the copy fails
     *
     * @return void
     */
    public function put(string $local, string $remote): void;
    /**
     * Sets the mode of a remote file.
     *
     * @param string $path the remote path
     * @param int    $mode the mode
     *
     * @return bool
     */
    public function chmod(string $path, int $mode): bool;
    /**
     * Renames a remote file. The target must not exist.
     *
     * @param string $from the remote path
     * @param string $to   the new remote path
     *
     * @return bool
     */
    public function rename(string $from, string $to): bool;
    /**
     * Removes one remote file.
     *
     * @param string $path the remote path
     *
     * @return bool
     */
    public function unlink(string $path): bool;
    /**
     * Removes a remote directory and the files in it.
     *
     * @param string $path the remote directory
     *
     * @return bool true when the directory is gone
     */
    public function removeTree(string $path): bool;
    /**
     * Closes the session.
     *
     * @return void
     */
    public function close(): void;
}
