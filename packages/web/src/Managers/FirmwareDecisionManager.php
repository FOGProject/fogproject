<?php
/**
 * The firmwareDecision manager.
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
use FOG\Items\FirmwareDecision;

/**
 * The firmwareDecision manager.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareDecisionManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'firmwareDecision';
    /**
     * Write one decision on one release, for every GUID of a device.
     *
     * One row for each GUID. A row for the same GUID and version is
     * replaced. The delete and the inserts run in one transaction.
     *
     * @param array  $guids the GUIDs of the device, lowercase
     * @param string $version the release version
     * @param array  $facts cab, sha256, name, vendor and plugin, copied from
     *                      the offer row the administrator acted on
     * @param string $state approved or excluded
     * @param string $user  the user name
     * @param string $date  Y-m-d H:i:s
     *
     * @return void
     */
    public static function decide(
        array $guids,
        $version,
        array $facts,
        $state,
        $user,
        $date
    ) {
        self::$DB->transaction(
            function () use ($guids, $version, $facts, $state, $user, $date) {
                self::clear($guids, $version);
                foreach ($guids as $guid) {
                    $Item = new FirmwareDecision();
                    $Item->set('guid', strtolower((string)$guid))
                        ->set('version', (string)$version)
                        ->set('cab', (string)$facts['cab'])
                        ->set('sha256', (string)$facts['sha256'])
                        ->set('name', (string)$facts['name'])
                        ->set('vendor', (string)$facts['vendor'])
                        ->set('plugin', (string)$facts['plugin'])
                        ->set('state', (string)$state)
                        ->set('user', (string)$user)
                        ->set('date', (string)$date);
                    if (!$Item->save()) {
                        throw new \RuntimeException(
                            'firmware decision save failed'
                        );
                    }
                }
            }
        );
    }
    /**
     * Delete the decision rows of a device and a version.
     *
     * @param array  $guids   the GUIDs of the device
     * @param string $version the release version
     *
     * @return void
     */
    public static function clear(array $guids, $version)
    {
        foreach ($guids as $guid) {
            self::$DB->query(
                'DELETE FROM `firmwareDecision` '
                . 'WHERE `fdGuid` = :guid AND `fdVersion` = :version',
                [],
                [
                    ':guid' => strtolower((string)$guid),
                    ':version' => (string)$version
                ]
            );
        }
    }
}
