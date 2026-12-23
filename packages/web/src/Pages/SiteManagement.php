<?php
/**
 * Site management page.
 *
 * PHP version 7.4+
 *
 * @category SiteManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGPage;
use FOG\Items\Site;
use FOG\Managers\SiteManager;

/**
 * Site management page.
 *
 * Originally the Site Control plugin's page by Fernando Gietz. Moved into
 * core with sites themselves, and pointed at the core tables schema step
 * 331 creates rather than the plugin tables step 332 drops.
 *
 * @category SiteManagement
 * @package  FOGProject
 * @author   Fernando Gietz <fernando.gietz@gmail.com>
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SiteManagement extends FOGPage
{
    /**
     * The node this page works with.
     *
     * @var string
     */
    public $node = 'site';
    /**
     * A catch-all change waiting for the site to save: true to make this site
     * the catch-all, false to clear it, null for no change.
     *
     * @var bool|null
     */
    protected $pendingCatchAll = null;
    /**
     * Constructor.
     *
     * @param string $name The name for the page.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Site Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Name'),
            _('Host Count'),
            _('User Count'),
            _('Group Count'),
            _('User Group Count')
        ];
        $this->attributes = [
            [],
            ['width' => 5],
            ['width' => 5],
            ['width' => 5],
            ['width' => 5]
        ];
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $site = filter_input(INPUT_POST, 'site');
        $description = filter_input(INPUT_POST, 'description');

        $labelClass = 'col-sm-3 col-form-label';

        return [
            self::makeLabel(
                $labelClass,
                'site',
                _('Site Name')
            ) => self::makeInput(
                'form-control sitename-input',
                'site',
                _('Site Name'),
                'text',
                'site',
                $site,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Site Description')
            ) => self::makeTextarea(
                'form-control sitedescription-input',
                'description',
                _('Site Description'),
                'description',
                $description
            )
        ];
    }
    /**
     * Creates new item.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'site',
            _('Create New Site'),
            'SITE_ADD_FIELDS',
            'Site'
        );
    }
    /**
     * Creates new item, as a modal for create-and-associate.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'site',
            'SITE_ADD_FIELDS',
            'Site'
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
            'Site',
            'SITE_ADD',
            _('Site added!'),
            _('Site Create Success'),
            _('Site Create Fail'),
            function (&$serverFault) {
                $site = trim(
                    (string)filter_input(INPUT_POST, 'site')
                );
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                // `sites`.`siteName` is UNIQUE, and save() builds an
                // INSERT ... ON DUPLICATE KEY UPDATE -- so without this
                // check creating a site with an existing name silently
                // OVERWRITES that site instead of failing.
                $exists = (new SiteManager())
                    ->exists($site);
                if ($exists) {
                    throw new \Exception(
                        _('A site already exists with this name!')
                    );
                }
                $Site = (new Site())
                    ->set('name', $site)
                    ->set('description', $description);
                if (!self::savePlainInsert($Site, _('Add site failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add site failed!'));
                }
                return $Site;
            }
        );
    }
    /**
     * Displays the site general tab.
     *
     * @return void
     */
    public function siteGeneral()
    {
        $site = (
            filter_input(INPUT_POST, 'site') ?:
            $this->obj->get('name')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            $this->obj->get('description')
        );

        $mayMoveFlag = Authorization::isUnrestricted();
        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'site',
                _('Site Name')
            ) => self::makeInput(
                'form-control sitename-input',
                'site',
                _('Site Name'),
                'text',
                'site',
                $site,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Site Description')
            ) => self::makeTextarea(
                'form-control sitedescription-input',
                'description',
                _('Site Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            // A checkbox rather than a button, because the flag has two
            // directions and a button only has one. The value never reaches
            // save() either way -- makeCatchAll() writes the column in SQL,
            // for the reasons in Site::$additionalFields. It opts out of the
            // column identity (#2748): it is not a $databaseFields key, and
            // making a site the catch-all also clears the previous one.
            // Only an unrestricted user may move the flag. A disabled box
            // posts nothing, so a set flag then goes with a hidden field.
            self::makeLabel(
                $labelClass,
                'catchall',
                _('Catch-All Site')
            ) => self::makeInput(
                'catchall-input',
                'catchall',
                '',
                'checkbox',
                'catchall',
                '',
                false,
                false,
                -1,
                -1,
                ($this->obj->isCatchAll() ? 'checked' : '')
                . self::fogNoField(),
                false,
                !$mayMoveFlag
            ) . (!$mayMoveFlag && $this->obj->isCatchAll()
                ? self::makeInput(
                    '',
                    'catchall',
                    '',
                    'hidden',
                    'catchall-kept',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
                : '')
        ];

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            // Deleting also depends on which site this is.
            'btn btn-danger float-start'
            . (Site::mayDelete($this->obj->get('id')) ? '' : ' d-none')
        );

        self::$HookManager->processEvent(
            'SITE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Site' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            'site-general-form',
            self::makeTabUpdateURL(
                'site-general',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        if ($this->obj->isCatchAll()) {
            // Said plainly, because the consequence is invisible from the
            // member lists: this site's members are not what grants access,
            // the flag is.
            echo '<div class="alert alert-info">'
                . _(
                    'This is the catch-all site. Its members are in scope '
                    . 'for everything, including hosts registered after '
                    . 'they joined.'
                )
                . '</div>';
        }
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo $this->deleteModal();
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Site general post element.
     *
     * @return void
     */
    public function siteGeneralPost()
    {
        self::checkAuthAndCSRF();
        $site = trim(
            (string)filter_input(INPUT_POST, 'site')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );

        // Same silent-overwrite guard as addPost(); a rename onto an
        // existing name would take that site's row with it.
        $exists = (new SiteManager())
            ->exists($site);
        if ($site != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(_('A site already exists with this name!'));
        }

        // Set through the model, which clears the incumbent in the same
        // transaction. Not left to save() because save() drops null-valued
        // fields -- unticking the box would otherwise report success and
        // change nothing.
        //
        // Only written when it actually changed: makeCatchAll(true) on the
        // site that already holds the flag would clear every OTHER site's
        // and rewrite its own for no reason, and an unticked box on a site
        // that was never the catch-all would run an UPDATE per save.
        //
        // Recorded here and applied by applyPendingCatchAll() after save(),
        // as RegProfile does with its next number. Run before save(), it
        // moved the catch-all, and cleared the previous catch-all site, even
        // when the save was then refused (an edit conflict, 409) or failed
        // (GH-1830; the same fix as StorageNode _makeSoleMaster, #2748 3b).
        $this->pendingCatchAll = null;
        // The box is rendered with value="", so a ticked box posts an empty
        // string and an unticked box posts nothing. Presence is the signal;
        // casting the value to bool read every tick as unticked.
        $wanted = null !== filter_input(INPUT_POST, 'catchall');
        if ($wanted !== $this->obj->isCatchAll()) {
            // The catch-all flag widens or narrows every member's access, so
            // only an unrestricted user may move it. A site-scoped site.edit
            // holder could otherwise widen their own access. Refused here,
            // before save(), so nothing is written: not the name, not the
            // description, not the flag. An unchanged box is not a change
            // and never reaches this branch.
            if (!Authorization::isUnrestricted()) {
                $this->refuseCatchAllChange($wanted);
            }
            $this->pendingCatchAll = $wanted;
        }
        // After the gate above, so a refused change leaves the model as it
        // loaded and the DENIED audit row names the stored site name.
        $this->obj
            ->set('name', $site)
            ->set('description', $description);
    }
    /**
     * Records a refused catch-all change and throws the 403.
     *
     * @param bool $wanted true if the user tried to set the flag
     *
     * @throws \Exception code 403, always
     *
     * @return void
     */
    protected function refuseCatchAllChange($wanted)
    {
        throw Site::catchAllFlagRefusal(
            (int)$this->obj->get('id'),
            (string)$this->obj->get('name'),
            (bool)$wanted
        );
    }
    /**
     * Moves the catch-all flag after the site saved.
     *
     * Runs after save() so a refused or failed save leaves the flag, and the
     * previous catch-all site, alone.
     *
     * @return void
     */
    protected function applyPendingCatchAll()
    {
        if (null === $this->pendingCatchAll) {
            return;
        }
        $wanted = $this->pendingCatchAll;
        $this->pendingCatchAll = null;
        // Read before makeCatchAll(), which clears the previous holder.
        // Forgotten first: the memo may predate this request's reads.
        SiteScope::forgetCaches();
        $previousID = $wanted ? (int)SiteScope::catchAllID() : 0;
        $this->obj->makeCatchAll($wanted);
        // One header for the change; a change row for this site and, when
        // setting moved the flag off another site, one for that site too.
        $audit = Site::auditSiteGate(
            (int)$this->obj->get('id'),
            (string)$this->obj->get('name'),
            'site.edit',
            Audit::ALLOWED,
            $wanted
                ? _('Set the catch-all site')
                : _('Cleared the catch-all site')
        );
        Audit::changes(
            $audit,
            $this->obj,
            (int)$this->obj->get('id'),
            ['catchall' => $wanted ? [null, 1] : [1, null]]
        );
        if ($previousID > 0) {
            Audit::changes(
                $audit,
                'Site',
                $previousID,
                ['catchall' => [1, null]],
                (string)(new Site($previousID))->get('name')
            );
        }
        // SiteScope memoizes the catch-all id and the sites-in-use answer for
        // the request. The flag just moved, so the rest of this request
        // (hooks, the response) must not read the old one.
        SiteScope::forgetCaches();
    }
    /**
     * Presents the hosts list.
     *
     * @return void
     */
    public function siteHosts()
    {
        $this->renderAssocTab(
            'site-host',
            _('Site Host Associations'),
            _('Host Name'),
            'host',
            'btn btn-primary float-end',
            '',
            // The host create form has no Site field, so a new host is in no
            // site. Site::save() refuses its add for a user who cannot see it.
            Site::maySeeUnsited() ? 'host' : ''
        );
    }
    /**
     * Updates site hosts.
     *
     * @return void
     */
    public function siteHostPost()
    {
        $this->assocPost('addHost', 'removeHost');
    }
    /**
     * Presents the users list.
     *
     * @return void
     */
    public function siteUsers()
    {
        $this->renderAssocTab(
            'site-user',
            _('Site User Associations'),
            _('User Name'),
            'user',
            'btn btn-primary float-end',
            '',
            'user'
        );
    }
    /**
     * Updates site users.
     *
     * @return void
     */
    public function siteUserPost()
    {
        $this->assocPost('addUser', 'removeUser');
    }
    /**
     * Presents the groups list.
     *
     * @return void
     */
    public function siteGroups()
    {
        $this->renderAssocTab(
            'site-group',
            _('Site Group Associations'),
            _('Group Name'),
            'group',
            'btn btn-primary float-end',
            '',
            'group'
        );
    }
    /**
     * Updates site groups.
     *
     * @return void
     */
    public function siteGroupPost()
    {
        $this->assocPost('addGroup', 'removeGroup');
    }
    /**
     * Presents the user groups list.
     *
     * @return void
     */
    public function siteUserGroups()
    {
        $this->renderAssocTab(
            'site-usergroup',
            _('Site User Group Associations'),
            _('User Group Name'),
            'usergroup',
            'btn btn-primary float-end',
            '',
            'usergroup',
            _('User Group')
        );
    }
    /**
     * Updates site user groups.
     *
     * @return void
     */
    public function siteUserGroupPost()
    {
        $this->assocPost('addUserGroup', 'removeUserGroup');
    }
    /**
     * Presents the roles this site is granted to.
     *
     * Separate from the four association tabs above because it answers the
     * opposite question. Those say which objects the site CONTAINS; this
     * says who the site is GIVEN TO -- everyone holding the role is in
     * scope for it, including through a user group that holds the role.
     *
     * @return void
     */
    public function siteGrantRoles()
    {
        $this->renderAssocTab(
            'site-grantrole',
            _('Site Granted To Roles'),
            _('Role Name'),
            'role',
            'btn btn-primary float-end',
            '',
            'role'
        );
    }
    /**
     * Updates the roles this site is granted to.
     *
     * @return void
     */
    public function siteGrantRolePost()
    {
        $this->assocPost('addGrantRole', 'removeGrantRole');
    }
    /**
     * Presents the user groups this site is granted to.
     *
     * @return void
     */
    public function siteGrantUserGroups()
    {
        $this->renderAssocTab(
            'site-grantusergroup',
            _('Site Granted To User Groups'),
            _('User Group Name'),
            'usergroup',
            'btn btn-primary float-end',
            '',
            'usergroup',
            _('User Group')
        );
    }
    /**
     * Updates the user groups this site is granted to.
     *
     * @return void
     */
    public function siteGrantUserGroupPost()
    {
        $this->assocPost('addGrantUserGroup', 'removeGrantUserGroup');
    }
    /**
     * The generator of one tab. A user whom Site::save() refuses this site
     * gets the tab without the controls that write.
     *
     * @param callable $draw What draws the tab.
     *
     * @return callable
     */
    private function _tab(callable $draw)
    {
        return function () use ($draw) {
            if (Site::mayManage($this->obj->get('id'))) {
                $draw();
                return;
            }
            self::drawEditLocked($draw);
        };
    }
    /**
     * Edit existing item.
     *
     * @return void
     */
    public function edit()
    {
        // The three membership counts, read through the object's own
        // loaders rather than counting rows: every one of these lives
        // behind an association tab you have to leave this one to see.
        $this->notes = [
            _('Site') => $this->obj->get('name'),
            _('Hosts') => (string)$this->assocCount('hosts'),
            _('Users') => (string)$this->assocCount('users'),
            _('Groups') => (string)$this->assocCount('groups')
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (anything
        // no control on this page can change) keep their server-rendered
        // value.
        // The counts follow their tabs: see FOGPageRender::assocCount().
        $this->noteSources = [
            _('Site') => '#site',
            _('Hosts') => ['assoc' => 'site-host'],
            _('Users') => ['assoc' => 'site-user'],
            _('Groups') => ['assoc' => 'site-group']
        ];
        $tabData = [];

        $tabData[] = [
            'name' => _('General'),
            'id' => 'site-general',
            'generator' => $this->_tab(function () {
                $this->siteGeneral();
            })
        ];

        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Host Association'),
                        'id' => 'site-host',
                        'generator' => $this->_tab(function () {
                            $this->siteHosts();
                        })
                    ],
                    [
                        'name' => _('User Association'),
                        'id' => 'site-user',
                        'generator' => $this->_tab(function () {
                            $this->siteUsers();
                        })
                    ],
                    [
                        'name' => _('Group Association'),
                        'id' => 'site-group',
                        'generator' => $this->_tab(function () {
                            $this->siteGroups();
                        })
                    ],
                    [
                        'name' => _('User Group Association'),
                        'id' => 'site-usergroup',
                        'generator' => $this->_tab(function () {
                            $this->siteUserGroups();
                        })
                    ]
                ]
            ]
        ];

        // Grants sit in their own group rather than beside the four
        // associations, because the two read alike and mean opposite
        // things. "User Group Association" puts a user group IN this site
        // as an object; "Granted To User Groups" puts its members in scope
        // for it. Same picker, same list of names, and mixing them into one
        // row of tabs is how somebody grants a site while meaning to
        // catalog one.
        $tabData[] = [
            'tabs' => [
                'name' => _('Granted To'),
                'tabData' => [
                    [
                        'name' => _('Roles'),
                        'id' => 'site-grantrole',
                        'generator' => $this->_tab(function () {
                            $this->siteGrantRoles();
                        })
                    ],
                    [
                        'name' => _('User Groups'),
                        'id' => 'site-grantusergroup',
                        'generator' => $this->_tab(function () {
                            $this->siteGrantUserGroups();
                        })
                    ]
                ]
            ]
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Edit post.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Site',
            'SITE_EDIT',
            _('Site updated!'),
            _('Site Update Success'),
            _('Site Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'site-general':
                        $this->siteGeneralPost();
                        break;
                    case 'site-host':
                        $this->siteHostPost();
                        break;
                    case 'site-user':
                        $this->siteUserPost();
                        break;
                    case 'site-group':
                        $this->siteGroupPost();
                        break;
                    case 'site-usergroup':
                        $this->siteUserGroupPost();
                        break;
                    case 'site-grantrole':
                        $this->siteGrantRolePost();
                        break;
                    case 'site-grantusergroup':
                        $this->siteGrantUserGroupPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Site update failed!'));
                }
                $this->applyPendingCatchAll();
            }
        );
    }
    /**
     * Gets the host list.
     *
     * @return void
     */
    public function getHostsList()
    {
        return $this->assocItemsList(
            'host',
            'sitehostmember',
            'siteHostMembers',
            '`hosts`.`hostID`',
            '`siteHostMembers`.`shmHostID`',
            '`siteHostMembers`.`shmSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            $this->assocCount('hosts')
        );
    }
    /**
     * Gets the user list.
     *
     * @return void
     */
    public function getUsersList()
    {
        return $this->assocItemsList(
            'user',
            'siteusermember',
            'siteUserMembers',
            '`users`.`uID`',
            '`siteUserMembers`.`sumUserID`',
            '`siteUserMembers`.`sumSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            $this->assocCount('users')
        );
    }
    /**
     * Gets the group list.
     *
     * @return void
     */
    public function getGroupsList()
    {
        return $this->assocItemsList(
            'group',
            'sitegroupmember',
            'siteGroupMembers',
            '`groups`.`groupID`',
            '`siteGroupMembers`.`sgmGroupID`',
            '`siteGroupMembers`.`sgmSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            $this->assocCount('groups')
        );
    }
    /**
     * Gets the user group list.
     *
     * @return void
     */
    public function getUserGroupsList()
    {
        return $this->assocItemsList(
            'usergroup',
            'siteusergroupmember',
            'siteUserGroupMembers',
            '`userGroups`.`ugID`',
            '`siteUserGroupMembers`.`sugmUserGroupID`',
            '`siteUserGroupMembers`.`sugmSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Gets the list of roles this site is granted to.
     *
     * Its own endpoint rather than a flag on getRolesList, because the
     * `association` column is what the tab ticks and it has to come from
     * the GRANT table -- reusing the membership list here would tick boxes
     * from the wrong relation.
     *
     * @return void
     */
    public function getGrantRolesList()
    {
        return $this->assocItemsList(
            'role',
            'siterolegrant',
            'siteRoleGrants',
            '`roles`.`rID`',
            '`siteRoleGrants`.`srgRoleID`',
            '`siteRoleGrants`.`srgSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Gets the list of user groups this site is granted to.
     *
     * Separate from getUserGroupsList() for the same reason, and the pair
     * is the one place the two senses are most likely to be confused: same
     * node, same names, different relation.
     *
     * @return void
     */
    public function getGrantUserGroupsList()
    {
        return $this->assocItemsList(
            'usergroup',
            'siteusergroupgrant',
            'siteUserGroupGrants',
            '`userGroups`.`ugID`',
            '`siteUserGroupGrants`.`suggGroupID`',
            '`siteUserGroupGrants`.`suggSiteID`',
            [
                [
                    'db' => 'siteAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
}
