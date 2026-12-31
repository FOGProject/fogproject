<?php
/**
 * The hostFirmware manager.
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
use FOG\Items\HostFirmware;

/**
 * The hostFirmware manager.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostFirmwareManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostFirmware';
    /**
     * Replace the firmware rows of one host with a new snapshot.
     *
     * The delete and the inserts run in one transaction, so a reader never
     * sees the host with no rows, and a failed insert keeps the old
     * snapshot.
     *
     * @param int    $hostID the host id
     * @param array  $rows   the rows, keyed by common name
     * @param string $date   the report date, Y-m-d H:i:s
     * @param array|null $offers the offer rows, or null when the report has
     *                           none: only the installed ones go then
     * @param array|null $evaluated the devices whose offers can be replaced
     *
     * @return void
     */
    public static function replaceForHost(
        $hostID,
        array $rows,
        $date,
        ?array $offers = null,
        ?array $evaluated = null
    ) {
        self::$DB->transaction(
            function () use ($hostID, $rows, $date, $offers, $evaluated) {
                // Same transaction as the device rows (#2457, phase 3).
                if (null !== $offers) {
                    FirmwareOfferManager::replaceForHost($hostID, $offers, $date, $evaluated);
                    if ($evaluated !== null) {
                        FirmwareOfferManager::dropInstalled($hostID, $rows);
                    }
                } else {
                    FirmwareOfferManager::dropInstalled($hostID, $rows);
                }
                self::$DB->query(
                    'DELETE FROM `hostFirmware` WHERE `hfHostID` = :host',
                    [],
                    [':host' => (int)$hostID]
                );
                foreach ($rows as $row) {
                    $Item = new HostFirmware();
                    foreach ($row as $field => $value) {
                        $Item->set($field, $value);
                    }
                    $Item->set('hostID', (int)$hostID);
                    $Item->set('date', $date);
                    if (!$Item->save()) {
                        throw new \RuntimeException(
                            'firmware row save failed'
                        );
                    }
                }
            }
        );
    }
}
