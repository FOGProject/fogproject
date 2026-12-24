<?php
/**
 * The lock on one image folder of one storage node (#3532, #3574).
 *
 * PHP version 7.4+
 *
 * @category ImageFolderLock
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\StorageNode;

/**
 * Lets one writer at a time change the files of an image folder: a capture
 * that lands (TaskQueue::_lockLanding()) or an import of a WIM file.
 *
 * The key is the folder and the address of its node, not the image: two
 * images can have one path, and two node records one folder.
 *
 * Limit: two node records that name one machine in two ways (an address and a
 * host name, or two mounts of one disk) get two locks. Nothing in the
 * database says that they are one folder, and StorageNode::itemsAt() has the
 * same limit.
 *
 * @category ImageFolderLock
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageFolderLock extends FOGBase
{
    /**
     * Takes the lock.
     *
     * Do not call it with a transaction open. MySQL frees the lock when the
     * request dies.
     *
     * @param string $ip     The address of the storage node.
     * @param string $folder The full folder on the node.
     * @param int    $wait   The seconds to wait for another writer.
     *
     * @throws \PDOException when the query fails
     *
     * @return callable|null releases the lock. It keeps the connection that
     *                       has the lock, so a reconnect of PDODB does not
     *                       lose it. Null: not taken.
     */
    public static function take(string $ip, string $folder, int $wait): ?callable
    {
        // A lock name has 64 characters at the most.
        $name = 'fog_landing_' . md5(strtolower($ip) . '|' . StorageNode::plainPath($folder));
        $link = self::$DB->link();
        $lock = $link->prepare('SELECT GET_LOCK(:name, :wait)');
        $lock->execute([':name' => $name, ':wait' => $wait]);
        $got = $lock->fetchColumn();
        $lock->closeCursor();
        // 0 is a timeout, NULL is a database that cannot lock.
        if ('1' !== (string)$got) {
            return null;
        }
        return static function () use ($link, $name) {
            try {
                $free = $link->prepare('SELECT RELEASE_LOCK(:name)');
                $free->execute([':name' => $name]);
                $free->closeCursor();
            } catch (\Throwable $e) {
                // The lock goes with the connection.
                unset($e);
            }
        };
    }
}
