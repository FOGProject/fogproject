<?php
/**
 * Pxe menu items manager class.
 *
 * PHP version 7.4+
 *
 * @category PXEMenuOptionsManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Pxe menu items manager class.
 *
 * @category PXEMenuOptionsManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PXEMenuOptionsManager extends FOGManagerController
{
    /**
     * The Storage point for the registration items.
     *
     * @var array
     */
    private static $_regVals = [];
    /**
     * Builds the array.
     *
     * @return array
     */
    private static function _regText()
    {
        return self::$_regVals = [
            0 => _('Not Registered Hosts'),
            1 => _('Registered Hosts'),
            2 => _('All Hosts'),
            3 => _('Debug Options'),
            4 => _('Advanced Options'),
            5 => _('Advanced Login Required'),
            6 => _('Pending Registered Hosts'),
            7 => _('Do not list on menu')
        ];
    }
    /**
     * The menu select list item.
     *
     * @param int|string $request Which item is currently selected.
     * @param string     $id      Should we send an id.
     * @param string     $extra   Raw attribute text for the select, such as
     *                            FOGPage::fogField('regMenu'). Not escaped.
     *                            Empty on the create form.
     *
     * @return string
     */
    public function regSelect($request = '', $id = '', $extra = '')
    {
        self::$selected = $request;
        ob_start();
        $sender = self::_regText();
        array_walk(
            $sender,
            self::$buildSelectBox
        );
        return sprintf(
            '<select name="regmenu" class="form-control"'
            . (
                $id ?
                ' id="'
                . $id
                . '"' :
                ''
            )
            . '%s>%s</select>',
            $extra,
            ob_get_clean()
        );
    }
    /**
     * Simple text output of reg selected.
     *
     * @param int $id The id to return string for.
     *
     * @return string
     */
    public static function regText($id)
    {
        self::_regText();
        // The API stores any number. One with no label reads as blank.
        return self::$_regVals[$id] ?? '';
    }
}
