<?php
/**
 * Presents many defaults for the pages and is
 * the calling point by all other page items.
 *
 * PHP version 7.4+
 *
 * @category FOGPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Agent\Enrollment;
use FOG\Auth\Authorization;
use FOG\Boot\WakeOnLan;
use FOG\Client\RegisterClient;
use FOG\Exception\DuplicateKey;
use FOG\Exception\MacTie;
use FOG\Items\BootFile;
use FOG\Items\BootPin;
use FOG\Items\Bundle;
use FOG\Items\Certificate;
use FOG\Items\Group;
use FOG\Items\HardwareModel;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\PxeMenuPassword;
use FOG\Items\RecycleBin;
use FOG\Items\Site;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Items\User;
use FOG\Managers\HostManager;
use FOG\Managers\PowerManagementManager;
use FOG\Managers\UserPrefManager;
use FOG\Net\NodeCertIssuer;
use FOG\Pages\ImageManagement;
use FOG\Pages\ReportManagement;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Router\RouteEntityDelete;
use FOG\Router\RouteResponse;
use FOG\Service\BootFileProbe;
use FOG\Service\NodeWrites;
use FOG\Util\PasswordPolicy;
use FOG\Util\PeerExportOrigin;
use FOG\Util\StoragePools;
use FOG\Util\UploadLimit;
use FOG\Util\WimEdition;

/**
 * Presents many defaults for the pages and is
 * the calling point by all other page items.
 *
 * @category FOGPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGPage extends FOGBase
{
    use FOGPageRender;
    use FOGPagePost;
    /**
     * How many days an Overview page's imaging runs chart covers, today
     * included. Shared by the Overview pages; overviewImagingKinds() reads it.
     *
     * @var int
     */
    const OVERVIEW_CHART_DAYS = 30;
    /**
     * Core menu nodes that render at the top of the sidebar's Resources
     * section instead of under a heading of the main menu.
     */
    const RESOURCE_NODES = ['license'];
    /**
     * Sub menu entries of a node that open a page of ANOTHER node:
     * node => [menu key => [target node, target sub]].
     *
     * The key still resolves its permission through the node that lists it
     * (Authorization::resolvePagePermission($node, $key)). The menu links to
     * the target directly, and the parent node stays open while the target
     * node is on screen. A redirect cannot do this: it would leave
     * Common.node on the old node.
     */
    const MENU_SUB_NODE = [
        'hardwaremodel' => [
            'manufacturers' => ['hardwaremanufacturer', 'list']
        ]
    ];
    /**
     * The nodes whose list page has an Add button that opens the form of
     * sub=add in a dialog. The sidebar has no Create New entry for them (#4219).
     */
    const LIST_ADD_NODES = [
        'host', 'group', 'image', 'snapin', 'printer', 'software', 'bundle',
        'user', 'usergroup', 'role', 'site', 'storagegroup', 'storagenode',
        'syncpath', 'regprofile', 'winpe', 'ipxe', 'certificate'
    ];
    /**
     * The user preference with the sections of the side menu that the user
     * closed: their keys, with commas between them (#4238). fog.common.js
     * writes it.
     */
    const MENU_CLOSED_PREF = 'menu.closed';
    /**
     * The keys of the two sections that are in the page shell
     * (management/other/index.php), not in _menuSections().
     */
    const SHELL_SECTIONS = ['pluginoptions', 'resources'];
    /**
     * The keys of the closed sections. buildMainMenuItems() reads them.
     *
     * @var array
     */
    private static $_closedSections = [];
    /**
     * How many rows importText() checks for a restricted caller at one time,
     * before it imports any row. A property, not a constant, because a test
     * lowers it to use a small chunk.
     *
     * @var int
     */
    protected static $importCheckChunkRows = 500;
    /**
     * Name of the page
     *
     * @var string
     */
    public $name = '';
    /**
     * Node of the page
     *
     * @var string
     */
    public $node = '';
    /**
     * ID of the page
     *
     * @var string
     */
    public $id = 'id';
    /**
     * Title for segment
     *
     * @var string
     */
    public $title;
    /**
     * Whether this page's grid lets you select and act on rows.
     *
     * The toolbar used to decide by NODE NAME -- a hardcoded list of
     * ['plugin', 'task', 'activity', 'audit'] that a read-only page had to
     * be added to, and which the next one silently was not: Agent Activity
     * shipped drawing a red "Delete selected" over a grid whose own JS sets
     * `select: false` and whose table has no delete route anywhere in FOG
     * (ADR 0021 Decision 8).
     *
     * A page says what it is instead of the toolbar guessing from its URL.
     * The pages that were in that list set this false, and so does any page
     * added later -- forgetting it now means the buttons appear, which is
     * visible, rather than a name missing from a list nobody reads.
     *
     * This is the PHP half. Select All / Deselect All are DataTables Buttons
     * and are dropped by registerTable() when a table passes
     * `select: false`, which is the same statement made in the layer that
     * owns those buttons.
     *
     * @var bool
     */
    public $selectable = true;
    /**
     * The sub that this page's "Delete selected" posts to.
     *
     * process() draws the button for a user whom that post accepts. A page
     * whose list script posts somewhere else names that sub here. Empty: the
     * page has no "Delete selected".
     *
     * @var string
     */
    public $deleteSub = 'deletemulti';
    /**
     * Set while tabFields() renders an edit page for a user who cannot edit,
     * and while drawEditLocked() draws:
     * makeButton() and makeSplitButton() then hide the buttons that write.
     *
     * Covered: a button inside a tab of an edit page whose id ends in -send,
     * -save or -remove, or is in EDIT_LOCKED_BUTTONS.
     * Not covered: a -create-send button and tasking-send (both post to
     * another page), the Remove of a hardware model rule or a manufacturer
     * alias (each needs delete, not edit), any other id, a button drawn outside tabFields(), and a
     * control that is not a button.
     *
     * @var bool
     */
    private static $_editLocked = false;
    /**
     * The buttons of an edit tab that post to sub=edit, or open the form that
     * does, and whose id does not end in -send, -save or -remove. The node
     * pin and report key buttons post to their own subs, which also need edit.
     *
     * @var array
     */
    const EDIT_LOCKED_BUTTONS = [
        'ad-clear',
        'approve-report-key',
        'clear-node-key',
        'confirm-node-pin',
        'deletepowermanagementConfirm',
        'macaddress-add',
        'macaddress-table-delete',
        'macaddress-table-update-image',
        'ondemandCreateBtn',
        'pm-delete',
        'powermanagement-delete',
        'read-node-pin',
        'regenerate-node-key',
        'scheduleBtn',
        'scheduleCreateBtn',
        'storagenode-addresses-add'
    ];
    /**
     * The menu (always display)
     *
     * @var array
     */
    public $menu = [];
    /**
     * The submenu (Object displayed menus)
     *
     * @var array
     */
    public $subMenu = [];
    /**
     * Additional notes for object
     *
     * @var array
     */
    public $notes = [];
    /**
     * Which form control, if any, each info-card note mirrors.
     *
     * Keyed by the same label as $notes. A value is either a CSS selector for
     * the control, or ['sel' => selector, 'on' => label, 'off' => label] for a
     * checkbox. Purely presentational: renderInfoCard() emits them as data-
     * attributes and the shared JS repaints that note as the control changes,
     * so the card stops disagreeing with the form the moment you edit a field.
     * A note with no control has another key: see noteSourceAttrs().
     * A note with no entry here simply stays at its server-rendered value.
     *
     * @var array
     */
    public $noteSources = [];
    /**
     * Pre-rendered action buttons for the info card, or ''.
     *
     * Sits to the right of the notes in the same card. Built by a page's
     * edit() -- renderQuickTaskActions() is the only builder today -- and
     * echoed by renderInfoCard(). A string rather than a spec array because
     * the only thing the renderer does with it is echo it, and the pages
     * that set it are already building markup with makeButton().
     *
     * @var string
     */
    public $noteActions = '';
    /**
     * Table header data
     *
     * @var array
     */
    public $headerData = [];
    /**
     * Table data
     *
     * @var array
     */
    public $data = [];
    /**
     * Table atts
     *
     * @var array
     */
    public $atts = [];
    /**
     * Attributes such as class, id, etc...
     *
     * @var array
     */
    public $attributes = [];
    /**
     * Pages that contain objects
     *
     * @var array
     */
    public $PagesWithObjects = [
        'user',
        'host',
        'group',
        'image',
        'module',
        'ipxe',
        'winpe',
        'storagenode',
        'storagegroup',
        'syncpath',
        'snapin',
        'software',
        'bundle',
        'certificate',
        'regprofile',
        'hardwaremodel',
        'hardwaremanufacturer',
        'plugin',
        'printer',
        'task',
        'role',
        'site',
        'usergroup'
    ];
    /**
     * The items table
     *
     * @var string
     */
    protected $databaseTable = '';
    /**
     * The items table field and common names
     *
     * @var array
     */
    protected $databaseFields = [];
    /**
     * The items required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [];
    /**
     * The items additional fields
     *
     * @var array
     */
    protected $additionalFields = [];
    /**
     * The forms action placeholder
     *
     * @var string
     */
    public $formAction = '';
    /**
     * The forms method/action
     *
     * @var string
     */
    protected $formPostAction = '';
    /**
     * The items caller class
     *
     * @var string
     */
    protected $childClass = '';
    /**
     * The entity this page is acting on -- an instance of $childClass,
     * assigned in _init().
     *
     * Declared because it was previously created on the fly: PHP 8.2
     * deprecates dynamic properties and PHP 9 makes them an error, and
     * every page construction was hitting that. Deliberately left without
     * a native type -- _init() calls unset($this->obj) when the id does
     * not resolve, and a typed property would then throw on read rather
     * than warning, which is a different behavior from the one this code
     * has always had.
     *
     * @var mixed
     */
    protected $obj;
    /**
     * The report place holder
     *
     * @var string
     */
    protected $reportString = '';
    /**
     * Is the title enabled
     *
     * @var bool
     */
    protected $titleEnabled = true;
    /**
     * The request
     *
     * @var array
     */
    protected $request = [];
    /**
     * CSV Place holder
     *
     * @var string
     */
    protected static $csvfile = '';
    /**
     * Inventory csv head
     *
     * @var string
     */
    protected static $inventoryCsvHead = '';
    /**
     * Per-request cache of association configs, keyed by child class.
     *
     * @var array
     */
    protected static $associationConfigs = [];
    /**
     * Per-request cache of id/name lookup maps, keyed by "class|namefield".
     *
     * @var array
     */
    protected static $associationMaps = [];
    /**
     * Per-request bulk cache of resolved association names for export, keyed
     * [childClass][label][parentId] => [name, ...]. Populated by
     * primeAssociationExport() so buildAssociationString() can emit a row's
     * associations without hydrating the object or running per-row queries.
     *
     * @var array
     */
    protected static $associationExportCache = [];
    /**
     * Tracks which [childClass][label] pairs have been bulk-primed for export.
     * A primed label is read from the cache (an absent parent simply has no
     * associations); a non-primed label falls back to the per-row get path.
     *
     * @var array
     */
    protected static $associationExportPrimed = [];
    /**
     * Holder for lambda function
     */
    protected static $returnData;
    /**
     * Collapse box display.
     *
     * @var string
     */
    protected static $FOGCollapseBox;
    /**
     * Expand box display.
     *
     * @var string
     */
    protected static $FOGExpandBox;
    /**
     * Close box display.
     *
     * @var string
     */
    protected static $FOGCloseBox;
    protected $templates;

    /**
     * Answers a request naming an object that could not be loaded.
     *
     * A browser gets exactly what it always got: a redirect to the node's list
     * page. An XHR gets a 404 and a JSON body naming the problem.
     *
     * The distinction matters because jQuery follows a redirect transparently,
     * so an AJAX caller never sees the 308 -- it sees the list page's HTML (or,
     * for the sub-endpoints that emit nothing before redirecting, an empty
     * body) arriving where it asked for JSON. A DataTable can then report only
     * "DataTables warning: table id=... - Ajax error", which says nothing about
     * what went wrong, and $.apiCall's error handler has no responseJSON to
     * raise a message from at all. The 'error' key is the shape
     * $.notifyFromAPI already reads, so every existing caller surfaces this as
     * an error toast without being changed.
     *
     * Deliberately keyed on self::$ajax (the X-Requested-With header jQuery
     * sets) rather than on a list of known JSON subs: a sub added later gets
     * the right behavior without anyone remembering to register it.
     *
     * @param string $node the node whose list page a browser is sent to
     * @param mixed  $id   the id that could not be resolved
     *
     * @return void
     */
    protected static function objectNotFound($node, $id)
    {
        if (self::$ajax) {
            header('Content-type: application/json');
            self::jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'title' => _('Not Found'),
                        'error' => sprintf(
                            _('No %1$s exists with ID %2$s'),
                            $node,
                            (string)$id
                        )
                    ]
                )
            );
        }
        self::redirect("../management/index.php?node={$node}");
    }
    /**
     * Does this sub act on ONE object, named by an id in the URL?
     *
     * EXACT, not a substring, and that is the whole of this method. The
     * constructor asked `false !== stripos($sub, 'edit')`, which is true of
     * every sub whose name merely CONTAINS the word -- and the two the mass
     * edit feature added do:
     *
     *     stripos('masseditform', 'edit') === 4
     *     stripos('massedit', 'edit')     === 4
     *
     * Both act on a selection POSTed in the body and have no id by design, so
     * the guard fired on every use and answered 404 `No host exists with ID`
     * with nothing after "ID" -- the id it was complaining about did not
     * exist because there was never meant to be one. The modal that fetches
     * the form sat on "Loading, please wait..." for as long as it was left
     * open, because a 404 is not the shape its success handler reads.
     *
     * Mass edit therefore could not work at all on a running server, in
     * either half: the form fetch AND the apply were both refused before
     * either handler ran. Nothing in the suite could see it, because every
     * gate on that feature tests a handler or a builder directly and this
     * guard is upstream of both.
     *
     * A method rather than an inline comparison so the rule can be executed
     * by a test against the sub names that actually exist, rather than
     * grepped for. `sub=edit` is the only object sub in the tree -- 27 URLs
     * spell it, and nothing else containing "edit" is an object page.
     * A request can also name its handler (sub=editPost). With no id that
     * would create an object, with only the permission to edit.
     *
     * FOGPageManager decodes the sub once more, after the page is made.
     *
     * @param mixed $sub the sub from the request
     *
     * @return bool
     */
    protected static function subNeedsObjectID($sub)
    {
        return 1 === preg_match('/^edit(?:ajax|post)*$/iD', trim(urldecode((string)$sub)));
    }
    /**
     * Initializes the page class
     *
     * @param mixed $name name of the page to initialize
     *
     * @return void
     */
    public function __construct($name = '')
    {
        parent::__construct();
        self::$FOGCollapseBox = self::makeButton(
            '',
            '<i class="fas fa-minus"></i>',
            'btn btn-tool',
            'data-lte-toggle="card-collapse"'
        );
        self::$FOGExpandBox = self::makeButton(
            '',
            '<i class="fas fa-plus"></i>',
            'btn btn-tool',
            'data-lte-toggle="card-maximize"'
        );
        self::$FOGCloseBox = self::makeButton(
            '',
            '<i class="fas fa-xmark"></i>',
            'btn btn-tool',
            'data-lte-toggle="card-remove"'
        );
        self::$HookManager->processEvent(
            'PAGES_WITH_OBJECTS',
            ['PagesWithObjects' => &$this->PagesWithObjects]
        );

        global $node;
        global $type;
        global $sub;
        global $tab;
        global $id;
        if ($node == 'report') {
            $f = filter_input(INPUT_GET, 'f');
        }
        if ($node !== 'service'
            && self::subNeedsObjectID($sub)
            && (!isset($id)
            || !is_numeric($id)
            || $id < 1)
        ) {
            self::objectNotFound($node, isset($id) ? $id : '');
            exit;
        }
        $subs = [
            'configure',
            'authorize',
            'requestClientInfo'
        ];
        if (!$sub) {
            $sub = 'list';
        }
        if (in_array($sub, $subs)) {
            return $this->{$sub}();
        }
        $this->childClass = ucfirst($this->node);
        if ($this->node == 'ipxe') {
            $this->childClass = 'PXEMenuOptions';
        }
        // The node is winpe, the model is WinpeMedia (#2914).
        if ($this->node == 'winpe') {
            $this->childClass = 'WinpeMedia';
        }
        if (!empty($name)) {
            $this->name = $name;
        }
        $this->title = $this->name;
        if (in_array($this->node, $this->PagesWithObjects)) {
            $classVars = self::getClass(
                $this->childClass,
                '',
                true
            );
            $this->databaseTable
                = $classVars['databaseTable'];
            $this->databaseFields
                = $classVars['databaseFields'];
            $this->databaseFieldsRequired
                = $classVars['databaseFieldsRequired'];
            $this->databaseFieldClassRelationships
                = $classVars['databaseFieldClassRelationships'];
            $this->additionalFields
                = $classVars['additionalFields'];
            unset($classVars);
            // Qualified at the point of instantiation, not on the property.
            // $childClass is also a LABEL -- it is lowercased into element
            // names, concatenated into titles, used as a hook payload key and
            // passed to Route::listem()/deletemass(), all of which want the
            // short name. `new $string` is the one use that resolves from the
            // global namespace, and core no longer lives there (ADR 0013 §2).
            $childClass = self::qualify($this->childClass);
            $this->obj = new $childClass($id);
            if (isset($id)) {
                if ($id === 0 || !is_numeric($id) || !$this->obj->canOpen()) {
                    unset($this->obj);
                    self::objectNotFound($this->node, $id);
                }
            }
        }
        self::$HookManager->processEvent(
            'SEARCH_PAGES',
            ['searchPages' => &self::$searchPages]
        );
        /**
         * This builds our form action dynamically.
         */
        $data = [];
        $nodestr = $substr = $idstr = $typestr = $tabstr = false;
        $formstr = '../management/index.php?';
        if ($node) {
            $data['node'] = $node;
        }
        if (isset($sub) && $sub) {
            $data['sub'] = $sub;
        }
        if (isset($id) && $id) {
            $data['id'] = $id;
        }
        if (isset($type) && $type) {
            $data['type'] = $type;
        }
        if (isset($f) && $f) {
            $data['f'] = $f;
        }
        if (isset($tab) && $tab) {
            $tabstr = "#". rawurlencode($tab);
        }
        if (count($data ?: []) > 0) {
            $formstr .= http_build_query($data);
        }
        if (isset($tabstr) && $tabstr) {
            $formstr .= $tabstr;
        }
        $this->formAction = $formstr;
    }
    /**
     * The entries of the main menu, before the ones that this user may not
     * open are dropped.
     *
     * @return array [the core entries, the plugin entries], each as
     *               node => [title, icon]
     */
    private static function _mainMenuEntries(): array
    {
        $menu = [
            'home' => [
                _('Dashboard'),
                'fas fa-gauge-high'
            ],
            'host' => [
                _('Hosts'),
                'fas fa-desktop'
            ],
            'group' => [
                _('Groups'),
                'fas fa-sitemap'
            ],
            'image' => [
                _('Images'),
                'far fa-hard-drive'
            ],
            'snapin' => [
                _('Snapins'),
                'fas fa-cube'
            ],
            'software' => [
                _('Software'),
                'fas fa-box-open'
            ],
            // Named lists of software, snapins and printers (#2707). Gated
            // on bundle.view by the permission filter below.
            'bundle' => [
                _('Bundles'),
                'fas fa-boxes-stacked'
            ],
            // The CA certificates for the computers (#4440). Gated on
            // certificate.view by the permission filter below.
            'certificate' => [
                _('Client Certificates'),
                'fas fa-certificate'
            ],
            // Firmware release approval (#2457, phase 3).
            'firmware' => [
                _('Firmware'),
                'fas fa-microchip'
            ],
            // Beside Hosts and Groups, which it names and registers.
            'regprofile' => [
                _('Registration Profiles'),
                'fas fa-clipboard-check'
            ],
            // Names a kind of machine from its inventory (#2651). Beside
            // Registration Profiles, which also act on a host by what it is.
            'hardwaremodel' => [
                _('Hardware Models'),
                'fas fa-laptop'
            ],
            'storagegroup' => [
                _('Storage Groups'),
                'far fa-object-group'
            ],
            // Other FOG servers this one pulls images from (ADR 0055).
            'remoteserver' => [
                _('Remote FOG Servers'),
                'fas fa-server'
            ],
            'storagenode' => [
                _('Storage Nodes'),
                'fas fa-server'
            ],
            // The stores that the folders of the nodes lead to (#4248).
            // `imagestores` is plural for the reason given against apitokens
            // below, and shows on storagenode.view (Authorization::NODE_ALIASES).
            'imagestores' => [
                _('Image Stores'),
                'far fa-hard-drive'
            ],
            // Sits with the storage entries because it decides what the
            // storage groups copy.
            'syncpath' => [
                _('Storage Sync'),
                'fas fa-arrows-rotate'
            ],
            'printer' => [
                _('Printers'),
                'fas fa-print'
            ],
            'task' => [
                _('Tasks'),
                'fas fa-bars-progress'
            ],
            'user' => [
                _('Users'),
                'fas fa-users'
            ],
            'usergroup' => [
                _('User Groups'),
                'fas fa-people-group'
            ],
            'role' => [
                _('Roles'),
                'fas fa-user-shield'
            ],
            // Beside roles rather than beside hosts: a site says which
            // objects a user may reach, which is the same kind of answer a
            // role gives about which actions.
            'site' => [
                _('Sites'),
                'fas fa-building'
            ],
            'ipxe' => [
                _('iPXE Menu'),
                'fas fa-list-ol'
            ],
            // The boot media a WinPE menu entry boots (#2914). Beside the
            // iPXE menu, which will name it.
            'winpe' => [
                _('WinPE Boot Media'),
                'fab fa-windows'
            ],
            // The post-download and post-init script editor (#2322).
            'postdownload' => [
                _('Post-download Scripts'),
                'fas fa-file-code'
            ],
            // The FOS secret store (#2607), beside the scripts that name it.
            'fossecret' => [
                _('FOS Secrets'),
                'fas fa-key'
            ],
            // The network pages (services, DHCP leases, settings) moved out of
            // FOG Configuration into a node of their own. Authorization::
            // NODE_ALIASES maps `network` onto the same gate as `about`.
            'network' => [
                _('Network'),
                'fas fa-network-wired'
            ],
            'about' => [
                _('FOG Configuration'),
                'fas fa-wrench'
            ],
            'apidocs' => [
                _('API Documentation'),
                'fas fa-code'
            ],
            // API Tokens and Webhooks moved out of FOG Configuration into
            // nodes of their own, and sit with API Documentation in the API
            // group (_menuGroups()). The nodes are plural: a node named
            // after its registry node would resolve a generic manager (see
            // ApiTokenManagement). Authorization::NODE_ALIASES maps each
            // onto the permission node the old about&sub= URL used.
            'apitokens' => [
                _('API Tokens'),
                'fas fa-key'
            ],
            'webhooks' => [
                _('Webhooks'),
                'fas fa-satellite-dish'
            ],
            // Moved out of FOG Configuration into the Resources section.
            // NODE_ALIASES maps `license` onto the same gate as `about`.
            'license' => [
                _('License'),
                'fas fa-scale-balanced'
            ],
            // Kernels & Inits, Secure Boot and Boot PINs moved out of FOG
            // Configuration into nodes of their own, and sit with the iPXE
            // menu and WinPE in the Boot group (_menuGroups()).
            // Authorization::NODE_ALIASES maps kernels and secureboot onto
            // the same gate as `about`, and bootpins onto the `bootpin`
            // permission node. `bootpins` is plural for the reason given
            // against apitokens above.
            'kernels' => [
                _('Kernels & Inits'),
                'fas fa-microchip'
            ],
            'secureboot' => [
                _('Secure Boot'),
                'fas fa-shield-halved'
            ],
            'bootpins' => [
                _('Boot PINs'),
                'fas fa-lock'
            ],
            'report' => [
                _('Reports'),
                'fas fa-file-lines'
            ],
            // Directly below Reports, because that is where people look for
            // it -- but a node of its own, not a report. The `report`
            // permission node covers history, so one report.view grant
            // reads every administrative action; the activity viewer gets
            // its own gate precisely so it does not inherit that one.
            // See docs/adr/0023.
            //
            // Nested under the `logging` grouping label in _menuGroups(),
            // which renders at its first present child. The order in the
            // sidebar comes from _menuSections(), not from this array.
            'activity' => [
                _('Activity'),
                'fas fa-clock-rotate-left'
            ],
            // Next to Activity, and a different page on purpose. Activity is
            // the operational narrative; this is the record of who was
            // allowed to do what, refusals included, and it discloses
            // attempted usernames -- so it has its own node and is hidden
            // from anyone not granted it. See docs/adr/0021.
            //
            // Grouping the two under one label does not merge their gates.
            // _buildMenuStructure() nests only the children that survived
            // permission filtering, and a group with none left renders
            // nothing at all -- so an activity.view-only role still sees
            // Logging with one entry under it, not a door to the audit log.
            'audit' => [
                _('Audit Log'),
                'fas fa-clipboard-list'
            ],
            // Third under the Logging label. It was a tab on the About page,
            // which is where kernels, PXE menus and settings live -- a
            // different kind of question from "what has this server been
            // doing", which is what the two entries above answer. Its gate is
            // unchanged: Authorization::NODE_ALIASES maps it onto `settings`,
            // exactly what `about` maps to.
            'logviewer' => [
                _('Log Viewer'),
                'fas fa-file-lines'
            ],
            // Fourth under Logging. The audit log above holds these rows
            // too, but only as one flat install-wide grid -- this reads them
            // by host, which is the question anyone actually has about an
            // agent. Its own gate for the reason its coreRegistry() entry
            // gives: what a machine reported and who failed to sign in are
            // different disclosures.
            'agentactivity' => [
                _('Agent Activity'),
                'fas fa-satellite-dish'
            ],
            'service' => [
                _('Agent/Client Settings'),
                'fas fa-gears'
            ],
            'client' => [
                _('FOG Client'),
                'fas fa-cloud-arrow-down'
            ],
            'recyclebin' => [
                _('Recently Deleted'),
                'fas fa-trash-restore'
            ]
        ];
        if (self::getSetting('FOG_PLUGINSYS_ENABLED')) {
            self::arrayInsertAfter(
                'client',
                $menu,
                'plugin',
                [
                    _('Plugins'),
                    'fas fa-puzzle-piece'
                ]
            );
        }
        $menu = array_unique(
            array_filter($menu),
            SORT_REGULAR
        );
        // The same page and the same entry (#4043). buildMainMenuItems() keeps
        // one of the two. Added after array_unique(), which would drop it.
        self::arrayInsertAfter('service', $menu, 'module', $menu['service']);

        $hookMenu = [];

        self::$HookManager->processEvent(
            'MAIN_MENU_DATA',
            [
                'main' => &$menu,
                'hook_main' => &$hookMenu
            ]
        );

        @natcasesort($hookMenu);

        self::$HookManager->processEvent(
            'DELETE_MENU_DATA',
            [
                'main' => &$menu,
                'hook_main' => &$hookMenu
            ]
        );

        return [(array)$menu, (array)$hookMenu];
    }
    /**
     * The title the menu gives each page, also a page this user may not open.
     *
     * @return array node => title
     */
    public static function menuTitles(): array
    {
        list($menu, $hookMenu) = self::_mainMenuEntries();
        $titles = [];
        foreach ($menu + $hookMenu as $node => $entry) {
            $title = (string)(((array)$entry)[0] ?? '');
            if ('' !== $title) {
                $titles[$node] = $title;
            }
        }
        return $titles;
    }
    /**
     * Creates the main menu items.
     *
     * @param array $main      Items to set.
     * @param array $hookMain  Hook items to set.
     * @param string $resources Set to the core entries for the Resources
     *                          section.
     *
     * @return string
     */
    public static function buildMainMenuItems(
        &$main = '',
        &$hookMain = '',
        &$resources = ''
    ) {
        global $node;
        global $sub;
        if (!self::$FOGUser->isValid() || strtolower($node) == 'schema') {
            return '';
        }
        list($menu, $hookMenu) = self::_mainMenuEntries();

        // Drop main-menu nodes the user lacks view permission for. This is
        // presentation only -- the dispatch gate in FOGPageManager::render()
        // is the actual enforcement.
        foreach (array_keys($menu) as $menuNode) {
            $perm = Authorization::resolvePagePermission($menuNode, '', false);
            if (!Authorization::can($perm)) {
                unset($menu[$menuNode]);
            }
        }
        foreach (array_keys($hookMenu) as $menuNode) {
            $perm = Authorization::resolvePagePermission($menuNode, '', false);
            if (!Authorization::can($perm)) {
                unset($hookMenu[$menuNode]);
            }
        }
        // One page, one entry. A user with only module.view keeps node=module.
        if (isset($menu['service'])) {
            unset($menu['module']);
        }

        foreach ($hookMenu as $key => &$value) {
            if (array_key_exists($key, $menu)) {
                unset($hookMenu[$key]);
            }
        }

        // The PLUGIN OPTIONS sidebar section renders only when this is set,
        // so it has to mean "this user can see at least one plugin menu
        // entry" -- NOT "this user can administer the plugin system".
        //
        // It used to key on $menu['plugin'], the Plugin Management node,
        // which needs plugin.view: the right to install and remove plugins.
        // A user holding site.view could open ?node=site&sub=list by URL and
        // work in it, but the whole section that links there was hidden, so
        // every plugin page was unreachable by navigation for anyone who was
        // not a plugin administrator.
        //
        // Evaluated after the dedup above, which can empty $hookMenu, so an
        // empty PLUGIN OPTIONS header never renders. $hookMenu is already
        // permission-filtered, so this only ever reveals entries the user may
        // view; the dispatch gate in FOGPageManager::render() remains the
        // enforcement point either way.
        self::$pluginIsAvailable = self::getSetting('FOG_PLUGINSYS_ENABLED')
            && count($hookMenu ?: []) > 0;

        /*
         * NO KNOWN-NODE GUARD HERE. Dispatch owns the unknown-node case --
         * FOGPageManager::render() redirects a $node with no registered page
         * class, and redirect() exits, so nothing unknown ever reaches this
         * function.
         *
         * There used to be a second check here, comparing $node against the
         * sidebar's keys plus a hardcoded list of nodes that have no sidebar
         * entry. It was written when this ran from Page::__construct(), i.e.
         * BEFORE dispatch. The menu build moved to page-render time so that
         * AJAX requests stop building a menu they discard, which put it
         * AFTER dispatch -- and a guard that runs after the page has already
         * echoed itself into the output buffer cannot prevent anything. It
         * can only throw away a page that dispatch had accepted.
         *
         * Which it did. `impersonate` has no sidebar entry by design (it
         * lives under the logout control, as `logout` does), so clicking it
         * rendered the picker, discarded it, and redirected to the
         * dashboard: no status code, no message, nothing in any log, and on
         * screen indistinguishable from a link that does nothing.
         *
         * The deeper reason it was wrong is that the list was a SECOND,
         * hand-maintained answer to "which nodes exist". The first and only
         * authority is whether a *.page.php declares the node, which is
         * exactly what FOGPageManager::loadPageClasses() computes. Two
         * answers to one question drift, and this one drifted silently.
         *
         * See ADR 0034.
         */

        self::$_closedSections = self::_readClosedSections();
        // The License page heads the Resources section, beside the external
        // links, so it leaves the sections here. Taken out after the
        // permission filter, so it renders only for a user who may open it.
        $resourceMenu = array_intersect_key($menu, array_flip(self::RESOURCE_NODES));
        $menu = array_diff_key($menu, $resourceMenu);
        $resources = self::_buildMenuStructure($resourceMenu, false);
        $main = self::_buildMenuStructure($menu);
        // hook_main keeps its own PLUGIN OPTIONS container (the plugin list
        // page swaps it over AJAX), so it gets no section headings.
        $hookMain = self::_buildMenuStructure($hookMenu, false);
        return $main;
    }
    /**
     * Builds the menu structure.
     *
     * @param array $menu     The links to build upon.
     * @param bool  $sections Lay the links out under section headings.
     *
     * @return string
     */
    private static function _buildMenuStructure($menu, $sections = true)
    {
        if (count($menu ?: []) < 1) {
            return '';
        }
        global $node;
        // Purely presentational grouping: some top-level nodes are nested under
        // a synthetic "grouping label" parent that owns no node of its own. The
        // children stay real nodes -- permission filtering, routing and the
        // known-node guard are all handled upstream in buildMainMenuItems();
        // this only changes how the survivors are rendered/nested.
        $groups = self::_menuGroups();
        // child node => group key, limited to children still present (i.e. that
        // survived permission filtering) in this menu.
        $childGroup = [];
        foreach ($groups as $gkey => $g) {
            foreach ($g['children'] as $child) {
                if (array_key_exists($child, $menu)) {
                    $childGroup[$child] = $gkey;
                }
            }
        }
        $layout = $sections
            ? self::sectionMenu($menu)
            : [['key' => '', 'label' => '', 'nodes' => $menu]];
        $renderedGroups = [];
        $html = '';
        foreach ($layout as $section) {
            ob_start();
            foreach ($section['nodes'] as $link => $title) {
                if (!$node && 'home' == $link) {
                    $node = $link;
                }
                // A grouped child renders the whole group at the position of
                // its first present member, then the rest are skipped.
                if (isset($childGroup[$link])) {
                    $gkey = $childGroup[$link];
                    if (isset($renderedGroups[$gkey])) {
                        continue;
                    }
                    $renderedGroups[$gkey] = true;
                    self::_renderMenuGroup($groups[$gkey], $menu);
                    continue;
                }
                self::_renderMenuNode($link, $title);
            }
            $items = (string)ob_get_clean();
            // A section only exists here when a node survived filtering, so
            // a heading never sits over an empty gap.
            $html .= '' === $section['label']
                ? $items
                : '<li class="fog-menu-section">'
                . self::menuSectionButton($section['key'], $section['label'], $items)
                . '<ul class="nav flex-column" id="fog-menu-' . $section['key'] . '">'
                . $items
                . '</ul></li>';
        }
        return $html;
    }
    /**
     * The heading of a section of the side menu: a button that opens and
     * closes the list with the id fog-menu-<key>, which comes right after it.
     *
     * The section that holds the page on the screen is open, also when the
     * user closed it.
     *
     * @param string $key   the key of the section, never translated
     * @param string $label the name of the section
     * @param string $items the entries of the section, as they are drawn
     *
     * @return string
     */
    public static function menuSectionButton(string $key, string $label, string $items): string
    {
        $open = !in_array($key, self::$_closedSections, true)
            || 1 === preg_match('/ class="[^"]* active"/', $items);
        return '<button type="button" class="fog-menu-heading" data-section="' . $key . '"'
            . ' aria-expanded="' . ($open ? 'true' : 'false') . '"'
            . ' aria-controls="fog-menu-' . $key . '">'
            . '<span>' . $label . '</span>'
            . '<i class="nav-arrow fas fa-angle-left"></i>'
            . '</button>';
    }
    /**
     * The sections of the side menu that the user closed.
     *
     * @return array their keys
     */
    public static function closedMenuSections(): array
    {
        return self::$_closedSections;
    }
    /**
     * Reads the closed sections of the user. A read that fails closes none,
     * and a key that no section has is left out.
     *
     * @return array their keys
     */
    private static function _readClosedSections(): array
    {
        try {
            $stored = (new UserPrefManager())
                ->fetch((int)self::$FOGUser->get('id'), self::MENU_CLOSED_PREF);
        } catch (\Throwable $e) {
            return [];
        }
        $keys = array_merge(
            array_filter(array_column(self::_menuSections(), 'key')),
            self::SHELL_SECTIONS
        );
        return array_values(array_intersect($keys, explode(',', $stored)));
    }
    /**
     * The server identity shown on every signed-in page (#3044).
     *
     * An admin with several FOG servers (production, test, backup, remote
     * site) needs to tell them apart at a glance. The color goes into a
     * style attribute, so it is validated here and an invalid one gives ''
     * and is never echoed.
     *
     * @param string|null $label Label override; null reads FOG_SERVER_LABEL.
     * @param string|null $color Color override; null reads FOG_SERVER_COLOR.
     *
     * @return array label, color ('#rrggbb' or ''), textColor, host, ip.
     */
    public static function serverIdentity(?string $label = null, ?string $color = null): array
    {
        if (null === $label) {
            $label = (string)self::getSetting('FOG_SERVER_LABEL');
        }
        if (null === $color) {
            $color = (string)self::getSetting('FOG_SERVER_COLOR');
        }
        $label = trim($label);
        if (function_exists('mb_substr')) {
            $label = mb_substr($label, 0, 32, 'UTF-8');
        } else {
            $label = substr($label, 0, 32);
        }
        $color = trim($color);
        $textColor = '';
        if (preg_match('/^#?([0-9A-Fa-f]{6})$/', $color, $m)) {
            $hex = strtolower($m[1]);
            $color = '#' . $hex;
            // Black text on a light color, white text on a dark one.
            $textColor = self::luminance($hex) > 0.179 ? '#000' : '#fff';
        } else {
            $color = '';
        }
        return [
            'label' => $label,
            'color' => $color,
            'textColor' => $textColor,
            'host' => (string)gethostname(),
            'ip' => (string)($_SERVER['SERVER_ADDR'] ?? ''),
        ];
    }
    /**
     * The host name and the address of this server, as the page header and
     * the network boot menu show them.
     *
     * @param string $host serverIdentity()'s host
     * @param string $ip   serverIdentity()'s ip
     *
     * @return string
     */
    public static function serverAddress(string $host, string $ip): string
    {
        return '' === $ip ? $host : "$host ($ip)";
    }
    /**
     * The relative luminance (WCAG) of a color: 0 for black, 1 for white.
     *
     * @param string $hex 6 hex digits
     *
     * @return float
     */
    public static function luminance(string $hex): float
    {
        $lin = [];
        foreach ([0, 2, 4] as $i) {
            $c = hexdec(substr($hex, $i, 2)) / 255;
            $lin[] = $c <= 0.03928
                ? $c / 12.92
                : pow(($c + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }
    /**
     * Splits an already permission-filtered menu into its sections.
     *
     * Public so a test can drive it with a node the core does not know.
     *
     * @param array $menu node => [title, icon], already filtered.
     *
     * @return array List of ['key' => string, 'label' => string,
     *               'nodes' => array], in sidebar order; a section with no
     *               node left is omitted.
     */
    public static function sectionMenu(array $menu)
    {
        $layout = [];
        $placed = [];
        $remainder = null;
        foreach (self::_menuSections() as $section) {
            if (null === $section['nodes']) {
                $remainder = count($layout);
                $layout[] = ['nodes' => []] + $section;
                continue;
            }
            $nodes = [];
            foreach ($section['nodes'] as $link) {
                $placed[$link] = true;
                if (array_key_exists($link, $menu)) {
                    $nodes[$link] = $menu[$link];
                }
            }
            $layout[] = ['nodes' => $nodes] + $section;
        }
        // Whatever no section names (plugin nodes) keeps its menu order.
        foreach ($menu as $link => $title) {
            if (!isset($placed[$link]) && null !== $remainder) {
                $layout[$remainder]['nodes'][$link] = $title;
            }
        }
        return array_values(
            array_filter(
                $layout,
                function ($section) {
                    return count($section['nodes']) > 0;
                }
            )
        );
    }
    /**
     * The sidebar sections, in display order. This is the only place that
     * says which section a node sits in. A null node list is the catch-all
     * for every node no other section names (plugin nodes).
     *
     * The key is stored in MENU_CLOSED_PREF, so it never changes and is never
     * translated.
     *
     * @return array List of ['key' => string, 'label' => string,
     *               'nodes' => array|null].
     */
    protected static function _menuSections()
    {
        return [
            ['key' => '', 'label' => '', 'nodes' => ['home']],
            [
                'key' => 'inventory',
                'label' => _('Inventory'),
                'nodes' => ['host', 'group', 'task', 'regprofile', 'hardwaremodel'],
            ],
            [
                'key' => 'imaging',
                'label' => _('Imaging'),
                'nodes' => [
                    'image', 'postdownload', 'fossecret', 'ipxe', 'winpe',
                    'kernels', 'secureboot', 'bootpins',
                ],
            ],
            [
                'key' => 'infrastructure',
                'label' => _('Infrastructure'),
                'nodes' => [
                    'storagegroup', 'storagenode', 'imagestores', 'syncpath',
                    'remoteserver', 'network',
                ],
            ],
            [
                'key' => 'agent',
                'label' => _('Agent'),
                'nodes' => [
                    'service', 'module', 'bundle', 'software', 'snapin',
                    'printer', 'certificate', 'client',
                ],
            ],
            // The Logging group renders at its first present child.
            [
                'key' => 'reports',
                'label' => _('Reports'),
                'nodes' => [
                    'report', 'firmware', 'activity', 'audit', 'logviewer',
                    'agentactivity',
                ],
            ],
            [
                'key' => 'administration',
                'label' => _('Administration'),
                'nodes' => [
                    'about', 'apidocs', 'apitokens', 'webhooks', 'user',
                    'usergroup', 'role', 'site', 'plugin', 'recyclebin',
                ],
            ],
            ['key' => 'plugins', 'label' => _('Plugins'), 'nodes' => null],
        ];
    }
    /**
     * Presentational menu groupings: a grouping-label parent that nests a set
     * of otherwise-independent top-level nodes. Keyed by a synthetic group key
     * (NOT a real node); 'children' are real node keys, in display order.
     *
     * @return array
     */
    private static function _menuGroups()
    {
        return [
            // "Where do I go to see what happened" is one question, and it
            // had two answers sitting next to each other with nothing saying
            // they were related. Both are read-only views of the event logs
            // and neither is a report, so Reports was never the right parent
            // -- ADR 0030 puts a name to the difference: a report is an
            // aggregation over a window, and these two are neither.
            //
            // THREE children. History is still not one of them -- ADR 0023
            // item 4 made History_Report a redirect into the Activity viewer,
            // keeping its URL alive for bookmarks -- so it is a legacy door
            // into `activity` rather than a destination to group. The third
            // is the log viewer, moved here off the About page; its own old
            // URL is a redirect for the same reason History_Report's is. A
            // group renders at the position of its first present child, and
            // `activity` already sits directly below Reports, so this changes
            // where nothing is: the two entries collapse in place.
            'logging' => [
                'title'    => _('Logging'),
                'icon'     => 'fas fa-scroll',
                'children' => ['activity', 'audit', 'logviewer', 'agentactivity'],
            ],
            // The three ways in to the REST API: the reference, the
            // credentials that call it and the endpoints it calls out to.
            // They sit in Administration, in this order, and each shows on
            // its own permission, so the group label shows when any child
            // does.
            'api' => [
                'title'    => _('API'),
                'icon'     => 'fas fa-plug',
                'children' => ['apidocs', 'apitokens', 'webhooks'],
            ],
            // What a client boots from: the iPXE menu, the WinPE media it
            // can boot, the kernel and init it runs, how Secure Boot trusts
            // them and the PINs that guard a task. They sit in Imaging, in
            // this order, and each shows on its own permission, so the group
            // label shows when any child does.
            'boot' => [
                'title'    => _('Boot'),
                'icon'     => 'fas fa-power-off',
                'children' => [
                    'ipxe', 'winpe', 'kernels', 'secureboot', 'bootpins',
                ],
            ],
        ];
    }
    /**
     * Renders a grouping-label parent and nests its present children beneath it.
     *
     * @param array $group The group definition (title/icon/children).
     * @param array $menu  The already permission-filtered menu.
     *
     * @return void
     */
    private static function _renderMenuGroup(array $group, array $menu)
    {
        global $node;
        $children = array_values(
            array_filter(
                $group['children'],
                function ($child) use ($menu) {
                    return array_key_exists($child, $menu);
                }
            )
        );
        if (count($children) < 1) {
            return;
        }
        // Open (and mark active) the group whenever the current node is one of
        // its children so the treeview renders expanded on initial load.
        $groupActive = in_array($node, $children, true);
        echo '<li class="nav-item' . ($groupActive ? ' menu-open' : '') . '">';
        self::_renderMenuToggle($group['title'], $group['icon'], $groupActive);
        echo '<ul class="nav nav-treeview">';
        foreach ($children as $child) {
            self::_renderMenuNode($child, $menu[$child]);
        }
        echo '</ul>';
        echo '</li>';
    }
    /**
     * Renders the row of an area that has no page of its own: one button that
     * opens and closes the area.
     *
     * @param string $title  the name of the area
     * @param string $icon   its icon class
     * @param bool   $active whether it holds the page on the screen
     *
     * @return void
     */
    private static function _renderMenuToggle($title, $icon, bool $active)
    {
        echo '<button type="button" class="nav-link' . ($active ? ' active' : '') . '"'
            . ' aria-expanded="' . ($active ? 'true' : 'false') . '">';
        echo '<i class="nav-icon ' . $icon . '"></i>';
        echo '<p>' . $title . '<i class="nav-arrow fas fa-angle-left"></i></p>';
        echo '</button>';
    }
    /**
     * The address of an entry of a menu node.
     *
     * @param string $link    the node key
     * @param string $subItem the key of the entry
     *
     * @return string
     */
    private static function _menuEntryAddress($link, $subItem): string
    {
        list($node, $sub) = self::MENU_SUB_NODE[$link][$subItem] ?? [$link, $subItem];
        return "../management/index.php?node=$node&sub=$sub";
    }
    /**
     * Renders the link of one page.
     *
     * @param string $address the address of the page
     * @param string $icon    its icon class
     * @param string $text    its name
     * @param bool   $active  whether it is the page on the screen
     * @param string $also    the other pages that this link is active on, as
     *                        node or node/sub. The page loader reads it.
     *
     * @return void
     */
    private static function _renderMenuEntry($address, $icon, $text, bool $active, $also = '')
    {
        echo '<a class="nav-link ajax-page-link' . ($active ? ' active' : '')
            . '" href="' . $address . '"'
            . ('' === $also ? '' : ' data-also="' . $also . '"')
            . ($active ? ' aria-current="page"' : '') . '>';
        echo '<i class="nav-icon ' . $icon . '"></i>';
        echo '<p>' . $text . '</p>';
        echo '</a>';
    }
    /**
     * Renders a single top-level (or nested) menu node and its sub items.
     *
     * The name of a node with sub items is a link to the first of them, and
     * the arrow beside it opens and closes the node. That link has the class
     * fog-menu-name and not ajax-page-link: two links have that address, and
     * the page loader looks for the entry, never for the name.
     *
     * @param string $link  The node key.
     * @param array  $title [0] display title, [1] icon class.
     *
     * @return void
     */
    private static function _renderMenuNode($link, $title)
    {
        global $node;
        global $sub;
        // The menu keys of this node that open a page of another node, as
        // key => that node. The parent stays open while that node is shown.
        $otherNode = [];
        foreach (self::MENU_SUB_NODE[$link] ?? [] as $key => $target) {
            $otherNode[$key] = $target[0];
        }
        $activelink = ($node == $link || in_array($node, $otherNode, true))
            // node=module shows the page of node=service.
            || ('service' === $link && 'module' === $node);
        $subItems = array_filter(
            self::_buildSubMenuItems($link)
        );
        // Not in _buildSubMenuItems(): importPost() reads that, and would
        // answer "no import" in place of the reason.
        if (!self::_mayAddItemsOf($link)) {
            unset($subItems['add'], $subItems['import']);
        }
        // The joined entry has the key `export`, and it is the active one on
        // the import page too.
        $joined = isset($subItems['export'], $subItems['import']);
        $activeSub = $joined && 'import' == $sub ? 'export' : $sub;
        $subItems = self::_sidebarItems($link, $subItems);
        $hasChildren = count($subItems ?: []) > 0;
        // A '#' key is a label, not a page. The entries of Reports are separate
        // reports, so it has no first page either.
        $first = null;
        foreach ('report' === $link ? [] : array_keys($subItems) as $key) {
            if (0 !== strpos((string)$key, '#')) {
                $first = $key;
                break;
            }
        }
        // AL4: parents with children get .nav-item (+ .menu-open when active
        // so the treeview JS renders them expanded on load). Leaf items get
        // the .ajax-page-link so ADR-0004's chrome refresh handles the click.
        echo '<li class="nav-item'
            . ($hasChildren && $activelink ? ' menu-open' : '')
            . '">';
        if ($hasChildren && null === $first) {
            self::_renderMenuToggle($title[0], $title[1], $activelink);
        } elseif ($hasChildren) {
            echo '<a class="fog-menu-name nav-link' . ($activelink ? ' active' : '')
                . '" href="' . self::_menuEntryAddress($link, $first) . '">';
            echo '<i class="nav-icon ' . $title[1] . '"></i>';
            echo '<p>' . $title[0] . '</p>';
            echo '</a>';
            echo '<button type="button" class="fog-menu-arrow" aria-expanded="'
                . ($activelink ? 'true' : 'false') . '" aria-label="'
                . \Initiator::e(
                    self::_composeMenuLabel(_('Show or hide %s'), $title[0])
                )
                . '"><i class="nav-arrow fas fa-angle-left"></i></button>';
        } else {
            self::_renderMenuEntry(
                "../management/index.php?node=$link",
                $title[1],
                $title[0],
                $activelink,
                'service' === $link ? 'module' : ''
            );
        }
        if ($hasChildren) {
            echo '<ul class="nav nav-treeview">';
            foreach ($subItems as $subItem => $text) {
                // A '#'-prefixed key is a section label, not a destination.
                // AdminLTE's own idiom for one inside a nav; rendered here
                // rather than as a disabled link so it is not focusable and
                // screen readers do not announce it as something to click.
                if (0 === strpos((string) $subItem, '#')) {
                    echo '<li class="nav-header">' . $text . '</li>';
                    continue;
                }
                $target = self::MENU_SUB_NODE[$link][$subItem] ?? null;
                $active = null !== $target
                    ? $node == $target[0]
                    : $node == $link && $activeSub == $subItem;
                $also = $joined && 'export' === $subItem ? "$link/import" : '';
                echo '<li class="nav-item">';
                self::_renderMenuEntry(
                    self::_menuEntryAddress($link, $subItem),
                    'far fa-circle',
                    $text,
                    $active,
                    $target[0] ?? $also
                );
                echo '</li>';
            }
            echo '</ul>';
        }
        echo '</li>';
    }
    /**
     * Whether this user has the full access that adding an item of this node
     * needs, by hand or by import. Only a storage node needs it
     * (StorageNode::assertAssignable()). The create right of the node is a
     * separate check.
     *
     * @param string $node The node key.
     *
     * @return bool
     */
    private static function _mayAddItemsOf($node): bool
    {
        return 'storagenode' !== $node || Authorization::can('*');
    }
    /**
     * The sub items as the sidebar draws them.
     *
     * A node in LIST_ADD_NODES has no Create New entry: its list has Add.
     *
     * Export and Import become one entry, at the place of the first of the
     * two. It opens the export page, which has both parts. A user who has
     * only one of them keeps that one, with its own words.
     *
     * Only the drawing: _buildSubMenuItems() keeps all of these keys for the
     * plugin hooks, the page titles and importPost().
     *
     * @param string $link     The node key.
     * @param array  $subItems sub => label, the entries this user may open.
     *
     * @return array the same form, [] when only the list is left
     */
    private static function _sidebarItems($link, array $subItems): array
    {
        if (isset($subItems['export'], $subItems['import'])) {
            $items = [];
            foreach ($subItems as $key => $text) {
                if ('export' === $key || 'import' === $key) {
                    $items['export'] = _('Import & Export');
                    continue;
                }
                $items[$key] = $text;
            }
            $subItems = $items;
        }
        if (in_array($link, self::LIST_ADD_NODES, true)) {
            unset($subItems['add']);
        }
        return ['list'] === array_keys($subItems) ? [] : $subItems;
    }
    /**
     * Drop section labels that have nothing left under them.
     *
     * A '#'-prefixed key is a heading rather than a destination, and it
     * must go with its contents. This is not cosmetic: the report menu
     * resolves a permission PER REPORT (Authorization::_reportNode), so a
     * role holding only host.view keeps Fleet and Hardware and loses the
     * other five -- and a bare "Reports" heading over an empty gap reads as
     * a rendering fault rather than as a permission working.
     *
     * A label's span runs to the NEXT label, and only a real report link
     * keeps it alive. Both halves matter: "Import Reports" sits after the
     * last group, so counting any surviving key would keep an empty
     * section, and a label immediately followed by another label has an
     * empty span rather than borrowing the next one's contents.
     *
     * Public and pure so it can be exercised with a canned menu. It was
     * inline, where the only thing a test could do was assert that the
     * source still contained it -- which passes with the whole block
     * disabled.
     *
     * @param array $menu link => label, in render order
     *
     * @return array the same menu without its empty sections
     */
    public static function pruneEmptyMenuSections(array $menu)
    {
        $keys = array_keys($menu);
        $count = count($keys);
        foreach ($keys as $i => $key) {
            if (0 !== strpos((string) $key, '#')) {
                continue;
            }
            $kept = false;
            for ($j = $i + 1; $j < $count; $j++) {
                if (0 === strpos((string) $keys[$j], '#')) {
                    break;
                }
                if (0 === strpos((string) $keys[$j], 'file&f=')) {
                    $kept = true;
                    break;
                }
            }
            if (!$kept) {
                unset($menu[$key]);
            }
        }

        return $menu;
    }

    /**
     * The "List All X" / "Create New X" pair for one node, written out.
     *
     * GH-435. These used to be built by sprintf()ing a translated noun into a
     * translated format string -- `List All %s` and `Create New %s` -- and
     * that cannot be translated correctly, in any language that inflects.
     *
     * French was the report: `Creer un nouveau %s` is masculine, so
     * `machine` and `image` (both feminine) need `une nouvelle`, and
     * `utilisateur` needs `nouvel` before its vowel. One format string cannot
     * be all three. `Lister tous les %s` has the same problem in the plural.
     * German inflects the adjective the same way -- `Neue %s erstellen`
     * should be `Neuen Benutzer erstellen` for a masculine noun.
     *
     * The plural was broken independently of gender: the list label appended
     * a literal `s` to the ALREADY TRANSLATED noun, which is an English rule
     * applied to a French, German or Japanese word. Japanese marks no plural
     * at all, German `Rechner` is its own plural, and French nouns ending in
     * -al take -aux.
     *
     * Whole phrases fix both at once, and cost nothing anywhere else: each is
     * an ordinary literal xgettext extracts, and a translator sees the entire
     * sentence rather than a fragment with a hole in it. The codebase already
     * writes them this way where the string is not composed -- ImageManagement
     * has _('Create New Image'), UserManagement has _('Create New User').
     *
     * Nodes NOT listed here fall back to the composed form, which is what
     * plugins get: a plugin's node name is not knowable from here, and a
     * plugin can ship its own catalog. The fallback is no worse for them than
     * it was before this change.
     *
     * @param string $node lowercase node name
     *
     * @return array empty when the node has no written-out pair
     */
    private static function _nodeMenuStrings($node)
    {
        switch ($node) {
            case 'group':
                // Overview first, as for hosts (#2379). group.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Groups'),
                        'add' => _('Create New Group')];
            case 'host':
                // host and image reach here too. The switch below only INSERTS
                // extra entries for them (Pending Hosts, Multicast Image); it
                // never replaces the pair built here, unlike task/report/plugin
                // which assign over it. They are also the two the GH-435 reporter
                // actually cited -- machine and image are both feminine, so
                // `Creer un nouveau %s` was wrong for exactly them.
                // Overview first: the fleet dashboard (#2375) is where the
                // Hosts section starts. It needs host.view, as list does.
                return ['overview' => _('Overview'),
                        'list' => _('List All Hosts'),
                        'add' => _('Create New Host')];
            case 'image':
                // Overview first, as for hosts and groups (#2399). image.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Images'),
                        'add' => _('Create New Image')];
            case 'fossecret':
                // One page: the list and the save card share it. There is
                // no create page, so no 'add' entry (#2607).
                return ['list' => _('List FOS Secrets')];
            case 'remoteserver':
                // One page: the list and the add card share it (ADR 0055).
                return ['list' => _('List Remote FOG Servers')];
            case 'ipxe':
                return ['list' => _('List All iPXE Menus'),
                        'add' => _('Create New iPXE Menu')];
            case 'winpe':
                // Overview first, as for images and snapins (#3842). winpe.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All WinPE Boot Media'),
                        'add' => _('Create New WinPE Boot Media')];
            case 'printer':
                return ['list' => _('List All Printers'),
                        'add' => _('Create New Printer')];
            case 'regprofile':
                return ['list' => _('List All Registration Profiles'),
                        'add' => _('Create New Registration Profile')];
            case 'hardwaremodel':
                // Manufacturers and the unassigned hosts are pages of the
                // catalog too (#2651). Every key resolves in
                // Authorization::SUB_OVERRIDES.
                return ['list' => _('List All Hardware Models'),
                        'add' => _('Create New Hardware Model'),
                        'ruleorder' => _('Rule order'),
                        'manufacturers' => _('Manufacturers and Aliases'),
                        'unassigned' => _('Hosts With No Model')];
            case 'role':
                return ['list' => _('List All Roles'),
                        'add' => _('Create New Role')];
            case 'site':
                return ['list' => _('List All Sites'),
                        'add' => _('Create New Site')];
            case 'snapin':
                // Overview first, as for hosts, groups and images. snapin.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Snapins'),
                        'add' => _('Create New Snapin')];
            case 'software':
                // Overview first, as for hosts, groups and images. software.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Software'),
                        'add' => _('Create New Software')];
            case 'bundle':
                return ['list' => _('List All Bundles'),
                        'add' => _('Create New Bundle')];
            case 'certificate':
                return ['list' => _('List All Client Certificates'),
                        'add' => _('Create New Client Certificate')];
            case 'storagegroup':
                // Overview first, as for hosts, groups, images and snapins.
                // storagegroup.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Storage Groups'),
                        'add' => _('Create New Storage Group')];
            case 'storagenode':
                // Overview first, as for the other Overview pages.
                // storagenode.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Storage Nodes'),
                        'add' => _('Create New Storage Node')];
            case 'syncpath':
                // Overview first, as for the other Overview pages.
                // syncpath.view.
                return ['overview' => _('Overview'),
                        'list' => _('List All Storage Sync Items'),
                        'add' => _('Create New Storage Sync Item')];
            case 'user':
                return ['list' => _('List All Users'),
                        'add' => _('Create New User')];
            case 'usergroup':
                return ['list' => _('List All User Groups'),
                        'add' => _('Create New User Group')];
        }
        return [];
    }

    /**
     * sprintf() for a format string that came out of a translation catalog.
     *
     * The catalog is edited by translators, so this format string is not under
     * the codebase's control -- and a bad one fails DIFFERENTLY on the two PHP
     * versions this project supports, which is why both arms below are needed.
     * Measured, not assumed:
     *
     *   PHP 8.3   sprintf('Lister 100% des %s', $n)  ArgumentCountError
     *             sprintf('List %q of %s', $n)       ValueError
     *   PHP 7.4   both of the above                  warning, returns false
     *
     * So on 8 an uncaught one takes the whole navigation menu out with a 500
     * on every page, and on 7.4 -- the supported floor -- nothing throws at
     * all and `false` flows on to be rendered as an empty menu label. A
     * Throwable catch alone would silently leave the 7.4 half broken.
     *
     * Not hypothetical for these two strings specifically: es_ES already ships
     * `Crear nuevo grupo` for `Create New %s`, having dropped the placeholder
     * and hardcoded one entity's name. A catalog that can lose a specifier can
     * just as easily gain a stray one.
     *
     * Falling back to the untranslated argument keeps the menu rendering. It
     * is not a good label, but it is a legible one, and it degrades in the one
     * language whose catalog is at fault rather than everywhere. The 7.4
     * warning is deliberately not suppressed -- it is the only record that the
     * catalog needs fixing.
     *
     * @param string $format translated format string
     * @param string $value  already-translated noun to substitute
     *
     * @return string
     */
    private static function _composeMenuLabel($format, $value)
    {
        try {
            $out = sprintf((string)$format, $value);
        } catch (\Throwable $e) {
            return (string)$value;
        }
        // The cast is the 7.4 arm, not decoration: there sprintf() returns
        // FALSE rather than throwing, and (string)false is ''. Comparing to ''
        // rather than to false covers both that and a catalog entry that is
        // simply empty, and phpstan -- whose sprintf() stub returns string at
        // every version in the configured 7.4-8.3 range -- can typecheck it.
        return '' === (string)$out ? (string)$value : (string)$out;
    }

    /**
     * The written-out Export and Import labels for the nodes that have them.
     *
     * These were built at runtime as `Export` + ' ' + the node's noun, read
     * out of the old $foglang table with a key taken from the node name that
     * had ALREADY been run through _(). In any locale but English that
     * lookup missed, so Export and Import vanished from the menu. They were
     * also a sentence assembled from two fragments, which a translator
     * cannot reorder.
     *
     * Whole phrases fix both, as _nodeMenuStrings() does for list and add.
     * The nodes are the ones that got an export and import pair before,
     * and the English text is unchanged. Nodes whose menu a later switch in
     * _buildSubMenuItems() replaces outright (home, task, report, plugin,
     * client, service, module) are left out, because their pair never shows.
     * A node not listed gets none.
     *
     * @param string $node lowercase node name
     *
     * @return array empty when the node has no export and import pair
     */
    private static function _nodeExportStrings($node)
    {
        switch ($node) {
            case 'group':
                return ['export' => _('Export Group'),
                        'import' => _('Import Group')];
            case 'host':
                return ['export' => _('Export Host'),
                        'import' => _('Import Host')];
            case 'image':
                return ['export' => _('Export Image'),
                        'import' => _('Import Image')];
            case 'printer':
                return ['export' => _('Export Printer'),
                        'import' => _('Import Printer')];
            case 'snapin':
                return ['export' => _('Export Snapin'),
                        'import' => _('Import Snapin')];
            case 'software':
                return ['export' => _('Export Software'),
                        'import' => _('Import Software')];
            case 'storagegroup':
                return ['export' => _('Export Storage Group'),
                        'import' => _('Import Storage Group')];
            case 'storagenode':
                return ['export' => _('Export Storage Node'),
                        'import' => _('Import Storage Node')];
            case 'user':
                return ['export' => _('Export User'),
                        'import' => _('Import User')];
        }
        return [];
    }

    /**
     * The title of this node's list page: the label of its list entry in the
     * menu. That is a whole phrase, which a plugin sets for its own nodes
     * with SUB_MENULINK_DATA. Never the class name with an `s`, which gave
     * "All Oidcs" and "All Softwares".
     *
     * @return string
     */
    private function _listTitle()
    {
        if ('ipxe' === $this->node) {
            return _('All Boot Menu Items');
        }
        return $this->_menuLabel('list') ?? (string)$this->name;
    }

    /**
     * The label this node's menu gives one of its entries, whether or not
     * the menu shows that entry to this user.
     *
     * @param string $sub the entry: list, export or import
     *
     * @return string|null null when the node has no such entry
     */
    private function _menuLabel($sub)
    {
        return self::_buildSubMenuItems($this->node, true)[$sub] ?? null;
    }

    /**
     * Creates the sub menu items.
     *
     * @param string $refNode The node to "append"
     * @param bool   $all     Every entry, before the ones this user cannot
     *                        open are dropped. For page titles, not links.
     *
     * @return array
     */
    private static function _buildSubMenuItems($refNode = '', $all = false)
    {
        $node = strtolower($refNode);
        $refNode = ucfirst($refNode);
        $refNode = _($refNode);
        $menu = self::_nodeMenuStrings($node);
        if (!count($menu)) {
            $menu = [
                /**
                 * No _() around the sprintf: $refNode was already translated
                 * on its own above, and a msgid built at runtime can never
                 * match the literal xgettext extracted -- so the outer call
                 * was a guaranteed miss that returned its own argument.
                 * Dropping it changes nothing at runtime and stops the line
                 * claiming to be translatable.
                 */
                'list' => self::_composeMenuLabel(
                    _('List All %s'),
                    sprintf('%ss', $refNode)
                ),
                'add' => self::_composeMenuLabel(
                    _('Create New %s'),
                    $refNode
                )
            ];
        }
        $menu = array_merge($menu, self::_nodeExportStrings($node));
        switch ($node) {
            case 'home':
            case 'client':
            case 'schema':
            case 'service':
            case 'module':
            case 'hwinfo':
                // A single page, not a managed entity. Without this it
                // takes the default list/add pair above and advertises "List All
                // Apidocss" and "Create New Apidocs" -- two subs that do not
                // exist, on a node with nothing to list or create.
            case 'apidocs':
                // License, API Tokens and Webhooks left the about list for
                // nodes of their own. Each is one page: an unlisted node
                // would take the default list/add pair above, which is
                // wrong for a page and, for the two aliased onto a registry
                // node that has create, a link to a form that is not theirs.
            case 'license':
            case 'apitokens':
            case 'webhooks':
                // Secure Boot and Boot PINs left the about list the same way.
            case 'secureboot':
            case 'bootpins':
            case 'imagestores':
            case 'recyclebin':
                $menu = [];
                break;
                // Kernel Update and Initrd Update, moved out of the 'about'
                // list below. Kept in step with the 'kernels' case in
                // SubMenuData::subMenu(), which carries the same list but
                // never runs -- that hook sets $active = false, and
                // HookManager only forces active on files under plugins/.
            case 'kernels':
                $menu = [
                    'kernel' => _('Kernel Update'),
                    'initrd' => _('Initrd Update')
                ];
                break;
            case 'about':
                $menu = [
                    'home' => _('Versions & Updates'),
                    'certificates' => _('Certificates'),
                    'maclist' => _('MAC Address List'),
                    'settings' => _('FOG Settings'),
                    'config' => _('Database Backup & Restore')
                ];
                break;
                // Moved out of the 'about' list above. Kept in step with the
                // 'network' case in SubMenuData::subMenu().
            case 'network':
                $menu = [
                    'netoverview' => _('Overview'),
                    'netservices' => _('Services'),
                    'netleases' => _('DHCP Leases'),
                    'netreservations' => _('Reservations'),
                    'netscopes' => _('DHCP Scopes'),
                    'nettopology' => _('Network Topology'),
                    'netrelay' => _('Routing and Relay'),
                    'netpxe' => _('PXE Health'),
                    'netvlans' => _('VLANs'),
                    'netdns' => _('DNS Names'),
                    'netdnsrecords' => _('DNS Records'),
                    'netsettings' => _('Settings'),
                    'netprofiles' => _('Profiles')
                ];
                break;
            case 'plugin':
                // No 'import' entry (#2622). It opened the generic CSV row
                // importer, which wrote plugins-table rows (installed,
                // runfile) and installed nothing. A plugin arrives through
                // the list page's archive upload (installArchive), which
                // has its own gate; importPost() refuses this node.
                $menu = [
                    'list' => _('List Available Plugins')
                ];
                break;
            case 'task':
                $menu = [];
                break;
            case 'image':
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'multicast',
                    _('Multicast Image')
                );
                // Architecture spans both tables, so it has no home on a
                // single image's tabs or a single host's. It hangs here
                // rather than under Host Management because the question it
                // answers -- "can this image go to that machine" -- is asked
                // when choosing an image. See schema steps 369/370.
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'architectures',
                    _('Architectures')
                );
                break;
            case 'ipxe':
                // Export sits after 'add' and before 'order' (#2272). There
                // is no ipxe case in _nodeExportStrings(), so the generic
                // export entry above never appears for this node. Gated on
                // ipxe.view.
                $menu['export'] = _('Export iPXE Menu Items');
                // The import maps to ipxe.create (Authorization), and
                // IpxeManagement::importPost() is all or nothing.
                $menu['import'] = _('Import iPXE Menu Items');
                // The page that sets the display order of the boot menu
                // items (#2200). Gated on ipxe.edit by
                // Authorization::SUB_OVERRIDES, so the link below the
                // permission filter drops out for a role that cannot save.
                $menu['order'] = _('Order Boot Menu');
                // Deleted iPXE menu items, which can be restored (#2445).
                // Moved here from the About list. Gated on ipxe.view by
                // GLOBAL_SUB_OVERRIDES, so it shows for whoever may open the
                // page. SubMenuData::subMenu() has no ipxe case, so there is
                // no second copy to keep in step.
                $menu['recentlydeleted'] = _('Deleted Menu Items');
                break;
            case 'host':
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'pending',
                    _('Pending Hosts')
                );
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'pendingMacs',
                    _('Pending MACs')
                );
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'pendingAgents',
                    _('Pending Agents')
                );
                self::arrayInsertBefore(
                    'export',
                    $menu,
                    'agentTokens',
                    _('Agent Tokens')
                );
                break;
            case 'report':
                // Two kinds of screen under one menu, labeled as two.
                // Reports are aggregations over a window; Lists are the row
                // dumps, several of which are the right answer to "give me
                // the rows" and are not going anywhere. See ADR 0030 and
                // ReportManagement::AGGREGATIONS.
                //
                // A HEADER IS A KEY STARTING WITH '#', which is a sub name
                // no report can have -- `f` is base64 and every other sub is
                // alphanumeric. Keeping the array `link => label` matters:
                // SUB_MENULINK_DATA hands it to plugins below, and they
                // iterate it expecting strings.
                $reportlink = "file&f=";
                $menu = [];
                $groups = [
                    '#reports' => _('Reports'),
                    '#lists' => _('Lists')
                ];
                foreach (ReportManagement::groupedReports() as $key => $set) {
                    if ([] === $set) {
                        continue;
                    }
                    $menu['#' . $key] = $groups['#' . $key];
                    foreach ($set as $report) {
                        $menu[
                            sprintf(
                                '%s%s',
                                $reportlink,
                                base64_encode($report)
                            )
                        ] = ReportManagement::titleFor($report);
                    }
                }
                // No 'Import Reports' entry. The page behind it rendered a
                // file-upload form with no POST handler behind it -- FOG has
                // never had one, in 1.5 or 1.6 -- so the button ran, answered
                // 200 with the form's own HTML, and imported nothing.
                //
                // Not reinstated, because a report is PHP that this server
                // executes: an upload endpoint for one is an arbitrary-code
                // door, and FOG already has exactly one of those, built with
                // the gate such a thing needs. PluginManagement's archive
                // upload is off unless FOG_PLUGIN_UI_INSTALL_ENABLED is set
                // AND root has made FOG_PLUGIN_DIR writable, stages outside
                // the autoload path, and shows the admin the manifest before
                // anything is installed. Under ADR 0035 a custom report is
                // <plugin>/src/Reports/<Class>.php, so that route already
                // delivers one -- through the door with the locks on it.
        }

        $menu = array_filter($menu);

        self::$HookManager->processEvent(
            'SUB_MENULINK_DATA',
            [
                'menu' => &$menu,
                'node' => &$node,
                'refNode' => &$refNode
            ]
        );

        self::$HookManager->processEvent(
            'DELETE_MENULINK_DATA',
            [
                'menu' => &$menu,
                'node' => &$node,
                'refNode' => &$refNode
            ]
        );

        if ($all) {
            return $menu;
        }

        // A node the registry knows, that declares no `create` action, has
        // nothing to create -- so it must not advertise one.
        //
        // The permission filter below CANNOT catch this, which is the whole
        // reason this block exists separately. A '*' holder passes every
        // permission string handed to can(), including one naming an action
        // the node never declared, so `activity.create` and `audit.create`
        // both sailed through and put "Create New Activity" and "Create New
        // Audit" in the sidebar of two read-only log viewers. `sub=add`
        // there resolves to index() like any unknown sub, so the link did
        // not even go where it said.
        //
        // Derived from the registry rather than added to the hand-kept case
        // list above, because that list is where this went wrong: it already
        // carries home, client, schema, service, hwinfo and apidocs for
        // exactly this reason, and the next read-only node would have been
        // the seventh thing somebody had to remember. A node absent from the
        // registry is left alone -- that is a plugin page nothing has
        // claimed, and its menu is not ours to trim.
        $registry = Authorization::registry();
        if (isset($registry[$node])
            && !in_array('create', (array) $registry[$node], true)
        ) {
            unset($menu['add'], $menu['import']);
        }

        // Drop sub-menu links the user lacks permission for (add/import ->
        // create, multicast -> task, etc.). Presentation only -- dispatch
        // enforcement lives in FOGPageManager::render().
        foreach (array_keys($menu) as $subKey) {
            // A '#' key is a section label with no destination, so there is
            // no permission to resolve for it. Left in here and pruned
            // below instead, once it is known whether anything survived
            // under it.
            if (0 === strpos((string) $subKey, '#')) {
                continue;
            }
            $perm = Authorization::resolvePagePermission($node, $subKey, false);
            if (!Authorization::can($perm)) {
                unset($menu[$subKey]);
            }
        }

        // The unassigned view lists hosts, so it also needs host.view
        // (HardwareModelManagement::canSeeHosts()).
        if ('hardwaremodel' === $node && !Authorization::can('host.view')) {
            unset($menu['unassigned']);
        }

        // Multicast Image goes for a user whom Tasks > Active Multicast Tasks
        // serves in full; its old URL sends them there.
        if ('image' === $node && ImageManagement::tasksTabReplacesPage()) {
            unset($menu['multicast']);
        }

        $menu = self::pruneEmptyMenuSections($menu);

        // A lone "List All X" is not a sub-menu. It expands the parent to
        // offer one child that goes where the parent already goes, so it
        // costs a click and a chevron to arrive at the same page -- "Audit
        // Log -> List All Audits". _renderMenuNode() turns a childless node
        // into a direct link, which is how Tasks has always behaved.
        //
        // Derived rather than added to the hand-kept case list above,
        // because that list is where this keeps going wrong. It already
        // carries home, client, schema, service, hwinfo, apidocs and task
        // for related reasons, and the registry block above had to be
        // written separately for the same failure one step earlier. The
        // condition is the honest one: `list` is the DEFAULT sub every node
        // gets, so a node left holding only that has nothing to navigate.
        //
        // Applies after the two filters on purpose. A node whose `add` was
        // stripped for lacking `create` (the read-only log viewers) and one
        // whose `add` was stripped because THIS user may not create are the
        // same situation from the menu's point of view, and both should
        // collapse. Runs after the plugin hooks too, so a sub a plugin adds
        // keeps the node expanded.
        if (['list'] === array_keys($menu)) {
            $menu = [];
        }
        return $menu;
    }

    /**
     * Removes the secret fields from a list grid's JSON payload.
     *
     * Uses the same Route::stripSensitivePayload() the REST emitter uses,
     * so both tiers (list payload: tier 1 and tier 2) and plugin-declared
     * fields apply. A payload that does not decode to an array is returned
     * unchanged.
     *
     * @param string $json The grid payload from Route::getData().
     *
     * @return string
     */
    protected static function stripGridPayload($json)
    {
        $payload = json_decode((string)$json, true);
        if (!is_array($payload)) {
            return $json;
        }
        return json_encode(
            Route::stripSensitivePayload($payload),
            JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * Page default index
     *
     * @return void
     */
    public function index(...$args)
    {
        global $node;
        global $sub;
        if (false === self::$showhtml) {
            return;
        }
        // This is where list/search kind of happens.
        if (in_array($this->node, self::$searchPages)) {
            if (self::$ajax) {
                header('Content-Type: application/json');
                Route::listemGrid($this->childClass);
                $data = Route::getData();
                // Initialized to match indexDivDisplay()'s parameter default.
                // It was passed by reference while undeclared in this scope;
                // nothing here reads it back, so the key is kept for the
                // listeners that expect it rather than being made meaningful.
                $delNeeded = false;
                self::$HookManager->processEvent(
                    'AJAX_DATA_DISPLAY_CHANGE',
                    [
                        'data' => &$data,
                        'childClass' => &$this->childClass,
                        'main' => &$this,
                        'delNeeded' => &$delNeeded
                    ]
                );
                // Core's site boundary for the listed page. Re-lists with
                // the in-scope ids rather than dropping rows from the
                // payload above, so the row counts describe what the user
                // can actually see -- a filtered payload with the unscoped
                // totals still tells them how much exists outside their
                // scope. null means no boundary applies; an empty array is
                // a real deny-all and must still narrow the list.
                $scopeIDs = Authorization::scopedObjectIDs($this->node);
                if (null !== $scopeIDs) {
                    Route::listemGrid(
                        $this->childClass,
                        ['id' => $scopeIDs ?: [0]]
                    );
                    $data = Route::getData();
                }
                // Strip last: after the hook and after the scope re-list, so
                // neither can hand back a field the strip removed and no
                // path skips it. listem() returns rows whole on purpose
                // (LDAP bind, StorageGroup, the Product Keys report read the
                // values), so the grid emitter is where they leave. Without
                // this the storagenode grid sent every node's FTP pass and
                // key to any storagenode.view holder.
                echo self::stripGridPayload($data);
                exit;
            }
            $this->title = $this->_listTitle();
            $this->indexDivDisplay();
        } else {
            $vals = function ($value, $key) {
                return sprintf(
                    '%s : %s',
                    $key,
                    $value
                );
            };
            if (count($args ?: []) > 0) {
                array_walk($args, $vals);
            }
            printf(
                _('Index page of: %s%s'),
                self::shortName($this),
                (
                    count($args ?: []) ?
                    sprintf(_(', Arguments = %s'), implode(', ', $args)) :
                    ''
                )
            );
        }
    }
    /**
     * Set's value to key
     *
     * @param string $key   the key to set
     * @param mixed  $value the value to set
     *
     * @return object
     */
    public function set($key, $value)
    {
        $this->data[$key] = $value;
        return $this;
    }
    /**
     * Gets the value in the key
     *
     * @param string $key the key to get
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->data[$key];
    }
    /**
     * Return the information
     *
     * @return string
     */
    public function __toString()
    {
        return $this->process();
    }
    /**
     * Print the information
     *
     * @param int    $colsize    Col size
     * @param string $tableId    The table id.
     * @param string $buttons    Any buttons to pass in.
     * @param string $tableClass The class for the table css.
     * @param bool   $serverSide Is the table to be server side or not.
     *
     * @return void
     */
    public function render(
        $colsize = 12,
        $tableId = 'dataTable',
        $buttons = '',
        $tableClass = 'display table table-bordered table-striped',
        $serverSide = true
    ) {
        echo $this->process(
            $colsize,
            $tableId,
            $buttons,
            $tableClass,
            $serverSide
        );
    }
    /**
     * Normalizes a webroot into the bare path used to build URLs.
     *
     * GH-529: pages used to build server and storage-node URLs with a literal
     * '/fog/', so nothing reached a FOG installed anywhere else. The webroot
     * reaches us in every shape -- '/fog/', 'fog', '/fog', '' -- because it is
     * written by the installer, edited by hand in FOG Settings, and carried
     * per-node in ngmWebroot, so normalize rather than trust the stored form.
     *
     * Returns the bare form ('fog', 'apps/fog') because every caller supplies
     * its own surrounding slashes.
     *
     * Pass a storage node's own webroot when addressing that node -- a node
     * need not share this server's -- and omit it when addressing this server.
     *
     * @param string|null $webroot the node's webroot, or null for this server
     *
     * @return string
     */
    public static function webrootPath($webroot = null)
    {
        $webroot = trim((string)$webroot, '/');
        if ($webroot === '') {
            $webroot = trim((string)self::getSetting('FOG_WEB_ROOT'), '/');
        }
        return $webroot === '' ? 'fog' : $webroot;
    }
    /**
     * The URL of a script on a storage node.
     *
     * @param mixed  $ip      the node's address
     * @param mixed  $webroot the node's webroot
     * @param string $script  the script, relative to the webroot
     *
     * @return string
     */
    public static function nodeUrl($ip, $webroot, string $script): string
    {
        return (string)filter_var(
            sprintf(
                '%s://%s/%s/%s',
                self::$httpproto,
                // Bracket an IPv6 literal: URL host part.
                self::urlHost($ip),
                self::webrootPath($webroot),
                $script
            ),
            FILTER_SANITIZE_URL
        );
    }
    /**
     * Whether a URL is the nodeUrl() of a node that the signed-in user may
     * see. The whole URL is compared, so no other port, path or query passes.
     *
     * @param string $url    the URL from the browser
     * @param string $script the script, relative to the webroot
     *
     * @return bool
     */
    public static function isNodeUrl(string $url, string $script): bool
    {
        foreach (StorageNode::visibleRows(['ip', 'webroot']) as $node) {
            if (self::nodeUrl($node['ip'], $node['webroot'], $script) === $url) {
                return true;
            }
        }

        return false;
    }
    /**
     * Makes the action url update with the tab.
     *
     * @param string $tab What tab to associate this with.
     * @param int    $id  The id, if required.
     *
     * @return string
     */
    public static function makeTabUpdateURL($tab, $id = -1)
    {
        global $node;
        global $sub;
        return "../management/index.php?node=$node"
            . "&sub=$sub"
            . ($id > 0 ? "&id=$id" : '')
            . "&tab=$tab";
    }
    /**
     * Displays an alert for the user.
     *
     * @param string $title       The title of the alert.
     * @param string $body        The body of the alert.
     * @param string $type        The type of alert.
     * @param bool   $dismissable Allow the alert to be dismissed.
     * @param bool   $isCallout   Is the alert calling out something?
     *
     * @return void
     */
    public static function displayAlert(
        $title,
        $body,
        $type,
        $dismissable = true,
        $isCallout = false
    ) {
        // Bootstrap's dismiss trigger closes data-bs-target, else
        // button.closest('.alert'). A callout has no .alert, so name it (#2596).
        // Random, not a per-request counter: pages load over AJAX, so two
        // fragments that each start at 1 can share one page.
        $calloutId = '';
        if ($isCallout && $dismissable) {
            $calloutId = 'fog-callout-' . bin2hex(random_bytes(6));
        }
        echo '<div';
        if ($calloutId) {
            echo ' id="' . $calloutId . '"';
        }
        echo ' class="';
        echo(
            $isCallout ?
            'callout callout-' :
            'alert alert-'
        );
        echo $type;
        if ($dismissable) {
            echo ' alert-dismissible';
        }
        echo '">';
        if ($dismissable) {
            echo self::makeButton(
                '',
                '',
                'btn-close',
                'type="button" data-bs-dismiss="alert"'
                . ($calloutId ? ' data-bs-target="#' . $calloutId . '"' : '')
                . ' aria-label="' . _('Close') . '"'
            );
        }
        echo '<h4>'
            . $title
            . '</h4>';
        echo $body;
        echo '</div>';
    }
    /**
     * Builds a standard AdminLTE card: header, body and optional footer.
     *
     * Replaces a hand-echoed card-header/card-body/card-footer skeleton.
     * Returns a string so callers can compose it (e.g. wrap in a <form>).
     *
     * Used by the FOG Configuration and Network pages. It lives here, not on
     * FOGConfigurationPage, because the Network pages moved out of that
     * class and need the same card.
     *
     * @param string $title The box title (already translated/escaped).
     * @param string $body  The card-body HTML.
     * @param array  $opts  color, collapse, help, footer, id, bodyId,
     *                      bodyClass, bodyAttrs.
     *
     * @return string
     */
    protected function _box($title, $body, array $opts = [])
    {
        $color     = $opts['color']     ?? 'solid';
        $collapse  = $opts['collapse']  ?? false;
        $help      = $opts['help']      ?? '';
        $footer    = $opts['footer']    ?? '';
        $id        = $opts['id']        ?? '';
        $bodyId    = $opts['bodyId']    ?? '';
        $bodyClass = $opts['bodyClass'] ?? '';
        $bodyAttrs = $opts['bodyAttrs'] ?? '';

        $o = '';
        if ($id !== '') {
            $o .= '<div id="' . $id . '">';
        }
        $cardClass = ($color === 'solid' || $color === '')
            ? 'card'
            : 'card card-' . $color . ' card-outline';
        $o .= '<div class="' . $cardClass . '">';
        // A card inside a tab pane carries no title of its own -- the tab is
        // the title -- and an empty header renders as a bare bar above the
        // content. Nothing else can suppress it, so an empty title with
        // nothing else to put up there means no header at all.
        $hasHeader = ($title !== '' || $help !== '' || $collapse);
        if ($hasHeader) {
            $o .= '<div class="card-header">';
            if ($collapse) {
                $o .= '<div class="card-tools float-end">'
                    . self::$FOGCollapseBox
                    . '</div>';
            }
            $o .= '<h4 class="card-title">' . $title . '</h4>';
            if ($help !== '') {
                $o .= '<p class="form-text">' . $help . '</p>';
            }
            $o .= '</div>';
        }
        $o .= '<div class="card-body'
            . ($bodyClass !== '' ? ' ' . $bodyClass : '')
            . '"'
            . ($bodyId !== '' ? ' id="' . $bodyId . '"' : '')
            . ($bodyAttrs !== '' ? ' ' . $bodyAttrs : '')
            . '>';
        $o .= $body;
        $o .= '</div>';
        if ($footer !== '') {
            $o .= '<div class="card-footer">' . $footer . '</div>';
        }
        $o .= '</div>';
        if ($id !== '') {
            $o .= '</div>';
        }
        return $o;
    }
    /**
     * Emits a JSON response and exits. Centralizes the content-type header +
     * status code + json_encode + exit pattern repeated by the *Post methods.
     *
     * Lives here for the same reason as _box(): FOGConfigurationPage and
     * NetworkManagement both use it.
     *
     * @param int   $code    HTTP status code.
     * @param array $payload Data to JSON-encode.
     *
     * @return never
     */
    protected function _jsonExit($code, array $payload)
    {
        header('Content-type: application/json');
        $this->jsonSend($code, json_encode($payload));
    }
    /**
     * Refuses a GET on an endpoint that only acts on POST.
     *
     * These exist because of how FOGPageManager::render() dispatches, and
     * that mechanism is worth stating once rather than being rediscovered:
     *
     *     if (!method_exists($class, $method)) { $method = 'index'; }
     *     ...
     *     if (self::$post && method_exists($class, $method.'Post')) { ... }
     *
     * The BASE method is looked up FIRST. A sub implemented only as
     * fooPost() never gets as far as the second test -- $method has already
     * been rewritten to 'index' -- so the request renders the node's
     * default page instead. The endpoint then answers HTTP 200 with that
     * page and jQuery hands $.notifyFromAPI a string: no token, no error, a
     * toast that says nothing. Nothing is logged, because as far as FOG is
     * concerned the request succeeded.
     *
     * issueAPITokenFor, cacheFlush and cacheRefresh were all shipped that
     * way. So the base methods exist to be FOUND, and refuse the verb they
     * were never meant to serve rather than silently doing the POST's work
     * on a GET.
     *
     * Hoisted here from FOGConfigurationPage because the API token and
     * webhook pages left it. Named _postOnlyRefusal(), not _postOnly():
     * ImageManagement has its own private _postOnly($title), and a protected
     * parent method of that name is a fatal error in the child.
     *
     * @return void
     */
    protected function _postOnlyRefusal()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Request refused')
            ]
        );
    }
    /**
     * The posted remitems[] as integers.
     *
     * Read through filter_input_array() with FILTER_REQUIRE_ARRAY, the way
     * FOGPage::deletemulti() reads the same field, and not from $_POST. A
     * missing or malformed field is an empty list.
     *
     * Hoisted here from FOGConfigurationPage, with _postOnlyRefusal().
     *
     * @return array
     */
    protected static function postedRemItems()
    {
        $posted = filter_input_array(
            INPUT_POST,
            ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        return array_map('intval', (array)($posted['remitems'] ?? []));
    }
    /**
     * Makes a button element for us.
     *
     * @param string $id    The id of the button
     * @param string $text  The text for the button.
     * @param string $class The class to associated to the button.
     * @param string $props Any additional properies to append to the button.
     *
     * @return string
     */
    public static function makeButton($id, $text, $class, $props = '')
    {
        // Hidden, not left out: the tab scripts read the post's action and
        // method from these buttons.
        if (self::_isEditLocked($id) || self::_isDeleteRefused($id)) {
            $class .= ' d-none';
        }
        ob_start();
        echo '<button';
        if ($id) {
            echo ' id="'
                . $id
                . '"';
        }
        if ($class) {
            echo ' class="'
                . $class
                . '"';
        }
        if ($props) {
            echo " $props";
        }
        echo '>';
        echo $text;
        echo '</button>';
        return ob_get_clean();
    }
    /**
     * Whether this is an edit page's Delete for a user whom its post refuses.
     *
     * general-delete posts to sub=delete, which needs the delete permission,
     * not edit. It is checked here so that plugin pages are covered too.
     *
     * @param string $id The id of the button.
     *
     * @return bool
     */
    private static function _isDeleteRefused($id)
    {
        global $node;
        return 'general-delete' === $id
            && !Authorization::can(
                Authorization::resolvePagePermission($node, 'delete', true)
            );
    }
    /**
     * Draws with the edit lock on. See $_editLocked.
     *
     * For a page whose post also checks the object, not only the permission.
     *
     * @param callable $draw What to draw.
     *
     * @return void
     */
    protected static function drawEditLocked(callable $draw)
    {
        $wasLocked = self::$_editLocked;
        self::$_editLocked = true;
        try {
            $draw();
        } finally {
            self::$_editLocked = $wasLocked;
        }
    }
    /**
     * Whether the edit lock hides this button. See $_editLocked.
     *
     * @param string $id The id of the button.
     *
     * @return bool
     */
    private static function _isEditLocked($id)
    {
        if (!self::$_editLocked) {
            return false;
        }
        $id = (string)$id;
        if (in_array($id, self::EDIT_LOCKED_BUTTONS, true)) {
            return true;
        }
        // tasking-send posts the deploy form to sub=deploy, and a -create-send
        // button posts to another page (renderAssocCreate()). Each keeps its
        // own check. The two Remove buttons post to deleterule and deletealias,
        // which need delete, not edit; their pages draw them for that right.
        return !in_array(
            $id,
            [
                'tasking-send',
                'hardwaremodel-rule-remove',
                'hardwaremanufacturer-alias-remove'
            ],
            true
        )
            && preg_match('/(?<!-create)-(send|save|remove)$/', $id);
    }
    /**
     * Makes the single pause/resume auto-refresh toggle button.
     *
     * These used to be two buttons with one always disabled, so every pane
     * permanently rendered a dead control. One button that relabels itself
     * means the only thing on screen is the action you can actually take.
     *
     * Both labels ride along as data attributes so gettext stays server-side
     * and the JS only has to swap text. The color is fixed for the life of
     * the button -- state is carried by the label, not by a color change --
     * so callers pass whatever class fits their footer (primary when it is
     * the rightmost right-side button, secondary when something else there
     * already holds primary). Wire it up with $.registerReloadToggle().
     *
     * @param string $id    The id of the button.
     * @param string $class The class to associate to the button.
     *
     * @return string
     */
    public static function makeReloadToggle($id, $class = 'btn btn-primary float-end')
    {
        $pause = _('Pause Reload');
        $resume = _('Resume Reload');
        return self::makeButton(
            $id,
            $pause,
            trim($class . ' reload-toggle'),
            'type="button" data-paused="0"'
            . ' data-pause-label="' . \Initiator::e($pause) . '"'
            . ' data-resume-label="' . \Initiator::e($resume) . '"'
        );
    }
    /**
     * Helps make a split button.
     *
     * @param string $id            The id of the main button
     * @param string $text          The text for dropdown button.
     * @param array  $dropdownArray The dropdown items. This item is in order of:
     *                              [
     *                              [
     *                              'id' => 'someID',
     *                              'text' => 'SomeButtonText',
     *                              'props' => 'action="SomeAction" method="post"',
     *                              'class' => 'moreClassesForTheItem',
     *                              'button' => true for a <button> in place
     *                              of a link, so a script can disable it
     *                              ],
     *                              [
     *                              'divider' => true,
     *                              'id' => 'idAfterDivider',
     *                              'text' => 'textAfterDivider'
     *                              ]
     *                              ]
     * @param string $pull          Pull the button group.
     * @param string $class         The class to give.
     * @param string $props         Properties for the base button.
     * @param string $toggleProps   Properties for the button that opens the
     *                              menu. A menu item is a link, so the way to
     *                              turn the items off is to disable this one.
     * @param string $mainClass     More classes for the base button alone.
     *
     * @return string
     */
    public static function makeSplitButton(
        $id,
        $text,
        $dropdownArray,
        $pull = 'right',
        $class = 'secondary',
        $props = '',
        $toggleProps = '',
        $mainClass = ''
    ) {
        ob_start();
        $float = ('left' === $pull) ? 'float-start' : 'float-end';
        // The whole group: the dropdown items act as the main button does.
        echo '<div class="btn-group '
            . $float
            . (self::_isEditLocked($id) ? ' d-none' : '')
            . '">';
        echo '<button type="button" class="btn btn-'
            . $class
            . ($mainClass ? ' ' . $mainClass : '')
            . '"'
            . ($id ? ' id="' . $id . '"' : '')
            . ($props ? ' ' . $props : '')
            . '>';
        echo $text;
        echo '</button>';
        // The menu belongs to the whole button, so it starts at the left edge
        // of the group and not at the arrow.
        echo '<button type="button" class="btn btn-'
            . $class
            . ' dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" data-bs-reference="parent"'
            . ($toggleProps ? ' ' . $toggleProps : '')
            . '>';
        echo '<span class="visually-hidden">'
            . _('Toggle Dropdown')
            . '</span>';
        echo '</button>';
        echo '<ul class="dropdown-menu" role="menu">';
        foreach ($dropdownArray as &$dropdown) {
            $divider = isset($dropdown['divider']) ? $dropdown['divider']: '';
            if ($divider) {
                echo '<li><hr class="dropdown-divider"></li>';
            }
            $href = isset($dropdown['href']) ? $dropdown['href'] : '#';
            $did = isset($dropdown['id']) ? ' id="' . $dropdown['id'] . '"' : '';
            $dprops = isset($dropdown['props']) ? ' ' . $dropdown['props'] . ' ' : '';
            $dtext = isset($dropdown['text']) ? $dropdown['text'] : '';
            $dclass = isset($dropdown['class']) ? ' ' . $dropdown['class'] : '';
            echo '<li>';
            if (!empty($dropdown['button'])) {
                echo '<button type="button" class="dropdown-item' . $dclass . '"'
                    . $did
                    . $dprops
                    . '>'
                    . $dtext
                    . '</button></li>';
                unset($dropdown);
                continue;
            }
            echo '<a class="dropdown-item' . $dclass . '" href="'
                . $href
                . '"'
                . $did
                . $dprops
                . '>'
                . $dtext
                . '</a>';
            echo '</li>';
            unset($dropdown);
        }
        echo '</ul>';
        echo '</div>';
        return ob_get_clean();
    }
    /**
     * One button for related actions of a list: the first action is the
     * button, and the others are in its menu.
     *
     * The caller leaves out an action that the user may not use, so the next
     * one becomes the button. One action alone gets no menu. Every action is a
     * <button>, so the list's script finds it by ID and can disable it in both
     * places.
     *
     * @param array  $actions [['id' =>, 'text' =>, 'props' =>, 'class' =>]]
     * @param string $pull    'left' or 'right'
     * @param string $class   the color, as in btn-<class>
     *
     * @return string '' for no action
     */
    public static function makeActionGroup(array $actions, $pull, $class = 'secondary')
    {
        $main = array_shift($actions);
        if (null === $main) {
            return '';
        }
        $props = $main['props'] ?? '';
        $more = $main['class'] ?? '';
        if (count($actions) < 1) {
            return self::makeButton(
                $main['id'],
                $main['text'],
                trim('btn btn-' . $class . ('left' === $pull ? ' float-start ' : ' float-end ') . $more),
                trim('type="button" ' . $props)
            );
        }
        foreach ($actions as &$action) {
            $action['button'] = true;
            unset($action);
        }
        return self::makeSplitButton($main['id'], $main['text'], $actions, $pull, $class, $props, '', $more);
    }
    /**
     * The row of buttons below a list.
     *
     * fogSyncActionBox() of fog.common.js shows the hint on a button that is
     * off because no row is selected.
     *
     * @param string $buttons the buttons
     *
     * @return string '' for no button
     */
    public static function actionBox($buttons)
    {
        if ('' === (string)$buttons) {
            return '';
        }
        return '<div class="btn-actionbox" data-select-hint="'
            . \Initiator::e(_('Select one or more rows first')) . '">'
            . $buttons
            . '</div>';
    }
    /**
     * Makes a modal for us.
     *
     * @param string $id     The id of the modal.
     * @param string $header The header of the modal.
     * @param string $body   The body of the modal.
     * @param string $footer The footer of the modal.
     * @param string $class  The class to assign the modal.
     * @param string $type   The type of the modal.
     * @param string $size   Optional modal-dialog size class (e.g. modal-lg).
     *
     * @return string
     */
    public static function makeModal(
        $id,
        $header,
        $body,
        $footer,
        $class = '',
        $type = 'default',
        $size = ''
    ) {
        ob_start();
        echo '<div class="modal modal-'
            . $type
            . ' fade'
            . (
                $class ?
                ' '. $class :
                ''
            )
            . '" style="display: none;" id="'
            . $id
            . '" tabindex="-1">';
        echo '<div class="modal-dialog'
            . ($size ? ' ' . $size : '')
            . '">';
        echo '<div class="modal-content">';
        echo '<div class="modal-header">';
        echo $header;
        echo '</div>';
        echo '<div class="modal-body">';
        echo $body;
        echo '</div>';
        echo '<div class="modal-footer">';
        echo $footer;
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        return ob_get_clean();
    }
    /**
     * The read-only list dialog behind the clickable counts on the Overview
     * pages and the group pages ($.overviewListCount in fog.common.js).
     *
     * Echo it once per page, outside the pane: a pane is replaced on every
     * selection. data-can names the kinds of row the viewer may list, so the
     * script draws no button for a list the viewer could not open from that
     * kind's own page.
     *
     * @param array  $can   Nouns (host, image, snapin, storagenode) the page
     *                      may list. A noun the user lacks .view on is left
     *                      out.
     * @param string $empty What an empty list says. '' is the generic text;
     *                      the group pages keep their own.
     *
     * @return string
     */
    public static function overviewListModal(array $can = [], $empty = '')
    {
        if ('' === (string)$empty) {
            $empty = _('Nothing to list.');
        }
        $allowed = [];
        foreach ($can as $noun) {
            if (Authorization::can((string)$noun . '.view')) {
                $allowed[] = (string)$noun;
            }
        }
        return self::makeModal(
            'overview-list-modal',
            '<h4 class="modal-title" id="overview-list-title">'
            . \Initiator::e(_('Members')) . '</h4>',
            '<div id="overview-list-body" data-can="'
            . \Initiator::e(implode(' ', $allowed))
            . '" data-title="' . \Initiator::e(_('Members'))
            . '" data-loading="'
            . \Initiator::e(_('Loading...')) . '" data-empty="'
            . \Initiator::e((string)$empty) . '" data-error="'
            . \Initiator::e(_('Unable to load the list.')) . '"></div>',
            self::makeButton(
                'overview-list-close',
                _('Close'),
                'btn btn-outline-secondary',
                'type="button" data-bs-dismiss="modal"'
            ),
            '',
            'default',
            'modal-sm modal-dialog-scrollable'
        );
    }
    /**
     * Would the server accept this user's post to a sub? A control that posts
     * there is drawn only then. The answer is the server check's own.
     *
     * @param string $node the node the control posts to
     * @param string $sub  the sub the control posts to
     *
     * @return bool
     */
    protected static function mayPost($node, $sub)
    {
        return Authorization::can(
            Authorization::resolvePagePermission($node, $sub, true)
        );
    }
    /**
     * Texts for a page's JS, as escaped data- attributes.
     *
     * The Boot PIN forms render every text their JS shows with _() into
     * data- attributes, so the JS carries no English. One copy of the
     * escaping for all of them.
     *
     * @param array $data The attribute name after data-, to its value.
     *
     * @return string Each pair as ' data-name="value"', escaped.
     */
    protected static function dataAttributes(array $data)
    {
        $attrs = '';
        foreach ($data as $key => $value) {
            $attrs .= ' data-' . $key . '="' . \Initiator::e($value) . '"';
        }
        return $attrs;
    }
    /**
     * The request state of a Boot PIN modal: how long the PIN works (#2638).
     *
     * Shared by the image Boot PIN tab (prefix image-boot-pin) and the
     * multicast PIN modal (prefix boot-pin). A number and a unit, or an exact
     * "Expires at", and a preview line. fog.bootpin.lifetime.js converts the
     * choice to the minutes the server takes; the server still enforces the
     * maximum.
     *
     * Every text the JS shows is rendered here with _() into a data-
     * attribute, so the JS carries no English. A unit whose shortest length
     * is longer than BootPin::maxMinutes() is disabled, not hidden, so the
     * administrator sees it exists and can raise the maximum.
     *
     * @param string $prefix The id prefix: boot-pin or image-boot-pin.
     *
     * @return string
     */
    public static function bootPinRequestFields($prefix)
    {
        $max = BootPin::maxMinutes();
        $default = BootPin::humanMinutes(BootPin::pinMinutes());
        // The unit, its label and its shortest length in minutes. A month is
        // at least 28 days, a year at least 365. The values must match the
        // FIXED and CALENDAR tables in fog.bootpin.lifetime.js, which does
        // the conversion; this table only decides which units are disabled.
        $units = [
            'minutes' => [_('Minutes'), 1],
            'hours' => [_('Hours'), 60],
            'days' => [_('Days'), 1440],
            'weeks' => [_('Weeks'), 10080],
            'months' => [_('Months'), 40320],
            'years' => [_('Years'), 525600]
        ];
        $options = '';
        foreach ($units as $value => $unit) {
            $options .= '<option value="' . $value . '"'
                . ('minutes' === $value ? ' selected' : '')
                . ($unit[1] > $max ? ' disabled' : '')
                . '>' . \Initiator::e($unit[0]) . '</option>';
        }
        $data = [
            'max-minutes' => (string)$max,
            // %1$s is the minutes-text, %2$s the hours-text, %3$s the date.
            'preview' => _('%1$s (%2$s) · expires %3$s (this computer\'s clock)'),
            // Count-neutral abbreviations, each a whole phrase with its
            // number, so a translator can move the number.
            'minutes-text' => _('%1$s min'),
            'hours-text' => _('%1$s h'),
            'default-text' => sprintf(_('Default lifetime: %s'), $default),
            'error-past' => _('Expires at must be later than now.'),
            'error-min' => _('A PIN must work for at least 1 minute.'),
            'error-max' => sprintf(
                _('That is longer than the maximum of %s.'),
                BootPin::humanMinutes($max)
            )
        ];
        // "Expires at" replaces the number and the unit.
        $lifetime = self::fieldWhen([], [], [$prefix . '-expires-at' => '']);
        return '<div id="' . $prefix . '-request"' . self::dataAttributes($data) . '>'
            . '<label for="' . $prefix . '-amount">'
            . _('Lifetime')
            . '</label>'
            . '<div class="input-group">'
            . '<input type="number" class="form-control" id="'
            . $prefix . '-amount" min="0" step="any"' . $lifetime . '/>'
            . '<select class="form-select" id="' . $prefix . '-unit" '
            . 'aria-label="' . \Initiator::e(_('Unit')) . '"' . $lifetime . '>'
            . $options
            . '</select>'
            . '</div>'
            . '<p class="form-text">'
            . sprintf(_('Default: %s'), $default)
            . '</p>'
            . '<p class="form-text">'
            . sprintf(_('Maximum: %s'), BootPin::humanMinutes($max))
            . '</p>'
            . '<label for="' . $prefix . '-expires-at">'
            . _('Expires at')
            . '</label>'
            . '<input type="datetime-local" class="form-control" id="'
            . $prefix . '-expires-at"/>'
            . '<p class="form-text">'
            . _('Optional. When set, it replaces the lifetime above.')
            . '</p>'
            . '<p id="' . $prefix . '-preview" aria-live="polite"></p>'
            . '</div>';
    }
    /**
     * The dialog with the create form of the page, addModal().
     *
     * process() draws it behind Add. A page that offers the create somewhere
     * else as well (Storage Sync -> Overview) draws the same one.
     *
     * @return string Empty for a page with no create form.
     */
    protected function renderCreateModal()
    {
        global $node;
        if (!method_exists($this, 'addModal')) {
            return '';
        }
        ob_start();
        $this->addModal();
        $add = ob_get_clean();
        return self::makeModal(
            'createnewModal',
            // A page whose node reads badly capitalized
            // ("Hardwaremanufacturer") says the whole title itself.
            method_exists($this, 'createModalTitle') ?
            $this->createModalTitle() :
            (self::_nodeMenuStrings($node)['add']
                ?? _('Create New') . ' ' . ucfirst(_($node))),
            $add,
            self::makeButton(
                'closecreateModal',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'send',
                _('Create'),
                'btn btn-primary float-end'
            ),
            '',
            'primary',
            'modal-lg'
        );
    }
    /**
     * Process the information
     *
     * @param int    $colsize    Column Size.
     * @param string $tableId    The id to give the table.
     * @param string $buttons    Buttons to append to the table.
     * @param string $tableClass Class to associate with the table.
     * @param bool   $serverSide Is this table a serverSide processing table.
     *
     * @return string
     */
    public function process(
        $colsize = 12,
        $tableId = 'dataTable',
        $buttons = '',
        $tableClass = '',
        $serverSide = true
    ) {
        try {
            unset($actionbox);
            global $sub;
            global $node;
            $actionbox = '';
            $modals = '';
            if ($sub == 'list') {
                // Tasks are canceled per-pane, never deleted; the tabbed
                // task page hits sub=list via the no-sub default, so keep
                // the delete actionbox off it. Activity, the audit log and
                // agent activity are read-only views of the event logs --
                // ?node=X&sub=list resolves to index() like any unknown sub
                // does, and without this they would draw a "Delete selected"
                // none of them implements. For the audit trail there is
                // nothing to implement it WITH: auditlog and auditchange
                // have no delete route anywhere in FOG (ADR 0021
                // Decision 8).
                //
                // Read from the page, not from its node name. The list this
                // replaces had to be edited every time a read-only page was
                // added and was not when Agent Activity arrived, so that
                // page shipped a red Delete selected it could not honor.
                if ($this->selectable) {
                    // Each control is drawn for a user whom the post behind
                    // it accepts: the permission comes from the resolver that
                    // the server check uses.
                    $may = static function ($action) use ($node) {
                        return Authorization::can(
                            Authorization::resolvePagePermission(
                                $node,
                                $action,
                                true
                            )
                        );
                    };
                    $canDelete = '' !== $this->deleteSub
                        && $may($this->deleteSub);
                    // A page that passes its own #deleteSelected in $buttons
                    // (API tokens, Boot PINs, Webhooks) gets one button, not
                    // two: the second had no handler, so it never disabled
                    // and sat beside the real one.
                    if ($canDelete
                        && false === strpos($buttons, 'id="deleteSelected"')
                    ) {
                        $actionbox .= self::makeButton(
                            'deleteSelected',
                            _('Delete selected'),
                            'btn btn-danger float-start'
                        );
                    }
                    // Below, a page says that it has an action by defining its
                    // method, so the toolbar does not learn a node name.
                    //
                    // The LEFT side acts ON the rows that are ticked: Delete
                    // selected alone, then one button for what edits them. The
                    // RIGHT side starts something: one button for the tasks,
                    // beside Add. See makeActionGroup(). No margin class: the
                    // stylesheet joins each side ("Joined button rows" in
                    // fog-default-ui.scss).
                    $edit = [];
                    if (method_exists($this, 'massEditActions')
                        && $may('massedit')
                    ) {
                        $mass = $this->massEditActions();
                        $edit = $mass['items'];
                        $modals .= $mass['modal'];
                    }
                    $editGroups = 'host' === $node && $may('savegroup');
                    if ($editGroups) {
                        $edit[] = [
                            // Not "Add selected to group" any more: the
                            // modal behind it removes as well now (ADR
                            // 0038 Decision 16a requirement 2). The id is
                            // unchanged, because it is what
                            // fog.host.list.js addresses the button by.
                            'id' => 'addSelectedToGroup',
                            'text' => _('Edit groups'),
                            'props' => 'disabled'
                        ];
                    }
                    if (method_exists($this, 'hardwareModelActions')) {
                        $hwm = $this->hardwareModelActions();
                        $edit = array_merge($edit, $hwm['items']);
                        $modals .= $hwm['modal'];
                    }
                    // The account and the API access of the ticked users.
                    if (method_exists($this, 'accessActions')
                        && $may('access')
                    ) {
                        $access = $this->accessActions();
                        $edit = array_merge($edit, $access['items']);
                        $modals .= $access['modal'];
                    }
                    if (PeerExportOrigin::canConfirm((string)$node)) {
                        $edit[] = [
                            'id' => 'confirmExportOrigin',
                            'text' => _('These belong to this server'),
                            'props' => 'disabled'
                        ];
                    }
                    $actionbox .= self::makeActionGroup($edit, 'left');
                    // Enable, Disable, Replicate on and Replicate off (#3843).
                    if (method_exists($this, 'itemSwitchActions')
                        && $may('itemswitch')
                    ) {
                        $switch = $this->itemSwitchActions();
                        $actionbox .= $switch['button'];
                        $modals .= $switch['modal'];
                    }
                    // Add comes before the tasks: the first float-end button is
                    // the rightmost one. A new storage node also needs full
                    // access (StorageNode::assertAssignable()).
                    if (method_exists($this, 'addModal') && $may('add')
                        && ('storagenode' !== $node || Authorization::can('*'))
                    ) {
                        $actionbox .= self::makeButton(
                            'createnew',
                            _('Add'),
                            'btn btn-primary float-end'
                        );
                        $modals .= $this->renderCreateModal();
                    }
                    // deployMulti and taskPowerMulti, the two posts behind the
                    // tasks, take the same permission. Green, because a task
                    // starts work on machines and changes no record.
                    if (method_exists($this, 'queueTaskActions')
                        && $may('deploymulti')
                    ) {
                        $queue = $this->queueTaskActions();
                        $actionbox .= self::makeActionGroup($queue['items'], 'right', 'success');
                        $modals .= $queue['modal'];
                    }
                    if ($editGroups) {
                        $modals .= self::makeModal(
                            'addToGroupModal',
                            _('Group Membership'),
                            '<select id="groupSelect" class="" '
                            . 'name="" multiple="multiple">'
                            . '</select>'
                            . '<p class="form-text mt-2 mb-0">'
                            . _(
                                'A name that is not already a group is'
                                . ' created when you add. Remove only works'
                                . ' on groups that exist.'
                            )
                            . '</p>',
                            self::makeButton(
                                'closeGroupModal',
                                _('Cancel'),
                                'btn btn-outline-secondary float-start',
                                'data-bs-dismiss="modal"'
                            )
                            // Add is emitted FIRST of the two float-end
                            // buttons and so renders rightmost: floated
                            // elements stack against the edge in emission
                            // order, which is the same thing that decided
                            // where the mass edit button sits. Reads
                            // "Remove | Add" left to right, with the
                            // non-destructive one under the cursor's usual
                            // resting place.
                            . self::makeButton(
                                'confirmGroupAdd',
                                _('Add'),
                                'btn btn-primary float-end ms-2'
                            )
                            . self::makeButton(
                                'confirmGroupRemove',
                                _('Remove'),
                                'btn btn-outline-danger float-end'
                            ),
                            '',
                            'info'
                        );
                    }
                    $modals .= !$canDelete ? '' : self::makeModal(
                        'deleteModal',
                        _('Confirm delete'),
                        // Confirmation, not a password: the confirm button
                        // names how many items go, and that is the check.
                        // A type Recently Deleted keeps can be restored (#3158).
                        // Menu items have a list of their own (#4518), and
                        // its node is not a type name of the bin.
                        '<p>' . (
                            'ipxe' === $node
                                ? _('The selected items go to Deleted Menu Items. You can restore them from there.')
                                : (
                                    isset(RecycleBin::types()[$node])
                                        ? _('The selected items go to Recently Deleted. You can restore them from there.')
                                        : _('This cannot be undone.')
                                )
                        ) . '</p>'
                        // The list script writes the number of hosts that
                        // lose the selected certificates (#4440).
                        . (
                            'certificate' !== $node ? '' :
                            '<p id="certificate-delete-impact" data-text="'
                            . \Initiator::e(_('Hosts that lose these certificates: %s.'))
                            . '"></p>'
                        )
                        . (
                            in_array($node, ['snapin', 'image', 'group']) ?
                            self::makeLabel(
                                'col-form-label',
                                (
                                    in_array($node, ['snapin', 'image']) ?
                                    'andFile' : 'andHosts'
                                ),
                                self::makeInput(
                                    '',
                                    (
                                        in_array($node, ['snapin', 'image']) ?
                                        'andFile' :
                                        'andHosts'
                                    ),
                                    '',
                                    'checkbox',
                                    (
                                        in_array($node, ['snapin', 'image']) ?
                                        'andFile' :
                                        'andHosts'
                                    )
                                )
                                . ' '
                                . (
                                    in_array($node, ['snapin', 'image']) ?
                                    _('Remove associated files when they leave Recently Deleted') :
                                    _('Delete associated hosts')
                                )
                            ) :
                            ''
                        ),
                        self::makeButton(
                            'closeDeleteModal',
                            _('Cancel'),
                            'btn btn-outline-secondary float-start',
                            'data-bs-dismiss="modal"'
                        )
                        . self::makeButton(
                            'confirmDeleteModal',
                            _('Delete {0} {node}'),
                            'btn btn-outline-secondary float-end'
                        ),
                        '',
                        'danger'
                    );
                }
            }
            $actionbox .= $buttons;
            self::$HookManager->processEvent(
                'ACTIONBOX',
                ['actionbox' => &$actionbox]
            );
            $actionbox = self::actionBox($actionbox);
            ob_start();
            echo '<table id="'
                . $tableId
                . '" class="'
                . $tableClass
                . '">';
            if (isset($this->data['error']) && $this->data['error']) {
                echo '<thead><tr class="header"></tr></thead>';
                echo '<tbody>';
                $tablestr = '<tr><td colspan="'
                    . count($this->headerData ?: [])
                    . '">';
                $tablestr .= (
                    is_array($this->data['error']) ?
                    '<p>'
                    . implode('</p><p>', $this->data['error'])
                    : $this->data['error']
                );
                $tablestr .= '</td></tr>';
                echo $tablestr;
                echo '</tbody>';
            } else {
                if (count($this->headerData ?: []) > 0) {
                    echo '<thead>';
                    echo $this->buildHeaderRow();
                    echo '</thead>';
                } else {
                    echo '<thead>';
                    echo '</thead>';
                }
                if ($serverSide || count($this->data ?: []) < 1) {
                    echo '<tbody></tbody>';
                } else {
                    echo '<tbody>';
                    $tablestr = '';
                    foreach ($this->data as &$rowData) {
                        $tablestr .= '<tr class="'
                            . strtolower($node)
                            . '" '
                            // $id_field was never declared in this scope, so
                            // isset($rowData[$id_field]) read $rowData[''] and
                            // was always false -- the whole expression has only
                            // ever been the 'id' test below. Kept as it behaved.
                            . (
                                isset($rowData['id']) ?
                                'id="' . $rowData['id'] . '"' :
                                ''
                            )
                            . '>';
                        $tablestr .= $this->buildRow($rowData);
                        $tablestr .= '</tr>';
                        unset($rowData);
                    }
                    echo $tablestr;
                    echo '</tbody>';
                }
            }
            echo '</table>';
        } catch (\Exception $e) {
            return \Initiator::e(self::errorSentence($e));
        }
        return ob_get_clean()
            . $actionbox
            . $modals;
    }
    /**
     * Sets the attributes
     *
     * @return void
     */
    private function _setAtts()
    {
        foreach ((array)$this->attributes as $index => &$attribute) {
            foreach ((array)$attribute as $name => &$val) {
                $this->atts[$index] = sprintf(
                    '%s %s="%s" ',
                    isset($this->atts[$index]) ? $this->atts[$index] : '',
                    $name,
                    $val
                );
                unset($val);
            }
            unset($attribute);
        }
    }
    /**
     * Builds the header row
     *
     * @return string
     */
    public function buildHeaderRow()
    {
        unset($this->atts);
        $this->_setAtts();
        if (count($this->headerData ?: []) < 1) {
            return '';
        }
        ob_start();
        echo '<tr class="header">';
        foreach ($this->headerData as $index => &$content) {
            echo '<th'
                . (
                    isset($this->atts[$index]) &&  $this->atts[$index] ?
                    ' '
                    . $this->atts[$index]
                    . ' ' :
                    ' '
                )
                . 'data-column="'
                . $index
                . '">';
            echo $content;
            echo '</th>';
            unset($content);
        }
        echo '</tr>';
        return ob_get_clean();
    }
    /**
     * Replaces the data for templated information
     *
     * @param mixed $data the data to replace
     *
     * @return void
     */
    private function _replaceNeeds($data)
    {
        unset(
            $this->dataFind,
            $this->dataReplace
        );
        global $node;
        global $sub;
        global $tab;
        $urlvars = [
            'node' => $node,
            'sub' => $sub,
            'tab' => $tab
        ];
        $arrayReplace = self::fastmerge(
            $urlvars,
            (array)$data
        );
        foreach ((array)$arrayReplace as $name => &$val) {
            $this->dataFind[] = sprintf(
                '${%s}',
                $name
            );
            $val = trim($val);
            $this->dataReplace[] = \Initiator::e($val);
            unset($val);
        }
    }
    /**
     * Builds the row data
     *
     * @param mixed $data the data to build off
     *
     * @return string
     */
    public function buildRow($data)
    {
        unset($this->atts);
        $this->_setAtts();
        $this->_replaceNeeds($data);
        ob_start();
        foreach ((array)$this->templates as $index => &$template) {
            echo '<td'
                . (
                    $this->atts[$index] ?
                    ' ' . $this->atts[$index] . ' ' :
                    ''
                )
                . '>';
            $escapedReplace = array_map(
                function ($value) {
                    if (is_scalar($value) || $value === null) {
                        return \Initiator::e((string)$value);
                    }
                    return '';
                },
                $this->dataReplace
            );
            echo str_replace(
                $this->dataFind,
                $escapedReplace,
                $template
            );
            echo '</td>';
            unset($template);
        }
        return ob_get_clean();
    }
    /**
     * Deletes the given hosts, for a group delete with "and hosts" checked.
     *
     * Shared by deletePost() and deletemulti(). An empty list deletes
     * nothing and is no failure: deletemass() would answer it with a 404.
     *
     * Both callers reach this before they delete anything, so the
     * host.delete check here refuses the whole request (#2550).
     *
     * @param int[] $targets     the host ids to delete
     * @param bool  $serverFault set true when a host is still there afterward
     * @param array $groupIDs    the groups about to be deleted with them
     *
     * @throws \Exception code 403 when the user lacks host.delete, when a
     *                    group has a member outside the user's sites, or
     *                    when a host is still there afterward
     *
     * @return void
     */
    private function _deleteHostsByID(
        array $targets,
        &$serverFault,
        array $groupIDs = []
    ) {
        // group.delete alone must not delete hosts (#2550). Checked before
        // the empty-list return, so "and hosts" without host.delete is
        // refused even when no member is in reach. The refusal writes a
        // DENIED audit row (#2559).
        Authorization::assertPermission(
            'host.delete',
            _(
                'You do not have permission to delete hosts.'
                . ' Nothing was deleted.'
            )
        );
        // Refuse a group that reaches a host outside the user's sites before
        // any member host goes (#2713); deletemass() would refuse the group
        // only after the hosts were deleted.
        Group::assertDeleteInScope($groupIDs);
        if (count($targets) < 1) {
            return;
        }
        $del = ['id' => $targets];
        Route::deletemass('host', $del);
        if (Route::getCount('host', $del)) {
            $serverFault = true;
            throw new \Exception(_('Failed to remove hosts'));
        }
    }
    /**
     * The start of the error text when a group delete fails after its hosts
     * were deleted (#4520).
     *
     * @param int $hosts  how many hosts the request deleted
     * @param int $groups how many groups it was to delete
     *
     * @return string the sentence and a space, or '' when no host was deleted
     */
    private static function _hostsDeletedNote(int $hosts, int $groups): string
    {
        if ($hosts < 1) {
            return '';
        }
        $text = $groups > 1
            ? ngettext('%d host was deleted, but the groups were not.', '%d hosts were deleted, but the groups were not.', $hosts)
            : ngettext('%d host was deleted, but the group was not.', '%d hosts were deleted, but the group was not.', $hosts);
        return sprintf($text, $hosts) . ' ';
    }
    /**
     * Runs a group delete whose hosts are deleted already, and puts the note
     * before the error text when it fails.
     *
     * Route::deletemass() answers a failure itself and ends the request, so
     * deletemulti() cannot catch it.
     *
     * @param callable $delete calls Route::deletemass() for the groups
     * @param string   $note   what _hostsDeletedNote() gave
     *
     * @throws \Exception a failure that has no answer of the router
     *
     * @return void
     */
    private static function _deleteGroupsNoted(callable $delete, string $note): void
    {
        try {
            Route::asValue($delete);
        } catch (\Exception $e) {
            $body = json_decode($e->getMessage(), true);
            if (!is_array($body) || !isset($body['error'])) {
                throw $e;
            }
            $body['error'] = $note . $body['error'];
            RouteResponse::sendResponse($e->getCode(), json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }
    /**
     * Actually performs the deletion of selected items.
     *
     * @return void
     */
    public function deletemulti()
    {
        header('Content-type: application/json');
        $remitems = filter_input_array(
            INPUT_POST,
            [
                'remitems' => [
                    'flags' => FILTER_REQUIRE_ARRAY
                ]
            ]
        );
        $remitems = $remitems['remitems'];
        // Object-scope boundary (optional, plugin-enforced): mass delete is
        // the one generic path that destroys objects by an id array rather
        // than a single URL id, so it cannot rely on the page-manager gate.
        // Airtight: deny the whole batch if any id is out of scope.
        Authorization::requirePageObjectScopeMass($this->node, (array)$remitems);
        $andfiles = isset($_POST['andFile']) && $_POST['andFile'] == 1;
        $andhosts = isset($_POST['andHosts']) && $_POST['andHosts'] == 1;
        self::$HookManager->processEvent(
            'MULTI_REMOVE',
            ['removing' => &$remitems]
        );
        $serverFault = false;
        $note = '';
        try {
            $where = ['id' => $remitems];
            // A protected image or snapin is refused before any write.
            // deletemass() judges the ids it locks again.
            RouteEntityDelete::assertNoneProtected($this->childClass, (array)$remitems);
            // The files of an image or snapin are queued by the delete
            // itself, in its transaction, and held by the Recently Deleted
            // entry until it is purged or ages out (#3158).
            $andfiles = $andfiles && in_array(strtolower($this->childClass), ['snapin', 'image'], true);
            // "And hosts" on a group delete: collect the members before the
            // groups go, since deleting a group drops its membership rows.
            // Same scope rule as deletePost() (#2384): targetHostIDs().
            if ($andhosts && 'group' === strtolower($this->childClass)) {
                $targets = [];
                $groups = [];
                foreach ((array)$remitems as $gid) {
                    $group = new Group($gid);
                    if (!$group->isValid()) {
                        continue;
                    }
                    $groups[(int)$group->get('id')] = true;
                    $targets = array_merge($targets, $group->targetHostIDs());
                }
                $ids = array_values(array_unique($targets));
                $this->_deleteHostsByID($ids, $serverFault, (array)$remitems);
                $note = self::_hostsDeletedNote(count($ids), count($groups));
            }
            $childClass = $this->childClass;
            $delete = static function () use ($childClass, $where) {
                Route::deletemass($childClass, $where);
            };
            if ($andfiles) {
                RouteEntityDelete::withFileDelete($delete);
            } elseif ('' !== $note) {
                self::_deleteGroupsNoted($delete, $note);
            } else {
                $delete();
            }
            $msg = json_encode(
                [
                    'msg' => _('Successfully deleted'),
                    'title' => _('Delete Success')
                ]
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
        } catch (\Exception $e) {
            $msg = json_encode(
                [
                    'error' => '' === $note ? $e->getMessage() : $note . self::errorSentence($e),
                    'title' => _('Remove Fail')
                ]
            );
            // 403 for "and hosts" without host.delete (#2550).
            $code = self::failureCode($e, $serverFault);
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Displays the AD options
     *
     * @param mixed  $useAD      whether to use ad or not
     * @param string $ADDomain   the domain to select
     * @param string $ADOU       the ou to select
     * @param string $ADUser     the user to use
     * @param string $ADPass     the password
     * @param mixed  $ownElement do we need to be our own container
     * @param mixed  $retFields  return just the fields?
     * @param bool   $groupShared group mode (tri-state domain joining)
     * @param bool   $tagFields  declare each input's model column (#2748)
     *
     * @return void|array
     */
    public function adFieldsToDisplay(
        $useAD = '',
        $ADDomain = '',
        $ADOU = '',
        $ADUser = '',
        $ADPass = '',
        $ownElement = true,
        $retFields = false,
        $groupShared = false,
        $tagFields = false
    ) {
        global $node;
        global $sub;
        // The declaration for one input: the model key it writes, or no key
        // for an opt-out. Nothing at all unless the caller asked (#2748).
        $declare = fn ($key = null) => !$tagFields ? '' : (
            null === $key ? self::fogNoField() : self::fogField($key)
        );
        if ($this->obj->isValid()) {
            if (empty($useAD)) {
                $useAD = $this->obj->get('useAD');
            }
            if (empty($ADDomain)) {
                $ADDomain = $this->obj->get('ADDomain');
            }
            if (empty($ADOU)) {
                $ADOU = trim($this->obj->get('ADOU'));
            }
            if (empty($ADUser)) {
                $ADUser = $this->obj->get('ADUser');
            }
            if (empty($ADPass)) {
                $ADPass = (
                    $this->obj->get('ADPass') ?
                    '********************************' :
                    ''
                );
            }
        }
        $OUs = array_unique(
            array_filter(
                explode(
                    '|',
                    self::getSetting('FOG_AD_DEFAULT_OU')
                )
            )
        );
        // Raw values from here on; each is escaped once, where it is output.
        // A ';' in the setting marks the default OU and is never part of the
        // OU itself.
        $ADOU = trim($ADOU);
        $ADOU = str_replace(';', '', $ADOU);
        $optFound = $ADOU;
        // The domain fields show only while joining is on. They still post,
        // and nothing requires them: a plugin or a later edit can supply a
        // value, and a stored row may join with one of them empty. Group mode
        // has a tri-state select instead of the checkbox, so it has no rule.
        $adWhen = $groupShared
            ? ''
            : self::fieldWhen(['adEnabled' => 'checked']);
        if (count($OUs ?: []) > 1) {
            $listed = array_map(
                static function ($OU) {
                    return str_replace(';', '', trim($OU));
                },
                $OUs
            );
            ob_start();
            echo '<select class="form-control" id="adOU" name="ou"'
                . $declare('ADOU')
                . $adWhen
                . '>';
            echo '<option value="">- '
                . _('Please select an option')
                . ' -</option>';
            // A stored OU that is not in the setting stays an option, so an
            // AD-tab save keeps it (#2759).
            if ('' !== $ADOU && !in_array($ADOU, $listed, true)) {
                echo '<option value="'
                    . \Initiator::e($ADOU)
                    . '" selected>'
                    . \Initiator::e($ADOU)
                    . '</option>';
            }
            foreach ($OUs as &$OU) {
                $OU = trim($OU);
                $ou = str_replace(';', '', $OU);
                if (!$optFound && $ou === $ADOU) {
                    $optFound = $ou;
                }
                if (!$optFound && false !== strpos($OU, ';')) {
                    $optFound = $ou;
                }
                echo '<option value="'
                    . \Initiator::e($ou)
                    . '"'
                    . ($optFound === $ou ? ' selected' : '')
                    . '>'
                    . \Initiator::e($ou)
                    . '</option>';
                unset($OU);
            }
            echo '</select>';
            $OUOptions = ob_get_clean();
        } else {
            $OUOptions = self::makeInput(
                'form-control adou-input',
                'ou',
                'ou=computers,dc=example,dc=com',
                'text',
                'adOU',
                $ADOU,
                false,
                false,
                -1,
                -1,
                $declare('ADOU') . $adWhen
            );
        }

        $labelClass = 'col-sm-3 col-form-label';

        if ($groupShared) {
            // Group mode: tri-state so "no change" leaves each host's join
            // state alone (a plain checkbox could only force on/off for all).
            $selVal = ($useAD === '1' || $useAD === 1) ? '1'
                : (($useAD === '0' || $useAD === 0) ? '0' : '');
            $adEnabledControl = '<select class="form-control" id="adEnabled" '
                . 'name="adstate"' . self::fogNoField() . '>'
                . '<option value=""' . ($selVal === '' ? ' selected' : '') . '>'
                . _('No change') . '</option>'
                . '<option value="1"' . ($selVal === '1' ? ' selected' : '') . '>'
                . _('Enable on all hosts') . '</option>'
                . '<option value="0"' . ($selVal === '0' ? ' selected' : '') . '>'
                . _('Disable on all hosts') . '</option>'
                . '</select>';
            $adEnabledLabel = _('Domain Joining');
        } else {
            $adEnabledControl = self::makeInput(
                '',
                'domain',
                '',
                'checkbox',
                'adEnabled',
                '',
                false,
                false,
                -1,
                -1,
                ($useAD ? 'checked' : '')
                . $declare('useAD')
            );
            $adEnabledLabel = _('Enable Domain Joining');
        }
        $fields = [
            self::makeLabel(
                $labelClass,
                'adEnabled',
                $adEnabledLabel
            ) => $adEnabledControl,
            self::makeLabel(
                $labelClass,
                'adDomain',
                _('Domain Name')
            ) => self::makeInput(
                'form-control',
                'domainname',
                'example.com',
                'text',
                'adDomain',
                $ADDomain,
                false,
                false,
                -1,
                -1,
                $declare('ADDomain') . $adWhen
            ),
            self::makeLabel(
                $labelClass,
                'adOU',
                _('Organizational Unit')
                . '<br/>('
                . _('blank for default')
                . ')'
            ) => $OUOptions,
            self::makeLabel(
                $labelClass,
                'adUsername',
                _('Domain Username')
            ) => self::makeInput(
                'form-control',
                'domainuser',
                'administrator',
                'text',
                'adUsername',
                $ADUser,
                false,
                false,
                -1,
                -1,
                $declare('ADUser') . $adWhen
            ),
            self::makeLabel(
                $labelClass,
                'adPassword',
                _('Domain Password')
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control',
                'domainpassword',
                'password',
                'password',
                'adPassword',
                $ADPass,
                false,
                false,
                -1,
                -1,
                $declare() . $adWhen
            )
            . '</div>'
        ];
        if ($retFields) {
            return $fields;
        }
        $ucclass = strtoupper($this->childClass);
        // Build the buttons BEFORE the hook fires. They used to be created
        // after it and assigned with '=', so the listener was handed an
        // undefined variable by reference and anything it contributed was
        // unconditionally overwritten before the footer was echoed. Compare
        // IMPORT_FIELDS below, which has always done it in this order.
        $buttons = '';
        if ($ownElement) {
            $buttons = self::makeButton(
                'ad-send',
                _('Update'),
                'btn btn-primary float-end'
            )
            . self::makeButton(
                'ad-clear',
                _('Clear Fields'),
                'btn btn-danger float-start'
            );
        }
        self::$HookManager->processEvent(
            "{$ucclass}_EDIT_AD_FIELDS",
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'obj' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        if ($ownElement) {
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo $this->childClass . ' ' . _('Active Directory');
            echo '</h4>';
            echo '</div>';
            echo self::makeFormTag(
                '',
                'active-directory-form',
                self::makeTabUpdateURL(
                    $node . '-active-directory',
                    \Initiator::e($this->obj->get('id'))
                ),
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            // No ID: the tab pane has $node-active-directory (#3709).
            echo '<div>';

            echo '  <div class="card-body">';
        }
        echo $rendered;
        if ($ownElement) {
            echo '</div>';
            echo '<div class="card-footer">';
            echo $buttons;
            echo '</div>';
            echo '</form>';
            echo '</div>';
            echo '</div>';
        }
    }
    /**
     * Get's the adinformation from ajax
     *
     * @return void
     */
    public function adInfo()
    {
        if (!self::$ajax) {
            return;
        }
        self::checkAuthAndCSRF();
        // The answer carries the global default domain-join password. Its
        // only callers fill a host's AD fields on the create, edit and mass
        // edit forms, so require a permission that can write those fields.
        // The page gate alone resolves to host.view, which the read-only
        // Legacy Restricted role holds (GHSA-q38j-qx5x-w25v).
        // refuses() writes the DENIED row only for the second permission,
        // and only once the first has failed. The path serves the create,
        // edit and mass edit forms, with no host id to pick one, so the row
        // names host.edit (#2559).
        if (!Authorization::can('host.create')
            && Authorization::refuses('host.edit')
        ) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    [
                        'error' => _(
                            'You do not have permission to read the AD defaults.'
                        ),
                        'title' => _('AD Defaults Fail')
                    ]
                )
            );
        }
        header('Content-type: application/json');
        $names = [
            'FOG_AD_DEFAULT_DOMAINNAME',
            'FOG_AD_DEFAULT_OU',
            'FOG_AD_DEFAULT_PASSWORD',
            'FOG_AD_DEFAULT_USER',
        ];
        self::$HookManager->processEvent(
            'DEFAULT_AD_INFORMATION',
            ['names' => &$names]
        );
        list(
            $domainname,
            $ou,
            $password,
            $user
        ) = self::getSetting($names);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'domainname' => $domainname,
                'ou' => $ou,
                'domainpass' => $password,
                'domainuser' => $user,
            ]
        ));
    }
    /**
     * Fetches the kernels
     *
     * The dispatcher checks CSRF only for *Post, *Ajax and delete subs, so
     * this method checks it itself (#3904).
     *
     * @return mixed
     */
    public function kernelfetch()
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $msg = filter_input(INPUT_POST, 'msg');
            $br_ver = filter_input(INPUT_POST, 'buildroot');
            $tg_ver = filter_input(INPUT_POST, 'tag_name');
            if (($_SESSION['allow_ajax_kdl'] ?? false)
                && ($_SESSION['dest-kernel-file'] ?? '')
                && ($_SESSION['tmp-kernel-file'] ?? '')
                && ($_SESSION['dl-kernel-file'] ?? '')
            ) {
                // Here too: the session holds the name before the first request
                // is refused, so a later one could still use it (#3545).
                if (self::isFogCode($_SESSION['dest-kernel-file'])) {
                    throw new \Exception(_('Choose a file name that does not end in .php.'));
                }
                if ($msg == 'dl') {
                    $destFilename = $_SESSION['dest-kernel-file'];
                    if (preg_match('/\./', $destFilename)) {
                        throw new \Exception(_('Dot in Filename not allowed!'));
                    }
                    self::_downloadBootFile(
                        $_SESSION['dl-kernel-file'],
                        $_SESSION['tmp-kernel-file'],
                        true
                    );
                    $code = HTTPResponseCodes::HTTP_SUCCESS;
                    $this->jsonSend($code, json_encode(
                        [
                            'msg' => _('File downloaded!'),
                            'title' => _('Download Complete')
                        ]
                    ));
                } elseif ($msg == 'tftp') {
                    $destfile = $_SESSION['dest-kernel-file'];
                    $tmpfile = $_SESSION['tmp-kernel-file'];
                    if (!is_file($tmpfile)) {
                        throw new \Exception(_('The download has not completed.'));
                    }
                    unset(
                        $_SESSION['dest-kernel-file'],
                        $_SESSION['tmp-kernel-file'],
                        $_SESSION['dl-kernel-file']
                    );
                    // Sign before upload, not after: the TFTP target may be a
                    // remote storage node, and the key never leaves this host.
                    $resigned = self::secureBootSign($tmpfile);
                    $orig = sprintf(
                        '/%s/%s',
                        trim(self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'), '/'),
                        $destfile
                    );
                    $backuppath = sprintf(
                        '/%s/backup/',
                        dirname($orig)
                    );
                    $backupfile = sprintf(
                        '%s%s_%s',
                        $backuppath,
                        $destfile,
                        self::formatTime('now', 'Ymd_His')
                    );
                    self::$FOGSSH->connectTftp();
                    if (!self::$FOGSSH->exists($backuppath)) {
                        self::$FOGSSH->sftp_mkdir($backuppath);
                    }
                    if (self::$FOGSSH->exists($orig)) {
                        self::$FOGSSH->sftp_rename($orig, $backupfile);
                    }
                    self::$FOGSSH->put($tmpfile, $orig);
                    self::$FOGSSH->sftp_chmod($orig, 0644);
                    /**
                     * Quoted, because $br_ver and $tg_ver come from the POST
                     * body and this string is run as a command on the storage
                     * node. Unquoted, a value carrying a space or a shell
                     * metacharacter is read as further commands.
                     */
                    $stampFailed = false;
                    $br_cmd = sprintf(
                        'attr -s version -V %s %s',
                        escapeshellarg((string)$br_ver),
                        escapeshellarg($orig)
                    );
                    $tg_cmd = sprintf(
                        'attr -s tag_name -V %s %s',
                        escapeshellarg((string)$tg_ver),
                        escapeshellarg($orig)
                    );
                    $output_br = self::$FOGSSH->exec($br_cmd);
                    $output_tg = self::$FOGSSH->exec($tg_cmd);
                    $error_br = self::$FOGSSH->fetch_stream($output_br, SSH2_STREAM_STDERR);
                    $error_tg = self::$FOGSSH->fetch_stream($output_tg, SSH2_STREAM_STDERR);
                    stream_set_blocking($output_br, true);
                    stream_set_blocking($output_tg, true);
                    stream_set_blocking($error_br, true);
                    stream_set_blocking($error_tg, true);
                    $error_br_t = stream_get_contents($error_br);
                    $error_tg_t = stream_get_contents($error_tg);
                    if ($error_br_t) {
                        $stampFailed = true;
                        error_log(_('Error on ssh command setting version'). ' ' . $br_cmd);
                        error_log(_('Error'). ': ' . $error_br_t);
                    }
                    if ($error_tg_t) {
                        $stampFailed = true;
                        error_log(_('Error on ssh command setting tag_name'). ' ' . $tg_cmd);
                        error_log(_('Error'). ': ' . $error_tg_t);
                    }
                    fclose($output_br);
                    fclose($output_tg);
                    fclose($error_br);
                    fclose($error_tg);
                    self::$FOGSSH->sftp_chmod($orig, 0644);
                    self::$FOGSSH->disconnect();
                    if (file_exists($tmpfile)) {
                        unlink($tmpfile);
                    }
                    $code = HTTPResponseCodes::HTTP_SUCCESS;
                    /**
                     * A failed stamp used to be logged and nothing else, so
                     * the file simply reported an unknown version later with
                     * no record of why. Say it here, where the admin is.
                     */
                    $msgText = $resigned
                        ? _('File uploaded to storage node and '
                            . 're-signed for Secure Boot!')
                        : _('File uploaded to storage node!');
                    if ($stampFailed) {
                        $msgText .= ' ' . _('The version and release could '
                            . 'not be recorded on the file, so it will '
                            . 'report as unknown. See the PHP error log.');
                    }
                    $this->jsonSend($code, json_encode(
                        [
                            'msg' => $msgText,
                            'title' => _('Update Kernel Success')
                        ]
                    ));
                }
            }
        } catch (\Exception $e) {
            $this->jsonSend(HTTPResponseCodes::HTTP_BAD_REQUEST, json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Kernel Update Fail')
                ]
            ));
        }
    }
    /**
     * Download and validate a boot file before exposing it to the install step.
     *
     * @param string $url    The selected upstream download URL
     * @param string $path   The unique staging path from the start step
     * @param bool   $kernel Whether an EFI-stub kernel is expected
     *
     * @return void
     */
    private static function _downloadBootFile($url, $path, $kernel)
    {
        if (!(0 === stripos($url, 'https://fogproject.org/')
            || 0 === stripos($url, 'https://github.com/FOGProject/'))
        ) {
            throw new \Exception(_('Specified download URL not allowed!'));
        }
        $partial = $path . '.part';
        $file = @fopen($partial, 'xb');
        if ($file === false) {
            throw new \Exception(_('Error: Failed to open temp file'));
        }
        try {
            if (is_file($path)) {
                throw new \Exception(_('A completed download is already staged.'));
            }
            $httpCode = 0;
            $complete = false;
            self::$FOGURLRequests->process(
                $url,
                'GET',
                false,
                false,
                false,
                function ($output, $info) use (&$httpCode, &$complete) {
                    $httpCode = (int)$info;
                    $complete = false !== $output;
                },
                $file
            );
            $closed = fclose($file);
            if (!$complete || !$closed || $httpCode !== 200) {
                throw new \Exception(sprintf(
                    '%s: %s (HTTP %d)',
                    _('Error'),
                    _('Download Failed'),
                    $httpCode
                ));
            }
            clearstatcache(true, $partial);
            $filesize = self::getFilesize($partial);
            if ($filesize < 1048576) {
                throw new \Exception(sprintf(
                    '%s: %s: %s - %s',
                    _('Error'),
                    _('Download Failed'),
                    _('filesize'),
                    $filesize
                ));
            }
            // bzImage, bzImage32, and arm_Image all have an EFI stub.
            if ($kernel && self::readMagic($partial, 2) !== 'MZ') {
                throw new \Exception(_('Downloaded file is not a bootable kernel image'));
            }
            if (!rename($partial, $path)) {
                throw new \Exception(_('Unable to stage the completed download.'));
            }
            $partial = null;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if ($partial !== null && is_file($partial)) {
                unlink($partial);
            }
        }
    }

    /**
     * Reads the first $len bytes of a file, for magic-number checks.
     *
     * Returns '' rather than false on any failure so callers can compare
     * against an expected signature without separately handling unreadable or
     * short files -- '' matches nothing, which is the answer they want anyway.
     *
     * @param string $path file to read
     * @param int    $len  number of leading bytes wanted
     *
     * @return string
     */
    protected static function readMagic($path, $len)
    {
        $magic = @file_get_contents($path, false, null, 0, $len);
        return ($magic === false) ? '' : $magic;
    }
    /**
     * Removes abandoned kernel/initrd download temporaries from $dir.
     *
     * Every download now gets its own file, so nothing overwrites the previous
     * run's leftovers the way the old shared name did. An update abandoned
     * after the download step -- browser closed, session lost -- would
     * otherwise leave a full-size kernel behind permanently, and the Secure
     * Boot staging directory sits on the FOG install's own filesystem, not a
     * distro-swept /tmp. An hour is far past any legitimate download, and a
     * download still in flight keeps its mtime current, so this cannot reap a
     * file that is being written.
     *
     * @param string $dir    directory to sweep
     * @param string $prefix filename prefix identifying our temporaries
     *
     * @return void
     */
    protected static function purgeStaleDownloads($dir, $prefix)
    {
        $cutoff = time() - 3600;
        foreach ((array)glob($dir . DS . $prefix . '*') as $stale) {
            if (is_file($stale) && filemtime($stale) < $cutoff) {
                unlink($stale);
            }
        }
    }
    /**
     * Returns the Secure Boot staging directory, or an empty string when
     * kernel signing is not configured on this server.
     *
     * Signing runs as root through a sudo helper so the web server never needs
     * read access to the private key. That helper only ever touches this one
     * directory, which is why a kernel destined to be signed has to be
     * downloaded here rather than into the system temp directory.
     *
     * @return string
     */
    protected static function secureBootStagingDir()
    {
        // GH-850: the base path is installer-driven, so these must be derived
        // from FOG_BASE_DIR rather than written as /opt/fog literals. The
        // installer places both under $fogprogramdir; hardcoding the default
        // meant that on a server installed anywhere else this returned '' and
        // signing silently never happened -- leaving Secure Boot clients with
        // an unsigned kernel and nothing on the server to say why.
        $helper = FOG_BASE_DIR . DS . 'bin' . DS . 'fog-sign-kernel';
        $stagedir = FOG_BASE_DIR . DS . 'secureboot-staging';
        if (!is_executable($helper) || !is_dir($stagedir)) {
            return '';
        }
        return $stagedir;
    }
    /**
     * Signs a staged kernel for Secure Boot via the root helper.
     *
     * Does nothing when signing is not configured. When it is, a failure is
     * fatal: shipping an unsigned kernel to the TFTP server would stop every
     * Secure Boot client from booting, and it would do so silently, long after
     * whoever ran the update had walked away.
     *
     * @param string $tmpfile the staged kernel
     *
     * @throws Exception
     *
     * @return bool true if the kernel was actually signed, false if signing
     *              is not configured on this server -- lets the caller tell
     *              the admin which one happened rather than a message that
     *              is true either way.
     */
    protected static function secureBootSign($tmpfile)
    {
        $stagedir = self::secureBootStagingDir();
        if (!$stagedir || dirname($tmpfile) !== $stagedir) {
            return false;
        }
        // The helper's fixed target is <stagedir>/kernel and it takes no
        // arguments -- that is precisely the property that stops a compromised
        // web server naming its own key or its own file, so the shared name
        // cannot be made per-request. Instead each download keeps its own
        // private file (see _downloadPost) and borrows the shared name only for
        // the moment it is being signed, serialized here. That window is a
        // single sbsign inside a single request, which is short enough for a
        // lock to cover -- unlike the whole download, which spans three.
        //
        // Renames, not copies: same directory, so they are atomic and free, and
        // the helper still sees a real file it can readlink -f into place.
        $shared = $stagedir . DS . 'kernel';
        $lock = fopen($stagedir . DS . '.sign.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) {
                fclose($lock);
            }
            throw new \Exception(
                _('Error: Could not lock the Secure Boot staging directory')
            );
        }
        $staged = false;
        try {
            // Overwrites any leftover from a run that died mid-sign, which is
            // what we want: ours is the only kernel anyone is waiting on.
            if (!rename($tmpfile, $shared)) {
                throw new \Exception(
                    _('Error: Could not stage the kernel for signing')
                );
            }
            $staged = true;
            $output = array();
            $retVal = 1;
            // escapeshellarg because this is no longer a literal: FOG_BASE_DIR
            // is written by the installer from $fogprogramdir, which an admin
            // may set to a path containing a space. exec() hands the string to
            // a shell, so an unquoted path would split into two arguments and
            // the sudoers rule -- which matches the exact command -- would
            // refuse it.
            $helper = escapeshellarg(
                FOG_BASE_DIR . DS . 'bin' . DS . 'fog-sign-kernel'
            );
            exec("sudo -n {$helper} 2>&1", $output, $retVal);
            if ($retVal !== 0) {
                throw new \Exception(
                    sprintf(
                        '%s: %s',
                        _('Error: Failed to sign the kernel for Secure Boot'),
                        str_replace(
                            "\n",
                            ' ',
                            NodeCertIssuer::withoutSudoWarning(
                                implode("\n", $output)
                            )
                        )
                    )
                );
            }
        } finally {
            // Hand the file back under the caller's own name whether signing
            // succeeded or not: the caller still owns it, and the shared name
            // has to be free for the next update either way. Guarded on
            // $staged so a failed rename cannot walk off with a leftover file
            // that was never ours.
            if ($staged && file_exists($shared)) {
                rename($shared, $tmpfile);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return true;
    }
    /**
     * Fetches the initrds
     *
     * Checks the method and CSRF itself, as kernelfetch() does (#3904).
     *
     * @return mixed
     */
    public function initrdfetch()
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $msg = filter_input(INPUT_POST, 'msg');
            $br_ver = filter_input(INPUT_POST, 'buildroot');
            $tg_ver = filter_input(INPUT_POST, 'tag_name');
            if (($_SESSION['allow_ajax_idl'] ?? false)
                && ($_SESSION['dest-initrd-file'] ?? '')
                && ($_SESSION['tmp-initrd-file'] ?? '')
                && ($_SESSION['dl-initrd-file'] ?? '')
            ) {
                // Here too: the session holds the name before the first request
                // is refused, so a later one could still use it (#3545).
                if (self::isFogCode($_SESSION['dest-initrd-file'])) {
                    throw new \Exception(_('Choose a file name that does not end in .php.'));
                }
                if ($msg == 'dl') {
                    self::_downloadBootFile(
                        $_SESSION['dl-initrd-file'],
                        $_SESSION['tmp-initrd-file'],
                        false
                    );
                    $code = HTTPResponseCodes::HTTP_SUCCESS;
                    $this->jsonSend($code, json_encode(
                        [
                            'msg' => _('File downloaded!'),
                            'title' => _('Download Complete')
                        ]
                    ));
                } elseif ($msg == 'tftp') {
                    $destfile = $_SESSION['dest-initrd-file'];
                    $tmpfile = $_SESSION['tmp-initrd-file'];
                    if (!is_file($tmpfile)) {
                        throw new \Exception(_('The download has not completed.'));
                    }
                    unset(
                        $_SESSION['dest-initrd-file'],
                        $_SESSION['tmp-initrd-file'],
                        $_SESSION['dl-initrd-file']
                    );
                    $orig = sprintf(
                        '/%s/%s',
                        trim(self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'), '/'),
                        $destfile
                    );
                    $backuppath = sprintf(
                        '/%s/backup/',
                        dirname($orig)
                    );
                    $backupfile = sprintf(
                        '%s%s_%s',
                        $backuppath,
                        $destfile,
                        self::formatTime('now', 'Ymd_His')
                    );
                    $keys = [
                        'FOG_TFTP_FTP_PASSWORD',
                        'FOG_TFTP_FTP_USERNAME',
                        'FOG_TFTP_HOST'
                    ];
                    list(
                        $tftpPass,
                        $tftpUser,
                        $tftpHost
                    ) = self::getSetting($keys);
                    self::$FOGSSH->username = $tftpUser;
                    self::$FOGSSH->password = $tftpPass;
                    self::$FOGSSH->host = $tftpHost;
                    if (!self::$FOGSSH->connect()) {
                        throw new \Exception(self::$FOGSSH->failureText(_('Unable to connect to SSH')));
                    }
                    if (!self::$FOGSSH->exists($backuppath)) {
                        self::$FOGSSH->sftp_mkdir($backuppath);
                    }
                    if (self::$FOGSSH->exists($orig)) {
                        self::$FOGSSH->sftp_rename($orig, $backupfile);
                    }
                    self::$FOGSSH->put($tmpfile, $orig);
                    self::$FOGSSH->sftp_chmod($orig, 0644);
                    /**
                     * Quoted, because $br_ver and $tg_ver come from the POST
                     * body and this string is run as a command on the storage
                     * node. Unquoted, a value carrying a space or a shell
                     * metacharacter is read as further commands.
                     */
                    $stampFailed = false;
                    $br_cmd = sprintf(
                        'attr -s version -V %s %s',
                        escapeshellarg((string)$br_ver),
                        escapeshellarg($orig)
                    );
                    $tg_cmd = sprintf(
                        'attr -s tag_name -V %s %s',
                        escapeshellarg((string)$tg_ver),
                        escapeshellarg($orig)
                    );
                    $output_br = self::$FOGSSH->exec($br_cmd);
                    $output_tg = self::$FOGSSH->exec($tg_cmd);
                    $error_br = self::$FOGSSH->fetch_stream($output_br, SSH2_STREAM_STDERR);
                    $error_tg = self::$FOGSSH->fetch_stream($output_tg, SSH2_STREAM_STDERR);
                    stream_set_blocking($output_br, true);
                    stream_set_blocking($output_tg, true);
                    stream_set_blocking($error_br, true);
                    stream_set_blocking($error_tg, true);
                    $error_br_t = stream_get_contents($error_br);
                    $error_tg_t = stream_get_contents($error_tg);
                    if ($error_br_t) {
                        $stampFailed = true;
                        error_log(_('Error on ssh command setting version'). ' ' . $br_cmd);
                        error_log(_('Error'). ': ' . $error_br_t);
                    }
                    if ($error_tg_t) {
                        $stampFailed = true;
                        error_log(_('Error on ssh command setting tag_name'). ' ' . $tg_cmd);
                        error_log(_('Error'). ': ' . $error_tg_t);
                    }
                    fclose($output_br);
                    fclose($output_tg);
                    fclose($error_br);
                    fclose($error_tg);
                    self::$FOGSSH->sftp_chmod($orig, 0644);
                    self::$FOGSSH->disconnect();
                    if (file_exists($tmpfile)) {
                        unlink($tmpfile);
                    }
                    $code = HTTPResponseCodes::HTTP_SUCCESS;
                    $msgText = _('File uploaded to storage node!');
                    if ($stampFailed) {
                        $msgText .= ' ' . _('The version and release could '
                            . 'not be recorded on the file, so it will '
                            . 'report as unknown. See the PHP error log.');
                    }
                    $this->jsonSend($code, json_encode(
                        [
                            'msg' => $msgText,
                            'title' => _('Update Initrd Success')
                        ]
                    ));
                }
            }
        } catch (\Exception $e) {
            $this->jsonSend(HTTPResponseCodes::HTTP_BAD_REQUEST, json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Initrd Update Fail')
                ]
            ));
        }
    }
    /**
     * The question of the delete dialog, with the name the page uses for the
     * thing: "hardware model", not the node name "hardwaremodel" (#3901).
     *
     * Whole phrases, as _nodeMenuStrings() has them. A node that is not listed
     * is a plugin's, and keeps its node name.
     *
     * @param string $node the node of the page
     *
     * @return string
     */
    private static function _deleteQuestion($node)
    {
        switch (strtolower($node)) {
            case 'bundle':
                return _('Confirm you would like to delete this bundle');
            case 'certificate':
                return _('Confirm you would like to delete this client certificate');
            case 'group':
                return _('Confirm you would like to delete this group');
            case 'hardwaremanufacturer':
                return _('Confirm you would like to delete this hardware manufacturer');
            case 'hardwaremodel':
                return _('Confirm you would like to delete this hardware model');
            case 'host':
                return _('Confirm you would like to delete this host');
            case 'image':
                return _('Confirm you would like to delete this image');
            case 'ipxe':
                return _('Confirm you would like to delete this iPXE menu item');
            case 'printer':
                return _('Confirm you would like to delete this printer');
            case 'regprofile':
                return _('Confirm you would like to delete this registration profile');
            case 'role':
                return _('Confirm you would like to delete this role');
            case 'site':
                return _('Confirm you would like to delete this site');
            case 'snapin':
                return _('Confirm you would like to delete this snapin');
            case 'software':
                return _('Confirm you would like to delete this software');
            case 'storagegroup':
                return _('Confirm you would like to delete this storage group');
            case 'storagenode':
                return _('Confirm you would like to delete this storage node');
            case 'syncpath':
                return _('Confirm you would like to delete this storage sync item');
            case 'user':
                return _('Confirm you would like to delete this user');
            case 'usergroup':
                return _('Confirm you would like to delete this user group');
            case 'winpe':
                return _('Confirm you would like to delete this WinPE boot media');
        }
        return sprintf(_('Confirm you would like to delete this %s'), $node);
    }
    /**
     * What a delete does to client certificates (#4440): for a certificate,
     * how many hosts lose it; for a host, group, bundle or hardware model,
     * the certificates that go with it.
     *
     * @return string markup, '' when there is nothing to say
     */
    private function _deleteCertificateNote()
    {
        if ($this->obj instanceof Certificate) {
            return '<br/>' . \Initiator::e(
                sprintf(
                    _('Hosts that lose this certificate: %d.'),
                    Certificate::hostsReached([(int)$this->obj->get('id')])
                )
            );
        }
        $types = [
            Host::class => 'host',
            Group::class => 'group',
            Bundle::class => 'bundle',
            HardwareModel::class => 'hardwaremodel'
        ];
        foreach ($types as $class => $type) {
            if (!$this->obj instanceof $class) {
                continue;
            }
            if (!Authorization::can('certificate.view')) {
                return '';
            }
            $names = Certificate::namesGivenBy($type, (int)$this->obj->get('id'));
            return !$names ? '' : '<br/>' . \Initiator::e(
                sprintf(_('Client certificates that go with it: %s.'), implode(', ', $names))
            );
        }
        return '';
    }
    /**
     * Presents the delete modal.
     *
     * @return string
     */
    protected function deleteModal()
    {
        global $node;
        $extra = '';
        if ($this->obj instanceof Group) {
            $extra .= '<br/>';
            // Posted to sub=delete, which deletes the member hosts. An edit
            // save never reads it, so it opts out (#2748).
            $extra .= self::makeLabel(
                'col-form-label',
                'andHosts',
                self::makeInput(
                    '',
                    'andHosts',
                    '',
                    'checkbox',
                    'andHosts',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
                . ' '
                . _('Delete associated hosts')
            );
        } elseif ($this->obj instanceof Image || $this->obj instanceof Snapin) {
            $extra .= '<br/>';
            // The box is posted by the delete request, never by an edit save,
            // so it opts out (#2748).
            $extra .= self::makeLabel(
                'col-form-label',
                'andFile',
                self::makeInput(
                    '',
                    'andFile',
                    '',
                    'checkbox',
                    'andFile',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
                . ' '
                . _('Remove file data when it leaves Recently Deleted')
            );
        } elseif ($this->obj instanceof SyncPath) {
            // Deleting a sync item removes the row only (#2336).
            $extra .= '<br/>';
            $extra .= _('Files already copied to nodes are not removed.');
        }
        $extra .= $this->_deleteCertificateNote();
        return self::makeModal(
            'deleteModal',
            _('Delete')
            . ': '
            . \Initiator::e($this->obj->get('name')),
            self::_deleteQuestion((string)$node)
            . $extra,
            self::makeButton(
                'closeDeleteModal',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'confirmDeleteModal',
                _('Delete'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'danger'
        );
    }
    /**
     * Presents the assoc delete modal.
     *
     * @param string $item The item we're working with.
     * @param string $noun Its name in the text. The item when it is ''.
     *
     * @return string
     */
    protected function assocDelModal($item = '', $noun = '')
    {
        $name = '' !== $noun ? $noun : $item;
        return self::makeModal(
            "{$item}DelModal",
            sprintf(_('Remove %s Associations'), $name),
            sprintf(
                _('Please confirm you would like to dissociate the selected %s'),
                $name . 's'
            ),
            self::makeButton(
                "close{$item}DeleteModal",
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                "confirm{$item}DeleteModal",
                _('Remove'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'warning'
        );
    }
    /**
     * Sends the new client the configuration options
     *
     * @return void
     */
    public function configure()
    {
        $keys = [
            'FOG_CLIENT_CHECKIN_TIME',
            'FOG_CLIENT_MAXSIZE',
            'FOG_GRACE_TIMEOUT',
            'FOG_TASK_FORCE_REBOOT'
        ];
        $Services = self::getSetting($keys);
        printf(
            "#!ok\n"
            . "#sleep=%d\n"
            . "#maxsize=%d\n"
            . "#promptTime=%d\n"
            . "#force=%s",
            array_shift($Services) + mt_rand(1, 91),
            array_shift($Services),
            array_shift($Services),
            array_shift($Services)
        );
        exit;
    }
    /**
     * Authorizes the client with the server
     *
     * @return void
     */
    public function authorize()
    {
        try {
            self::getHostItem(true);
            $sym_key = filter_input(INPUT_POST, 'sym_key');
            if (!$sym_key) {
                $sym_key = filter_input(INPUT_GET, 'sym_key');
            }
            $token = filter_input(INPUT_POST, 'token');
            if (!$token) {
                $token = filter_input(INPUT_GET, 'token');
            }
            $data = array_values(
                array_map(
                    'bin2hex',
                    self::certDecrypt(
                        [
                            $sym_key,
                            $token
                        ]
                    )
                )
            );
            $key = $data[0];
            $token = $data[1];
            /**
             * Refuse before touching the record when there is no usable
             * session key.
             *
             * authorize() is reachable before login and resolves the host from
             * a request 'mac' alone, which is spoofable by design on an imaging
             * LAN. An absent sym_key decrypts to an empty string without
             * throwing, so a bare "mac=..." POST used to walk all the way to
             * the write below -- rotating sec_tok and blanking pub_key on a
             * host whose sec_tok happened to be empty (freshly registered, or
             * just after a task completed, which clears it). The caller learned
             * nothing, but the real client was stranded on a token the server
             * had thrown away. That is the same LAN-caller lockout Aisle
             * Research reported as 050 / 2.7.3, reached by a different route
             * than the pub_key clear that finding named.
             *
             * aesencrypt() only ever accepts a 256-bit key, so 64 hex
             * characters is the sole value any working client can have sent --
             * anything else already failed further down, just after the
             * destructive write instead of before it.
             */
            if (strlen($key) !== 64) {
                throw new \Exception('#!ihc');
            }
            // A sealed token or key that this server cannot open (stored.key
            // is missing or is another server's, #3156) reads as '', and ''
            // is the first-handshake path below. Treated as one, any caller
            // with the MAC would be accepted and would replace the key and
            // rotate the token. Refuse it as a wrong token is refused.
            if (self::$Host->isSealedUnreadable('sec_tok')
                || self::$Host->isSealedUnreadable('prev_sec_tok')
                || self::$Host->isSealedUnreadable('pub_key')
            ) {
                throw new \Exception('#!ist');
            }
            $secTok = (string)self::$Host->get('sec_tok');
            $prevTok = (string)self::$Host->get('prev_sec_tok');
            // hash_equals is hygiene, not the crux -- both operands are
            // strings, so there was no type-juggling bypass.
            $matchesCurrent = $secTok !== ''
                && hash_equals($secTok, (string)$token);
            /**
             * One generation of grace, and why it is needed.
             *
             * The rotation below is committed before the response carrying the
             * new token can reach the client, so any interruption in between
             * left the client holding a token the server had already discarded.
             * There was no way back from that: the client has no #!ist handler,
             * and the clear-pub_key "recovery" this code used to do never
             * worked, because it left sec_tok in place so the very next attempt
             * failed the same comparison. An administrator pressing Reset
             * Encryption Data was the only exit.
             *
             * Accepting the immediately superseded token closes that hole: a
             * client whose reply went missing re-presents it once and is handed
             * the current token again. The cost is that a token stays usable
             * one generation past its replacement, which is why it is retired
             * the moment the client proves it holds the current one.
             *
             * The empty-sec_tok test is not redundant. The grace token only
             * stands in for a current token that exists; without it a record
             * that somehow held a previous token and no current one would
             * skip the rotation below and hand the client an empty token.
             */
            $matchesPrev = $prevTok !== ''
                && $secTok !== ''
                && hash_equals($prevTok, (string)$token);
            // Do NOT clear pub_key here on a mismatch. That let any LAN caller
            // wipe a host's AES session key with no crypto material at all,
            // and it had no protocol purpose. Reported as Aisle 050 / 2.7.3.
            if ($secTok !== ''
                && !$matchesCurrent
                && !$matchesPrev
            ) {
                throw new \Exception('#!ist');
            }
            /**
             * A first handshake: no token yet, so nothing proves this caller
             * is the machine. The MAC alone selected the host, and anyone can
             * send a MAC (GHSA-97vv-f7hc-rp5m). The key is still accepted, so
             * every module works, but it is vouched for -- and so sent the
             * domain join password -- only when this server deployed the host
             * within the agent's deploy window, the same rule fog-agent
             * enrollment uses. Otherwise an administrator approves it on the
             * host page. A later handshake proves it holds this key's token,
             * so the answer carries over until the key is cleared.
             */
            if ($secTok === '') {
                self::$Host->set(
                    'sec_vouched',
                    Enrollment::recentDeploy(self::$Host) ? 1 : 0
                );
            }
            $expire = self::niceDate(self::$Host->get('sec_time'));
            if (self::niceDate() > $expire
                || !trim(self::$Host->get('pub_key'))
            ) {
                self::$Host
                    ->set(
                        'sec_time',
                        self::niceDate()
                        ->modify('+30 minutes')
                        ->format('Y-m-d H:i:s')
                    );
                /**
                 * Do not rotate again for a client that is retrying on the
                 * superseded token: it never received the current one, so
                 * issuing a third would strand it exactly as before. Hand back
                 * what is already stored and let it catch up.
                 */
                if (!$matchesPrev) {
                    self::$Host
                        ->set('prev_sec_tok', $secTok)
                        ->set(
                            'sec_tok',
                            self::createSecToken()
                        );
                }
            } elseif ($matchesCurrent && $prevTok !== '') {
                // The client is demonstrably on the current token, so the
                // grace token has done its job and should stop being accepted.
                self::$Host->set('prev_sec_tok', '');
            }
            self::$Host->set('pub_key', $key);
            $vals['token'] = self::$Host->get('sec_tok');
            /**
             * Build the reply BEFORE committing. certEncrypt() can throw, and
             * when it did the rotated token was already in the database while
             * the client still held the old one -- the exact strand this
             * function now has to work to avoid. Nothing is written unless
             * there is something to send back.
             */
            if (self::$json === true) {
                $response = sprintf(
                    '#!en=%s',
                    self::certEncrypt(
                        json_encode($vals)
                    )
                );
            } else {
                $response = sprintf(
                    '#!en=%s',
                    self::certEncrypt(
                        "#!ok\n#token=" . self::$Host->get('sec_tok')
                    )
                );
            }
            // Schema 460: a handshake that was stored ends a failure run. A
            // failed save handed the client a token the server never kept,
            // so it is not a recovery.
            if (self::$Host->save()) {
                self::$Host->clearAuthFailure();
            }
            echo $response;
        } catch (\Exception $e) {
            /**
             * Record the two failures a client cannot leave by itself, so the
             * Client Authentication Failures report can list the host (forum
             * topic 18312). Both repeat on every check-in:
             *
             *   'ist' -- the token it presented is not the host's. Reset
             *            Encryption Data ends it.
             *   'dec' -- certDecrypt() could not open its session key. The
             *            client encrypts with the srvpublic.crt it just
             *            downloaded from this server, so the published
             *            certificate does not pair with the key this
             *            method reads. A reset does not end it.
             *
             * '#!ihc' here is not recorded. It means sym_key was empty or
             * the wrong length, or the reply could not be encrypted under
             * it (#2830), which no working client sends. '#!ih' has no
             * host to record against, and the other certDecrypt() errors are
             * faults on this server, not the client's.
             *
             * Both recorded codes can be caused from the LAN: the host is
             * chosen by the request's MAC, and junk in sym_key is enough for
             * 'dec'. The record is advisory and carries the source address.
             */
            $code = '';
            if ('#!ist' === $e->getMessage()) {
                $code = 'ist';
            } elseif (_('Failed to decrypt data on server') === $e->getMessage()) {
                $code = 'dec';
            }
            if ('' !== $code && self::$Host->isValid()) {
                self::$Host->recordAuthFailure($code);
            }
            /**
             * These must go out as HTTP 200 with the error in the BODY.
             *
             * This is a body-level protocol, not an HTTP-level one: the FOG
             * Client decides what to do next by reading the returned code
             * ('ih' -> re-register via /service/register.php, 'ihc' -> discard
             * the session key and re-handshake, 'ist' -> give up and report).
             * Zazzles' Communication.Post() calls HttpWebRequest::GetResponse(),
             * which throws a WebException on any non-2xx before the body is
             * ever read, so a 401 collapses every one of those codes into an
             * indistinguishable transport failure -- the client logs "Failed to
             * POST data / (401) Unauthorized", returns an empty Response, and
             * stops with "Failed to authenticate, will not run Module Looper."
             * Auto re-registration after a host is deleted stops working too,
             * because the 'ih' the client needs to see never reaches it.
             *
             * 84c678497 changed this to 401 as a tidy-up ("return 401 on auth
             * failure instead of the implicit 200"). It is correct as HTTP and
             * wrong as protocol: no deployed client reads the status, and
             * dev-branch (the 1.5.x line every field client is talking to)
             * still answers 200 here. The status code is part of the client
             * contract and cannot be changed without a coordinated client
             * release. Keep jsonSend for the shared exit path, but send 200.
             */
            if (self::$json === true) {
                if ($e->getMessage() == '#!ihc') {
                    die($e->getMessage());
                }
                $err = str_replace('#!', '', $e->getMessage());
                $this->jsonSend(
                    HTTPResponseCodes::HTTP_SUCCESS,
                    json_encode(['error' => $err])
                );
            }
            if ($e->getMessage() == '#!ist') {
                $this->jsonSend(
                    HTTPResponseCodes::HTTP_SUCCESS,
                    json_encode(['error' => 'ist'])
                );
            }
            echo  $e->getMessage();
        }
        exit;
    }
    /**
     * Used by the new client and collects
     * all the information at once. This
     * allows the client to do much less polls
     * to the server.
     *
     * @return void
     */
    public function requestClientInfo()
    {
        if (isset($_POST['configure'])
            || isset($_GET['configure'])
        ) {
            $keys = [
                'FOG_CLIENT_BANNER_IMAGE',
                'FOG_CLIENT_BANNER_SHA',
                'FOG_CLIENT_CHECKIN_TIME',
                'FOG_CLIENT_MAXSIZE',
                'FOG_COMPANY_COLOR',
                'FOG_COMPANY_NAME',
                'FOG_GRACE_TIMEOUT',
                'FOG_TASK_FORCE_REBOOT'
            ];
            list(
                $bannerimg,
                $bannersha,
                $checkin,
                $maxsize,
                $pcolor,
                $coname,
                $timeout,
                $freboot
            ) = self::getSetting($keys);
            $vals = [
                'sleep' => $checkin + mt_rand(1, 91),
                'maxsize' => $maxsize,
                'promptTime' => $timeout,
                'force' => (bool)$freboot,
                'bannerURL' => (
                    $bannerimg ?
                    sprintf(
                        '/management/other/%s',
                        $bannerimg
                    ) :
                    ''
                ),
                'bannerHash' => strtoupper($bannersha),
                'color' => "#$pcolor",
                'company' => $coname
            ];
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($vals));
        }
        if (isset($_POST['authorize'])
            || isset($_GET['authorize'])
        ) {
            $this->authorize(true);
        }
        // Handles adding additional system macs for us.
        ob_start();
        try {
            (new RegisterClient())->json();
        } catch (\Exception $e) {
            // The client reads no body with an HTTP error, so the status
            // stays 200, with a word that it knows (#4547): an invalid host,
            // an invalid MAC address or a database error.
            ob_end_clean();
            $error = 'db';
            if ($e instanceof MacTie) {
                $error = 'ih';
            } elseif ('#!im' === $e->getMessage()) {
                $error = 'im';
            } else {
                self::logFault('FOG: client check-in failed: ' . $e->getMessage());
            }
            $this->jsonSend(
                HTTPResponseCodes::HTTP_SUCCESS,
                json_encode(['error' => $error])
            );
        }
        ob_end_clean();
        try {
            // The legacy client has no module for `software` or
            // `certificates`: the agent takes them through /agent/v1
            // (Agent\State). Left in this list the default branch below
            // resolves the key to a class with no json(), and every legacy
            // check-in fatals.
            $igMods = [
                'hostregister',
                'software',
                'certificates',
            ];
            $globalModules = array_diff(
                self::getGlobalModuleStatus(false, true),
                $igMods
            );
            $globalInfo = self::getGlobalModuleStatus();
            $globalDisabled = [];
            foreach ((array)$globalInfo as $key => $en) {
                if (in_array($key, $igMods)) {
                    continue;
                }
                if (!$en) {
                    $globalDisabled[] = $key;
                }
            }
            self::getHostItem(
                true,
                false,
                false,
                false,
                self::$newService || self::$json
            );
            // RESOLVED, not host-direct -- see ServiceModule. This is the
            // list the client is told to run, so a group grant has to be in
            // it.
            $hostModules = Route::getIds(
                'module',
                ['id' => self::$Host->resolvedModules()],
                'shortName'
            );
            $hostEnabled = array_diff(
                (array)$hostModules,
                (array)$igMods
            );
            $hostDisabled = array_diff(
                (array)$globalModules,
                (array)$hostEnabled
            );
            $array = [];
            foreach ($globalModules as $index => $key) {
                switch ($key) {
                    case 'powermanagement':
                        $class='PM';
                        break;
                    case 'printermanager':
                        $class='PrinterClient';
                        break;
                    case 'taskreboot':
                        $class='Jobs';
                        break;
                    case 'usertracker':
                        $class='UserTrack';
                        break;
                    default:
                        $class=$key;
                }
                $disabled = in_array(
                    $key,
                    self::fastmerge(
                        (array)$globalDisabled,
                        (array)$hostDisabled
                    )
                );
                if ($disabled) {
                    if (in_array($key, $globalDisabled)) {
                        $array[$key]['error'] = 'ng';
                    } elseif (in_array($key, $hostDisabled)) {
                        $array[$key]['error'] = 'nh';
                    }
                } else {
                    $array[$key] = self::getClass(
                        $class,
                        true,
                        false,
                        false,
                        false,
                        self::$newService || self::$json
                    )->json();
                }
                unset($key);
            }
            //echo json_encode($array, JSON_UNESCAPED_UNICODE);
            self::$HookManager->processEvent(
                'REQUEST_CLIENT_INFO',
                [
                    'repFields' => &$array,
                    'Host' => self::$Host
                ]
            );
            $this->sendData(
                json_encode(
                    $array,
                    JSON_UNESCAPED_UNICODE
                ),
                true,
                $array
            );
        } catch (\Exception $e) {
            echo $e instanceof \PDOException ? self::errorSentence($e) : $e->getMessage();
        }
        exit;
    }
    /**
     * Clears the Host's AES information. Used
     * by the button to clear fields and reset
     * encryption as well
     *
     * @return void
     */
    public function clearAES()
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        global $groupid;
        global $id;
        if (!(is_numeric($groupid) || is_numeric($id))) {
            return;
        }
        if ($id < 1 && $groupid < 1) {
            return;
        }
        if ($groupid < 1) {
            // The dispatcher checks the id against the node of the request,
            // and every node has this sub. A % in the id would be a wildcard.
            $hosts = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $hosts) {
                return;
            }
            Authorization::requirePageObjectScope('host', $hosts);
        } else {
            // Only the members the user can reach (#2384).
            $hosts = (new Group($groupid))
                ->targetHostIDs();
        }
        // A user who reaches no member resets nothing, so there is nothing to
        // send. The reply is the same either way, so the page's modal still
        // gets its JSON.
        if ($hosts) {
            (new HostManager())
                ->update(
                    ['id' => $hosts],
                    '',
                    [
                        'pub_key' => '',
                        'sec_tok' => '',
                        // Reset must leave nothing behind that authorize()
                        // would still accept, grace token included.
                        'prev_sec_tok' => '',
                        // GH-1245: no expiry, not an expiry in the year zero.
                        'sec_time' => null,
                        // The vouch belonged to the key just cleared.
                        'sec_vouched' => 0
                    ]
                );
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_ACCEPTED, json_encode(
            [
                'msg' => _('Encryption Data Reset'),
                'title' => _('Reset Encryption Success')
            ]
        ));
    }
    /**
     * Clears group Powermanagement tasks
     *
     * @return void
     */
    public function clearPMTasks()
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        global $groupid;
        if (!is_numeric($groupid)) {
            return;
        }
        if ($groupid < 1) {
            return;
        }
        // Only the members the user can reach (#2384).
        $hosts = (new Group($groupid))
            ->targetHostIDs();
        if (count($hosts ?: [])) {
            Route::deletemass(
                'powermanagement',
                ['hostID' => $hosts]
            );
        }
    }
    /**
     * Perform the actual delete
     *
     * @return void
     */
    public function delete()
    {
        // FOGPageManager::render() requires POST and runs the CSRF check
        // for delete and deletemulti itself. These two checks stay as
        // defense for any path that reaches this handler without the
        // dispatcher. Without them, this handler was reachable by plain
        // cross-site GET navigation -- which the SameSite=Lax session
        // cookie still rides along on. The method assertion is the
        // load-bearing half: on a GET,
        // CSRF::requireForStateChanging() returns early by design and would
        // never have fired. Every shipped caller already POSTs with a token
        // ($.registerGeneralTab in fog.common.js), so this is transparent to
        // the UI. Reported by Aisle Research (064 / 3.25.1).
        if ('POST' !== strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
            header('Content-type: application/json');
            http_response_code(HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED);
            echo json_encode(
                [
                    'error' => _('Method Not Allowed'),
                    'title' => _('Delete Fail')
                ]
            );
            exit;
        }
        self::checkAuthAndCSRF();
        global $node;
        header('Content-type: application/json');
        $ucnode = strtoupper($node);
        self::$HookManager->processEvent(
            "{$ucnode}_DELETE_POST",
            [$this->childClass => &$this->obj]
        );

        $serverFault = false;
        $note = '';
        try {
            if ($this->obj->get('protected')) {
                throw new \Exception(_('Unable to remove protected items'));
            }
            if ($this->obj instanceof Group) {
                // == 1, matching deletemulti() above: a caller that sends
                // the field with 0 means no. $.deleteSelected posts the
                // field either way, so bare isset() read its "no" as yes.
                if (isset($_POST['andHosts']) && $_POST['andHosts'] == 1) {
                    // Only the members the user can reach are deleted (#2384).
                    $targets = $this->obj->targetHostIDs();
                    $this->_deleteHostsByID(
                        $targets,
                        $serverFault,
                        [$this->obj->get('id')]
                    );
                    $note = self::_hostsDeletedNote(count($targets), 1);
                }
            }
            $andFile = false;
            if ($this->obj instanceof Image || $this->obj instanceof Snapin) {
                // == 1, for the reason given on andHosts above. This one
                // queues the image or snapin file for deletion, so reading
                // an explicit 0 as yes destroys data the operator kept.
                $andFile = isset($_POST['andFile']) && $_POST['andFile'] == 1;
            }
            $obj = $this->obj;
            $destroy = static function () use ($obj) {
                return $obj->destroy();
            };
            // The delete queues the files in its transaction, held by the
            // Recently Deleted entry (#3158).
            $destroyed = $andFile ? RouteEntityDelete::withFileDelete($destroy) : $destroy();
            if (!$destroyed) {
                $serverFault = true;
                throw new \Exception(
                    _('Failed to remove')
                    . ': '
                    // Not escaped: the toast writes the message as text.
                    . $this->obj->get('name')
                );
            }
            $hook = "{$ucnode}_DELETE_SUCCESS";
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(
                [
                    'msg' => _('Successfully deleted')
                    . ': '
                    . $this->obj->get('name'),
                    'title' => _('Delete Success')
                ]
            );
        } catch (\Exception $e) {
            $hook = "{$ucnode}_DELETE_FAIL";
            // 403 for "and hosts" without host.delete (#2550).
            $code = self::failureCode($e, $serverFault);
            $msg = json_encode(
                [
                    'error' => '' === $note ? $e->getMessage() : $note . self::errorSentence($e),
                    'title' => _('Delete Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                $this->childClass => &$this->obj,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Perform wakeup stuff
     *
     * @return void
     */
    public function wakeEmUp()
    {
        // This is an inter-node relay (master -> storage nodes) that runs
        // without a user session, so it is gated by the node signature
        // rather than checkAuthAndCSRF. No browser flow calls it directly.
        // FOGURLRequests signs every request to a FOG host with the node's
        // own key (ADR 0063 D6). It was the shared FOG_NODE_SECRET, which a
        // node on the read views cannot read, so every relay got 403 (#3168).
        if (!self::validNodeSignature()) {
            http_response_code(403);
            return;
        }
        $mac = filter_input(INPUT_POST, 'mac');
        if (!$mac) {
            $mac = filter_input(INPUT_GET, 'mac');
        }
        $macs = self::parseMacList($mac);
        if (count($macs ?: []) < 1) {
            return;
        }
        (new WakeOnLan(implode('|', $macs)))->send();
    }
    /**
     * The title of the import page: the label of its menu entry. A page with
     * its own noun overrides it.
     *
     * @return string
     */
    protected function importTitle(): string
    {
        return $this->_menuLabel('import') ?? _('Import Items');
    }
    /**
     * Whether the import page offers the "First row is a header" box.
     *
     * A page whose import needs a header row returns false: the box is
     * replaced by a note.
     *
     * @return bool
     */
    protected function importHeaderOption(): bool
    {
        return true;
    }
    /**
     * The note shown in place of the header box when importHeaderOption()
     * is false. The page that needs the header names its own file format.
     *
     * @return string
     */
    protected function importFormatNote(): string
    {
        return _('The file must be CSV with a header row, or JSON.');
    }
    /**
     * Whether this user may import here: what the menu offers.
     *
     * @return bool
     */
    private function _mayImport(): bool
    {
        return self::_mayAddItemsOf($this->node)
            && isset(self::_buildSubMenuItems($this->node)['import']);
    }
    /**
     * Presents the importer elements
     *
     * @return void
     */
    public function import()
    {
        $this->title = $this->importTitle();
        $this->importCard($this->title);
    }
    /**
     * The import form in its card, for the import page and the export page.
     *
     * @param string $title The title of the card.
     *
     * @return void
     */
    protected function importCard(string $title)
    {
        $fields = [
            self::makeLabel(
                'col-sm-3 col-form-label',
                'import',
                _('Import CSV or JSON') . UploadLimit::maxSizeNote()
            ) => '<div class="input-group">'
            . self::makeLabel(
                'btn btn-info',
                'import',
                _('Browse')
                . self::makeInput(
                    'd-none',
                    'file',
                    '',
                    'file',
                    'import',
                    '',
                    true
                )
            ) . self::makeInput(
                'form-control filedisp',
                '',
                '',
                'text',
                'csvfiledisp',
                '',
                false,
                false,
                -1,
                -1,
                '',
                true
            )
            . '</div>',
        ];
        if ($this->importHeaderOption()) {
            $fields[self::makeLabel(
                'col-sm-3 col-form-label',
                'csvheader',
                _('First row is a header')
            )] = self::makeInput(
                '',
                'csvheader',
                '',
                'checkbox',
                'csvheader'
            )
            . ' '
            . '<span class="form-text" style="display:inline">'
            . _(
                'Applies to CSV files only; a JSON file names its own columns. '
                . 'Tick if the file\'s first row names the columns. '
                . 'Header rows are auto-detected even when unticked; '
                . 'leave the file header-less to import by column order.'
            )
            . '</span>';
        } else {
            $fields[self::makeLabel(
                'col-sm-3 col-form-label',
                '',
                _('File format')
            )] = '<span class="form-text">'
            . $this->importFormatNote()
            . '</span>';
        }
        $buttons = self::makeButton(
            'import-send',
            _('Import'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'IMPORT_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'obj' => self::getClass($this->childClass)
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        // Not $this->formAction, which names the open page. On the export page
        // that is sub=export, which imports nothing.
        $action = '../management/index.php?' . http_build_query(
            ['node' => $this->node, 'sub' => 'import']
        );
        echo self::makeFormTag(
            '',
            'import-form',
            \Initiator::e($action),
            'post',
            'multipart/form-data',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="form-text">';
        echo _('This page allows you to upload a CSV file into fog.');
        echo ' ';
        echo _('This should ease migration or mass import new items.');
        echo ' ';
        echo _('It will operate based on the fields the area typcially requires.');
        if (count(self::getAssociationConfig($this->childClass)) > 0) {
            echo ' ';
            echo _(
                'An optional last column may list associations to create, '
                . 'using the format "label:value|value;label:value". Values '
                . 'may be ids or names; unknown references are skipped with a '
                . 'warning rather than failing the row.'
            );
            echo ' ';
            echo sprintf(
                _('Supported here: %s.'),
                implode(
                    ', ',
                    array_keys(self::getAssociationConfig($this->childClass))
                )
            );
        }
        echo '</p>';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Returns the association configuration for a given child class.
     *
     * The configuration is keyed by the label used inside the trailing
     * "associations" CSV column. Each entry describes how to resolve a
     * reference and how to apply/read it:
     *   'class'     => class used to resolve referenced items (id/name)
     *   'namefield' => the unique name field on that class (name lookups)
     *   'get'       => item property holding associated ids (export); may
     *                  instead be a callable fn($item) returning names
     *   'apply'     => method on the item that adds an array of ids (import);
     *                  may instead be a callable fn($item, array $ids)
     *
     * Plugins may add or alter entries by registering on the
     * IMPORT_ASSOCIATIONS event. The result is cached per request so the
     * hook only fires once per class.
     *
     * @param string $childClass the class to get associations for
     *
     * @return array
     */
    public static function getAssociationConfig($childClass)
    {
        if (isset(self::$associationConfigs[$childClass])) {
            return self::$associationConfigs[$childClass];
        }
        $config = [];
        switch ($childClass) {
            case 'Host':
                // The bulk* keys let primeAssociationExport() load every host's
                // associations for a class in one query (parentkey IN (...))
                // instead of hydrating each host per row. orderkey preserves the
                // per-row ordering where it is meaningful (snapin sequence).
                $config = [
                    'groups' => [
                        'class' => 'Group',
                        'namefield' => 'name',
                        'get' => 'groups',
                        'apply' => 'addGroup',
                        'bulkclass' => 'GroupAssociation',
                        'parentkey' => 'hostID',
                        'childkey' => 'groupID',
                    ],
                    'snapins' => [
                        'class' => 'Snapin',
                        'namefield' => 'name',
                        'get' => 'snapins',
                        'apply' => 'addSnapin',
                        'bulkclass' => 'SnapinAssociation',
                        'parentkey' => 'hostID',
                        'childkey' => 'snapinID',
                        'orderkey' => 'sequence',
                    ],
                    'printers' => [
                        'class' => 'Printer',
                        'namefield' => 'name',
                        'get' => 'printers',
                        'apply' => 'addPrinter',
                        'bulkclass' => 'PrinterAssociation',
                        'parentkey' => 'hostID',
                        'childkey' => 'printerID',
                    ],
                    'modules' => [
                        'class' => 'Module',
                        'namefield' => 'name',
                        'get' => 'modules',
                        'apply' => 'addModule',
                        'bulkclass' => 'ModuleAssociation',
                        'parentkey' => 'hostID',
                        'childkey' => 'moduleID',
                    ],
                    // Single-valued, and the only entry here that is: a
                    // host has one site, so import replaces rather than
                    // adds. Host has no `site` field to name in 'get' /
                    // 'apply' -- the membership lives in its own table
                    // rather than on the host row -- so both go through
                    // Site's statics.
                    //
                    // Restored here after the Site plugin was retired into
                    // core: its addsiteimport.hook.php registered this
                    // label and did not come across, so between then and
                    // now, exporting a host and re-importing it silently
                    // dropped which site it was in.
                    'site' => [
                        'class' => 'Site',
                        'namefield' => 'name',
                        'get' => [Site::class, 'hostSiteNames'],
                        'apply' => [Site::class, 'applyHostSite'],
                        'bulkclass' => 'SiteHostMember',
                        'parentkey' => 'hostID',
                        'childkey' => 'siteID',
                    ],
                ];
                break;
            case 'Group':
            case 'Printer':
                // Membership/assignment: the hosts belonging to (or assigned
                // to) this item. Hosts must already exist; resolve by id/name.
                $config = [
                    'hosts' => [
                        'class' => 'Host',
                        'namefield' => 'name',
                        'get' => 'hosts',
                        'apply' => 'addHost',
                    ],
                ];
                // A group's site, as a host's (#2867). Without it an imported
                // group was in no site, so a site-scoped importer could not
                // see it. Printers have no site.
                if ('Group' === $childClass) {
                    $config['site'] = [
                        'class' => 'Site',
                        'namefield' => 'name',
                        'get' => [Site::class, 'groupSiteNames'],
                        'apply' => [Site::class, 'applyGroupSite'],
                        'bulkclass' => 'SiteGroupMember',
                        'parentkey' => 'groupID',
                        'childkey' => 'siteID',
                    ];
                }
                break;
            case 'Image':
            case 'Snapin':
                $config = [
                    'storagegroups' => [
                        'class' => 'StorageGroup',
                        'namefield' => 'name',
                        'get' => [self::class, 'exportStorageGroupNames'],
                        'apply' => [self::class, 'importStorageGroups'],
                    ],
                ];
                break;
        }
        self::$HookManager->processEvent(
            'IMPORT_ASSOCIATIONS',
            [
                'childClass' => $childClass,
                'config' => &$config,
            ]
        );
        self::$associationConfigs[$childClass] = $config;
        return $config;
    }
    /**
     * Returns the foreign-key column configuration for a class: a map of the
     * friendly field key (matching $databaseFields and the CSV header) to the
     * class its id references. This lets a plain numeric FK column be exported
     * as a name and re-imported by id-or-name on another server, mirroring how
     * the associations column achieves cross-server portability.
     *
     * Unlike the associations column these are the object's own scalar fields,
     * so the registry is core-only (no hook event) — no plugin currently adds
     * FK columns. Resolution reuses resolveAssociationIds() on import and
     * associationIdsToNames() on export.
     *
     * @param string $childClass the class to get FK columns for
     *
     * @return array friendlyKey => ['class' => ..., 'namefield' => 'name']
     */
    public static function getFkConfig($childClass)
    {
        switch ($childClass) {
            case 'Host':
                return [
                    'imageID' => ['class' => 'Image', 'namefield' => 'name'],
                    // By name, because model ids differ between servers.
                    'hardwareModelID' => [
                        'class' => 'HardwareModel',
                        'namefield' => 'name',
                    ],
                    // The site scope pin, by name for the same reason (#2959).
                    'siteScopeID' => [
                        'class' => 'NetworkScope',
                        'namefield' => 'name',
                    ],
                ];
            case 'Image':
                return [
                    'osID' => ['class' => 'OS', 'namefield' => 'name'],
                    'imageTypeID' => [
                        'class' => 'ImageType',
                        'namefield' => 'name',
                    ],
                    'imagePartitionTypeID' => [
                        'class' => 'ImagePartitionType',
                        'namefield' => 'name',
                    ],
                    // By name, because architecture ids differ between
                    // servers (#3050). Import still reads an id.
                    'archID' => ['class' => 'Architecture', 'namefield' => 'name'],
                ];
            case 'Storagenode':
                // The childClass for the "storagenode" node is
                // ucfirst('storagenode') = 'Storagenode'; the switch is
                // case-sensitive so this must NOT read 'StorageNode'.
                return [
                    'storagegroupID' => [
                        'class' => 'StorageGroup',
                        'namefield' => 'name',
                    ],
                ];
        }
        return [];
    }
    /**
     * Maps a single foreign-key id to its referenced object's name for export.
     * Empty or "0" means "no reference" and stays empty; an id that no longer
     * resolves falls back to the raw id so the value is never silently dropped.
     *
     * @param string $class     the class the id references
     * @param string $namefield the unique name field on that class
     * @param mixed  $id        the foreign-key id value
     *
     * @return string the name (or the raw id as a fallback)
     */
    protected static function fkIdToName($class, $namefield, $id)
    {
        $id = trim((string)$id);
        if ($id === '' || $id === '0') {
            return '';
        }
        $names = self::associationIdsToNames($class, $namefield, [$id]);
        return count($names) > 0 ? $names[0] : $id;
    }
    /**
     * Empties the id/name lookup maps. They hold what one user sees, and a
     * background service acts for more than one user (#3089).
     *
     * @return void
     */
    public static function forgetAssociationMaps(): void
    {
        self::$associationMaps = [];
    }
    /**
     * Builds (and caches) the id/name lookup maps for a class.
     *
     * @param string $class     the class to look up
     * @param string $namefield the unique name field on that class
     *
     * @return array [$idSet, $nameToId, $idToName]
     */
    protected static function associationMaps($class, $namefield)
    {
        $key = $class . '|' . $namefield;
        if (isset(self::$associationMaps[$key])) {
            return self::$associationMaps[$key];
        }
        $idSet = [];
        $nameToId = [];
        $idToName = [];
        $items = Route::getList($class);
        foreach ($items as &$it) {
            if (!isset($it->id)) {
                continue;
            }
            $id = (string)$it->id;
            $idSet[$id] = true;
            $name = isset($it->{$namefield}) ? (string)$it->{$namefield} : '';
            $idToName[$id] = $name;
            if ($name !== '') {
                $nameToId[strtolower($name)] = (int)$it->id;
            }
            unset($it);
        }
        self::$associationMaps[$key] = [$idSet, $nameToId, $idToName];
        return self::$associationMaps[$key];
    }
    /**
     * Resolves a list of reference tokens to ids, accepting either a numeric
     * id or a (case-insensitive) name. Anything that cannot be resolved is
     * appended to $unresolved so the caller can warn-and-skip.
     *
     * @param string $class      the class to resolve against
     * @param string $namefield  the unique name field on that class
     * @param array  $tokens     the raw tokens from the CSV cell
     * @param array  $unresolved collects tokens that could not be resolved
     *
     * @return array the resolved, de-duplicated ids
     */
    public static function resolveAssociationIds(
        $class,
        $namefield,
        array $tokens,
        array &$unresolved
    ) {
        list($idSet, $nameToId) = self::associationMaps($class, $namefield);
        $ids = [];
        foreach ($tokens as $token) {
            $token = trim((string)$token);
            if ($token === '') {
                continue;
            }
            $id = ctype_digit($token) && isset($idSet[$token])
                ? (int)$token
                : ($nameToId[strtolower($token)] ?? null);
            // The lookup applies the list limit only. An object a plugin
            // hides from this user by OBJECT_SCOPE_CHECK counts as not found
            // (#3536).
            if (null !== $id
                && Authorization::objectInScope(strtolower($class), (int)$id)
            ) {
                $ids[] = (int)$id;
                continue;
            }
            $unresolved[] = $token;
        }
        return array_values(array_unique($ids));
    }
    /**
     * Maps a list of ids back to names for the given class, dropping any
     * ids that no longer resolve.
     *
     * @param string $class     the class to resolve against
     * @param string $namefield the unique name field on that class
     * @param array  $ids       the ids to map
     *
     * @return array the resolved names
     */
    protected static function associationIdsToNames($class, $namefield, array $ids)
    {
        list(, , $idToName) = self::associationMaps($class, $namefield);
        $names = [];
        foreach ($ids as $id) {
            $id = (string)$id;
            if (isset($idToName[$id]) && $idToName[$id] !== '') {
                $names[] = $idToName[$id];
            }
        }
        return $names;
    }
    /**
     * Escapes the structural delimiters in an association value so a name
     * containing ';', ':' or '|' survives the cell format. The escape
     * character is the backslash; it is doubled first so a literal backslash
     * round-trips. Backslashes pass through fputcsv()/fgetcsv() intact, so the
     * escaped value survives both export paths and re-imports unchanged.
     *
     * @param string $value the raw value (an object name)
     *
     * @return string
     */
    public static function escapeAssociationValue($value)
    {
        return str_replace(
            ['\\', ';', ':', '|'],
            ['\\\\', '\\;', '\\:', '\\|'],
            (string)$value
        );
    }
    /**
     * Reverses escapeAssociationValue(): a backslash makes the next character
     * literal, so "\;" becomes ';' and "\\" becomes '\'. A trailing lone
     * backslash is treated as a literal backslash.
     *
     * @param string $token a single escaped token
     *
     * @return string
     */
    protected static function unescapeAssociationValue($token)
    {
        $out = '';
        $len = strlen($token);
        for ($i = 0; $i < $len; $i++) {
            $ch = $token[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $out .= $token[$i + 1];
                $i++;
                continue;
            }
            $out .= $ch;
        }
        return $out;
    }
    /**
     * Splits a string on an unescaped single-character delimiter, leaving any
     * escape sequences intact for a later pass. Walking character-by-character
     * (rather than a regex lookbehind) keeps "\\" — an escaped backslash —
     * from being mistaken for a backslash that escapes the next delimiter.
     *
     * @param string $string the string to split
     * @param string $delim  a single delimiter character
     *
     * @return array the raw (still-escaped) pieces
     */
    private static function splitOnUnescaped($string, $delim)
    {
        $pieces = [];
        $current = '';
        $len = strlen($string);
        for ($i = 0; $i < $len; $i++) {
            $ch = $string[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                // Preserve the escape sequence verbatim for the leaf-level
                // unescape; this level only splits on bare delimiters.
                $current .= $ch . $string[$i + 1];
                $i++;
                continue;
            }
            if ($ch === $delim) {
                $pieces[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $pieces[] = $current;
        return $pieces;
    }
    /**
     * Parses a trailing "associations" CSV cell into a label => tokens map.
     *
     * Format: "groups:1|Lab B;snapins:7zip|5;printers:1"
     *   ';' separates association types, ':' separates the label from its
     *   values, '|' separates individual values (matching the MAC delimiter).
     *   A value may escape any of those delimiters with a backslash (e.g.
     *   "groups:Lab A\|Lab B" is the single name "Lab A|Lab B").
     *
     * @param string $cell the raw cell value
     *
     * @return array
     */
    public static function parseAssociationCell($cell)
    {
        $result = [];
        $cell = trim((string)$cell);
        if ($cell === '') {
            return $result;
        }
        foreach (self::splitOnUnescaped($cell, ';') as $segment) {
            $segment = trim($segment);
            if ($segment === '' || strpos($segment, ':') === false) {
                continue;
            }
            // The label never contains a colon, so the first colon is the
            // label/value boundary; escaped colons in values sit after it and
            // are preserved by the limit-2 explode.
            list($label, $values) = explode(':', $segment, 2);
            $label = strtolower(trim($label));
            if ($label === '') {
                continue;
            }
            $tokens = [];
            foreach (self::splitOnUnescaped($values, '|') as $token) {
                $token = trim(self::unescapeAssociationValue($token));
                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
            if (count($tokens) > 0) {
                $result[$label] = $tokens;
            }
        }
        return $result;
    }
    /**
     * The column that holds the associations cell of one headerless row.
     *
     * A headerless file is read by position, and each new field adds a
     * position before the associations column. So a file exported before a
     * field existed is one or more cells short, and its associations cell
     * sits where the new field now is (#2975). When a row is shorter than
     * the full layout and its last cell is an associations cell, that cell
     * is the associations; the fields from it on keep their defaults.
     *
     * A cell counts only when every segment is "label:values" with a label
     * of this class, so an ordinary field value is never taken for one.
     *
     * @param array $data       the row's cells
     * @param int   $assocIndex the associations column of the full layout
     * @param array $config     the class's association config
     *
     * @return int the column to read the associations from
     */
    public static function positionalAssocIndex(array $data, int $assocIndex, array $config): int
    {
        $count = count($data);
        if ($count < 2 || $count > $assocIndex || [] === $config) {
            return $assocIndex;
        }
        $cell = trim((string)$data[$count - 1]);
        if ('' === $cell) {
            return $assocIndex;
        }
        foreach (self::splitOnUnescaped($cell, ';') as $segment) {
            $segment = trim($segment);
            if ('' === $segment) {
                continue;
            }
            $colon = strpos($segment, ':');
            if (false === $colon
                || !isset($config[strtolower(trim(substr($segment, 0, $colon)))])
            ) {
                return $assocIndex;
            }
        }
        return $count - 1;
    }
    /**
     * Applies the associations described by a CSV cell to an item. Unresolved
     * references and unknown labels are collected in $warnings and skipped;
     * the item itself is never failed by this method.
     *
     * @param array  $config   the association config for the item's class
     * @param object $item     the (already saved) item to associate
     * @param string $cell     the raw associations cell value
     * @param array  $warnings collects human readable warnings
     *
     * @return bool whether any association was applied (a save is needed)
     */
    public static function applyAssociations(
        array $config,
        $item,
        $cell,
        array &$warnings
    ) {
        if (empty($config)) {
            return false;
        }
        $parsed = self::parseAssociationCell($cell);
        if (empty($parsed)) {
            return false;
        }
        $applied = false;
        foreach ($parsed as $label => $tokens) {
            if (!isset($config[$label])) {
                $warnings[] = sprintf(
                    _('Skipped unknown association type "%s"'),
                    $label
                );
                continue;
            }
            $entry = $config[$label];
            $unresolved = [];
            $ids = self::resolveAssociationIds(
                $entry['class'],
                $entry['namefield'],
                $tokens,
                $unresolved
            );
            if (count($unresolved) > 0) {
                $warnings[] = sprintf(
                    _('Skipped unknown %s: %s'),
                    $label,
                    implode(', ', $unresolved)
                );
            }
            if (count($ids) < 1) {
                continue;
            }
            try {
                if (isset($entry['apply']) && is_callable($entry['apply'])) {
                    call_user_func($entry['apply'], $item, $ids);
                } elseif (isset($entry['apply'])) {
                    $item->{$entry['apply']}($ids);
                }
                $applied = true;
            } catch (\Exception $e) {
                // Stay lenient: a failed association must not fail the row.
                $warnings[] = sprintf(
                    _('Could not apply %s: %s'),
                    $label,
                    self::errorSentence($e)
                );
            }
        }
        return $applied;
    }
    /**
     * Builds the trailing "associations" cell for an item on export. Values
     * are emitted as names for portability across servers, so that an export
     * from one FOG server re-imports cleanly on another (unresolved entries
     * simply warn-and-skip on import).
     *
     * @param string $childClass the class being exported
     * @param int    $id         the id of the row being exported
     *
     * @return string
     */
    public static function buildAssociationString($childClass, $id)
    {
        $config = self::getAssociationConfig($childClass);
        if (empty($config) || empty($id)) {
            return '';
        }
        $id = (string)$id;
        // Hydrated lazily: only the per-row fallback path and a registered
        // EXPORT_ASSOCIATIONS listener need the object. Primed labels never do.
        $item = null;
        $parts = [];
        foreach ($config as $label => $entry) {
            $names = [];
            if (!empty(self::$associationExportPrimed[$childClass][$label])) {
                $names = isset(
                    self::$associationExportCache[$childClass][$label][$id]
                ) ? self::$associationExportCache[$childClass][$label][$id] : [];
            } else {
                if ($item === null) {
                    $item = self::getClass($childClass, $id);
                }
                if (isset($entry['get']) && is_callable($entry['get'])) {
                    $names = (array)call_user_func($entry['get'], $item);
                } elseif (isset($entry['get'])) {
                    $ids = (array)$item->get($entry['get']);
                    $names = self::associationIdsToNames(
                        $entry['class'],
                        $entry['namefield'],
                        $ids
                    );
                }
            }
            $names = array_values(
                array_filter(
                    array_map('strval', $names),
                    'strlen'
                )
            );
            if (count($names) > 0) {
                $escaped = [];
                foreach ($names as $name) {
                    $escaped[] = self::escapeAssociationValue($name);
                }
                $parts[] = $label . ':' . implode('|', $escaped);
            }
        }
        // Per-row extension point. Skip it entirely (and the object hydration it
        // requires) unless a listener is actually registered, so a fully primed
        // export stays free of per-row queries.
        if (self::hasHookListener('EXPORT_ASSOCIATIONS')) {
            if ($item === null) {
                $item = self::getClass($childClass, $id);
            }
            self::$HookManager->processEvent(
                'EXPORT_ASSOCIATIONS',
                [
                    'childClass' => $childClass,
                    'id' => $id,
                    'item' => $item,
                    'parts' => &$parts,
                ]
            );
        }
        return implode(';', $parts);
    }
    /**
     * Returns whether a hook event has at least one registered listener. Lets
     * callers avoid expensive work (e.g. hydrating an object) just to fire an
     * event nothing listens to.
     *
     * @param string $event the event name to test
     *
     * @return bool
     */
    protected static function hasHookListener($event)
    {
        return isset(self::$HookManager->data[$event])
            && count((array)self::$HookManager->data[$event]) > 0;
    }
    /**
     * Bulk-loads every association name needed to export a set of rows, so that
     * buildAssociationString() can build each row's cell from cache rather than
     * hydrating the row's object and lazy-loading each relation (the N+1 the
     * per-row path incurs). One IN-query is run per association class plus the
     * already-cached id/name map per referenced class — constant work in the
     * row count instead of ~5 queries per row.
     *
     * Plugins that add labels via IMPORT_ASSOCIATIONS can opt into the same
     * batching by listening for EXPORT_ASSOCIATIONS_PRIME and calling
     * primeAssociationLabel(); any label left unprimed simply falls back to the
     * per-row get path, so this is purely an optimization.
     *
     * @param string $childClass the class being exported
     * @param array  $ids        the ids of the rows being exported
     *
     * @return void
     */
    public static function primeAssociationExport($childClass, array $ids)
    {
        self::$associationExportCache[$childClass] = [];
        self::$associationExportPrimed[$childClass] = [];
        $config = self::getAssociationConfig($childClass);
        if (empty($config) || count($ids) < 1) {
            return;
        }
        foreach ($config as $label => $entry) {
            if (empty($entry['bulkclass'])
                || empty($entry['parentkey'])
                || empty($entry['childkey'])
            ) {
                continue;
            }
            $rows = Route::getList(
                $entry['bulkclass'],
                [$entry['parentkey'] => $ids]
            );
            $orderkey = isset($entry['orderkey']) ? $entry['orderkey'] : '';
            $byParent = [];
            foreach ($rows as $r) {
                $pid = isset($r->{$entry['parentkey']})
                    ? (string)$r->{$entry['parentkey']} : '';
                $cid = isset($r->{$entry['childkey']})
                    ? (string)$r->{$entry['childkey']} : '';
                if ($pid === '' || $cid === '') {
                    continue;
                }
                $ord = ($orderkey !== '' && isset($r->{$orderkey}))
                    ? (int)$r->{$orderkey} : 0;
                $byParent[$pid][] = [$cid, $ord];
            }
            foreach ($byParent as $pid => $pairs) {
                if ($orderkey !== '') {
                    usort(
                        $pairs,
                        function ($a, $b) {
                            return $a[1] <=> $b[1];
                        }
                    );
                }
                $childIds = array_map(
                    function ($p) {
                        return $p[0];
                    },
                    $pairs
                );
                self::$associationExportCache[$childClass][$label][$pid] =
                    self::associationIdsToNames(
                        $entry['class'],
                        $entry['namefield'],
                        $childIds
                    );
            }
            self::$associationExportPrimed[$childClass][$label] = true;
        }
        self::$HookManager->processEvent(
            'EXPORT_ASSOCIATIONS_PRIME',
            [
                'childClass' => $childClass,
                'ids' => $ids,
            ]
        );
    }
    /**
     * Records the bulk-resolved names for one association label so the export
     * reads them from cache instead of the per-row get path. Plugins call this
     * from an EXPORT_ASSOCIATIONS_PRIME listener after computing, in one query,
     * a map of parent id => names for their label.
     *
     * @param string $childClass the class being exported
     * @param string $label      the association label being primed
     * @param array  $byParentId map of parent id => array of names
     *
     * @return void
     */
    public static function primeAssociationLabel(
        $childClass,
        $label,
        array $byParentId
    ) {
        foreach ($byParentId as $pid => $names) {
            self::$associationExportCache[$childClass][$label][(string)$pid] =
                array_values(
                    array_filter(
                        array_map('strval', (array)$names),
                        'strlen'
                    )
                );
        }
        self::$associationExportPrimed[$childClass][$label] = true;
    }
    /**
     * Interprets the first CSV row as a header when appropriate.
     *
     * When $force is true (the user ticked "First row is a header") the row
     * is always treated as a header. Otherwise it is auto-detected: every
     * cell must be non-empty, unique, and a recognized column token.
     * Recognized tokens are the class field keys plus 'primac' (hosts) and
     * 'associations' (where supported).
     *
     * Returns true when the row is a header; $map is filled with
     * lowercased-token => column-index for recognized tokens, and $unknown
     * collects any header cells that were not recognized (only meaningful
     * when $force is true, since auto-detect rejects unknown tokens).
     *
     * @param mixed $row         the first CSV row
     * @param array $validTokens recognized tokens, lowercased
     * @param bool  $force       treat the row as a header unconditionally
     * @param array $map         out: token => column index
     * @param array $unknown     out: unrecognized header cells
     *
     * @return bool
     */
    protected static function parseCsvHeader(
        $row,
        array $validTokens,
        $force,
        array &$map,
        array &$unknown
    ) {
        $map = [];
        $unknown = [];
        if (!is_array($row)) {
            return false;
        }
        $cells = array_map(
            function ($c) {
                return strtolower(trim((string)$c));
            },
            $row
        );
        if (!$force) {
            // Auto-detect: bail unless the whole row looks like column names.
            if (in_array('', $cells, true)
                || count(array_unique($cells)) !== count($cells)
            ) {
                return false;
            }
            foreach ($cells as $cell) {
                if (!in_array($cell, $validTokens, true)) {
                    return false;
                }
            }
        }
        foreach ($cells as $idx => $cell) {
            if ($cell === '') {
                continue;
            }
            if (in_array($cell, $validTokens, true)) {
                // First occurrence wins if a token is duplicated.
                if (!array_key_exists($cell, $map)) {
                    $map[$cell] = $idx;
                }
            } else {
                $unknown[] = $cell;
            }
        }
        return true;
    }
    /**
     * The column names an import reads as a header row, lowercased.
     *
     * Every name exportAll() writes must be here. One unknown name makes
     * header detection reject the row, and the file is then read by position.
     *
     * @param string $class  The class the page imports.
     * @param array  $dbkeys Its field keys, without id.
     *
     * @return array
     */
    protected static function importHeaderTokens($class, array $dbkeys): array
    {
        $tokens = array_map('strtolower', $dbkeys);
        if ('Host' === $class) {
            // The tags are inventory values. Import accepts their columns and
            // does not write them.
            array_push($tokens, 'primac', 'othertag1', 'othertag2');
        }
        if (count(self::getAssociationConfig($class)) > 0) {
            $tokens[] = 'associations';
        }
        return $tokens;
    }
    /**
     * Moves an open CSV handle past a leading UTF-8 byte-order mark.
     *
     * exportAll() writes a BOM so spreadsheet apps read accented text
     * correctly, and Excel writes one on "CSV UTF-8" too. fgetcsv() does not
     * strip it, so the first cell of the first row read as "\xEF\xBB\xBFprimac".
     * That is not a header token, so header detection failed and the header
     * row was imported as a host with no viable MAC (GH-1851).
     *
     * Skipped at the stream rather than trimmed from the first cell, so a
     * quoted first cell still parses as quoted.
     *
     * @param resource $fh a handle at the start of the file
     *
     * @return void
     */
    protected static function skipUtf8Bom($fh)
    {
        if (fread($fh, 3) !== "\xEF\xBB\xBF") {
            rewind($fh);
        }
    }
    /**
     * Turns an uploaded JSON document into what the CSV row loop reads.
     *
     * Accepts the envelope that exportAll() writes, or a bare array of row
     * objects. The header is the union of the row keys, lowercased, in
     * first-seen order, so parseCsvHeader() treats it like a CSV header.
     * Each row becomes a positional array aligned to that header, but
     * SPARSE: a key the row lacks is left out, so that column keeps its
     * default for that row. A CSV cell can only be '' when it is blank;
     * a JSON row can say nothing at all.
     *
     * A row that cannot be used is not thrown here. Its message is returned
     * under its 1-based row number, so the row loop fails that row alone.
     *
     * @param string $text The file contents, with any BOM removed.
     * @param string|string[] $type The lowercased type this page imports, or
     *                              the list of types it accepts.
     *
     * @throws \Exception for a file no row can be read from.
     *
     * @return array [header, rows, errors]
     */
    protected static function parseJsonImport(string $text, $type)
    {
        $types = array_map('strtolower', (array)$type);
        try {
            $doc = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \Exception(
                sprintf(_('The file is not valid JSON: %s'), $e->getMessage())
            );
        }
        $noRows = _('The JSON file has no rows to import.');
        if (!is_array($doc)) {
            throw new \Exception($noRows);
        }
        // json_decode() gives an array for both a JSON list and a JSON
        // object; a list has keys 0..n-1. (array_is_list() needs PHP 8.1.)
        $isList = function (array $a) {
            return [] === $a || array_keys($a) === range(0, count($a) - 1);
        };
        if ($isList($doc)) {
            $rows = $doc;
        } else {
            // Case-blind, as the page type is lowercase. A type that is not
            // text cannot name a page, so it gets its own message.
            if (isset($doc['type'])) {
                if (!is_scalar($doc['type'])) {
                    throw new \Exception(
                        _('The "type" field of this file is not valid.')
                    );
                }
                $other = strtolower((string)$doc['type']);
                if (!in_array($other, $types, true)) {
                    throw new \Exception(
                        sprintf(
                            _('This file is a %s export. Import it on the %s page.'),
                            $other,
                            $other
                        )
                    );
                }
            }
            if (isset($doc['version'])
                && is_numeric($doc['version'])
                && $doc['version'] > 1
            ) {
                throw new \Exception(
                    _('This export was made by a newer FOG. Update FOG to import it.')
                );
            }
            if (!isset($doc['rows']) || !is_array($doc['rows'])) {
                throw new \Exception($noRows);
            }
            $rows = array_values($doc['rows']);
        }
        // Nothing to import says so, rather than "missing the name column".
        if ([] === $rows) {
            throw new \Exception($noRows);
        }
        // A row is an object; a list row is refused below. {} decodes to [],
        // so an empty row counts as an object.
        $isObject = function ($row) use ($isList) {
            return is_array($row) && ([] === $row || !$isList($row));
        };
        $header = [];
        foreach ($rows as $row) {
            if (!$isObject($row)) {
                continue;
            }
            foreach (array_keys($row) as $key) {
                $lc = strtolower((string)$key);
                if (!in_array($lc, $header, true)) {
                    $header[] = $lc;
                }
            }
        }
        // No row is an object with a key: there is no header, so the header
        // check would blame a "name" column the file never had.
        if ([] === $header) {
            throw new \Exception(_('No row in the JSON file is an object with fields.'));
        }
        $prepared = [];
        $errors = [];
        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $prepared[$n] = [];
            if (!$isObject($row)) {
                $errors[$n] = _('Each row must be an object');
                continue;
            }
            foreach ($row as $key => $value) {
                $idx = array_search(strtolower((string)$key), $header, true);
                if (array_key_exists($idx, $prepared[$n])) {
                    continue;
                }
                if (is_array($value)) {
                    $errors[$n] = sprintf(
                        _('%s must be text or a number, not a list or an object'),
                        $key
                    );
                    $prepared[$n] = [];
                    break;
                }
                if (is_bool($value)) {
                    $value = $value ? '1' : '0';
                }
                $prepared[$n][$idx] = $value === null ? '' : (string)$value;
            }
        }
        return [$header, $prepared, $errors];
    }
    /**
     * Checks the uploaded import file and opens it, past any BOM.
     *
     * Shared by every importPost(). A file with neither a CSV or JSON mime
     * type nor extension is refused. An upload error that is the server's
     * fault sets $serverFault, and the caller answers 500 for it and 400 for
     * every other refusal.
     *
     * @param bool $serverFault Set for an upload error; see
     *                          UploadLimit::isServerFault().
     *
     * @throws \Exception For a file that is not CSV or JSON, an upload
     *                    error, or a missing temp file.
     *
     * @return array [resource $fh, string $ext]
     */
    protected function openImportUpload(&$serverFault)
    {
        // Before the type check: PHP gives a refused file no type, and the
        // bare code told the user nothing (#3662). The code of `file[]` is an
        // array: it is not the one file this form sends.
        $error = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_int($error) || UPLOAD_ERR_NO_FILE === $error) {
            throw new \Exception(_('No file was uploaded.'));
        }
        if (UPLOAD_ERR_OK !== $error) {
            $serverFault = UploadLimit::isServerFault($error);
            throw new \Exception(
                UploadLimit::errorMessage($error, _('Import CSV or JSON'))
            );
        }
        $fileinfo = pathinfo($_FILES['file']['name']);
        $ext = $fileinfo['extension'] ?? '';
        $mime = $_FILES['file']['type'];
        // A refusal, not a redirect: the page posts by XHR, and a 308 back to
        // this URL made the browser resend the POST until it gave up, with
        // no message shown.
        if (!self::isImportableUpload($mime, $ext)) {
            throw new \Exception(
                _('Only a CSV or JSON file can be imported.')
            );
        }
        $tmpf = pathinfo($_FILES['file']['tmp_name']);
        $file = sprintf(
            '%s%s%s',
            $tmpf['dirname'],
            DS,
            $tmpf['basename']
        );
        if (!file_exists($file)) {
            throw new \Exception(_('Could not find temp filename'));
        }
        $fh = fopen($file, 'rb');
        self::skipUtf8Bom($fh);
        return [$fh, $ext];
    }
    /**
     * Whether an upload may be imported: a CSV or JSON mime type, or a .csv
     * or .json name when the browser sent another type.
     *
     * @param string $mime The type the browser sent.
     * @param string $ext  The file name's extension.
     *
     * @return bool
     */
    protected static function isImportableUpload($mime, $ext)
    {
        $mimes = [
            'text/csv',
            'text/anytext',
            'text/comma-separated-values',
            'application/csv',
            'application/excel',
            'application/vnd.msexcel',
            'application/vnd.ms-excel',
            'application/json',
        ];
        return in_array($mime, $mimes, true)
            || in_array(strtolower($ext), ['csv', 'json'], true);
    }
    /**
     * Whether an import file is JSON, read from a handle just after the BOM.
     *
     * JSON when the name says so. With neither name, JSON when the
     * first non-blank byte opens an object or an array. A .csv is
     * never sniffed: its first cell may start with "[", for example
     * an image named "[Lab] base". Rewind to just after the BOM so a
     * CSV is read from its start.
     *
     * @param resource $fh  The handle, at the start of the data.
     * @param string   $ext The extension of the uploaded name.
     *
     * @return bool
     */
    protected static function isJsonImport($fh, $ext): bool
    {
        $afterBom = ftell($fh);
        $lcExt = strtolower((string)$ext);
        $isJson = $lcExt === 'json';
        if (!$isJson && $lcExt !== 'csv') {
            do {
                $ch = fgetc($fh);
            } while ($ch !== false && ctype_space($ch));
            $isJson = $ch === '{' || $ch === '[';
            fseek($fh, $afterBom);
        }
        return $isJson;
    }
    /**
     * Perform the import based on the uploaded file
     *
     * Reads the upload, then runs importText(), the same code the REST API
     * runs for POST /{class}/import (#2279).
     *
     * @return void
     */
    public function importPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        // Only a node whose menu offers Import imports (#2622). Every page
        // with objects inherits this handler, so without the check a
        // `<node>.create` holder could import tasks, roles or plugins that
        // no menu offers, past the checks their own create paths run (a
        // task's tasktype.N, for one). The built menu is the source: it
        // carries the plugin hooks' Import entries and the user's rights.
        if (!isset(self::_buildSubMenuItems($this->node)['import'])) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'error' => _('This page has no import.'),
                        'title' => _('Import Failed')
                    ]
                )
            );
        }
        self::$HookManager->processEvent(
            'IMPORT_POST'
        );
        $serverFault = false;
        try {
            list($fh, $ext) = $this->openImportUpload($serverFault);
            $isJson = self::isJsonImport($fh, $ext);
            $text = (string)stream_get_contents($fh);
            fclose($fh);
        } catch (\Exception $e) {
            list($code, $body) = self::importFailure($e, $serverFault);
            $this->jsonSend($code, json_encode($body));
        }
        list($code, $body) = $this->importText($text, $isJson);
        $this->jsonSend($code, json_encode($body));
    }
    /**
     * The answer for an import that was refused or failed.
     *
     * @param \Exception $e           What stopped the import.
     * @param bool       $serverFault True when the server is at fault (500).
     *
     * @return array [int $httpStatus, array $body]
     */
    protected static function importFailure(\Exception $e, bool $serverFault): array
    {
        // A refusal the import's own gates gave the code 403 (a site check)
        // stays a 403 and not a 400.
        return [
            self::failureCode($e, $serverFault),
            [
                'error' => $e->getMessage(),
                'title' => _('Import Failed')
            ]
        ];
    }
    /**
     * Saves a NEW item from an add page without overwriting a row (#2756).
     *
     * Every add page used to INSERT ... ON DUPLICATE KEY UPDATE, so a taken
     * unique value (not only the name, which the page checks first) replaced
     * the stored row and the page said "added". A plain INSERT save refuses
     * it. The refusal is thrown as the page's own failure text plus the
     * clashing field names, never the value, and each add page's existing
     * catch shows it.
     *
     * @param object $item     the new, unsaved item
     * @param string $failText the page's "Add X failed!" text
     *
     * @throws \Exception with $failText and the field names on a duplicate
     *
     * @return mixed what save() returns
     */
    protected static function savePlainInsert($item, $failText)
    {
        $item->plainInsert();
        try {
            return $item->save();
        } catch (DuplicateKey $e) {
            throw new \Exception($failText . ' ' . $e->sentence());
        }
    }
    /**
     * The site an import row names, or 0 when it names none this server has.
     * The first one, as Site::applyHostSite() and applyGroupSite() take.
     *
     * @param array $entry the site entry of getAssociationConfig()
     * @param mixed $cell  the associations cell of the row
     *
     * @return int
     */
    protected static function importRowSite(array $entry, $cell): int
    {
        $parsed = self::parseAssociationCell($cell);
        if (!isset($parsed['site'])) {
            return 0;
        }
        $unresolved = [];
        $ids = self::resolveAssociationIds(
            $entry['class'],
            $entry['namefield'],
            $parsed['site'],
            $unresolved
        );
        return (int)($ids[0] ?? 0);
    }
    /**
     * Refuses an import row before its save when it would go to a storage
     * group that the user cannot see, or whose master node the user cannot see
     * (#4165). A row that names no group goes to the default one.
     *
     * @param array $entry the storagegroups entry of getAssociationConfig()
     * @param mixed $cell  the associations cell of the row
     *
     * @throws \RuntimeException
     *
     * @return void
     */
    protected static function assertImportGroupsSeen(array $entry, $cell): void
    {
        if (!StoragePools::canHidePlace()) {
            return;
        }
        $tokens = $entry ? (self::parseAssociationCell($cell)['storagegroups'] ?? []) : [];
        $unresolved = [];
        // As importDefaultStorageGroup(), then as an image with no row.
        $ids = ($tokens ? self::resolveAssociationIds($entry['class'], $entry['namefield'], $tokens, $unresolved) : [])
            ?: [self::_importDefaultGroupID() ?: StoragePools::defaultGroupID()];
        StoragePools::assertGroupsSeen($ids);
    }
    /**
     * Saves a new item and puts it in a site, both or neither (#3414). An
     * item stored without its site is hidden from the user who imported it.
     * Also in a transaction of the caller, which can go on after a failed row
     * and commit (a remote pull, #4508).
     *
     * @param object $item   the new, unsaved item
     * @param string $node   host, group or user
     * @param int    $siteID the site, checked by the caller
     *
     * @throws \Exception when the item or its site is not stored
     *
     * @return bool true
     */
    protected static function saveInSite($item, $node, $siteID): bool
    {
        try {
            return self::$DB->savepointTransaction(
                static function () use ($item, $node, $siteID) {
                    if (!$item->save()) {
                        throw new \Exception(_('The row could not be saved'));
                    }
                    Site::addNewMember($node, $item->get('id'), $siteID);
                    return true;
                }
            );
        } catch (\PDOException $e) {
            // The driver's text names the SQL, so it goes to the log.
            Problem::logInternal($e, 'saveInSite');
            throw new \Exception(_('The row could not be saved'), 0, $e);
        }
    }
    /**
     * Opens import text as a stream, past any BOM.
     *
     * The row loops read a handle. An upload and an API body both arrive as
     * text, so both go through here.
     *
     * @param string $text The file contents.
     *
     * @return resource
     */
    protected static function importStream(string $text)
    {
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, $text);
        rewind($fh);
        self::skipUtf8Bom($fh);
        return $fh;
    }
    /**
     * The association that holds the storage groups of an image or a snapin.
     *
     * @param object $Item the item
     *
     * @return array [route class, item id field]; '' twice for another class
     */
    private static function _storageGroupAssoc($Item): array
    {
        if ($Item instanceof Image) {
            return ['imageassociation', 'imageID'];
        }
        if ($Item instanceof Snapin) {
            return ['snapingroupassociation', 'snapinID'];
        }
        return ['', ''];
    }
    /**
     * The storage group names of an image or a snapin for its export cell,
     * the primary group first (the lowest when none has the flag).
     * importStorageGroups() reads that order.
     *
     * @param object $Item the item
     *
     * @return array
     */
    public static function exportStorageGroupNames($Item): array
    {
        list($assoc, $key) = self::_storageGroupAssoc($Item);
        $ids = (array)$Item->get('storagegroups');
        $primary = Route::getIds(
            $assoc,
            [$key => $Item->get('id'), 'primary' => 1],
            'storagegroupID'
        ) ?: [self::minId($ids)];
        return self::associationIdsToNames(
            'StorageGroup',
            'name',
            array_unique(array_merge(array_intersect($primary, $ids), $ids))
        );
    }
    /**
     * Puts an imported image or snapin in the storage groups its row names.
     *
     * The first group becomes the primary, the group that replication copies
     * from. The caller saves the item, which adds the others.
     *
     * @param object $Item the saved, imported item
     * @param array  $ids  the group ids, in the order of the row
     *
     * @return void
     */
    public static function importStorageGroups($Item, array $ids)
    {
        $Item::setPrimaryGroup($ids[0], $Item->get('id'));
        $Item->addGroup($ids);
    }
    /**
     * Gives an imported image or snapin with no storage group this server's
     * default group, as its primary.
     *
     * A storage group belongs to one server, so a row from another server
     * often names a group that does not exist here. The import then leaves
     * the item with no association. Deploy still works, because
     * getStorageGroup() falls back to the lowest group. Replication, the
     * verification pass and the sync service read the association table,
     * so they skip the item for good. The create page assigns the lowest
     * group, and this does the same.
     *
     * @param object $Item the saved, imported item
     *
     * @return string the name of the group it was given, or '' when it
     *                already had one, is another class, or there is no group
     */
    protected static function importDefaultStorageGroup($Item): string
    {
        list($assoc, $key) = self::_storageGroupAssoc($Item);
        if ('' === $assoc) {
            return '';
        }
        $id = $Item->get('id');
        if (Route::getCount($assoc, [$key => $id]) > 0) {
            return '';
        }
        $sgid = self::_importDefaultGroupID();
        if ($sgid < 1) {
            return '';
        }
        $Item->addGroup($sgid)->save();
        $Item::setPrimaryGroup($sgid, $id);
        $Item->load();
        return (string)(new StorageGroup($sgid))->get('name');
    }
    /**
     * Throws what ended the transaction of the caller, if it is lost.
     *
     * @throws \PDOException when it cannot commit any more
     *
     * @return void
     */
    private static function _throwIfTransactionLost()
    {
        $lost = self::$DB->lostTransaction();
        if (null !== $lost) {
            throw $lost;
        }
    }
    /**
     * The group that importDefaultStorageGroup() gives: the lowest one in the
     * list of the user.
     *
     * @return int 0 when there is none
     */
    private static function _importDefaultGroupID(): int
    {
        return (int)self::minId(Route::getIds('storagegroup', false) ?: []);
    }
    /**
     * Imports a CSV or JSON text into this page's class.
     *
     * The one import both the Import page (importPost()) and the REST API
     * (POST /{class}/import) run, so they cannot answer differently. It reads
     * nothing from the request except the page's "csvheader" box: the caller
     * reads the upload or the body, decides the format, and sends the answer.
     *
     * A CSV finds its header row by itself unless the page posted the
     * "csvheader" box.
     *
     * @param string $text   The file contents.
     * @param bool   $isJson True for a JSON document, false for a CSV.
     * @param bool   $remote True when the caller pulled the document from a peer.
     *
     * @throws \PDOException when the transaction of the caller cannot commit
     *
     * @return array [int $httpStatus, array $body], the body holding
     *               msg|warning|error and title.
     */
    public function importText(string $text, bool $isJson, bool $remote = false): array
    {
        $fh = self::importStream($text);
        try {
            $childClass = self::qualify($this->childClass);
            $Item = new $childClass();
            $numSuccess = $numFailed = $numAlreadExist = 0;
            // Warnings on rows that imported. A refused row goes to
            // $failLines or $existLines instead (#3165).
            $uploadErrors = '';
            // The site of imported users (#3414). Alone it does not replace
            // the msg of the answer: a client of before reads that key.
            $siteNotes = '';
            $failLines = '';
            $existLines = '';
            $jsonRows = [];
            $jsonErrors = [];
            $jsonHeader = [];
            if ($isJson) {
                list($jsonHeader, $jsonRows, $jsonErrors) = self::parseJsonImport(
                    (string)stream_get_contents($fh),
                    strtolower($this->childClass)
                );
            }
            self::arrayRemove(
                'id',
                $this->databaseFields
            );
            $comma_count = count(array_keys($this->databaseFields) ?: []);
            $importServerOwned = Route::serverOwnedFields($this->childClass);
            $iterator = 0;
            $isHost = $Item instanceof Host;
            if ($isHost) {
                $comma_count++;
                $iterator = 1;
            }
            // The optional, trailing "associations" column lives in the slot
            // right after every regular field, regardless of class. When the
            // class supports associations we allow that one extra column.
            $assocConfig = self::getAssociationConfig($this->childClass);
            $hasAssoc = count($assocConfig) > 0;
            $assocIndex = $comma_count;
            $maxCols = $comma_count + ($hasAssoc ? 1 : 0);
            $dbkeys = array_keys($this->databaseFields);
            // Foreign-key columns whose value may be a name (id-or-name on
            // import) so the file is portable between servers.
            $fkConfig = self::getFkConfig($this->childClass);

            $headerTokens = self::importHeaderTokens($this->childClass, $dbkeys);

            // Optional header row: forced via the form checkbox, otherwise
            // auto-detected. When present, columns are mapped by name (any
            // order, partial sets allowed); otherwise the legacy positional
            // order is used.
            $forceHeader = (bool)filter_input(INPUT_POST, 'csvheader');
            $headerMode = false;
            $headerMap = [];
            $headerCols = 0;
            $required = ['name'];
            if ($isHost) {
                $required[] = 'primac';
            }
            $jsonNext = 1;
            // One row source for both formats. A CSV row is read with no line
            // length limit: with 1000, a longer row (a host with many
            // fields) was cut and its tail came back as a broken extra row.
            // A JSON row is the next prepared one; false ends the file.
            // The site check below reads the rows ahead of the import, in
            // chunks, then puts this reader back where it was.
            $nextRow = function () use (
                $fh,
                $isJson,
                &$jsonRows,
                &$jsonNext
            ) {
                if (!$isJson) {
                    return fgetcsv($fh, 0, ',');
                }
                return isset($jsonRows[$jsonNext]) ?
                    $jsonRows[$jsonNext++] :
                    false;
            };
            // JSON names its own columns, so its header is always forced.
            $firstRow = $isJson ? $jsonHeader : $nextRow();
            if ($firstRow !== false) {
                $unknownHeaders = [];
                if (self::parseCsvHeader(
                    $firstRow,
                    $headerTokens,
                    $forceHeader || $isJson,
                    $headerMap,
                    $unknownHeaders
                )) {
                    $headerMode = true;
                    $headerCols = count($firstRow);
                    if (count($unknownHeaders) > 0) {
                        $uploadErrors .= sprintf(
                            "%s: %s\n",
                            _('Ignored unknown header columns'),
                            implode(', ', $unknownHeaders)
                        );
                    }
                    // Required identity columns must be present.
                    foreach ($required as $req) {
                        if (!array_key_exists($req, $headerMap)) {
                            throw new \Exception(
                                sprintf(
                                    _('Header is missing the required "%s" column'),
                                    $req
                                )
                            );
                        }
                    }
                }
            }

            $ItemMan = $Item->getManager();
            // The record number, a CSV header included, so an error names the
            // row a spreadsheet shows rather than the count of rows imported.
            // A JSON file has no header row to count: its row #1 is the
            // first object.
            $rowNum = ($headerMode && !$isJson) ? 1 : 0;
            // When the first row was a header we consumed it above; otherwise
            // it is the first data row and must still be processed. JSON
            // rows are all still unread, as its header is built, not read.
            // A restricted user may put a host only in a site they belong to,
            // never the catch-all (Site::assertCanManage()). Every row's site
            // is checked before any row is applied, so a refusal (403)
            // writes nothing: the lenient row loop below would otherwise turn
            // a refused add into a warning and report the import as done.
            //
            // The same holds for a group (#2867). A row that names no site
            // this server has, for a site-scoped importer, goes to the
            // importer's only site: a host or group in no site is hidden
            // from the user who imported it. An importer with several
            // sites must name one, so the import is refused before any row
            // is written.
            $isGroup = $Item instanceof Group;
            $importDefaultSite = 0;
            $importDefaultSiteName = '';
            $sitePermission = $isHost ? 'host.create' : 'group.create';
            if (($isHost || $isGroup)
                && isset($assocConfig['site'])
                && !Authorization::isUnrestricted()
            ) {
                $assocCol = $headerMode ?
                    (isset($headerMap['associations']) ?
                        $headerMap['associations'] :
                        null) :
                    $assocIndex;
                $siteless = false;
                // Scorecard row 53: the rows are checked $importCheckChunkRows
                // at a time, not all held in memory. A chunk that fails the
                // check throws at once, before any row is applied, so the
                // import fails closed. Then the reader goes back to where it
                // was and the loop below reads the same rows again.
                $resumeAt = $isJson ? $jsonNext : ftell($fh);
                $checkChunk = function (array $checkRows) use ($assocCol, $assocConfig, $sitePermission, $headerMode, &$siteless) {
                    $wantedSites = [];
                    foreach ($checkRows as $checkRow) {
                        // A blank line is no row, so it needs no site.
                        if (!is_array($checkRow)
                            || [] === array_filter($checkRow, function ($v) {
                                return '' !== trim((string)$v);
                            })
                        ) {
                            continue;
                        }
                        // A short headerless row may carry its associations
                        // one or more columns early (#2975), as the row loop
                        // reads them.
                        $col = null === $assocCol || $headerMode ?
                            $assocCol :
                            self::positionalAssocIndex($checkRow, $assocCol, $assocConfig);
                        if (null === $col || !isset($checkRow[$col])) {
                            $siteless = true;
                            continue;
                        }
                        $parsed = self::parseAssociationCell($checkRow[$col]);
                        if (!isset($parsed['site'])) {
                            $siteless = true;
                            continue;
                        }
                        $unresolvedSites = [];
                        $siteIds = self::resolveAssociationIds(
                            $assocConfig['site']['class'],
                            $assocConfig['site']['namefield'],
                            $parsed['site'],
                            $unresolvedSites
                        );
                        // applyHostSite() and applyGroupSite() use only the
                        // first id of a row. A site this server does not
                        // have leaves the row with no site.
                        if (count($siteIds) > 0) {
                            $wantedSites[] = $siteIds[0];
                        } else {
                            $siteless = true;
                        }
                    }
                    Site::assertCanManage($wantedSites, $sitePermission);
                };
                $chunk = [];
                if (!$headerMode && !$isJson && false !== $firstRow) {
                    $chunk[] = $firstRow;
                }
                while (false !== ($row = $nextRow())) {
                    $chunk[] = $row;
                    if (count($chunk) >= self::$importCheckChunkRows) {
                        $checkChunk($chunk);
                        $chunk = [];
                    }
                }
                if (count($chunk) > 0) {
                    $checkChunk($chunk);
                }
                if ($siteless) {
                    $importDefaultSite = Site::importDefaultSite($sitePermission);
                    $importDefaultSiteName = (string)(new Site($importDefaultSite))->get('name');
                }
                if ($isJson) {
                    $jsonNext = $resumeAt;
                } else {
                    fseek($fh, $resumeAt);
                }
            } elseif ($Item instanceof User) {
                // A user row cannot name a site, so the file goes to the
                // importer's only site, if they have just one (#3414).
                $importDefaultSite = Site::onlySite();
                $importDefaultSiteName = (string)(new Site($importDefaultSite))->get('name');
            }
            $siteNode = $isHost ? 'host' : ($isGroup ? 'group' : 'user');
            $data = ($headerMode || $isJson) ? $nextRow() : $firstRow;
            while ($data !== false) {
                $rowNum++;
                $importCount = count($data ?: []);
                // Set just before a row is refused because the item is
                // already here, so the result counts it apart from a
                // failure (#3165).
                $rowExists = false;
                // Set once the row's item is saved: an exception after that
                // still leaves it imported (#3165).
                $rowSaved = false;
                $rowError = null;
                try {
                    // Inside the row's try: a too-wide row fails that row
                    // only. It used to abort the import with no counts,
                    // after the rows before it were saved (#3165).
                    if ($importCount > 0
                        && (
                            $headerMode ?
                            $importCount > $headerCols :
                            $importCount > $maxCols
                        )
                    ) {
                        throw new \Exception(
                            _('Invalid data being parsed')
                        );
                    }
                    // Start every row with a fresh object. Reusing one lets a
                    // failed row's fields reach the next row, and a row that
                    // saved but then threw would leave its id behind, so the
                    // next row's save() updated that host instead of adding one.
                    $Item = new $childClass();
                    // #2756: an imported row never overwrites a row that
                    // exists. A duplicate key fails this row only.
                    $Item->plainInsert();
                    // A JSON row that could not be read fails on its own.
                    if ($isJson && isset($jsonErrors[$rowNum])) {
                        throw new \Exception($jsonErrors[$rowNum]);
                    }
                    // Resolve each field's value by name, unifying the header
                    // and positional paths. Fields absent from a header file
                    // are simply left at their defaults.
                    $rowVals = [];
                    if ($headerMode) {
                        foreach ($headerMap as $name => $colIdx) {
                            // Sparse JSON row: no key means no value, so the
                            // column keeps its default (CSV still reads '').
                            if ($isJson && !array_key_exists($colIdx, $data)) {
                                continue;
                            }
                            $rowVals[$name] = isset($data[$colIdx]) ?
                                $data[$colIdx] :
                                '';
                        }
                    } else {
                        if ($isHost) {
                            $rowVals['primac'] = isset($data[0]) ? $data[0] : '';
                        }
                        // A file from before a newer field: its associations
                        // cell sits early, and no field reads it (#2975).
                        $rowAssoc = $hasAssoc ?
                            self::positionalAssocIndex($data, $assocIndex, $assocConfig) :
                            $assocIndex;
                        foreach ($dbkeys as $i => $f) {
                            $idx = $i + $iterator;
                            $rowVals[strtolower($f)] = $idx < $rowAssoc && isset($data[$idx]) ?
                                $data[$idx] :
                                '';
                        }
                        if ($hasAssoc) {
                            $rowVals['associations'] = isset($data[$rowAssoc]) ?
                                $data[$rowAssoc] :
                                '';
                        }
                    }
                    // The identity columns are read unconditionally below; a
                    // sparse JSON row without one reads as blank, as a CSV
                    // does.
                    if ($isJson) {
                        foreach ($required as $req) {
                            if (!array_key_exists($req, $rowVals)) {
                                $rowVals[$req] = '';
                            }
                        }
                    }

                    if ($isHost) {
                        $macs = self::parseMacList($rowVals['primac']);
                        self::$Host = $Item;
                        // The primary MAC alone first: when it is taken, the
                        // row is a host already here (#3165). One MAC names
                        // at most one host (hmMAC is unique), so this lookup
                        // cannot reach the all-MAC lookup's tie-break throw.
                        (new HostManager())
                            ->getHostByMacAddresses(array_slice($macs, 0, 1));
                        if (self::$Host->isValid()) {
                            $rowExists = true;
                            throw new \Exception(
                                _('One or more macs are associated with a host')
                            );
                        }
                        // Then every MAC: an extra MAC another host holds is
                        // a conflict, and fails the row.
                        (new HostManager())
                            ->getHostByMacAddresses($macs);
                        if (self::$Host->isValid()) {
                            throw new \Exception(
                                _('One or more macs are associated with a host')
                            );
                        }
                        $primac = array_shift($macs);
                        if (array_key_exists('productkey', $rowVals)) {
                            // Decode the decrypted value. It used to
                            // base64-decode the raw value, so a sealed key
                            // was stored as ciphertext (#2831).
                            $rowVals['productkey'] = self::decodeStoredText(
                                $rowVals['productkey']
                            );
                        }
                    }
                    if ($ItemMan->exists($rowVals['name'])) {
                        // Names the class: every importer shares this check,
                        // and it used to say "host" for users and images too.
                        $rowExists = true;
                        throw new \Exception(
                            sprintf(
                                _('%s "%s" already exists'),
                                $this->childClass,
                                $rowVals['name']
                            )
                        );
                    }
                    $rowWarnings = [];
                    // Set when a host row names a hardware model this server
                    // does not have (#2651). See after the loop.
                    $modelUnresolved = false;
                    foreach ((array)$dbkeys as &$field) {
                        $lc = strtolower($field);
                        if (!array_key_exists($lc, $rowVals)) {
                            // Header file that omitted this column: keep default.
                            continue;
                        }
                        // The fields the API refuses to write, refused here
                        // too. Skipped, not dropped from $dbkeys, so a
                        // headerless file keeps every column's slot. Writing
                        // a host's sec_tok and sec_vouched from a CSV vouched
                        // for a key with no approval (GHSA-97vv-f7hc-rp5m).
                        if (in_array($field, $importServerOwned, true)) {
                            // Warn only when a value was really dropped. The
                            // export writes these columns, so FOG's own file
                            // carries "0" for every host's authFailCount: the
                            // value the server stores for a new row anyway,
                            // which is not an ignored value (#3165).
                            $ownedRaw = trim((string)$rowVals[$lc]);
                            $ownedEmpty = self::emptyValueFor(
                                $ItemMan->getTable(),
                                (string)($this->databaseFields[$field] ?? '')
                            );
                            if ('' !== $ownedRaw
                                && $ownedRaw !== (string)$ownedEmpty
                            ) {
                                $rowWarnings[] = sprintf(
                                    _('%s is set by the server; the imported value was ignored'),
                                    $field
                                );
                            }
                            continue;
                        }
                        if (isset($fkConfig[$field])) {
                            // Foreign key: resolve by id first, then name. An
                            // empty value or "0" means "no reference" and is
                            // kept as-is; an unresolved name is lenient — keep
                            // the default and warn (the row still imports).
                            $raw = trim((string)$rowVals[$lc]);
                            if ($raw === '' || $raw === '0') {
                                $Item->set($field, $rowVals[$lc]);
                            } else {
                                $fkUnresolved = [];
                                $fkIds = self::resolveAssociationIds(
                                    $fkConfig[$field]['class'],
                                    $fkConfig[$field]['namefield'],
                                    [$raw],
                                    $fkUnresolved
                                );
                                // An edition whose owner is out of scope is
                                // an unresolved name too (#3571).
                                if ('Host' === $this->childClass
                                    && 'imageID' === $field
                                    && !WimEdition::mayGive($fkIds[0] ?? 0)
                                ) {
                                    $fkIds = [];
                                }
                                if (count($fkIds) > 0) {
                                    $Item->set($field, $fkIds[0]);
                                } else {
                                    if ('hardwareModelID' === $field) {
                                        $modelUnresolved = true;
                                    }
                                    $rowWarnings[] = sprintf(
                                        _('%s value "%s" did not match any %s '
                                        . 'by id or name; left unset'),
                                        $field,
                                        $raw,
                                        $fkConfig[$field]['class']
                                    );
                                }
                            }
                            continue;
                        }
                        if ($field == 'password') {
                            // A recognized hash is stored as-is; a typed
                            // password is hashed. Blank is left for the
                            // backstop below. See User::isStoredHash().
                            $pw = (string)$rowVals[$lc];
                            // A typed password meets the password rules
                            // (#2514); a bad one fails this row only. A
                            // hash is what the account already had.
                            if ('' !== $pw && !User::isStoredHash($pw)) {
                                $policyError = PasswordPolicy::error($pw);
                                if (null !== $policyError) {
                                    throw new \Exception($policyError);
                                }
                            }
                            if ('' !== $pw) {
                                $Item->set(
                                    $field,
                                    $pw,
                                    User::isStoredHash($pw)
                                );
                            }
                        } elseif ($Item instanceof Snapin
                            && 'rerunLimit' === $field
                        ) {
                            // The same range check as the form and the API. A
                            // bad value throws and fails this row only.
                            $Item->set(
                                $field,
                                Snapin::parseRerunLimit($rowVals[$lc])
                            );
                        } elseif ($Item instanceof Snapin
                            && 'allowRemotePull' === $field
                        ) {
                            // A new snapin is never shared (#3089), so say
                            // so when the row asks for it.
                            if (Snapin::asksToShare($rowVals[$lc])) {
                                $rowWarnings[] = _('The snapin is not shared with other FOG servers. Turn on "Allow remote snapin pull" on its General tab if you want that.');
                            }
                        } elseif ($Item instanceof Image
                            && in_array(
                                $field,
                                ['engine', 'wimCompress', 'cleanBootEntries', 'wimRecovery', 'wimFastStartupOff'],
                                true
                            )
                            && '' === trim((string)$rowVals[$lc])
                        ) {
                            // A file from before the column, or a blank
                            // cell: the image keeps the default (partclone,
                            // max, 0, 0, 0). Setting '' would fail the row in
                            // Image::save(), or in the database.
                            continue;
                        } else {
                            $Item->set($field, $rowVals[$lc]);
                        }
                        unset($field);
                    }
                    // A model name this server does not have leaves the host
                    // with no model. Without this, a Manual flag of 1 from
                    // the file would pin the host to "no model" for good, and
                    // inventory would never assign one. The host stays
                    // automatic.
                    if ($modelUnresolved) {
                        $Item->set('hardwareModelManual', 0);
                    }
                    /*
                     * A user row with no password (GH-1987).
                     *
                     * The export leaves the hash out unless "Include password
                     * hashes" was ticked, and password is a required field,
                     * so every row of a plain export used to fail with
                     * "Required database field is empty". The row now
                     * imports with a random password nobody holds -- the
                     * same backstop an API-only account gets -- because an
                     * empty uPass is not a safe value to store. The warning
                     * says so, except for an account that never signs in
                     * with a FOG password anyway (external or API-only).
                     */
                    if ($Item instanceof User
                        && '' === (string)$Item->get('password')
                    ) {
                        $Item->set('password', bin2hex(random_bytes(32)));
                        if (!$Item->get('authsource')
                            && !$Item->get('apionly')
                        ) {
                            $rowWarnings[] = _(
                                'No password imported; set one before this '
                                . 'user can sign in'
                            );
                        }
                    }
                    /*
                     * A storage node row with no password (scorecard row 74).
                     *
                     * The export leaves the FTP password out, and an import
                     * only ever adds a node. A new node with no password is
                     * what StorageNode::targetChangeRefusal() refuses for an
                     * edit: the address is new and no password came with
                     * it. The row fails with its own message; the other rows
                     * import. Checked against a blank node, so in effect a
                     * row with an address and no password; a row with no
                     * address already fails on its required fields. Fully
                     * qualified, so the use block stays as it is on every
                     * branch this applies to.
                     */
                    if ($Item instanceof \FOG\Items\StorageNode
                        && null !== (new \FOG\Items\StorageNode())->targetChangeRefusal(
                            '' === trim((string)$Item->get('pass')),
                            $Item->get('ip'),
                            $Item->get('user'),
                            $Item->get('sshport'),
                            $Item->get('ftpport')
                        )
                    ) {
                        throw new \Exception(
                            _('No password in this row. An export leaves it out; add the node password in the pass column.')
                        );
                    }
                    if ($isHost) {
                        $Item->addPriMAC($primac);
                        // An extra MAC another host owns fails the row, as an
                        // owned primary does; addMAC() would move it.
                        $Item->assertMacsFree((array)$macs, 'macs');
                        // A MAC that another request stores after these
                        // checks stays with its host too (#4508).
                        $Item->keepMacOwners();
                    }
                    if ($isHost || $isGroup) {
                        $Item->markImportedOrigin($remote);
                    }
                    if ($Item instanceof Image || $Item instanceof Snapin) {
                        self::assertImportGroupsSeen($assocConfig['storagegroups'] ?? [], $rowVals['associations'] ?? '');
                    }
                    // The site the row names, else the importer's only one.
                    $namedSite = isset($assocConfig['site']) ?
                        self::importRowSite($assocConfig['site'], $rowVals['associations'] ?? '') :
                        0;
                    $rowSite = $namedSite ?: $importDefaultSite;
                    if ($rowSite > 0 ? self::saveInSite($Item, $siteNode, $rowSite) : $Item->save()) {
                        $Item->load();
                        // Only after the save, for the same reason as every
                        // other addMAC() caller: it writes the hostMAC rows
                        // at once with the id the object holds, and before
                        // save() an imported host holds none, so a CSV row
                        // carrying more than one mac failed the insertBatch
                        // foreign-key guard and aborted the import.
                        if ($isHost && count($macs ?: [])) {
                            try {
                                if ($Item->addUnreservedMacsOrRefuse((array)$macs)) {
                                    $rowWarnings[] = _('A MAC address is already in use and was not added');
                                }
                            } catch (\Exception $e) {
                                // The row fails as a whole, as it does for
                                // an owned MAC before the save (#4508).
                                $Item->removeHalfMade();
                                throw $e;
                            }
                        }
                        $rowSaved = true;
                        // Apply any associations (lenient: warn and skip
                        // unresolved references rather than failing the row).
                        // The item already has an id at this point.
                        if ($hasAssoc
                            && isset($rowVals['associations'])
                            && trim((string)$rowVals['associations']) !== ''
                        ) {
                            $assocWarnings = [];
                            $applied = self::applyAssociations(
                                $assocConfig,
                                $Item,
                                $rowVals['associations'],
                                $assocWarnings
                            );
                            if ($applied) {
                                $Item->save();
                                $Item->load();
                            }
                            foreach ($assocWarnings as &$assocWarning) {
                                $uploadErrors .= sprintf(
                                    "%s #%s: %s\n",
                                    _('Row'),
                                    $rowNum,
                                    $assocWarning
                                );
                                unset($assocWarning);
                            }
                        }
                        // #2867: the row named no site, so it went to the
                        // importer's only site, picked before the loop.
                        if ($rowSite > 0 && $namedSite < 1) {
                            $assigned = sprintf(
                                _('This row has no site that exists here; assigned %s'),
                                $importDefaultSiteName
                            );
                            if ($Item instanceof User) {
                                $siteNotes .= sprintf("%s #%s: %s\n", _('Row'), $rowNum, $assigned);
                            } else {
                                $rowWarnings[] = $assigned;
                            }
                        }
                        $defaultGroup = self::importDefaultStorageGroup($Item);
                        if ('' !== $defaultGroup) {
                            $rowWarnings[] = sprintf(
                                _('This row names no storage group that exists here; assigned %s'),
                                $defaultGroup
                            );
                        }
                        // Surface this row's lenient warnings: foreign keys
                        // that did not resolve, and a user with no password.
                        foreach ($rowWarnings as &$rowWarning) {
                            $uploadErrors .= sprintf(
                                "%s #%s: %s\n",
                                _('Row'),
                                $rowNum,
                                $rowWarning
                            );
                            unset($rowWarning);
                        }
                        $itemCap = strtoupper($this->childClass);
                        $event = sprintf(
                            '%s_IMPORT',
                            $itemCap
                        );
                        $arr = [
                            'data' => &$data,
                            $this->childClass => &$Item
                        ];
                        self::$HookManager->processEvent(
                            $event,
                            $arr
                        );
                        $numSuccess++;
                    } elseif ((int)$Item->get('id') > 0) {
                        // The item's row is written, but a later part of the
                        // save failed. The item is here, so it counts as
                        // imported (#3165). A host whose primary MAC does not
                        // store is here only when another request uses it:
                        // else it is removed, with id 0 (#4508).
                        // The steps after a full save (associations, the
                        // default site) did not run, so say what to do.
                        $numSuccess++;
                        $rowWarnings[] = _(
                            'The item was saved, but not completely (for a host, '
                            . 'its primary MAC). Delete it and import the row again.'
                        );
                        foreach ($rowWarnings as $rowWarning) {
                            $uploadErrors .= sprintf(
                                "%s #%s: %s\n",
                                _('Row'),
                                $rowNum,
                                $rowWarning
                            );
                        }
                    } else {
                        // Counted and named: a failed row with no line left
                        // the count and the list out of step (#3165).
                        $numFailed++;
                        $failLines .= sprintf(
                            "%s #%s: %s\n",
                            _('Row'),
                            $rowNum,
                            _('The row could not be saved')
                        );
                    }
                } catch (DuplicateKey $e) {
                    // Names the clashing fields, never the value (#2756).
                    $rowError = $e->sentence();
                } catch (\Exception $e) {
                    $rowError = self::errorSentence($e);
                }
                if (null !== $rowError) {
                    // In the transaction of a caller that can only roll back
                    // now, no later row can be stored (#4508).
                    self::_throwIfTransactionLost();
                    if ($Item instanceof Host && $Item->isKeptHalfMade()) {
                        // The new host is in the database all the same.
                        $rowSaved = true;
                        $rowError .= ' ' . $Item->keptHalfMadeText();
                    }
                    $line = sprintf(
                        "%s #%s: %s\n",
                        _('Row'),
                        $rowNum,
                        $rowError
                    );
                    if ($rowSaved) {
                        // The item is in the database: count it as imported,
                        // and report what went wrong after the save.
                        $numSuccess++;
                        $uploadErrors .= $line;
                    } elseif ($rowExists) {
                        $numAlreadExist++;
                        $existLines .= $line;
                    } else {
                        $numFailed++;
                        $failLines .= $line;
                    }
                }
                $data = $nextRow();
            }
            fclose($fh);
            if ($Item instanceof User && $numSuccess > 0 && '' !== Site::unsitedNote(true)) {
                $siteNotes .= _(
                    'The imported users are in no site. You cannot see them until '
                    . 'an administrator puts them in a site that you are in.'
                ) . "\n";
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'IMPORT_SUCCESS';
            // The counts first, then the rows that were not imported, then
            // the warnings on rows that were (#3165). Rows can succeed while
            // still carrying warnings, so the answer is a warning whenever
            // any section has content, not just when a whole row failed.
            $summary = sprintf(
                _('Imported: %d. Already exist: %d. Failed: %d.'),
                $numSuccess,
                $numAlreadExist,
                $numFailed
            ) . "\n";
            if ($numSuccess > 0 && !$remote && ($isHost || $isGroup)) {
                $summary .= _("Imported records are not shared until you confirm that they belong to this server.") . "\n";
            }
            $onlySiteNotes = '' === trim($failLines . $existLines . $uploadErrors);
            $sections = [
                _('Failed rows') => $failLines,
                _('Already exist') => $existLines,
                _('Warnings') => $onlySiteNotes ? '' : $uploadErrors . $siteNotes,
            ];
            $details = '';
            foreach ($sections as $heading => $lines) {
                if ('' !== trim($lines)) {
                    $details .= "\n" . $heading . ":\n" . $lines;
                }
            }
            $hasWarnings = '' !== $details;
            $notImported = $numFailed + $numAlreadExist;
            $body = [
                $hasWarnings ? 'warning' : 'msg' => (
                    $hasWarnings ?
                    $summary . $details :
                    _('All items imported successfully') . "\n" . $summary
                ),
                // #3731: "partially" is wrong when no row was imported.
                'title' => (
                    $notImported > 0 ?
                    (
                        0 === $numSuccess ?
                        _('Import Failed') :
                        _('Import Partially Succeeded')
                    ) :
                    (
                        $hasWarnings ?
                        _('Import Succeeded With Warnings') :
                        _('Import Succeeded')
                    )
                )
            ];
            if ($onlySiteNotes && '' !== $siteNotes) {
                $body['warning'] = $siteNotes;
            }
        } catch (\Exception $e) {
            // Not a refusal: the transaction of the caller is gone (#4508).
            self::_throwIfTransactionLost();
            // Every refusal in this import is the caller's: 400.
            list($code, $body) = self::importFailure($e, false);
            $hook = 'IMPORT_FAILED';
        }
        return [$code, $body];
    }
    /**
     * Confirm the selected host or group rows for Remote FOG export.
     *
     * @return void
     */
    protected function confirmPeerExportOrigin()
    {
        self::checkAuthAndCSRF();
        header('Content-Type: application/json');
        $title = _('Export origin');
        $type = strtolower($this->childClass);
        $ids = filter_input(INPUT_POST, 'ids', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
        try {
            $count = PeerExportOrigin::confirm($type, (array)$ids);
        } catch (\Exception $e) {
            $status = (int)$e->getCode();
            $known = in_array($status, [400, 403, 409], true);
            self::jsonSend(
                $known ? $status : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                (string)json_encode([
                    'error' => $known ? $e->getMessage() : _('Unable to confirm export ownership.'),
                    'title' => $title,
                ])
            );
        }
        self::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode([
            'msg' => sprintf(_('Confirmed %d records for export.'), $count),
            'title' => $title,
        ]));
    }

    /**
     * Raw attribute text that names the model column an edit input writes.
     *
     * The 409 of an edit save names each conflict by the model key
     * (conflicts[].field, the $databaseFields key), and the input names on
     * most pages differ from it (host `image` writes `imageID`). With this
     * attribute on the input, the page finds the input directly instead of
     * guessing from a value hash (#2748). Pass it in a helper's raw
     * attribute argument.
     *
     * @param string $key The $databaseFields key the input writes.
     *
     * @return string
     */
    public static function fogField(string $key): string
    {
        return ' data-fog-field="' . \Initiator::e($key) . '"';
    }
    /**
     * The fogField() attribute when $declare is true, else ''.
     *
     * For a form that the create page and the edit page share: the edit page
     * declares the key, and the create form emits no attribute (#2748).
     *
     * @param bool   $declare true on the edit page.
     * @param string $key     The $databaseFields key the input writes.
     *
     * @return string
     */
    public static function fogFieldIf(bool $declare, string $key): string
    {
        return $declare ? self::fogField($key) : '';
    }
    /**
     * Raw attribute text for an edit input that is not one model column.
     *
     * For a password confirm, a file upload, an "ignore" toggle, or a value
     * that is transformed, combined or inverted before it is written. The
     * page never matches a 409 conflict to such an input, and the ratchet
     * test lists each use so it is visible in review (#2748).
     *
     * @return string
     */
    public static function fogNoField(): string
    {
        return ' data-fog-no-field';
    }
    /**
     * Build select form in generic form.
     *
     * @param string $name           The name of the select item.
     * @param array  $items          The items to generate.
     * @param string $selected       The item to select.
     * @param bool   $useidsel       Use id of array as selector/value.
     * @param string $addClass       Add additional Classes.
     * @param bool   $addidtodisplay Add the id to the display.
     * @param string $extra          Raw attribute text for the select, such
     *                               as fogField('key'). Not escaped.
     *
     * @return string
     */
    public static function selectForm(
        $name,
        $items = [],
        $selected = '',
        $useidsel = false,
        $addClass = '',
        $addidtodisplay = false,
        $extra = ''
    ) {
        ob_start();
        printf(
            '<select class="form-control'
            . (
                $addClass ?
                " $addClass" :
                ''
            )
            . '" id="%s" name="%s"%s>'
            . '<option value="">- %s -</option>',
            $name,
            $name,
            $extra,
            _('Please select an option')
        );
        foreach ($items as $id => &$item) {
            printf(
                '<option value="%s"%s data-label="%s">%s</option>',
                (
                    $useidsel ?
                    \Initiator::e($id) :
                    \Initiator::e($item)
                ),
                (
                    $useidsel ? (
                        $id == $selected ?
                        ' selected' :
                        ''
                    ) : (
                        $item == $selected ?
                        ' selected' :
                        ''
                    )
                ),
                // Bare label, without the " - (id)" the picker adds below,
                // for anything echoing the choice rather than offering it.
                \Initiator::e($item),
                (
                    $addidtodisplay ?
                    \Initiator::e($item) . ' - (' . \Initiator::e($id) . ')' :
                    \Initiator::e($item)
                )
            );
            unset($item);
        }
        echo '</select>';
        return ob_get_clean();
    }
    /**
     * Displays "add" powermanagement item
     *
     * @param bool $ondemand Whether this is a cron or ondemand task.
     *
     * @return void
     */
    public function newPMDisplay($ondemand = false)
    {
        global $node;

        $action = filter_input(INPUT_POST, 'action');

        $labelClass = 'col-sm-3 col-form-label';

        // Neither form writes a column of the page's own object, so every
        // input opts out (#2748). The cron form writes a power management
        // row. The on-demand form fans out to the member hosts (Wake On LAN,
        // or one power management row each).
        $noField = self::fogNoField();
        $actionSelector = (new PowerManagementManager())->getActionSelect(
            $action,
            false,
            'action'
            . (int)$ondemand,
            $noField
        );

        if ($ondemand) {
            // New data
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'action' . (int)$ondemand,
                    _('Action')
                ) => $actionSelector
            ];

            self::$HookManager->processEvent(
                sprintf(
                    '%s_POWERMANAGEMENT_ONDEMAND_FIELDS',
                    strtoupper($this->node)
                ),
                [
                    'fields' => &$fields,
                    'obj' => $this->obj
                ]
            );
        } else {
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'action' . (int)$ondemand,
                    _('Action')
                ) => $actionSelector,
                self::makeLabel(
                    $labelClass,
                    'cronMin',
                    _('Schedule Power')
                ) => '<div class="fogcron"></div><br/>'
                . self::makeInput(
                    'col-sm-2 croninput cronmin',
                    'scheduleCronMin',
                    _('min'),
                    'text',
                    'cronMin',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    $noField
                )
                . self::makeInput(
                    'col-sm-2 croninput cronhour',
                    'scheduleCronHour',
                    _('hour'),
                    'text',
                    'cronHour',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    $noField
                )
                . self::makeInput(
                    'col-sm-2 croninput crondom',
                    'scheduleCronDOM',
                    _('day'),
                    'text',
                    'cronDom',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    $noField
                )
                . self::makeInput(
                    'col-sm-2 croninput cronmonth',
                    'scheduleCronMonth',
                    _('month'),
                    'text',
                    'cronMonth',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    $noField
                )
                . self::makeInput(
                    'col-sm-2 croninput crondow',
                    'scheduleCronDOW',
                    _('weekday'),
                    'text',
                    'cronDow',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    $noField
                ),
            ];

            self::$HookManager->processEvent(
                sprintf('%s_POWERMANAGEMENT_CRON_FIELDS', strtoupper($this->node)),
                [
                    'fields' => &$fields,
                    'obj' => $this->obj
                ]
            );
        }
        $rendered = self::formFields($fields);
        unset($fields);

        ob_start();
        echo self::makeFormTag(
            '',
            $node
            . '-powermanagement-'
            . ($ondemand ? 'instant' : 'cron')
            . '-form',
            self::makeTabUpdateURL(
                $node . '-powermanagement',
                \Initiator::e($this->obj->get('id'))
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo $rendered;
        echo self::makeInput(
            '',
            'pmadd' . ($ondemand ? 'od' : ''),
            '',
            'hidden',
            '',
            '1',
            false,
            false,
            -1,
            -1,
            $noField
        );
        echo '</form>';
        return ob_get_clean();
    }
    /**
     * Index page is already common, but other pages
     * might want to do similar after minor changes. This allows
     * it to happen.
     *
     * @param bool        $delNeeded If we need to be able to delete items.
     * @param bool|string $storage   If storage, set node or group.
     * @param bool        $actionbox If we need to label as action box.
     *
     * @return void
     */
    public function indexDivDisplay(
        $delNeeded = false,
        $storage = false,
        $actionbox = false
    ) {
        global $node;
        global $sub;
        ob_start();
        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        // Render does not need echo, it's rendering.
        $this->render(12);
        echo '</div>';
        if ($sub == 'list' || !trim($sub)) {
            // Maybe we should make this part a variable and call a method.
            // That method would allow plugins and hooks to generate/remove buttons
            // where/as necessary. As well as simplify our coding needs.
            // I forgot we have no need for "search" anymore?
            echo '<div class="card-footer">';
            if ($node == 'host') {
                // Some generalized button generator code here.
            } else {
                // Some generalized button generator code here.
            }
            // Hook -> process event.
            echo '</div>';
        }
        echo '</div>';
        $items = ob_get_clean();

        // This is where the index div displays, as you know.
        //
        // From the point where list/search table displays comes from the render(12)
        // buttons are built into the "process" which render calls and echos.
        self::$HookManager->processEvent(
            'INDEX_DIV_DISPLAY_CHANGE',
            [
                'items' => &$items,
                'childClass' => &$this->childClass,
                'main' => &$this,
                'delNeeded' => &$delNeeded
            ]
        );
        echo $items;
    }
    /**
     * Build our form elements.
     *
     * @param mixed $fields The fields to use to generate our forms.
     *
     * @return string
     */
    public static function formFields($fields)
    {
        ob_start();
        foreach ($fields as $field => &$input) {
            echo '<div class="row mb-3">';
            echo $field;
            echo '<div class="col-sm-9">';
            echo $input;
            echo '</div>';
            echo '</div>';
            unset($field, $input);
        }
        return ob_get_clean();
    }
    /**
     * Build a striped table.
     *
     * @param array $fields The fields to build the array from.
     *
     * @return string
     */
    public static function stripedTable($fields)
    {
        ob_start();
        foreach ($fields as $field => &$input) {
            echo '<tr>';
            echo '<th class="text-center">';
            echo $field;
            echo '</th>';
            echo '<th>';
            echo $input;
            echo '</th>';
            echo '</tr>';
            unset($field, $input);
        }
        return ob_get_clean();
    }
    /**
     * Build our nav-tabs elements.
     *
     * @param mixed      $tabData The tabs we are going to build out.
     * @param int|object|bool $obj The object to pass in, -1 = current node + id.
     *                            Anything falsy means there is no object, which
     *                            skips the hook and plugin-injection blocks --
     *                            that is what a report passes, having no entity
     *                            for a plugin tab to attach to. false is the
     *                            value callers actually use for that, so it is
     *                            in the type: three pages passed it against a
     *                            declared int|object and two of them carried a
     *                            baselined error for saying so.
     * @param string     $open    The id of the tab to open. The first tab opens
     *                            when this is '' or names no tab.
     * @param string     $list    The title of a list. With it, the tabs are a
     *                            list on the left, as on an Overview page.
     *
     * @return string
     */
    public static function tabFields($tabData, $obj = -1, $open = '', $list = '')
    {
        // Allow commonized tab data hooks.
        global $node;
        global $id;
        global $sub;
        // Every tab of an edit page posts to sub=edit, so a user whom that
        // post refuses gets no commit button. Restored at the end, because a
        // tab can render tabs of its own.
        $wasLocked = self::$_editLocked;
        self::$_editLocked = $wasLocked || (
            'edit' === $sub
            && !Authorization::can(
                Authorization::resolvePagePermission($node, 'edit', true)
            )
        );
        // Set the obj to the current node and id field if
        // -1 is the value
        if ($obj === -1) {
            $obj = self::getClass($node, $id);
        }
        if ($obj) {
            self::$HookManager->processEvent(
                'TABDATA_HOOK',
                [
                    'tabData' => &$tabData,
                    'obj' => &$obj
                ]
            );
            if (!$obj->pluginsTabData) {
                $obj->pluginsTabData = [];
            }
            self::$HookManager->processEvent(
                'PLUGINS_INJECT_TABDATA',
                [
                    'pluginsTabData' => &$obj->pluginsTabData,
                    'obj' => &$obj
                ]
            );

            if (count($obj->pluginsTabData ?: [])) {
                $tabData[] = [
                    'tabs' => [
                        'name' => _('Plugins'),
                        'tabData' => $obj->pluginsTabData
                    ]
                ];
            }
        }

        ob_start();
        $activeId = '';
        foreach ('' === $open ? [] : $tabData as $entry) {
            $tabs = $entry['tabs']['tabData'] ?? [$entry];
            if (in_array($open, array_column($tabs, 'id'), true)) {
                $activeId = $open;
            }
        }
        if ('' !== $list) {
            // A group of tabs (the plugins) has no menu here: its tabs are
            // items of the list too.
            $items = [];
            foreach ($tabData as $entry) {
                $items = array_merge($items, $entry['tabs']['tabData'] ?? [$entry]);
            }
            $activeId = $activeId ?: ($items[0]['id'] ?? '');
            echo '<div class="row row-gap-3 fog-tab-list">';
            echo '<div class="col-lg-auto">';
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header"><h4 class="card-title">'
                . \Initiator::e($list) . '</h4></div>';
            echo '<div class="card-body p-2">';
            echo '<div class="list-group list-group-flush" role="tablist" aria-orientation="vertical">';
            foreach ($items as $item) {
                $isActive = ($activeId === $item['id']);
                echo '<a class="list-group-item list-group-item-action d-flex'
                    . ' justify-content-between align-items-center gap-3'
                    . ($isActive ? ' active' : '')
                    . '" href="#' . $item['id']
                    . '" data-bs-toggle="tab" role="tab" aria-selected="'
                    . ($isActive ? 'true' : 'false') . '">'
                    . $item['name'] . '</a>';
            }
            echo '</div></div></div></div>';
            echo '<div class="col-lg">';
        }
        echo '<div class="card card-primary card-outline">';
        // The list is in place of this row.
        $row = '' === $list ? $tabData : [];
        echo '' === $list
            ? '<div class="card-header p-0 border-bottom-0">'
                . '<ul class="nav nav-tabs" role="tablist">'
            : '';
        foreach ($row as &$entry) {
            if (isset($entry['tabs'])) {
                $name = $entry['tabs']['name'];
                echo '<li class="nav-item dropdown">';
                echo '<a class="nav-link dropdown-toggle" data-bs-toggle="dropdown" href="#" role="button">';
                echo $name;
                echo '</a>';
                echo '<ul class="dropdown-menu">';
                $tabs = $entry['tabs']['tabData'];
                foreach ($tabs as &$tab) {
                    $name = $tab['name'];
                    $ident = $tab['id'];
                    if (empty($activeId)) {
                        $activeId = $ident;
                    }
                    $isActive = ($activeId === $ident);
                    echo '<li>';
                    echo '<a class="dropdown-item'
                        . ($isActive ? ' active' : '')
                        . '" href="#'
                        . $ident
                        . '" data-bs-toggle="tab" role="tab" aria-selected="'
                        . ($isActive ? 'true' : 'false')
                        . '">'
                        . $name
                        . '</a>';
                    echo '</li>';
                    unset($tab);
                }
                echo '</ul>';
                echo '</li>';
            } else {
                $name = $entry['name'];
                $ident = $entry['id'];
                if (empty($activeId)) {
                    $activeId = $ident;
                }
                $isActive = ($activeId === $ident);
                echo '<li class="nav-item">';
                echo '<a class="nav-link'
                    . ($isActive ? ' active' : '')
                    . '" href="#'
                    . $ident
                    . '" data-bs-toggle="tab" role="tab" aria-selected="'
                    . ($isActive ? 'true' : 'false')
                    . '">'
                    . $name
                    . '</a>';
                echo '</li>';
            }
            unset($entry);
        }
        echo '' === $list ? '</ul></div>' : '';
        echo '<div class="card-body">';
        echo '<div class="tab-content">';
        foreach ($tabData as &$entry) {
            if (isset($entry['tabs'])) {
                $tabs = $entry['tabs']['tabData'];
                foreach ($tabs as &$tab) {
                    $generator = $tab['generator'];
                    $name = $tab['name'];
                    $ident = $tab['id'];
                    $isActive = ($activeId === $ident);
                    echo '<div id="'
                        . $ident
                        . '" class="tab-pane fade'
                        . ($isActive ? ' show active' : '')
                        . '" role="tabpanel">';
                    if (is_callable($generator)) {
                        $generator();
                    }
                    echo '</div>';
                    unset($tab);
                }
            } else {
                $generator = $entry['generator'];
                $name = $entry['name'];
                $ident = $entry['id'];
                $isActive = ($activeId === $ident);
                echo '<div id="'
                    . $ident
                    . '" class="tab-pane fade'
                    . ($isActive ? ' show active' : '')
                    . '" role="tabpanel">';
                if (is_callable($generator)) {
                    $generator();
                }
                echo '</div>';
            }
            unset($entry);
        }
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '' === $list ? '' : '</div></div>';
        // #2693: what this page showed, as keyed hashes, for the edit POST
        // to send back. Never a value: the fields include tokens and
        // passwords. fog.common.js adds it to a sub=edit POST for this node
        // and id. JSON_HEX_* keep the data out of the markup.
        if ($obj instanceof FOGController
            && (int)$obj->get('id') > 0
            && $obj->wasFound()
        ) {
            $data = $obj->editBaselineData();
            if (count($data['fields']) || count($data['lists'] ?? [])) {
                echo '<script type="application/json" id="fog-edit-base"'
                    . ' data-node="' . \Initiator::e($node) . '"'
                    . ' data-id="' . (int)$obj->get('id') . '">'
                    . json_encode(
                        $data,
                        JSON_HEX_TAG | JSON_HEX_AMP
                        | JSON_HEX_APOS | JSON_HEX_QUOT
                    )
                    . '</script>';
            }
        }
        self::$_editLocked = $wasLocked;
        return ob_get_clean();
    }
    /**
     * Function passes so we can have
     * a paged version of universal searching.
     *
     * @return string
     */
    public function unisearch()
    {
        header('Content-type: application/json');
        $search = filter_input(INPUT_POST, 'search');
        if (!$search) {
            $search = filter_input(INPUT_GET, 'search');
        }
        Route::unisearch($search, 5);
    }
    /**
     * Resolve the two inventory tag labels as plain text in field order.
     *
     * @param array{string, string}|null $defaults Translated defaults for other views.
     *
     * @return array{string, string}
     */
    public static function otherTagLabels(?array $defaults = null): array
    {
        $defaults = $defaults ?? [_('Other Tag #1'), _('Other Tag #2')];
        [$first, $second] = (array) self::getSetting([
            'FOG_OTHER_TAG_1_LABEL',
            'FOG_OTHER_TAG_2_LABEL',
        ]);
        $first = trim((string) $first);
        $second = trim((string) $second);

        return [
            $first === '' ? $defaults[0] : $first,
            $second === '' ? $defaults[1] : $second,
        ];
    }
    /**
     * Makes a label element.
     *
     * @param string $class The class to give the label.
     * @param string $id    The "fog" identifier.
     * @param string $str   What the label displays as its string.
     * @param string $extra Any extra attributes to append.
     *
     * @return string
     */
    public static function makeLabel(
        $class,
        $id,
        $str,
        $extra = ''
    ) {
        return '<label class="'
            . $class
            . '"'
            . ($id !== '' && $id !== null ? ' for="' . $id . '"' : '')
            . ($extra ? " $extra" : '')
            . '>'
            . $str
            . '</label>';
    }
    /**
     * The names of the boot file roles, in the language of the user.
     *
     * @return string[] role => name
     */
    public static function bootRoleLabels(): array
    {
        return [
            self::BOOT_ROLE_KERNEL => _('FOS Kernel'),
            self::BOOT_ROLE_INIT => _('FOS Init'),
            self::BOOT_ROLE_PAYLOAD => _('Boot Payload')
        ];
    }
    /**
     * What a file in the FOS boot directory is FOR.
     *
     * A FOS Kernel boots the imaging environment; a FOS Init is the initramfs
     * it boots with; a Boot Payload is something the boot menu can chain but
     * which does not boot FOS (memdisk, memtest.bin, grub.exe, refind*.efi);
     * anything else sharing that directory is Unclassified.
     */
    const BOOT_ROLE_KERNEL = 'kernel';
    const BOOT_ROLE_INIT = 'init';
    const BOOT_ROLE_PAYLOAD = 'payload';
    const BOOT_ROLE_OTHER = 'unclassified';
    /**
     * The files of a FOS release by role, each with the short name of its
     * architecture.
     *
     * @var array
     */
    const FOS_FILES = [
        self::BOOT_ROLE_KERNEL => ['arm_Image' => 'arm64', 'bzImage' => '64', 'bzImage32' => '32'],
        self::BOOT_ROLE_INIT => ['arm_init.cpio.gz' => 'arm64', 'init.xz' => '64', 'init_32.xz' => '32']
    ];
    /**
     * Every bootFile row, keyed by filename, loaded at most once per request.
     *
     * bootFileInfo() is called once per file in the boot directory, and a
     * listing walks the whole directory -- so a lookup per file is a query
     * per file, twice over on a host form that asks for kernels and then for
     * inits. One query answers all of them.
     *
     * null means "not loaded yet", which is not the same as an empty map: a
     * server with no rows yet must not be re-queried once per file.
     *
     * @var array|null
     */
    private static $_bootFileRows = null;
    /**
     * Picker value meaning "I will type the name myself".
     *
     * Not a filename any filesystem would produce, and matched literally by
     * fog.common.js -- change it in both places or in neither.
     */
    const BOOT_MANUAL_VALUE = '__fog_manual__';
    /**
     * The FOS release file that a boot file is, or is a backup copy of.
     *
     * An update leaves the outgoing file beside the new one, named for its
     * release: bzImage.20260806-111046, or bzImage.prev when the release is
     * not known (restorePreservedCustomizations() in the installer).
     *
     * @param string $name filename in the boot directory
     *
     * @return string a file name of FOS_FILES, or '' for a file of another name
     */
    public static function fosFileOf($name)
    {
        foreach (array_keys(array_merge(...array_values(self::FOS_FILES))) as $file) {
            if ($name === $file || 0 === strpos($name, $file . '.')) {
                return $file;
            }
        }

        return '';
    }
    /**
     * The files that are backup copies and that nothing boots.
     *
     * A copy that a boot setting or a host names is active, not a backup.
     *
     * @param array $names filenames in the boot directory
     *
     * @return array the names of the backup copies
     */
    public static function backupBootFiles(array $names)
    {
        $copies = array_filter($names, function ($name) {
            return !in_array(self::fosFileOf($name), ['', $name], true);
        });
        if (!$copies) {
            return [];
        }
        try {
            return array_values(array_diff($copies, BootFileProbe::namesInUse()));
        } catch (\Throwable $e) {
            // Unknown use: set nothing apart, so no active file is hidden.
            return [];
        }
    }
    /**
     * Decides what a boot directory file is, by reading it.
     *
     * Deciding by NAME is what put memdisk, memtest.bin and grub.exe in the
     * Host Kernel dropdown: there was no positive test for a kernel, only
     * "an init looks like this, so everything else is a kernel". A blacklist
     * of extensions cannot be completed either -- an old backup script
     * leaving refind.efi.new behind defeats it -- and a hand-compiled kernel
     * under any name has to keep working.
     *
     * So read the file instead. The tests are exact and cost one 4KiB read
     * rather than a scan of a 50MB image:
     *
     * - x86/x86_64: 'HdrS', the Linux setup header's own magic, at 0x202.
     * - arm64: 'ARMd', the Image header's magic, at 0x38.
     *
     * grub.exe and memdisk are PE binaries too, so a PE check alone could not
     * separate them from an EFI-stub kernel; these two can.
     *
     * Note what is deliberately NOT excluded by name: only FOG's own web
     * assets that share this directory, and the .unsigned working files
     * _resignKernels() leaves behind. Everything else that is neither kernel
     * nor init is a payload, because memtest.bin and memdisk are raw images
     * with no magic to match on and FOG_MEMTEST_KERNEL legitimately points at
     * them.
     *
     * @param string $path full path to the file
     *
     * @return string one of the BOOT_ROLE_* constants
     */
    public static function bootFileRole($path)
    {
        if (!is_file($path) || !is_readable($path)) {
            return self::BOOT_ROLE_OTHER;
        }
        $name = basename($path);
        if (preg_match('/\.(unsigned|php|png|jpe?g|gif|svg|css|js|conf)$/i', $name)) {
            return self::BOOT_ROLE_OTHER;
        }
        $head = self::readMagic($path, 4096);
        if ($head === '') {
            return self::BOOT_ROLE_OTHER;
        }
        if (self::_looksLikeInit($head)) {
            // A compressed tar (arm_dtbs.tar.gz) has the magic of an init and
            // is no init, and nothing boots it.
            return self::_isGzipTar($head)
                ? self::BOOT_ROLE_OTHER
                : self::BOOT_ROLE_INIT;
        }
        if (self::_looksLikeKernel($head)) {
            /**
             * Memtest86+ 6.0 and later is built to boot like a kernel: MZ, a
             * real PE header, HdrS and boot protocol 0x020c, so every header
             * test above passes. Its version banner is what gives it away --
             * "Memtest86+ v8.10", where a Linux kernel's banner starts with
             * its release number. A banner that is present and is not a
             * Linux release makes the file a payload. No banner at all
             * stays a kernel, so a hand-built image is not refused for it.
             */
            if (!self::_bannerIsLinuxRelease(self::bootFileKernelVersion($path))) {
                return self::BOOT_ROLE_PAYLOAD;
            }
            return self::BOOT_ROLE_KERNEL;
        }
        /**
         * A payload is something the boot menu can CHAIN. Plain text is not,
         * whatever it is called. The extension list above catches
         * refind.conf, but a real server had refind.conf.new left by an old
         * backup script -- the same shape as the refind.efi.new that
         * started all this -- and a config file offered as a bootable
         * payload is the same class of wrong, just quieter.
         */
        if (self::_looksLikeText($head)) {
            return self::BOOT_ROLE_OTHER;
        }

        return self::BOOT_ROLE_PAYLOAD;
    }
    /**
     * True when a setup-header version banner can belong to a Linux kernel.
     *
     * Linux writes its release first ("6.18.65 (runner@...) #1 SMP ...").
     * An empty banner is accepted: it means the header carries none, which
     * says nothing against the file being a kernel.
     *
     * @param string $banner value from bootFileKernelVersion()
     *
     * @return bool
     */
    private static function _bannerIsLinuxRelease($banner)
    {
        return '' === $banner || 1 === preg_match('/^\d+\.\d+/', $banner);
    }
    /**
     * True when a gzip stream holds a tar archive.
     *
     * An initramfs is a cpio archive, which the kernel can unpack. It cannot
     * unpack a tar. A tar writes "ustar" at offset 257 of its first header.
     * Without zlib this answers false, and the file keeps the init role.
     *
     * @param string $head leading bytes of the file
     *
     * @return bool
     */
    private static function _isGzipTar($head)
    {
        if (0 !== strpos($head, "\x1f\x8b") || !function_exists('inflate_init')) {
            return false;
        }
        // The stream is cut off after $head, so this is a partial inflate.
        $out = @inflate_add(inflate_init(ZLIB_ENCODING_GZIP), $head);

        return is_string($out) && substr($out, 257, 5) === 'ustar';
    }
    /**
     * True when a stored row predates a later role rule.
     *
     * Rows written before bootFileRole() learned that Memtest86+ is a
     * payload hold role=kernel for mt86plus_*, and rows written before it
     * learned that a compressed tar is no init hold role=init for
     * arm_dtbs.tar.gz. Between installs the file does not change. Its size
     * and mtime still match the row. So the row keeps the wrong role until
     * the next install rewrites the file.
     *
     * The banner is read from the file, not from the row: the row's
     * kernelVersion falls back to the `version` xattr when the header has
     * no banner, so it can be non-numeric on a genuine kernel. Testing the
     * row would then re-inspect that kernel on every render.
     *
     * @param object $row  the stored bootFile record
     * @param string $path full path to the file
     *
     * @return bool
     */
    private static function _storedRoleIsStale($row, $path)
    {
        $role = (string)$row->get('role');
        if (self::BOOT_ROLE_INIT === $role) {
            return self::_isGzipTar(self::readMagic($path, 4096));
        }

        return self::BOOT_ROLE_KERNEL === $role
            && !self::_bannerIsLinuxRelease(
                self::bootFileKernelVersion($path)
            );
    }
    /**
     * True when $head is plainly text rather than an image of any kind.
     *
     * A NUL byte settles it immediately: no text file has one, and every
     * boot payload does within the first few hundred bytes. The printable
     * test then covers a short file that happens to have no NUL yet.
     *
     * @param string $head leading bytes of the file
     *
     * @return bool
     */
    private static function _looksLikeText($head)
    {
        if (false !== strpos($head, "\0")) {
            return false;
        }

        return 0 === preg_match('/[^\x09\x0a\x0d\x20-\x7e]/', $head);
    }
    /**
     * True when $head carries a Linux kernel image's own header magic.
     *
     * @param string $head leading bytes of the file
     *
     * @return bool
     */
    private static function _looksLikeKernel($head)
    {
        /**
         * arm64 first: an Image has no setup header at all. Its header magic
         * is 0x644d5241 at 0x38, the bytes 'ARMd'. An arm64 kernel is also a
         * PE image when built with EFI stub support, so this is checked in
         * its own right rather than inferred from MZ.
         */
        if (substr($head, 0x38, 4) === 'ARMd') {
            return true;
        }
        // x86/x86_64: the setup header's own magic, four bytes at 0x202.
        if (substr($head, 0x202, 4) !== 'HdrS') {
            return false;
        }
        /**
         * HdrS is necessary and NOT sufficient, which the first version of
         * this got wrong. Measured against a real service/ipxe:
         *
         *   file          MZ   HdrS  protocol  PE header
         *   bzImage       yes  yes   0x020f    yes
         *   bzImage32     yes  yes   0x020f    yes
         *   grub.exe      yes  yes   0x0203    NO
         *   memdisk       NO   yes   0x0203    NO
         *
         * grub4dos and syslinux's memdisk are built to be loaded the way a
         * kernel is loaded, so they carry a setup header and even a version
         * banner -- memdisk reports "MEMDISK 3.86 2010-04-01" and grub.exe
         * reports "2.6.13.1 (mdv@localhost)". On HdrS alone both were
         * classified as FOS Kernels, which is most of the bug this whole
         * change set is about.
         *
         * Two independent things separate them, and either is enough:
         *
         * A GENUINE PE header. Every FOS kernel is an EFI-stub image on all
         * three architectures -- kernelfetch() already refuses a download
         * that is not MZ for that reason -- and neither grub.exe nor memdisk
         * has one. grub.exe is MZ with no PE at e_lfanew; memdisk is not
         * even MZ.
         *
         * Or a BOOT PROTOCOL from this decade. The field at 0x206 is 0x020f
         * on the real kernels and 0x0203 on both impostors, which is a
         * 2003-era protocol no FOS kernel has ever spoken. 0x020c is Linux
         * 3.8, comfortably below the oldest kernel FOS has shipped.
         *
         * OR rather than AND, so a hand-compiled kernel built without
         * CONFIG_EFI_STUB is still recognized on its protocol version.
         */
        if (self::_hasPeHeader($head)) {
            return true;
        }
        $proto = @unpack('v', substr($head, 0x206, 2));

        return is_array($proto)
            && !empty($proto[1])
            && (int)$proto[1] >= 0x020c;
    }
    /**
     * True when $head is a real PE image, not merely an MZ stub.
     *
     * MZ on its own means almost nothing -- every DOS-era executable starts
     * with it, grub.exe included. The PE signature sits at the offset the
     * DOS header records at 0x3c, and that indirection is the part a check
     * for 'MZ' misses.
     *
     * @param string $head leading bytes of the file
     *
     * @return bool
     */
    private static function _hasPeHeader($head)
    {
        if (0 !== strpos($head, 'MZ')) {
            return false;
        }
        $at = @unpack('V', substr($head, 0x3c, 4));
        if (!is_array($at) || empty($at[1])) {
            return false;
        }
        $at = (int)$at[1];
        // Inside what was read, and past the DOS header it points from.
        if ($at < 4 || $at > strlen($head) - 4) {
            return false;
        }

        return substr($head, $at, 4) === "PE\0\0";
    }
    /**
     * True when $head carries an initramfs archive or compression magic.
     *
     * FOS ships init.xz and arm_init.cpio.gz, but a hand-built initramfs may
     * use any compressor the kernel can unpack, so accept those too rather
     * than pinning the two names FOG happens to download.
     *
     * @param string $head leading bytes of the file
     *
     * @return bool
     */
    private static function _looksLikeInit($head)
    {
        $magics = [
            "\xfd" . '7zXZ' . "\x00",
            "\x1f\x8b",
            "\x28\xb5\x2f\xfd",
            "\x04\x22\x4d\x18",
            'BZh',
            "\x5d\x00\x00",
            "\x89" . 'LZO',
            '070701',
            '070702',
            '070707',
            "\xc7\x71",
        ];
        foreach ($magics as $magic) {
            if (0 === strpos($head, $magic)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Reads a kernel image's own version banner, or '' when it has none.
     *
     * The x86 setup header records where its version string lives: a 16-bit
     * offset at 0x20e, relative to 0x200. That is exact, so there is no
     * scanning and no guessing.
     *
     * arm64 Image has no equivalent field, so this answers '' there. A caller
     * displaying this must say the version is unavailable rather than
     * inventing one; reporting a wrong version is worse than reporting none.
     *
     * @param string $path full path to the file
     *
     * @return string e.g. '6.6.30 (fos@buildroot) #1 SMP', or ''
     */
    public static function bootFileKernelVersion($path)
    {
        $head = self::readMagic($path, 4096);
        if (substr($head, 0x202, 4) !== 'HdrS') {
            return '';
        }
        $at = @unpack('v', substr($head, 0x20e, 2));
        if (!is_array($at) || empty($at[1])) {
            return '';
        }
        $at = $at[1] + 0x200;
        $bytes = self::readMagic($path, $at + 512);
        if (strlen($bytes) <= $at) {
            return '';
        }
        $parts = explode("\x00", substr($bytes, $at, 512), 2);
        $ver = trim($parts[0]);
        /**
         * Refuse anything not plainly printable. A bad offset lands in the
         * middle of the compressed image, and rendering that as a version
         * would be worse than saying nothing.
         */
        if ($ver === '' || preg_match('/[^\x20-\x7e]/', $ver)) {
            return '';
        }
        return $ver;
    }
    /**
     * Reads one extended attribute, and says why when it cannot.
     *
     * PHP has no xattr reader. The PECL extension is absent on every server
     * this runs on and this codebase has never used it, so the FOS release
     * tag -- which exists only as an xattr -- can be reached no other way
     * than by running `attr`.
     *
     * That is exactly the call that fails invisibly today. status/kernelvers
     * runs `attr -g` through shell_exec, discards stderr, and renders an
     * empty result as `Unknown`, so at least seven different causes arrive
     * looking identical: no attr binary, SELinux refusing httpd_t the exec,
     * a mount without user_xattr, the attribute genuinely never set, a
     * permissions failure, disabled shell functions, and a parse artifact
     * from omitting -q. An admin cannot act on any of them.
     *
     * So this captures stderr and the exit status and answers with a reason.
     * -q is passed, which the old call site omitted: without it `attr -g`
     * prints a header line before the value and `tail -n1` has to guess.
     *
     * @param string $path full path to the file
     * @param string $attr attribute name, e.g. 'tag_name'
     *
     * @return array ['value' => string, 'reason' => string]
     */
    public static function bootFileXattr($path, $attr)
    {
        $none = function ($why) {
            return ['value' => '', 'reason' => $why];
        };
        if (!is_file($path) || !is_readable($path)) {
            return $none(_('the file cannot be read'));
        }
        if (!function_exists('proc_open')) {
            return $none(_('the web server may not run external commands'));
        }
        $cmd = sprintf(
            'attr -q -g %s %s',
            escapeshellarg($attr),
            escapeshellarg($path)
        );
        $pipes = [];
        $proc = @proc_open(
            $cmd,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            return $none(_('the web server may not run external commands'));
        }
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $value = trim(trim(trim($out), '"'));
        if ($value !== '') {
            return ['value' => $value, 'reason' => ''];
        }
        /**
         * Every branch below is a DIFFERENT operational problem with a
         * different fix, which is the whole reason for reading stderr rather
         * than treating empty output as one answer.
         */
        if (127 === $code || false !== stripos($err, 'not found')) {
            return $none(_('attr is not installed on this server'));
        }
        if (false !== stripos($err, 'not supported')) {
            return $none(_('this filesystem does not carry extended attributes'));
        }
        if (false !== stripos($err, 'permission')) {
            return $none(_('the web server may not read this file'));
        }
        if (false !== stripos($err, 'no such attribute')
            || false !== stripos($err, 'no data available')
            || 0 === $code
        ) {
            return $none(_('not recorded on this file'));
        }

        return $none(
            $err !== ''
            ? trim($err)
            : _('attr could not be run -- SELinux may be denying it')
        );
    }
    /**
     * Everything known about one boot directory file, cached.
     *
     * The filesystem is the inventory: existence, size and mtime are read
     * here, live, every time. The bootFile row is consulted for what reading
     * the directory cannot answer, and is rewritten whenever the stat has
     * moved -- so a kernel copied in by hand is picked up on the next
     * listing and one deleted by hand simply stops appearing.
     *
     * Two of the three cached values are caches in the ordinary sense: role
     * and version come out of the file's own bytes and could be re-read at
     * any time. The release tag is not. It may be permanently unreadable on
     * this server (see bootFileXattr), so it is stored the first time it can
     * be read at all and served from the row afterward -- a stored tag is
     * never discarded because a later read failed.
     *
     * On a storage node the checksum is '' for a file that no record matches.
     *
     * @param string $path     full path to the file
     * @param bool   $readOnly inspect the file and existing cache only
     *
     * @return array
     */
    public static function bootFileInfo($path, $readOnly = false)
    {
        $name = basename($path);
        $stat = @stat($path);
        if ($stat === false || ($readOnly && !is_readable($path))) {
            return [
                'name' => $name,
                'exists' => false,
                'role' => self::BOOT_ROLE_OTHER,
                'size' => 0,
                'mtime' => 0,
                'checksum' => '',
                'kernelVersion' => '',
                'releaseTag' => '',
                'tagReason' => _('the file cannot be read'),
                'pinned' => false
            ];
        }
        $size = (int)$stat['size'];
        $notRecorded = _('not recorded in the boot file inventory');
        /**
         * mtime, not ctime. The old panel used ctime and reported every
         * file's "Installed Date" as the date of the last install, because
         * restorePreservedCustomizations() chowns the whole directory on
         * every run and that moves ctime on files it did not touch.
         */
        $mtime = (int)$stat['mtime'];

        $row = self::_bootFileRow($name);
        $fresh = (
            $row
            && (int)$row->get('size') === $size
            && (int)self::_stampToTime($row->get('mtime')) === $mtime
            && !self::_storedRoleIsStale($row, $path)
        );
        if ($fresh) {
            $tagValue = trim((string)$row->get('releaseTag'));
            $tagReason = '';
            if ('' === $tagValue && $readOnly) {
                $tagReason = $notRecorded;
            } elseif ('' === $tagValue) {
                /**
                 * No stored tag, so ask again rather than reporting a
                 * remembered failure. Two reasons, and both matter:
                 *
                 * the REASON is current-state information -- "attr is not
                 * installed on this server" stops being true the moment
                 * somebody installs it, and telling an admin a stale cause
                 * is how this panel became useless in the first place;
                 *
                 * and it self-heals. A server that could not read the tag
                 * yesterday and can today picks it up on the next listing
                 * without waiting for the file to change.
                 *
                 * This costs one attr call per file that has no tag, and
                 * nothing at all for a file that has one -- which is the
                 * common case on any server where the read works.
                 */
                $again = self::bootFileXattr($path, 'tag_name');
                if ('' !== $again['value']) {
                    $tagValue = $again['value'];
                    self::_bootFileStore($row, ['releaseTag' => $tagValue]);
                } else {
                    $tagReason = $again['reason'];
                }
            }

            return [
                'name' => $name,
                'exists' => true,
                'role' => (string)$row->get('role'),
                'size' => $size,
                'mtime' => $mtime,
                'checksum' => (string)$row->get('checksum'),
                'kernelVersion' => (string)$row->get('kernelVersion'),
                'releaseTag' => $tagValue,
                'tagReason' => $tagReason,
                'pinned' => (bool)(int)$row->get('pinned')
            ];
        }

        $role = self::bootFileRole($path);
        $version = self::bootFileKernelVersion($path);
        if ($readOnly) {
            // Stale records cannot identify the current init or release, and
            // the version overview must never run attr or update the cache.
            return [
                'name' => $name,
                'exists' => true,
                'role' => $role,
                'size' => $size,
                'mtime' => $mtime,
                'checksum' => '',
                'kernelVersion' => $version,
                'releaseTag' => '',
                'tagReason' => $notRecorded,
                'pinned' => (bool)($row ? (int)$row->get('pinned') : 0)
            ];
        }
        $tag = self::bootFileXattr($path, 'tag_name');
        /**
         * An init records its Buildroot version under `version` where a
         * kernel records the kernel version, and a kernel's own banner is
         * more trustworthy than the xattr -- an in-place overwrite leaves
         * FOG's old xattrs on the admin's file, so the xattr can be
         * confidently wrong where the bytes cannot.
         */
        if ('' === $version) {
            $version = self::bootFileXattr($path, 'version')['value'];
        }
        $keptTag = $tag['value'];
        if ('' === $keptTag && $row) {
            $keptTag = (string)$row->get('releaseTag');
        }
        // The checksum is for the record, and a storage node saves none (#4184).
        // Without this a node reads each whole file at every view of its page.
        $checksum = NodeWrites::active() ? '' : (string)@hash_file('sha256', $path);

        self::_bootFileStore(
            $row,
            [
                'name' => $name,
                'size' => $size,
                /**
                 * Written and read back in UTC, explicitly. These two
                 * columns are a cache KEY, not a display value: they are
                 * only ever compared against a fresh stat, so the write and
                 * the read have to agree with each other whatever the
                 * server's zone and the viewer's zone happen to be. Format
                 * through the display zone and parse back through the
                 * default one, and the comparison fails on any server where
                 * those differ -- which would not break anything visibly, it
                 * would just silently re-read every file on every render and
                 * make the cache pointless. The date a human sees is
                 * formatted from the live stat, not from here.
                 */
                'mtime' => gmdate('Y-m-d H:i:s', $mtime),
                'checksum' => $checksum,
                'role' => $role,
                'kernelVersion' => $version,
                'releaseTag' => $keptTag,
                'inspected' => gmdate('Y-m-d H:i:s')
            ]
        );

        return [
            'name' => $name,
            'exists' => true,
            'role' => $role,
            'size' => $size,
            'mtime' => $mtime,
            'checksum' => $checksum,
            'kernelVersion' => $version,
            'releaseTag' => $keptTag,
            'tagReason' => ('' === $keptTag ? $tag['reason'] : ''),
            'pinned' => (bool)($row ? (int)$row->get('pinned') : 0)
        ];
    }
    /**
     * Loads the bootFile row for $name, or null.
     *
     * Answers null rather than throwing when the record store cannot be
     * reached: the records are an accelerator and a place to keep an admin's
     * pin, not the inventory, so a listing must still render without them.
     *
     * @param string $name the filename
     *
     * @return \FOG\Items\BootFile|null
     */
    private static function _bootFileRow($name)
    {
        if (null === self::$_bootFileRows) {
            self::$_bootFileRows = [];
            try {
                /**
                 * Route::getIds(), which is how every other list-all in
                 * this class is done. The first version called
                 * BootFileManager->find(), a 1.5 method that does not exist
                 * on the 1.6 manager, so it threw "undefined method" into
                 * the catch below on every request and the map was never
                 * populated. The cost of that was not one failed query: it
                 * was every file in the boot directory re-read, re-hashed
                 * (264MB on a stock install) and re-saved on every host
                 * and group page, ~1.8s before the first byte.
                 *
                 * `false` for the filter, like HookManager's own lookup:
                 * an empty array asks the request body for a filter, and a
                 * host form POSTs a `name` field, which would filter the
                 * rows down to the one boot file called after the host.
                 */
                $ids = Route::getIds('bootfile', false);
                foreach ((array)$ids as $id) {
                    $row = new \FOG\Items\BootFile((int)$id);
                    if ($row->isValid()) {
                        self::$_bootFileRows[(string)$row->get('name')] = $row;
                    }
                }
            } catch (\Throwable $e) {
                // Left as an empty map, deliberately: the records are an
                // accelerator, and an unreachable store must cost one failed
                // query per request rather than one per file.
                self::$_bootFileRows = [];
            }
        }

        return self::$_bootFileRows[$name] ?? null;
    }
    /**
     * Writes what was just read about a file back to its record.
     *
     * Deliberately silent on failure. Rendering a list of kernels is not the
     * moment to fail a page because a cache write did not land, and the next
     * listing will simply read the file again.
     *
     * A storage node saves nothing: its database user may only read (ADR 0062),
     * and the records are those of the main server's files (#4184).
     *
     * @param mixed $row  existing record or null
     * @param array $data field values to store
     *
     * @return void
     */
    private static function _bootFileStore($row, array $data)
    {
        try {
            $obj = $row ?: new BootFile();
            foreach ($data as $field => $value) {
                $obj->set($field, $value);
            }
            if (!NodeWrites::active()) {
                $obj->save();
            }
            // Keep the request's map in step, so a second listing in the same
            // request sees what the first one just inspected rather than
            // inspecting it again.
            if (null !== self::$_bootFileRows && !empty($data['name'])) {
                self::$_bootFileRows[(string)$data['name']] = $obj;
            }
        } catch (\Throwable $e) {
            return;
        }
    }
    /**
     * Turns a stored datetime into a unix timestamp, or 0.
     *
     * @param mixed $stamp the stored value
     *
     * @return int
     */
    private static function _stampToTime($stamp)
    {
        $stamp = trim((string)$stamp);
        // validDate() rather than testing for a zero-date literal: it already
        // knows both spellings of one, and there is meant to be exactly one
        // definition of what an empty date is.
        if ('' === $stamp || !self::validDate($stamp)) {
            return 0;
        }
        // ' UTC' because _bootFileStore() writes gmdate(). See the note
        // there: these two have to agree with each other, not with a zone.
        $time = strtotime($stamp . ' UTC');

        return (false === $time) ? 0 : (int)$time;
    }
    /**
     * Marks a boot file as one no pruner may remove, or unmarks it.
     *
     * The one fact about these files that cannot be read off the disk: it is
     * an intention, not a property. Stored on the record, and reported by
     * bootFileInfo() so the listing can show it.
     *
     * @param string $name filename in the boot directory
     * @param bool   $keep true to keep, false to stop keeping
     *
     * @return bool whether the record was written
     */
    public static function bootFileSetPinned($name, $keep)
    {
        $name = basename(trim((string)$name));
        if ('' === $name) {
            return false;
        }
        /**
         * The copy is what protects the file, so the record says "kept" only
         * while the copy is there. Keep places the copy and then writes the
         * record. Stop keeping writes the record and then removes the copy.
         * When the second step fails, the first one is undone.
         */
        if (!$keep) {
            if (!self::_bootFileRecordPinned($name, false)) {
                return false;
            }
            if (!self::_bootFileKeepCopy($name, false)) {
                self::_bootFileRecordPinned($name, true);
                return false;
            }
            return true;
        }
        $hadCopy = is_file((string)self::_bootFileKeepTarget($name));
        if (!self::_bootFileKeepCopy($name, true)) {
            return false;
        }
        if (!self::_bootFileRecordPinned($name, true)) {
            if (!$hadCopy) {
                self::_bootFileKeepCopy($name, false);
            }
            return false;
        }

        return true;
    }
    /**
     * Writes whether a boot file is kept to its record.
     *
     * @param string $name filename in the boot directory
     * @param bool   $keep the value to store
     *
     * @return bool whether the record was written
     */
    private static function _bootFileRecordPinned($name, $keep)
    {
        try {
            $row = self::_bootFileRow($name) ?: new BootFile();
            $row->set('name', $name)
                ->set('pinned', $keep ? 1 : 0);
            // A failed write makes save() answer false. Only a refusal throws.
            if (!$row->save()) {
                return false;
            }
            if (null !== self::$_bootFileRows) {
                self::$_bootFileRows[$name] = $row;
            }
        } catch (\Throwable $e) {
            return false;
        }

        return true;
    }
    /**
     * Puts a copy of a boot file where an upgrade will find it, or removes it.
     *
     * `customizations/kernel-backups/keep/` -- and the copy is the EFFECT of
     * the pin, not a record of it. `bfPinned` holds the judgment, per ADR
     * 0042; this is what the judgment does.
     *
     * That distinction is what keeps it on the right side of the same ADR's
     * no-manifest rule. The pruner and the restore are shell functions running
     * while the web root is being rebuilt, with no database in reach, so the
     * alternative was a manifest for them to read -- and a manifest is data
     * ABOUT files, which can drift from them. A copy is a second set of the
     * same bytes: it needs no parsing and cannot drift, which is the same
     * reasoning restorekernel.sh gives for using xattrs instead of a manifest.
     *
     * It also earns its space: the web root is deleted and rebuilt on every
     * install, and a per-release sibling is deliberately not part of a
     * generation, so without this a kept sibling survives exactly until the
     * next upgrade.
     *
     * Known limit, inherited rather than introduced: the source path is the
     * local one, the same path the listing reads. On a deployment where
     * FOG_TFTP_HOST is another machine the listing is already reading a
     * different disk from the one kernelfetch() writes, and this follows the
     * listing -- what the admin clicked Keep on is what they were shown.
     *
     * @param string $name filename in the boot directory
     * @param bool   $keep true to place the copy, false to remove it
     *
     * @return bool
     */
    private static function _bootFileKeepCopy($name, $keep)
    {
        if (!defined('FOG_BASE_DIR')) {
            // No installer-written paths file, so there is no customizations
            // tree to copy into. Nothing to do rather than a failure: a
            // source checkout has no boot directory to protect either.
            return true;
        }
        $target = self::_bootFileKeepTarget($name);
        $keepDir = dirname($target);
        if (!$keep) {
            if (!is_file($target)) {
                return true;
            }

            return @unlink($target);
        }
        if (!is_dir($keepDir)) {
            // Created by the installer, deliberately not here: it is created
            // once, owned by the service user and group-writable to the web
            // user, and a directory the web tier makes for itself would own
            // it instead.
            return false;
        }
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        $source = $dir . DIRECTORY_SEPARATOR . $name;
        if ('' === $dir || !is_file($source)) {
            return false;
        }
        if (is_file($target) && self::_sameFile($source, $target)) {
            return true;
        }

        /**
         * Under another name first: a copy that stops half way must not
         * replace a good one, and an upgrade restores what it finds here.
         * The upgrade skips a name that starts with a dot.
         */
        foreach ((array)glob($keepDir . DS . '.keep-*') as $old) {
            // Left by a process that was killed. A newer one may be in use.
            if ((int)@filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $part = $keepDir . DS . '.keep-' . bin2hex(random_bytes(8));
        if (@copy($source, $part)
            && self::_sameFile($source, $part)
            && @rename($part, $target)
        ) {
            return true;
        }
        @unlink($part);

        return false;
    }
    /**
     * The path of the copy of a kept boot file.
     *
     * @param string $name filename in the boot directory
     *
     * @return string|null null when there is no customizations tree
     */
    private static function _bootFileKeepTarget($name)
    {
        if (!defined('FOG_BASE_DIR')) {
            return null;
        }

        return FOG_BASE_DIR . DS . 'customizations' . DS
            . 'kernel-backups' . DS . 'keep' . DS . $name;
    }
    /**
     * Whether two paths hold the same bytes.
     *
     * Size first, because it settles almost every case without reading
     * either file, and these are kernels.
     *
     * @param string $a first path
     * @param string $b second path
     *
     * @return bool
     */
    private static function _sameFile($a, $b)
    {
        if (filesize($a) !== filesize($b)) {
            return false;
        }

        return hash_file('sha256', $a) === hash_file('sha256', $b);
    }
    /**
     * Is this one of FOG's own scripts in the boot directory (#3545)?
     * boot.php answers every network boot, so the page never lists, deletes
     * or overwrites one.
     *
     * @param string $name file name
     *
     * @return bool
     */
    protected static function isFogCode($name)
    {
        return 'php' === strtolower(pathinfo(trim((string)$name), PATHINFO_EXTENSION));
    }
    /**
     * Is this a file that FOG ships and the boot menu asks for by name
     * (#3548)? See IpxeBootMenu. No setting points at one, and only the next
     * installer run brings it back, so the page does not delete it.
     *
     * @param string $name file name
     *
     * @return bool
     */
    protected static function isFogBootAsset($name)
    {
        return 1 === preg_match(
            '/^(refind\.conf|refind(_x64|_ia32|_aa64)?\.efi|grub(_aa64)?\.exe|bg(dark|logo)?\.png|wimboot|memdisk|mt86plus_i586)$/i',
            trim((string)$name)
        );
    }
    /**
     * Removes a boot file, and the record that described it.
     *
     * Over the same SSH/SFTP connection kernelfetch() uses to put files
     * there, not with unlink(). That is where the writes go, FOG_TFTP_HOST
     * may not be this machine, and using the write path for the delete means
     * the two cannot disagree about which directory is real. It also means
     * a server with no SSH credentials configured cannot delete -- which is
     * the same server that cannot download a kernel either, so it is one
     * missing configuration rather than a new one.
     *
     * The record goes too. Leaving it would strand a row describing a file
     * that is gone; the listing starts from the directory, so nothing would
     * ever read it again.
     *
     * @param string $name filename in the boot directory
     *
     * @throws \Exception when the file cannot be removed
     *
     * @return void
     */
    public static function bootFileRemove($name)
    {
        $name = basename(trim((string)$name));
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        if ('' === $name || '' === $dir) {
            throw new \Exception(_('No such file in the boot directory.'));
        }
        $target = sprintf('/%s/%s', trim($dir, '/'), $name);
        $keys = [
            'FOG_TFTP_FTP_PASSWORD',
            'FOG_TFTP_FTP_USERNAME',
            'FOG_TFTP_HOST'
        ];
        list($pass, $user, $host) = self::getSetting($keys);
        self::$FOGSSH->username = $user;
        self::$FOGSSH->password = $pass;
        self::$FOGSSH->host = $host;
        if (!self::$FOGSSH->connect()) {
            throw new \Exception(self::$FOGSSH->failureText(_('Unable to connect to ssh')));
        }
        $gone = self::$FOGSSH->delete($target);
        self::$FOGSSH->disconnect();
        if (!$gone) {
            throw new \Exception(
                sprintf(_('%s could not be removed.'), $name)
            );
        }
        try {
            $row = self::_bootFileRow($name);
            if ($row) {
                $row->destroy();
            }
            if (null !== self::$_bootFileRows) {
                unset(self::$_bootFileRows[$name]);
            }
        } catch (\Throwable $e) {
            // The file is gone, which is what was asked. A stranded record
            // is never read again -- listings start from the directory.
            return;
        }
    }
    /**
     * Lists the boot directory files holding the role $type, newest first.
     *
     * Kernels and inits are files on disk, not database records, so there is
     * nothing for buildSelectBox() to enumerate. Reading the directory is the
     * only way to know what an admin can legitimately choose -- and since the
     * installer now leaves the outgoing kernel behind as bzImage.<release>
     * on every update, that directory is exactly the list of "current, or any
     * version still on this server, or anything I put here myself".
     *
     * The role is decided by bootFileRole(), so a field asking for a kernel
     * is offered kernels only. One list serving both the Host Kernel field
     * and FOG_MEMTEST_KERNEL is what put memdisk in the kernel dropdown.
     *
     * @param string $type 'kernel', 'init' or 'payload'
     *
     * @return array filenames
     */
    public static function kernelFileList($type = 'kernel')
    {
        /**
         * An empty list is a legitimate answer, and kernelFileSelect() turns
         * it into a plain text input -- so a server whose boot directory has
         * moved stays editable. A settings read that cannot answer at all is
         * the same situation from the caller's point of view, and one field
         * out of the thirty on a mass edit form must not take the form down
         * with it.
         */
        try {
            $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        } catch (\Throwable $e) {
            return [];
        }
        if (empty($dir) || !is_dir($dir) || !is_readable($dir)) {
            return [];
        }
        $files = @scandir($dir);
        if ($files === false) {
            return [];
        }
        switch ($type) {
            case 'init':
                $want = self::BOOT_ROLE_INIT;
                break;
            case 'payload':
                $want = self::BOOT_ROLE_PAYLOAD;
                break;
            default:
                $want = self::BOOT_ROLE_KERNEL;
                break;
        }
        $out = [];
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                continue;
            }
            /**
             * bootFileInfo(), not bootFileRole(): the role is the same answer
             * either way, but going through the record means a render costs a
             * stat and one query rather than a 4KiB read of every file in the
             * directory, on every host form, group form, mass edit modal and
             * settings page.
             */
            if (self::bootFileInfo($path)['role'] === $want) {
                $out[] = $file;
            }
        }
        /**
         * Plain names first, then their versioned siblings, so bzImage sits
         * above bzImage.20260806-111046 instead of being sorted into the
         * middle of them.
         */
        usort(
            $out,
            function ($a, $b) {
                $adot = substr_count($a, '.');
                $bdot = substr_count($b, '.');
                if ($adot !== $bdot) {
                    return $adot - $bdot;
                }
                return strnatcasecmp($b, $a);
            }
        );

        return $out;
    }
    /**
     * Builds a select of the kernel/init files present on disk.
     *
     * Falls back to a plain text input when the directory cannot be read, so
     * a server whose kernel directory has moved is still editable rather than
     * presenting an empty, unusable dropdown.
     *
     * @param string $name    field name/id
     * @param string $current the currently stored value
     * @param string $type    'kernel' or 'init'
     * @param string $class   css classes for the element
     * @param string $id      element id, '' to use the name
     * @param string $blankLabel label of the blank option
     * @param string $extra   raw attribute text for the control that posts,
     *                        such as fogField('key'). Not escaped.
     *
     * @return string
     */
    public static function kernelFileSelect(
        $name,
        $current = '',
        $type = 'kernel',
        $class = 'form-control',
        $id = '',
        $blankLabel = '',
        $extra = ''
    ) {
        $current = trim((string)$current);
        if ($id === '') {
            $id = $name;
        }
        $files = self::kernelFileList($type);
        if (count($files) < 1) {
            return self::makeInput(
                $class,
                $name,
                $type === 'init' ? 'customInit.xz' : 'bzImage_Custom',
                'text',
                $id,
                $current,
                false, // required
                false, // autocomplete
                -1, // minlength
                -1, // maxlength
                $extra
            );
        }
        /**
         * A stored value naming a file that is not on disk -- or one the
         * classifier does not recognize as this role -- must still appear and
         * must still be what the form posts. Dropping it would silently
         * rewrite the host's kernel to the default the moment anyone opened
         * the form. It is shown in the manual box below, with a note, rather
         * than as an option that pretends the file is there.
         */
        $manualValue = ($current !== '' && !in_array($current, $files, true));
        /**
         * The blank option is load-bearing, not filler. On a host or group an
         * empty kernel/init means "inherit the global default", so it must be
         * present, must be first, and must never be pre-selected -- otherwise
         * simply opening the form and saving would pin every inheriting host
         * to a specific kernel. Callers pass a label saying so, because
         * "Please select an option" reads as though a choice is required.
         */
        $opts = '<option value="">- '
            . (
                $blankLabel !== '' ?
                \Initiator::e($blankLabel) :
                _('Please select an option')
            )
            . ' -</option>';
        foreach ($files as $file) {
            $opts .= '<option value="'
                . \Initiator::e($file)
                . '"'
                . ($file === $current ? ' selected' : '')
                . '>'
                . \Initiator::e($file)
                . '</option>';
        }
        /**
         * The typed failsafe. A dropdown can only offer what the classifier
         * recognized, and an admin running a kernel it does not recognize --
         * or about to copy one in -- still has to be able to name it. This is
         * also the escape hatch if the classifier is ever wrong.
         *
         * The TEXT INPUT carries the field name and is what posts, always;
         * the select has no name and is a picker that writes into it. So with
         * no JavaScript the field degrades to the free-text box it was before
         * the dropdowns landed, rather than to nothing.
         */
        $opts .= '<option value="' . self::BOOT_MANUAL_VALUE . '"'
            . ($manualValue ? ' selected' : '')
            . '>- '
            . _('Enter a name manually')
            . ' -</option>';

        return '<div class="fog-bootfile">'
            . '<select class="'
            . $class
            . ' fog-select2 fog-bootfile-picker" data-target="'
            . \Initiator::e($id)
            . '" id="'
            . \Initiator::e($id)
            . '-picker" autocomplete="off">'
            . $opts
            . '</select>'
            . '<input type="text" class="'
            . $class
            . ' fog-bootfile-value mt-1'
            . ($manualValue ? '' : ' d-none')
            . '" name="'
            . \Initiator::e($name)
            . '" id="'
            . \Initiator::e($id)
            . '" value="'
            . \Initiator::e($current)
            . '" placeholder="'
            . ($type === 'init' ? 'customInit.xz' : 'bzImage_Custom')
            . '" autocomplete="off"'
            // On the text input, not the picker: this input holds the name
            // and posts, so it is the one a 409 must find.
            . $extra
            . '>'
            . (
                $manualValue ?
                '<small class="form-text text-warning-emphasis fog-bootfile-note">'
                . _('This name is not a recognized file in the boot directory.')
                . '</small>' :
                ''
            )
            . '</div>';
    }
    /**
     * Makes an input element.
     *
     * @param string $class        The class to give this input.
     * @param string $name         The name to give this input.
     * @param string $placeholder  A placeholder limit.
     * @param string $type         The type for this input.
     * @param string $id           The id to give this input.
     * @param mixed  $value        The value to assign to this input.
     * @param bool   $required     Is this input required.
     * @param bool   $autocomplete If autoomplete should be on or off.
     * @param int    $minlength    Minimum length of field if required.
     * @param int    $maxlength    Maximum length of field if required.
     * @param string $extra        Any extra attributes to add.
     * @param bool   $readonly     Is this input to be readonly.
     * @param bool   $disabled     Is this input to be disabled.
     *
     * @return string
     */
    public static function makeInput(
        $class,
        $name,
        $placeholder = '',
        $type = 'text',
        $id = '',
        $value = '',
        $required = false,
        $autocomplete = false,
        $minlength = -1,
        $maxlength = -1,
        $extra = '',
        $readonly = false,
        $disabled = false
    ) {
        if (!$id) {
            $id = $name;
        }
        return '<input class="' . $class . '" '
            . 'name="' . $name . '" '
            . 'placeholder="' . $placeholder . '" '
            . 'type="' . $type . '" '
            . 'id="' . $id . '" '
            . 'value="' . \Initiator::e($value) . '" '
            . ($required ? 'required ' : '')
            . ($readonly ? 'readonly ' : '')
            . ($disabled ? 'disabled ' : '')
            . 'autocomplete="' . ($autocomplete ? 'on' : 'off') . '"'
            . ($minlength > 0 ? ' minlength="' . $minlength . '"' : '')
            . ($maxlength > 0 ? ' maxlength="' . $maxlength . '"' : '')
            . ($extra ? " $extra" : '')
            . '/>';
    }
    /**
     * Makes information tooltip element.
     *
     * @param string $class     The class to associate with.
     * @param string $id        The id to associate with.
     * @param string $title     The data to present in the tooltip.
     * @param string $extra     Any extra attributes to add.
     */
    public static function makeInfoTooltip(
        $class,
        $id,
        $title,
        $extra = ''
    ) {
        return '<i class="' . $class. '" id="' . $id . '"'
            . ' data-bs-toggle="tooltip"'
            . ' data-bs-placement="left"'
            . ' data-bs-html="true"'
            . ' data-bs-trigger="click"'
            //. ' style="size:+3; color:#337ab7;"'
            . " title='$title'"
            . ($extra ? " $extra" : '')
            . '></i>';
    }
    /**
     * Makes the opening form tag.
     *
     * @param string $class      The class to associate this form with.
     * @param string $id         The id to associate this form with.
     * @param string $action     The action (where is the form being submitted to).
     * @param string $method     The method to submit this port.
     * @param string $enctype    Encoding type the form is working with.
     * @param bool   $novalidate Should we stop natural validation.
     * @param string $extra      Any extra attributes to add.
     *
     * @return string
     */
    public static function makeFormTag(
        $class,
        $id,
        $action,
        $method = 'post',
        $enctype = 'application/x-www-form-urlencoded',
        $novalidate = false,
        $extra = ''
    ) {
        return '<form class="' . $class . '" '
            . 'id="' . $id . '" '
            . 'action="' . $action . '" '
            . 'method="' . $method . '" '
            . 'enctype="' . $enctype . '" '
            . ($novalidate ? 'novalidate' : '')
            . ($extra ? " $extra" : '')
            . '>';
    }
    /**
     * Makes textarea element.
     *
     * @param string $class        The class to give this input.
     * @param string $name         The name to give this input.
     * @param string $placeholder  A placeholder limit.
     * @param string $id           The id to give this input.
     * @param mixed  $value        The value to assign to this input.
     * @param bool   $required     Is this input required.
     * @param bool   $autocomplete If autoomplete should be on or off.
     * @param string $extra        Any extra attributes to add.
     * @param bool   $readonly     Is this input to be readonly.
     * @param bool   $disabled     Is this input to be disabled.
     *
     * @return string
     */
    public static function makeTextarea(
        $class,
        $name,
        $placeholder = '',
        $id = '',
        $value = '',
        $required = false,
        $autocomplete = false,
        $extra = '',
        $readonly = false,
        $disabled = false
    ) {
        if (!$id) {
            $id = $name;
        }
        return '<textarea class="' . $class . '" '
            . 'name="' . $name . '" '
            . 'placeholder="' . $placeholder . '" '
            . 'id="' . $id . '" '
            . 'style="resize:vertical;min-height:50px;" '
            . ($required ? 'required ' : '')
            . ($readonly ? 'readonly ' : '')
            . ($disabled ? 'disabled ' : '')
            . 'autocomplete="' . ($autocomplete ? 'on' : 'off') . '"'
            . ($extra ? " $extra" : '')
            . '>'
            . \Initiator::e($value)
            . '</textarea>';
    }
    /**
     * Gets our special cron types and values.
     *
     * @return void
     */
    public function getSpecialCrons()
    {
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'types' => [
                    _('Select a cron type'),
                    _('Yearly') . '/' . _('Annually'),
                    _('Monthly'),
                    _('Weekly'),
                    _('Daily') . '/' . _('Midnight'),
                    _('Hourly')
                ],
                'values' => [
                    '',
                    'yearly',
                    'monthly',
                    'weekly',
                    'daily',
                    'hourly'
                ],
                'actiontypes' => [
                    _('Shutdown'),
                    _('Reboot'),
                    _('Wake On Lan')
                ],
                'actionvalues' => [
                    'shutdown',
                    'reboot',
                    'wol'
                ]
            ]
        ));
    }
    /**
     * Returns the kernels.
     *
     * @return void
     */
    public function getKernels()
    {
        header('Content-type: application/json');
        Route::availablekernels(self::requestParam('fosChannel'));
        echo Route::getData();
        exit;
    }
    /**
     * Returns the initrds.
     *
     * @return void
     */
    public function getInitrds()
    {
        header('Content-type: application/json');
        Route::availableinitrds(self::requestParam('fosChannel'));
        echo Route::getData();
        exit;
    }
    /**
     * Present the export information, and below it the import form when this
     * user may import.
     *
     * @return void
     */
    public function export()
    {
        // The header row and the column set have to agree: DataTables walks
        // each <th>, looks up aoColumns[i] and raises error 18 "Incorrect
        // column count" for any header with no column behind it. Deriving the
        // headers from _buildExportColumns() rather than walking getColumns()
        // a second time means the two cannot drift, and a plugin that adds or
        // drops a column through {CLASS}_EXPORT_ITEMS moves the matching
        // header with it -- which is how the LDAP bind password stays out of
        // the export without leaving an orphaned <th> behind.
        $this->headerData = [];
        $this->attributes = [];

        list(, , $columns) = $this->_buildExportColumns();
        foreach ($columns as $column) {
            $this->headerData[] = $column['dt'];
            $this->attributes[] = [];
        }

        $exportTitle = $this->_menuLabel('export') ?? _('Export Items');
        $mayImport = $this->_mayImport();
        $this->title = $mayImport ? _('Import & Export') : $exportTitle;
        // The Excel button names its file after the page title. Keep the
        // name it had before the title came from the menu.
        $fileTitle = 'PXEMenuOptions' == $this->childClass ?
            $exportTitle :
            sprintf(
                _('Export %s'),
                ucfirst(strtolower($this->childClass)) . 's'
            );

        echo '<div class="card" data-export-file="'
            . \Initiator::e($fileTitle)
            . '">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $exportTitle;
        echo '</h4>';
        echo '<p class="form-text">';
        echo _('Click "CSV (All)" or "JSON (All)" to export every matching item.');
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="form-text">';
        echo _(
            'The "CSV (All)" and "JSON (All)" buttons export every item that '
            . 'matches the current search to a CSV or a JSON file (the whole '
            . 'list, not just what is on screen). '
            . 'The Copy, Excel and Print buttons act only on the rows currently '
            . 'loaded in the table.'
        );
        echo '</p>';
        echo $this->exportOptions();
        // Named after the node, which the page's script is named after too.
        // The class name matches it on every node but ipxe.
        $this->render(12, $this->node.'-export-table');
        echo '</div>';
        echo '</div>';
        if ($mayImport) {
            $this->importCard($this->importTitle());
        }
    }
    /**
     * Build the shared export query pieces and column map used by
     * getExportList() (paged JSON for the on-screen table), exportAll()
     * (full CSV download) and export() (the header row).
     *
     * Prepends the primac column for hosts, appends the trailing associations
     * column where supported, and fires the *_EXPORT_ITEMS hook so plugins can
     * adjust the column set. Because export() takes its headers from here, a
     * plugin adding or removing a column through that hook moves the matching
     * <th> with it and the two cannot fall out of step.
     *
     * @param array $keepSecrets sensitive keys to keep anyway. Only
     *                           exportAll() passes any; see
     *                           exportSecretsToKeep().
     *
     * @return array [$table, $tableID, $columns, $sqlstr, $filterstr, $totalstr]
     */
    private function _buildExportColumns(array $keepSecrets = [])
    {
        $obj = self::getClass($this->childClass.'Manager');
        $table = $obj->getTable();
        $sqlstr = $obj->getQueryStr();
        $filterstr = $obj->getFilterStr();
        $totalstr = $obj->getTotalStr();
        $dbcolumns = $obj->getColumns();
        $columns = [];
        $tableID = '';
        /**
         * Secrets never leave through the export, for the same reason they
         * never leave through the API.
         *
         * The export posts to ?node=<x>&sub=getExportList -- the MANAGEMENT
         * route -- so Route's emitter stripping never saw it, and the CSV
         * shipped every user's API token and password hash, every host token,
         * and a storage node's FTP password and key in the clear. That last
         * pair is the GHSA-2hqx-5ffg-w4c3 credential class: holding it is
         * holding the node. `visible: false` on the DataTables column hides
         * the value on screen and does nothing to the payload.
         *
         * Same defect shape as GH-1323 -- one emitter stripped and its
         * sibling did not -- so the fix is the same: strip AT the emitter,
         * from the one list. unfilterableFields() unions both sensitive tiers
         * and is fed by API_SENSITIVE_FIELDS, so a plugin's own secrets are
         * covered here too and the two emitters cannot drift apart.
         */
        $secretColumns = array_diff(
            Route::unfilterableFields($this->childClass),
            $keepSecrets
        );
        if ($this->childClass == 'Host') {
            [$sqlstr, $filterstr] = Host::assetListQueries();
            $columns[] = [
                'db' => 'hmMAC',
                'dt' => 'primac'
            ];
        }
        // Setup our columns for the CSV.
        // Automatically removes the id column.
        $fkConfig = self::getFkConfig($this->childClass);
        // An iPXE item's submenu parent is written by name, because ids
        // differ between servers. Export only: in getFkConfig() the generic
        // import would also read it, and an unresolved name there only
        // warns and puts the item on the top menu. Without the mapping the
        // generic import refuses the row (the parent is not valid).
        if ($this->childClass == 'PXEMenuOptions') {
            $fkConfig['parent'] = [
                'class' => 'PXEMenuOptions',
                'namefield' => 'name',
            ];
        }
        foreach ($dbcolumns as $common => &$real) {
            if ('id' == $common) {
                $tableID = $real;
                continue;
            }
            if (in_array($common, $secretColumns, true)) {
                continue;
            }
            // A WinPE entry's media id (#2914) is not portable: the media
            // and its files stay on this server, and an import has no
            // column for it.
            if ($this->childClass == 'PXEMenuOptions' && 'winpeID' === $common) {
                continue;
            }
            // Maintained by the server and refused on import (Route::
            // $serverOwnedFields), so the file does not carry it: an image's
            // generation ties it to its manifest (#2429). Only the image,
            // because the other server-owned fields already ship in their
            // classes' export columns (a host's lastping, lastcheckin and
            // sbstate among them), and leaving them out would change those
            // exports. A storage node's tlsPin is left out too (ADR 0046):
            // import refuses it, and the column is new, so no export changes.
            // A user's apiOffBy is left out for the same reason (#4226).
            // childClass is ucfirst($node), so the storage node page's is
            // "Storagenode"; compare in lower case.
            $owner = strtolower($this->childClass);
            if (in_array($owner, ['image', 'storagenode', 'user'], true)
                && in_array($common, Route::serverOwnedFields($owner), true)
            ) {
                continue;
            }
            $column = [
                'db' => $real,
                'dt' => $common
            ];
            if ($this->childClass === 'Host' && $common === 'hardwareModelID') {
                // Keep the portable header while reading the model name in the join.
                $column['db'] = Host::ASSET_COLUMNS['hardwareModel'];
                $column['formatter'] = static function ($value) {
                    return (string)$value;
                };
            } elseif (isset($fkConfig[$common])) {
                // Emit the referenced object's name (it re-imports by id or
                // name), mirroring the associations column for portability.
                $fk = $fkConfig[$common];
                $column['formatter'] = function ($d, $row) use ($fk) {
                    return self::fkIdToName($fk['class'], $fk['namefield'], $d);
                };
            }
            $columns[] = $column;
            unset($real);
        }
        if ($this->childClass === 'Host') {
            foreach (['otherTag1', 'otherTag2'] as $key) {
                $columns[] = ['db' => Host::ASSET_COLUMNS[$key], 'dt' => $key];
            }
        }
        // Trailing associations column. It is computed per row from the item's
        // id (reusing the real id column for the query) and emitted as names
        // for cross-server portability. The id column must stay in the query
        // (no removeFromQuery) so the formatter receives the id value.
        if (count(self::getAssociationConfig($this->childClass)) > 0) {
            $childClass = $this->childClass;
            $columns[] = [
                'db' => $tableID,
                'dt' => 'associations',
                // It comes from the ID and sorts by it.
                'nogroup' => true,
                // Bulk-load every row's associations once (constant queries)
                // before the formatter runs per row. dataOutput() invokes this
                // with the full result set just before formatting.
                'prime' => function ($rows) use ($childClass, $tableID) {
                    $ids = [];
                    foreach (($rows ?: []) as $r) {
                        if (isset($r[$tableID]) && $r[$tableID] !== '') {
                            $ids[] = $r[$tableID];
                        }
                    }
                    self::primeAssociationExport(
                        $childClass,
                        array_values(array_unique($ids))
                    );
                },
                'formatter' => function ($d, $row) use ($childClass) {
                    return self::buildAssociationString($childClass, $d);
                }
            ];
        }
        // Trailing haspassword flag for iPXE menu items (#2272). The hash and
        // everything else in pxeMenuPasswords stays on the server: only
        // "is there a password" leaves. Like the associations column it
        // reuses the id column, which must stay in the query.
        if ($this->childClass == 'PXEMenuOptions') {
            $protected = null;
            $columns[] = [
                'db' => $tableID,
                'dt' => 'haspassword',
                'nogroup' => true,
                // One read for the whole export, not one query per row.
                'prime' => function ($rows) use (&$protected) {
                    $protected = PxeMenuPassword::protectedIds();
                },
                'formatter' => function ($d, $row) use (&$protected) {
                    // protectedIds() answers null when the read failed. An
                    // unknown state must not read as "no password", so every
                    // row reports '1', as PxeMenuPassword::has() does.
                    if (null === $protected) {
                        return '1';
                    }
                    return in_array((int)$d, $protected, true) ? '1' : '0';
                }
            ];
        }
        self::$HookManager->processEvent(
            strtoupper($this->childClass).'_EXPORT_ITEMS',
            [
                'table' => &$table,
                'sqlstr' => &$sqlstr,
                'filterstr' => &$filterstr,
                'totalstr' => &$totalstr,
                'columns' => &$columns
            ]
        );
        return [$table, $tableID, $columns, $sqlstr, $filterstr, $totalstr];
    }
    /**
     * Present the export list (paged JSON for the on-screen table).
     *
     * The rows carry the list page's site scope (#2282).
     *
     * @return void
     */
    public function getExportList()
    {
        header('Content-type: application/json');
        $pass_vars = [];
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        list($table, $tableID, $columns, $sqlstr, $filterstr, $totalstr)
            = $this->_buildExportColumns();
        // The list page's site boundary, in the query, so the on-screen
        // export table shows the rows the list shows (#2282).
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            FOGManagerController::complex(
                $pass_vars,
                $table,
                $tableID,
                $columns,
                $sqlstr,
                $filterstr,
                $totalstr,
                null,
                $this->_exportScopeWhere($this->_pageScopes(), $table, $tableID)
            )
        ));
    }
    /**
     * Stream the full export as a CSV download.
     *
     * Unlike getExportList(), which pages for the on-screen table, this
     * replays the DataTables request (POSTed in the body) with no row
     * limit, so every matching record is written. The active search and sort
     * are honored because the request is passed straight to
     * FOGManagerController::complex(); forcing length=-1 drops the SQL LIMIT.
     * The rows carry the list page's site scope (#2282).
     *
     * The header row uses the friendly column keys, which are exactly the
     * tokens the CSV importer recognizes (importHeaderTokens()), so the file
     * imports without editing. A host's Other Tags are not written back.
     *
     * @return void
     */
    public function exportAll()
    {
        // Scoped as the list page scopes its grid, so a site-limited role
        // downloads only the rows its list shows (#2282).
        list($headers, $data) = $this->_exportRows(
            self::_exportRequest(
                (string) file_get_contents('php://input'),
                $_GET
            ),
            $this->exportSecretsToKeep(),
            $this->_pageScopes()
        );
        // "format=json" asks for the JSON document instead of the CSV. Any
        // other value, or none, keeps the CSV download exactly as it was.
        $asJson = self::requestParam('format', 'csv') === 'json';
        // ipxe-menu-items-<date>, not pxemenuoptionss-<date>.
        $filename = ('PXEMenuOptions' == $this->childClass ?
            'ipxe-menu-items' :
            strtolower($this->childClass).'s')
            .'-'.date('Y-m-d')
            .($asJson ? '.json' : '.csv');
        // Drop the output-sanitising buffer so the file is written verbatim.
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('Cache-Control: private');
        if ($asJson) {
            // No BOM: JSON is UTF-8 by definition and a BOM breaks parsers.
            header('Content-Type: application/json; charset=UTF-8');
            // The page name: "ipxe" for the iPXE menu, which is not its
            // class name. Every other node is its lowercased class name.
            echo self::exportJsonDocument(
                $this->node,
                $headers,
                $data
            );
            exit;
        }
        header('Content-Type: text/csv; charset=UTF-8');
        $fh = fopen('php://output', 'w');
        // UTF-8 BOM so spreadsheet apps read accented characters correctly.
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers);
        foreach ($data as $row) {
            fputcsv($fh, self::_csvLine($headers, $row));
        }
        fclose($fh);
        exit;
    }
    /**
     * One CSV line of the node export: the row's value for each header, in
     * header order. A missing key is an empty cell.
     *
     * Values are written exactly as stored, with NO formula guard. This file
     * is an import source: import reads it back with fgetcsv() and stores
     * each cell as it is. A guard quote would come back as part of the value,
     * so a snapin argument "-silent" would return as "'-silent". The report
     * export uses csvFormulaSafe(); the report grids' Copy and CSV buttons,
     * and the export grids' Copy button, use its JS twin,
     * fogCsvFormulaSafe().
     *
     * @param array $headers The export column keys.
     * @param array $row     One export row, keyed by column.
     *
     * @return array
     */
    protected static function _csvLine(array $headers, array $row): array
    {
        $line = [];
        foreach ($headers as $key) {
            $line[] = isset($row[$key]) ? (string) $row[$key] : '';
        }

        return $line;
    }
    /**
     * The export columns and rows for one DataTables request.
     *
     * The query exportAll() and exportJson() share, so the page and the API
     * write the same columns, foreign keys, associations column and
     * {CLASS}_EXPORT_ITEMS hook.
     *
     * @param array $request     The DataTables request (search, order, start,
     *                           length).
     * @param array $keepSecrets Sensitive keys to keep anyway.
     * @param string[] $scopes   The scope names whose boundaries narrow the
     *                           query (see _exportScopeWhere()), or [] for
     *                           none. When set, each row also carries its
     *                           object id under the key `id`, which is not
     *                           a header, for the Route::siteScopedRows()
     *                           backstop.
     * @param int    $onlyID     One object id to export, or 0 for every row.
     *                           exportRow() uses it. The id is ANDed into the
     *                           WHERE beside the scope boundary.
     * @param int    $memberOf   Host rows only: the hosts in this group, or 0
     *                           for every row. ANDed the same way.
     *
     * @return array [string[] $headers, array $data, bool $truncated]
     */
    private function _exportRows(
        array $request,
        array $keepSecrets,
        array $scopes = [],
        int $onlyID = 0,
        int $memberOf = 0
    ) {
        list($table, $tableID, $columns, $sqlstr, $filterstr, $totalstr)
            = $this->_buildExportColumns($keepSecrets);
        $headers = FOGManagerController::pluck($columns, 'dt');
        // The site boundary goes into the SQL, as GET /{class}/list does
        // (Route::listem), so the row cap, the counts and "truncated" all
        // describe the rows the caller may see. Filtering after the query
        // let the cap fall on out-of-scope rows and drop in-scope ones.
        $scopeWhere = null;
        if ($scopes || $onlyID > 0) {
            $columns[] = ['db' => $tableID, 'dt' => 'id'];
        }
        if ($scopes) {
            $scopeWhere = $this->_exportScopeWhere($scopes, $table, $tableID);
        }
        if ($onlyID > 0) {
            // An int, so it is safe in the SQL text.
            $idWhere = sprintf('`%s`.`%s` = %d', $table, $tableID, $onlyID);
            $scopeWhere = null === $scopeWhere
                ? $idWhere
                : $scopeWhere . ' AND ' . $idWhere;
        }
        if ($memberOf > 0) {
            // An int, so it is safe in the SQL text.
            $where = sprintf(
                '`%s`.`%s` IN (SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = %d)',
                $table,
                $tableID,
                $memberOf
            );
            $scopeWhere = null === $scopeWhere
                ? $where
                : $scopeWhere . ' AND ' . $where;
        }
        $result = FOGManagerController::complex(
            $request,
            $table,
            $tableID,
            $columns,
            $sqlstr,
            $filterstr,
            $totalstr,
            null,
            $scopeWhere
        );
        return [
            $headers,
            ($result['data'] ?: []),
            !empty($result['truncated'])
        ];
    }
    /**
     * The site boundary of every named scope, ANDed, as a WHERE fragment.
     *
     * Each name is a key Authorization::scopedObjectWhere() accepts. Either
     * may narrow, neither may widen. null when no name applies a boundary.
     *
     * @param string[] $scopes  The scope names.
     * @param string   $table   The export table.
     * @param string   $tableID The table's id column.
     *
     * @return ?string
     */
    private function _exportScopeWhere(
        array $scopes,
        string $table,
        string $tableID
    ) {
        $parts = [];
        foreach (array_unique($scopes) as $scope) {
            // The class of the page also has the rule for the owner of a row,
            // as in its list (#3414). A page node is not always a class.
            $where = strtolower($this->childClass) === $scope
                ? Route::visibleWhere($scope, $table)
                : Authorization::scopedObjectWhere(
                    $scope,
                    sprintf('`%s`.`%s`', $table, $tableID)
                );
            if (null !== $where) {
                $parts[] = '(' . $where . ')';
            }
        }
        return $parts ? implode(' AND ', $parts) : null;
    }
    /**
     * The scope names the list page applies to this page's grid.
     *
     * The list scopes by the class (Route::listem()) and again by the page
     * node. They differ only for the iPXE page (pxemenuoptions and ipxe),
     * where a plugin may bound either.
     *
     * @return string[]
     */
    private function _pageScopes()
    {
        return [strtolower($this->childClass), $this->node];
    }
    /**
     * The JSON export document for every row of this page's class.
     *
     * What GET /{class}/export answers (#2279): the document "JSON (All)"
     * writes on the Export page with no search typed. No row is left out and
     * no password hash is kept; the page's "Include password hashes" box has
     * no API equivalent.
     *
     * The page's own export does not call this; it scopes by its list's
     * scopes through _exportRows(). The API passes $scopeClass, which
     * narrows the rows to the caller's site scope in the query, by the rule
     * GET /{class}/list applies. Route::siteScopedRows()
     * then runs as the list's fail-closed backstop; it removes nothing when
     * the query held the boundary.
     *
     * Rows stop at the query's row cap, counted over the in-scope rows. When
     * more exist the document carries "truncated": true.
     *
     * @param string $scopeClass The route class to scope the rows as.
     * @param bool   $truncated  Set true when the row cap cut the export.
     *
     * @return string
     */
    public function exportJson(
        string $scopeClass,
        bool &$truncated
    ): string {
        return self::exportGroupJson($this, $scopeClass, 0, $truncated);
    }
    /**
     * exportJson() narrowed to one host group (ADR 0055 D10).
     *
     * For the host class: the hosts in the group. For the group class: the
     * group itself. The narrowing is ANDed beside the site boundary, so it
     * can only remove rows. Static, so it is not a page sub.
     *
     * @param FOGPage $page       The page of the class.
     * @param string  $scopeClass The route class to scope the rows as.
     * @param int     $groupID    The group, or 0 for every row.
     * @param bool    $truncated  Set true when the row cap cut the export.
     *
     * @return string
     */
    public static function exportGroupJson(
        FOGPage $page,
        string $scopeClass,
        int $groupID,
        bool &$truncated
    ): string {
        $isGroup = 'group' === $scopeClass;
        list($headers, $data, $truncated) = $page->_exportRows(
            ['start' => 0, 'length' => -1],
            [],
            [$scopeClass],
            $isGroup ? $groupID : 0,
            $isGroup ? 0 : $groupID
        );
        $data = Route::siteScopedRows($scopeClass, $data);
        return self::exportJsonDocument(
            $page->node,
            $headers,
            $data,
            $truncated
        );
    }
    /**
     * One object's row, in the shape GET /{class}/export gives each row.
     *
     * The image transfer grant (ADR 0055, D3) sends the image's definition
     * this way. The columns, the keys and the values are the ones
     * exportJson() writes, from the same query. No password hash is kept. The
     * caller checks the object's scope: this does not narrow by site.
     *
     * @param int $id The object id.
     *
     * @return array|null The header-keyed row, or null when there is none.
     */
    public function exportRow(int $id): ?array
    {
        list($headers, $data) = $this->_exportRows(
            ['start' => 0, 'length' => -1],
            [],
            [],
            $id
        );
        $lines = self::exportJsonLines($headers, $data);
        return $lines[0] ?? null;
    }
    /**
     * The rows of an export document: each keyed by the headers, with ''
     * for a missing value. exportJsonDocument() and exportRow() share it.
     *
     * @param array $headers The column keys.
     * @param array $data    The query rows.
     *
     * @return array
     */
    protected static function exportJsonLines(array $headers, array $data): array
    {
        $rows = [];
        foreach ($data as $row) {
            $line = [];
            foreach ($headers as $key) {
                $line[$key] = isset($row[$key]) ? $row[$key] : '';
            }
            $rows[] = $line;
        }
        return $rows;
    }
    /**
     * A CSV cell a spreadsheet will not run as a formula.
     *
     * A cell whose first character is = + - @ tab or CR gets a leading
     * single quote (OWASP CSV injection guidance). Host names, models and
     * serials are partly client-supplied, so the report export calls this,
     * and fogCsvFormulaSafe() in fog.common.js mirrors it for the grids. The
     * node export does not, because import reads that file back (see
     * _csvLine()). A plain negative number is left alone so numeric columns
     * stay numeric.
     *
     * @param string $value The cell text.
     *
     * @return string
     */
    public static function csvFormulaSafe(string $value): string
    {
        if (1 !== preg_match('#^[=+\-@\t\r]#', $value)) {
            return $value;
        }
        if ('-' === $value[0] && is_numeric($value)) {
            return $value;
        }

        return "'" . $value;
    }
    /**
     * The JSON export document: an envelope around the rows.
     *
     * The envelope names the type and the format version so the importer can
     * refuse a file made for another page, or by a newer FOG, instead of
     * guessing. Each row is keyed by the same headers the CSV uses, with the
     * same values (a missing one is ''), so the JSON imports back through the
     * same field names as the CSV.
     *
     * @param string $type    The lowercased class name.
     * @param array  $headers The column keys, as the CSV header row.
     * @param array  $data    The rows from FOGManagerController::simple().
     * @param bool   $truncated True when the row cap cut the rows short. The
     *                          envelope then says so; the importer ignores
     *                          the key.
     *
     * @return string
     */
    protected static function exportJsonDocument(
        string $type,
        array $headers,
        array $data,
        bool $truncated = false
    ) {
        $rows = self::exportJsonLines($headers, $data);
        // A byte that is not UTF-8 is replaced, not fatal: without the flag
        // json_encode() returns false for the whole file and the download
        // is empty, while the CSV writes the same row.
        $envelope = [
            'format' => 'fog-export',
            'version' => 1,
            'type' => $type,
            'exported' => gmdate('c'),
        ];
        if ($truncated) {
            $envelope['truncated'] = true;
        }
        $envelope['rows'] = $rows;
        return (string)json_encode(
            $envelope,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
    /**
     * Extra controls for the export page, shown above the table.
     *
     * A checkbox with class "fog-export-option" is sent with the "CSV (All)"
     * and "JSON (All)" requests by its name when ticked (see fogExportAll in
     * fog.common.js).
     *
     * @return string HTML, '' for none
     */
    protected function exportOptions()
    {
        return '';
    }
    /**
     * Sensitive keys the "CSV (All)" or "JSON (All)" download keeps for this
     * request.
     *
     * Only the full download asks. The on-screen table and its header row
     * never carry a secret, so an opted-in column cannot show in the
     * browser or leave through the Copy, Excel and Print buttons.
     *
     * @return array keys from Route::unfilterableFields(), [] for none
     */
    protected function exportSecretsToKeep()
    {
        return [];
    }
    /**
     * The DataTables request exportAll() replays, forced to one full page.
     *
     * The client POSTs its normal DataTables params (columns/search/order)
     * in the body, as getExportList() reads them. They used to ride on the
     * query string, and a wide grid such as hosts made that URL longer than
     * the web server accepts (GH-1861: about 11 KB against Apache's 8190).
     * The query string stays as a fallback for a caller that still sends it.
     *
     * @param string $body  The raw request body.
     * @param array  $query The query string parameters.
     *
     * @return array
     */
    private static function _exportRequest(string $body, array $query)
    {
        $request = [];
        parse_str($body, $request);
        if (!$request) {
            $request = $query;
        }
        $request['start'] = 0;
        $request['length'] = -1;
        return $request;
    }
}
