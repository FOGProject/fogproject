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
use FOG\Router\HTTPResponseCodes;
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
        'order' => 'pxeOrder',
        'parent' => 'pxeParentID',
        'submenu' => 'pxeSubmenu'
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
     * The most parent steps ancestors() and IpxeBootMenu::menuItem() take,
     * so corrupt data cannot loop. The test harness stub of this class
     * (tests/lib/bootmenu-harness.php) copies the value, and
     * tests/ipxe-submenu.test.php fails if the two differ.
     *
     * @var int
     */
    const MAX_DEPTH = 32;
    /**
     * The submenus this item sits in, nearest first.
     *
     * Follows the parent column up. It stops at a parent that does not exist
     * and after MAX_DEPTH steps.
     *
     * @return PXEMenuOptions[]
     */
    public function ancestors(): array
    {
        $chain = [];
        $parentID = (int)$this->get('parent');
        while ($parentID > 0 && count($chain) < self::MAX_DEPTH) {
            $parent = new PXEMenuOptions($parentID);
            if (!$parent->isValid()) {
                break;
            }
            $chain[] = $parent;
            $parentID = (int)$parent->get('parent');
        }
        return $chain;
    }
    /**
     * Saves the item, after the display order and the submenu rules pass.
     *
     * The checks live here and not on the page, so every write path takes
     * them: the add and edit forms, and the REST create and update routes,
     * which set fields without going through the forms (#2200). Blank or
     * null becomes NULL, a whole number from 0 up stays, and anything else
     * throws before a row is written. Changed params go through
     * IpxeScriptCheck, and a duplicate label throws the same way (#2254).
     *
     * @throws \InvalidArgumentException When the display order is not blank
     *                                   and not a whole number from 0 up, or
     *                                   when a submenu rule (#2254) fails, when
     *                                   the name is a label the boot menu
     *                                   builder writes, when the default
     *                                   item would not be a plain item on
     *                                   the top menu, or when the params
     *                                   define a label twice.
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
        // An item's label is its name (IpxeScriptCheck::menuLabel()). A name
        // that turns into a label the builder writes itself (MENU, bootme,
        // fog.back) would be emitted first and take over every goto to it,
        // so Back, for one, would run that item's script.
        if (isset($this->dirty['name'])
            && in_array(
                IpxeScriptCheck::menuLabel($this->get('name')),
                IpxeScriptCheck::reservedLabels(),
                true
            )
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The name %s is used by the boot menu itself.'),
                    $this->get('name')
                )
            );
        }
        if (isset($this->dirty['submenu'])) {
            $this->set('submenu', $this->get('submenu') ? 1 : 0);
        }
        if (isset($this->dirty['parent'])) {
            $this->_checkParent();
        }
        if (isset($this->dirty['submenu']) && !$this->get('submenu')) {
            $this->_checkNoChildren();
        }
        if (isset($this->dirty['default']) || isset($this->dirty['parent'])
            || isset($this->dirty['submenu'])
        ) {
            $this->_checkDefault();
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
    /**
     * Refuses a parent that is not a valid place for this item.
     *
     * Blank, null and 0 mean the top level and are stored as NULL. Anything
     * else must be the id of an existing submenu that is not this item and
     * whose own parents do not lead back to this item, which would be a loop.
     *
     * @throws \InvalidArgumentException
     *
     * @return void
     */
    private function _checkParent()
    {
        $raw = $this->get('parent');
        if (!is_scalar($raw) && null !== $raw) {
            throw new \InvalidArgumentException(
                _('The parent menu is not valid.')
            );
        }
        if (null === $raw || false === $raw || '' === trim((string)$raw)
            || '0' === trim((string)$raw)
        ) {
            $this->set('parent', null);
            return;
        }
        $parentID = filter_var(
            $raw,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (false === $parentID) {
            throw new \InvalidArgumentException(
                _('The parent menu is not valid.')
            );
        }
        $parent = new PXEMenuOptions($parentID);
        if (!$parent->isValid() || 1 !== (int)$parent->get('submenu')) {
            throw new \InvalidArgumentException(
                _('The parent menu must be an existing submenu.')
            );
        }
        // IpxeBootMenu::menuItem() walks at most MAX_DEPTH parents and
        // refuses anything deeper, so a deeper item would save and then
        // never open. Refuse it here instead. A moved submenu takes its own
        // items with it, so the deepest of those is what must still fit.
        // This also keeps every chain short enough for ancestors() to see a
        // loop. A leaf is held to the same limit as a submenu, one level
        // stricter than the walk needs, to keep one rule.
        $ownID = (int)$this->get('id');
        // The loop first, so a move under its own items gets the loop
        // message and not the depth one. A new item is nobody's parent yet,
        // so it cannot be in a loop. The parent itself, then every submenu
        // above it.
        if ($ownID > 0) {
            foreach (array_merge([$parent], $parent->ancestors()) as $above) {
                if ((int)$above->get('id') === $ownID) {
                    throw new \InvalidArgumentException(
                        _('A menu cannot be placed inside itself.')
                    );
                }
            }
        }
        $below = $ownID > 0 ? $this->_levelsBelow($ownID) : 0;
        if (count($parent->ancestors()) + 1 + $below >= self::MAX_DEPTH) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('Submenus can be at most %d levels deep.'),
                    self::MAX_DEPTH - 1
                )
            );
        }
        $this->set('parent', $parentID);
    }
    /**
     * Refuses a default item the countdown cannot boot.
     *
     * The countdown runs on the top menu only, and it picks an item on that
     * screen. An item inside a submenu is not on it, and a submenu has no
     * countdown of its own, so either would leave an unattended host at the
     * menu or booting the wrong item (#2254).
     *
     * @throws \InvalidArgumentException
     *
     * @return void
     */
    private function _checkDefault()
    {
        if (!(int)$this->get('default') || $this->canBeDefault()) {
            return;
        }
        throw new \InvalidArgumentException(
            (int)$this->get('parent') > 0
            ? _('The default item must be on the top menu. The countdown cannot open a submenu.')
            : _('A submenu cannot be the default item. It has no countdown, so the host would wait at the menu.')
        );
    }
    /**
     * Whether the top menu's countdown can boot this item: a plain item on
     * the top menu. save() and IpxeBootMenu both ask this one rule.
     *
     * @return bool
     */
    public function canBeDefault(): bool
    {
        return (int)$this->get('parent') < 1 && !(int)$this->get('submenu');
    }
    /**
     * Deletes the item, unless it is a submenu that still holds items.
     *
     * @param string $key the field to delete by
     *
     * @throws \InvalidArgumentException when items sit in this submenu
     *
     * @return bool
     */
    public function destroy($key = 'id')
    {
        if (empty($key) || 'id' === $key) {
            self::assertNoItemsLeftBehind([(int)$this->get('id')]);
        }
        return parent::destroy($key);
    }
    /**
     * Refuses a delete that would leave a submenu's items behind.
     *
     * The foreign key moves them to the top menu, where a goto fog.back or a
     * goto to a sibling that was on the submenu fails at boot (#2254). The
     * items must be moved, or deleted in the same request. Route::deletemass()
     * and destroy() both call this, so the REST, list and edit page deletes
     * hold the same rule.
     *
     * @param int[] $ids the items being deleted
     *
     * @throws \InvalidArgumentException 409 when one still holds an item
     *                                   that is not being deleted too
     *
     * @return void
     */
    public static function assertNoItemsLeftBehind(array $ids)
    {
        $ids = array_map('intval', $ids);
        foreach ($ids as $id) {
            if ($id < 1) {
                continue;
            }
            if (array_diff(self::_childIDs($id), $ids)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('%s still has items in it. Move them or delete them first.'),
                        (string)(new PXEMenuOptions($id))->get('name')
                    ),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
    }
    /**
     * Refuses to clear the submenu flag while items sit in this submenu.
     *
     * @throws \InvalidArgumentException
     *
     * @return void
     */
    private function _checkNoChildren()
    {
        $ownID = (int)$this->get('id');
        if ($ownID < 1) {
            return;
        }
        if (count(self::_childIDs($ownID)) > 0) {
            throw new \InvalidArgumentException(
                _('This menu still has items in it. Move them first.')
            );
        }
    }
    /**
     * The ids of the items whose parent is this one.
     *
     * @param int $id the item
     *
     * @return int[]
     */
    private static function _childIDs($id)
    {
        $rows = self::$DB->query(
            'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeParentID`=:id',
            [],
            [':id' => (int)$id]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $ids = [];
        foreach ((array)$rows as $row) {
            $childID = (int)(is_array($row) ? ($row['pxeID'] ?? 0) : 0);
            if ($childID > 0) {
                $ids[] = $childID;
            }
        }
        return $ids;
    }
    /**
     * How many levels of items sit below an item: 0 for an item with none.
     *
     * Reads one level at a time and stops at MAX_DEPTH, so a loop in the
     * data cannot keep it going.
     *
     * @param int $id the item
     *
     * @return int
     */
    private function _levelsBelow($id)
    {
        $levels = 0;
        $current = [(int)$id];
        $seen = [(int)$id => true];
        while (count($current) > 0 && $levels < self::MAX_DEPTH) {
            $next = [];
            foreach ($current as $parentID) {
                foreach (self::_childIDs($parentID) as $childID) {
                    if (!isset($seen[$childID])) {
                        $seen[$childID] = true;
                        $next[] = $childID;
                    }
                }
            }
            if (count($next) > 0) {
                $levels++;
            }
            $current = $next;
        }
        return $levels;
    }
}
