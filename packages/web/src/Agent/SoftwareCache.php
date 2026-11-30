<?php
/**
 * This server's cache of WinGet installers, and the status of each entry.
 *
 * PHP version 7.4+
 *
 * @category SoftwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Base\FOGBase;

/**
 * Holds the WinGet installer cache (FOGProject/fogproject#2236).
 *
 * The softwareCache table has one row for each software entry that asks
 * the server to cache its installer (software.swCache). For now this class
 * only reads that row, so the edit page can show the last result.
 *
 * @category SoftwareCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SoftwareCache extends FOGBase
{
    /**
     * The cache row of one software entry.
     *
     * @param int|string $softwareID The software entry id.
     *
     * @return array|null The row, or null when the entry has no row yet.
     */
    public static function statusFor($softwareID)
    {
        $rows = self::$DB->query(
            'SELECT `scState`, `scVersion`, `scMessage`, `scCheckedAt` '
            . 'FROM `softwareCache` WHERE `scSoftwareID`=:id',
            [],
            [':id' => (int)$softwareID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = (array)$rows;
        if (empty($rows) || !is_array($rows[0])) {
            return null;
        }
        return $rows[0];
    }
}
