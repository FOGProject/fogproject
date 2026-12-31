<?php
/**
 * A Quick Registration Profile (#2201).
 *
 * PHP version 7.4+
 *
 * @category RegProfile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Boot\Registration;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Managers\RegProfileManager;
use FOG\Router\Route;
use FOG\Util\PxeMenuOrder;

/**
 * A Quick Registration Profile (#2201).
 *
 * A named set of the FOG_QUICKREG_* values. The boot option
 * `regprofile=<slug>` picks one for a registration.
 *
 * @category RegProfile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RegProfile extends FOGController
{
    /**
     * The slug rule: lower case letters, digits and hyphens, 64 at most,
     * starting with a letter or a digit.
     */
    const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';
    /**
     * The pxeMenu regMenu value that shows an entry to hosts that are not
     * registered. It is key 0 of PXEMenuOptionsManager::_regText(), the
     * "Not Registered Hosts" text.
     */
    const MENU_NOT_REGISTERED = 0;
    /**
     * The pxeMenu regMenu value that hides an entry from every menu. It is
     * key 7 of PXEMenuOptionsManager::_regText(), the "Do not list on menu"
     * text.
     */
    const MENU_HIDDEN = 7;
    /**
     * The name of the built-in Quick Registration menu entry. A profile's
     * entry is placed directly after it.
     */
    const QUICKREG_MENU_NAME = 'fog.reg';
    /**
     * The profiles table.
     *
     * @var string
     */
    protected $databaseTable = 'regProfiles';
    /**
     * The profile fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rpID',
        'name' => 'rpName',
        'slug' => 'rpSlug',
        'description' => 'rpDesc',
        'mask' => 'rpMask',
        'nextNumber' => 'rpNextNumber',
        'imageID' => 'rpImageID',
        'productKey' => 'rpProductKey',
        'deploy' => 'rpDeploy',
        'enabled' => 'rpEnabled',
        'manageMenu' => 'rpManageMenu',
        'menuID' => 'rpMenuID',
        'createdTime' => 'rpCreatedTime',
        'createdBy' => 'rpCreatedBy',
        // The task of `deploy` ends with a shutdown (#4609). Without `deploy`
        // there is no task, and the value has no effect.
        'shutdown' => 'rpShutdown'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'slug',
        'mask'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'groups'
    ];
    /**
     * Loads the groups a host registered through this profile joins.
     *
     * @return void
     */
    protected function loadGroups()
    {
        $find = ['regprofileID' => $this->get('id')];
        $this->set(
            'groups',
            (array) Route::getIds('regprofilegroup', $find, 'groupID')
        );
    }
    /**
     * Add groups to the profile.
     *
     * @param array $addArray The group ids to add.
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addRemItem('groups', (array) $addArray, 'merge');
    }
    /**
     * Remove groups from the profile.
     *
     * @param array $removeArray The group ids to remove.
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->addRemItem('groups', (array) $removeArray, 'diff');
    }
    /**
     * The refusal for a next number that is not a whole number from 0 up.
     *
     * One text for the model and the page, so the two cannot drift apart.
     *
     * @return string
     */
    public static function nextNumberMessage()
    {
        return _('The next number must be a whole number, zero or more.');
    }
    /**
     * How many of these ids name a row of the table.
     *
     * A direct count, not Route::getCount(): the question is whether the
     * row exists, not whether the signed-in user may see it.
     *
     * @param string $table  the table (a literal from this class)
     * @param string $column the id column (a literal from this class)
     * @param array  $ids    the ids to look for
     *
     * @return int
     */
    private static function _countRows($table, $column, array $ids)
    {
        $params = [];
        $marks = [];
        foreach (array_values($ids) as $i => $id) {
            $marks[] = ':id' . $i;
            $params[':id' . $i] = (int) $id;
        }
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `total` FROM `' . $table . '` WHERE `'
            . $column . '` IN (' . implode(',', $marks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return (int) ($rows[0]['total'] ?? 0);
    }
    /**
     * The refusal text for a slug that breaks SLUG_PATTERN.
     *
     * @return string
     */
    public static function slugMessage()
    {
        return _(
            'The slug may hold lower case letters, digits and '
            . 'hyphens, must start with a letter or a digit, and '
            . 'may be 64 characters at most.'
        );
    }
    /**
     * The refusal text for a mask with no * in it.
     *
     * @return string
     */
    public static function maskMessage()
    {
        return _(
            'The hostname mask needs at least one * for the '
            . 'host number.'
        );
    }
    /**
     * Every format problem in the slug and the mask, by field.
     *
     * The REST create reports these together with the missing required
     * fields (#3294). save() still refuses the first one it meets.
     *
     * @return array field name => message
     */
    public function formatProblems()
    {
        $problems = [];
        if (!preg_match(self::SLUG_PATTERN, (string) $this->get('slug'))) {
            $problems['slug'] = self::slugMessage();
        }
        if (Registration::maskPaddingLength($this->get('mask')) < 1) {
            $problems['mask'] = self::maskMessage();
        }
        return $problems;
    }
    /**
     * Refuses a profile registration cannot use.
     *
     * Here and not only on the page, because the REST API sets fields
     * directly and never sees the page's checks.
     *
     * @param int $ownedMenuID the menu entry this profile owns, 0 for none
     *
     * @throws \InvalidArgumentException on the first thing wrong
     *
     * @return void
     */
    private function _assertUsable($ownedMenuID)
    {
        $slug = (string) $this->get('slug');
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            throw new \InvalidArgumentException(self::slugMessage());
        }
        if ((new RegProfileManager())->exists(
            $slug,
            $this->get('id'),
            'slug'
        )) {
            throw new \InvalidArgumentException(
                _('A profile already uses this slug.')
            );
        }
        if (Registration::maskPaddingLength($this->get('mask')) < 1) {
            throw new \InvalidArgumentException(self::maskMessage());
        }
        $next = $this->get('nextNumber');
        if ('' !== (string) $next
            && false === filter_var(
                $next,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0]]
            )
        ) {
            throw new \InvalidArgumentException(
                self::nextNumberMessage()
            );
        }
        $imageID = $this->get('imageID');
        if ('' !== (string) $imageID && null !== $imageID) {
            $id = filter_var(
                $imageID,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if (false === $id
                || self::_countRows('images', 'imageID', [$id]) < 1
            ) {
                throw new \InvalidArgumentException(
                    _('The image does not exist.')
                );
            }
        }
        // A name another entry holds is refused, not adopted or overwritten.
        // Here, before the save, so a refusal leaves the profile as it was.
        if ($this->_managesMenu()
            && (new PXEMenuOptionsManager())->exists(
                $this->_menuName(),
                $ownedMenuID
            )
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _(
                        'A menu entry named %s already exists and this '
                        . 'profile does not own it. Rename or delete that '
                        . 'entry, or change the slug.'
                    ),
                    $this->_menuName()
                )
            );
        }
        if ($this->isDirty('groups')) {
            $groups = array_values(
                array_unique(self::positiveIntIds($this->get('groups')))
            );
            if (count($groups)
                && self::_countRows('groups', 'groupID', $groups)
                    !== count($groups)
            ) {
                throw new \InvalidArgumentException(
                    _('A group in the list does not exist.')
                );
            }
        }
    }
    /**
     * Moves the counter, if it still holds the value the caller saw.
     *
     * A compare-and-set: the UPDATE matches only while rpNextNumber equals
     * $shown. Registrations that claimed numbers since then have moved it,
     * and overwriting would hand their numbers out again.
     *
     * @param mixed $new   the number the administrator wants next
     * @param mixed $shown the number the page showed when it loaded
     *
     * @throws \InvalidArgumentException when the value is bad or the counter
     *                                   moved since the page loaded
     *
     * @return object
     */
    public function changeNextNumber($new, $shown)
    {
        $options = ['options' => ['min_range' => 0]];
        $newInt = filter_var($new, FILTER_VALIDATE_INT, $options);
        $shownInt = filter_var($shown, FILTER_VALIDATE_INT, $options);
        if (false === $newInt || false === $shownInt) {
            throw new \InvalidArgumentException(
                self::nextNumberMessage()
            );
        }
        $res = self::$DB->query(
            'UPDATE `regProfiles` SET `rpNextNumber`=:new '
            . 'WHERE `rpID`=:id AND `rpNextNumber`=:shown',
            [],
            [
                ':new' => $newInt,
                ':id' => (int) $this->get('id'),
                ':shown' => $shownInt
            ]
        );
        if ($res->error || $res->affectedRows() < 1) {
            $rows = self::$DB->query(
                'SELECT `rpNextNumber` AS `current` FROM `regProfiles` '
                . 'WHERE `rpID`=:id',
                [],
                [':id' => (int) $this->get('id')]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            throw new \InvalidArgumentException(
                sprintf(
                    _(
                        'The next number changed after this page loaded. '
                        . 'It is now %s. Reload the page and try again.'
                    ),
                    (string) ($rows[0]['current'] ?? '?')
                )
            );
        }
        // Straight into $data, not set(): the row is already written above,
        // so the value must NOT be dirty. save() persists only dirty columns
        // and would otherwise write it a second time.
        $this->data['nextNumber'] = $newInt;
        return $this;
    }
    /**
     * Whether this profile keeps its own iPXE menu entry.
     *
     * A profile that never set the flag takes the column default, 1.
     *
     * @return bool
     */
    private function _managesMenu()
    {
        $flag = $this->get('manageMenu');
        return null === $flag || '' === $flag ? true : (bool) (int) $flag;
    }
    /**
     * The name of this profile's menu entry.
     *
     * @return string
     */
    private function _menuName()
    {
        return 'fog.reg.' . $this->get('slug');
    }
    /**
     * What the database holds for this profile before this save.
     *
     * The stored row, not the object: the object can carry a value a REST
     * call set, and only the stored menuID says which entry the profile owns.
     *
     * @return array|null [name, enabled, menuID], null for a profile not
     *                    stored
     */
    private function _storedState()
    {
        $id = (int) $this->get('id');
        if ($id < 1) {
            return null;
        }
        $rows = self::$DB->query(
            'SELECT `rpName`,`rpEnabled`,`rpMenuID` FROM `regProfiles` '
            . 'WHERE `rpID`=:id',
            [],
            [':id' => $id]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!isset($rows[0])) {
            return null;
        }
        return [
            'name' => (string) $rows[0]['rpName'],
            'enabled' => (int) $rows[0]['rpEnabled'],
            'menuID' => (int) ($rows[0]['rpMenuID'] ?? 0)
        ];
    }
    /**
     * Writes the owned menu entry id, or clears it.
     *
     * The only writer of rpMenuID: save() leaves the column out of its
     * write, so a REST call cannot point a profile at an entry it did not
     * make.
     *
     * @param int|null $menuID the entry id, null for none
     *
     * @return bool false when the server refused the write
     */
    private function _storeMenuID($menuID)
    {
        $res = self::$DB->query(
            'UPDATE `regProfiles` SET `rpMenuID`=:menu WHERE `rpID`=:id',
            [],
            [':menu' => $menuID, ':id' => (int) $this->get('id')]
        );
        if (false !== $res->error) {
            return false;
        }
        // Straight into $data, not set(): intentionally not dirty-tracked.
        // The row is already written above, and save() never carries it.
        $this->data['menuID'] = $menuID;
        return true;
    }
    /**
     * Loads a menu entry by id.
     *
     * @param int $menuID the entry id
     *
     * @return PXEMenuOptions|null null when no such entry exists
     */
    private static function _menuRow($menuID)
    {
        if ($menuID < 1) {
            return null;
        }
        $row = new PXEMenuOptions($menuID);
        return $row->isValid() ? $row : null;
    }
    /**
     * Where a new entry goes: directly after Quick Registration (#3052).
     *
     * The order is one more than the built-in entry's order. Ties are
     * allowed, because the menu sorts by order and then by id (#2200). It is
     * null when that entry has no order, which puts the new entry after every
     * numbered one. The parent is the submenu that holds Quick Registration,
     * so the new entry sits beside it. It is null when there is not exactly
     * one Quick Registration entry, or when it is on the top menu.
     *
     * @return array{order: int|null, parent: int|null}
     */
    private static function _quickRegPlacement()
    {
        $rows = self::$DB->query(
            'SELECT `pxeOrder`,`pxeParentID` FROM `pxeMenu` WHERE `pxeName`=:name',
            [],
            [':name' => self::QUICKREG_MENU_NAME]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $order = $rows[0]['pxeOrder'] ?? null;
        $placement = [
            'order' => null === $order || '' === $order
                ? null
                : min(PxeMenuOrder::MAX, (int) $order + 1),
            'parent' => null,
        ];
        $parentID = 1 === count((array) $rows)
            ? (int) ($rows[0]['pxeParentID'] ?? 0)
            : 0;
        if ($parentID > 0) {
            $parent = self::_menuRow($parentID);
            if ($parent && (int) $parent->get('submenu') === 1) {
                $placement['parent'] = $parentID;
            }
        }
        return $placement;
    }
    /**
     * The regMenu value for the profile's enabled state.
     *
     * @param int $enabled 1 when the profile is enabled
     *
     * @return int
     */
    private static function _menuVisibility($enabled)
    {
        return $enabled ? self::MENU_NOT_REGISTERED : self::MENU_HIDDEN;
    }
    /**
     * Brings the owned menu entry in line with the saved profile.
     *
     * Runs after a successful save. The entry is the one whose id the
     * database holds in rpMenuID and no other: never one found by name.
     *
     *  - The box is off: the owned entry is deleted and rpMenuID cleared.
     *  - There is no entry: one is created after Quick Registration.
     *  - There is an entry: its name and args are updated, and its params
     *    are emptied. Its description is updated only when the profile's
     *    name changed in this save.
     *    Its visibility changes only when `enabled` changed in this save, so
     *    a visibility an administrator set by hand survives. Its order, and
     *    everything else about it, is never written after the create.
     *
     * @param array|null $stored the state before the save, null for a new one
     *
     * @throws \Exception when the entry cannot be written
     *
     * @return void
     */
    private function _syncMenu($stored)
    {
        $menuID = (int) ($stored['menuID'] ?? 0);
        $row = self::_menuRow($menuID);
        if (!$this->_managesMenu()) {
            if ($row) {
                $row->destroyGenerated();
            }
            if ($menuID && !$this->_storeMenuID(null)) {
                throw new \Exception(_('The profile was saved. Its menu entry was not.'));
            }
            return;
        }
        $enabled = (int) (bool) $this->get('enabled');
        $failure = _('The profile was saved. Its menu entry was not.');
        $name = $this->_menuName();
        $description = 'Register: ' . $this->get('name');
        // Kernel arguments, so they go in `args` (pxeArgs), as fog.reg's
        // `mode=autoreg` does. `params` (pxeParams) is emitted as iPXE script
        // lines, and the menu boots the kernel with `args` only when `params`
        // is empty. Schema step 496 moves the rows written before this fix.
        $args = 'mode=autoreg regprofile=' . $this->get('slug');
        if ($row) {
            // The name and args follow the profile on every save, and params
            // is emptied. The description follows it only when the profile's
            // name changes, so a description edited by hand survives.
            $set = ['name' => $name, 'args' => $args, 'params' => ''];
            if ((string) $stored['name'] !== (string) $this->get('name')) {
                $set['description'] = $description;
            }
            if ((int) $stored['enabled'] !== $enabled) {
                $set['regMenu'] = self::_menuVisibility($enabled);
            }
            // The manager writes the fields named here and no others, so the
            // order, the default and the hotkey keep what the entry holds.
            if (!(new PXEMenuOptionsManager())->update(
                ['id' => $menuID],
                '',
                $set
            )) {
                throw new \Exception($failure);
            }
            return;
        }
        $placement = self::_quickRegPlacement();
        $item = (new PXEMenuOptions())
            ->set('name', $name)
            ->set('description', $description)
            ->set('args', $args)
            ->set('regMenu', self::_menuVisibility($enabled))
            ->set('order', $placement['order']);
        if (null !== $placement['parent']) {
            $item->set('parent', $placement['parent']);
        }
        if (!$item->save()) {
            throw new \Exception($failure);
        }
        // Unlinked, the new entry would be orphaned, and the next save would
        // create another beside it.
        if (!$this->_storeMenuID((int) $item->get('id'))) {
            $item->destroyGenerated();
            throw new \Exception($failure);
        }
    }
    /**
     * Makes the owned menu entry again for a profile that Recently Deleted
     * restored (#3158). The delete removed the entry, and the restore saved
     * rpMenuID empty, so this creates it as a save does. A profile that does
     * not manage its entry gets none.
     *
     * @throws \Exception when the entry cannot be written
     *
     * @return void
     */
    public function remakeMenu()
    {
        $stored = $this->_storedState();
        if (null === $stored) {
            throw new \Exception(_('The profile was not restored.'));
        }
        $this->_syncMenu($stored);
    }
    /**
     * Stores the profile, writes its group links and syncs its menu entry.
     *
     * @throws \InvalidArgumentException when the profile is not usable
     * @throws \Exception                when the menu entry cannot be written
     *
     * @return object|bool false when the row itself did not save
     */
    public function save()
    {
        $stored = $this->_storedState();
        $this->_assertUsable((int) ($stored['menuID'] ?? 0));
        // The main write never carries rpNextNumber for a stored profile.
        // Registrations claim numbers with their own atomic UPDATE.
        // FOGController::save() writes only the columns a caller set, but a
        // caller that set() it from a stale copy (any tab of the edit page)
        // would set the counter back and let two machines get one name.
        // changeNextNumber() is the only way to move it. A new profile has
        // no claims yet and writes it.
        //
        // rpMenuID is never in the main write, new profile or not: the
        // server alone says which menu entry a profile owns (_syncMenu()),
        // so a REST call cannot point a profile at an entry it did not make
        // and have the profile's delete remove it.
        $fields = $this->databaseFields;
        unset($this->databaseFields['menuID']);
        if ($this->get('id')) {
            unset($this->databaseFields['nextNumber']);
        }
        try {
            $saved = parent::save();
        } finally {
            $this->databaseFields = $fields;
        }
        // Propagated, not discarded, as Software::save() does.
        if (!$saved) {
            return false;
        }
        $result = $this
            ->assocSetter('RegProfileGroup', 'group', true)
            ->load();
        $this->_syncMenu($stored);
        return $result;
    }
}
