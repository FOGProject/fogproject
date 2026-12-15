<?php
/**
 * Role management page — native role-based access control.
 *
 * PHP version 7.4+
 *
 * @category RoleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGPage;
use FOG\Items\Role;
use FOG\Items\UserGroup;
use FOG\Managers\RoleManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Role management page — native role-based access control.
 *
 * @category RoleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RoleManagement extends FOGPage
{
    /**
     * The node of this page.
     *
     * @var string
     */
    public $node = 'role';
    /**
     * Constructor
     *
     * @param string $name The name for the page.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Role Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Role Name'),
            _('Role Description')
        ];
        $this->attributes = [
            [],
            []
        ];
    }
    /**
     * Display labels for the permission matrix rows.
     *
     * @return array registry node => label
     */
    private static function _permNodeLabels()
    {
        return [
            'host' => _('Hosts'),
            'group' => _('Groups'),
            'image' => _('Images'),
            'snapin' => _('Snapins'),
            'printer' => _('Printers'),
            'module' => _('Modules'),
            'user' => _('Users'),
            'role' => _('Roles'),
            'storagenode' => _('Storage Nodes'),
            'storagegroup' => _('Storage Groups'),
            'syncpath' => _('Storage Sync (decides which folders are copied to every node, and which storage groups receive the root-run scripts)'),
            'ipxe' => _('iPXE Menu'),
            'postdownload' => _('Post-download Scripts (runs as root on every deploy)'),
            'fossecret' => _('FOS Secrets (values reach FOS for the root-run scripts)'),
            'remoteserver' => _('Remote FOG Servers (pull image bytes from another FOG server)'),
            'task' => _('Tasks'),
            'service' => _('Client Settings'),
            'settings' => _('FOG Settings'),
            'report' => _('Reports'),
            'plugin' => _('Plugins'),
            'webhook' => _('Webhooks'),
            'oauthclient' => _('OAuth Clients'),
            'agent' => _('Agent Credentials (token scopes only; changes no session check)'),
            // Adding system.export puts a new row and a new one-checkbox
            // column in this matrix. Labeled so neither reads as the
            // ucfirst() fallback -- `install` and `manage` already rely on
            // it, but a grant this wide should not be introduced that way.
            'system' => _('System')
        ];
    }
    /**
     * Display labels for the permission matrix columns.
     *
     * @return array action => label
     */
    private static function _permActionLabels()
    {
        return [
            'view' => _('View'),
            'create' => _('Create'),
            'edit' => _('Edit'),
            'delete' => _('Delete'),
            'task' => _('Task'),
            'export' => _('Export'),
            // The network node's own actions; ucfirst() reads "Vlan",
            // "Dns" and "Leaseimport" (forum 18347).
            'vlan' => _('VLAN'),
            'dns' => _('DNS'),
            'leaseimport' => _('Lease import')
        ];
    }
    /**
     * The Allowed Networks textarea and its help line.
     *
     * Shared by the create form and the edit tab so the two cannot drift.
     * makeTextarea() escapes the value; the help text is escaped here.
     *
     * @param string $value The list to show, one entry per line.
     * @param string $extra Raw attribute text for the textarea, such as
     *                      fogField('allowednetworks'). The create form
     *                      passes none.
     *
     * @return string
     */
    private static function _networksInput($value, $extra = '')
    {
        return self::makeTextarea(
            'form-control roleallowednetworks-input',
            'allowednetworks',
            '10.0.0.0/24, 192.168.1.50',
            'allowednetworks',
            $value,
            false,
            false,
            $extra
        )
            . '<small class="form-text text-muted d-block">'
            . \Initiator::e(
                _('Addresses or CIDR ranges, separated by commas, spaces or new lines. Leave empty for no restriction. Members can sign in to the web UI and use the API only from these networks. iPXE menu logins are not affected. Uses the connecting address. Behind a reverse proxy every request carries the proxy\'s address, so this cannot tell users apart there.')
            )
            . '</small>';
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $role = filter_input(INPUT_POST, 'role');
        $description = filter_input(INPUT_POST, 'description');
        $allowednetworks = filter_input(INPUT_POST, 'allowednetworks');

        $labelClass = 'col-sm-3 col-form-label';

        return [
            self::makeLabel(
                $labelClass,
                'role',
                _('Role Name')
            ) => self::makeInput(
                'form-control rolename-input',
                'role',
                _('Role Name'),
                'text',
                'role',
                $role,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Role Description')
            ) => self::makeTextarea(
                'form-control roledescription-input',
                'description',
                _('Role Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'allowednetworks',
                _('Allowed Networks')
            ) => self::_networksInput($allowednetworks)
        ];
    }
    /**
     * Create new role.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'role',
            _('Create New Role'),
            'ROLE_ADD_FIELDS',
            'Role'
        );
    }
    /**
     * Create new role (modal form).
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'role',
            'ROLE_ADD_FIELDS',
            'Role'
        );
    }
    /**
     * Add post.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Role',
            'ROLE_ADD',
            _('Role added!'),
            _('Role Create Success'),
            _('Role Create Fail'),
            function (&$serverFault) {
                $role = trim(
                    (string)filter_input(INPUT_POST, 'role')
                );
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $allowednetworks = (string)filter_input(
                    INPUT_POST,
                    'allowednetworks'
                );
                $exists = (new RoleManager())
                    ->exists($role);
                if ($exists) {
                    throw new \Exception(
                        _('A role already exists with this name!')
                    );
                }
                // Role::save() validates the list and throws on a bad entry.
                $Role = (new Role())
                    ->set('name', $role)
                    ->set('description', $description)
                    ->set('allowednetworks', $allowednetworks);
                if (!self::savePlainInsert($Role, _('Add role failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add role failed!'));
                }
                return $Role;
            }
        );
    }
    /**
     * Displays the role general tab.
     *
     * @return void
     */
    public function roleGeneral()
    {
        $role = (
            filter_input(INPUT_POST, 'role') ?:
            $this->obj->get('name')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            $this->obj->get('description')
        );
        $allowednetworks = (
            filter_input(INPUT_POST, 'allowednetworks') ?:
            $this->obj->get('allowednetworks')
        );

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'role',
                _('Role Name')
            ) => self::makeInput(
                'form-control rolename-input',
                'role',
                _('Role Name'),
                'text',
                'role',
                $role,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Role Description')
            ) => self::makeTextarea(
                'form-control roledescription-input',
                'description',
                _('Role Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'allowednetworks',
                _('Allowed Networks')
            ) => self::_networksInput(
                $allowednetworks,
                self::fogField('allowednetworks')
            )
        ];

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger float-start'
        );

        self::$HookManager->processEvent(
            'ROLE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Role' => &$this->obj
            ]
        );

        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('role', $rendered, $buttons);
    }
    /**
     * Updates the role general element.
     *
     * @return void
     */
    public function roleGeneralPost()
    {
        self::checkAuthAndCSRF();
        $role = trim(
            (string)filter_input(INPUT_POST, 'role')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $allowednetworks = (string)filter_input(
            INPUT_POST,
            'allowednetworks'
        );

        $exists = (new RoleManager())
            ->exists($role);
        if ($role != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A role with this name already exists!')
            );
        }
        // Role::save() validates the list and throws on a bad entry.
        $this->obj
            ->set('name', $role)
            ->set('description', $description)
            ->set('allowednetworks', $allowednetworks);
    }
    /**
     * Displays the role permissions tab: an Administrator (full access)
     * master toggle plus a node x action checkbox matrix built from the
     * permission registry (so plugin-registered nodes appear too).
     *
     * @return void
     */
    public function rolePermission()
    {
        $registry = Authorization::registry();
        // Task types have their own tab. One column per ttID would not fit.
        unset($registry['tasktype']);
        $perms = (array)$this->obj->get('permissions');
        $hasStar = in_array('*', $perms, true);

        // Column set: union of registry actions in first-seen order.
        $actions = [];
        foreach ($registry as $nodeActions) {
            foreach ((array)$nodeActions as $action) {
                if (!in_array($action, $actions, true)) {
                    $actions[] = $action;
                }
            }
        }
        $nodeLabels = self::_permNodeLabels();
        $actionLabels = self::_permActionLabels();

        echo self::makeFormTag(
            '',
            'role-permission-form',
            self::makeTabUpdateURL(
                'role-permission',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo '<div class="form-check mb-3">';
        echo self::makeInput(
            'form-check-input',
            'allperm',
            '',
            'checkbox',
            'role-perm-all',
            '1',
            false,
            false,
            -1,
            -1,
            ($hasStar ? 'checked' : '') . self::fogNoField()
        );
        echo self::makeLabel(
            'form-check-label',
            'role-perm-all',
            _('Administrator (full access)')
        );
        echo '</div>';
        echo '<div class="table-responsive">';
        echo '<table class="table table-sm table-striped align-middle" '
            . 'id="role-perm-table">';
        echo '<thead><tr>';
        echo '<th>' . _('Area') . '</th>';
        foreach ($actions as $action) {
            $label = $actionLabels[$action] ?? ucfirst($action);
            echo '<th class="text-center">'
                . \Initiator::e($label)
                . '</th>';
        }
        echo '</tr></thead>';
        echo '<tbody>';
        foreach ($registry as $rnode => $nodeActions) {
            $label = $nodeLabels[$rnode] ?? ucfirst($rnode);
            echo '<tr>';
            echo '<td>' . \Initiator::e($label) . '</td>';
            foreach ($actions as $action) {
                echo '<td class="text-center">';
                if (in_array($action, (array)$nodeActions, true)) {
                    $perm = "{$rnode}.{$action}";
                    $checked = $hasStar
                        || in_array($perm, $perms, true)
                        || in_array("{$rnode}.*", $perms, true);
                    echo self::makeInput(
                        'form-check-input role-perm-box',
                        'permission[]',
                        '',
                        'checkbox',
                        'perm-' . $rnode . '-' . $action,
                        $perm,
                        false,
                        false,
                        -1,
                        -1,
                        ($checked ? 'checked' : '') . self::fogNoField()
                    );
                }
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody>';
        echo '</table>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeButton(
            'permission-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Updates the role permissions.
     *
     * @return void
     */
    public function rolePermissionPost()
    {
        self::checkAuthAndCSRF();
        $registry = Authorization::registry();
        // The Task Types tab owns these grants. This form does not post
        // them, so rebuilding them here would erase them on every save.
        unset($registry['tasktype']);
        if (isset($_POST['allperm'])) {
            $perms = ['*'];
        } else {
            $posted = filter_input_array(
                INPUT_POST,
                ['permission' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $valid = [];
            foreach ((array)($posted['permission'] ?? []) as $perm) {
                $perm = trim((string)$perm);
                $rnode = strstr($perm, '.', true);
                if (false === $rnode || !isset($registry[$rnode])) {
                    continue;
                }
                $action = substr((string)strrchr($perm, '.'), 1);
                if (!in_array($action, (array)$registry[$rnode], true)) {
                    continue;
                }
                $valid["{$rnode}.{$action}"] = true;
            }
            // Compress a full row to '<node>.*' so the stored form matches
            // the seeded defaults and stays stable across round trips.
            $perms = [];
            foreach ($registry as $rnode => $actions) {
                $granted = [];
                foreach ((array)$actions as $action) {
                    if (isset($valid["{$rnode}.{$action}"])) {
                        $granted[] = "{$rnode}.{$action}";
                    }
                }
                if (!count($granted)) {
                    continue;
                }
                if (count($granted) === count((array)$actions)) {
                    $perms[] = "{$rnode}.*";
                } else {
                    $perms = array_merge($perms, $granted);
                }
            }
            // The Task Types half is not on this form. Keep the half the page
            // SHOWED (the baseline), so it equals the baseline and makes no
            // change: the current table may hold rows another admin changed
            // since, which this tab never displayed.
            $perms = array_merge(
                $perms,
                self::_taskTypeOf($this->_heldPermissions())
            );
        }
        $this->_setPermissionsGuarded($perms);
    }
    /**
     * Set the role's full permission list, unless it would leave no admin.
     *
     * #2693: Role::save() stores the DELTA between the list the tab showed
     * and the list it posts, on top of what the role holds now. The
     * last-admin check judges the list that save stores, from the one method
     * that computes it, never the posted list: a stale tab would otherwise
     * be judged on grants it never owned.
     *
     * @param array $perms the full list the tab posts
     *
     * @throws \Exception when no administrator would remain
     *
     * @return void
     */
    private function _setPermissionsGuarded(array $perms)
    {
        // Read first: it loads the list, which sets the baseline when the
        // POST carried none (then base = current and the result is the
        // posted list, as before the baseline existed).
        $this->obj->get('permissions');
        $this->obj->set('permissions', $perms);
        $adminRemains = Authorization::adminExistsGiven(
            [
                'rolePermissions' => [
                    (int)$this->obj->get('id')
                        => $this->obj->resultingPermissions()
                ]
            ]
        );
        if (!$adminRemains) {
            throw new \Exception(
                _('This change would leave no user with administrator access.')
            );
        }
    }
    /**
     * The permission list the page showed: the baseline a POST carried, or
     * the role's current list when it carried none.
     *
     * @return array
     */
    private function _heldPermissions()
    {
        $base = $this->obj->permissionBaseline();
        if (null !== $base) {
            return $base;
        }

        return Role::normalizePermissions($this->obj->get('permissions'));
    }
    /**
     * The task type entries of a permission list: 'tasktype.*' and
     * 'tasktype.<id>'.
     *
     * @param array $list the list
     *
     * @return array
     */
    private static function _taskTypeOf(array $list)
    {
        return array_values(
            array_filter(
                $list,
                function ($perm) {
                    return 0 === strpos((string)$perm, 'tasktype.');
                }
            )
        );
    }
    /**
     * The role's current task type grants: 'tasktype.*' and 'tasktype.<id>'.
     *
     * @return array
     */
    private function _taskTypeGrants()
    {
        return self::_taskTypeOf((array)$this->obj->get('permissions'));
    }
    /**
     * Present the task types tab: which task types this role may start.
     *
     * Grants are stored by ttID. The names come from taskTypes at render,
     * so a type renamed with the TaskType plugin shows its new name and
     * keeps its grants. A grant for a type no longer on this server is
     * listed, so an administrator can see it and clear it.
     *
     * @return void
     */
    public function roleTaskType()
    {
        $perms = (array)$this->obj->get('permissions');
        $hasStar = in_array('*', $perms, true);
        $hasAll = $hasStar || in_array('tasktype.*', $perms, true);
        $names = Authorization::taskTypeNames();
        foreach ($this->_taskTypeGrants() as $perm) {
            $typeID = (int)substr($perm, strlen('tasktype.'));
            if ($typeID > 0 && !isset($names[$typeID])) {
                $names[$typeID] = null;
            }
        }
        ksort($names);

        echo self::makeFormTag(
            '',
            'role-tasktype-form',
            self::makeTabUpdateURL(
                'role-tasktype',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo '<p class="text-muted">'
            . _('A user can start a task only when one of their roles grants '
                . 'its type here, and the host, group or image Task '
                . 'permission on the Permissions tab.')
            . '</p>';
        if ($hasStar) {
            echo '<p class="text-muted">'
                . _('This role has full access, so it can start every task '
                    . 'type. Change that on the Permissions tab.')
                . '</p>';
        }
        echo '<div class="form-check mb-3">';
        echo self::makeInput(
            'form-check-input',
            'tasktypeall',
            '',
            'checkbox',
            'role-tasktype-all',
            '1',
            false,
            false,
            -1,
            -1,
            ($hasAll ? 'checked' : '') . ($hasStar ? ' disabled' : '')
                . self::fogNoField()
        );
        echo self::makeLabel(
            'form-check-label',
            'role-tasktype-all',
            _('All task types, including types added later')
        );
        echo '</div>';
        echo '<div class="table-responsive">';
        echo '<table class="table table-sm table-striped align-middle" '
            . 'id="role-tasktype-table">';
        echo '<thead><tr>';
        echo '<th class="text-center">' . _('Allowed') . '</th>';
        echo '<th>' . _('Task Type') . '</th>';
        echo '<th>' . _('ID') . '</th>';
        echo '</tr></thead>';
        echo '<tbody>';
        foreach ($names as $typeID => $name) {
            $perm = 'tasktype.' . $typeID;
            $checked = $hasAll || in_array($perm, $perms, true);
            echo '<tr>';
            echo '<td class="text-center">';
            echo self::makeInput(
                'form-check-input role-tasktype-box',
                'tasktype[]',
                '',
                'checkbox',
                'tasktype-' . $typeID,
                $perm,
                false,
                false,
                -1,
                -1,
                ($checked ? 'checked' : '') . ($hasStar ? ' disabled' : '')
                    . self::fogNoField()
            );
            echo '</td>';
            echo '<td>'
                . (
                    null === $name
                    ? '<em>' . _('Removed task type') . '</em>'
                    : \Initiator::e($name)
                )
                . '</td>';
            echo '<td>' . (int)$typeID . '</td>';
            echo '</tr>';
        }
        echo '</tbody>';
        echo '</table>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeButton(
            'tasktype-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Updates the task types this role may start.
     *
     * Replaces the role's tasktype grants and nothing else. A full access
     * role is left alone: '*' already grants every type.
     *
     * @return void
     */
    public function roleTaskTypePost()
    {
        self::checkAuthAndCSRF();
        // #2693: the other half of the list is what the page SHOWED (the
        // baseline), not the table now, so a stale tab leaves the
        // Permissions half equal to its baseline and makes no change there.
        // With no baseline posted it is the current list, as before.
        $held = $this->_heldPermissions();
        if (in_array('*', $held, true)) {
            return;
        }
        $perms = array_values(
            array_diff($held, self::_taskTypeOf($held))
        );
        if (isset($_POST['tasktypeall'])) {
            $perms[] = 'tasktype.*';
        } else {
            $posted = filter_input_array(
                INPUT_POST,
                ['tasktype' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $valid = Authorization::taskTypeNames();
            foreach ((array)($posted['tasktype'] ?? []) as $perm) {
                $typeID = (int)substr((string)$perm, strlen('tasktype.'));
                // Only a type on this server. A box for a removed type
                // that is left ticked is dropped, which clears the grant.
                if (isset($valid[$typeID])) {
                    $perms[] = 'tasktype.' . $typeID;
                }
            }
        }
        $this->_setPermissionsGuarded(array_values(array_unique($perms)));
    }
    /**
     * Present the users tab.
     *
     * @return void
     */
    public function roleUsers()
    {
        $this->renderAssocTab(
            'role-user',
            _('Role User Associations'),
            _('User Name'),
            'user'
        );
    }
    /**
     * Update users.
     *
     * @return void
     */
    public function roleUserPost()
    {
        $this->assocPost('addUser', 'removeUser');
        // assocPost only mutates the in-memory list; the save happens in
        // editPost after this returns, so throwing here aborts the change.
        $adminRemains = Authorization::adminExistsGiven(
            [
                'roleUsers' => [
                    (int)$this->obj->get('id') => (array)$this->obj->get('users')
                ]
            ]
        );
        if (!$adminRemains) {
            throw new \Exception(
                _('This change would leave no user with administrator access.')
            );
        }
    }
    /**
     * Present the user groups tab.
     *
     * @return void
     */
    public function roleUserGroups()
    {
        $this->renderAssocTab(
            'role-usergroup',
            _('Role User Group Associations'),
            _('User Group Name'),
            'usergroup'
        );
    }
    /**
     * Update user groups.
     *
     * @return void
     */
    public function roleUserGroupPost()
    {
        $this->assocPost('addUserGroup', 'removeUserGroup');
        // Same guard, and keyed the same way, as
        // UserGroupManagement::usergroupRolePost(). Without it this page
        // would be an unguarded route to exactly the lockout the user group
        // page refuses: detaching the last user group that carries
        // administrator access.
        //
        // adminExistsGiven() is keyed by group, not by role, and each entry
        // REPLACES that group's whole role list -- so the in-memory user
        // group list has to be inverted into "which roles does each group
        // hold after this change", not merely which groups were touched.
        $roleID = (int)$this->obj->get('id');
        $attached = array_map('intval', (array)$this->obj->get('usergroups'));
        $current = array_map(
            'intval',
            (array)Route::getIds(
                'roleusergroupassociation',
                ['roleID' => $roleID],
                'usergroupID'
            )
        );
        $groupRoles = [];
        // Attached groups gain this role. Reading the group's stored roles
        // and adding it is required: on a newly attached group the stored
        // list does not contain this role yet, and passing it unchanged
        // would understate the access the change actually grants.
        foreach ($attached as $groupID) {
            $roles = array_map(
                'intval',
                (array)(new UserGroup($groupID))->get('roles')
            );
            $roles[] = $roleID;
            $groupRoles[$groupID] = array_values(array_unique($roles));
        }
        // Detached groups keep their other roles but lose this one. Without
        // this branch, removing the last group carrying administrator
        // access would look like no change at all.
        foreach (array_diff($current, $attached) as $groupID) {
            $roles = array_map(
                'intval',
                (array)(new UserGroup($groupID))->get('roles')
            );
            $groupRoles[$groupID] = array_values(
                array_diff($roles, [$roleID])
            );
        }
        // assocPost only mutates the in-memory list; the save happens in
        // editPost after this returns, so throwing here aborts the change.
        $adminRemains = Authorization::adminExistsGiven(
            ['groupRoles' => $groupRoles]
        );
        if (!$adminRemains) {
            throw new \Exception(
                _('This change would leave no user with administrator access.')
            );
        }
    }
    /**
     * The edit element.
     *
     * @return void
     */
    public function edit()
    {
        // What this role grants and who holds it -- the two questions the
        // page exists to answer, and both are behind association tabs.
        $this->notes = [
            _('Role') => $this->obj->get('name'),
            _('Permissions') => (string)count((array)$this->obj->get('permissions')),
            _('Users') => (string)count((array)$this->obj->get('users')),
            _('User Groups') => (string)count((array)$this->obj->get('usergroups'))
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value.
        $this->noteSources = [
            _('Role') => '#role'
        ];
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'role-general',
            'generator' => function () {
                $this->roleGeneral();
            }
        ];

        // Permissions
        $tabData[] = [
            'name' => _('Permissions'),
            'id' => 'role-permission',
            'generator' => function () {
                $this->rolePermission();
            }
        ];

        // Task Types
        $tabData[] = [
            'name' => _('Task Types'),
            'id' => 'role-tasktype',
            'generator' => function () {
                $this->roleTaskType();
            }
        ];

        // User Association
        $tabData[] = [
            'name' => _('User Association'),
            'id' => 'role-user',
            'generator' => function () {
                $this->roleUsers();
            }
        ];

        // User Group Association
        $tabData[] = [
            'name' => _('User Group Association'),
            'id' => 'role-usergroup',
            'generator' => function () {
                $this->roleUserGroups();
            }
        ];

        // Sites granted. Hidden without site.view for the same reason the
        // POST takes site.edit: this is a second door onto somebody else's
        // association, and role.edit is not the right that opens it. An
        // install using no sites has nothing to show here either.
        if (Authorization::can('site.view')) {
            $tabData[] = [
                'name' => _('Site Grants'),
                'id' => 'role-site',
                'generator' => function () {
                    $this->roleSites();
                }
            ];
        }
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Present the sites this role grants.
     *
     * The other end of the Site page's "Granted To -> Roles" tab. Both
     * write `siteRoleGrants`, so there is no second source of truth to
     * drift -- the same reasoning every other association tab in FOG is
     * editable from both ends for.
     *
     * @return void
     */
    public function roleSites()
    {
        $this->renderAssocTab(
            'role-site',
            _('Sites This Role Grants'),
            _('Site Name'),
            'site'
        );
    }
    /**
     * Update the sites this role grants.
     *
     * Two things are different from every other tab on this page.
     *
     * It writes through the Site, not through $this->obj: assocSetter()
     * derives the column it diffs on from the owning class name, so the
     * grant table is driven from a Site whichever end is being looked at.
     *
     * And it takes `site.edit` rather than riding in on the role.edit
     * right that reached this POST. Granting a site to a role is not a
     * change to the role -- it widens what everyone holding the role can
     * see, INCLUDING the person making the change if they hold it. Without
     * this gate, role.edit alone would be a route to widening your own
     * scope, which the Site page itself does not hand out. Same reasoning
     * as the LDAP plugin's group tabs, which gate on ldapgroup.edit.
     *
     * @return void
     */
    public function roleSitePost()
    {
        if (Authorization::refuses('site.edit')) {
            throw new \Exception(
                _('You do not have permission to change site grants.')
            );
        }
        $this->assocPostInverse('Site', 'addGrantRole', 'removeGrantRole');
        // Who can see what just changed, and both answers are cached.
        SiteScope::forgetCaches();
    }
    /**
     * Gets the list of sites this role grants.
     *
     * The association alias is named after the OWNER (getItemsList() emits
     * `roleAssoc` here), not after the listed item. `siteAssoc` read a key
     * no row carries and blanked every association (#2556).
     *
     * @return void
     */
    public function getSitesList()
    {
        return $this->assocItemsList(
            'site',
            'siterolegrant',
            'siteRoleGrants',
            '`sites`.`siteID`',
            '`siteRoleGrants`.`srgSiteID`',
            '`siteRoleGrants`.`srgRoleID`',
            [
                [
                    'db' => 'roleAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Update the edit elements.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Role',
            'ROLE_EDIT',
            _('Role updated!'),
            _('Role Update Success'),
            _('Role Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'role-general':
                        $this->roleGeneralPost();
                        break;
                    case 'role-permission':
                        $this->rolePermissionPost();
                        break;
                    case 'role-tasktype':
                        $this->roleTaskTypePost();
                        break;
                    case 'role-user':
                        $this->roleUserPost();
                        break;
                    case 'role-usergroup':
                        $this->roleUserGroupPost();
                        break;
                    case 'role-site':
                        $this->roleSitePost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Role update failed!'));
                }
                Authorization::resetCache();
            }
        );
    }
    /**
     * Delete this role, refusing when that would leave no user with
     * administrator access.
     *
     * @return void
     */
    public function delete()
    {
        $this->_guardRoleRemoval([(int)$this->obj->get('id')]);
        parent::delete();
    }
    /**
     * Delete the selected roles, refusing when that would leave no user
     * with administrator access.
     *
     * @return void
     */
    public function deletemulti()
    {
        $remitems = filter_input_array(
            INPUT_POST,
            ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        $this->_guardRoleRemoval(
            array_map('intval', (array)($remitems['remitems'] ?? []))
        );
        parent::deletemulti();
    }
    /**
     * Refuse role removal that would leave zero effective administrators.
     * Members of a deleted role fall back to implicit-admin access, so
     * deletion is only blocked when no implicit or '*'-role admin remains.
     *
     * @param array $roleIDs the role ids about to be removed
     *
     * @return void
     */
    private function _guardRoleRemoval($roleIDs)
    {
        $adminRemains = Authorization::adminExistsGiven(
            ['removeRoles' => (array)$roleIDs]
        );
        if ($adminRemains) {
            return;
        }
        header('Content-type: application/json');
        self::jsonSend(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => _(
                        'Removing this role would leave no user with administrator access.'
                    ),
                    'title' => _('Delete Fail')
                ]
            )
        );
    }
    /**
     * Gets the user list for the users association tab.
     *
     * @return void
     */
    public function getUsersList()
    {
        return $this->assocItemsList(
            'user',
            'roleuserassociation',
            'roleUserAssoc',
            '`users`.`uID`',
            '`roleUserAssoc`.`ruaUserID`',
            '`roleUserAssoc`.`ruaRoleID`',
            [
                [
                    'db' => 'roleAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Gets the user group list for the user groups association tab.
     *
     * @return void
     */
    public function getUserGroupsList()
    {
        return $this->assocItemsList(
            'usergroup',
            'roleusergroupassociation',
            'roleUserGroupAssoc',
            '`userGroups`.`ugID`',
            '`roleUserGroupAssoc`.`rugGroupID`',
            '`roleUserGroupAssoc`.`rugRoleID`',
            [
                [
                    'db' => 'roleAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
}
