<?php
/**
 * The firmwareOffer manager.
 *
 * PHP version 7.4+
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\FirmwareOffer;

/**
 * The firmwareOffer manager.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareOfferManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'firmwareOffer';
    /**
     * Replace the offer rows of one host with a new set.
     *
     * HostFirmwareManager::replaceForHost() calls this inside its own
     * transaction, so the device rows and the offer rows change together.
     * A failed insert throws, which rolls both back.
     *
     * @param int    $hostID the host id
     * @param array  $rows   the rows, keyed by common name
     * @param string $date   the report date, Y-m-d H:i:s
     *
     * @return void
     */
    public static function replaceForHost($hostID, array $rows, $date)
    {
        self::$DB->query(
            'DELETE FROM `firmwareOffer` WHERE `foHostID` = :host',
            [],
            [':host' => (int)$hostID]
        );
        foreach ($rows as $row) {
            $Item = new FirmwareOffer();
            foreach ($row as $field => $value) {
                $Item->set($field, $value);
            }
            $Item->set('hostID', (int)$hostID);
            $Item->set('date', $date);
            if (!$Item->save()) {
                throw new \RuntimeException('firmware offer save failed');
            }
        }
    }
}
