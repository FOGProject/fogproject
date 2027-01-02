<?php
/**
 * Group management page
 *
 * PHP version 7.4+
 *
 * The group represented to the GUI
 *
 * @category GroupManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Router\RouteProblem;
use FOG\TaskHandling\TaskConflicts;
use FOG\Assign\SoftwareGrid;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGPage;
use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Exception\MulticastSplitRequired;
use FOG\Items\Group;
use FOG\Items\GroupPowerManagement;
use FOG\Items\HostDiskHealth;
use FOG\Items\MulticastSession;
use FOG\Items\ScheduledTask;
use FOG\Items\Setting;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\GroupManager;
use FOG\Managers\HostDiskHealthManager;
use FOG\Managers\ImageManager;
use FOG\Managers\PowerManagementManager;
use FOG\Net\Ping;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\FOGCron;
use FOG\Util\PeerExportOrigin;
use FOG\Util\SharedHostValues;
use FOG\Util\WimEdition;
use FOG\Util\WimReadiness;

/**
 * Group management page
 *
 * The group represented to the GUI
 *
 * @category GroupManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class GroupManagement extends FOGPage
{
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'group';
    /**
     * The task form modal, built by groupTasks() and printed by edit()
     * after the tabs, outside every tab pane.
     *
     * @var string
     */
    private $_taskModal = '';
    /**
     * Whether this request tasks a set of groups ticked on the list, rather
     * than the group of the page. See _checkAccessAndReplaceObj().
     *
     * @var bool
     */
    private $_deploySet = false;
    /**
     * Initializes the group page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Group Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Name'),
            _('Members'),
            // What the group grants, so a plain label group reads as one and
            // a group that pushes snapins at every host in it reads as
            // heavy. ADR 0038 Decision 16a requirement 5; the column is
            // built in the group arm of Route::_gridColumns().
            _('Grants')
        ];
        $this->attributes = [
            [],
            [],
            []
        ];
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $group = filter_input(INPUT_POST, 'group');
        $description = filter_input(INPUT_POST, 'description');
        $order = filter_input(INPUT_POST, 'order');

        $labelClass = 'col-sm-3 col-form-label';

        // The fields to display
        $fields = [
            self::makeLabel(
                $labelClass,
                'group',
                _('Group Name')
            ) => self::makeInput(
                'form-control groupname-input',
                'group',
                _('Group Name'),
                'text',
                'group',
                $group,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Group Description')
            ) => self::makeTextarea(
                'form-control groupdescription-input',
                'description',
                _('Group Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'order',
                _('Group Order')
            ) => self::makeInput(
                'form-control grouporder-input',
                'order',
                '0',
                'number',
                'order',
                $order,
                false,
                false,
                -1,
                -1,
                'min="0" step="1"'
            ) . '<p class="form-text">'
            . _(
                'Lowest first. When a host is in more than one group, this '
                . 'decides which group is applied first -- groups sharing a '
                . 'number fall back to name order. It only matters where two '
                . 'groups disagree, such as granting different default '
                . 'printers.'
            )
            . '</p>',
            // No kernel, kernel arguments, init or primary disk. Nothing
            // reads the group's copies at boot, and since ADR 0038 decision
            // 10 nothing pushes them to the members either. Set them per
            // host, or on many hosts with Edit selected hosts.
            // The groups columns and their API fields stay.
        ];

        return self::fastmerge($fields, self::siteAddField($labelClass));
    }
    /**
     * Create a new group.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'group',
            _('Create New Group'),
            'GROUP_ADD_FIELDS',
            'Group'
        );
    }
    /**
     * Create a new group.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'group',
            'GROUP_ADD_FIELDS',
            'Group'
        );
    }
    /**
     * When submitted to add post this is what's run
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Group',
            'GROUP_ADD',
            _('Group added!'),
            _('Group Create Success'),
            _('Group Create Fail'),
            function (&$serverFault) {
                $group = trim(
                    (string)filter_input(INPUT_POST, 'group')
                );
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $order = max(
                    0,
                    (int)filter_input(INPUT_POST, 'order')
                );
                $exists = (new GroupManager())
                    ->exists($group);
                if ($exists) {
                    throw new \Exception(
                        _('A group already exists with this name!')
                    );
                }
                // Before the insert, so a refused post creates nothing.
                $this->assertPostedSiteAllowed('group');
                $Group = (new Group())
                    ->set('name', $group)
                    ->set('description', $description)
                    ->set('order', $order);
                $this->saveNewWithSite('group', $Group, _('Add group failed!'));
                return $Group;
            }
        );
    }
    /**
     * The printer this group grants as the default, or 0 for none.
     *
     * ADR 0038: one row on the group answers this. It replaces a per-member
     * COUNT(DISTINCT)/MIN sweep over printerAssoc that could only report
     * "they all agree on X" or "(varies)", because the group had no default
     * of its own to report.
     *
     * @return int the printer id, or 0
     */
    private function _groupDefaultPrinter()
    {
        $ids = Route::getIds(
            'groupprinterassociation',
            [
                'groupID' => $this->obj->get('id'),
                'isDefault' => 1
            ],
            'printerID'
        );
        return count((array)$ids) > 0 ? (int)reset($ids) : 0;
    }
    /**
     * Displays the group general tab.
     *
     * @return void
     */
    public function groupGeneral()
    {
        $group = (
            filter_input(INPUT_POST, 'group') ?:
            ($this->obj->get('name') ?: '')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            ($this->obj->get('description') ?: '')
        );
        // Not the ?: idiom the fields above use: an order of 0 is a real
        // value and the default one, so ?: would discard it and redisplay
        // the field as empty on every load.
        $order = filter_input(INPUT_POST, 'order');
        if ($order === null || $order === false || $order === '') {
            $order = (int)$this->obj->get('order');
        }
        // Same handling as the order: 0 means "not set" and must show as 0.
        $expected = filter_input(INPUT_POST, 'expectedHosts');
        if ($expected === null || $expected === false || $expected === '') {
            $expected = (int)$this->obj->get('expectedHosts');
        }
        // The automatic slow host split (#2466). The form shows the saved
        // value; groupGeneralPost() stores 0 or 1.
        $autoSpeedSplit = $this->obj->get('autoSpeedSplit') ? 'checked' : '';

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'group',
                _('Group Name')
            ) => self::makeInput(
                'form-control groupname-input',
                'group',
                _('Group Name'),
                'text',
                'group',
                $group,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Group Description')
            ) => self::makeTextarea(
                'form-control groupdescription-input',
                'description',
                _('Group Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'order',
                _('Group Order')
            ) => self::makeInput(
                'form-control grouporder-input',
                'order',
                '0',
                'number',
                'order',
                $order,
                false,
                false,
                -1,
                -1,
                'min="0" step="1"' . self::fogField('order')
            ) . '<p class="form-text">'
            . _(
                'Lowest first. When a host is in more than one group, this '
                . 'decides which group is applied first -- groups sharing a '
                . 'number fall back to name order. It only matters where two '
                . 'groups disagree, such as granting different default '
                . 'printers.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'expectedHosts',
                _('Expected Hosts')
            ) => self::makeInput(
                'form-control groupexpectedhosts-input',
                'expectedHosts',
                '0',
                'number',
                'expectedHosts',
                $expected,
                false,
                false,
                -1,
                -1,
                'min="0" step="1"' . self::fogField('expectedHosts')
            ) . '<p class="form-text">'
            . _(
                'How many hosts this group should hold, such as the seats in '
                . 'a classroom. Groups Overview compares the member count '
                . 'against it. 0 means not set.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'autoSpeedSplit',
                _('Split slow hosts automatically')
            ) => self::makeInput(
                'groupautospeedsplit-input',
                'autoSpeedSplit',
                '',
                'checkbox',
                'autoSpeedSplit',
                '',
                false,
                false,
                -1,
                -1,
                $autoSpeedSplit . self::fogField('autoSpeedSplit')
            ) . '<p class="form-text">'
            . _(
                'On a multicast deploy of this group, slow hosts get their '
                . 'own session without asking. See the multicast docs for '
                . 'what counts as slow.'
            )
            . '</p>',
        ];

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= '<div class="btn-group float-start">';
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger'
        );
        // The reset posts to clearAES, which needs host.edit whatever the
        // page (#2627); without it the button only leads to a 403.
        if (Authorization::can('host.edit')) {
            $buttons .= self::makeButton(
                'reset-encryption-data',
                _('Reset Encryption Data'),
                'btn btn-warning'
            );
        }
        $buttons .= '</div>';

        self::$HookManager->processEvent(
            'GROUP_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Group' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $modalresetBtn = self::makeButton(
            'resetencryptionConfirm',
            _('Confirm'),
            'btn btn-outline-secondary float-end',
            ' method="post" action="../management/index.php?sub=clearAES" '
        );
        $modalresetBtn .= self::makeButton(
            'resetencryptionCancel',
            _('Cancel'),
            'btn btn-outline-secondary float-start'
        );
        $modalreset = self::makeModal(
            'resetencryptionmodal',
            _('Reset Encryption Data'),
            _(
                'Resetting encryption data should only be done '
                . 'if you re-installed the FOG Client or are using Debugger'
            ),
            $modalresetBtn,
            '',
            'warning'
        );
        $alert = '';
        $this->renderGeneralForm(
            'group',
            $alert . $rendered,
            $buttons . $modalreset
        );
    }
    /**
     * Group general post element
     *
     * @return void
     */
    public function groupGeneralPost()
    {
        self::checkAuthAndCSRF();
        $group = trim(
            (string)filter_input(INPUT_POST, 'group')
        );
        $desc = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        // Clamped rather than validated: the field is a number input with
        // min=0, so a negative or non-numeric value here is a hand-built
        // POST, and there is no order it could mean other than the default.
        $order = max(
            0,
            (int)filter_input(INPUT_POST, 'order')
        );
        // Clamped the same way as the order, and for the same reason.
        $expected = max(
            0,
            (int)filter_input(INPUT_POST, 'expectedHosts')
        );
        // A checkbox posts only when ticked, so presence is the value.
        $autoSpeedSplit = filter_has_var(INPUT_POST, 'autoSpeedSplit') ? 1 : 0;
        if ($group != $this->obj->get('name')) {
            if ($this->obj->getManager()->exists($group)) {
                throw new \Exception(_('Please use another group name'));
            }
        }
        // Only the group's OWN fields. Everything this used to push onto the
        // member hosts -- kernel, args, primary disk, init, both exit types
        // and the product key -- is now set from the Hosts list's Edit
        // selected hosts (ADR 0038 decision 10), where "leave this host
        // alone" is a state the form can express and this one never could.
        $this->obj
            ->set('name', $group)
            ->set('description', $desc)
            ->set('order', $order)
            ->set('expectedHosts', $expected)
            ->set('autoSpeedSplit', $autoSpeedSplit);
    }
    /**
     * Group hosts display.
     *
     * @return void
     */
    public function groupHosts()
    {
        $this->renderAssocTab(
            'group-host',
            _('Group Host Associations'),
            _('Host Name'),
            'host'
        );

        // GH-1938: edit the members from here. It opens the host list's own
        // mass edit, with the group resolved to its members on the server,
        // so a big group is never cut to one grid page. It writes values
        // onto today's members once; the group itself keeps nothing.
        // Same permission the endpoint itself demands.
        if (!Authorization::can(
            Authorization::resolvePagePermission('host', 'massedit', true)
        )) {
            return;
        }
        $mass = HostManagement::massEditActions();
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Mass Edit Member Hosts');
        echo '</h4>';
        echo '<p class="form-text">';
        echo _('Change settings on every host in this group in one step. '
            . 'This writes onto the hosts that are members now. A host '
            . 'added to the group later does not get these values.');
        echo '</p>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeButton(
            'group-massedit-open',
            _('Mass edit'),
            'btn btn-primary float-end'
        );
        echo '</div>';
        echo '</div>';
        echo $mass['modal'];
    }
    /**
     * Update the group hosts.
     *
     * @return void
     */
    public function groupHostPost()
    {
        $this->assocPost('addHost', 'removeHost');
    }
    /**
     * Group printers display.
     *
     * @return void
     */
    public function groupPrinters()
    {
        // Printer Associations. Trailing 'printer' opts this tab into the
        // "Create New Printer" button and modal (see renderAssocCreate). The
        // created printer is granted through this tab's own update URL, i.e.
        // Group::addPrinter(), which writes one row on the GROUP.
        $this->renderAssocTab(
            'group-printer',
            _('Group Printer Assignment'),
            _('Printer Name'),
            'printer',
            'btn btn-primary float-end',
            _(
                'A printer granted here reaches every host in this group, '
                . 'including hosts added later. Removing a host from the '
                . 'group takes the printer away again. A printer the host '
                . 'was given directly is unaffected either way.'
            ),
            'printer'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'group-printer',
                $this->obj->get('id')
            )
            . '" ';

        // DEFAULT Printer
        $buttons = self::makeButton(
            'group-printer-default-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Group Default Printer');
        echo '</h4>';
        echo '<p class="form-text">';
        echo _('The default printer for hosts in this group. A host that '
            . 'has its own default keeps it.');
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<span id="printerselector"></span>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Group Printer Post.
     *
     * @return void
     */
    public function groupPrinterPost()
    {
        $this->assocPost('addPrinter', 'removePrinter');
        if (isset($_POST['confirmdefault'])) {
            $default = filter_input(INPUT_POST, 'default');
            $this->obj->addPrinter([$default]);
            $this->obj->updateDefault($default);
        }
    }
    /**
     * The certificates of this group (#4440).
     *
     * @return void
     */
    public function groupCertificates()
    {
        $this->renderCertificateTab(
            'group-certificate',
            _('Group Client Certificate Assignment'),
            _(
                'Each member of this group gets the certificates granted here, '
                . 'also a host that joins later.'
            )
        );
    }
    /**
     * Certificates tab post.
     *
     * @return void
     */
    public function groupCertificatePost()
    {
        $this->assocPost('addCertificate', 'removeCertificate');
    }
    /**
     * The certificates list, flagged with the ones granted to this group.
     *
     * @return void
     */
    public function getCertificatesList()
    {
        $this->certificateItemsList(
            'groupcertificateassociation',
            'groupCertificateAssoc',
            'gcaCertificateID',
            'gcaGroupID',
            'groupAssoc'
        );
    }
    /**
     * Group snapins.
     *
     * @return void
     */
    public function groupSnapins()
    {
        // Trailing 'snapin' opts this tab into the "Create New Snapin" button
        // and modal (see renderAssocCreate). Association runs through
        // Group::addSnapin(), which writes one row on the GROUP.
        $this->renderAssocTab(
            'group-snapin',
            _('Group Snapin Assignment'),
            _('Snapin Name'),
            'snapin',
            'btn btn-primary float-end',
            _(
                'A snapin granted here reaches every host in this group, '
                . 'including hosts added later. Granting a snapin does not '
                . 'run it; deploy it from the Tasks tab when you want it to '
                . 'run.'
            ),
            'snapin'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'group-snapin',
                $this->obj->get('id')
            )
            . '" ';

        $orderButton = self::makeButton(
            'group-snapin-order-save',
            _('Save order'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Snapin Run Order');
        echo '</h4>';
        echo '<p class="form-text">';
        echo _(
            'The order this group\'s snapins run in. A host runs its own '
            . 'snapins first, then the ones granted here, in this order. '
            . 'Order only changes execution when "Abort snapin sequence on '
            . 'failure" is enabled for the task.'
        );
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<ol id="group-snapin-order-list" class="list-group"></ol>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $orderButton;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Group snapin post
     *
     * @return void
     */
    public function groupSnapinPost()
    {
        $this->assocPost('addSnapin', 'removeSnapin', 'setSnapinOrder');
    }
    /**
     * Group software.
     *
     * Mirrors groupSnapins(): association runs through
     * Group::addSoftware()/removeSoftware(), which writes one row on the
     * GROUP.
     *
     * @return void
     */
    public function groupSoftware()
    {
        // One card, one grid: the software this group grants, in run order.
        // getSoftwareGrid() fills it.
        $this->renderSoftwareGrid(
            'group-software',
            'group',
            _(
                'Software granted here applies to every host in this '
                . 'group, including hosts added later. The order this '
                . 'group\'s software is applied in: a host applies its own '
                . 'software first, then the software granted here, in this '
                . 'order. An action set here applies to this group\'s hosts '
                . 'unless the host sets its own or an earlier group sets '
                . 'one.'
            )
        );
    }
    /**
     * Group software post
     *
     * @return void
     */
    public function groupSoftwarePost()
    {
        $this->assocPost('addSoftware', 'removeSoftware', 'setSoftwareOrder', 'softwareorder');
        // The order and the per-item states post together (one request), so
        // the states are applied here after assocPost()'s order branch.
        $states = filter_input(
            INPUT_POST,
            'softwarestate',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        if (is_array($states) && count($states) > 0) {
            $this->obj->setSoftwareStates($states);
        }
    }
    /**
     * Group bundles (#2707).
     *
     * Mirrors groupSnapins(): the bundles this group grants, with a run
     * order. Association runs through Group::addBundles()/removeBundles(),
     * which write one row on the GROUP and scope-check a new bundle.
     *
     * @return void
     */
    public function groupBundles()
    {
        // Trailing 'bundle' opts this tab into the "Create New Bundle" button
        // and modal (see renderAssocCreate), shown with bundle.create.
        $this->renderAssocTab(
            'group-bundle',
            _('Group Bundle Assignment'),
            _('Bundle Name'),
            'bundle',
            'btn btn-primary float-end',
            _(
                'A bundle granted here reaches every host in this group, '
                . 'including hosts added later. Its software, snapins and '
                . 'printers apply to each host after the host\'s own.'
            ) . ' ' . \Initiator::e(self::certificateBundleNote()),
            'bundle'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'group-bundle',
                $this->obj->get('id')
            )
            . '" ';

        $orderButton = self::makeButton(
            'group-bundle-order-save',
            _('Save order'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Bundle Order');
        echo '</h4>';
        echo '<p class="form-text">';
        echo _(
            'The order this group\'s bundles apply in. A host applies its '
            . 'own bundles first, then the ones granted here, in this order.'
        );
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<ol id="group-bundle-order-list" class="list-group"></ol>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $orderButton;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Group bundle post
     *
     * A new bundle goes through Group::addBundles() (scope-checked). The
     * order only renumbers grants the group already holds.
     *
     * @return void
     */
    public function groupBundlePost()
    {
        $this->assocPost(
            'addBundles',
            'removeBundles',
            'setBundleOrder',
            'bundleorder'
        );
    }
    /**
     * Display's the group service stuff
     *
     * @return void
     */
    public function groupModules()
    {
        // Association Area
        $this->renderAssocTab(
            'group-module',
            _('Group Module Associations'),
            _('Module Name'),
            'module',
            'btn btn-primary float-end',
            _('Disabled items are not displayed. Legacy items are removed.')
            . '<br/>'
            . _(
                'A module granted here is on for every host in this group, '
                . 'including hosts added later -- unless the host itself '
                . 'says otherwise. A host set to Off on its own Modules tab '
                . 'stays off, and no grant can override that.'
            )
        );
    }
    /**
     * Group Service post.
     *
     * @return void
     */
    public function groupModulePost()
    {
        // Grants only. The display-manager, auto-logout and enforce-hostname
        // pushes that used to live here are set from the Hosts list's Edit
        // selected hosts (ADR 0038 decision 10) as `resolution`, `autologout`
        // and `enforce`.
        $this->assocPost('addModule', 'removeModule');
    }
    /**
     * Display the group Power Management grants.
     *
     * ADR 0038: this tab GRANTS a schedule, it does not copy one.
     *
     * It used to write one `powerManagement` row per host that happened to be
     * a member at the moment you pressed the button, and record nothing about
     * where those rows came from. A host added afterward got no schedule, a
     * host removed kept one forever, and "Delete All" reached only the current
     * membership. The tab's own text said "to all hosts in this group", which
     * was true for one instant and wrong from the next membership change on.
     *
     * The grid lists the GROUP'S OWN grants -- not a summary of what its
     * members hold. What a given machine actually runs is its own schedules
     * unioned with the grants of every group it is in, resolved at read time
     * by Assign\Resolver::resolvePowerManagement(). The host's own Power
     * Management tab remains the answer to "what is THIS machine scheduled to
     * do".
     *
     * IMMEDIATE ACTIONS ARE STILL A FAN-OUT, and that is correct rather than
     * an omission. An immediate shutdown, reboot or wake acts on the
     * membership at the moment you start it, which is what a task should do; a
     * GRANT of "shut down immediately" would fire again for every host that
     * joined the group later. There is no `gpmOndemand` column for that
     * reason.
     *
     * @return void
     */
    public function groupPowermanagement()
    {
        $this->headerData = [
            _('Cron Schedule'),
            _('Action')
        ];
        $this->attributes = [
            [],
            []
        ];
        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'group-powermanagement',
                $this->obj->get('id')
            )
            . '" ';
        $buttons = self::makeButton(
            'pm-delete',
            _('Delete selected'),
            'btn btn-danger float-start',
            $props
        );
        $splitButtons = self::makeSplitButton(
            'scheduleBtn',
            _('Create New Scheduled'),
            [
                [
                    'id' => 'ondemandBtn',
                    'text' => _('Create New Immediate')
                ]
            ],
            'right',
            'primary'
        );
        $ondemandModalBtns = self::makeButton(
            'ondemandCancelBtn',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $ondemandModalBtns .= self::makeButton(
            'ondemandCreateBtn',
            _('Create'),
            'btn btn-outline-secondary float-end',
            $props
        );
        $scheduleModalBtns = self::makeButton(
            'scheduleCancelBtn',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $scheduleModalBtns .= self::makeButton(
            'scheduleCreateBtn',
            _('Create'),
            'btn btn-outline-secondary float-end',
            $props
        );
        // The legacy sweep. Kept, and deliberately NOT relabeled as a way to
        // clear the grants above: it does the opposite thing. Grants live on
        // the group and are removed with "Delete selected"; this reaches into
        // the member hosts and deletes the rows THEY hold, which on an
        // upgraded server is where every schedule this tab ever created ended
        // up. Without it there is no way to undo a pre-1.6 fan-out short of
        // opening each host in turn.
        $modaldeleteBtns = self::makeButton(
            'deletepowermanagementConfirm',
            _('Confirm'),
            'btn btn-outline-secondary float-end',
            $props
        );
        $modaldeleteBtns .= self::makeButton(
            'deletepowermanagementCancel',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $sweepButton = self::makeButton(
            'powermanagement-delete',
            _('Clear schedules from member hosts'),
            'btn btn-outline-danger float-start'
        );
        echo '<!-- Power Management -->';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Power Management Grants');
        echo '</h4>';
        echo '<p class="form-text">';
        echo _(
            'Every host in this group runs these schedules, including hosts '
            . 'added later. Nothing is written onto a host; a host keeps its '
            . 'own schedules as well.'
        );
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(
            12,
            'group-powermanagement-table',
            $buttons . $splitButtons
        );
        echo '</div>';
        echo '<div class="card-footer">';
        echo $sweepButton;
        echo self::makeModal(
            'ondemandModal',
            _('Create Immediate Power task'),
            '<p class="form-text">'
            . _(
                'This acts on the hosts that are in the group right now. It '
                . 'is a task, not a grant: a host added afterward is not '
                . 'affected.'
            )
            . '</p>'
            . $this->newPMDisplay(true),
            $ondemandModalBtns,
            '',
            'info'
        );
        echo self::makeModal(
            'scheduleModal',
            _('Create Scheduled Power grant'),
            $this->newPMDisplay(false),
            $scheduleModalBtns,
            '',
            'primary'
        );
        echo self::makeModal(
            'deletepowermanagementmodal',
            _('Clear schedules from member hosts'),
            _(
                'This deletes the power management schedules held by the '
                . 'hosts that are in this group right now. It does NOT touch '
                . 'this group\'s grants, and it also removes schedules those '
                . 'hosts were given individually.'
            ),
            $modaldeleteBtns,
            '',
            'warning'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Gets this group's power management grants for the grid.
     *
     * Route::listem() rather than a REST route: `grouppowermanagement` is
     * deliberately NOT in Route::$validClasses, exactly as
     * `groupsnapinassociation` and `groupmoduleassociation` are not. listem()
     * validates nothing itself -- that list gates the HTTP API surface -- so
     * a page can drive its own grid off a table without the grant becoming a
     * new public endpoint and a new permission to grant.
     *
     * @return void
     */
    public function getGrouppowermanagementList()
    {
        Route::listem(
            'grouppowermanagement',
            ['groupID' => $this->obj->get('id')]
        );
        echo Route::getData();
        exit;
    }
    /**
     * Modify the power management stuff.
     *
     * @return void
     */
    public function groupPowermanagementPost()
    {
        self::checkAuthAndCSRF();
        $groupID = (int)$this->obj->get('id');
        if (isset($_POST['pmadd']) || isset($_POST['pmaddod'])) {
            $onDemand = (int)isset($_POST['pmaddod']);
            $min = trim((string)filter_input(INPUT_POST, 'scheduleCronMin'));
            $hour = trim((string)filter_input(INPUT_POST, 'scheduleCronHour'));
            $dom = trim((string)filter_input(INPUT_POST, 'scheduleCronDOM'));
            $month = trim((string)filter_input(INPUT_POST, 'scheduleCronMonth'));
            $dow = trim((string)filter_input(INPUT_POST, 'scheduleCronDOW'));
            $action = filter_input(INPUT_POST, 'action');
            if (!$action) {
                throw new \Exception(_('You must select an action to perform'));
            }
            if ($onDemand) {
                // STILL A FAN-OUT, and correctly so -- an immediate action is
                // a task against the membership at this instant. Wake is the
                // one the server performs itself, because a sleeping machine
                // cannot ask for anything.
                //
                // Only the members the user can reach (#2384).
                $hostIDs = $this->obj->targetHostIDs();
                if ('wol' === $action) {
                    $this->obj->wakeOnLAN($hostIDs);
                    return;
                }
                $items = [];
                foreach ($hostIDs as $hostID) {
                    $items[] = [
                        $hostID,
                        $min,
                        $hour,
                        $dom,
                        $month,
                        $dow,
                        1,
                        $action
                    ];
                }
                if (count($items) > 0) {
                    (new PowerManagementManager())
                        ->insertBatch(
                            [
                                'hostID',
                                'min',
                                'hour',
                                'dom',
                                'month',
                                'dow',
                                'onDemand',
                                'action'
                            ],
                            $items
                        );
                }
                return;
            }
            // The schedule runs later on every member, with no user, so a
            // user whose sites do not hold every member cannot add one
            // (#2384). Before the write.
            $this->obj->assertNoMembersOutsideScope(
                _(
                    'This group has hosts outside your sites. A power '
                    . 'schedule runs on every member, so you cannot add one '
                    . 'to this group. Ask an administrator.'
                )
            );
            // ONE ROW, ABOUT THE GROUP. Not one per member.
            $min = FOGCron::_sanitizeCronField($min);
            $hour = FOGCron::_sanitizeCronField($hour);
            $dom = FOGCron::_sanitizeCronField($dom);
            $month = FOGCron::_sanitizeCronField($month);
            $dow = FOGCron::_sanitizeCronField($dow);
            FOGCron::validate($min, $hour, $dom, $month, $dow);
            (new GroupPowerManagement())
                ->set('groupID', $groupID)
                ->set('min', $min)
                ->set('hour', $hour)
                ->set('dom', $dom)
                ->set('month', $month)
                ->set('dow', $dow)
                ->set('action', $action)
                ->save();
        }
        if (isset($_POST['pmremove'])) {
            $flags = ['flags' => FILTER_REQUIRE_ARRAY];
            $grantIDs = filter_input_array(
                INPUT_POST,
                ['remgrants' => $flags]
            );
            $grantIDs = (array)($grantIDs['remgrants'] ?? []);
            // Scoped to THIS group as well as to the ids. The ids arrive from
            // the browser, and a grant id is not a secret -- without the
            // groupID clause a crafted post would revoke another group's
            // schedule.
            Route::deletemass(
                'grouppowermanagement',
                [
                    'id' => $grantIDs,
                    'groupID' => $groupID
                ]
            );
        }
        if (isset($_POST['pmdelete'])) {
            // The legacy sweep -- member hosts' own rows, not this group's
            // grants. See groupPowermanagement().
            //
            // Only the members the user can reach (#2384). With none there is
            // nothing to delete.
            $hostIDs = $this->obj->targetHostIDs();
            if (count($hostIDs) > 0) {
                Route::deletemass(
                    'powermanagement',
                    ['hostID' => $hostIDs]
                );
            }
        }
    }
    /**
     * How many groups the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_GROUP_ROWS = 200;
    /**
     * Groups -> Overview (#2379): the groups on the left, one group's
     * summary on the right.
     *
     * The page needs group.view, as List All Groups does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with group N selected; FOGPageManager has already checked that N is in
     * the user's scope (Authorization::requirePageObjectScope()).
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Groups Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // The shell is shared with the other Overview pages; the selected
        // group's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'groups',
                'node' => 'group',
                'listSub' => 'getOverviewGroups',
                'itemsKey' => 'groups',
                'badgeKey' => 'members',
                'selected' => $selected,
                'listTitle' => _('Groups'),
                'searchLabel' => _('Search groups'),
                'emptyText' => _('Select a group to see its summary.'),
                'i18n' => [
                    'noItems' => _('No group matches.'),
                    'more' => _('Showing the first %d groups. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this group.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every group
        // switch. The task form modal that Deploy and Multi-Cast open.
        echo $this->_groupTaskModal();
        echo self::overviewListModal(['host'], _('No hosts in this group.'));
    }
    /**
     * One group's summary, as an HTML fragment for the Overview page.
     *
     * The same markup the group edit page's Overview tab used to show, so
     * the numbers come from the same getOverview() endpoint.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=group&sub=edit&id=' . (int)$this->obj->get('id') . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        $this->groupOverview();
    }
    /**
     * The group list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewGroups()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewGroups(
                    Authorization::scopedObjectWhere('group', '`groups`.`groupID`'),
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                )
            )
        );
    }
    /**
     * The groups the user can see, filtered by name.
     *
     * Bounded by the user's group scope, as the group list is. One query:
     * the member count is a correlated COUNT, not a Group object per row.
     *
     * @param string|null $where     The group scope fragment, or null for none.
     * @param string      $search    Text the name must contain; '' for all.
     * @param string|null $hostWhere The host scope fragment, or null for
     *                               none. The member count counts only the
     *                               members it reaches, as the pane does.
     *
     * @return array ['groups' => [id, name, members], 'more' => bool]
     */
    public static function overviewGroups($where, $search, $hostWhere = null)
    {
        // Only members whose host exists, as the pane's Members tile counts:
        // groupMembers has no foreign key, so a deleted host can leave a row.
        $memberScope = ' AND `groupMembers`.`gmHostID` IN '
            . '(SELECT `hosts`.`hostID` FROM `hosts`'
            . (null === $hostWhere ? '' : ' WHERE (' . $hostWhere . ')')
            . ')';
        $sql = 'SELECT `groups`.`groupID` AS `id`, `groups`.`groupName` AS `name`, '
            . '(SELECT COUNT(*) FROM `groupMembers` '
            . 'WHERE `groupMembers`.`gmGroupID` = `groups`.`groupID`'
            . $memberScope . ') AS `members` '
            . 'FROM `groups` WHERE 1=1';
        $binds = [];
        if (null !== $where) {
            $sql .= ' AND (' . $where . ')';
        }
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `groups`.`groupName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `groups`.`groupName` ASC LIMIT '
            . (self::OVERVIEW_GROUP_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_GROUP_ROWS) as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'members' => (int)$row['members']
            ];
        }
        return [
            'groups' => $out,
            'more' => count($rows) > self::OVERVIEW_GROUP_ROWS
        ];
    }
    /**
     * Displays one group's summary, the right pane of Groups -> Overview.
     *
     * A classroom dashboard (#2253): stat tiles, a details card, an action
     * bar, a hosts table, the recent tasks and the agent versions. The
     * markup ships with empty placeholders. overviewPane() returns it, and
     * fog.group.overview.js fills it from getOverview() every 10 seconds.
     * It was the group edit page's Overview tab until #2379.
     *
     * @return void
     */
    public function groupOverview()
    {
        $groupID = (int)$this->obj->get('id');
        // The hosts a group action reaches: the members in the user's sites
        // (#2384). Read once; the buttons and confirmations use it.
        $targetCount = count($this->obj->targetHostIDs());
        // Text for the script, so it is translated here and not in JS. The
        // %d is replaced by the count. The wording has no plural form.
        $i18n = [
            'missing' => _('%d missing'),
            'over' => _('%d over'),
            'mixed' => _('Mixed images (%d)'),
            // The site badge (#2400). Two whole phrases. Only the first
            // takes a count, and it shows only for two sites or more.
            'sites' => _('Hosts in %d sites'),
            'outsideSites' => _('This group has hosts outside your sites'),
            'none' => _('None'),
            'notSet' => _('Not set'),
            'queued' => _('Queued'),
            'running' => _('Running'),
            'noDeploys' => _('No finished tasks yet.'),
            'restartConfirm' => _('Restart all %d hosts in this group?'),
            'shutdownConfirm' => _('Shut down all %d hosts in this group?'),
            // The DataTables search and empty-table text come from the
            // global language setup, so only this page's own words are here.
            'noHosts' => _('No hosts in this group.'),
            // The Agent Versions card, the same words as Hosts -> Overview.
            'onTarget' => _('%1$d of %2$d agents on %3$s'),
            'noAgents' => _('No agent has reported a version yet.'),
            'unknownVersion' => _('unknown')
        ];
        // data-group-id: the page polls only while this group's pane is
        // on screen (fog.group.overview.js).
        // data-action-count: the hosts Restart all and Shutdown all reach,
        // the members in the user's sites (#2384), the same hosts the tiles
        // count. The confirmation states it.
        echo '<div id="group-overview-card" data-group-id="' . $groupID
            . '" data-action-count="' . $targetCount
            . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n))
            . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        // Cards, not small-box -- see renderStatTiles().
        echo self::renderStatTiles(
            [
                [
                    'id' => 'group-overview-tile-members',
                    'value' => '—',
                    'label' => _('Members')
                ],
                [
                    'id' => 'group-overview-tile-online',
                    'value' => '—',
                    'label' => _('Online')
                ],
                [
                    'id' => 'group-overview-tile-offline',
                    'value' => '—',
                    'label' => _('Offline')
                ],
                [
                    'id' => 'group-overview-tile-tasks',
                    'value' => '—',
                    'label' => _('Active Tasks')
                ],
                [
                    'id' => 'group-overview-tile-disk',
                    'value' => '—',
                    'label' => _('Disk issues')
                ]
            ],
            3
        );
        // The script shows this when lookup is off. The sentence is the one
        // the first Overview shipped with.
        echo '<p id="group-overview-ping-off" class="form-text d-none">';
        echo _(
            'Host lookup is off (FOG_HOST_LOOKUP), so online state is unknown.'
        );
        echo '</p>';
        // 2. Details.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Group Details') . '</h4>';
        // The site badge (#2400). Hidden until the poll says to show it.
        echo ' <span id="group-overview-sites" '
            . 'class="badge ms-2 d-none"></span>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div class="row">';
        echo '<div class="col-md-6">';
        echo '<dl class="row mb-0">';
        echo '<dt class="col-sm-4">' . _('Image') . '</dt>';
        echo '<dd class="col-sm-8" id="group-overview-image"></dd>';
        echo '<dt class="col-sm-4">' . _('Expected Hosts') . '</dt>';
        echo '<dd class="col-sm-8">';
        echo '<span id="group-overview-expected"></span> ';
        echo '<span id="group-overview-gap" class="badge"></span>';
        echo '</dd>';
        echo '</dl>';
        echo '</div>';
        echo '<div class="col-md-6">';
        echo '<dl class="row mb-0">';
        echo '<dt class="col-sm-4">' . _('Registration Profiles') . '</dt>';
        echo '<dd class="col-sm-8" id="group-overview-profiles"></dd>';
        echo '</dl>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // 3. Action bar. A flex row, so floats do nothing: Shutdown (the
        // destructive one) comes first and sits on the left, and the quick
        // tasks are pushed to the right edge with ms-auto.
        $quick = '';
        // The confirmation counts the hosts the task will reach, not every
        // member (#2384).
        if ($targetCount > 0) {
            // Deploy and Multi-Cast carry data-open-form: they open the task
            // form that asks for the image (#2213), in the modal that
            // overview() prints, through $.openGroupTaskForm(). Wake Up and
            // Inventory confirm and post at once. One call, so the pane
            // holds one confirmation modal. Same confirmation as the info
            // card's buttons.
            $quick .= self::renderQuickTaskActions(
                'group',
                $groupID,
                [
                    TaskType::DEPLOY,
                    TaskType::MULTICAST,
                    TaskType::WAKE_UP,
                    TaskType::INVENTORY
                ],
                '',
                $this->_quickTaskLive($targetCount)
            );
        }
        // Restart and Shutdown post to the group Power Management tab's own
        // POST (immediate, pmaddod=1), which the router checks as group.edit
        // (Authorization::resolvePagePermission(), enforced in
        // FOGPageManager). Shown only to a user who holds it.
        $power = '';
        $powerModal = '';
        if (Authorization::can('group.edit')) {
            $powerProps = 'type="button" data-url="'
                . \Initiator::e(
                    self::makeTabUpdateURL('group-powermanagement', $groupID)
                )
                . '" data-action="';
            $power = self::makeButton(
                'group-overview-shutdown',
                '<i class="fas fa-power-off"></i> ' . _('Shutdown all'),
                'btn btn-danger group-overview-power',
                $powerProps . 'shutdown"'
            );
            $power .= self::makeButton(
                'group-overview-restart',
                '<i class="fas fa-sync"></i> ' . _('Restart all'),
                'btn btn-warning group-overview-power',
                $powerProps . 'reboot"'
            );
            // The one confirmation for both. The script fills the text.
            $powerModal = self::makeModal(
                'group-overview-power-modal',
                '<h4 class="card-title">'
                . \Initiator::e(_('Confirm power action'))
                . '</h4>',
                '<p id="group-overview-power-text" class="mb-0"></p>',
                self::makeButton(
                    'group-overview-power-cancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'group-overview-power-go',
                    _('Confirm'),
                    'btn btn-outline-secondary float-end',
                    'type="button"'
                ),
                '',
                'warning'
            );
        }
        if ('' !== $quick || '' !== $power) {
            echo '<div class="card"><div class="card-body py-2">';
            echo '<div class="d-flex flex-wrap align-items-center gap-2">';
            if ('' !== $power) {
                // This row is a flex box, so a group joins the two.
                echo '<div class="btn-group">' . $power . '</div>';
            }
            if ('' !== $quick) {
                echo '<div class="ms-auto">' . $quick . '</div>';
            }
            echo '</div>';
            echo '</div></div>';
        }
        // 4. Hosts table. Client-side: the rows ride in the same JSON as
        // the numbers, so the table and the tiles cannot disagree.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Hosts') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="group-overview-hosts" '
            . 'class="display table table-bordered table-striped" '
            . 'style="width:100%">';
        echo '<thead><tr>';
        foreach (
            [
                _('Host'),
                _('Primary MAC'),
                _('IP'),
                _('Online'),
                _('Image'),
                _('Current Task'),
                _('Last Deploy'),
                _('Disk health')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        self::renderOverviewAssetHeaders();
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        // 5. Recent tasks: every task type, not only deploys, so a Wake Up
        // or an Inventory run on the group shows here too.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Recent Tasks') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="group-overview-recent" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Time'),
                _('Host'),
                _('Task'),
                _('Image'),
                _('State')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        self::renderOverviewAssetHeaders();
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        // 6. Agent versions of the members, as on Hosts -> Overview (#2379).
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Agent Versions') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="mb-2" id="group-overview-agent-headline"></p>';
        echo '<div id="group-overview-agents"></div>';
        echo '</div>';
        echo '</div>';
        // 7.
        echo '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p>';
        // Outside the cards. The quick-task confirm modal for the buttons
        // above. Groups -> Overview has no info card, so the pane prints it.
        echo self::takeTabQuickTaskModal();
        echo $powerModal;
        echo '</div>';
    }
    /**
     * Summarizes the group's member hosts for the Overview pane.
     *
     * Pure on purpose: it reads no database, so a test can call it. The
     * caller gathers the rows and the task state ids.
     *
     * @param array $hosts          List of ['id', 'imageID', 'pingstatus'].
     * @param array $activeTasks    Map of host id => task state id.
     * @param array $queuedStates   The state ids that mean queued.
     * @param int   $progressState  The state id that means running.
     * @param array $imageNames     Map of image id => image name.
     * @param int   $expected       The expected host count. 0 means not set.
     * @param bool  $pingActive     Whether host lookup (ping) is on.
     *
     * @return array
     */
    public static function overviewSummary(
        array $hosts,
        array $activeTasks,
        array $queuedStates,
        int $progressState,
        array $imageNames,
        int $expected,
        bool $pingActive
    ) {
        $members = count($hosts);
        $queuedStates = array_map('intval', $queuedStates);
        $online = $offline = $unknown = $queued = $running = 0;
        $imageCounts = [];
        foreach ($hosts as $host) {
            $hostID = (int)$host['id'];
            $imageID = (int)$host['imageID'];
            $imageCounts[$imageID] = ($imageCounts[$imageID] ?? 0) + 1;
            // One rule for the tiles and the table rows. 'off' counts for
            // nothing, as before.
            $pingState = self::overviewPingState(
                $host['pingstatus'],
                $pingActive
            );
            if ('unknown' === $pingState) {
                ++$unknown;
            } elseif ('online' === $pingState) {
                ++$online;
            } elseif ('offline' === $pingState) {
                ++$offline;
            }
            if (!isset($activeTasks[$hostID])) {
                continue;
            }
            $state = (int)$activeTasks[$hostID];
            if ($state === $progressState) {
                ++$running;
            } elseif (in_array($state, $queuedStates, true)) {
                ++$queued;
            }
        }
        $images = [];
        foreach ($imageCounts as $imageID => $count) {
            $images[] = [
                'id' => $imageID,
                'name' => self::overviewImageName($imageID, $imageNames),
                'count' => $count
            ];
        }
        // Biggest first, then by name so the order does not jump on refresh.
        usort(
            $images,
            function ($a, $b) {
                return $b['count'] <=> $a['count']
                    ?: strcmp($a['name'], $b['name']);
            }
        );
        return [
            'members' => $members,
            'expected' => $expected,
            'missing' => ($expected > $members) ? $expected - $members : 0,
            'over' => ($expected > 0 && $members > $expected)
                ? $members - $expected : 0,
            'pingActive' => $pingActive,
            'online' => $online,
            'offline' => $offline,
            'unknown' => $unknown,
            'queued' => $queued,
            'running' => $running,
            'images' => $images,
            // "No image" counts as a row, so one image plus a host with
            // none is mixed.
            'mixedImages' => count($images) > 1
        ];
    }
    /**
     * The online state of one host, as a key the page turns into a label.
     *
     * 'off' when host lookup is off, 'unknown' when the ping service has not
     * tested the host yet (NULL or empty), else 'online' or 'offline'. A
     * refused connection counts as online (Ping::isAlive()).
     *
     * @param mixed $code       The raw hostPingCode.
     * @param bool  $pingActive Whether host lookup (ping) is on.
     *
     * @return string One of off, unknown, online, offline.
     */
    public static function overviewPingState($code, bool $pingActive)
    {
        if (!$pingActive) {
            return 'off';
        }
        if ($code === null || $code === '') {
            return 'unknown';
        }
        return Ping::isAlive($code) ? 'online' : 'offline';
    }
    /**
     * The name to show for a host's image id.
     *
     * @param int   $imageID    The image id. 0 means none.
     * @param array $imageNames Map of image id => image name.
     *
     * @return string
     */
    public static function overviewImageName(int $imageID, array $imageNames)
    {
        if ($imageID < 1) {
            return _('No image');
        }
        return isset($imageNames[$imageID])
            ? (string)$imageNames[$imageID]
            : '#' . $imageID;
    }
    /**
     * The current task of one host, for the hosts table.
     *
     * Progress is set only for a running imaging task (deploy or capture):
     * only those report a percent. It follows the Active Tasks list: the
     * percent text wins, the numeric pct is the fallback.
     *
     * @param array|null $task            ['typeID', 'stateID', 'percent',
     *                                    'pct'], or null for no task.
     * @param array      $typeNames       Map of task type id => name.
     * @param array      $queuedStates    The state ids that mean queued.
     * @param int        $progressState   The state id that means running.
     * @param array      $imagingTypeIDs  The task type ids that image.
     *
     * @return array|null ['type', 'state' (queued|running), 'progress']
     */
    public static function overviewHostTask(
        $task,
        array $typeNames,
        array $queuedStates,
        int $progressState,
        array $imagingTypeIDs
    ) {
        if (!is_array($task)) {
            return null;
        }
        $stateID = (int)($task['stateID'] ?? 0);
        $typeID = (int)($task['typeID'] ?? 0);
        if ($stateID === $progressState) {
            $state = 'running';
        } elseif (in_array($stateID, array_map('intval', $queuedStates), true)) {
            $state = 'queued';
        } else {
            return null;
        }
        $progress = null;
        if ('running' === $state
            && in_array($typeID, array_map('intval', $imagingTypeIDs), true)
        ) {
            $text = (string)($task['percent'] ?? '');
            $value = '' !== trim($text)
                ? (int)$text
                : (int)($task['pct'] ?? 0);
            $progress = max(0, min(100, $value));
        }
        return [
            'type' => $typeNames[$typeID] ?? '#' . $typeID,
            'state' => $state,
            'progress' => $progress
        ];
    }
    /**
     * Picks each host's primary MAC from its MAC rows.
     *
     * The row flagged primary wins; a host with none flagged gets its first
     * row, so the column is not blank for a host an admin never flagged.
     *
     * @param array $rows List of ['hostID', 'mac', 'primary'].
     *
     * @return array Map of host id => MAC.
     */
    public static function overviewPrimaryMacs(array $rows)
    {
        $macs = [];
        $isPrimary = [];
        foreach ($rows as $row) {
            $hostID = (int)$row['hostID'];
            $primary = !empty($row['primary']);
            if (!isset($macs[$hostID]) || ($primary && empty($isPrimary[$hostID]))) {
                $macs[$hostID] = (string)$row['mac'];
                $isPrimary[$hostID] = $primary;
            }
        }
        return $macs;
    }
    /**
     * Shapes the member hosts into the rows of the hosts table.
     *
     * Pure, so a test can call it. The caller gathers every input.
     *
     * @param array $hosts          List of ['id', 'name', 'imageID', 'ip',
     *                              'pingstatus', 'deployed'].
     * @param array $macs           Map of host id => primary MAC.
     * @param array $tasks          Map of host id => task row (see
     *                              overviewHostTask()).
     * @param array $typeNames      Map of task type id => name.
     * @param array $imageNames     Map of image id => image name.
     * @param array $queuedStates   The state ids that mean queued.
     * @param int   $progressState  The state id that means running.
     * @param array $imagingTypeIDs The task type ids that image.
     * @param bool  $pingActive     Whether host lookup (ping) is on.
     * @param array $health         Map of host id => the row
     *                              HostDiskHealthManager::currentWorst()
     *                              returns. A host with none gets ''.
     *
     * @return array
     */
    public static function overviewHostRows(
        array $hosts,
        array $macs,
        array $tasks,
        array $typeNames,
        array $imageNames,
        array $queuedStates,
        int $progressState,
        array $imagingTypeIDs,
        bool $pingActive,
        array $health = []
    ) {
        $rows = [];
        foreach ($hosts as $host) {
            $hostID = (int)$host['id'];
            $rows[] = [
                'id' => $hostID,
                'name' => (string)($host['name'] ?? ''),
                'mac' => (string)($macs[$hostID] ?? ''),
                'ip' => (string)($host['ip'] ?? ''),
                'ping' => self::overviewPingState(
                    $host['pingstatus'],
                    $pingActive
                ),
                'image' => self::overviewImageName(
                    (int)$host['imageID'],
                    $imageNames
                ),
                'task' => self::overviewHostTask(
                    $tasks[$hostID] ?? null,
                    $typeNames,
                    $queuedStates,
                    $progressState,
                    $imagingTypeIDs
                ),
                'deployed' => (string)($host['deployed'] ?? ''),
                // failing, hot, unknown or passed. '' is no report yet.
                'disk' => (string)($health[$hostID]['result'] ?? ''),
                // The disk popup filters on this, so the health rule lives
                // in one place (HostDiskHealthManager::isIssue()).
                'diskIssue' => HostDiskHealthManager::isIssue(
                    $health[$hostID]['result'] ?? ''
                )
            ];
        }
        return $rows;
    }
    /**
     * Shapes finished-task log rows for the Recent Tasks card.
     *
     * A row whose state is not one of the three final ones is dropped, so
     * the card never shows a task that is still moving.
     *
     * @param array $rows      List of ['time', 'host', 'type', 'image',
     *                         'stateID'], newest first.
     * @param int   $complete  The Complete state id.
     * @param int   $failed    The Failed state id.
     * @param int   $canceled  The Canceled state id.
     *
     * @return array List of ['time', 'host', 'type', 'image', 'state']
     *               where state is complete, failed or canceled.
     */
    public static function overviewRecentRows(
        array $rows,
        int $complete,
        int $failed,
        int $canceled
    ) {
        $keys = [
            $complete => 'complete',
            $failed => 'failed',
            $canceled => 'canceled'
        ];
        $out = [];
        foreach ($rows as $row) {
            $stateID = (int)$row['stateID'];
            if (!isset($keys[$stateID])) {
                continue;
            }
            $out[] = [
                'time' => (string)$row['time'],
                'host' => (string)$row['host'],
                'type' => (string)$row['type'],
                'image' => (string)$row['image'],
                'state' => $keys[$stateID]
            ];
        }
        return $out;
    }
    /**
     * Sends the overview numbers, the host rows and the recent tasks as
     * JSON.
     *
     * The get prefix maps to the view permission in Authorization. The
     * queries are bounded, none per host: hosts, primary MACs, images, active
     * tasks, task type names, registration profiles and the task log.
     *
     * @return void
     */
    public function getOverview()
    {
        $withRows = !self::requestParam('overviewGrid');
        // Only the members the user's sites reach (#2379). Every query
        // below reads this list, so the tiles, the tables and the agent
        // card all count the same hosts.
        $hostWhere = Authorization::scopedObjectWhere(
            'host',
            '`hosts`.`hostID`'
        );
        $ids = self::overviewVisibleIds(
            (array)$this->obj->get('hosts'),
            $hostWhere
        );
        $hosts = [];
        $activeTasks = [];
        $taskRows = [];
        $typeNames = [];
        $macs = [];
        $recent = [];
        $imageNames = [];
        $health = [];
        // Read once. They fire hooks, and the summary takes them as input.
        $queuedStates = array_map('intval', TaskState::getQueuedStates());
        $progressState = (int)TaskState::getProgressState();
        // With no host the queries are not needed.
        if (count($ids) > 0) {
            $imageIDs = [];
            // Pending hosts count: the info card and the Hosts tab count
            // every member, so the Overview must match them.
            // getIds(), not getList(): getList() formats pingstatus as a
            // badge and pingstatuscode as (int), which turns "never pinged"
            // (NULL) into 0, "up". The summary needs the raw hostPingCode.
            foreach (
                Route::getIds(
                    'host',
                    ['id' => $ids],
                    ['id', 'name', 'imageID', 'pingstatus', 'ip', 'deployed']
                ) as $host
            ) {
                $deployed = (string)$host['deployed'];
                $hosts[] = [
                    'id' => (int)$host['id'],
                    'name' => (string)$host['name'],
                    'imageID' => (int)$host['imageID'],
                    'pingstatus' => $host['pingstatus'],
                    'ip' => (string)$host['ip'],
                    // Empty for a host never deployed (NULL or a zero date).
                    'deployed' => (
                        '' === $deployed || 0 === strpos($deployed, '0000')
                    ) ? '' : self::formatTime($deployed, self::displayFormat('datetime-short'))
                ];
                $imageIDs[(int)$host['imageID']] = true;
            }
            unset($imageIDs[0]);
            if (count($imageIDs) > 0) {
                // getIds() with one field returns a plain list, so read id
                // and name together and key the map by id.
                foreach (
                    Route::getIds(
                        'image',
                        ['id' => array_keys($imageIDs)],
                        ['id', 'name']
                    ) as $row
                ) {
                    $imageNames[(int)$row['id']] = (string)$row['name'];
                }
            }
            // Same "active" test as Host::getActiveTaskCount(). Queued rows
            // go first so an in-progress row wins when a host has both.
            $states = array_merge($queuedStates, [$progressState]);
            foreach (
                Route::getList(
                    'task',
                    ['hostID' => $ids, 'stateID' => $states]
                ) as $task
            ) {
                $hostID = (int)$task->hostID;
                if (!isset($activeTasks[$hostID])
                    || (int)$task->stateID === $progressState
                ) {
                    $activeTasks[$hostID] = (int)$task->stateID;
                    // The same winning row also feeds the hosts table.
                    $taskRows[$hostID] = [
                        'typeID' => (int)$task->typeID,
                        'stateID' => (int)$task->stateID,
                        'percent' => (string)$task->percent,
                        'pct' => (int)$task->pct
                    ];
                }
            }
            // The worst current disk result of each visible member, one
            // query (#2354). $ids is already site-scoped.
            $health = HostDiskHealthManager::currentWorst($ids);
            if ($withRows) {
                // Task type names, one query for every type in use.
                $typeIDs = array_values(
                    array_unique(array_column($taskRows, 'typeID'))
                );
                if (count($typeIDs) > 0) {
                    foreach (
                        Route::getIds(
                            'tasktype',
                            ['id' => $typeIDs],
                            ['id', 'name']
                        ) as $row
                    ) {
                        $typeNames[(int)$row['id']] = (string)$row['name'];
                    }
                }
                // Every MAC of the members in one query. The primary one is
                // picked in PHP (overviewPrimaryMacs()).
                $macRows = [];
                foreach (
                    Route::getIds(
                        'macaddressassociation',
                        ['hostID' => $ids],
                        ['hostID', 'mac', 'primary']
                    ) as $row
                ) {
                    $macRows[] = $row;
                }
                $macs = self::overviewPrimaryMacs($macRows);
                // The last five finished tasks of the members, one bounded
                // query. Route::getList() has no limit, so this is raw SQL as
                // DashboardPage does. Every value is a bound parameter: the
                // host and state ids as named placeholders, one per id.
                $finalStates = array_map(
                    'intval',
                    [
                        TaskState::getCompleteState(),
                        TaskState::getFailedState(),
                        TaskState::getCancelledState()
                    ]
                );
                $params = [':type' => TaskLog::TYPE_STATE];
                $hostMarks = [];
                foreach ($ids as $i => $hostID) {
                    $hostMarks[] = ':h' . $i;
                    $params[':h' . $i] = [(int)$hostID, \PDO::PARAM_INT];
                }
                $stateMarks = [];
                foreach ($finalStates as $i => $stateID) {
                    $stateMarks[] = ':s' . $i;
                    $params[':s' . $i] = [$stateID, \PDO::PARAM_INT];
                }
                $logRows = self::$DB->query(
                    'SELECT `createTime`, `logHostName`, `logTaskTypeName`, '
                    . '`logImageName`, `taskStateID` FROM `taskLog` '
                    . 'WHERE `logHostID` IN (' . implode(',', $hostMarks) . ') '
                    . 'AND `logType` = :type '
                    . 'AND `taskStateID` IN (' . implode(',', $stateMarks) . ') '
                    . 'ORDER BY `createTime` DESC, `id` DESC LIMIT ' . self::OVERVIEW_RECENT_TASKS,
                    [],
                    $params
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                // No rows is false, and (array)false would be one [false] row.
                $logRows = is_array($logRows) ? $logRows : [];
                $logShaped = [];
                foreach ($logRows as $row) {
                    $logShaped[] = [
                        'time' => self::formatTime($row['createTime'], self::displayFormat('datetime-short')),
                        'host' => $row['logHostName'],
                        'type' => $row['logTaskTypeName'],
                        'image' => $row['logImageName'],
                        'stateID' => $row['taskStateID']
                    ];
                }
                $recent = self::overviewRecentRows(
                    $logShaped,
                    $finalStates[0],
                    $finalStates[1],
                    $finalStates[2]
                );
            }
        }
        // Registration profiles that put a new host into this group. Not
        // inside the member block: an empty group can have profiles.
        $profiles = [];
        $profileIDs = (array)Route::getIds(
            'regprofilegroup',
            ['groupID' => (int)$this->obj->get('id')],
            'regprofileID'
        );
        if (count($profileIDs) > 0) {
            foreach (
                Route::getIds(
                    'regprofile',
                    ['id' => $profileIDs],
                    ['id', 'name', 'mask']
                ) as $row
            ) {
                $profiles[] = [
                    'id' => (int)$row['id'],
                    'name' => (string)$row['name'],
                    'mask' => (string)$row['mask']
                ];
            }
        }
        $pingActive = (bool)self::$fogpingactive;
        $data = self::overviewSummary(
            $hosts,
            $activeTasks,
            $queuedStates,
            $progressState,
            $imageNames,
            max(0, (int)$this->obj->get('expectedHosts')),
            $pingActive
        );
        $data['hosts'] = [];
        if ($withRows) {
            // Deploy and capture types are the ones that report a percent.
            $data['hosts'] = self::overviewHostRows(
                $hosts,
                $macs,
                $taskRows,
                $typeNames,
                $imageNames,
                $queuedStates,
                $progressState,
                TaskType::imagingIDs(),
                $pingActive,
                $health
            );
        }
        // Members whose current disk health is failing or hot (#2354).
        $data['diskIssues'] = count(HostDiskHealthManager::issues($health));
        $data['profiles'] = $profiles;
        $data['recent'] = $recent;
        $data['agents'] = self::overviewAgents($ids, $hostWhere);
        $data['agents']['desired'] = HostManagement::agentTarget();
        // The site badge (#2400). One key or the other, never both.
        $data += self::overviewSiteBadge($this->obj, $ids);
        header('Content-type: application/json');
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
    }
    /**
     * Paged current members of the group, with their live status.
     *
     * @return void
     */
    public function getOverviewMemberGrid()
    {
        $groupID = (int)$this->obj->get('id');
        $scope = Authorization::scopedObjectWhere('host', '`hosts`.`hostID`');
        $where = "EXISTS (SELECT 1 FROM `groupMembers` WHERE `gmHostID` = `hostID` AND `gmGroupID` = $groupID)"
            . ($scope === null ? '' : ' AND (' . $scope . ')');
        $queued = array_map('intval', TaskState::getQueuedStates());
        $progress = (int)TaskState::getProgressState();
        $states = implode(',', array_merge($queued, [$progress]));
        $refused = defined('SOCKET_ECONNREFUSED') ? (int)constant('SOCKET_ECONNREFUSED') : 111;
        $pingKey = self::$fogpingactive
            ? "CASE WHEN NULLIF(`hostPingCode`, '') IS NULL THEN 'unknown'"
                . " WHEN `hostPingCode` IN (0, $refused) THEN 'online' ELSE 'offline' END"
            : "'off'";
        // Search and sort use the label on the screen. The key sets the badge.
        $ping = "CASE $pingKey WHEN 'online' THEN " . self::overviewSqlText(_('Online'))
            . " WHEN 'offline' THEN " . self::overviewSqlText(_('Offline'))
            . " WHEN 'unknown' THEN " . self::overviewSqlText(_('Not checked')) . " ELSE '' END";
        $noImage = self::overviewSqlText(_('No image'));
        $queuedLabel = self::overviewSqlText(_('Queued'));
        $runningLabel = self::overviewSqlText(_('Running'));
        $taskType = "COALESCE(`ttName`, CONCAT('#', `taskTypeID`))";
        $taskLabel = "CONCAT($taskType, ' (', IF(`taskStateID` = $progress, $runningLabel, $queuedLabel), ')')";
        $diskKey = "(SELECT CASE WHEN `hdhResult` IN ('passed','hot','failing') THEN `hdhResult` ELSE 'unknown' END"
            . " FROM `hostDiskHealth` WHERE `hdhHostID` = `hostID`"
            . " ORDER BY `hdhTaskID` DESC, CASE `hdhResult` WHEN 'failing' THEN 3 WHEN 'hot' THEN 2"
            . " WHEN 'passed' THEN 0 ELSE 1 END DESC LIMIT 1)";
        // No report gives NULL: an empty cell.
        $disk = "CASE $diskKey";
        foreach (['failing', 'hot', 'passed', 'unknown'] as $result) {
            $disk .= " WHEN '$result' THEN " . self::overviewSqlText(HostDiskHealth::resultLabel($result));
        }
        $disk .= ' END';
        $imaging = TaskType::imagingIDs();
        $from = "`hosts`
            LEFT JOIN `images` ON `imageID` = `hostImage`
            LEFT JOIN `tasks` ON `tasks`.`taskID` = (
                SELECT `candidate`.`taskID` FROM `tasks` AS `candidate`
                WHERE `candidate`.`taskHostID` = `hostID` AND `candidate`.`taskStateID` IN ($states)
                ORDER BY (`candidate`.`taskStateID` = $progress) DESC,
                    CASE WHEN `candidate`.`taskStateID` = $progress THEN `candidate`.`taskName` END DESC,
                    CASE WHEN `candidate`.`taskStateID` = $progress THEN `candidate`.`taskID` END DESC,
                    `candidate`.`taskName`, `candidate`.`taskID`
                LIMIT 1
            )
            LEFT JOIN `taskTypes` ON `ttID` = `taskTypeID`";
        $this->sendOverviewAssetGrid(
            [
                'id' => '`hostID`',
                'name' => '`hostName`',
                'mac' => "COALESCE((SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = `hostID`"
                    . " ORDER BY `hmPrimary` DESC, `hmID` LIMIT 1), '')",
                'ip' => '`hostIP`',
                'ping' => $ping,
                'pingKey' => $pingKey,
                'image' => "CASE WHEN COALESCE(`hostImage`, 0) < 1 THEN $noImage"
                    . " ELSE COALESCE(`imageName`, CONCAT('#', `hostImage`)) END",
                'task' => $taskLabel,
                'taskType' => $taskType,
                'taskTypeID' => '`taskTypeID`',
                'taskStateID' => '`taskStateID`',
                'taskPercent' => '`taskPercentText`',
                'taskPct' => '`taskPCT`',
                'deployed' => '`hostLastDeploy`',
                'disk' => $disk,
                'diskKey' => $diskKey
            ],
            $from,
            $where,
            [
                'task' => static function ($value, $row) use ($queued, $progress, $imaging) {
                    if ($row['taskStateID'] === null) {
                        return null;
                    }
                    $type = (int)$row['taskTypeID'];
                    return self::overviewHostTask(
                        [
                            'typeID' => $type, 'stateID' => (int)$row['taskStateID'],
                            'percent' => $row['taskPercent'], 'pct' => $row['taskPct']
                        ],
                        [$type => (string)$row['taskType']],
                        $queued,
                        $progress,
                        $imaging
                    );
                },
                'deployed' => static function ($value) {
                    return self::validDate($value)
                        ? self::formatTime($value, self::displayFormat('datetime-short'))
                        : '';
                }
            ],
            [],
            '',
            // An object with the progress of the task, not a text.
            ['task']
        );
    }

    /**
     * Rows in the Recent Tasks pane for a user without host.view.
     */
    const OVERVIEW_RECENT_TASKS = 5;

    /**
     * Paged recent finished tasks of the group's members.
     *
     * @return void
     */
    public function getOverviewRecentGrid()
    {
        $groupID = (int)$this->obj->get('id');
        $scope = Route::visibleWhere('tasklog');
        $completed = (int)TaskState::getCompleteState();
        $failed = (int)TaskState::getFailedState();
        $canceled = (int)TaskState::getCancelledState();
        // Search and sort use the label on the screen, as the members grid.
        $state = "CASE `taskStateID` WHEN $completed THEN " . self::overviewSqlText(_('Complete'))
            . " WHEN $failed THEN " . self::overviewSqlText(_('Failed'))
            . ' ELSE ' . self::overviewSqlText(_('Canceled')) . ' END';
        $this->sendOverviewAssetGrid(
            [
                'id' => '`taskLog`.`id`',
                'time' => '`taskLog`.`createTime`',
                'timeOrder' => "CONCAT(`taskLog`.`createTime`, LPAD(`taskLog`.`id`, 12, '0'))",
                'host' => '`logHostName`',
                'type' => '`logTaskTypeName`',
                'image' => '`logImageName`',
                'state' => $state
            ],
            '`taskLog` LEFT JOIN `hosts` ON `hosts`.`hostID` = `taskLog`.`logHostID`',
            "EXISTS (SELECT 1 FROM `groupMembers` WHERE `gmGroupID` = $groupID AND `gmHostID` = `logHostID`)"
                . " AND `logType` = 'state' AND `taskStateID` IN ($completed, $failed, $canceled)"
                . ($scope === null ? '' : ' AND (' . $scope . ')'),
            ['time' => static function ($value) {
                return self::formatTime($value, self::displayFormat('datetime-short'));
            }],
            ['time' => 'timeOrder'],
            '`taskLog`.`createTime` DESC, `taskLog`.`id` DESC LIMIT ' . self::OVERVIEW_RECENT_TASKS
        );
    }

    /**
     * The site fact the Overview badge shows (#2400).
     *
     * A user with no site boundary gets siteCount, the number of sites the
     * members belong to. A site-limited user gets outsideSites, a yes/no
     * from Group::hasMembersOutsideScope(), and never a count: a number of
     * hidden hosts or sites would disclose what the scope hides. The scoped
     * answer carries no siteCount key at all.
     *
     * @param Group $group The group.
     * @param array $ids   The member ids the user can see.
     *
     * @return array siteCount, or outsideSites
     */
    public static function overviewSiteBadge($group, array $ids)
    {
        if (null === Authorization::scopedObjectIDs('host')) {
            return ['siteCount' => SiteScope::distinctSiteCount($ids)];
        }
        return ['outsideSites' => (bool)$group->hasMembersOutsideScope()];
    }
    /**
     * The member ids the user's host scope reaches (#2379).
     *
     * Every number and row of the group summary is built from this list,
     * so a member outside the user's sites is neither counted nor listed.
     * No scope returns the ids unchanged. No ids runs no query.
     *
     * @param array       $ids   The member host ids.
     * @param string|null $where The host scope fragment, or null for none.
     *
     * @return int[]
     */
    public static function overviewVisibleIds(array $ids, $where)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || null === $where) {
            return $ids;
        }
        // The ids are ints, so the list is safe to write into the SQL.
        $rows = self::$DB->query(
            'SELECT `hosts`.`hostID` AS `id` FROM `hosts` '
            . 'WHERE `hosts`.`hostID` IN (' . implode(',', $ids) . ') '
            . 'AND (' . $where . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        return is_array($rows)
            ? array_map('intval', array_column($rows, 'id'))
            : [];
    }
    /**
     * The agent version census of a group's members (#2379).
     *
     * The members are ANDed with the user's host scope, so a member outside
     * the user's sites is not counted. The Hosts Overview card has the same
     * rule (HostManagement::agentCensus()). No members means no query: an
     * empty IN () is invalid SQL, and the census of nothing is all zeros.
     *
     * @param array       $ids   The member host ids.
     * @param string|null $where The host scope fragment, or null for none.
     *
     * @return array total, desired, versions, states
     */
    public static function overviewAgents(array $ids, $where)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [
                'total' => 0,
                'desired' => '',
                'versions' => [],
                'states' => []
            ];
        }
        // The ids are ints, so the list is safe to write into the SQL.
        $scope = ' AND `hosts`.`hostID` IN (' . implode(',', $ids) . ')';
        // getOverview() passes ids that are already scoped. The scope is
        // applied here again on purpose, so no caller can skip it.
        if (null !== $where) {
            $scope .= ' AND (' . $where . ')';
        }
        return HostManagement::agentCensus($scope);
    }
    /**
     * Displays Group Host Inventories
     *
     * @return void
     */
    public function groupInventory()
    {
        // Only the members the user may see (#3414). An empty group has
        // nothing to read.
        $hostIDs = $this->obj->targetHostIDs();
        $inventories = !$hostIDs ? [] : Route::getList(
            'inventory',
            ['hostID' => $hostIDs],
            'AND',
            'hostID'
        );

        // The host names by id. A host with no inventory has no row above, so
        // the position in the list does not pair the two.
        $hostnames = !$hostIDs ? [] : array_column(
            (array)Route::getIds('host', ['id' => $hostIDs], ['id', 'name']),
            'name',
            'id'
        );

        // Just to make the fields nice and formatted.
        $labelClass = 'col-sm-3 col-form-label';

        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Group Host Inventories');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        if (!count($hostnames)) {
            echo _('No hosts associated to this group yet');
            echo '</div>';
            echo '</div>';
            return;
        }
        // Loop and print the inventory data broken out by host names.
        [$otherLabel1, $otherLabel2] = array_map(
            [\Initiator::class, 'e'],
            self::otherTagLabels()
        );
        foreach ($inventories as &$inventory) {
            $i = (int)$inventory->hostID;
            if (!isset($hostnames[$i])) {
                continue;
            }
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo '<a data-bs-toggle="collapse" data-bs-parent="#accordion" href="#inventory-host-'
                . $i
                . '">';
            echo \Initiator::e($hostnames[$i]) . ' ' . _('Inventory Data');
            echo '</a>';
            echo '</h4>';
            echo '</div>';
            echo '<div id="inventory-host-'
                . $i
                . '" class="collapse">';
            $puser = $inventory->primaryUser;
            $other1 = $inventory->other1;
            $other2 = $inventory->other2;
            $sysman = $inventory->sysman;
            $sysprod = $inventory->sysproduct;
            $sysver = $inventory->sysversion;
            $sysser = $inventory->sysserial;
            $systype = $inventory->systype;
            $sysuuid = $inventory->sysuuid;
            $biosven = $inventory->biosvendor;
            $biosver = $inventory->biosversion;
            $biosdate = $inventory->biosdate;
            $mbman = $inventory->mbman;
            $mbprod = $inventory->mbproductname;
            $mbver = $inventory->mbversion;
            $mbser = $inventory->mbserial;
            $mbast = $inventory->mbasset;
            $cpuman = $inventory->cpuman;
            $cpuver = $inventory->cpuversion;
            $cpucur = $inventory->cpucurrent;
            $cpumax = $inventory->cpumax;
            $mem = $inventory->mem;
            $hdmod = $inventory->hdmodel;
            $hdfirm = $inventory->hdfirmware;
            $hdser = $inventory->hdserial;
            $caseman = $inventory->caseman;
            $casever = $inventory->casever;
            $caseser = $inventory->caseserial;
            $caseast = $inventory->caseasset;
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'pu-' . $i,
                    _('Primary User')
                ) => self::makeInput(
                    'form-control',
                    'pu-' . $i,
                    '',
                    'text',
                    'pu-' . $i,
                    $puser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'other1-' . $i,
                    $otherLabel1
                ) => self::makeInput(
                    'form-control',
                    'other1-' . $i,
                    '',
                    'text',
                    'other1-' . $i,
                    $other1,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'other2-' . $i,
                    $otherLabel2
                ) => self::makeInput(
                    'form-control',
                    'other2-' . $i,
                    '',
                    'text',
                    'other2-' . $i,
                    $other2,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-manufacturer-' . $i,
                    _('System Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-manufacturer-' . $i,
                    '',
                    'text',
                    '',
                    $sysman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-product-' . $i,
                    _('System Product')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-product-' . $i,
                    '',
                    'text',
                    '',
                    $sysprod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-version-' . $i,
                    _('System Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-version-' . $i,
                    '',
                    'text',
                    '',
                    $sysver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-serial-' . $i,
                    _('System Serial')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-serial-' . $i,
                    '',
                    'text',
                    '',
                    $sysser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-uuid-' . $i,
                    _('System UUID')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-uuid-' . $i,
                    '',
                    'text',
                    '',
                    $sysuuid,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-type-' . $i,
                    _('System Type')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-type-' . $i,
                    '',
                    'text',
                    '',
                    $systype,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-vendor-' . $i,
                    _('BIOS Vendor')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-vendor-' . $i,
                    '',
                    'text',
                    '',
                    $biosven,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-version-' . $i,
                    _('BIOS Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-version-' . $i,
                    '',
                    'text',
                    '',
                    $biosver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-date-' . $i,
                    _('BIOS Date')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-date-' . $i,
                    '',
                    'text',
                    '',
                    $biosdate,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-manufacturer-' . $i,
                    _('Motherboard Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-manufacturer-' . $i,
                    '',
                    'text',
                    '',
                    $mbman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-productname-' . $i,
                    _('Motherboard Product Name')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-productname-' . $i,
                    '',
                    'text',
                    '',
                    $mbprod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-version-' . $i,
                    _('Motherboard Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-version-' . $i,
                    '',
                    'text',
                    '',
                    $mbver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-serial-number-' . $i,
                    _('Motherboard Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-serial-number-' . $i,
                    '',
                    'text',
                    '',
                    $mbser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-asset-tag-' . $i,
                    _('Motherboard Asset Tag')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-asset-tag-' . $i,
                    '',
                    'text',
                    '',
                    $mbast,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-manufacturer-' . $i,
                    _('CPU Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-manufacturer-' . $i,
                    '',
                    'text',
                    '',
                    $cpuman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-version-' . $i,
                    _('CPU Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-version-' . $i,
                    '',
                    'text',
                    '',
                    $cpuver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-normal-speed-' . $i,
                    _('CPU Normal Speed')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-normal-speed-' . $i,
                    '',
                    'text',
                    '',
                    $cpucur,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-max-speed-' . $i,
                    _('CPU Max Speed')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-max-speed-' . $i,
                    '',
                    'text',
                    '',
                    $cpumax,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-memory-' . $i,
                    _('Memory')
                ) => self::makeInput(
                    'form-control',
                    'inventory-memory-' . $i,
                    '',
                    'text',
                    '',
                    $mem,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-model-' . $i,
                    _('Hard Drive Model')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-model-' . $i,
                    '',
                    'text',
                    '',
                    $hdmod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-firmware-' . $i,
                    _('Hard Drive Firmware')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-firmware-' . $i,
                    '',
                    'text',
                    '',
                    $hdfirm,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-serial-number-' . $i,
                    _('Hard Drive Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-serial-number-' . $i,
                    '',
                    'text',
                    '',
                    $hdser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-manufacturer-' . $i,
                    _('Chassis Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-manufacturer-' . $i,
                    '',
                    'text',
                    '',
                    $caseman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-version-' . $i,
                    _('Chassis Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-version-' . $i,
                    '',
                    'text',
                    '',
                    $casever,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-serial-number-' . $i,
                    _('Chassis Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-serial-number-' . $i,
                    '',
                    'text',
                    '',
                    $caseser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-asset-tag-' . $i,
                    _('Chassis Asset Tag')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-asset-tag-' . $i,
                    '',
                    'text',
                    '',
                    $caseast,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                )
            ];
            $rendered = self::formFields($fields);
            unset($fields);
            echo '<div class="card-body">';
            echo self::makeFormTag(
                '',
                'group-inventory-form-' . $i,
                '#',
                'get',
                'application/x-www-form-urlencoded',
                true
            );
            echo $rendered;
            echo '</form>';
            echo '</div>';
            echo '</div>';
            echo '</div>';
            unset($inventory);
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Display Login History for Hosts in this Group
     *
     * @return void
     */
    public function groupLoginHistory()
    {
        $this->renderHistoryTab(
            [
                _('Host Name'),
                _('Time'),
                _('Action'),
                _('Username'),
                _('Description')
            ],
            [
                [],
                [],
                [],
                []
            ],
            _('Group Login History'),
            'group-login-history-table',
            true
        );
    }
    /**
     * Display Image History for Hosts in this Group
     *
     * @return void
     */
    public function groupImageHistory()
    {
        $this->renderHistoryTab(
            [
                _('Host Name'),
                _('Engineer'),
                _('Time'),
                _('State'),
                _('Task Type'),
                _('Image'),
                _('Message')
            ],
            [
                [],
                [],
                [],
                [],
                [],
                [],
                []
            ],
            _('Group Task History'),
            'group-image-history-table',
            true
        );
    }
    /**
     * Display Snapin History for Hosts in this Group
     *
     * @return void
     */
    public function groupSnapinHistory()
    {
        $this->renderHistoryTab(
            [
                _('Host Name'),
                _('Snapin Name'),
                _('Start Time'),
                _('Complete'),
                _('Duration'),
                _('Return Code'),
                _('Status')
            ],
            [
                [],
                [],
                [],
                [],
                [],
                [],
                []
            ],
            _('Group Snapin History'),
            'group-snapin-history-table',
            true
        );
    }
    /**
     * The live-count settings the group quick-task buttons need.
     *
     * One place, so the info card and the Overview pane confirm with the
     * same sentence. The raw format goes to the client too, so the
     * confirmation can show the count as it is after an add or remove.
     *
     * @param int $hostCount The count of hosts the task reaches on this
     *                       render (Group::targetHostIDs()).
     *
     * @return array
     */
    private function _quickTaskLive($hostCount)
    {
        return [
            'note' => 'group-host',
            'count' => (int)$hostCount,
            'format' => _('all %1$d hosts in group "%2$s"'),
            'name' => $this->obj->get('name')
        ];
    }
    /**
     * Dispatch anchor for the POST-only export ownership action.
     *
     * @return never
     */
    public function confirmorigin()
    {
        self::methodNotAllowed();
    }

    /**
     * Confirms export ownership of the selected groups.
     *
     * @return void
     */
    public function confirmoriginPost()
    {
        $this->confirmPeerExportOrigin();
    }

    /**
     * The group edit display method.
     *
     * @return void
     */
    public function edit()
    {
        // Read once: the note below and the quick-task confirmation both
        // want it, and getHostCount() is a query.
        $hostCount = (int)$this->obj->getHostCount();
        $this->notes = [
            _('Group') => $this->obj->get('name'),
            _('Export origin') => PeerExportOrigin::label('group', (int)$this->obj->get('id')),
            _('Members') => (string)$hostCount
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (anything
        // no control on this page can change) keep their server-rendered
        // value.
        // The Members count follows the host tab: see getHostsList().
        $this->noteSources = [
            _('Group') => '#group',
            _('Members') => ['assoc' => 'group-host']
        ];
        // Deploy and Multi-Cast, one click, from whichever tab is open.
        // Multi-Cast rather than Capture: capturing is a thing you do to
        // one machine, and a group is by definition more than one. Not a
        // style call -- deployPost() below throws "Groups cannot create
        // capture tasks" outright, so a Capture button here could only ever
        // produce a toast saying no. The list grid draws the same line on
        // ttIsAccess ('host' vs 'group').
        //
        // The member count goes in the confirmation, not just the name. A
        // group's size is the fact that decides whether you meant to press
        // this, and it is the one thing the button itself cannot show.
        //
        // The count is the hosts the task will reach, not every member
        // (#2384).
        $targetCount = count($this->obj->targetHostIDs());
        if ($targetCount > 0) {
            $this->noteActions = self::renderQuickTaskActions(
                'group',
                (int)$this->obj->get('id'),
                [TaskType::DEPLOY, TaskType::MULTICAST],
                // Built from the live array, so no finished sentence here.
                '',
                $this->_quickTaskLive($targetCount)
            );
        }
        // Where the Overview tab used to be (#2379): one click to this
        // group's summary on Groups -> Overview. Secondary: it navigates,
        // it does not act on the group.
        $this->noteActions = (string)$this->noteActions
            . ' <a class="btn btn-secondary btn-sm" href="?node=group&sub=overview&id='
            . (int)$this->obj->get('id') . '"><i class="fas fa-chart-pie"></i> '
            . _('Overview') . '</a>';
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'group-general',
            'generator' => function () {
                $this->groupGeneral();
            }
        ];

        // The Overview tab moved to Groups -> Overview (#2379); the info
        // card's Overview button opens it with this group selected.

        // Tasks
        $tabData[] = [
            'name' => _('Tasks'),
            'id' => 'group-tasks',
            'generator' => function () {
                $this->groupTasks();
            }
        ];

        // Associations
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Host Associations'),
                        'id' => 'group-host',
                        'generator' => function () {
                            $this->groupHosts();
                        }
                    ],
                    [
                        'name' => _('Printer Associations'),
                        'id' => 'group-printer',
                        'generator' => function () {
                            $this->groupPrinters();
                        }
                    ],
                    [
                        'name' => _('Snapin Associations'),
                        'id' => 'group-snapin',
                        'generator' => function () {
                            $this->groupSnapins();
                        }
                    ],
                    [
                        'name' => _('Software'),
                        'id' => 'group-software',
                        'generator' => function () {
                            $this->groupSoftware();
                        }
                    ],
                    [
                        'name' => _('Bundles'),
                        'id' => 'group-bundle',
                        'generator' => function () {
                            $this->groupBundles();
                        }
                    ],
                    ...(!Authorization::can('certificate.view') ? [] : [[
                        'name' => _('Client Certificates'),
                        'id' => 'group-certificate',
                        'generator' => function () {
                            $this->groupCertificates();
                        }
                    ]])
                ]
            ]
        ];

        // FOG Client settings.
        $tabData[] = [
            'tabs' => [
                'name' => _('Service Settings'),
                'tabData' => [
                    [
                        'name' => _('Client Settings'),
                        'id' => 'group-module',
                        'generator' => function () {
                            $this->groupModules();
                        }
                    ],
                    [
                        'name' => _('Power Management'),
                        'id' => 'group-powermanagement',
                        'generator' => function () {
                            $this->groupPowermanagement();
                        }
                    ]
                ]
            ]
        ];

        // Inventory
        $tabData[] = [
            'name' => _('Inventory'),
            'id' => 'group-inventory',
            'generator' => function () {
                $this->groupInventory();
            }
        ];

        // History Items
        //
        // Login History is gated on usertracking.view rather than group.view
        // -- the group form of the same split the host page carries. See
        // ADR 0023 and the note there.
        $historyTabs = [];
        if (Authorization::can('usertracking.view')) {
            $historyTabs[] = [
                'name' => _('Login History'),
                'id' => 'group-login-history',
                'generator' => function () {
                    $this->groupLoginHistory();
                }
            ];
        }
        $tabData[] = [
            'tabs' => [
                'name' => _('History Items'),
                'tabData' => array_merge($historyTabs, [
                    [
                        // Reads taskLog since imagingLog was retired, so it
                        // is every task's states, not only imaging runs
                        // (ADR 0022 decision 3). The card inside says the
                        // same thing.
                        'name' => _('Task History'),
                        'id' => 'group-imaging-history',
                        'generator' => function () {
                            $this->groupImageHistory();
                        }
                    ],
                    [
                        'name' => _('Snapin History'),
                        'id' => 'group-snapin-history',
                        'generator' => function () {
                            $this->groupSnapinHistory();
                        }
                    ]
                ])
            ]
        ];
        // Site
        $tabData[] = [
            'name' => _('Site'),
            'id' => 'group-site',
            'generator' => function () {
                $this->groupSite();
            }
        ];

        $this->renderEditTabs($tabData, $this->obj);
        // The task form modal goes after the tabs. Inside the Tasks pane it
        // was hidden whenever another tab was active, so the info card's
        // Deploy and Multi-Cast opened an invisible modal over a backdrop.
        echo $this->_taskModal;
        echo self::overviewListModal(['host'], _('No hosts in this group.'));
    }
    /**
     * Submit the edit function.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Group',
            'GROUP_EDIT',
            _('Group updated!'),
            _('Group Update Success'),
            _('Group Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'group-site':
                        $this->groupSitePost();
                        break;
                    case 'group-general':
                        $this->groupGeneralPost();
                        break;
                    case 'group-powermanagement':
                        $this->groupPowermanagementPost();
                        break;
                    case 'group-host':
                        $this->groupHostPost();
                        break;
                    case 'group-printer':
                        $this->groupPrinterPost();
                        break;
                    case 'group-snapin':
                        $this->groupSnapinPost();
                        break;
                    case 'group-software':
                        $this->groupSoftwarePost();
                        break;
                    case 'group-bundle':
                        $this->groupBundlePost();
                        break;
                    case 'group-certificate':
                        $this->groupCertificatePost();
                        break;
                    case 'group-module':
                        $this->groupModulePost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Group update failed!'));
                }
            }
        );
    }
    /**
     * The Deploy, Multi-Cast and Queue Task controls for the group list.
     *
     * FOGPage::process() picks this up, as for the host list. Every button
     * starts disabled; fog.group.list.js enables them when a group is ticked,
     * and opens the group task form. No Capture: deployPost() refuses it.
     *
     * @return array ['items' => array, 'modal' => string]
     */
    public function queueTaskActions()
    {
        $accordion = $this->taskTypeAccordion(
            ['group', 'both'],
            function ($TaskType) {
                return '<a href="#" class="taskitem queuetaskitem" '
                    . 'data-type="' . (int)$TaskType->id . '" '
                    . 'data-name="' . \Initiator::e($TaskType->name)
                    . '"><i class="fas fa-'
                    . \Initiator::e($TaskType->icon)
                    . ' fa-2x"></i><br/>'
                    . \Initiator::e($TaskType->name)
                    . '</a>';
            },
            'queueTaskAccordion',
            'GROUP_BASICTASKS_DATA',
            'GROUP_ADVANCEDTASKS_DATA'
        );

        $modal = self::queueTaskModal(
            _('Queue task on selected groups'),
            $accordion
        );

        return [
            'items' => array_merge(
                self::quickTaskItems('group.task', [TaskType::DEPLOY, TaskType::MULTICAST]),
                [self::queueTaskItem()]
            ),
            'modal' => $modal . $this->_groupTaskModal()
        ];
    }
    /**
     * The "Create new tasking" modal, which $.openGroupTaskForm() fills.
     *
     * The group edit page, the group list and Groups -> Overview each print it
     * once.
     *
     * @return string
     */
    private function _groupTaskModal()
    {
        $modalApprovalBtns = self::makeButton(
            'tasking-send',
            _('Create'),
            'btn btn-outline-secondary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'tasking-close',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        return self::makeModal(
            'task-modal',
            '<h4 class="card-title">'
            . _('Create new tasking')
            . '<span class="task-name"></span></h4>',
            '<div id="task-form-holder"></div>',
            $modalApprovalBtns,
            '',
            'success'
        );
    }
    /**
     * The group tasks items.
     *
     * @return void
     */
    public function groupTasks()
    {
        $taskModal = $this->_groupTaskModal();

        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $this->taskTypeTable(
            'group',
            ['group', 'both'],
            'GROUP_BASICTASKS_DATA',
            'GROUP_ADVANCEDTASKS_DATA'
        );
        // Printed by edit() after the tabs, not here: see $_taskModal. The
        // card footer held only the modal, so it went with it.
        $this->_taskModal = $taskModal;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Presents the hosts list table.
     *
     * @return void
     */
    public function getHostsList()
    {
        return $this->assocItemsList(
            'host',
            'groupassociation',
            'groupMembers',
            '`hosts`.`hostID`',
            '`groupMembers`.`gmHostID`',
            '`groupMembers`.`gmGroupID`',
            [
                [
                    'db' => 'groupAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            // The expression edit()'s Members note uses. The group page
            // counts through getHostCount(), not assocCount().
            (int)$this->obj->getHostCount()
        );
    }
    /**
     * Presents the printers list table.
     *
     * @return void
     */
    public function getPrintersList()
    {
        // ADR 0038: the group owns its printers now, so this is the same
        // plain association tab the host page uses. It replaces a custom
        // query that reduced every printer to how its MEMBER hosts covered
        // it (all/some/none plus an n-of-total badge) -- machinery whose
        // only job was to reconstruct, after the fact, what the group would
        // have looked like if it had ever owned anything.
        $this->assocItemsList(
            'printer',
            'groupprinterassociation',
            'groupPrinterAssoc',
            '`printers`.`pID`',
            '`groupPrinterAssoc`.`gpaPrinterID`',
            '`groupPrinterAssoc`.`gpaGroupID`',
            [
                [
                    'db' => 'groupAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Presents the selector for groups
     *
     * @return void
     */
    public function getPrintersSelect()
    {
        header('Content-tyep: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $printerID = trim((string)filter_input(INPUT_GET, 'printerID'));

        $printersAvail = Route::getIds('printer', false);
        if (!count($printersAvail ?: [])) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'content' => _('No printers available to assign'),
                    'disablebtn' => true
                ]
            ));
        }
        // getNames(): names() answers with its rows under a `data`
        // envelope, and this wants the rows. It raises on failure rather
        // than ending the page, as asValue() did.
        $printerNames = Route::getNames('printer');
        foreach ($printerNames as &$printer) {
            $printers[$printer->id] = $printer->name;
            unset($printer);
        }
        $printerSelector = self::selectForm(
            'printer',
            $printers,
            $printerID,
            true,
            '',
            true
        );
        // Which printer this group currently grants as the default. A host
        // that has chosen its own default still keeps it -- the group's
        // answer is only used when the host has none.
        $def = $this->_groupDefaultPrinter();
        if ($def < 1) {
            $defText = _('(none)');
        } else {
            $defText = isset($printers[$def])
                ? \Initiator::e($printers[$def])
                : ('#' . $def);
        }
        $hint = '<p class="form-text help-block-spaced">'
            . _('Group default:') . ' ' . $defText
            . '</p>';
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $hint . $printerSelector,
                'disablebtn' => false
            ]
        ));
    }
    /**
     * Presents the snapins list table.
     *
     * @return void
     */
    public function getSnapinsList()
    {
        // See getPrintersList() for why this is now a plain association tab.
        $this->assocItemsList(
            'snapin',
            'groupsnapinassociation',
            'groupSnapinAssoc',
            '`snapins`.`sID`',
            '`groupSnapinAssoc`.`gsaSnapinID`',
            '`groupSnapinAssoc`.`gsaGroupID`',
            [
                [
                    'db' => 'groupAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Returns the snapins this group grants, in run order.
     *
     * ADR 0038: the group owns the rows, so the order is read straight off
     * gsaSequence. Before the split there was nothing on the group to order,
     * so this had to intersect every member host's snapinAssoc rows to find
     * the ones they all shared and guess a starting order from the lowest
     * sequence any host happened to carry.
     *
     * @return void
     */
    public function getSnapinOrderList()
    {
        $data = [];
        $grants = Route::getList(
            'groupsnapinassociation',
            ['groupID' => $this->obj->get('id')],
            'AND',
            'sequence'
        );
        $snapinIDs = [];
        foreach ($grants as $grant) {
            $snapinIDs[] = (int)$grant->snapinID;
        }
        if (count($snapinIDs) > 0) {
            $names = [];
            $Snapins = Route::getList('snapin', ['id' => $snapinIDs]);
            foreach ($Snapins as $Snapin) {
                $names[(int)$Snapin->id] = $Snapin->name;
            }
            foreach ($snapinIDs as $sid) {
                // Same contract as the host tab: only list ids that resolve
                // to a real snapin (skip stale/0 associations).
                if (!isset($names[$sid])) {
                    continue;
                }
                $data[] = [
                    'id' => $sid,
                    'name' => $names[$sid]
                ];
            }
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(['data' => $data]));
    }
    /**
     * Presents the bundles list table.
     *
     * @return void
     */
    public function getBundlesList()
    {
        $this->assocItemsList(
            'bundle',
            'groupbundleassociation',
            'groupBundleAssoc',
            '`bundles`.`bID`',
            '`groupBundleAssoc`.`gbaBundleID`',
            '`groupBundleAssoc`.`gbaGroupID`',
            [
                [
                    'db' => 'groupAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Returns the bundles this group grants, in order (gbaSequence).
     *
     * @return void
     */
    public function getBundleOrderList()
    {
        $bundleIDs = [];
        $grants = Route::getList(
            'groupbundleassociation',
            ['groupID' => $this->obj->get('id')],
            'AND',
            'sequence'
        );
        foreach ($grants as $grant) {
            $bundleIDs[] = (int)$grant->bundleID;
        }
        $names = [];
        if (count($bundleIDs) > 0) {
            foreach (Route::getList('bundle', ['id' => $bundleIDs]) as $Bundle) {
                $names[(int)$Bundle->id] = (string)$Bundle->name;
            }
        }
        $data = [];
        foreach ($bundleIDs as $bundleID) {
            // Only ids that resolve to a real bundle are orderable.
            if (!isset($names[$bundleID])) {
                continue;
            }
            $data[] = ['id' => $bundleID, 'name' => $names[$bundleID]];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['data' => $data])
        );
    }
    /**
     * Returns the Software tab grid: the software this group grants, in run
     * order (gswaSequence), and the entries the Link modal can offer.
     *
     * A GET, so the 'get' prefix makes it view permission
     * (Authorization::_subToAction). A group has no parent, so there is no
     * resolver and no status: SoftwareGrid::groupRows() builds the rows.
     *
     * @return void
     */
    public function getSoftwareGrid()
    {
        $links = SoftwareGrid::links(
            Route::getList(
                'groupsoftwareassociation',
                ['groupID' => $this->obj->get('id')],
                'AND',
                'sequence'
            )
        );
        $software = SoftwareGrid::entries(Route::getList('software'));
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => SoftwareGrid::groupRows($links, $software),
                    'available' => SoftwareGrid::available(
                        $software,
                        array_column($links, 'id')
                    )
                ]
            )
        );
    }
    /**
     * Returns the module list as well as the associated
     * for the group being edited.
     *
     * @return void
     */
    public function getModulesList()
    {
        $moduleName = self::getGlobalModuleStatus();
        $keys = [];
        foreach ((array)$moduleName as $short_name => $bool) {
            if ($bool) {
                $keys[] = $short_name;
            }
        }
        $where = "`modules`.`short_name` IN ('"
            . implode("','", $keys)
            . "')";
        $join = [
            'LEFT OUTER JOIN `groupModuleAssoc` '
            . 'ON `modules`.`id` = `groupModuleAssoc`.`gmaModuleID` '
            . "AND `groupModuleAssoc`.`gmaGroupID` = '"
            . $this->obj->get('id')
            . "'"
        ];
        // Two states here, not the host tab's three. A grant is
        // presence-only: a group can turn a module on and cannot turn one
        // off, so there is no state column to surface (ADR 0038).
        $columns[] = [
            'db' => 'groupAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        $this->obj->getItemsList(
            'module',
            'groupmoduleassociation',
            $join,
            $where,
            $columns
        );
    }
    /**
     * The task form for the groups ticked on the list, two or more of them.
     *
     * The `deploy` prefix is the permission: Authorization::_subToAction()
     * answers group.task for it, as for deploy() itself. The body is deploy(),
     * run for the set.
     *
     * @return void
     */
    public function deployMulti()
    {
        $this->_deploySet = true;
        $this->deploy();
    }
    /**
     * Creates the tasking for the groups ticked on the list.
     *
     * The body is deployPost(), run for the set. See
     * _checkAccessAndReplaceObj().
     *
     * @return void
     */
    public function deployMultiPost()
    {
        $this->_deploySet = true;
        $this->deployPost();
    }
    /**
     * Checks access to the groups of this tasking and, for a set, REPLACES
     * $this->obj. Call it once, before any other work.
     *
     * For one group nothing changes: the group of the page was checked at
     * dispatch. For a set, the ids in `groupIDs` (comma separated, so that
     * max_input_vars cannot drop any) are checked for site scope, and
     * $this->obj becomes a group that is never saved. It holds the hosts of all
     * the groups, each host once, so a host in two groups gets one task and a
     * multicast gets one session. The hosts come from each group's
     * targetHostIDs(), never from the browser.
     *
     * So for a set, the GROUP_* hooks get an unsaved Group with no id.
     *
     * One refused id refuses the whole request.
     *
     * @param bool $idsOptional the set form may be fetched with a `count` and
     *                          no ids, when the ids are too many for the URL.
     *                          The post always names them.
     *
     * @throws \Exception when the list is empty, or an id is not a group
     *
     * @return int[] the checked group ids; [] for a form fetched by count
     */
    private function _checkAccessAndReplaceObj($idsOptional = false)
    {
        if (!$this->_deploySet) {
            return [(int)$this->obj->get('id')];
        }
        $posted = self::requestParam('groupIDs', '');
        if ('' === $posted && $idsOptional) {
            $count = (int)self::requestParam('count', 0);
            if ($count > 0) {
                $this->obj = self::_unsavedSet($count, []);
                return [];
            }
        }
        if ('' === $posted) {
            throw new \Exception(_('No groups are selected'));
        }
        if (!is_string($posted)) {
            throw new \Exception(_('Invalid group selected'));
        }
        $ids = [];
        foreach (explode(',', $posted) as $token) {
            if (!ctype_digit($token) || (int)$token < 1) {
                throw new \Exception(_('Invalid group selected'));
            }
            $ids[(int)$token] = (int)$token;
        }
        $ids = array_values($ids);
        Authorization::requirePageObjectScopeMass('group', $ids);
        $hosts = [];
        foreach ($ids as $groupID) {
            $Group = new Group($groupID);
            if (!$Group->isValid()) {
                throw new \Exception(_('A selected group does not exist'));
            }
            $hosts = array_merge($hosts, $Group->targetHostIDs());
        }
        $this->obj = self::_unsavedSet(
            count($ids),
            array_values(array_unique($hosts))
        );
        return $ids;
    }
    /**
     * The unsaved group that stands for a set of groups.
     *
     * @param int   $count how many groups
     * @param int[] $hosts their hosts, each once
     *
     * @return Group
     */
    private static function _unsavedSet($count, array $hosts)
    {
        return (new Group())
            ->set(
                'name',
                sprintf(
                    ngettext(
                        /* translators: %d is a number of groups */
                        '%d selected group',
                        '%d selected groups',
                        $count
                    ),
                    $count
                )
            )
            ->set('hosts', $hosts);
    }
    /**
     * Refuses Update firmware first unless every group allows it.
     *
     * @param int[] $groupIDs  the groups being tasked
     * @param bool  $scheduled whether the task is scheduled
     *
     * @return bool whether the task updates firmware first
     */
    private function _assertGroupsFirmwareFirst(array $groupIDs, $scheduled = false)
    {
        $firmwareFirst = false;
        foreach ($groupIDs as $groupID) {
            $firmwareFirst = $this->_assertFirmwareFirstAllowed(
                'group',
                $groupID,
                $scheduled
            );
        }
        return $firmwareFirst;
    }
    /**
     * Tasking for this group.
     *
     * @return void
     */
    public function deploy()
    {
        header('Content-type: application/json');
        global $type;
        global $id;

        try {
            if (!is_numeric($type) || $type < 1) {
                $type = 1;
            }

            $groupIDs = $this->_checkAccessAndReplaceObj(true);
            $TaskType = new TaskType($type);
            // A form fetched by count has no ids; the type is still checked.
            foreach ($groupIDs ?: [0] as $groupID) {
                Authorization::assertTaskType($type, 'group', $groupID);
            }

            $this->title = $TaskType->get('name')
                . ' '
                . $this->obj->get('name');

            $imagingTypes = $TaskType->isImagingTask();
            $iscapturetask = $TaskType->isCapture();
            $isdebug = $TaskType->isDebug();
            // The hosts the task reaches: the members the user can reach (#2384).
            $hosts = $this->obj->targetHostIDs();

            if (!$TaskType->isValid()) {
                throw new \Exception(_('Task type is invalid'));
            }
            // A form fetched by count knows no hosts yet: the post does.
            if (count($hosts ?: []) < 1 && [] !== $groupIDs) {
                throw new \Exception(_('There are no hosts to task'));
            }
            if ($iscapturetask) {
                throw new \Exception(_('Groups cannot create capture tasks'));
            }

            $labelClass = 'col-sm-3 col-form-label';

            // The image the form preselects for every host; 0 when the
            // members do not share one.
            $defaultID = '';
            if ($TaskType->isDeploy()) {
                $defaultID = self::sharedMemberImageID($hosts) ?: '';
            }

            // Shared with HostManagement::deploy() and deployMulti(); the
            // three forms differ only in which hosts they apply to.
            $fields = $this->taskingOptionFields(
                $type,
                $labelClass,
                (array)$hosts,
                (int)$defaultID
            );
            // A scheduled task row holds one host or one group, so a set of
            // groups cannot be scheduled.
            if (!$this->_deploySet) {
                $fields = self::fastmerge(
                    $fields,
                    $this->scheduleTypeFields($labelClass, $isdebug, $type)
                );
            }

            // A deploy or multicast task carries one image for every host
            // (#2213). The admin picks it, first in the form. The members'
            // image is preselected only when they all share one; otherwise
            // nothing is, so the admin has to choose. The hosts keep their
            // own assigned image either way.
            // isDeploy() covers Multi-Cast too.
            if ($TaskType->isDeploy()) {
                $imageSelect = $TaskType->isMulticast()
                    ? ImageManagement::multicastImageSelect($defaultID)
                    : (new ImageManager())->buildSelectBox($defaultID, 'image');
                $fields = self::fastmerge(
                    [
                        self::makeLabel(
                            $labelClass,
                            'image',
                            _('Image to deploy')
                        ) => str_replace(
                            '<select ',
                            '<select required ',
                            $imageSelect
                        )
                        . '<p class="form-text">'
                        . (
                            $this->_deploySet
                            ? _(
                                'Every host in these groups receives this image. '
                                . 'Each host keeps its own assigned image.'
                            )
                            : _(
                                'Every host in this group receives this image. '
                                . 'Each host keeps its own assigned image.'
                            )
                        )
                        . '</p>'
                    ],
                    $fields
                );
            }

            if ($TaskType->isMulticast()) {
                $fields[self::makeLabel($labelClass, 'archiveGeneration', _('Image generation'))]
                    = self::generationWhen(ImageManagement::multicastGenerationSelect());
            }

            // $buttons is echoed below, after the rendered fields. It was
            // passed here by reference while being neither initialized nor
            // rendered, so the argument this hook advertises did nothing and
            // said nothing. Empty by default -- the modal's own Create button
            // lives in its static footer, not in this fragment.
            $buttons = '';
            self::$HookManager->processEvent(
                'GROUP_CREATE_TASKING',
                [
                    'fields' => &$fields,
                    'buttons' => &$buttons,
                    'Group' => &$this->obj
                ]
            );
            $rendered = self::formFields($fields);
            unset($fields);
            ob_start();
            echo self::makeFormTag(
                '',
                'group-deploy-form',
                $this->formAction,
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            echo $rendered;
            echo $buttons;
            // The script adds the set's ids, from the selection.
            if ($this->_deploySet) {
                echo '<input type="hidden" name="scheduleType" value="instant">';
            }
            echo '</form>';
            $msg = json_encode(
                [
                    'msg' => ob_get_clean(),
                    'title' => _('Create task form success')
                ]
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
        } catch (\Exception $e) {
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Create task form fail')
                ]
            );
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The image every one of these hosts is assigned, or 0 when they do not
     * all share one.
     *
     * A host with no image counts as a different image, so its NULL or 0 is
     * kept. Group::doMembersHaveUniformImages() asks SQL COUNT(DISTINCT),
     * which skips NULL and would call a group with one imageless member
     * uniform (#2213). A pending host is left out: it is never tasked, so
     * the form's preselect and the one-click post see the same hosts.
     * Public so the host list's Multi-Cast form preselects the same way.
     *
     * @param array $hosts The host ids.
     *
     * @return int
     */
    public static function sharedMemberImageID(array $hosts)
    {
        // With no hosts, none, and the queries are not needed.
        if (!$hosts) {
            return 0;
        }
        $memberImages = [];
        $find = ['id' => $hosts, 'pending' => ['', 0]];
        foreach (Route::getList('host', $find) as $host) {
            $memberImages[(int)$host->imageID] = true;
        }
        $onlyImageID = (int)key($memberImages);
        if (1 !== count($memberImages) || $onlyImageID < 1) {
            return 0;
        }
        // A disabled image cannot be deployed, so it is not preselected for
        // a new task: buildSelectBox() keeps a selected item even when it is
        // disabled (so an edit form never drops the stored value), which
        // here would preselect an image the server then refuses.
        $enabled = Route::getList(
            'image',
            ['id' => $onlyImageID, 'isEnabled' => 1]
        );
        return count($enabled) > 0 ? $onlyImageID : 0;
    }
    /**
     * Actually creates the tasking.
     *
     * @return void
     */
    public function deployPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('GROUP_DEPLOY_POST');

        $serverFault = false;
        try {
            global $type;
            if (!is_numeric($type) || $type < 1) {
                $type = 1;
            }
            $groupIDs = $this->_checkAccessAndReplaceObj();
            foreach ($groupIDs as $groupID) {
                Authorization::assertTaskType($type, 'group', $groupID);
            }
            // Update firmware first needs the deploy permission above and
            // tasktype.30 (#2457). Refused before any task is created.
            $firmwareFirst = $this->_assertGroupsFirmwareFirst($groupIDs);
            // Host checks. Only the members the user can reach (#2384). With
            // none the query is not needed, and the task is refused below.
            $hosts = $this->obj->targetHostIDs();
            $find = [
                'id' => $hosts,
                'pending' => ['', 0]
            ];
            $hosts = count($hosts) > 0 ? Route::getIds(
                'host',
                $find
            ) : [];
            if (count($hosts ?: []) < 1) {
                throw new \Exception(_('No hosts available to be tasked'));
            }
            // Task Type setup
            $TaskType = new TaskType($type);
            if (!$TaskType->isValid()) {
                throw new \Exception(_('Task Type is invalid'));
            }

            // A deploy or multicast task carries the image the admin picked
            // (#2213), so the hosts' own images no longer matter to it, and
            // the old "All hosts must have the same image assigned" refusal
            // is gone. isDeploy() covers Multi-Cast too. Only the other
            // imaging types (a capture) still need at least one host with an
            // image; Wake-Up, Inventory and the rest of the non-imaging types
            // need none.
            $imageID = 0;
            // Null for the Current copy. Only an instant task has another.
            $archiveGeneration = null;
            if ($TaskType->isDeploy()) {
                $imageID = (int)filter_input(INPUT_POST, 'image');
                // The image is the admin's choice for a group task, so none
                // posted is refused rather than guessed from the members.
                if ($imageID < 1) {
                    throw new \Exception(_('Select an image to deploy'));
                }
                // The id comes from the browser: checked like the image page.
                Authorization::requirePageObjectScope('image', $imageID);
                if (WimEdition::isUnicastDeploy($TaskType)) {
                    WimEdition::requirePageMayDeploy([$imageID]);
                }
            } elseif ($TaskType->isImagingTask()) {
                $imaged = 0;
                foreach (Route::getList('host', ['id' => $hosts]) as $host) {
                    if ($host->imageID) {
                        ++$imaged;
                    }
                }
                if ($imaged < 1) {
                    throw new \Exception(_('No hosts are assigned an image'));
                }
            }

            $generationChoice = self::requestParam('archiveGeneration', 'current');
            if ('current' !== $generationChoice && '' !== $generationChoice
                && 'instant' !== self::requestParam('scheduleType', 'instant')
            ) {
                throw new \Exception(_('Archived multicast requires an immediate task'));
            }
            if ($TaskType->isMulticast() && 'current' !== $generationChoice && '' !== $generationChoice) {
                Authorization::requirePageObjectScope('image', $imageID);
            }

            // Password reset setup
            $passreset = trim(
                (string)filter_input(INPUT_POST, 'account')
            );
            if (TaskType::PASSWORD_RESET == $type
                && !$passreset
            ) {
                throw new \Exception(_('Password reset requires a user account'));
            }

            // Snapin setup
            $enableSnapins = (int)filter_input(INPUT_POST, 'snapin');
            if (0 === $enableSnapins) {
                $enableSnapins = -1;
            }
            if (TaskType::DEPLOY_NO_SNAPINS === $type || $enableSnapins < -1) {
                $enableSnapins = 0;
            }
            $snapinAbortOnFailure = isset($_POST['snapinAbortOnFailure']);

            // Cancel queued snapins before a capture (forum 18325). A
            // scheduled task stores it in stCancelSnapins.
            $cancelSnapins = isset($_POST['cancelSnapins']);

            // Generic setup
            $imagingTasks = $TaskType->isImagingTask();
            $taskName = sprintf(
                '%s Task',
                $TaskType->get('name')
            );

            // Shutdown setup
            $enableShutdown = isset($_POST['shutdown']);

            // Debug setup
            $enableDebug = false;
            $debug = isset($_POST['debug']);
            $isdebug = isset($_POST['isDebugTask']);
            if ($debug || $isdebug) {
                $enableDebug = true;
            }

            // WOL Setup
            $wol = false;
            $wolon = isset($_POST['wol']);
            if (TaskType::WAKE_UP == $type || $wolon) {
                $wol = true;
            }

            // Schedule Type setup + Delayed/Cron checks.
            [
                'scheduleType' => $scheduleType,
                'scheduleDeployTime' => $scheduleDeployTime,
                'min' => $min,
                'hour' => $hour,
                'dom' => $dom,
                'month' => $month,
                'dow' => $dow
            ] = $this->validateScheduleType();
            // A scheduledTasks row holds one host or one group.
            if ($this->_deploySet && 'instant' !== $scheduleType) {
                throw new \Exception(
                    _('A task for several groups cannot be scheduled')
                );
            }
            $this->_assertGroupsFirmwareFirst(
                $groupIDs,
                $scheduleType != 'instant'
            );

            // The multicast IP family (#2152). A scheduled task cannot hold
            // one, so a non-Auto family is refused there.
            $family = self::multicastFamilyFor(
                filter_input(INPUT_POST, 'mcastFamily'),
                $TaskType->isMulticast(),
                $scheduleType
            );

            // Task Type Imaging Checks
            if ($TaskType->isImagingTask()) {
                if ($TaskType->isCapture()) {
                    throw new \Exception(_('Groups cannot create capture tasks'));
                }
            }

            // The hosts the admin kept in the conflict dialog. A schedule has
            // no column for them, and must not run on the whole group.
            $selection = filter_input(INPUT_POST, 'targetHostIds');
            if (null !== $selection && 'instant' !== $scheduleType) {
                throw new \Exception(
                    _('A scheduled task runs on every host of the group. To leave hosts out, start the task now.')
                );
            }
            // A scheduled task splits at run time, not here (#2466).
            $speedSplit = 'keep';
            $speedCounts = ['slow' => 0, 'total' => 0];
            // Actually create tasking
            if ($scheduleType == 'instant') {
                // getItem(), not indiv(): a deleted task type used to end the
                // response with a 404 rather than report it. Refs ADR 0011.
                $tasktype = Route::getItem('tasktype', $type);
                if (!$tasktype) {
                    throw new \Exception(
                        sprintf(
                            _('Task type %d is missing from this server.'),
                            $type
                        )
                    );
                }
                // Member hosts that already hold an active task are skipped
                // by createImagePackage(). Make that visible (#2213): with no
                // choice posted, answer 409 and list them so the admin can
                // cancel their queued tasks or leave them out.
                $conflictMode = (string)filter_input(INPUT_POST, 'conflicts');
                // The two choices for all busy hosts are the answer to the
                // dialog, so the native path below takes them.
                $reportConflicts = '' === $conflictMode
                    && '1' === filter_input(INPUT_POST, 'reportTaskConflicts');
                if (!in_array($conflictMode, ['', 'replace', 'exclude'], true)) {
                    throw new \Exception(
                        _('Invalid choice for hosts that already have a task')
                    );
                }
                // The answer to the speed split 409 below (#2391). None
                // posted asks; keep or apply answers; anything else refuses.
                [$speedSplit, $slowHostIDs] = self::speedSplitAnswer();
                // A group set to split slow hosts automatically (#2466) is
                // not asked: 'auto' applies the rule. A posted answer wins.
                if ('ask' === $speedSplit && $this->obj->get('autoSpeedSplit')) {
                    $speedSplit = 'auto';
                }
                $selected = null === $selection ? null : json_decode((string)$selection);
                if (null !== $selection && !is_array($selected)) {
                    throw RouteProblem::message(_('Select valid host IDs.'), 400);
                }
                $targets = TaskConflicts::targets($this->obj->targetHostIDs(), $selected);
                // Imaging types only: the others never skip a host, so there
                // is nothing to choose.
                // $imagingTasks comes from the TaskType object: $tasktype
                // is getItem()'s plain object and has no methods.
                $conflicts = $imagingTasks && !$reportConflicts
                    ? $this->obj->getTaskConflicts((array)$tasktype->initIDs)
                    : [];
                $conflicts = array_values(array_filter(
                    $conflicts,
                    static fn ($conflict) => in_array((int)$conflict['hostID'], array_map('intval', $targets), true)
                ));
                $canReplace = Authorization::can('task.task');
                if ($conflicts && '' === $conflictMode) {
                    $conflictCode = HTTPResponseCodes::HTTP_CONFLICT;
                    $conflictHook = 'GROUP_DEPLOY_FAIL';
                    $conflictMsg = json_encode(
                        [
                            'error' => sprintf(
                                $this->_deploySet
                                ? ngettext(
                                    /* translators: %d is a number of hosts */
                                    '%d host in these groups already has a task',
                                    '%d hosts in these groups already have a task',
                                    count($conflicts)
                                )
                                : ngettext(
                                    /* translators: %d is a number of hosts */
                                    '%d host in this group already has a task',
                                    '%d hosts in this group already have a task',
                                    count($conflicts)
                                ),
                                count($conflicts)
                            ),
                            'title' => _('Some hosts already have a task'),
                            'conflicts' => $conflicts,
                            'canReplace' => $canReplace,
                            'labels' => [
                                'heading' => _('These hosts already have a task and are not included. Choose what to do with them.'),
                                'host' => _('Host'),
                                'task' => _('Task'),
                                'state' => _('State'),
                                'runningNote' => _('Running: this task will not be canceled'),
                                'replace' => _('Cancel their queued tasks and include them'),
                                'exclude' => _('Leave them out'),
                                'stop' => _('Stop')
                            ]
                        ]
                    );
                    $this->jsonHookResponse(
                        [
                            'Group' => &$this->obj,
                            'hook' => &$conflictHook,
                            'code' => &$conflictCode,
                            'msg' => &$conflictMsg,
                            'serverFault' => &$serverFault
                        ],
                        $conflictHook
                    );
                }
                $leftOut = [];
                $replaceTaskIDs = [];
                if ('replace' === $conflictMode) {
                    // The same permission Task Management's cancel needs.
                    if (!$canReplace) {
                        throw new \Exception(
                            _('You may not cancel tasks'),
                            HTTPResponseCodes::HTTP_FORBIDDEN
                        );
                    }
                    // Only a queued task is replaced. A running one stays,
                    // and createImagePackage() leaves its host out. It
                    // cancels the queued ones itself, past its checks.
                    $replaceTaskIDs = Group::replaceableTaskIDs($conflicts);
                    foreach ($conflicts as $conflict) {
                        if (!$conflict['cancelable']) {
                            $leftOut[] = $conflict['hostName'];
                        }
                    }
                } elseif ('exclude' === $conflictMode) {
                    $leftOut = array_column($conflicts, 'hostName');
                }
                // Filled by reference. $this->obj is untyped, so phpstan
                // cannot see the write without this.
                /** @var array<int> $leftOutIDs */
                $leftOutIDs = [];
                // Kept for the automatic split's message below (#2466).
                $archiveGeneration = HostManagement::archiveGenerationFor(
                    self::requestParam('archiveGeneration', 'current'),
                    false,
                    $TaskType->isMulticast()
                );
                $create = function (?callable $guard = null) use (
                    $archiveGeneration,
                    $cancelSnapins,
                    $enableDebug,
                    $enableShutdown,
                    $enableSnapins,
                    $family,
                    $firmwareFirst,
                    $imageID,
                    $passreset,
                    $replaceTaskIDs,
                    $reportConflicts,
                    $selected,
                    $slowHostIDs,
                    $snapinAbortOnFailure,
                    $speedSplit,
                    $targets,
                    $taskName,
                    $tasktype,
                    $wol,
                    &$leftOutIDs
                ) {
                    return $this->obj->createImagePackage(
                        $tasktype,
                        $taskName,
                        $enableShutdown,
                        $enableDebug,
                        $enableSnapins,
                        true,
                        self::$FOGUser->get('name'),
                        $passreset,
                        false,
                        $wol,
                        false,
                        $snapinAbortOnFailure,
                        0,
                        0,
                        $cancelSnapins,
                        $family,
                        $imageID,
                        $replaceTaskIDs,
                        $leftOutIDs,
                        // The admin's answer to the 409 below, which asks before
                        // a multicast deploy makes one session per storage group
                        // (#2313). Re-posted with the conflicts choice above.
                        '1' === (string)filter_input(
                            INPUT_POST,
                            'splitByStorageGroup'
                        ),
                        // Asks, then re-posted with the conflicts choice and the
                        // storage group confirmation above.
                        $speedSplit,
                        $slowHostIDs,
                        $firmwareFirst,
                        $archiveGeneration,
                        $reportConflicts || null !== $selected ? $targets : null,
                        $guard
                    );
                };
                $made = $reportConflicts
                    ? TaskConflicts::admit($targets, $tasktype, true, $create)
                    : $create();
                // Hosts whose task checked in before the cancel ran were
                // left out too.
                foreach ($conflicts as $conflict) {
                    if (in_array((int)$conflict['hostID'], $leftOutIDs, true)) {
                        $leftOut[] = $conflict['hostName'];
                    }
                }
                $leftOut = array_values(array_unique($leftOut));
                $speedCounts = Group::speedSplitCounts($made);
            } else {
                // The task runs later on every member, with no user, so a
                // user whose sites do not hold every member cannot schedule
                // one (#2384). Before the row is saved.
                $this->obj->assertScheduleInScope();
                // A schedule cannot hold a split confirmation, so a
                // multicast whose hosts use several storage groups is
                // refused now, before the row is saved. The scheduler would
                // skip it at every run otherwise (#2313).
                $schedType = Route::getItem('tasktype', $type);
                if ($schedType) {
                    $this->obj->assertScheduledMulticastUsesOneGroup(
                        $schedType,
                        $imageID
                    );
                }
                $ScheduledTask = (new ScheduledTask())
                    ->set('taskTypeID', $type)
                    ->set('name', $taskName)
                    ->set('hostID', $this->obj->get('id'))
                    ->set('shutdown', $enableShutdown)
                    ->set('other1', (int)$snapinAbortOnFailure)
                    ->set('other2', $enableSnapins)
                    ->set('type', $scheduleType == 'single' ? 'S' : 'C')
                    ->set('isGroupTask', 1)
                    // The image every host receives (#2213); NULL for a task
                    // type that does not pick one: stImageID has a foreign
                    // key to images, and 0 is no image.
                    ->set('imageID', $imageID > 0 ? $imageID : null)
                    ->set('other3', self::$FOGUser->get('name'))
                    ->set('isActive', 1)
                    ->set('other4', $wol)
                    ->set('cancelSnapins', (int)$cancelSnapins);
                if ($scheduleType == 'single') {
                    $ScheduledTask->set(
                        'scheduleTime',
                        $scheduleDeployTime->getTimestamp()
                    );
                } elseif ($scheduleType == 'cron') {
                    $ScheduledTask
                        ->set('minute', $min)
                        ->set('hour', $hour)
                        ->set('dayOfMonth', $dom)
                        ->set('month', $month)
                        ->set('dayOfWeek', $dow);
                }
                if (!$ScheduledTask->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Failed to create scheduled task'));
                }
            }
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'GROUP_DEPLOY_SUCCESS';
            $okMsg = _('Create tasking succeeded');
            // Name the hosts left out. The toast sets this as text, not
            // HTML, so the names go in raw.
            if (!empty($leftOut)) {
                $okMsg .= ' ' . sprintf(
                    _('Left out %d hosts that already have a task: %s'),
                    count($leftOut),
                    implode(', ', $leftOut)
                );
            }
            // An automatic split is never silent (#2466). Only 'auto' can
            // make a slow session without the admin's answer; after an
            // answer the admin already knows.
            if ('auto' === $speedSplit && $speedCounts['slow'] > 0) {
                $okMsg .= ' ' . sprintf(
                    _('Slow hosts were split into their own session automatically: %1$d of %2$d hosts.'),
                    $speedCounts['slow'],
                    $speedCounts['total']
                );
            }
            $msg = json_encode(
                [
                    'msg' => $okMsg,
                    'title' => _('Create Task Success')
                ] + self::wakeWarning(
                    WimReadiness::taskWarning(
                        // An archived generation is Partclone and runs in FOS.
                        null === $archiveGeneration ? [$imageID] : [],
                        false
                    )
                )
            );
        } catch (RouteProblem $e) {
            $code = $e->getCode();
            $hook = 'GROUP_DEPLOY_FAIL';
            $msg = TaskConflicts::webReply($e, true);
        } catch (MulticastSplitRequired $e) {
            // The hosts span storage groups and nothing was created. Answer
            // 409 with the groups, so the browser asks, then posts again
            // with splitByStorageGroup=1 (#2313).
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $hook = 'GROUP_DEPLOY_FAIL';
            $msg = self::multicastSplitBody($e);
        } catch (MulticastSpeedSplitSuggested $e) {
            // Some hosts are much slower and nothing was created. Answer 409
            // with the hosts, so the browser asks, then posts again with
            // speedSplit=keep or apply (#2391).
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $hook = 'GROUP_DEPLOY_FAIL';
            $msg = self::multicastSpeedSplitBody($e);
        } catch (\Exception $e) {
            // Before the status: a server fault sets $serverFault here.
            $error = self::taskFailureText($e, $serverFault);
            // 403 for a task type the role may not start.
            $code = self::failureCode($e, $serverFault);
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                $code = MulticastSession::busyStatus();
            }
            $hook = 'GROUP_DEPLOY_FAIL';
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => _('Create Task Fail')
                ]
            );
        }

        $this->jsonHookResponse(
            [
                'Group' => &$this->obj,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Get the login history for hosts in this group
     *
     * @return void
     */
    public function getLoginHist()
    {
        $this->renderHistoryData($this->obj->get('hosts'), 'usertracking', true);
    }
    /**
     * Get the image history for hosts in this group.
     *
     * @return void
     */
    public function getImageHist()
    {
        // taskLog since imagingLog was retired -- see the host page's
        // equivalent and ADR 0022 decision 3.
        $this->renderHistoryData($this->obj->get('hosts'), 'tasklog', true);
    }
    /**
     * Gets the snapin history for hosts in this group.
     *
     * @return void
     */
    public function getSnapinHist()
    {
        $this->renderSnapinHistoryData($this->obj->get('hosts'), true);
    }

    /**
     * Presents the site tab.
     *
     * @return void
     */
    public function groupSite()
    {
        $this->renderSiteTab('group', $this->obj);
    }
    /**
     * Updates the site.
     *
     * @return void
     */
    public function groupSitePost()
    {
        $this->siteTabPost('group', $this->obj);
    }
}
