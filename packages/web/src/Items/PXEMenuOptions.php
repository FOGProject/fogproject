<?php
/**
 * Pxe menu items class.
 *
 * PHP version 7.4+
 *
 * @category PXEMenuOptions
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Boot\IpxeScriptCheck;
use FOG\Util\PxeMenuOrder;

/**
 * Pxe menu items class.
 *
 * @category PXEMenuOptions
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PXEMenuOptions extends FOGController
{
    /**
     * The PXE menu items table.
     *
     * @var string
     */
    protected $databaseTable = 'pxeMenu';
    /**
     * The PXE menu items fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'pxeID',
        'name' => 'pxeName',
        'description' => 'pxeDesc',
        'params' => 'pxeParams',
        'default' => 'pxeDefault',
        'regMenu' => 'pxeRegOnly',
        'args' => 'pxeArgs',
        'hotkey' => 'pxeHotKeyEnable',
        'keysequence' => 'pxeKeySequence',
        'order' => 'pxeOrder'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Saves the item, after the display order passes its check.
     *
     * The check lives here and not on the page, so every write path takes
     * it: the add and edit forms, and the REST create and update routes,
     * which set fields without going through the forms (#2200). Blank or
     * null becomes NULL, a whole number from 0 up stays, and anything else
     * throws before a row is written. Changed params go through
     * IpxeScriptCheck, and a duplicate label throws the same way (#2254).
     *
     * @throws \InvalidArgumentException When the display order is not blank
     *                                   and not a whole number from 0 up, or
     *                                   the params define a label twice.
     *
     * @return object
     */
    public function save()
    {
        // Only a field the caller set: an update that leaves the order alone
        // must not write it back.
        if (isset($this->dirty['order'])) {
            $this->set('order', PxeMenuOrder::parseOrder($this->get('order')));
        }
        // The label and goto check (#2254). Errors block the save here for the
        // same reason as the order: the REST routes skip the forms. Warnings
        // do not block; the page shows them after the save.
        if (isset($this->dirty['params'])) {
            $result = IpxeScriptCheck::check((string)$this->get('params'));
            $errors = $result['errors'];
            if (count($errors) > 0) {
                throw new \InvalidArgumentException(
                    implode(' ', array_column($errors, 'message'))
                );
            }
        }
        return parent::save();
    }
}
