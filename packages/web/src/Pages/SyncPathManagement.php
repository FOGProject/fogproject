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
use FOG\Managers\SyncStateManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImageSource;
use FOG\Util\BackgroundOperationOverview;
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
 * the name and the path, and Route::deletemass() refuses a built-in item.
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
     * This grid does not select, and Delete selected stays refused. An item
     * is created from the menu and deleted from its own page.
     * Route::deletemass() refuses a built-in item as well (#3158).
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
        // The two built-in items hold the group association that decides
        // which storage groups share one set of scripts. They are not copied.
        echo '<p class="form-text">'
            . \Initiator::e(
                _('The FOG server serves the two built-in items, the post-download scripts and the post-init scripts, from its script store. Storage Sync does not copy them. Their storage groups decide which groups share one set of scripts.')
            )
            . '</p>';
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
                _('Path'),
                true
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
     * @param bool   $withNewest add the Newest Copy column (images only)
     *
     * @return string
     */
    private function _itemCard(
        $title,
        $help,
        $tableId,
        $fileHead,
        $withNewest = false
    ) {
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
        // The Images card has a column for the group that holds the newest
        // copy when it is not the primary group (#2961).
        if ($withNewest) {
            $this->headerData[] = _('Newest Copy');
            $this->attributes[] = [];
        }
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
     * The Primary column shows the stored primary flag. A snapin with groups
     * and no flag shows None: the service copies it from the lowest group,
     * and the main server sets that flag on its next pass. The table is read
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
     * @param bool   $withNewest add the newestgroup field (images only)
     *
     * @return void
     */
    private static function _itemList(
        $node,
        $assocRoute,
        $idKey,
        $fileField,
        $withNewest = false
    ) {
        Authorization::requirePagePermission($node, 'list');
        header('Content-type: application/json');
        Route::listem($node);
        $data = json_decode(Route::getData());
        // One read for the page: the images whose landing never confirmed.
        $stuckImages = $withNewest ? ImageSource::stuckLandingImageIDs() : [];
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
            // An image is copied from the group with its newest copy when a
            // capture landed outside the primary group (#2961). The Primary
            // column keeps the real primary group; this is its own field,
            // set only when the newest copy is in another group. The flag
            // is 1 (landed) or 2 (landing).
            if ($withNewest) {
                $row->newestgroup = '';
                $newest = array_map(
                    'intval',
                    (array)Route::getIds(
                        $assocRoute,
                        [
                            $idKey => $row->id,
                            'newest' => [1, 2]
                        ],
                        'storagegroupID'
                    )
                );
                $primaryIDs = array_map('intval', $flagged);
                foreach ($newest as $groupID) {
                    if (!in_array($groupID, $primaryIDs, true)) {
                        $row->newestgroup = \Initiator::e(
                            (string)(new StorageGroup($groupID))->get('name')
                        );
                        // A landing that never confirmed (#2961) says so.
                        if (in_array((int)$row->id, $stuckImages, true)) {
                            $row->newestgroup = sprintf(
                                _('%s (landing not confirmed)'),
                                $row->newestgroup
                            );
                        }
                        break;
                    }
                }
            }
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
     * The Primary column shows the stored primary flag. An image with groups
     * and no flag shows None. The Newest copy column names the group that
     * holds the newest copy when a capture landed outside the primary group
     * (#2961), and is empty otherwise. The association table is read
     * directly because Image::getPrimaryGroup() and Image::getStorageGroup()
     * write a row when an image has none, and a list must not write.
     *
     * @return void
     */
    public function getImageList()
    {
        self::_itemList('image', 'imageassociation', 'imageID', 'path', true);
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
            if (!self::savePlainInsert($SyncPath, _('Database Update Failed'))) {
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
     * item. FOGPage::delete() calls SyncPath::destroy(), which deletes
     * through Route::deletemass(): the row and its storage group rows, and
     * no file on any node.
     *
     * @return void
     */
    public function delete()
    {
        // Duplicates Route::deletemass()'s guard so a built-in item gets a
        // 405, as deletemulti does, and not the 400 of a refused destroy().
        if ($this->obj->isBuiltIn()) {
            self::_refuseDelete(
                _('A built-in sync item cannot be deleted.')
            );
        }
        parent::delete();
    }
    /**
     * Refuses a mass delete. Route::deletemass() refuses a built-in item
     * (#3158); this page keeps the mass delete off as it was.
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
                            _('FOG ships this item. Its name and path cannot be changed, and it cannot be deleted. The FOG server serves it from its script store, and Storage Sync does not copy it.')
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
                $builtIn ? '' : self::fogField('name'),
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
                $builtIn ? '' : self::fogField('path'),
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
                $isen . self::fogField('isEnabled')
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
                $torep . self::fogField('toReplicate')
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
    /**
     * How many items the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_ITEM_ROWS = 200;

    /**
     * Reads and checks the kind of the request.
     *
     * Sync item ids and snapin ids overlap, so a selected item always
     * carries its kind. No kind means a sync item (the first of
     * SyncStateManager::KINDS). Any other kind answers 404. A snapin needs
     * snapin.view, the permission of the snapin list:
     * requirePagePermission() refuses the way every page refuses.
     *
     * @return string The kind.
     */
    private function _overviewKind()
    {
        $kind = trim((string)self::requestParam('kind', ''));
        if ('' === $kind) {
            $kind = SyncStateManager::KINDS[0];
        }
        if (!in_array($kind, SyncStateManager::KINDS, true)) {
            // jsonSend() exits.
            $this->jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(['error' => _('Unknown kind of item.')])
            );
        }
        if ('snapin' === $kind) {
            Authorization::requirePagePermission('snapin', 'list');
        }

        return $kind;
    }

    /**
     * Storage Sync -> Overview: the sync items and snapins on the left, one
     * item's per-node state on the right.
     *
     * The page needs syncpath.view: Authorization::_subToAction() maps a GET
     * of 'overview', 'overviewPane' and every 'get*' sub to view. The
     * selected item travels as item= (and kind=), never id=: FOGPage loads a
     * SyncPath from id and answers 404 when none has that id.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        // A kind that is not known answers 404; a snapin needs snapin.view.
        $this->_overviewKind();
        $this->title = _('Storage Sync Overview');
        $nodes = self::overviewNodes();
        $nodeOptions = [];
        foreach ($nodes as $n) {
            $nodeOptions[] = [$n['id'], $n['name'], ['group' => $n['group']]];
        }
        $groupOptions = [];
        $seen = [];
        foreach ($nodes as $n) {
            if (isset($seen[$n['group']])) {
                continue;
            }
            $seen[$n['group']] = true;
            $groupOptions[] = [$n['group'], $n['groupName']];
        }
        $operations = BackgroundOperationOverview::operations();
        if ($operations) {
            echo '<div class="nav nav-tabs mb-3" role="tablist">'
                . '<button class="nav-link active" id="syncpath-storage-tab" type="button"'
                . ' role="tab" data-bs-toggle="tab" data-bs-target="#syncpath-storage-pane"'
                . ' aria-controls="syncpath-storage-pane" aria-selected="true">'
                . \Initiator::e(_('Sync Items and Snapins')) . '</button>'
                . '<button class="nav-link" id="syncpath-operations-tab" type="button"'
                . ' role="tab" data-bs-toggle="tab" data-bs-target="#syncpath-operations-pane"'
                . ' aria-controls="syncpath-operations-pane" aria-selected="false">'
                . \Initiator::e(_('Background Operations')) . '</button></div>'
                . '<div class="tab-content"><div class="tab-pane active" id="syncpath-storage-pane"'
                . ' role="tabpanel" aria-labelledby="syncpath-storage-tab">';
        }
        echo self::renderOverviewShell(
            [
                'slug' => 'syncpath',
                'node' => 'syncpath',
                'listSub' => 'getOverviewSyncItems',
                'itemsKey' => 'items',
                'badgeKey' => 'problems',
                'idParam' => 'item',
                // The same default _overviewKind() applies server side.
                'defaultKind' => SyncStateManager::KINDS[0],
                'selected' => (int)self::requestParam('item', 0),
                'listTitle' => _('Sync Items and Snapins'),
                'searchLabel' => _('Search sync items and snapins'),
                'emptyText' => _('Select a sync item or snapin to see where it is copied.'),
                'filters' => [
                    [
                        'name' => 'group',
                        'label' => _('Storage Group'),
                        'options' => $groupOptions
                    ],
                    [
                        // Not `node`: that is the routing parameter.
                        'name' => 'storagenode',
                        'label' => _('Storage Node'),
                        'options' => $nodeOptions
                    ]
                ],
                'i18n' => [
                    'noItems' => _('No sync item or snapin matches.'),
                    'more' => _('Showing the first %d items. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this item.')
                ]
            ]
        );
        if ($operations) {
            echo '</div>';
            $this->_operationsOverviewPane($operations);
            echo '</div>';
        }
        // Once, here, not in the pane: the pane is replaced on every
        // selection. The list the Nodes in Sync and Problems counts open.
        echo self::overviewListModal(['storagenode']);
    }

    /**
     * The read-only snapshot for the background operations tab.
     *
     * @return never
     */
    public function getOverviewBackgroundOperations()
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if (!BackgroundOperationOverview::operations()) {
            $this->jsonSend(HTTPResponseCodes::HTTP_FORBIDDEN, '{}');
        }
        $snapshot = BackgroundOperationOverview::snapshot();
        if (null === $snapshot) {
            $this->jsonSend(HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR, '{}');
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_OK,
            json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    /**
     * Render the background operations tab.
     *
     * @param array $operations Authorized operation metadata.
     *
     * @return void
     */
    private function _operationsOverviewPane(array $operations)
    {
        $i18n = [
            'operations' => $operations,
            'yes' => _('Yes'),
            'no' => _('No'),
            'disabled' => _('Disabled'),
            'unreachable' => _('Unreachable since %s'),
            'recordedAt' => _('Recorded %s'),
            'configuredSource' => _('Configured source: %s'),
            'configuredPool' => _('Configured target pool: %s'),
            'imageGeneration' => _('Current image generation: %s'),
            'loading' => _('Loading background operations…'),
            'loadFail' => _('Unable to load background operations.'),
            'empty' => _('No background operations are visible.'),
            'noMatches' => _('No background operations match.'),
            'truncated' => sprintf(
                _('Showing up to %d rows per operation. Metadata limits may leave some states unknown. Filters apply to the displayed snapshot.'),
                BackgroundOperationOverview::ROW_LIMIT
            )
        ];
        echo '<div class="tab-pane" id="syncpath-operations-pane" role="tabpanel"'
            . ' aria-labelledby="syncpath-operations-tab" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">'
            . '<div class="card"><div class="card-body">'
            . '<div class="row g-2 mb-3"><div class="col-md-5">'
            . '<label for="syncpath-operations-search" class="form-label">'
            . \Initiator::e(_('Search by image, source or destination')) . '</label>'
            . '<input type="search" class="form-control" id="syncpath-operations-search">'
            . '</div><div class="col-md-4"><label for="syncpath-operations-type" class="form-label">'
            . \Initiator::e(_('Operation')) . '</label>'
            . '<select class="form-select" id="syncpath-operations-type"><option value="">'
            . \Initiator::e(_('All operations')) . '</option>';
        foreach ($operations as $operation => $metadata) {
            echo '<option value="' . \Initiator::e($operation) . '">'
                . \Initiator::e($metadata['label']) . '</option>';
        }
        echo '</select></div><div class="col-md-3">'
            . '<label for="syncpath-operations-status" class="form-label">'
            . \Initiator::e(_('Status')) . '</label>'
            . '<select class="form-select" id="syncpath-operations-status"><option value="">'
            . \Initiator::e(_('All statuses')) . '</option></select></div></div>'
            . '<p class="small text-muted" role="status"></p>'
            . '<div class="table-responsive"><table class="table table-sm table-striped mb-0">'
            . '<thead><tr>';
        foreach ([
            _('Operation'), _('Source'), _('Destination'), _('Image'),
            _('Recorded Generation'), _('Current Local Generation'), _('Status'),
            _('Requested'), _('Automatic'), _('Last Attempt'), _('Last Success'), _('Details')
        ] as $label) {
            echo '<th scope="col">' . \Initiator::e($label) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table></div></div></div></div>';
    }

    /**
     * One item's per-node state, as an HTML fragment for the Overview page.
     *
     * The markup ships with empty placeholders. fog.syncpath.overview.js
     * fills it from getOverview() every 10 minutes.
     *
     * @return void
     */
    public function overviewPane()
    {
        $kind = $this->_overviewKind();
        $itemID = (int)self::requestParam('item', 0);
        $item = self::_overviewItem($kind, $itemID);
        if (null === $item) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(['error' => _('Unable to load this item.')])
            );
        }
        $editNode = 'snapin' === $kind ? 'snapin' : 'syncpath';
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=' . $editNode . '&sub=edit&id=' . $itemID . '">'
            . \Initiator::e(self::_overviewLabel($kind, $item['name']))
            . '</a>';
        echo '</h3>';
        if (!$item['copied']) {
            echo '<p class="text-muted">'
                . \Initiator::e(
                    _('Storage Sync does not copy this item: it is disabled or not set to replicate.')
                )
                . '</p>';
            return;
        }
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'cycle' => _('Last service cycle: %s'),
            'noCycle' => _('No cycle recorded'),
            'master' => _('Master'),
            'member' => _('Member'),
            'notChecked' => _('Not checked yet'),
            'copyStarted' => _('Copy started %s'),
            'noRows' => _('No storage node is in scope.'),
            'states' => [
                'insync' => _('In sync'),
                'copying' => _('Copying'),
                'running' => _('Copy already running'),
                'offline' => _('Offline'),
                'failed' => _('Failed'),
                'refused' => _('Refused'),
                'pending' => _('Waiting for a hash check')
            ]
        ];
        echo '<div id="syncpath-overview-card" data-item-id="' . $itemID
            . '" data-kind="' . \Initiator::e($kind) . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">';
        echo '<p class="small text-muted" id="syncpath-overview-cycle"></p>';
        echo self::renderStatTiles(
            [
                [
                    'id' => 'syncpath-overview-tile-insync',
                    'value' => '—',
                    'label' => _('Nodes in Sync')
                ],
                [
                    'id' => 'syncpath-overview-tile-problems',
                    'value' => '—',
                    'label' => _('Problems')
                ],
                [
                    'id' => 'syncpath-overview-tile-lastcopy',
                    'value' => '—',
                    'label' => _('Last Copy')
                ]
            ],
            4
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Nodes') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="syncpath-overview-nodes" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Storage Node'),
                _('Storage Group'),
                _('Role'),
                _('State'),
                _('Last Check'),
                _('Message')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 minutes.') . '</p>';
        echo '</div>';
    }

    /**
     * The sync items and snapins for the Overview list, as JSON.
     *
     * Snapins are listed only to a user who holds snapin.view, as the list
     * page does. The group and node filters keep an item that has a target
     * in scope.
     *
     * @return void
     */
    public function getOverviewSyncItems()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewItems(
                    trim((string)self::requestParam('search', '')),
                    Authorization::can('snapin.view'),
                    (int)self::requestParam('group', 0),
                    (int)self::requestParam('storagenode', 0)
                )
            )
        );
    }

    /**
     * Sends one item's per-node state as JSON, for the 10 minute poll.
     *
     * The get prefix maps to the view permission in Authorization.
     *
     * @return void
     */
    public function getOverview()
    {
        header('Content-type: application/json');
        $kind = $this->_overviewKind();
        $itemID = (int)self::requestParam('item', 0);
        $item = self::_overviewItem($kind, $itemID);
        if (null === $item) {
            $this->jsonSend(HTTPResponseCodes::HTTP_NOT_FOUND, json_encode([]));
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewPaneData(
                    $kind,
                    $itemID,
                    $item,
                    (int)self::requestParam('group', 0),
                    (int)self::requestParam('storagenode', 0)
                )
            )
        );
    }

    /**
     * The list label of an item: its kind, then its name.
     *
     * @param string $kind The kind.
     * @param string $name The item's name.
     *
     * @return string
     */
    private static function _overviewLabel($kind, $name)
    {
        return 'snapin' === $kind
            ? sprintf(_('Snapin: %s'), $name)
            : sprintf(_('Sync item: %s'), $name);
    }

    /**
     * Runs a read and answers its rows. PDODB answers no rows with false.
     *
     * @param string $sql   The statement.
     * @param array  $binds The binds.
     *
     * @return array
     */
    private static function _overviewQuery($sql, array $binds = [])
    {
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();

        return is_array($rows) ? $rows : [];
    }

    /**
     * The sync items or snapins, by name.
     *
     * A snapin follows the site scope of the snapin list.
     *
     * @param string $kind   The kind.
     * @param string $search Text the name must contain; '' for all.
     * @param int    $itemID One item, or 0 for all.
     *
     * @return array List of [id, name, copied], where copied is true when
     *               the item is enabled and set to replicate.
     */
    private static function _overviewItemRows($kind, $search, $itemID = 0)
    {
        if ('snapin' === $kind) {
            $sql = 'SELECT `sID` AS `id`, `sName` AS `name`, '
                . '`sEnabled` AS `en`, `sReplicate` AS `rep` '
                . 'FROM `snapins` WHERE 1=1';
            $idCol = '`sID`';
            $nameCol = '`sName`';
            $scope = Authorization::scopedObjectWhere('snapin', '`snapins`.`sID`');
            if (null !== $scope) {
                $sql .= ' AND (' . $scope . ')';
            }
        } else {
            $sql = 'SELECT `spID` AS `id`, `spName` AS `name`, '
                . '`spIsEnabled` AS `en`, `spToReplicate` AS `rep` '
                . 'FROM `syncPaths` WHERE 1=1';
            $idCol = '`spID`';
            $nameCol = '`spName`';
        }
        $binds = [];
        if ($itemID > 0) {
            $sql .= ' AND ' . $idCol . ' = :item';
            $binds[':item'] = $itemID;
        }
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= ' AND ' . $nameCol . " LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY ' . $nameCol . ' ASC';
        $out = [];
        foreach (self::_overviewQuery($sql, $binds) as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'copied' => '1' === (string)$row['en']
                    && '1' === (string)$row['rep']
            ];
        }

        return $out;
    }

    /**
     * One item, or null when there is none.
     *
     * @param string $kind   The kind.
     * @param int    $itemID The id.
     *
     * @return array|null [id, name, copied]
     */
    private static function _overviewItem($kind, $itemID)
    {
        if ($itemID < 1) {
            return null;
        }
        $rows = self::_overviewItemRows($kind, '', $itemID);

        return $rows[0] ?? null;
    }

    /**
     * The storage groups each item is associated with.
     *
     * @param string $kind The kind.
     *
     * @return array [itemID => [groupID => isPrimary]]
     */
    private static function _overviewAssoc($kind)
    {
        $sql = 'snapin' === $kind
            ? 'SELECT `sgaSnapinID` AS `item`, `sgaStorageGroupID` AS `grp`, '
                . '`sgaPrimary` AS `prim` FROM `snapinGroupAssoc`'
            : 'SELECT `spgaSyncPathID` AS `item`, '
                . '`spgaStorageGroupID` AS `grp`, `spgaPrimary` AS `prim` '
                . 'FROM `syncPathGroupAssoc`';
        $out = [];
        foreach (self::_overviewQuery($sql) as $row) {
            $out[(int)$row['item']][(int)$row['grp']]
                = '1' === (string)$row['prim'];
        }
        if ('snapin' === $kind) {
            // With no flag the lowest group is the primary one, as
            // Snapin::getPrimaryGroup() answers. A sync path has no default.
            foreach ($out as &$groups) {
                if (!in_array(true, $groups, true)) {
                    $groups[min(array_keys($groups))] = true;
                }
            }
            unset($groups);
        }

        return $out;
    }

    /**
     * The enabled storage nodes, with their group.
     *
     * Named columns only: nfsGroupMembers carries the node's credentials in
     * the same row.
     *
     * @return array List of [id, name, group, groupName, master].
     */
    public static function overviewNodes()
    {
        $rows = self::_overviewQuery(
            'SELECT `ngmID` AS `id`, `ngmMemberName` AS `name`, '
            . '`ngmGroupID` AS `grp`, `nfsGroups`.`ngName` AS `gname`, '
            . '`ngmIsMasterNode` AS `master` FROM `nfsGroupMembers` '
            . 'JOIN `nfsGroups` ON `nfsGroups`.`ngID` = '
            . '`nfsGroupMembers`.`ngmGroupID` '
            . "WHERE `ngmIsEnabled` = '1' "
            . 'ORDER BY `nfsGroups`.`ngName` ASC, '
            . '`ngmIsMasterNode` DESC, `ngmMemberName` ASC'
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'group' => (int)$row['grp'],
                'groupName' => (string)$row['gname'],
                'master' => '1' === (string)$row['master']
            ];
        }

        return $out;
    }

    /**
     * The nodes the Storage Sync service copies an item to.
     *
     * The same rule as FOGReplicator::_replicateGroup(), read from the
     * database and never from a node. Only a group with an enabled master
     * node runs a pass.
     *
     *   - Node pass: each such group copies to its enabled members (not its
     *     master), from its own master. A replicator with nodesInEveryGroup
     *     (the sync items) does this for every group, associated or not.
     *     A snapin does it for the groups it is associated with.
     *   - Group pass: the primary group's master copies to the master of
     *     each other associated group. No primary group means no group
     *     pass.
     *
     * @param array $nodes      overviewNodes().
     * @param array $assoc      [groupID => isPrimary] of the item.
     * @param bool  $everyGroup True for a sync item.
     *
     * @return array The nodes that are targets, in the order of $nodes.
     */
    public static function overviewTargets(array $nodes, array $assoc, $everyGroup)
    {
        $hasMaster = [];
        foreach ($nodes as $n) {
            if ($n['master']) {
                $hasMaster[$n['group']] = true;
            }
        }
        $primary = 0;
        foreach ($assoc as $groupID => $isPrimary) {
            if ($isPrimary) {
                $primary = (int)$groupID;
                break;
            }
        }
        $groupPass = $primary > 0 && isset($hasMaster[$primary]);
        $out = [];
        foreach ($nodes as $n) {
            $g = $n['group'];
            if (!$n['master']) {
                if (isset($hasMaster[$g]) && ($everyGroup || isset($assoc[$g]))) {
                    $out[] = $n;
                }
                continue;
            }
            if ($groupPass && $g !== $primary && isset($assoc[$g])) {
                $out[] = $n;
            }
        }

        return $out;
    }

    /**
     * What the service recorded for one kind.
     *
     * @param string $kind   The kind.
     * @param int    $itemID One item, or 0 for all.
     *
     * @return array [itemID => [nodeID => row]]
     */
    public static function overviewStates($kind, $itemID = 0)
    {
        $sql = 'SELECT `ssItemID` AS `item`, `ssNodeID` AS `node`, '
            . '`ssState` AS `state`, `ssLastCheck` AS `chk`, '
            . '`ssLastChange` AS `chg`, `ssMessage` AS `msg` '
            . 'FROM `syncStates` WHERE `ssKind` = :kind';
        $binds = [':kind' => (string)$kind];
        if ($itemID > 0) {
            $sql .= ' AND `ssItemID` = :item';
            $binds[':item'] = (int)$itemID;
        }
        $out = [];
        foreach (self::_overviewQuery($sql, $binds) as $row) {
            $out[(int)$row['item']][(int)$row['node']] = [
                'state' => (string)$row['state'],
                'lastCheck' => (string)$row['chk'],
                'lastChange' => (string)$row['chg'],
                'message' => (string)$row['msg']
            ];
        }

        return $out;
    }

    /**
     * The target nodes in scope, each with its recorded state.
     *
     * @param array $targets overviewTargets().
     * @param array $states  The item's [nodeID => row] from overviewStates().
     * @param int   $group   Keep one storage group; 0 for all.
     * @param int   $node    Keep one storage node; 0 for all.
     *
     * @return array List of the target with 'state' (empty when the service
     *               has not checked the node), 'lastCheck', 'lastChange' and
     *               'message'.
     */
    public static function overviewRows(array $targets, array $states, $group, $node)
    {
        $out = [];
        foreach ($targets as $t) {
            if ($group > 0 && $t['group'] !== (int)$group) {
                continue;
            }
            if ($node > 0 && $t['id'] !== (int)$node) {
                continue;
            }
            $s = $states[$t['id']] ?? [];
            $out[] = $t + [
                'state' => $s['state'] ?? '',
                'lastCheck' => $s['lastCheck'] ?? '',
                'lastChange' => $s['lastChange'] ?? '',
                'message' => $s['message'] ?? ''
            ];
        }

        return $out;
    }

    /**
     * The tile and badge numbers of the rows in scope.
     *
     * A problem is failed, offline or refused. A pending state (a hash not
     * yet confirmed) is not one.
     *
     * @param array $rows overviewRows().
     *
     * @return array ['total', 'insync', 'problems', 'severe', 'lastCopy']
     *               severe is true when any row is failed or offline.
     */
    public static function overviewSummary(array $rows)
    {
        $sum = [
            'total' => count($rows),
            'insync' => 0,
            'problems' => 0,
            'severe' => false,
            'lastCopy' => ''
        ];
        foreach ($rows as $r) {
            if ('insync' === $r['state']) {
                $sum['insync']++;
                if ($r['lastChange'] > $sum['lastCopy']) {
                    $sum['lastCopy'] = $r['lastChange'];
                }
            } elseif (in_array($r['state'], ['failed', 'offline'], true)) {
                $sum['problems']++;
                $sum['severe'] = true;
            } elseif ('refused' === $r['state']) {
                $sum['problems']++;
            }
        }

        return $sum;
    }

    /**
     * The node rows of one item: its targets, joined to its states, and
     * filtered by group and node. The list and the pane both use it.
     *
     * @param string $kind   The kind.
     * @param array  $item   The item row; 'copied' says the service copies it.
     * @param array  $nodes  overviewNodes().
     * @param array  $assoc  The item's associated storage groups.
     * @param array  $states The item's stored states, by node.
     * @param int    $group  Keep one storage group; 0 for all.
     * @param int    $node   Keep one storage node; 0 for all.
     *
     * @return array overviewRows() rows.
     */
    private static function _overviewItemTargetRows(
        $kind,
        array $item,
        array $nodes,
        array $assoc,
        array $states,
        $group,
        $node
    ) {
        // An item the service does not copy has no target.
        $targets = $item['copied']
            ? self::overviewTargets($nodes, $assoc, 'syncpath' === $kind)
            : [];

        return self::overviewRows($targets, $states, $group, $node);
    }

    /**
     * The Overview list.
     *
     * @param string $search       Text the name must contain; '' for all.
     * @param bool   $withSnapins  True when the user holds snapin.view.
     * @param int    $group        Keep items that target this group; 0 for all.
     * @param int    $node         Keep items that target this node; 0 for all.
     *
     * @return array ['items' => [id, kind, name, problems, badgeClass],
     *               'more' => bool]
     */
    public static function overviewItems($search, $withSnapins, $group, $node)
    {
        $nodes = self::overviewNodes();
        $filtered = $group > 0 || $node > 0;
        $out = [];
        foreach (SyncStateManager::KINDS as $kind) {
            if ('snapin' === $kind && !$withSnapins) {
                continue;
            }
            $items = self::_overviewItemRows($kind, $search);
            if (!$items) {
                continue;
            }
            $assoc = self::_overviewAssoc($kind);
            $states = self::overviewStates($kind);
            foreach ($items as $item) {
                $rows = self::_overviewItemTargetRows(
                    $kind,
                    $item,
                    $nodes,
                    $assoc[$item['id']] ?? [],
                    $states[$item['id']] ?? [],
                    $group,
                    $node
                );
                if ($filtered && !$rows) {
                    continue;
                }
                $sum = self::overviewSummary($rows);
                $out[] = [
                    'id' => $item['id'],
                    'kind' => $kind,
                    'name' => self::_overviewLabel($kind, $item['name']),
                    'problems' => $sum['problems'],
                    'badgeClass' => $sum['severe']
                        ? 'text-bg-danger'
                        : 'text-bg-warning'
                ];
            }
        }

        return [
            'items' => array_slice($out, 0, self::OVERVIEW_ITEM_ROWS),
            'more' => count($out) > self::OVERVIEW_ITEM_ROWS
        ];
    }

    /**
     * A stored date for display, or '' when there is none.
     *
     * @param string $date A database date.
     *
     * @return string
     */
    private static function _overviewTime($date)
    {
        if ('' === $date || 0 === strpos($date, '0000')) {
            return '';
        }

        return (string)self::formatTime($date, self::displayFormat('datetime'));
    }

    /**
     * The numbers and the node table of one item's pane.
     *
     * @param string $kind   The kind.
     * @param int    $itemID The item.
     * @param array  $item   The item row.
     * @param int    $group  Keep one storage group; 0 for all.
     * @param int    $node   Keep one storage node; 0 for all.
     *
     * @return array
     */
    public static function overviewPaneData($kind, $itemID, array $item, $group, $node)
    {
        $assoc = self::_overviewAssoc($kind);
        $rows = self::_overviewItemTargetRows(
            $kind,
            $item,
            self::overviewNodes(),
            $assoc[$itemID] ?? [],
            self::overviewStates($kind, $itemID)[$itemID] ?? [],
            $group,
            $node
        );
        $sum = self::overviewSummary($rows);
        // The newest cycle end among the masters of the groups in scope.
        $groupIDs = array_values(array_unique(array_column($rows, 'group')));
        $cycle = '';
        if ($groupIDs) {
            $found = self::_overviewQuery(
                'SELECT MAX(`ngmSyncCycleEnd`) AS `cycle` '
                . 'FROM `nfsGroupMembers` '
                . "WHERE `ngmIsMasterNode` = '1' AND `ngmGroupID` IN ("
                . implode(',', array_map('intval', $groupIDs)) . ')'
            );
            $cycle = (string)($found[0]['cycle'] ?? '');
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => $r['id'],
                'name' => $r['name'],
                'group' => $r['groupName'],
                'master' => $r['master'],
                'state' => $r['state'],
                'lastCheck' => self::_overviewTime($r['lastCheck']),
                'lastChange' => self::_overviewTime($r['lastChange']),
                'message' => $r['message']
            ];
        }

        return [
            'cycle' => self::_overviewTime($cycle),
            'total' => $sum['total'],
            'insync' => $sum['insync'],
            'problems' => $sum['problems'],
            'lastCopy' => self::_overviewTime($sum['lastCopy']),
            'rows' => $out
        ];
    }
}
