<?php
/**
 * The writes a network profile import makes (#2313 phase 7).
 *
 * NetworkProfiles::apply() decides what to write and calls this. The page's
 * implementation (NetworkProfileDbWriter) writes through the same managers
 * the Network pages use and records the same audit rows, so an imported
 * object cannot differ from one saved on its page. A test passes a recording
 * double.
 *
 * Every method takes values the validators already passed. None deletes.
 *
 * PHP version 7.4+
 *
 * @category NetworkProfileWriter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * The writes a network profile import makes.
 *
 * @category NetworkProfileWriter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
interface NetworkProfileWriter
{
    /**
     * Stores a network settings request. The daemon applies it.
     *
     * @param array $values NetworkSettings::validate() values
     *
     * @return int the request id
     */
    public function submitSettings(array $values): int;
    /**
     * Stores a VLAN add request, pending. The daemon applies it, and the
     * administrator confirms it on the VLANs page.
     *
     * @param array $values NetworkVlans::validate() values: parent, vid,
     *                      address
     *
     * @return int the row id
     */
    public function addVlan(array $values): int;
    /**
     * Stores a new scope.
     *
     * @param array $values the validated row, regProfileID,
     *                      storageNodeIDs (int[], empty means automatic) and
     *                      storageGroupID (int|null, null means no group)
     * @param bool  $enabled whether the scope is on
     *
     * @return int the row id
     */
    public function addScope(array $values, bool $enabled): int;
    /**
     * Changes a scope.
     *
     * @param int   $id             the row id
     * @param array $values         the validated row, regProfileID,
     *                              storageNodeIDs (int[], empty means
     *                              automatic) and storageGroupID (int|null,
     *                              null means no group)
     * @param bool  $enabled        whether the scope is on
     * @param bool  $enabledChanged whether $enabled differs from the row
     *
     * @return void
     */
    public function editScope(
        int $id,
        array $values,
        bool $enabled,
        bool $enabledChanged
    ): void;
    /**
     * Stores a new reservation.
     *
     * @param array $values  the validated row
     * @param bool  $enabled whether the reservation is on
     *
     * @return int the row id
     */
    public function addReservation(array $values, bool $enabled): int;
    /**
     * Changes a reservation.
     *
     * @param int   $id             the row id
     * @param array $values         the validated row
     * @param bool  $enabled        whether the reservation is on
     * @param bool  $enabledChanged whether $enabled differs from the row
     *
     * @return void
     */
    public function editReservation(
        int $id,
        array $values,
        bool $enabled,
        bool $enabledChanged
    ): void;
    /**
     * Limits a menu entry to one more scope. The scopes it is already
     * limited to stay.
     *
     * @param int    $menuID    the menu entry id
     * @param string $scopeName the scope's name, read after the scopes were
     *                          written, so a scope this import added exists
     *
     * @return void
     */
    public function addMenuLimit(int $menuID, string $scopeName): void;
}
