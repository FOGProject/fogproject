<?php
/**
 * One item of a bundle: a software entry, a snapin or a printer (#2707).
 *
 * PHP version 7.4+
 *
 * @category BundleItem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One item of a bundle: a software entry, a snapin or a printer (#2707).
 *
 * @category BundleItem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BundleItem extends FOGController
{
    /**
     * The kinds of item a bundle holds.
     */
    const TYPES = ['software', 'snapin', 'printer'];
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'bundleItems';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'biID',
        'bundleID' => 'biBundleID',
        'type' => 'biType',
        'itemID' => 'biItemID',
        'sequence' => 'biSequence',
        // 'present' or 'absent' for a software item; empty (NULL) uses the
        // entry's own state, as a group link does. Empty for any other type.
        'state' => 'biState'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'bundleID',
        'type',
        'itemID'
    ];
    /**
     * Saves, refusing a type that is not software, snapin or printer, a bad
     * state, and a state on an item that is not software.
     *
     * Here and not only on the page, because the REST API sets fields
     * directly.
     *
     * @throws \Exception code 400 for a refused type or state
     *
     * @return object|bool
     */
    public function save()
    {
        $type = (string)$this->get('type');
        if (!in_array($type, self::TYPES, true)) {
            throw new \Exception(
                _('Type must be software, snapin or printer.'),
                400
            );
        }
        $state = (string)$this->get('state');
        if ('software' !== $type && '' !== $state) {
            throw new \Exception(
                _('Only a software item can have a state.'),
                400
            );
        }
        Software::assertLinkState($state);
        return parent::save();
    }
}
