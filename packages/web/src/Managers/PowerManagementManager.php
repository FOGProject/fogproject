<?php
/**
 * Powermanagement manager mass management class.
 *
 * PHP version 7.4+
 *
 * @category PowerManagementManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Powermanagement manager mass management class.
 *
 * @category PowerManagementManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PowerManagementManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'powerManagement';
    /**
     * Gets the predefined actions.
     *
     * @param string $selected the item that is selected
     * @param bool   $array    the item is an array
     * @param string $id       the id to set this with.
     * @param string $extra    raw attribute text for the select, such as
     *                         FOGPage::fogNoField(). Not escaped.
     *
     * @return string
     */
    public function getActionSelect(
        $selected = '',
        $array = false,
        $id = '',
        $extra = ''
    ) {
        $types = [
            'shutdown' => _('Shutdown'),
            'reboot' => _('Reboot'),
            'wol' => _('Wake On Lan'),
        ];
        self::$HookManager->processEvent(
            'PM_ACTION_TYPES',
            ['types' => &$types]
        );
        ob_start();
        foreach ((array) $types as $val => &$text) {
            printf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e(trim($val)),
                // A $template arm used to sit in front of this, testing a
                // variable this method never had -- getActionSelect() takes
                // $selected, $array and $id. isset() made it permanently
                // false, so $selected has always been the only test.
                (
                    trim($selected) === trim($val) ?
                    ' selected' :
                    ''
                ),
                \Initiator::e($text)
            );
        }

        return sprintf(
            '<select class="pmaction form-control" name="action%s"%s%s>%s%s</select>',
            (
                $array !== false ?
                '[]' :
                ''
            ),
            (
                $id ?
                ' id="'.$id.'"' :
                ''
            ),
            $extra,
            (
                $array === false ?
                sprintf(
                    '<option value="">- %s -</option>',
                    _('Please select an option')
                ) :
                ''
            ),
            ob_get_clean()
        );
    }
}
