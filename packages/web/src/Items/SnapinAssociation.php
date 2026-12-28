<?php
/**
 * The snapin association class.
 *
 * PHP version 7.4+
 *
 * @category SnapinAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Service\RemoteHostSnapinApply;

/**
 * The snapin association class.
 *
 * @category SnapinAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinAssociation extends FOGController
{
    /**
     * The snapin assoc table.
     *
     * @var string
     */
    protected $databaseTable = 'snapinAssoc';
    /**
     * The snapin assoc fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'saID',
        'hostID' => 'saHostID',
        'snapinID' => 'saSnapinID',
        'sequence' => 'saSequence'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'snapinID'
    ];
    /**
     * Stores the assignment. One that a person makes, or moves to another host
     * or snapin, belongs to this server from then on: an Apply from a remote
     * server must not offer to remove it (#3089). A new sequence alone keeps
     * the mark of the remote server.
     *
     * @return bool|object
     */
    public function save()
    {
        $made = (int)$this->get('id') < 1
            || (int)$this->get('hostID') !== (int)($this->original['hostID'] ?? 0)
            || (int)$this->get('snapinID') !== (int)($this->original['snapinID'] ?? 0);
        if (!$made || !RemoteHostSnapinApply::supported()) {
            return parent::save();
        }
        return self::$DB->transaction(function () {
            $saved = parent::save();
            if ($saved) {
                $clear = self::$DB->link()->prepare(
                    "UPDATE `snapinAssoc` SET `saRemoteOrigin` = '', `saRemoteSnapin` = 0
                    WHERE `saHostID` = ? AND `saSnapinID` = ? AND `saRemoteOrigin` <> ''"
                );
                $clear->execute([(int)$this->get('hostID'), (int)$this->get('snapinID')]);
            }
            return $saved;
        });
    }
    /**
     * Get's the host object.
     *
     * @return object
     */
    public function getHost()
    {
        return new Host($this->get('hostID'));
    }
    /**
     * Get's the snapin object.
     *
     * @return object
     */
    public function getSnapin()
    {
        return new Snapin($this->get('snapinID'));
    }
}
