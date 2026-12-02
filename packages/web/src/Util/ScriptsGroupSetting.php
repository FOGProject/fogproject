<?php
/**
 * The storage group that holds the post-download and post-init scripts.
 *
 * PHP version 7.4+
 *
 * @category ScriptsGroupSetting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Router\Route;

/**
 * The storage group that holds the post-download and post-init scripts (#2322).
 *
 * FOG_SCRIPTS_STORAGE_GROUP names the group whose master holds the one copy
 * of the scripts. Image replication pushes that copy to every other group,
 * and FOS runs the scripts as root on every host that deploys. So a change
 * to the setting is a change to the scripts, and it needs postdownload.edit,
 * not only settings.edit.
 *
 * Three paths write the setting, and each calls check() before it stores:
 *
 * - the FOG Settings page (FOGConfigurationPage::settingsPost());
 * - the iPXE menu settings save (FOGConfigurationPage::pxemenuPost()), which
 *   stores any posted setting key;
 * - Setting::save(), which the REST create and edit routes use.
 *
 * A REST delete of the row is not checked: it goes through the generic
 * delete route, as for every other setting. It only turns the sync off
 * (no group matches), and creating the row again needs postdownload.edit,
 * so it cannot point the scripts at another group.
 *
 * @category ScriptsGroupSetting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ScriptsGroupSetting
{
    /**
     * The setting key.
     */
    public const SETTING = 'FOG_SCRIPTS_STORAGE_GROUP';
    /**
     * Refuses a change to the setting that may not be stored.
     *
     * An unchanged value always passes: a page save that sends every
     * setting back must not fail on this one. A changed value must be the id
     * of an existing storage group, and the user must hold
     * postdownload.edit.
     *
     * @param string        $stored      The value in the table now.
     * @param string        $set         The value to store.
     * @param int|null      $userID      The user, or null for the session user.
     * @param callable|null $groupExists fn(int $id): bool; null reads the table.
     *
     * @throws \InvalidArgumentException code 400 when the change is refused
     *
     * @return void
     */
    public static function check(
        string $stored,
        string $set,
        ?int $userID = null,
        ?callable $groupExists = null
    ): void {
        $stored = trim($stored);
        $set = trim($set);
        if ($stored === $set) {
            return;
        }
        // The permission first: a user who may not change the group learns
        // nothing about which group ids exist.
        self::requireEdit($userID);
        $groupExists = $groupExists ?? static function (int $id): bool {
            return (bool)Route::getItem('storagegroup', $id);
        };
        // Refused rather than stored: a group that does not exist leaves the
        // script editor and the replicator with no source node.
        if (!ctype_digit($set) || !$groupExists((int)$set)) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('%s must be an existing storage group'),
                    self::SETTING
                ),
                400
            );
        }
    }
    /**
     * Refuses a user without postdownload.edit.
     *
     * check() calls it for a changed value. Setting::save() also calls it
     * alone, when the REST edit route renames the row away from the setting:
     * the rename takes the scripts group away, and a rename back would then
     * compare the new value with itself.
     *
     * @param int|null $userID The user, or null for the session user.
     *
     * @throws \InvalidArgumentException code 400 when the user may not
     *
     * @return void
     */
    public static function requireEdit(?int $userID = null): void
    {
        if (!Authorization::can('postdownload.edit', $userID)) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('%s can be changed only by a user who can edit the post-download scripts.'),
                    self::SETTING
                ),
                400
            );
        }
    }
}
