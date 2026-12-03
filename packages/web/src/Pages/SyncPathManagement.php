<?php
/**
 * Storage Sync page: the sync paths and the storage groups they copy to.
 *
 * PHP version 7.4+
 *
 * @category SyncPathManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\StorageGroup;
use FOG\Items\SyncPath;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\SyncPathRules;

/**
 * Storage Sync page (#2322).
 *
 * A sync path is a folder under a storage node's ftppath that FOG copies from
 * its primary storage group to the other groups it is associated with, as an
 * image is. An administrator turns an item on or off, turns replication on or
 * off, and chooses the storage groups and the primary one.
 *
 * The two built-in items come from schema steps. The page shows their name
 * and path read-only and offers no delete. An administrator can also create
 * an item, and rename, re-path and delete it (#2336). SyncPath::save() checks
 * the name and the path, and SyncPath::destroy() refuses a built-in item.
 * Delete removes the row only: no file on a node is removed.
 *
 * syncpath.* equals admin: the primary group decides whose root-run scripts
 * replace the other groups' scripts, and an item names a folder that is
 * copied to every node (Authorization::coreRegistry()). Every write is a page
 * POST that goes through SyncPath::save(). The model audits the field and
 * association changes. A change of the primary group is named on the
 * request's audit row, and so is the reason a write is refused.
 *
 * @category SyncPathManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncPathManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'syncpath';
    /**
     * This grid does not select. Delete selected stays refused, because
     * Route::deletemass() skips SyncPath::destroy(). An item is created from
     * the menu and deleted from its own page.
     *
     * @var bool
     */
    public $selectable = false;
    /**
     * Initializes the page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name))
            ? $name
            : _('Storage Sync');
        parent::__construct($this->name);
        $this->headerData = [
            _('Name'),
            _('Path'),
            _('Type'),
            _('Enabled'),
            _('Replicate'),
            _('Primary Storage Group'),
            _('Other Storage Groups')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];
    }
    /**
     * The list of sync paths.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        if (self::$ajax) {
            header('Content-type: application/json');
            Route::listem('syncpath');
            $data = json_decode(Route::getData());
            foreach ((array)$data->data as &$row) {
                $groups = Route::getIds(
                    'syncpathassociation',
                    ['syncpathID' => $row->id],
                    'storagegroupID'
                );
                // One lookup, shared with the tab and the editor's picker.
                $primary = (int)(new SyncPath((int)$row->id))
                    ->getPrimaryStorageGroup()
                    ->get('id');
                self::_groupCells(
                    $row,
                    (array)$groups,
                    $primary > 0 ? [$primary] : []
                );
                // Read from the raw path, before it is escaped below.
                $row->kind = \Initiator::e(
                    SyncPath::isBuiltInPath((string)$row->path)
                        ? _('Built-in')
                        : _('Custom')
                );
                $row->path = \Initiator::e((string)$row->path);
                unset($row);
            }
            self::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
        }
        $this->title = _('Storage Sync');
        $this->indexDivDisplay();
        // The service copies snapins as well as sync items (#2386), so the
        // list shows them (#2336). A user without snapin.view gets no card.
        if (Authorization::can('snapin.view')) {
            echo $this->_itemCard(
                _('Snapins'),
                _(
                    'Snapins are set up on each snapin\'s own page. The Storage '
                    . 'Sync service copies them.'
                ),
                'syncpath-snapins',
                _('File')
            );
        }
        // The service copies images too, so the list shows them (#2336
        // step 5). A user without image.view gets no card.
        if (Authorization::can('image.view')) {
            echo $this->_itemCard(
                _('Images'),
                _(
                    'Images are set up on each image\'s own page. The Storage '
                    . 'Sync service copies them.'
                ),
                'syncpath-images',
                _('Path')
            );
        }
    }
    /**
     * A read-only card under the sync items grid (#2336).
     *
     * Shared by the Snapins card and the Images card (#2336 step 5). The
     * grid has its own id, so its saved layout is its own. It has no select,
     * delete or create: the item is set up on its own page, and the Storage
     * Sync service copies it (#2386).
     *
     * @param string $title    the card title
     * @param string $help     the help line under the title
     * @param string $tableId  the id of the grid
     * @param string $fileHead the header of the second column
     *
     * @return string
     */
    private function _itemCard($title, $help, $tableId, $fileHead)
    {
        $savedHeader = $this->headerData;
        $savedAttributes = $this->attributes;
        $this->headerData = [
            _('Name'),
            $fileHead,
            _('Enabled'),
            _('Replicate'),
            _('Primary Storage Group'),
            _('Other Storage Groups')
        ];
        $this->attributes = [[], [], [], [], [], []];
        $header = $this->buildHeaderRow();
        $this->headerData = $savedHeader;
        $this->attributes = $savedAttributes;
        return '<div class="card">'
            . '<div class="card-header">'
            . '<h4 class="card-title">' . $title . '</h4>'
            . '</div>'
            . '<div class="card-body">'
            . '<p class="form-text">' . $help . '</p>'
            . '<table id="' . $tableId . '" '
            . 'class="display table table-bordered table-striped">'
            . '<thead>' . $header . '</thead>'
            . '<tbody></tbody>'
            . '</table>'
            . '</div>'
            . '</div>';
    }
    /**
     * Sets the primary and other group cells of one grid row (#2336).
     *
     * Shared by the sync items grid and the Snapins grid. The primary cell
     * lists the flagged groups in association order, or None. The other cell
     * lists the associated groups that are not flagged. Names are escaped.
     *
     * @param object $row     the row to decorate
     * @param array  $groups  the associated storage group ids
     * @param array  $primary the ids flagged primary
     *
     * @return void
     */
    private static function _groupCells($row, array $groups, array $primary)
    {
        $primary = array_map('intval', $primary);
        $names = [];
        $others = [];
        foreach ($groups as $groupID) {
            $name = \Initiator::e(
                (string)(new StorageGroup((int)$groupID))->get('name')
            );
            if (in_array((int)$groupID, $primary, true)) {
                $names[] = $name;
                continue;
            }
            $others[] = $name;
        }
        $row->primarygroup = count($names) > 0
            ? implode(', ', $names)
            : _('None');
        $row->othergroups = implode(', ', $others);
    }
    /**
     * The snapins the Storage Sync service copies, for the Snapins card.
     *
     * A new sub, not the snapin page's own list: that list has no group
     * columns. It answers only to a user who holds snapin.view, the
     * permission of the snapin list. requirePagePermission() refuses the
     * way every page refuses (403 JSON) and writes the audit row.
     *
     * The Primary column shows the stored primary flag, which is what the
     * service copies from (it asks getPrimaryGroup()/isPrimary() per group).
     * A snapin with groups and no flag shows None. The table is read
     * directly because Snapin::getStorageGroup() writes a row when a snapin
     * has none, and a list must not write.
     *
     * @return void
     */
    public function getSnapinList()
    {
        self::_itemList(
            'snapin',
            'snapingroupassociation',
            'snapinID',
            'file'
        );
    }
    /**
     * The shared body of getSnapinList() and getImageList() (#2336 step 5).
     *
     * The permission check is the first thing this does, before the header
     * and before any read. Each public sub calls it as its first statement,
     * so the check is still the first thing the request does.
     *
     * @param string $node       the item node, also the permission page
     * @param string $assocRoute the route of the item's group association
     * @param string $idKey      the association field that holds the item id
     * @param string $fileField  the row field that holds the file or path
     *
     * @return void
     */
    private static function _itemList($node, $assocRoute, $idKey, $fileField)
    {
        Authorization::requirePagePermission($node, 'list');
        header('Content-type: application/json');
        Route::listem($node);
        $data = json_decode(Route::getData());
        foreach ((array)$data->data as &$row) {
            // _groupCells() casts both lists to int.
            $groups = (array)Route::getIds(
                $assocRoute,
                [$idKey => $row->id],
                'storagegroupID'
            );
            $flagged = (array)Route::getIds(
                $assocRoute,
                [
                    $idKey => $row->id,
                    'primary' => [1]
                ],
                'storagegroupID'
            );
            self::_groupCells($row, $groups, $flagged);
            $row->{$fileField} = \Initiator::e(
                (string)($row->{$fileField} ?? '')
            );
            unset($row);
        }
        self::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
    }
    /**
     * The images the Storage Sync service copies, for the Images card.
     *
     * A new sub, not the image page's own list: that list has no group
     * columns. It answers only to a user who holds image.view, the
     * permission of the image list (#2336 step 5). requirePagePermission()
     * refuses the way every page refuses (403 JSON) and writes the audit row.
     *
     * The Primary column shows the stored primary flag, which is what the
     * service copies from. An image with groups and no flag shows None. The
     * association table is read directly because Image::getPrimaryGroup()
     * and Image::getStorageGroup() write a row when an image has none, and a
     * list must not write.
     *
     * @return void
     */
    public function getImageList()
    {
        self::_itemList('image', 'imageassociation', 'imageID', 'path');
    }
    /**
     * The help text under the path input, on the create and edit forms.
     *
     * @return string
     */
    private static function _pathHelp()
    {
        return '<div class="form-text">'
            . _('relative to each storage node\'s FTP path, for example drivers')
            . '</div>';
    }
    /**
     * The create form fields, shared by add() and addModal().
     *
     * @return array
     */
    protected function _addFields()
    {
        $name = (string)filter_input(INPUT_POST, 'syncpath');
        $path = (string)filter_input(INPUT_POST, 'path');
        // A new item is on and replicates unless the admin clears the box.
        $isen = ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')
            || isset($_POST['isEnabled'])) ? 'checked' : '';
        $torep = ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')
            || isset($_POST['toReplicate'])) ? 'checked' : '';
        $labelClass = 'col-sm-3 col-form-label';
        return [
            self::makeLabel(
                $labelClass,
                'syncpath-name',
                _('Name')
            ) => self::makeInput(
                'form-control syncpathname-input',
                'syncpath',
                _('Name'),
                'text',
                'syncpath-name',
                $name,
                true,
                false,
                -1,
                SyncPathRules::MAX_LENGTH
            ),
            self::makeLabel(
                $labelClass,
                'syncpath-path',
                _('Path')
            ) => self::makeInput(
                'form-control syncpathpath-input',
                'path',
                'drivers',
                'text',
                'syncpath-path',
                $path,
                true,
                false,
                -1,
                SyncPathRules::MAX_LENGTH
            )
            . self::_pathHelp(),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Sync Enabled')
            ) => self::makeInput(
                'syncpathenabled-input',
                'isEnabled',
                '',
                'checkbox',
                'isEnabled',
                '',
                false,
                false,
                -1,
                -1,
                $isen
            ),
            self::makeLabel(
                $labelClass,
                'toReplicate',
                _('Sync Replicate')
            ) => self::makeInput(
                'syncpathreplicate-input',
                'toReplicate',
                '',
                'checkbox',
                'toReplicate',
                '',
                false,
                false,
                -1,
                -1,
                $torep
            ),
            self::makeLabel(
                $labelClass,
                '',
                _('Storage Groups')
            ) => '<span class="form-text">'
            . _(
                'No storage group takes part at first. In each group, the '
                . 'master node copies the folder to the other nodes. To copy '
                . 'the folder from one group to another, add the groups on '
                . 'the edit page that opens after you create the item.'
            )
            . '</span>'
        ];
    }
    /**
     * Create a new sync item.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'syncpath',
            _('Create New Storage Sync Item'),
            'SYNCPATH_ADD_FIELDS',
            'SyncPath'
        );
    }
    /**
     * The create form, for the add modal.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'syncpath',
            'SYNCPATH_ADD_FIELDS',
            'SyncPath'
        );
    }
    /**
     * Creates the sync item. The answer carries its id, so the browser can
     * open the edit page, where the admin picks the groups.
     *
     * SyncPath::save() checks the name and the path. A refusal is a 400 with
     * the reason, and the reason is written to the request's audit row.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        header('Content-Type: application/json');
        self::$HookManager->processEvent('SYNCPATH_ADD_POST');
        $name = (string)filter_input(INPUT_POST, 'syncpath');
        $path = (string)filter_input(INPUT_POST, 'path');

        $serverFault = false;
        $SyncPath = new SyncPath();
        try {
            $SyncPath
                ->set('name', $name)
                ->set('path', $path)
                ->set('isEnabled', (int)isset($_POST['isEnabled']))
                ->set('toReplicate', (int)isset($_POST['toReplicate']))
                ->set('deleteOnTarget', 0);
            if (!$SyncPath->save()) {
                $serverFault = true;
                throw new \Exception(_('Database Update Failed'));
            }
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'SYNCPATH_ADD_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Storage Sync Item Created'),
                    'title' => _('Storage Sync Item Create Success'),
                    'id' => (int)$SyncPath->get('id')
                ]
            );
        } catch (\Exception $e) {
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
            $code = (
                $serverFault ?
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
            $hook = 'SYNCPATH_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Storage Sync Item Create Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'SyncPath' => &$SyncPath,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Answers that a delete is refused, with the reason.
     *
     * @param string $error The translated reason.
     *
     * @return void
     */
    private static function _refuseDelete($error)
    {
        Audit::markOutcome(Audit::FAILED, $error);
        header('Content-type: application/json');
        self::jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => $error,
                    'title' => _('Delete Fail')
                ]
            )
        );
    }
    /**
     * Deletes an item that an administrator added, and refuses a built-in
     * item. FOGPage::delete() calls SyncPath::destroy(), which removes the
     * row and its storage group rows, and no file on any node.
     *
     * @return void
     */
    public function delete()
    {
        // Duplicates SyncPath::destroy()'s guard so a built-in item gets a
        // 405, as deletemulti does, and not the 400 of a failed destroy().
        if ($this->obj->isBuiltIn()) {
            self::_refuseDelete(
                _('A built-in sync item cannot be deleted.')
            );
        }
        parent::delete();
    }
    /**
     * Refuses a mass delete: Route::deletemass() skips SyncPath::destroy(),
     * so it would remove a built-in item too.
     *
     * @return void
     */
    public function deletemulti()
    {
        self::_refuseDelete(
            _('Delete sync items one at a time, from each item\'s page.')
        );
    }
    /**
     * The General tab: enabled and replicate. The name and the path are
     * read-only on a built-in item and editable on any other item.
     *
     * @return void
     */
    public function syncpathGeneral()
    {
        $isen = (
            isset($_POST['isEnabled']) ? 'checked' :
            ($this->obj->get('isEnabled') ? 'checked' : '')
        );
        $torep = (
            isset($_POST['toReplicate']) ? 'checked' :
            ($this->obj->get('toReplicate') ? 'checked' : '')
        );
        // A built-in item posts no name and no path: its inputs have no
        // name attribute, and syncpathGeneralPost() does not read them.
        $builtIn = $this->obj->isBuiltIn();
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [
            self::makeLabel(
                $labelClass,
                '',
                _('Type')
            ) => '<span class="form-control-plaintext">'
                . (
                    $builtIn
                    ? '<span class="badge text-bg-secondary">'
                        . \Initiator::e(_('Built-in'))
                        . '</span> '
                        . \Initiator::e(
                            _('FOG ships this item. Its name and path cannot be changed, and it cannot be deleted.')
                        )
                    : \Initiator::e(_('Custom'))
                )
                . '</span>',
            self::makeLabel(
                $labelClass,
                'syncpath-name',
                _('Name')
            ) => self::makeInput(
                'form-control',
                $builtIn ? '' : 'syncpath',
                '',
                'text',
                'syncpath-name',
                (string)$this->obj->get('name'),
                !$builtIn,
                false,
                -1,
                SyncPathRules::MAX_LENGTH,
                '',
                $builtIn
            ),
            self::makeLabel(
                $labelClass,
                'syncpath-path',
                _('Path')
            ) => self::makeInput(
                'form-control',
                $builtIn ? '' : 'path',
                '',
                'text',
                'syncpath-path',
                (string)$this->obj->get('path'),
                !$builtIn,
                false,
                -1,
                SyncPathRules::MAX_LENGTH,
                '',
                $builtIn
            )
            . (
                $builtIn ? '' : self::_pathHelp()
            ),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Sync Enabled')
            ) => self::makeInput(
                'syncpathenabled-input',
                'isEnabled',
                '',
                'checkbox',
                'isEnabled',
                '',
                false,
                false,
                -1,
                -1,
                $isen
            ),
            self::makeLabel(
                $labelClass,
                'toReplicate',
                _('Sync Replicate')
            ) => self::makeInput(
                'syncpathreplicate-input',
                'toReplicate',
                '',
                'checkbox',
                'toReplicate',
                '',
                false,
                false,
                -1,
                -1,
                $torep
            ),
            self::makeLabel(
                $labelClass,
                '',
                _('Files only on a target node')
            ) => '<span class="form-control-plaintext">'
                . \Initiator::e(
                    $this->obj->get('deleteOnTarget')
                        ? _('Files only on a target node are removed')
                        : _('Files only on a target node are kept')
                )
                . '</span>'
        ];
        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        if (!$builtIn) {
            $buttons .= self::makeButton(
                'general-delete',
                _('Delete'),
                'btn btn-danger float-start'
            );
        }
        self::$HookManager->processEvent(
            'SYNCPATH_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'SyncPath' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        if (!$builtIn) {
            $this->renderGeneralForm('syncpath', $rendered, $buttons);
            return;
        }
        // Not renderGeneralForm(): that adds the delete modal, and a
        // built-in item cannot be deleted.
        echo self::makeFormTag(
            '',
            'syncpath-general-form',
            self::makeTabUpdateURL(
                'syncpath-general',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Reads the General tab. The name and the path are read only for an
     * item that is not built-in. SyncPath::save() checks them.
     *
     * @return void
     */
    public function syncpathGeneralPost()
    {
        $this->obj
            ->set('isEnabled', (int)isset($_POST['isEnabled']))
            ->set('toReplicate', (int)isset($_POST['toReplicate']));
        if ($this->obj->isBuiltIn()) {
            return;
        }
        $this->obj
            ->set('name', (string)filter_input(INPUT_POST, 'syncpath'))
            ->set('path', (string)filter_input(INPUT_POST, 'path'));
    }
    /**
     * The Storage Groups tab: the groups, and the primary one.
     *
     * @return void
     */
    public function syncpathStoragegroups()
    {
        $this->renderAssocTab(
            'syncpath-storagegroup',
            _('Storage Groups That Take Part'),
            _('Storage Group Name'),
            'storagegroup',
            'btn btn-primary float-end',
            _(
                'The primary group holds the central copy. The other groups '
                . 'receive it and their own copy is replaced. A group that '
                . 'is not listed here keeps its own files.'
            )
        );
        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'syncpath-storagegroup',
                $this->obj->get('id')
            )
            . '" ';
        $buttons = self::makeButton(
            'syncpath-storagegroup-primary-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Primary Storage Group');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<span id="storagegroupselector"></span>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Writes the Storage Groups tab: add, remove, or choose the primary.
     *
     * @throws \Exception When the chosen primary is not an associated group.
     *
     * @return void
     */
    public function syncpathStoragegroupPost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $storagegroup = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $storagegroup = $storagegroup['additems'];
            if (count($storagegroup ?: []) > 0) {
                $this->obj->addGroup($storagegroup);
            }
        }
        if (isset($_POST['confirmdel'])) {
            $storagegroup = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $storagegroup = $storagegroup['remitems'];
            if (count($storagegroup ?: []) > 0) {
                $this->obj->removeGroup($storagegroup);
            }
        }
        if (isset($_POST['confirmprimary'])) {
            $primary = (int)filter_input(INPUT_POST, 'primary');
            // setPrimaryGroup() would create a missing association, so a
            // group that is not associated is refused here.
            $assoc = array_map('intval', (array)$this->obj->get('storagegroups'));
            if (!in_array($primary, $assoc, true)) {
                throw new \Exception(
                    _('The primary storage group must be one of the listed groups.')
                );
            }
            SyncPath::setPrimaryGroup($primary, $this->obj->get('id'));
            Audit::identify(
                'syncpath',
                (int)$this->obj->get('id'),
                (string)$this->obj->get('name')
            );
            Audit::markOutcome(
                Audit::ALLOWED,
                sprintf(
                    'primary storage group -> %s (%d)',
                    (string)(new StorageGroup($primary))->get('name'),
                    $primary
                )
            );
        }
    }
    /**
     * Presents the storage groups list table.
     *
     * @return string
     */
    public function getStoragegroupsList()
    {
        $join = [
            'LEFT OUTER JOIN `syncPathGroupAssoc` ON '
            . '`nfsGroups`.`ngID` = `syncPathGroupAssoc`.`spgaStorageGroupID` '
            . 'AND `syncPathGroupAssoc`.`spgaSyncPathID` = '
            . (int)$this->obj->get('id')
        ];
        $columns[] = [
            'db' => 'spgaStorageGroupID',
            'dt' => 'origID'
        ];
        $columns[] = [
            'db' => 'spgaPrimary',
            'dt' => 'primary'
        ];
        $columns[] = [
            'db' => 'syncpathAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        return $this->obj->getItemsList(
            'storagegroup',
            'syncpathassociation',
            $join,
            '',
            $columns
        );
    }
    /**
     * Gets the storage group selector for setting the primary group.
     *
     * @return void
     */
    public function getSyncpathPrimaryStoragegroups()
    {
        header('Content-type: application/json');
        $assigned = Route::getIds(
            'syncpathassociation',
            ['syncpathID' => $this->obj->get('id')],
            'storagegroupID'
        );
        if (!count($assigned ?: [])) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'content' => _('No storage groups take part in this sync path'),
                    'disablebtn' => true
                ]
            ));
        }
        $storagegroups = [];
        foreach (Route::getNames('storagegroup', ['id' => $assigned]) as $group) {
            $storagegroups[$group->id] = $group->name;
        }
        $primary = (int)$this->obj->getPrimaryStorageGroup()->get('id');
        $selector = self::selectForm(
            'storagegroup',
            $storagegroups,
            $primary > 0 ? (string)$primary : '',
            true,
            '',
            true
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $selector,
                'disablebtn' => false
            ]
        ));
    }
    /**
     * Edit this sync path.
     *
     * @return void
     */
    public function edit()
    {
        $primary = (string)$this->obj->getPrimaryStorageGroup()->get('name');
        $this->notes = [
            _('Name') => $this->obj->get('name'),
            _('Path') => $this->obj->get('path'),
            _('Primary Storage Group') => '' !== $primary ? $primary : _('None')
        ];
        $tabData = [
            [
                'name' => _('General'),
                'id' => 'syncpath-general',
                'generator' => function () {
                    $this->syncpathGeneral();
                }
            ],
            [
                'name' => _('Storage Groups'),
                'id' => 'syncpath-storagegroup',
                'generator' => function () {
                    $this->syncpathStoragegroups();
                }
            ]
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit save/update the sync path.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'SyncPath',
            'SYNCPATH_EDIT',
            _('Storage Sync updated!'),
            _('Storage Sync Update Success'),
            _('Storage Sync Update Fail'),
            function (&$serverFault) {
                global $tab;
                // handleEditPost() answers a refusal with a 400 and leaves
                // the gate's audit row at allowed. The reason goes on that
                // row, so the trail says the change did not happen and why.
                try {
                    switch ($tab) {
                        case 'syncpath-general':
                            $this->syncpathGeneralPost();
                            break;
                        case 'syncpath-storagegroup':
                            $this->syncpathStoragegroupPost();
                            break;
                    }
                    if (!$this->obj->save()) {
                        $serverFault = true;
                        throw new \Exception(_('Storage Sync update failed!'));
                    }
                } catch (\Exception $e) {
                    Audit::markOutcome(Audit::FAILED, $e->getMessage());
                    throw $e;
                }
            }
        );
    }
}
