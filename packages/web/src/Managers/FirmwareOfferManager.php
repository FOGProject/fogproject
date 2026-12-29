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
    /**
     * Drop the offers that a report shows as installed (#4335).
     *
     * FOS sends the offers before an update, and only the devices after it.
     * When the installed version of a device is one of its offers, that offer
     * and the older ones are out of date. A newer one stays: it can wait for
     * approval. A version that was never offered says nothing about the order,
     * so it changes nothing.
     *
     * @param int   $hostID the host id
     * @param array $rows   the device rows of the report, keyed by common name
     *
     * @return void
     */
    public static function dropInstalled($hostID, array $rows)
    {
        $installed = array_column($rows, 'version', 'deviceID');
        $offers = self::$DB->query(
            'SELECT `foID`, `foDeviceID`, `foVersion` FROM `firmwareOffer` '
            . 'WHERE `foHostID` = :host',
            [],
            [':host' => (int)$hostID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $offered = [];
        foreach ((array)$offers as $offer) {
            // A failed read has no rows. Then no offer goes.
            if (is_array($offer)) {
                $offered[$offer['foDeviceID']][(int)$offer['foID']] = (string)$offer['foVersion'];
            }
        }
        $drop = [];
        foreach ($offered as $deviceID => $versions) {
            $version = (string)($installed[$deviceID] ?? '');
            if ('' === $version || !in_array($version, $versions, true)) {
                continue;
            }
            foreach ($versions as $id => $candidate) {
                // Natural order, as FOS picks the newest release (sort -V).
                if ($candidate === $version || strnatcmp($candidate, $version) < 0) {
                    $drop[] = $id;
                }
            }
        }
        if ($drop) {
            self::$DB->query(
                'DELETE FROM `firmwareOffer` WHERE `foID` IN (' . implode(',', $drop) . ')'
            );
        }
    }
}
