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

use FOG\Audit\Audit;
use FOG\Base\FOGController;
use FOG\Boot\IpxeScriptCheck;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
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
        'submenu' => 'pxeSubmenu',
        // The WinPE media of a WinPE entry (#2914); NULL for any other entry.
        'winpeID' => 'pxeWinpeID'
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
     * The most `_copyN` names cloneName() tries before it gives up, so a
     * table full of copies cannot keep the search going.
     *
     * @var int
     */
    const COPY_SEARCH_MAX = 1000;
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
     * Sets a value. The submenu flag becomes 1 or 0 here, as save() makes it,
     * so a check of the value (the REST type check, #2698) sees what is stored.
     *
     * @param string $key   The key to set.
     * @param mixed  $value The value to set.
     *
     * @return object
     */
    public function set($key, $value)
    {
        if ('submenu' === $this->key($key)) {
            $value = $value ? 1 : 0;
        }

        return parent::set($key, $value);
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
     * @return bool|object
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
        if (isset($this->dirty['winpeID']) || isset($this->dirty['submenu'])) {
            $this->_checkWinpe();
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
     * Writes the order and the parent of each item in a plan (#2254).
     *
     * Each item goes through save(), so a bad drop meets the same rules as
     * an edit form or the REST routes: the parent must be a submenu, no
     * loop, no deeper than the cap. The first refusal throws. The caller
     * wraps the call in a transaction, so a refusal leaves nothing written.
     * The order and the parent are set only when they change, and an item
     * that changes neither is not written. So a legacy row that already
     * breaks a rule is not refused for a save that does not touch it.
     *
     * A submenu screen holds only its own items, so a goto from an item to
     * an item on another screen fails at boot. The items are read before the
     * writes and built again from the plan, and
     * IpxeScriptCheck::changeWarnings() returns the warnings the move adds:
     * a goto it broke, or a label that now collides. A warning never blocks
     * the save.
     *
     * @param array[] $plan PxeMenuOrder::plan(): ['id', 'order', 'parent']
     *
     * @throws \InvalidArgumentException When save() refuses a write.
     * @throws \Exception                When a write fails.
     *
     * @return string[] One message per warning, each naming its item.
     */
    public static function saveTree(array $plan)
    {
        $before = (array)Route::getList('pxemenuoptions');
        $parents = [];
        foreach ($plan as $write) {
            $parents[(int)$write['id']] = (int)$write['parent'];
        }
        $after = [];
        $moved = [];
        foreach ($before as $row) {
            $row = clone $row;
            if (isset($parents[(int)$row->id])
                && $parents[(int)$row->id] !== (int)($row->parent ?? 0)
            ) {
                $row->parent = $parents[(int)$row->id];
                $moved[] = (int)$row->id;
            }
            $after[] = $row;
        }
        foreach ($plan as $write) {
            $item = new PXEMenuOptions($write['id']);
            if (!$item->isValid()) {
                throw new \Exception(_('A menu item in the list does not exist.'));
            }
            $changed = false;
            // get() answers '' for a blank order.
            if ((string)$item->get('order') !== (string)$write['order']) {
                $item->set('order', $write['order']);
                $changed = true;
            }
            if ((int)$item->get('parent') !== (int)$write['parent']) {
                $item->set('parent', $write['parent'] ?: '');
                $changed = true;
            }
            if ($changed && !$item->save()) {
                throw new \Exception(_('Saving the order failed!'));
            }
        }
        // The moved items get every warning, a label that now collides
        // included; the others get only what the move broke: a goto, or a
        // label of theirs that a moved item's name now collides with.
        return IpxeScriptCheck::changeWarnings($before, $after, $moved);
    }
    /**
     * Makes a copy of this item (#2254).
     *
     * The copy takes the description, params, regMenu, args, hotkey,
     * keysequence, parent and submenu. It is not the default and has no
     * order. It copies no child: the items that name this one as their
     * parent keep it. It copies the password, so a copy of a protected item
     * is protected (see _copyPassword()). The name is `<name>_copy`, then
     * `_copy2`, `_copy3` and on, until no item holds it. A name too long
     * for the column loses the end of the original name, never the suffix.
     *
     * @param int $userID The administrator who clones it, for the audit row.
     *
     * @throws \InvalidArgumentException When this item does not exist, or
     *                                   when save() refuses the copy.
     * @throws \Exception                When no free name is found, or the
     *                                   password could not be copied.
     *
     * @return PXEMenuOptions The saved copy.
     */
    public function cloneItem($userID = 0)
    {
        $name = $this->cloneName();
        $copy = new PXEMenuOptions();
        $copy
            ->set('name', $name)
            ->set('description', (string)$this->get('description'))
            ->set('params', (string)$this->get('params'))
            ->set('regMenu', $this->get('regMenu'))
            ->set('args', (string)$this->get('args'))
            ->set('hotkey', (int)$this->get('hotkey'))
            ->set('keysequence', (string)$this->get('keysequence'))
            ->set('submenu', (int)$this->get('submenu'))
            ->set('default', 0)
            ->set('order', null);
        $parent = (int)$this->get('parent');
        if ($parent > 0) {
            $copy->set('parent', $parent);
        }
        // A copy of a WinPE entry boots the same media (#2914).
        $winpe = (int)$this->get('winpeID');
        if ($winpe > 0) {
            $copy->set('winpeID', $winpe);
        }
        if (!$copy->save()) {
            throw new \Exception(_('Clone menu failed!'));
        }
        $this->_copyPassword($copy, $userID);
        $this->_copyNetworks($copy);
        return $copy;
    }
    /**
     * Limits the copy to the networks of this item (#2313), or removes it.
     *
     * The networks are in their own table, so the row copy does not carry
     * them. A copy of a limited item must not show on every network.
     *
     * @param PXEMenuOptions $copy The saved copy.
     *
     * @throws \Exception When the networks could not be copied.
     *
     * @return void
     */
    private function _copyNetworks(PXEMenuOptions $copy)
    {
        $copied = (new NetworkScopeManager())->copyMenuScopes(
            (int)$this->get('id'),
            (int)$copy->get('id')
        );
        if (false !== $copied) {
            // An original with no networks gives the copy none: nothing to
            // record.
            if ($copied > 0) {
                PxeMenuPassword::audit(
                    Audit::IPXEMENU_NETWORKS_SET,
                    (int)$copy->get('id'),
                    sprintf(
                        'networks copied from item %d',
                        (int)$this->get('id')
                    ),
                    ['permission' => 'ipxe.create']
                );
            }
            return;
        }
        $removed = false;
        try {
            $removed = (bool)$copy->destroyGenerated();
        } catch (\Exception $e) {
            $removed = false;
        }
        throw new \Exception(
            $removed
                ? _('Copying the networks failed, so the clone was removed.')
                : sprintf(
                    _('Copying the networks failed, and removing the copy failed too. Limit %s to its networks now.'),
                    (string)$copy->get('name')
                )
        );
    }
    /**
     * Gives the copy this item's password, or removes the copy (#2254).
     *
     * The password is in its own table, so the row copy does not carry it.
     * A copy of a protected item must not be open. has() is true when the
     * store cannot be read, so an unreadable store refuses the clone too.
     * When the copy cannot be removed either, the message names it, because
     * it is now an open item.
     *
     * @param PXEMenuOptions $copy   The saved copy.
     * @param int            $userID The administrator who cloned it.
     *
     * @throws \Exception When the password could not be copied.
     *
     * @return void
     */
    private function _copyPassword(PXEMenuOptions $copy, $userID)
    {
        $fromID = (int)$this->get('id');
        if (!PxeMenuPassword::has($fromID)
            || PxeMenuPassword::copy($fromID, (int)$copy->get('id'), $userID)
        ) {
            return;
        }
        $removed = false;
        try {
            $removed = (bool)$copy->destroyGenerated();
        } catch (\Exception $e) {
            $removed = false;
        }
        if (!$removed) {
            throw new \Exception(
                sprintf(
                    _('Copying the password failed, and removing the copy failed too. Delete %s now: it has no password.'),
                    (string)$copy->get('name')
                )
            );
        }
        throw new \Exception(
            _('Copying the password failed, so the clone was removed.')
        );
    }
    /**
     * Removes an unfinished clone or an entry owned by a registration profile.
     *
     * @return bool|object
     */
    public function destroyGenerated()
    {
        self::assertNoItemsLeftBehind([(int)$this->get('id')]);
        return parent::destroy();
    }

    /**
     * The name a copy of this item takes.
     *
     * `<name>_copy`, then `_copy2`, `_copy3` and on, until no item holds it.
     * A name too long for the column loses the end of the original name,
     * never the suffix. The page asks for it to build the warnings before
     * the copy is saved.
     *
     * @throws \InvalidArgumentException When this item does not exist.
     * @throws \Exception                When no free name is found.
     *
     * @return string
     */
    public function cloneName()
    {
        if (!$this->isValid()) {
            throw new \InvalidArgumentException(
                _('The menu item to clone does not exist.')
            );
        }
        $manager = new PXEMenuOptionsManager();
        $base = (string)$this->get('name');
        $name = '';
        for ($n = 1; $n <= self::COPY_SEARCH_MAX; $n++) {
            $suffix = 1 === $n ? '_copy' : '_copy' . $n;
            // pxeName is varchar(100).
            $name = mb_substr($base, 0, 100 - strlen($suffix), 'UTF-8')
                . $suffix;
            if (!$manager->exists($name)) {
                break;
            }
            $name = '';
        }
        if ('' === $name) {
            throw new \Exception(_('No free name was found for the copy.'));
        }
        return $name;
    }
    /**
     * Refuses WinPE media that does not exist, and a WinPE submenu (#2914).
     *
     * Blank, null and 0 mean no media and are stored as NULL. Anything else
     * must be the id of an existing winpeMedia row. The check lives here, so
     * the add and edit forms and the REST routes take it. The database
     * foreign key would refuse a missing id too, but with a generic error.
     * An incomplete row is allowed: the boot menu hides that entry until the
     * files are in.
     *
     * @throws \InvalidArgumentException
     *
     * @return void
     */
    private function _checkWinpe()
    {
        $raw = $this->get('winpeID');
        // A JSON true would read as '1' and name media 1: refuse it. A
        // false stays "no media", as an empty value does.
        if ((!is_scalar($raw) && null !== $raw) || true === $raw) {
            throw new \InvalidArgumentException(
                _('The WinPE media is not valid.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if (null === $raw || false === $raw || '' === trim((string)$raw)
            || '0' === trim((string)$raw)
        ) {
            $this->set('winpeID', null);
            return;
        }
        $mediaID = filter_var(
            $raw,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (false === $mediaID || !(new WinpeMedia($mediaID))->isValid()) {
            throw new \InvalidArgumentException(
                _('The WinPE media does not exist.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($this->get('submenu')) {
            throw new \InvalidArgumentException(
                _('A submenu cannot be a WinPE entry.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('winpeID', $mediaID);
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
     * @return bool|object
     */
    public function destroy($key = 'id')
    {
        $key = $key ?: 'id';
        if (!$this->key($key) || !isset($this->databaseFields[$key])) {
            return false;
        }
        $value = $this->get($key);
        if (null === $value || '' === $value || ('id' === $key && (int)$value < 1)) {
            return false;
        }
        if ('id' === $key) {
            self::assertNoItemsLeftBehind([(int)$value]);
        }
        Route::asValue(static function () use ($key, $value) {
            Route::deletemass('pxemenuoptions', [$key => [$value]]);
        });
        return $this;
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
    public static function assertNoItemsLeftBehind(array $ids, $lock = false)
    {
        $ids = array_map('intval', $ids);
        foreach ($ids as $id) {
            if ($id < 1) {
                continue;
            }
            if (array_diff(self::_childIDs($id, $lock), $ids)) {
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
    private static function _childIDs($id, $lock = false)
    {
        $rows = self::$DB->query(
            'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeParentID`=:id' . ($lock ? ' FOR UPDATE' : ''),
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
