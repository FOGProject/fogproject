<?php
/**
 * Displays the storage group information.
 *
 * PHP version 7.4+
 *
 * @category StorageGroupManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageAssociationManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\SnapinGroupAssociationManager;
use FOG\Managers\StorageGroupManager;
use FOG\Managers\StorageNodeManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImageIntegrity;

/**
 * Displays the storage group information.
 *
 * @category StorageGroupManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageGroupManagement extends FOGPage
{
    /**
     * Node this class works from.
     *
     * @var string
     */
    public $node = 'storagegroup';
    /**
     * Initializes the storage page.
     *
     * @param string $name Name to initialize with.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Storage Group Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Storage Group Name'),
            _('Total Clients')
        ];
        $this->attributes = [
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
        $storagegroup = filter_input(INPUT_POST, 'storagegroup');
        $description = filter_input(INPUT_POST, 'description');
        $trustedcidrs = filter_input(INPUT_POST, 'trustedcidrs');

        $labelClass = 'col-sm-3 col-form-label';

        return [
            self::makeLabel(
                $labelClass,
                'storagegroup',
                _('Storage Group Name')
            ) => self::makeInput(
                'form-control storagegroupname-input',
                'storagegroup',
                _('Storage Group name'),
                'text',
                'storagegroup',
                $storagegroup,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Storage Group Description')
            ) => self::makeTextarea(
                'form-control storagegroupdescription-input',
                'description',
                _('Storage Group Description'),
                'description',
                $description,
                false
            ),
            self::makeLabel(
                $labelClass,
                'trustedcidrs',
                _('Trusted Node CIDRs')
            ) => self::makeTextarea(
                'form-control storagegrouptrustedcidrs-input',
                'trustedcidrs',
                _('One IP or CIDR range per line (or comma separated)'),
                'trustedcidrs',
                $trustedcidrs,
                false
            )
        ];
    }
    /**
     * Create a new storage group.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'storagegroup',
            _('Create New Storage Group'),
            'STORAGEGROUP_ADD_FIELDS',
            'StorageGroup'
        );
    }
    /**
     * Create a new storage group.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'storagegroup',
            'STORAGEGROUP_ADD_FIELDS',
            'StorageGroup'
        );
    }
    /**
     * Actually create the new group.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        header('Content-Type: application/json');
        self::$HookManager->processEvent('STORAGEGROUP_ADD_POST');
        $storagegroup = trim(
            (string)filter_input(INPUT_POST, 'storagegroup')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $trustedcidrs = trim(
            (string)filter_input(INPUT_POST, 'trustedcidrs')
        );

        $serverFault = false;
        try {
            $exists = (new StorageGroupManager())
                ->exists($storagegroup);
            if ($exists) {
                throw new \Exception(
                    _('A storage group exists with this name!')
                );
            }
            $StorageGroup = (new StorageGroup())
                ->set('name', $storagegroup)
                ->set('description', $description)
                ->set('trustedcidrs', $trustedcidrs);
            if (!self::savePlainInsert($StorageGroup, _('Database Update Failed'))) {
                $serverFault = true;
                throw new \Exception(_('Database Update Failed'));
            }
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'STORAGEGROUP_ADD_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Storage Group Created'),
                    'title' => _('Storage Group Create Success')
                ]
            );
        } catch (\Exception $e) {
            $code = (
                $serverFault ?
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
            $hook = 'STORAGEGROUP_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Storage Group Create Fail')
                ]
            );
        }
        //header(
        //    'Location: ../management/index.php?node=storagegroup&sub=edit&id='
        //    . $StorageGroup->get('id')
        //);
        $this->jsonHookResponse(
            [
                'StorageGroup' => &$StorageGroup,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Presents the storage group general.
     *
     * @return void
     */
    public function storagegroupGeneral()
    {
        $storagegroup = (
            filter_input(INPUT_POST, 'storagegroup') ?:
            $this->obj->get('name')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            $this->obj->get('description')
        );
        $trustedcidrs = (
            filter_input(INPUT_POST, 'trustedcidrs') ?:
            $this->obj->get('trustedcidrs')
        );

        $labelClass = 'col-sm-3 col-form-label';

        // Each input declares the model key it writes (#2748).
        $fields = [
            self::makeLabel(
                $labelClass,
                'storagegroup',
                _('Storage Group Name')
            ) => self::makeInput(
                'form-control storagegroupname-input',
                'storagegroup',
                _('Storage Group name'),
                'text',
                'storagegroup',
                $storagegroup,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Storage Group Description')
            ) => self::makeTextarea(
                'form-control storagegroupdescription-input',
                'description',
                _('Storage Group Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'trustedcidrs',
                _('Trusted Node CIDRs')
            ) => self::makeTextarea(
                'form-control storagegrouptrustedcidrs-input',
                'trustedcidrs',
                _('One IP or CIDR range per line (or comma separated)'),
                'trustedcidrs',
                $trustedcidrs,
                false,
                false,
                self::fogField('trustedcidrs')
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
            'STORAGEGROUP_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'StorageGroup' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('storagegroup', $rendered, $buttons);
    }
    /**
     * Updates the storage group general elements.
     *
     * @return void
     */
    public function storagegroupGeneralPost()
    {
        self::checkAuthAndCSRF();
        $storagegroup = trim(
            (string)filter_input(INPUT_POST, 'storagegroup')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $trustedcidrs = trim(
            (string)filter_input(INPUT_POST, 'trustedcidrs')
        );

        $exists = (new StorageGroupManager())
            ->exists($storagegroup);
        if ($storagegroup != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A storage group already exists with this name!')
            );
        }

        $this->obj
            ->set('name', $storagegroup)
            ->set('description', $description)
            ->set('trustedcidrs', $trustedcidrs);
    }
    /**
     * Display storage group images.
     *
     * @return void
     */
    public function storagegroupImages()
    {
        // Image Associations
        $this->renderAssocTab(
            'storagegroup-image',
            _('Storage Group Image Associations'),
            _('Image Name'),
            'image',
            'btn btn-primary float-end'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'storagegroup-image',
                $this->obj->get('id')
            )
            . '" ';

        // Make this storage group primary for these images?
        $this->headerData[1] = _('Primary');
        $buttons = self::makeButton(
            'storagegroup-image-primary-send',
            _('Make primary'),
            'btn btn-primary float-end',
            $props
        );
        $buttons .= self::makeButton(
            'storagegroup-image-primary-remove',
            _('Unset primary'),
            'btn btn-warning float-start',
            $props
        );
        echo '<div class="card card-info card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Set Storage Group as Primary for Images');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'storagegroup-image-primary-table', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeModal(
            'unsetImagePrimaryModal',
            _('Unset storage group as primary group'),
            _(
                'Please confirm you would like to unset the primary group from the'
                . ' selected images'
            ),
            self::makeButton(
                "closeImagePrimaryDeleteModal",
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                "confirmImagePrimaryDeleteModal",
                _('Unset'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'warning'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Storage Group images post
     *
     * @return void
     */
    public function storagegroupImagePost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $images = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $images = array_map('intval', (array)$images['additems']);
            // A new image is checked like the image page.
            Authorization::requirePageObjectScopeMass(
                'image',
                array_diff($images, (array)$this->obj->get('images'))
            );
            if (count($images) > 0) {
                $this->obj->addImage($images);
            }
        }
        if (isset($_POST['confirmdel'])) {
            $images = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $images = array_map('intval', (array)$images['remitems']);
            // Checked like an image that is added.
            Authorization::requirePageObjectScopeMass('image', $images);
            if (count($images) > 0) {
                $this->obj->removeImage($images);
            }
        }
        if (isset($_POST['confirmaddprimary'])) {
            $images = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $images = array_map('intval', (array)$images['additems']);
            // Every one: the primary group of an image already here changes.
            Authorization::requirePageObjectScopeMass('image', $images);
            $imagesToAssoc = array_diff(
                $images,
                $this->obj->get('images')
            );
            if (count($imagesToAssoc ?: []) > 0) {
                $this->obj->addImage($imagesToAssoc)->save();
            }
            if (count($images) > 0) {
                (new ImageAssociationManager())->update(
                    [
                        'imageID' => $images,
                        'primary' => 1
                    ],
                    '',
                    ['primary' => '0']
                );
                (new ImageAssociationManager())->update(
                    [
                        'storagegroupID' => $this->obj->get('id'),
                        'imageID' => $images,
                        'primary' => ['0', '']
                    ],
                    '',
                    ['primary' => '1']
                );
            }
        }
        if (isset($_POST['confirmdelprimary'])) {
            $images = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $images = array_map('intval', (array)$images['remitems']);
            // Checked like "make primary" above.
            Authorization::requirePageObjectScopeMass('image', $images);
            if (count($images) > 0) {
                (new ImageAssociationManager())->update(
                    [
                        'storagegroupID' => $this->obj->get('id'),
                        'imageID' => $images,
                        'primary' => 1
                    ],
                    '',
                    ['primary' => '0']
                );
            }
        }
    }
    /**
     * Display storage group snapins.
     *
     * @return void
     */
    public function storagegroupSnapins()
    {
        // Snapin Associations
        $this->renderAssocTab(
            'storagegroup-snapin',
            _('Storage Group Snapin Associations'),
            _('Snapin Name'),
            'snapin',
            'btn btn-primary float-end'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'storagegroup-snapin',
                $this->obj->get('id')
            )
            . '" ';

        // Make this storage group primary for these snapins?
        $this->headerData[1] = _('Primary');
        $buttons = self::makeButton(
            'storagegroup-snapin-primary-send',
            _('Make primary'),
            'btn btn-primary float-end',
            $props
        );
        $buttons .= self::makeButton(
            'storagegroup-snapin-primary-remove',
            _('Unset primary'),
            'btn btn-warning float-start',
            $props
        );
        echo '<div class="card card-info card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Set Storage Group as Primary for Snapins');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'storagegroup-snapin-primary-table', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeModal(
            'unsetSnapinPrimaryModal',
            _('Unset storage group as primary group'),
            _(
                'Please confirm you would like to unset the primary group from the'
                . ' selected snapins'
            ),
            self::makeButton(
                "closeSnapinPrimaryDeleteModal",
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                "confirmSnapinPrimaryDeleteModal",
                _('Unset'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'warning'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Storage Group snapins post
     *
     * @return void
     */
    public function storagegroupSnapinPost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $snapins = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $snapins = $snapins['additems'];
            if (count($snapins ?: []) > 0) {
                $this->obj->addSnapin($snapins);
            }
        }
        if (isset($_POST['confirmdel'])) {
            $snapins = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $snapins = $snapins['remitems'];
            if (count($snapins ?: []) > 0) {
                $this->obj->removeSnapin($snapins);
            }
        }
        if (isset($_POST['confirmaddprimary'])) {
            $snapins = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $snapins = $snapins['additems'];
            $snapinsToAssoc = array_diff(
                $snapins,
                $this->obj->get('snapins')
            );
            if (count($snapinsToAssoc ?: []) > 0) {
                $this->obj->addSnapin($snapinsToAssoc)->save();
            }
            if (count($snapins ?: []) > 0) {
                (new SnapinGroupAssociationManager())->update(
                    [
                        'snapinID' => $snapins,
                        'primary' => 1
                    ],
                    '',
                    ['primary' => '0']
                );
                (new SnapinGroupAssociationManager())->update(
                    [
                        'storagegroupID' => $this->obj->get('id'),
                        'snapinID' => $snapins,
                        'primary' => ['0', '']
                    ],
                    '',
                    ['primary' => '1']
                );
            }
        }
        if (isset($_POST['confirmdelprimary'])) {
            $snapins = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $snapins = $snapins['remitems'];
            if (count($snapins ?: []) > 0) {
                (new SnapinGroupAssociationManager())->update(
                    [
                        'storagegroupID' => $this->obj->get('id'),
                        'snapinID' => $snapins,
                        'primary' => 1
                    ],
                    '',
                    ['primary' => '0']
                );
            }
        }
    }
    /**
     * Display storage group storage nodes.
     *
     * @return void
     */
    public function storagegroupStoragenodes()
    {
        // Storage Node Associations
        //
        // No Remove here, and the help block says why. A node's group is a
        // column on the node (nfsGroupMembers.ngmGroupID), not a link row, so
        // there is nothing to dissociate -- only somewhere else to point it.
        // Removing used to write ngmGroupID = 0, which left the node in no
        // group at all: invisible in every group, still in the storage node
        // list, and unreachable by getOptimalStorageNode() and
        // getMasterStorageNode(), both of which start from a group. Schema
        // step 388 declares the column RESTRICT, so that write is now refused
        // by the database as well as by StorageGroup::removeNode().
        //
        // Adding is the move: addNode() rewrites ngmGroupID in one step and
        // never passes through a group-less state, so a node is taken from
        // whatever group it was in by adding it to this one.
        $this->renderAssocTab(
            'storagegroup-storagenode',
            _('Storage Group Storage Node Associations'),
            _('Storage Node Name'),
            'storagenode',
            'btn btn-primary float-end',
            _('A storage node always belongs to exactly one storage group.'
            . ' Adding a node here MOVES it into this group from wherever it'
            . ' is now; a group with no nodes left is fine. To take a node out'
            . ' of this group, add it to the group it should be in instead.'),
            '',
            '',
            false
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'storagegroup-storagenode',
                $this->obj->get('id')
            )
            . '" ';

        // Master Storage Node
        $buttons = self::makeButton(
            'storagegroup-storagenode-master-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-info card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Storage Group Master Storage Node');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<span id="storagenodeselector"></span>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
    }
    public function storagegroupStoragenodePost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $storagenodes = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $storagenodes = $storagenodes['additems'];
            if (count($storagenodes ?: []) > 0) {
                $this->obj->addNode($storagenodes);
                $this->editPostWarning = $this->_madeNormalText();
            }
        }
        if (isset($_POST['confirmdel'])) {
            $storagenodes = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $storagenodes = $storagenodes['remitems'];
            if (count($storagenodes ?: []) > 0) {
                $this->obj->removeNode($storagenodes);
            }
        }
        if (isset($_POST['confirmmaster'])) {
            $master = filter_input(
                INPUT_POST,
                'master'
            );
            $storagenodes = array_diff(
                $this->obj->get('allnodes'),
                [$master]
            );
            $replaced = [];
            foreach (Route::getIds('storagenode', ['storagegroupID' => $this->obj->get('id'), 'isMaster' => 1], ['id', 'name']) as $node) {
                if ((int)$node['id'] !== (int)$master) {
                    $replaced[(int)$node['id']] = (string)$node['name'];
                }
            }
            (new StorageNodeManager())->update(
                [
                    'storagegroupID' => $this->obj->get('id'),
                    'id' => $storagenodes,
                    'isMaster' => '1'
                ],
                '',
                ['isMaster' => '0']
            );
            if ($master) {
                (new StorageNodeManager())->update(
                    [
                        'storagegroupID' => $this->obj->get('id'),
                        'id' => $master,
                        'isMaster' => ['0', '']
                    ],
                    '',
                    ['isMaster' => '1']
                );
                $text = StorageNode::replacedMastersText($replaced);
                if ('' !== $text) {
                    $this->editPostWarning = _('Storage Group updated!') . "\n\n" . $text;
                }
            }
        }
    }
    /**
     * Edit a storage group.
     *
     * @return void
     */
    public function edit()
    {
        /**
         * A group with no members has no master, and
         * getMasterStorageNode() says so by throwing -- right for tasking,
         * which cannot proceed without one, and fatal here, where the page
         * is the only way to GIVE the group its first member. The list
         * formatter in Route already catches this for the same reason; the
         * note below already spells "None" for a master that is not a node.
         */
        try {
            $master = $this->obj->getMasterStorageNode();
        } catch (\Exception $e) {
            $master = null;
        }
        $this->notes = [
            _('Storage Group') => $this->obj->get('name'),
            _('Master Node') => (
                $master instanceof StorageNode && $master->isValid() ?
                $master->get('name') :
                _('None')
            ),
            _('Storage Nodes') => (string)count((array)$this->obj->get('allnodes'))
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value.
        $this->noteSources = [
            _('Storage Group') => '#storagegroup'
        ];
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'storagegroup-general',
            'generator' => function () {
                $this->storagegroupGeneral();
            }
        ];

        // Associations
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Images'),
                        'id' => 'storagegroup-image',
                        'generator' => function () {
                            $this->storagegroupImages();
                        }
                    ],
                    [
                        'name' => _('Snapins'),
                        'id' => 'storagegroup-snapin',
                        'generator' => function () {
                            $this->storagegroupSnapins();
                        }
                    ],
                    [
                        'name' => _('Storage Nodes'),
                        'id' => 'storagegroup-storagenode',
                        'generator' => function () {
                            $this->storagegroupStoragenodes();
                        }
                    ]
                ]
            ]
        ];
        echo $this->_twoMastersWarning();
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * The warning of a group with two or more enabled master nodes (#4582).
     *
     * It names only the nodes that the user may see.
     *
     * @return string '' for a group with one master or none.
     */
    private function _twoMastersWarning(): string
    {
        $masters = self::$DB->query(
            'SELECT `ngmID` AS `id`, `ngmMemberName` AS `name` FROM `nfsGroupMembers` '
            . "WHERE `ngmGroupID` = :group AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' "
            . 'ORDER BY `ngmMemberName` ASC',
            [],
            [':group' => (int)$this->obj->get('id')]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($masters) || count($masters) < 2) {
            return '';
        }
        $names = [];
        foreach ($masters as $node) {
            if (Authorization::objectInScope('storagenode', (int)$node['id'])) {
                $names[] = (string)$node['name'];
            }
        }
        return '<div class="alert alert-warning storagegroup-two-masters" role="alert">'
            . \Initiator::e(
                ($names ? sprintf(_('Master nodes: %s.'), implode(', ', $names)) . ' ' : '')
                . _('This storage group has more than one master node. FOG does not know which one has the newest files. So it copies an image or a snapin only to a node that has none, and replaces nothing. Keep only one master node. First make sure that it has the newest copy of each image and snapin, because the other nodes get their files from it. The replication log names the items that differ.')
                . ' ' . _('To choose it, use "Storage Group Master Storage Node" on the Storage Nodes tab, or turn off "Storage Node Master" on the page of each other master node.')
            )
            . '</div>';
    }
    /**
     * Actually submit the changes.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'StorageGroup',
            'STORAGEGROUP_EDIT',
            _('Storage Group updated!'),
            _('Storage Group Update Success'),
            _('Storage Group Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'storagegroup-general':
                        $this->storagegroupGeneralPost();
                        break;
                    case 'storagegroup-image':
                        $this->storagegroupImagePost();
                        break;
                    case 'storagegroup-snapin':
                        $this->storagegroupSnapinPost();
                        break;
                    case 'storagegroup-storagenode':
                        $this->storagegroupStoragenodePost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Storage Group Update Failed'));
                }
            },
            _('Storage Group Update Success')
        );
    }
    /**
     * Says which moved nodes are not a master any more (#4582).
     *
     * @return string '' when each node kept its role.
     */
    private function _madeNormalText(): string
    {
        $names = [];
        foreach ($this->obj->getMadeNormal() as $id => $name) {
            if (Authorization::objectInScope('storagenode', (int)$id)) {
                $names[] = $name;
            }
        }
        return $names
            ? sprintf(
                _('Storage Group updated! No longer a master node, because this group has a master node already: %s.'),
                implode(', ', $names)
            )
            : '';
    }
    /**
     * Presents the images list table.
     *
     * @return void
     */
    public function getImagesList()
    {
        $join = [
            'LEFT OUTER JOIN `imageGroupAssoc` ON '
            . "`images`.`imageID` = `imageGroupAssoc`.`igaImageID`"
            . "AND `imageGroupAssoc`.`igaStorageGroupID` = '" . $this->obj->get('id') . "'"
        ];
        $columns[] = [
            'db' => 'igaImageID',
            'dt' => 'origID'
        ];
        $columns[] = [
            'db' => 'igaPrimary',
            'dt' => 'primary'
        ];
        $columns[] = [
            'db' => 'storagegroupAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        return $this->obj->getItemsList(
            'image',
            'imageassociation',
            $join,
            '',
            $columns
        );
    }
    /**
     * Presents the snapins list table.
     *
     * @return void
     */
    public function getSnapinsList()
    {
        $join = [
            'LEFT OUTER JOIN `snapinGroupAssoc` ON '
            . "`snapins`.`sID` = `snapinGroupAssoc`.`sgaSnapinID`"
            . "AND `snapinGroupAssoc`.`sgaStorageGroupID` = '"
            . $this->obj->get('id')
            . "'"
        ];
        $columns[] = [
            'db' => 'sgaSnapinID',
            'dt' => 'origID'
        ];
        $columns[] = [
            'db' => 'sgaPrimary',
            'dt' => 'primary'
        ];
        $columns[] = [
            'db' => 'storagegroupAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        return $this->obj->getItemsList(
            'snapin',
            'snapingroupassociation',
            $join,
            '',
            $columns
        );
    }
    /**
     * Presents the Storage nodes list table.
     *
     * @return void
     */
    public function getStorageNodesList()
    {
        $join = [
            'LEFT OUTER JOIN `nfsGroups` ON '
            . "`nfsGroups`.`ngID` = `nfsGroupMembers`.`ngmGroupID` "
            . "AND `nfsGroups`.`ngID` = '" . $this->obj->get('id') . "'"
        ];
        $columns[] = [
            'db' => 'storagegroupAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        $columns[] = [
            'db' => 'ngmGroupID',
            'dt' => 'origID',
        ];

        return $this->obj->getItemsList(
            'storagenode',
            'storagegroup',
            $join,
            '',
            $columns
        );
    }
    /**
     * Gets the storage node selector for setting master storage nodes.
     *
     * @return string
     */
    public function getStoragegroupMasterStoragenodes()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $storagenodesAssigned = Route::getIds(
            'storagenode',
            ['storagegroupID' => $this->obj->get('id')]
        );
        if (!count($storagenodesAssigned ?: [])) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'content' => _('No storage nodes assigned to this storage group'),
                    'disablebtn' => true
                ]
            ));
        }
        // getNames(): names() answers with its rows under a `data`
        // envelope, and this wants the rows.
        $storagenodeNames = Route::getNames(
            'storagenode',
            ['id' => $storagenodesAssigned]
        );
        foreach ($storagenodeNames as &$storagenode) {
            $storagenodes[$storagenode->id] = $storagenode->name;
            unset($storagenode);
        }
        unset($storagenodeNames);
        $masterstoragenode = Route::getIds(
            'storagenode',
            [
                'storagegroupID' => $this->obj->get('id'),
                'isMaster' => '1'
            ],
            'id'
        );
        $masterstoragenode = array_shift($masterstoragenode);
        $storagenodeSelector = self::selectForm(
            'storagenode',
            $storagenodes,
            $masterstoragenode,
            true,
            '',
            true
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $storagenodeSelector,
                'disablebtn' => false
            ]
        ));
    }

    /**
     * How many storage groups the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_GROUP_ROWS = 200;

    /**
     * Storage Groups -> Overview: the groups on the left, one group's summary
     * on the right. The shape of Snapins -> Overview.
     *
     * The page needs storagegroup.view, as List All Storage Groups does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with group N selected.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Storage Groups Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // The shell is shared with the other Overview pages; the selected
        // group's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'storagegroups',
                'node' => 'storagegroup',
                'listSub' => 'getOverviewStoragegroups',
                'itemsKey' => 'groups',
                'badgeKey' => 'nodes',
                'selected' => $selected,
                'listTitle' => _('Storage Groups'),
                'searchLabel' => _('Search storage groups'),
                'emptyText' => _('Select a storage group to see its summary.'),
                'i18n' => [
                    'noItems' => _('No storage group matches.'),
                    'more' => _('Showing the first %d storage groups. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this storage group.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every
        // selection. The list the Images and Snapins counts open.
        echo self::overviewListModal(['storagenode', 'image', 'snapin']);
    }

    /**
     * One storage group's summary, as an HTML fragment for the Overview page.
     *
     * The markup ships with empty placeholders. fog.storagegroup.overview.js
     * fills it from getOverview() every 10 seconds.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        $groupID = (int)$this->obj->get('id');
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'noNodes' => _('No storage node is in this storage group.'),
            'noActivity' => sprintf(
                _('No imaging run in the last %d days.'),
                self::OVERVIEW_CHART_DAYS
            ),
            'master' => _('Master'),
            'member' => _('Member'),
            'yes' => _('Yes'),
            'no' => _('No'),
            'diskFree' => _('%s free of %s'),
            'diskUnavailable' => _('Unavailable')
        ];
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=storagegroup&sub=edit&id=' . $groupID . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        echo '<div id="storagegroup-overview-card" data-storagegroup-id="'
            . $groupID . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        echo self::renderStatTiles(
            [
                [
                    'id' => 'storagegroup-overview-tile-nodes',
                    'value' => '—',
                    'label' => _('Nodes (Enabled / Total)')
                ],
                [
                    'id' => 'storagegroup-overview-tile-images',
                    'value' => '—',
                    'label' => _('Images')
                ],
                [
                    'id' => 'storagegroup-overview-tile-snapins',
                    'value' => '—',
                    'label' => _('Snapins')
                ]
            ],
            4
        );
        // 2. Imaging runs over time, one bar per day stacked by kind.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . sprintf(
                _('Imaging Runs, Last %d Days'),
                self::OVERVIEW_CHART_DAYS
            )
            . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="storagegroup-overview-chart" '
            . 'class="d-flex align-items-end" style="height:120px;"></div>';
        echo '<p class="small mb-0 mt-2" id="storagegroup-overview-legend">'
            . '</p>';
        echo '<p class="form-text mb-0">'
            . _('Runs from before FOG recorded the storage group are not counted.')
            . '</p>';
        echo '</div>';
        echo '</div>';
        // 3. The group's nodes and their load.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Nodes') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="storagegroup-overview-nodes" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Storage Node'),
                _('Role'),
                _('Enabled'),
                _('Load (Used + Queued / Max Clients)'),
                _('Disk'),
                _('Integrity')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p>';
        echo '</div>';
    }

    /**
     * The storage group list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewStoragegroups()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewGroups(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere(
                        'storagegroup',
                        '`nfsGroups`.`ngID`'
                    )
                )
            )
        );
    }

    /**
     * The storage groups, filtered by name.
     *
     * One query: the node count is a correlated COUNT, not a StorageNode
     * object per row.
     *
     * @param string      $search     Text the name must contain; '' for all.
     * @param string|null $groupWhere The storage group scope fragment, or null
     *                                for none. Core does not scope storage
     *                                groups; a plugin may.
     *
     * @return array ['groups' => [id, name, nodes], 'more' => bool]
     */
    public static function overviewGroups($search, $groupWhere = null)
    {
        $sql = 'SELECT `nfsGroups`.`ngID` AS `id`, `nfsGroups`.`ngName` AS `name`, '
            . '(SELECT COUNT(*) FROM `nfsGroupMembers` '
            . 'WHERE `nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID`) '
            . 'AS `nodes` '
            . 'FROM `nfsGroups` WHERE 1=1'
            . (null === $groupWhere ? '' : ' AND (' . $groupWhere . ')');
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `nfsGroups`.`ngName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `nfsGroups`.`ngName` ASC LIMIT '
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
                'nodes' => (int)$row['nodes']
            ];
        }
        return [
            'groups' => $out,
            'more' => count($rows) > self::OVERVIEW_GROUP_ROWS
        ];
    }

    /**
     * How many images and snapins are assigned to a storage group.
     *
     * An assignment row whose image or snapin was deleted does not count.
     * Each count ANDs the same scope fragment overviewAssignedItems() lists
     * with, so a tile never counts a row its list would hide.
     *
     * @param int         $groupID     The storage group.
     * @param string|null $imageWhere  The image scope fragment, or null.
     * @param string|null $snapinWhere The snapin scope fragment, or null.
     *
     * @return array ['images' => int, 'snapins' => int]
     */
    public static function overviewAssigned($groupID, $imageWhere = null, $snapinWhere = null)
    {
        $count = static function ($assoc, $join, $column, $where) use ($groupID) {
            return (int)self::$DB->query(
                'SELECT COUNT(*) AS `n` FROM `' . $assoc . '` JOIN ' . $join
                . ' WHERE `' . $assoc . '`.`' . $column . '` = :group'
                . (null === $where ? '' : ' AND (' . $where . ')'),
                [],
                [':group' => (int)$groupID]
            )->fetch()->get('n');
        };
        return [
            'images' => $count(
                'imageGroupAssoc',
                '`images` ON `images`.`imageID` = `imageGroupAssoc`.`igaImageID`',
                'igaStorageGroupID',
                $imageWhere
            ),
            'snapins' => $count(
                'snapinGroupAssoc',
                '`snapins` ON `snapins`.`sID` = `snapinGroupAssoc`.`sgaSnapinID`',
                'sgaStorageGroupID',
                $snapinWhere
            )
        ];
    }

    /**
     * The images or snapins the Images and Snapins tiles count, as JSON.
     *
     * The get prefix maps to storagegroup.view. The names are image or
     * snapin names, so the user also needs that kind's own view permission.
     * A kind other than image or snapin is a 400.
     *
     * @return void
     */
    public function getOverviewAssigned()
    {
        header('Content-type: application/json');
        $kind = (string)self::requestParam('kind', '');
        if (!in_array($kind, ['image', 'snapin'], true)) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Invalid request.')])
            );
        }
        if (Authorization::refuses($kind . '.view')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to list this.')])
            );
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => self::overviewAssignedItems(
                        (int)self::requestParam('id', 0),
                        $kind,
                        Authorization::scopedObjectWhere(
                            $kind,
                            'image' === $kind
                                ? '`images`.`imageID`'
                                : '`snapins`.`sID`'
                        )
                    )
                ]
            )
        );
    }

    /**
     * The images or snapins overviewAssigned() counts, by name. No LIMIT.
     *
     * An assignment row whose image or snapin was deleted is not listed,
     * as it is not counted.
     *
     * @param int         $groupID The storage group. A non-positive id has none.
     * @param string      $kind    'image' or 'snapin'; anything else has none.
     * @param string|null $where   The kind's scope fragment, or null for none.
     *
     * @return array[] id, name
     */
    public static function overviewAssignedItems($groupID, $kind, $where = null)
    {
        if ((int)$groupID < 1) {
            return [];
        }
        if ('image' === $kind) {
            $sql = 'SELECT `images`.`imageID` AS `id`, '
                . '`images`.`imageName` AS `name` FROM `imageGroupAssoc` '
                . 'JOIN `images` ON `images`.`imageID` = '
                . '`imageGroupAssoc`.`igaImageID` '
                . 'WHERE `imageGroupAssoc`.`igaStorageGroupID` = :group';
            $order = ' ORDER BY `images`.`imageName` ASC';
        } elseif ('snapin' === $kind) {
            $sql = 'SELECT `snapins`.`sID` AS `id`, '
                . '`snapins`.`sName` AS `name` FROM `snapinGroupAssoc` '
                . 'JOIN `snapins` ON `snapins`.`sID` = '
                . '`snapinGroupAssoc`.`sgaSnapinID` '
                . 'WHERE `snapinGroupAssoc`.`sgaStorageGroupID` = :group';
            $order = ' ORDER BY `snapins`.`sName` ASC';
        } else {
            return [];
        }
        $rows = self::$DB->query(
            $sql
            . (null === $where ? '' : ' AND (' . $where . ')')
            . $order,
            [],
            [':group' => (int)$groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
        return $out;
    }

    /**
     * The group's nodes: name, role, enabled and the live load.
     *
     * Named columns only: `nfsGroupMembers` carries the node's credentials in
     * the same row. The load is the node's own count of used and queued
     * slots, which reads the database only; the node's disk needs a call to
     * the node, so the script asks for it once, not here.
     *
     * @param int $groupID The storage group.
     *
     * @return array List of [id, name, master, enabled, used, queued, max].
     */
    public static function overviewGroupNodes($groupID)
    {
        $rows = self::$DB->query(
            'SELECT `ngmID` AS `id`, `ngmMemberName` AS `name`, '
            . '`ngmIsMasterNode` AS `master`, `ngmIsEnabled` AS `enabled`, '
            . '`ngmMaxClients` AS `max` FROM `nfsGroupMembers` '
            . 'WHERE `ngmGroupID` = :group '
            . 'ORDER BY `ngmIsMasterNode` DESC, `ngmMemberName` ASC',
            [],
            [':group' => (int)$groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $nodes = [];
        foreach ($rows as $row) {
            $node = new StorageNode((int)$row['id']);
            $nodes[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'master' => '1' === (string)$row['master'],
                'enabled' => '1' === (string)$row['enabled'],
                'used' => (int)$node->getUsedSlotCount(),
                'queued' => (int)$node->getQueuedSlotCount(),
                'max' => (int)$row['max']
            ];
        }
        return $nodes;
    }

    /**
     * Adds each node's integrity summary to the node list (#2429).
     *
     * The summary counts the derived state of the group's enabled images on
     * the node. State labels and counts only: never a failure file path or a
     * message. A node with no image gets an empty list, which the script shows
     * as a dash.
     *
     * Each node also gets its archive status (#2331, S4): the archived
     * generations it keeps, their size, and the generations still waiting at
     * full size, then the store statistics when the node has them (S6).
     * `text` is the whole line, translated here, so the script and the node
     * overview cannot word it differently. A node with no imageArchive row
     * gets null, and the script draws nothing.
     *
     * @param int   $groupID The storage group.
     * @param array $nodes   The list overviewGroupNodes() returns.
     *
     * @return array The same list, each node with 'integrity' =>
     *               [[state, label, color, count], ...] in STATES order, and
     *               'archive' => ['kept', 'size', 'pending', 'store',
     *               'text'] or null.
     */
    public static function overviewNodeIntegrity($groupID, array $nodes)
    {
        $rows = self::$DB->query(
            'SELECT `images`.`imageID` AS `id` FROM `imageGroupAssoc` '
            . 'JOIN `images` ON `images`.`imageID` = '
            . '`imageGroupAssoc`.`igaImageID` '
            . 'WHERE `imageGroupAssoc`.`igaStorageGroupID` = :group '
            . "AND `images`.`imageEnabled` = '1'",
            [],
            [':group' => (int)$groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $imageIDs = [];
        foreach ($rows as $row) {
            $imageIDs[] = (int)$row['id'];
        }
        $counts = (new ImageVerificationManager())->nodeSummaries(
            array_column($nodes, 'id'),
            $imageIDs
        );
        $archive = (new ImageArchiveManager())->nodeSummaries(
            array_column($nodes, 'id')
        );
        foreach ($nodes as &$node) {
            $node['archive'] = $archive[$node['id']] ?? null;
            if (null !== $node['archive']) {
                $node['archive']['text'] = ImageArchiveManager::summaryText($node['archive']);
            }
            $summary = [];
            // STATES order keeps the summary the same on every redraw.
            foreach (array_keys(ImageIntegrity::STATES) as $state) {
                $n = (int)($counts[$node['id']][$state] ?? 0);
                if ($n < 1) {
                    continue;
                }
                $summary[] = [
                    'state' => $state,
                    'label' => ImageIntegrity::label($state),
                    'color' => ImageIntegrity::STATES[$state],
                    'count' => $n
                ];
            }
            $node['integrity'] = $summary;
        }
        unset($node);
        return $nodes;
    }

    /**
     * Sends the overview numbers as JSON.
     *
     * The get prefix maps to the view permission in Authorization.
     *
     * @return void
     */
    public function getOverview()
    {
        header('Content-type: application/json');
        // A request with no id gets no object-not-found redirect, and the
        // storage filter refuses id 0, so answer not found here.
        if (!$this->obj->isValid()) {
            // jsonSend() exits.
            $this->jsonSend(HTTPResponseCodes::HTTP_NOT_FOUND, json_encode([]));
        }
        $groupID = (int)$this->obj->get('id');
        $nodes = self::overviewNodeIntegrity(
            $groupID,
            self::overviewGroupNodes($groupID)
        );
        $assigned = self::overviewAssigned(
            $groupID,
            Authorization::scopedObjectWhere('image', '`images`.`imageID`'),
            Authorization::scopedObjectWhere('snapin', '`snapins`.`sID`')
        );
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'nodesEnabled' => count(
                        array_filter(
                            $nodes,
                            static function ($node) {
                                return $node['enabled'];
                            }
                        )
                    ),
                    'nodesTotal' => count($nodes),
                    'images' => $assigned['images'],
                    'snapins' => $assigned['snapins'],
                    // Only the hosts the user's sites reach: the runs.
                    'kinds' => self::overviewImagingKinds(
                        Authorization::scopedObjectWhere(
                            'host',
                            '`taskLog`.`logHostID`'
                        ),
                        null,
                        null,
                        ['group' => $groupID]
                    ),
                    'nodes' => $nodes
                ]
            )
        );
    }
}
