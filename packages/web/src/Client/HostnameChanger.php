<?php
/**
 * Sends the client with the hostname and domain
 * information needed to perform the client actions.
 *
 * PHP version 7.4+
 *
 * @category HostnameChanger
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Client;

use FOG\Agent\DirectoryJoin;

/**
 * Sends the client with the hostname and domain
 * information needed to perform the client actions.
 *
 * @category HostnameChanger
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostnameChanger extends FOGClient
{
    /**
     * Module associated shortname
     *
     * @var string
     */
    public $shortName = 'hostnamechanger';
    /**
     * Function returns data that will be translated to json
     *
     * @return array
     */
    public function json()
    {
        // One decoder for every stored shape (#2831).
        $password = self::decodeStoredText(self::$Host->get('ADPass'));
        $productKey = self::decodeStoredText(self::$Host->get('productKey'));
        // The account for the host's domain, which a plugin may supply
        // (GH-1887). Asked only when the host joins at all, so a host with
        // useAD off never fires the event.
        $username = (string)self::$Host->get('ADUser');
        if ((bool)self::$Host->get('useAD')) {
            list($username, $password) = DirectoryJoin::account(
                self::$Host,
                $username,
                $password
            );
        }
        $username = trim($username);
        if (strpos($username, chr(92))
            || strpos($username, chr(64))
        ) {
            $adUser = $username;
        } elseif ($username) {
            $adUser = sprintf(
                '%s\%s',
                self::$Host->get('ADDomain'),
                $username
            );
        } else {
            $adUser = '';
        }
        // Whether this host's key was vouched for (FOGPage::authorize()).
        // Only a vouched key is sent the domain password or the product key.
        $vouched = (bool)self::$Host->get('sec_vouched');
        $AD = (bool)self::$Host->get('useAD');
        $enforce = (bool)self::$Host->get('enforce');
        $hostname = self::$Host->get('name');
        $ADDom = '';
        $ADOU = '';
        $ADUser = '';
        $ADPass = '';
        if ($AD === true) {
            $ADDom = self::$Host->get('ADDomain');
            $ADOU = str_replace(
                ';',
                '',
                self::$Host->get('ADOU')
            );
            $ADUser = $adUser;
            // Only to a key that was vouched for (FOGPage::authorize()). A
            // key the first caller for this MAC chose is not proof of the
            // machine (GHSA-97vv-f7hc-rp5m). The client logs "required domain
            // information is missing" and skips the join or rename.
            $ADPass = $vouched ? $password : '';
        }
        $val = [
            'enforce' => $enforce,
            'hostname' => $hostname,
            'AD' => (bool)$AD,
            'ADDom' => $ADDom,
            'ADOU' => $ADOU,
            'ADUser' => $ADUser,
            'ADPass' => $ADPass
        ];
        // The Windows product key is a secret too, held back on the same
        // rule as the domain password.
        if ($productKey && $vouched) {
            $val['Key'] = $productKey;
        }
        self::$HookManager->processEvent(
            'HOSTNAME_CHANGER_CLIENT',
            [
                'val' => &$val,
                'Host' => &self::$Host
            ]
        );
        return $val;
    }
}
