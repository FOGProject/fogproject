<?php
/**
 * OAuthClient manager.
 *
 * PHP version 7.4+
 *
 * @category OAuthClientManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\OAuthClient;

/**
 * OAuthClient manager.
 *
 * @category OAuthClientManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class OAuthClientManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'oauthClients';

    /**
     * Every client bound to one user, newest first.
     *
     * Queried directly for the reason APITokenManager::forUser() is: OAuthClient
     * is deliberately absent from Route::$validClasses, so the REST layer
     * cannot answer this.
     *
     * @param int $userID The bound user.
     *
     * @return array OAuthClient objects, empty when the user has none.
     */
    public function forUser($userID)
    {
        $userID = (int)$userID;
        if ($userID < 1) {
            return [];
        }
        $rows = self::$DB
            ->query(
                'SELECT `ocID` FROM `oauthClients` WHERE `ocUserID` = :uid'
                . ' ORDER BY `ocCreatedTime` DESC, `ocID` DESC',
                [],
                [':uid' => $userID]
            )
            ->fetch('', 'fetch_all')
            ->get();
        $clients = [];
        foreach ((array)$rows as $row) {
            $client = new OAuthClient((int)$row['ocID']);
            // An unloadable row is skipped: every caller reads get('enabled')
            // off these, and an invalid object would render as a disabled
            // client that cannot be re-enabled.
            if ($client->isValid()) {
                $clients[] = $client;
            }
        }
        return $clients;
    }
}
