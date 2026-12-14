<?php
/**
 * RemoteImage manager.
 *
 * PHP version 7.4+
 *
 * @category RemoteImageManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\RemoteImage;

/**
 * RemoteImage manager.
 *
 * @category RemoteImageManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemoteImageManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'remoteImages';

    /**
     * Whether a pull keeps an image disabled: its files are moving, or its
     * first pull has not finished (ADR 0055, decision 7).
     *
     * @param int $imageID The local image.
     *
     * @return bool
     */
    public function enableLocked(int $imageID): bool
    {
        $locked = self::$DB->query(
            'SELECT `riID` FROM `remoteImages` WHERE `riLocalImageID` = :id '
            . 'AND (`riState` = :moving OR `riLastSuccess` IS NULL) LIMIT 1',
            [],
            [':id' => $imageID, ':moving' => RemoteImage::STATE_MOVING]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($locked) && [] !== $locked;
    }

    /**
     * The link of a local image and the name of the server it comes from.
     *
     * @param int $imageID The local image.
     *
     * @return array|null serverName, remoteName, state, lastSuccess; null
     *                    when the image is not linked
     */
    public function linkOf(int $imageID): ?array
    {
        $rows = self::$DB->query(
            'SELECT `rsName` AS `serverName`, `riRemoteName` AS `remoteName`, '
            . '`riState` AS `state`, `riLastSuccess` AS `lastSuccess` FROM `remoteImages` '
            . 'JOIN `remoteServers` ON `rsID` = `riRemoteServerID` WHERE `riLocalImageID` = :id LIMIT 1',
            [],
            [':id' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($rows) && [] !== $rows ? $rows[0] : null;
    }
}
