<?php
/**
 * Role — native role-based access control.
 *
 * PHP version 7.4+
 *
 * @category Role
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Exception\EditConflict;
use FOG\Managers\RolePermissionManager;
use FOG\Router\Route;

/**
 * Role — native role-based access control.
 *
 * A role is a named set of permissions (see RolePermission) assigned to
 * users (see RoleUserAssociation) or to whole user groups (see
 * RoleUserGroupAssociation). Access is deny-by-default: a user with no
 * role can do nothing — see Authorization::getPermissions().
 *
 * The roles/roleUserAssoc tables are shared with (and adopted from) the
 * retired accesscontrol plugin, so plugin-era roles and user assignments
 * carry over natively on upgrade.
 *
 * @category Role
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Role extends FOGController
{
    /**
     * The longest allowed-networks list the column can hold. Must equal the
     * width of roles.rAllowedNetworks, varchar(2048), set by schema step 461.
     *
     * @var int
     */
    const NETWORKS_MAX_LENGTH = 2048;
    /**
     * The role table.
     *
     * @var string
     */
    protected $databaseTable = 'roles';
    /**
     * The database fields and commonized names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rID',
        'name' => 'rName',
        'description' => 'rDesc',
        'createdBy' => 'rCreatedBy',
        'createdTime' => 'rCreatedTime',
        'allowednetworks' => 'rAllowedNetworks'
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
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'users',
        'usergroups',
        'permissions'
    ];
    /**
     * The permission list the last save() posted, as the tabs now show it.
     *
     * @var array|null
     */
    private $_permissionsSaved = null;
    /**
     * Add users to this role.
     *
     * @param array $addArray The user ids to add.
     *
     * @return object
     */
    public function addUser($addArray)
    {
        return $this->addRemItem(
            'users',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove users from this role.
     *
     * @param array $removeArray The user ids to remove.
     *
     * @return object
     */
    public function removeUser($removeArray)
    {
        return $this->addRemItem(
            'users',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Add user groups to this role.
     *
     * The role/user group link was previously editable only from the user
     * group side, which made roleUserGroupAssoc the one asymmetric
     * association in the product -- a role could hold user groups that its
     * own edit page could neither show nor change.
     *
     * @param array $addArray The user group ids to add.
     *
     * @return object
     */
    public function addUserGroup($addArray)
    {
        return $this->addRemItem(
            'usergroups',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove user groups from this role.
     *
     * @param array $removeArray The user group ids to remove.
     *
     * @return object
     */
    public function removeUserGroup($removeArray)
    {
        return $this->addRemItem(
            'usergroups',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Add permissions to this role.
     *
     * @param array $addArray The permission names to add.
     *
     * @return object
     */
    public function addPermission($addArray)
    {
        return $this->addRemItem(
            'permissions',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove permissions from this role.
     *
     * @param array $removeArray The permission names to remove.
     *
     * @return object
     */
    public function removePermission($removeArray)
    {
        return $this->addRemItem(
            'permissions',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Splits a stored or typed allowed-networks list into its entries.
     *
     * The one tokenizer for the list: normalizeNetworks() uses it to store
     * the value and User::allowedNetworks() uses it to enforce it, so the
     * two can never read the same text differently.
     *
     * @param mixed $value The list.
     *
     * @return array The non-empty entries, in order.
     */
    public static function splitNetworks($value)
    {
        return (array)preg_split(
            '/[\s,]+/',
            (string)$value,
            -1,
            PREG_SPLIT_NO_EMPTY
        );
    }
    /**
     * Validates and canonicalizes an allowed-networks list.
     *
     * Accepts entries separated by any mix of commas, spaces and newlines,
     * and returns one entry per line with duplicates removed. An entry is a
     * bare IPv4 or IPv6 address, or an address plus "/" plus a prefix length
     * (0..32 for IPv4, 0..128 for IPv6). Empty input is the valid "no
     * restriction" value and returns ''.
     *
     * Throws on the first bad entry rather than dropping it: a typo that is
     * silently ignored would leave the role less restricted than its author
     * believes. The message is not escaped here; the page layer escapes it.
     *
     * @param mixed $raw The list as typed or as sent to the API.
     *
     * @throws \InvalidArgumentException On an invalid entry or a list too long.
     *
     * @return string The canonical list, one entry per line.
     */
    public static function normalizeNetworks($raw)
    {
        $entries = self::splitNetworks($raw);
        $clean = [];
        foreach ($entries as $entry) {
            $parts = explode('/', $entry, 2);
            $bin = @inet_pton($parts[0]);
            $valid = false !== $bin;
            if ($valid && isset($parts[1])) {
                $valid = 1 === preg_match('/^\d{1,3}$/', $parts[1])
                    && (int)$parts[1] <= strlen($bin) * 8;
            }
            if (!$valid) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('%s is not a valid IP address or CIDR range.'),
                        $entry
                    )
                );
            }
            $clean[$entry] = $entry;
        }
        $list = implode("\n", array_values($clean));
        if (strlen($list) > self::NETWORKS_MAX_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The allowed networks list is longer than %d characters.'),
                    self::NETWORKS_MAX_LENGTH
                )
            );
        }
        return $list;
    }
    /**
     * Whether an address matches any entry of an allowed-networks list.
     *
     * Only the match. The "empty list means no restriction" rule belongs to
     * User::networkAllows(), which knows the whole union of a user's roles.
     *
     * @param string $ip      The address to test.
     * @param array  $entries Bare addresses and CIDR ranges.
     *
     * @return bool
     */
    public static function networkListAllows($ip, array $entries)
    {
        foreach ($entries as $entry) {
            if (self::ipInCidr($ip, $entry)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Stores/updates the role.
     *
     * @return object
     */
    public function save()
    {
        // Validate and canonicalize before anything is written. Doing it
        // here rather than on the page means the UI, PUT /fog/role/<id> and
        // a plugin's own save() all hit the same check.
        $this->set(
            'allowednetworks',
            self::normalizeNetworks($this->get('allowednetworks'))
        );
        $this->_assertNetworksKeepActingUser();
        // Before the row is written, so a refusal changes nothing.
        if (count($this->assocAdded('RoleUser', 'user'))
            || count($this->assocAdded('RoleUserGroup', 'usergroup'))
        ) {
            Authorization::assertCanAssignRoles([$this->get('id')]);
        }
        if (count($this->assocDropped('RoleUser', 'user'))
            || count($this->assocDropped('RoleUserGroup', 'usergroup'))
        ) {
            Authorization::assertCanAssignRoles([$this->get('id')], true);
        }
        if ($this->isDirty('permissions')) {
            $isNew = (int)$this->get('id') < 1;
            $this->_assertCanGrant(
                $isNew
                    ? self::normalizePermissions($this->get('permissions'))
                    : $this->_permissionDelta()['add']
            );
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        return $this
            ->assocSetter('RoleUser', 'user')
            ->assocSetter('RoleUserGroup', 'usergroup')
            ->_syncPermissions()
            ->load();
    }
    /**
     * Refuses a list that would lock the acting user out of this very request.
     *
     * Applies only when the acting user holds this role and the new list
     * would refuse the address the change came from. Skipped when there is
     * no acting user or no request address (CLI, installer, schema updater),
     * and for a role that has no id yet, which nobody holds.
     *
     * @throws \Exception When the change would lock the acting user out.
     *
     * @return void
     */
    private function _assertNetworksKeepActingUser()
    {
        $roleID = (int)$this->get('id');
        if ($roleID < 1 || !self::$FOGUser->isValid()) {
            return;
        }
        $ip = User::requestAddress();
        if ('' === $ip) {
            return;
        }
        $allowed = self::$FOGUser->networkAllows(
            $ip,
            [$roleID => (string)$this->get('allowednetworks')]
        );
        if (!$allowed) {
            throw new \Exception(
                self::$FOGUser->networkRefusalText(
                    // One literal, so xgettext can extract it.
                    _('This change would lock you out: your current address is not in the allowed networks of a role you hold.')
                )
            );
        }
    }
    /**
     * Load users assigned to this role.
     *
     * @return void
     */
    protected function loadUsers()
    {
        $find = ['roleID' => $this->get('id')];
        $userids = Route::getIds(
            'roleuserassociation',
            $find,
            'userID'
        );
        $types = [];
        self::$HookManager->processEvent(
            'USER_TYPES_FILTER',
            ['types' => &$types]
        );
        $filtered = (count($types)
            ? (array)Route::getIds('user', ['type' => $types])
            : []);
        $associds = array_diff(
            $userids,
            $filtered
        );
        unset($filtered);
        $this->set('users', (array)$associds);
    }
    /**
     * Load user groups assigned to this role.
     *
     * The mirror of UserGroup::loadRoles(), reading the same join table
     * from the other side.
     *
     * @return void
     */
    protected function loadUsergroups()
    {
        $this->set(
            'usergroups',
            (array)Route::getIds(
                'roleusergroupassociation',
                ['roleID' => $this->get('id')],
                'usergroupID'
            )
        );
    }
    /**
     * Load this role's permission names.
     *
     * @return void
     */
    protected function loadPermissions()
    {
        $find = ['roleID' => $this->get('id')];
        $permissions = Route::getIds(
            'rolepermission',
            $find,
            'name'
        );
        $this->set('permissions', (array)$permissions);
    }
    /**
     * Normalize a permission list: trim, drop '' and duplicates.
     *
     * The one normalizer for the list a save stores, the baseline the edit
     * page sends back, and the last-admin check on the result. Two of them
     * judged different lists once, when one dropped '' and one kept it.
     *
     * @param mixed $list the list
     *
     * @return array
     */
    public static function normalizePermissions($list)
    {
        return array_values(
            array_unique(
                array_filter(
                    array_map(
                        'trim',
                        array_filter((array)$list, 'is_scalar')
                    ),
                    function ($permission) {
                        return '' !== $permission;
                    }
                )
            )
        );
    }
    /**
     * What a save of the current permission list would remove and add.
     *
     * What THIS object changed, not what the table holds now. A permission
     * another writer revoked after the lazy read is in the baseline and the
     * list but not in the table: diffing the whole list would add it back.
     * Same delta as assocSetter(), taken on EXPANDED action sets: a '<node>.*'
     * row is every action of that node, so narrowing 'host.*' to 'host.view'
     * elsewhere and unticking 'host.delete' here keeps the narrowing. No
     * baseline (a new object, or one built from an array) keeps the
     * whole-list diff.
     *
     * @return array ['posted' => the posted list, 'rem' => rows to delete,
     *                'add' => rows to add, 'result' => the list a save
     *                leaves stored]
     */
    private function _permissionDelta()
    {
        $permissions = self::normalizePermissions($this->get('permissions'));
        $cur = (array)Route::getIds(
            'rolepermission',
            ['roleID' => $this->get('id')],
            'name'
        );
        $base = $this->permissionBaseline();
        if (null === $base) {
            $result = $permissions;
        } else {
            $registry = Authorization::registry();
            $eCur = self::_expandPermissions($cur, $registry);
            $eBase = self::_expandPermissions($base, $registry);
            $ePosted = self::_expandPermissions($permissions, $registry);
            $result = array_merge(
                array_diff($eCur, array_diff($eBase, $ePosted)),
                array_diff($ePosted, $eBase)
            );
            if (!count(array_diff($result, $eCur))
                && !count(array_diff($eCur, $result))
            ) {
                // No change in effect: keep the rows as stored, so a save
                // that changes nothing grants nothing.
                $result = $cur;
            } elseif (in_array('*', $permissions, true)
                && !in_array('*', $base, true)
            ) {
                // Granting full access stores '*' alone, as a whole-list
                // save did: every other row is inside it.
                $result = ['*'];
            } else {
                $removed = array_diff($eBase, $ePosted);
                if (in_array('tasktype.*', $eCur, true)
                    && !in_array('tasktype.*', $eBase, true)
                    && in_array('tasktype.*', $result, true)
                    && count(preg_grep('/^tasktype\.\d+$/', $removed))
                ) {
                    // Another admin granted every task type while this tab
                    // unticked one. 'Every type but this one' has no stored
                    // form: refuse, and write nothing.
                    // Each side as a change from the list the page showed,
                    // so the page can rebuild either list from its own
                    // baseline and resolve the conflict in place.
                    $theirs = self::normalizePermissions($cur);
                    throw new EditConflict(
                        _('Another user changed the task type permissions since you opened this page. Reload to see the change.'),
                        [
                            [
                                'field' => 'permissions',
                                'list' => true,
                                'yours' => [
                                    'added' => array_values(array_diff($permissions, $base)),
                                    'removed' => array_values(array_diff($base, $permissions))
                                ],
                                'theirs' => [
                                    'added' => array_values(array_diff($theirs, $base)),
                                    'removed' => array_values(array_diff($base, $theirs))
                                ]
                            ]
                        ]
                    );
                }
                $result = self::_keepUntouchedNodes(
                    self::_collapsePermissions($result, $registry, $cur, $permissions),
                    $cur,
                    array_merge($removed, array_diff($ePosted, $eBase))
                );
            }
            // #4215: a stored '<node>.*' that the list to save does not name
            // is stored as its actions, also on a node this save did not
            // change. '<node>.*' covers what a later release adds, and the
            // caller asked for named permissions. 'tasktype.*' keeps its own
            // rules.
            $spell = array_diff(
                (array)preg_grep('/^(?!tasktype\.)[^.]+\.\*$/', $result),
                $permissions
            );
            $result = array_values(
                array_unique(
                    array_merge(
                        array_diff($result, $spell),
                        self::_expandPermissions($spell, $registry)
                    )
                )
            );
        }

        return [
            'posted' => $permissions,
            'rem' => array_values(array_diff($cur, $result)),
            'add' => array_values(array_diff($result, $cur)),
            'result' => array_values($result)
        ];
    }
    /**
     * A permission list with every '<node>.*' spelled out as its actions.
     *
     * The actions come from the registry the Permissions tab renders from.
     * '*' and a name the registry does not know (a plugin that is gone, a
     * node with no action yet) stay as they are.
     *
     * 'tasktype.*' keeps itself beside the ids it expands to. Its actions are
     * the task type ids on this server today, and 'every type, including
     * types added later' is more than those ids: unticking it must remove
     * it, and a full set of explicit ids must not become it.
     *
     * @param array $list     the list
     * @param array $registry node => actions
     *
     * @return array
     */
    private static function _expandPermissions(array $list, array $registry)
    {
        $out = [];
        foreach ($list as $perm) {
            $perm = (string)$perm;
            // At the first dot: an action may hold one ('system.metrics.view').
            list($node, $action) = Authorization::splitPermission($perm) ?? ['', ''];
            if ('*' === $action
                && isset($registry[$node])
                && count((array)$registry[$node])
            ) {
                foreach ((array)$registry[$node] as $action) {
                    $out[] = "{$node}.{$action}";
                }
                if ('tasktype' === $node) {
                    $out[] = $perm;
                }
                continue;
            }
            $out[] = $perm;
        }

        return array_values(array_unique($out));
    }
    /**
     * Fold a node with every registered action back into '<node>.*'.
     *
     * Only a node whose '<node>.*' the list to save names itself (#4215).
     * The Permissions tab never does. A full set of named actions stays as
     * it is, so nobody gets an action that a later release adds. The task
     * types never fold: their explicit ids are not 'tasktype.*' (see
     * _expandPermissions()). When 'tasktype.*' itself is in the list, it is
     * stored alone, as the Task Types tab stores it.
     *
     * A node also stays as its actions when the caller may grant each action
     * but not '<node>.*', which covers actions a later release adds.
     *
     * @param array $list     an expanded list
     * @param array $registry node => actions
     * @param array $cur      the rows stored now
     * @param array $posted   the list to save, as the caller set it
     *
     * @return array
     */
    private static function _collapsePermissions(
        array $list,
        array $registry,
        array $cur,
        array $posted
    ) {
        foreach ($registry as $node => $actions) {
            $actions = (array)$actions;
            if ('tasktype' === $node
                || !count($actions)
                || !in_array("{$node}.*", $posted, true)
            ) {
                continue;
            }
            $names = [];
            foreach ($actions as $action) {
                $names[] = "{$node}.{$action}";
            }
            if (count(array_diff($names, $list))
                || !Authorization::mayGrant("{$node}.*", $cur)
            ) {
                continue;
            }
            $list = array_merge(array_diff($list, $names), ["{$node}.*"]);
        }
        if (in_array('tasktype.*', $list, true)) {
            $list = array_filter(
                $list,
                function ($perm) {
                    return 'tasktype.*' === $perm
                        || 0 !== strpos((string)$perm, 'tasktype.');
                }
            );
        }

        return array_values(array_unique($list));
    }
    /**
     * Keep the stored rows of every node this save did not change.
     *
     * The collapse would otherwise rewrite a node another admin stored as
     * explicit actions into '<node>.*' (a new grant the guard may refuse,
     * and one that covers actions a plugin adds later). A node is touched
     * when one of its names is in the user's removals or additions.
     *
     * @param array $result  the collapsed result
     * @param array $cur     the rows stored now
     * @param array $changed the expanded names the user removed or added
     *
     * @return array
     */
    private static function _keepUntouchedNodes(
        array $result,
        array $cur,
        array $changed
    ) {
        $nodeOf = function ($perm) {
            return (Authorization::splitPermission($perm) ?? [(string)$perm])[0];
        };
        $touched = array_unique(array_map($nodeOf, $changed));
        $out = [];
        foreach ($result as $perm) {
            if (in_array($nodeOf($perm), $touched, true)) {
                $out[] = $perm;
            }
        }
        foreach ($cur as $perm) {
            if (!in_array($nodeOf($perm), $touched, true)) {
                $out[] = $perm;
            }
        }

        return array_values(array_unique($out));
    }
    /**
     * The permission list a save would leave stored.
     *
     * The one source for it: the last-admin check in RoleManagement judges
     * this list, and _syncPermissions() stores exactly the rows it implies.
     *
     * @return array
     */
    public function resultingPermissions()
    {
        return $this->_permissionDelta()['result'];
    }
    /**
     * The permission list as it stood when this object first read it, or as
     * the edit page's baseline set it.
     *
     * @return array|null null when there is none
     */
    public function permissionBaseline()
    {
        return array_key_exists('permissions', $this->assocBaseline)
            ? self::normalizePermissions($this->assocBaseline['permissions'])
            : null;
    }
    /**
     * The edit page's baseline, plus the list the Permissions and Task Types
     * tabs each post a half of (#2693).
     *
     * @return array
     */
    public function editBaselineData()
    {
        $data = parent::editBaselineData();
        if ($this->found) {
            $data['lists']['permissions']
                = self::normalizePermissions($this->get('permissions'));
        }

        return $data;
    }
    /**
     * Load the baseline a POST carried, and its permission list.
     *
     * @param array $fields key => hash
     * @param array $lists  key => list; only 'permissions' is kept
     *
     * @return self
     */
    public function setEditBaseline(array $fields, array $lists = [])
    {
        parent::setEditBaseline($fields);
        if ($this->found && is_array($lists['permissions'] ?? null)) {
            $this->assocBaseline['permissions']
                = self::normalizePermissions($lists['permissions']);
        }

        return $this;
    }
    /**
     * Apply the baseline an edit POST carried, list included.
     *
     * The permission list is plain names, so it applies under any key: an
     * old tab after a re-login still saves its delta, not the whole list.
     * A forged list grants nothing a whole-list post would not, since the
     * grant guard runs on every row a save adds.
     *
     * @param array $base  the decoded baseline
     * @param bool  $keyOk the baseline's key id is this session's
     *
     * @return bool whether any part of the baseline was applied
     */
    public function applyEditBase(array $base, $keyOk)
    {
        $lists = (array)($base['lists'] ?? []);
        $this->setEditBaseline(
            $keyOk ? (array)($base['fields'] ?? []) : [],
            $lists
        );

        return $keyOk || is_array($lists['permissions'] ?? null);
    }
    /**
     * Refuses new permission rows the caller may not grant.
     *
     * save() asks before it writes the role, so a refusal changes nothing.
     * _syncPermissions() asks again beside the write itself.
     *
     * @param array $add the permissions to add
     *
     * @throws \Exception when one may not be granted
     *
     * @return void
     */
    private function _assertCanGrant(array $add)
    {
        if (!count($add)) {
            return;
        }
        $have = RolePermission::storedNames($this->get('id'));
        foreach ($add as $permission) {
            Authorization::assertCanGrant($permission, $have);
        }
    }
    /**
     * Sync the rolePermissions rows to the in-memory permission list.
     *
     * Permission rows carry payload strings ('host.edit', 'image.*', '*'),
     * not entity ids, so assocSetter (which diffs on id columns) cannot be
     * used here; the rows are diffed and written directly instead.
     *
     * @return object
     */
    private function _syncPermissions()
    {
        // Gated on isDirty(), not isPopulated(): isPopulated() is also
        // true when something merely read get('permissions') this request
        // (e.g. building a status response) without changing it, which
        // would make every such save() run this diff for a no-op result.
        // isDirty() only reports true when the caller actually wrote
        // 'permissions', so an untouched role's permissions cost nothing
        // here and are never at risk of the stale-empty-list bug this
        // guard exists to prevent in the first place.
        if (!$this->isDirty('permissions')) {
            return $this;
        }
        $delta = $this->_permissionDelta();
        $permissions = $delta['posted'];
        $rem = $delta['rem'];
        $add = $delta['add'];
        // Rows are written with insertBatch rather than through
        // RolePermission::save(), so the guard there does not see them --
        // this is the path the role page takes. Only newly added
        // strings are checked: a role may legitimately still hold a
        // permission whose plugin has since been uninstalled, and re-saving
        // it should not fail. Every add is checked BEFORE any row is
        // deleted, so a refused grant changes nothing. It used to run after
        // the deletes, and a refused '*' left the role with its removals
        // applied and nothing added.
        $this->_assertCanGrant($add);
        // The insert runs first and throws when it fails, so a failure keeps
        // the old rows, and nobody is refused between the two statements.
        if (count($add ?: [])) {
            $insert_values = [];
            foreach ($add as $permission) {
                $insert_values[] = [
                    $this->get('id'),
                    $permission
                ];
            }
            (new RolePermissionManager())->insertBatch(
                ['roleID', 'name'],
                $insert_values
            );
        }
        // The unique key ignores case: a name that differs only in case from
        // an added one is the row that the insert just updated.
        $rem = array_udiff($rem, $add, 'strcasecmp');
        if (count($rem)) {
            Route::deletemass(
                'rolepermission',
                [
                    'name' => array_values($rem),
                    'roleID' => $this->get('id')
                ]
            );
        }
        // Only now is the list what the table holds for this object's own
        // edits. Set after the grant guard, so a refused grant leaves the
        // baseline alone and a retry runs the guard again instead of
        // seeing nothing to add.
        $this->assocBaseline['permissions'] = $permissions;
        $this->_permissionsSaved = $permissions;
        return $this;
    }
    /**
     * What the last save() wrote, for the edit page's baseline.
     *
     * Adds the permission list when this save stored one: it is the list the
     * Permissions tab now shows.
     *
     * @return array
     */
    public function editBaselineWritten()
    {
        $written = parent::editBaselineWritten();
        if (null !== $this->_permissionsSaved) {
            $written['lists']['permissions'] = $this->_permissionsSaved;
        }

        return $written;
    }
}
