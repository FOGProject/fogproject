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
use FOG\Exception\ServerFault;
use FOG\Items\Role;
use FOG\Items\UserGroup;
use FOG\Managers\RoleManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\TokenIssueForm;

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
     * The permission areas of core, one list for each group of the
     * Permissions tab. _areaGroups() gives a group its name. An area that is
     * not here goes to Plugins.
     *
     * @var array
     */
    private const AREA_GROUPS = [
        ['host', 'group', 'task', 'regprofile', 'hardwaremodel', 'biosprofile'],
        ['image', 'postdownload', 'fossecret', 'ipxe', 'winpe', 'bootpin'],
        [
            'storagegroup', 'storagenode', 'nodeshare', 'syncpath',
            'remoteserver', 'imagetransfer', 'snapintransfer', 'printercatalog',
            'agentpeer', 'network'
        ],
        ['service', 'module', 'bundle', 'software', 'snapin', 'printer', 'agent'],
        [
            'report', 'firmware', 'activity', 'audit', 'logviewer',
            'agentactivity', 'usertracking'
        ],
        [
            'settings', 'system', 'user', 'usergroup', 'role', 'site',
            'apitoken', 'oauthclient', 'webhook', 'savedfilter',
            'impersonate', 'plugin'
        ]
    ];
    /**
     * What the Maintainer button ticks: area => actions.
     *
     * A list of what it gives, so a new area or a new action gets no tick.
     * No Create and no Edit on Tasks: over the API they change the task type
     * itself, so a role that may only deploy could turn a deploy into a wipe.
     * Storage and the iPXE menu are View only: a mistake there stops imaging
     * for everyone.
     *
     * @var array
     */
    private const MAINTAINER = [
        'host' => ['view', 'create', 'edit', 'task'],
        'group' => ['view', 'create', 'edit', 'task'],
        'image' => ['view', 'create', 'edit', 'task'],
        'snapin' => ['view', 'create', 'edit'],
        'software' => ['view', 'create', 'edit'],
        'bundle' => ['view', 'create', 'edit'],
        'printer' => ['view', 'create', 'edit'],
        'regprofile' => ['view', 'create', 'edit'],
        'hardwaremodel' => ['view', 'create', 'edit'],
        'biosprofile' => ['edit'],
        'task' => ['view', 'task'],
        'module' => ['view'],
        'storagenode' => ['view'],
        'storagegroup' => ['view'],
        'ipxe' => ['view'],
        'service' => ['view'],
        'report' => ['view']
    ];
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
     * The permission areas in the groups of the Permissions tab.
     *
     * Each group takes its name and its place from the sidebar section that
     * holds one of its areas (FOGPage::_menuSections()). An area that no
     * group names, and an area whose group has no section, goes to the
     * catch-all section, so none is left out. The task types have their own
     * tab.
     *
     * @param array $areas the areas of the registry
     *
     * @return array group name => list of areas, in the order of the sidebar
     */
    private static function _areaGroups(array $areas)
    {
        $out = [];
        $left = $areas;
        foreach (self::_menuSections() as $section) {
            $names = $left;
            if (null !== $section['nodes']) {
                $names = [];
                foreach (self::AREA_GROUPS as $group) {
                    if (array_intersect($group, $section['nodes'])) {
                        $names = array_intersect($group, $left);
                        break;
                    }
                }
            }
            if (count($names)) {
                // Two sections can have the same name in a translation.
                $out[$section['label']] = array_merge(
                    $out[$section['label']] ?? [],
                    array_values($names)
                );
                $left = array_diff($left, $names);
            }
        }
        return $out;
    }
    /**
     * Displays the role permissions tab: an Administrator (full access)
     * master toggle plus the permission registry as a table, one row for each
     * area in the groups of the sidebar (so plugin-registered areas appear
     * too). Every action without a column of its own is a labeled box in the
     * column Other, as in TokenIssueForm::scopeMatrix().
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
        $areaLabels = Authorization::permNodeLabels() + self::menuTitles();
        $actionLabels = Authorization::permActionLabels();
        // One box. data-perm-fills names the buttons above the table that
        // tick it: the script reads nothing else.
        $box = static function ($area, $action) use ($perms, $hasStar, $areaLabels, $actionLabels) {
            $perm = "{$area}.{$action}";
            $checked = $hasStar
                || in_array($perm, $perms, true)
                || in_array("{$area}.*", $perms, true);
            $fills = ['all'];
            if ('view' === $action) {
                $fills[] = 'view';
            }
            if (in_array($action, self::MAINTAINER[$area] ?? [], true)) {
                $fills[] = 'maintainer';
            }
            return self::makeInput(
                'form-check-input role-perm-box',
                'permission[]',
                '',
                'checkbox',
                'perm-' . $area . '-' . $action,
                $perm,
                false,
                false,
                -1,
                -1,
                ($checked ? 'checked' : '')
                    . self::dataAttributes(
                        ['perm-fills' => implode(' ', $fills)]
                        + ('task' === $action ? ['perm-task' => '1'] : [])
                    )
                    . ' aria-label="' . \Initiator::e(
                        sprintf(
                            _('%1$s: %2$s'),
                            $areaLabels[$area] ?? ucfirst($area),
                            $actionLabels[$action] ?? ucfirst($action)
                        )
                    ) . '"'
                    . self::fogNoField()
            );
        };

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
        // Off while the administrator box is on, as the table is.
        $enable = self::fieldWhen([], [], ['role-perm-all' => 'unchecked']);
        echo '<div class="clearfix mb-2" id="role-perm-fill" role="group" '
            . 'aria-labelledby="role-perm-fill-label"' . $enable . '>';
        echo '<div class="mb-1" id="role-perm-fill-label">'
            . _('Fill the boxes:') . '</div>';
        $fills = [
            'none' => _('None'),
            'view' => _('View only'),
            'maintainer' => _('Maintainer'),
            'all' => _('All')
        ];
        foreach ($fills as $fill => $text) {
            echo self::makeButton(
                'role-perm-fill-' . $fill,
                $text,
                'btn btn-secondary float-start',
                'type="button"' . self::dataAttributes(['perm-fill' => $fill])
            );
        }
        echo '</div>';
        echo '<p class="fw-bold d-none" id="role-perm-unsaved" role="status"'
            . self::dataAttributes(
                ['text' => _('Boxes changed, not saved yet: {count}')]
            )
            . '></p>';
        echo '<p class="text-muted">'
            . _('All ticks every box on this page. Administrator (full access) '
                . 'also covers areas, permissions and task types that FOG gets '
                . 'later, and the few actions that only a full administrator '
                . 'may use.')
            . '</p>';
        echo '<p class="d-none" id="role-perm-notask">'
            . _('This role can start no task yet. Choose its task types on the '
                . 'Task Types tab.')
            . '</p>';
        echo '<div class="table-responsive">';
        echo '<table class="table table-sm table-striped align-middle" '
            . 'id="role-perm-table"'
            // Display only while the administrator box is on: disabled boxes
            // do not post, so the POST carries allperm alone.
            . $enable . '>';
        echo '<thead><tr>';
        echo '<th style="min-width: 14rem">' . _('Area') . '</th>';
        foreach (TokenIssueForm::COLUMNS as $action) {
            echo '<th class="text-center">'
                . \Initiator::e($actionLabels[$action])
                . '</th>';
        }
        echo '<th>' . _('Other') . '</th>';
        echo '</tr></thead>';
        echo '<tbody>';
        foreach (self::_areaGroups(array_keys($registry)) as $group => $areas) {
            echo '<tr><th class="bg-body-secondary" scope="rowgroup" colspan="'
                . (count(TokenIssueForm::COLUMNS) + 2) . '">'
                . \Initiator::e($group) . '</th></tr>';
            foreach ($areas as $area) {
                $actions = array_unique((array)$registry[$area]);
                echo '<tr>';
                echo '<td>' . TokenIssueForm::areaName($area);
                if ('system' === $area && in_array('export', $actions, true)) {
                    echo '<small class="text-muted d-block">'
                        . _('System: Export downloads the whole database, with password hashes and tokens. '
                            . 'Give it only to people you trust with full access.')
                        . '</small>';
                }
                echo '</td>';
                foreach (TokenIssueForm::COLUMNS as $action) {
                    echo '<td class="text-center">'
                        . (in_array($action, $actions, true) ? $box($area, $action) : '')
                        . '</td>';
                }
                echo '<td>';
                foreach (array_diff($actions, TokenIssueForm::COLUMNS) as $action) {
                    echo '<div class="form-check form-check-inline">'
                        . $box($area, $action)
                        . self::makeLabel(
                            'form-check-label',
                            'perm-' . $area . '-' . $action,
                            \Initiator::e($actionLabels[$action] ?? ucfirst($action))
                        )
                        . '</div>';
                }
                echo '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody>';
        echo '</table>';
        echo '</div>';
        // An Update with the administrator box on stores '*' alone, so this
        // holds, and shows, only while that box is off.
        $noBox = self::_withoutBox($perms, $registry);
        if (count($noBox)) {
            echo '<p class="text-muted" id="role-perm-nobox"'
                . self::fieldWhen(['role-perm-all' => 'unchecked']) . '>'
                . \Initiator::e(
                    sprintf(
                        _('This role also holds permissions that FOG does not know now, for example of a plugin that is off: %s. They stay.'),
                        implode(', ', $noBox)
                    )
                )
                . '</p>';
            // Posted whatever the administrator box says; allperm wins.
            foreach (array_values($noBox) as $i => $perm) {
                echo self::makeInput(
                    '',
                    'nobox[]',
                    '',
                    'hidden',
                    'role-perm-nobox-' . $i,
                    $perm,
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                );
            }
        }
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
                [
                    'permission' => ['flags' => FILTER_REQUIRE_ARRAY],
                    'nobox' => ['flags' => FILTER_REQUIRE_ARRAY]
                ]
            );
            $valid = [];
            foreach ((array)($posted['permission'] ?? []) as $perm) {
                // At the first dot: an action may hold one
                // ('system.metrics.view').
                $parts = Authorization::splitPermission(trim((string)$perm));
                if (null === $parts || !isset($registry[$parts[0]])) {
                    continue;
                }
                list($rnode, $action) = $parts;
                if (!in_array($action, (array)$registry[$rnode], true)) {
                    continue;
                }
                $valid["{$rnode}.{$action}"] = true;
            }
            // Each ticked box is stored by its name. A full row is not
            // '<node>.*', which also gives what a later release adds (#4215).
            // The Task Types half is not on this form. Keep the half the page
            // SHOWED (the baseline), so it equals the baseline and makes no
            // change: the current table may hold rows another admin changed
            // since, which this tab never displayed. The same holds for a
            // permission that has no box here.
            $held = $this->_heldPermissions();
            // The page names what it drew no box for: a plugin that came on
            // since gives such a permission a box that nobody saw. Only a
            // held name counts, so a forged one adds nothing.
            $noBox = [];
            foreach ((array)($posted['nobox'] ?? []) as $perm) {
                $perm = (string)$perm;
                list($area, $action) = Authorization::splitPermission($perm) ?? ['', ''];
                if ('*' === $perm || 'tasktype' === $area) {
                    continue;
                }
                if ('*' !== $action || !isset($registry[$area])) {
                    if (in_array($perm, $held, true)) {
                        $noBox[] = $perm;
                    }
                    continue;
                }
                $names = [];
                foreach ((array)$registry[$area] as $areaAction) {
                    $names[] = "{$area}.{$areaAction}";
                }
                // A posted box of the area shows that the page drew them, so
                // the boxes decide.
                if (array_intersect($names, array_keys($valid))) {
                    continue;
                }
                // '<area>.*' stays as the names that it stands for (#4215).
                // After a first save of this page the baseline holds those
                // names instead.
                $noBox = array_merge(
                    $noBox,
                    in_array($perm, $held, true)
                        ? $names
                        : array_intersect($names, $held)
                );
            }
            $perms = array_unique(
                array_merge(
                    array_keys($valid),
                    self::_withoutBox($held, $registry),
                    $noBox,
                    self::_taskTypeOf($held)
                )
            );
        }
        $this->_setPermissionsGuarded($perms);
    }
    /**
     * The entries of a permission list that have no box on the Permissions
     * tab: the area is not in the registry (a plugin that is off), or the
     * action is not one of the area.
     *
     * '*' has the Administrator box, '<area>.*' of a known area is the boxes
     * of its row, and the task types have their own tab.
     *
     * @param array $list     the list
     * @param array $registry area => actions
     *
     * @return array
     */
    private static function _withoutBox(array $list, array $registry)
    {
        $out = [];
        foreach (array_diff($list, ['*'], self::_taskTypeOf($list)) as $perm) {
            list($area, $action) = Authorization::splitPermission($perm) ?? ['', ''];
            if (!isset($registry[$area])
                || !in_array($action, array_merge(['*'], (array)$registry[$area]), true)
            ) {
                $out[] = $perm;
            }
        }
        return $out;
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
        Authorization::assertAdminRemains(
            [
                'rolePermissions' => [
                    (int)$this->obj->get('id')
                        => $this->obj->resultingPermissions()
                ]
            ]
        );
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
     * The allowed types are hidden inputs in the form, not boxes in the
     * table: a search or a page of the table hides rows, and every save posts
     * the whole list. The two buttons below the table change the inputs and
     * send the form.
     *
     * @return void
     */
    public function roleTaskType()
    {
        $perms = (array)$this->obj->get('permissions');
        $hasStar = in_array('*', $perms, true);
        $hasAll = $hasStar || in_array('tasktype.*', $perms, true);
        // Without the list, each grant looks like one of a removed type, and
        // the script would post an empty list after its first save. So the
        // tab then shows what it has and cannot be saved (#4504).
        $names = Authorization::readTaskTypes();
        $unreadable = null === $names;
        $names = $names ?? [];
        $types = array_keys($names);
        foreach ($this->_taskTypeGrants() as $perm) {
            $typeID = (int)substr($perm, strlen('tasktype.'));
            if ($typeID > 0 && !isset($names[$typeID])) {
                $names[$typeID] = null;
            }
        }
        ksort($names);
        $allowed = array_filter(
            array_keys($names),
            static function ($typeID) use ($hasAll, $perms) {
                return $hasAll || in_array('tasktype.' . $typeID, $perms, true);
            }
        );
        $state = [
            'all' => _('This role can start every task type.'),
            'some' => _('Allowed task types: {allowed} of {total}'),
            'none' => _('This role can start no task.')
        ];
        // A removed type starts no task, so it does not count.
        $count = count(array_intersect($allowed, $types));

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
        if ($unreadable) {
            echo '<div class="alert alert-warning" role="alert">'
                . _('The task types could not be read, so they cannot be changed now. The role keeps the ones it has. Load the page again.')
                . '</div>';
        }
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
            ($hasAll ? 'checked' : '') . ($hasStar || $unreadable ? ' disabled' : '')
                . self::fogNoField()
        );
        echo self::makeLabel(
            'form-check-label',
            'role-tasktype-all',
            _('All task types, including types added later')
        );
        echo '</div>';
        echo '<p class="mb-0' . ($unreadable ? ' d-none' : '') . '" id="role-tasktype-state" role="status"'
            . self::dataAttributes($state) . '>'
            . \Initiator::e(
                strtr(
                    $state[$hasAll ? 'all' : ($count ? 'some' : 'none')],
                    ['{allowed}' => $count, '{total}' => count($types)]
                )
            )
            . '</p>';
        // Off while the box is on, so the POST carries tasktypeall alone.
        // data-types: the types on this server. The server drops any other.
        echo '<div id="role-tasktype-list"'
            . self::dataAttributes(['types' => implode(' ', $types)])
            . self::fieldWhen([], [], ['role-tasktype-all' => 'unchecked']) . '>';
        foreach ($allowed as $typeID) {
            echo self::makeInput(
                '',
                'tasktype[]',
                '',
                'hidden',
                'tasktype-' . $typeID,
                'tasktype.' . $typeID,
                false,
                false,
                -1,
                -1,
                ($hasStar ? 'disabled' : '') . self::fogNoField()
            );
        }
        echo '</div>';
        echo '</div>';
        echo '<div class="card-footer">';
        if (!$unreadable) {
            echo self::makeButton(
                'tasktype-send',
                _('Update'),
                'btn btn-primary float-end'
            );
        }
        echo '</div>';
        echo '</div>';
        echo '</form>';

        echo '<div class="card">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Task Types') . '</h4></div>';
        echo '<div class="card-body">';
        echo '<table class="display table table-bordered table-striped" '
            . 'id="role-tasktype-table"'
            . self::dataAttributes([
                'yes' => _('Yes'),
                'no' => _('No'),
                'all-hint' => _('Turn off All task types and click Update first.'),
                'confirm-none' => _('This role can then start no task. Hosts, groups and images show no task to its users.')
            ])
            . '>';
        echo '<thead><tr class="header">';
        echo '<th>' . _('Task Type') . '</th>';
        echo '<th>' . _('Allowed') . '</th>';
        echo '<th>' . _('ID') . '</th>';
        echo '</tr></thead>';
        echo '<tbody>';
        foreach ($names as $typeID => $name) {
            echo '<tr>';
            echo '<td>'
                . (
                    null === $name
                    ? ($unreadable ? '#' . (int)$typeID : '<em>' . _('Removed task type') . '</em>')
                    : \Initiator::e($name)
                )
                . '</td>';
            echo '<td>'
                . (in_array($typeID, $allowed, true) ? _('Yes') : _('No'))
                . '</td>';
            echo '<td>' . (int)$typeID . '</td>';
            echo '</tr>';
        }
        echo '</tbody>';
        echo '</table>';
        // No buttons, and so no ticks: with full access every type is
        // allowed, and the post refuses a user who may not edit the role.
        if (!$hasStar && !$unreadable && self::mayPost('role', 'edit')) {
            echo self::actionBox(
                self::makeActionGroup(
                    [
                        ['id' => 'tasktype-allow', 'text' => _('Allow selected')],
                        ['id' => 'tasktype-deny', 'text' => _('Do not allow selected')]
                    ],
                    'left'
                )
            );
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Updates the task types this role may start.
     *
     * Replaces the role's tasktype grants and nothing else. A full access
     * role is left alone: '*' already grants every type.
     *
     * @throws ServerFault when the task types cannot be read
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
            // With no list, every posted type would read as removed, and the
            // save would clear the grants of the role (#4504).
            $valid = Authorization::readTaskTypes();
            if (null === $valid) {
                throw new ServerFault(
                    _('The task types could not be read, so nothing was saved. Try again.')
                );
            }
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
        Authorization::assertAdminRemains(
            [
                'roleUsers' => [
                    (int)$this->obj->get('id') => (array)$this->obj->get('users')
                ]
            ]
        );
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
        Authorization::assertAdminRemains(['groupRoles' => $groupRoles]);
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
            _('Users') => (string)$this->assocCount('users'),
            _('User Groups') => (string)$this->assocCount('usergroups')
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
        $draw = function () {
            $this->renderAssocTab(
                'role-site',
                _('Sites This Role Grants'),
                _('Site Name'),
                'site'
            );
        };
        // The post takes site.edit, not only this page's own edit right.
        if (Authorization::can('site.edit')) {
            $draw();
        } else {
            self::drawEditLocked($draw);
        }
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
                ],
                self::siteLockColumn()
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
     * Refuse role removal that would leave no administrator, or none who can
     * sign in.
     *
     * @param array $roleIDs the role ids about to be removed
     *
     * @return void
     */
    private function _guardRoleRemoval($roleIDs)
    {
        try {
            Authorization::assertAdminRemains(
                ['removeRoles' => (array)$roleIDs]
            );
        } catch (\Exception $e) {
            header('Content-type: application/json');
            self::jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    [
                        'error' => $e->getMessage(),
                        'title' => _('Delete Fail')
                    ]
                )
            );
        }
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
