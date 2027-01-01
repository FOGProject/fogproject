<?php
/**
 * The printer association class.
 *
 * PHP version 7.4+
 *
 * @category PrinterAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Service\RemoteHostPrinterApply;

/**
 * The printer association class.
 *
 * @category PrinterAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PrinterAssociation extends FOGController
{
    /**
     * The printer assoc table.
     *
     * @var string
     */
    protected $databaseTable = 'printerAssoc';
    /**
     * The printer assoc fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'paID',
        'hostID' => 'paHostID',
        'printerID' => 'paPrinterID',
        'isDefault' => 'paIsDefault',
        'appliedAt' => 'paAppliedAt',
        'error' => 'paError'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'printerID'
    ];
    /**
     * Stores the assignment. One that a person makes, or moves to another host
     * or printer, belongs to this server from then on: it is exported to other
     * servers again (#3089). A new default flag or applied state alone keeps
     * the mark of the remote server.
     *
     * @return bool|object
     */
    public function save()
    {
        $made = (int)$this->get('id') < 1
            || (int)$this->get('hostID') !== (int)($this->original['hostID'] ?? 0)
            || (int)$this->get('printerID') !== (int)($this->original['printerID'] ?? 0);
        if (!$made || !RemoteHostPrinterApply::supported()) {
            return parent::save();
        }
        return self::$DB->transaction(function () {
            $saved = parent::save();
            if ($saved) {
                $clear = self::$DB->link()->prepare(
                    'UPDATE `printerAssoc` SET `paRemoteApplied` = 0
                    WHERE `paHostID` = ? AND `paPrinterID` = ? AND `paRemoteApplied` <> 0'
                );
                $clear->execute([(int)$this->get('hostID'), (int)$this->get('printerID')]);
            }
            return $saved;
        });
    }
    /**
     * Return the host object.
     *
     * @return object
     */
    public function getHost()
    {
        return new Host($this->get('hostID'));
    }
    /**
     * Return the printer object.
     *
     * @return object
     */
    public function getPrinter()
    {
        return new Printer($this->get('printerID'));
    }
    /**
     * Returns if the printer is default or not.
     *
     * @return bool
     */
    public function isDefault()
    {
        return (bool)($this->get('isDefault') === 1);
    }
}
