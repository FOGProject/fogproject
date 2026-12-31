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
use FOG\Managers\StorageGroupManager;
use FOG\Managers\SyncStateManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\SyncNow;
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
 * copied to every node (Authorization::coreRegistry()). Every write of a sync
 * item is a page POST that goes through SyncPath::save(). The model audits the
 * field and association changes. A change of the primary group is named on the
 * request's audit row, and so is the reason a write is refused.
 *
 * The page also shows the snapins and the images, and changes them (#3844).
 * Each of those writes is a post to the page of the item, so it needs
 * snapin.edit or image.edit. A syncpath permission never changes one.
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
     * The grid selects, for the buttons of itemSwitchActions() (#3844).
     *
     * @var bool
     */
    public $selectable = true;
    /**
     * There is no Delete selected: an item is deleted from its own page, and
     * deletemulti() refuses the post. Route::deletemass() refuses a built-in
     * item as well (#3158).
     *
     * @var string
     */
    public $deleteSub = '';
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
     * The title of the create dialog. "Syncpath" is not a name that a user
     * sees.
     *
     * @return string
     */
    protected function createModalTitle()
    {
        return _('Create New Storage Sync Item');
    }
    /**
     * The four buttons of the list that set Enabled and Replicate (#3844).
     *
     * FOGPage::process() draws them for a user whose post is accepted. Static,
     * as ImageManagement::itemSwitchActions(): a public method that is not
     * static is a sub.
     *
     * @return array ['button' => string, 'modal' => string]
     */
    public static function itemSwitchActions()
    {
        return [
            'button' => self::itemSwitchButtons(self::_disableText('syncpath'), null, 'syncpath'),
            'modal' => ''
        ];
    }
    /**
     * What Disable also does to an item, for the question before it. The text
     * of the item's own page.
     *
     * @param string $kind syncpath, snapin or image.
     *
     * @return string
     */
    private static function _disableText($kind)
    {
        return 'image' === $kind
            ? _('FOG refuses a deploy of a disabled image.')
            : '';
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
                'snapin',
                _('Snapins'),
                _('The Storage Sync service copies these snapins. A user who may edit snapins can change Enabled and Replicate here. The other settings are on the page of each snapin.'),
                'syncpath-snapins',
                _('File')
            );
        }
        // The service copies images too, so the list shows them (#2336
        // step 5). A user without image.view gets no card.
        if (Authorization::can('image.view')) {
            echo $this->_itemCard(
                'image',
                _('Images'),
                _('The Storage Sync service copies these images. A user who may edit images can change Enabled and Replicate here. The other settings are on the page of each image.'),
                'syncpath-images',
                _('Path'),
                true
            );
        }
    }
    /**
     * A card under the sync items grid (#2336).
     *
     * Shared by the Snapins card and the Images card (#2336 step 5). The
     * grid has its own id, so its saved layout is its own. It has no delete
     * or create: the item is set up on its own page, and the Storage Sync
     * service copies it (#2386). It has the buttons for Enabled and Replicate
     * for a user who may edit the items (#3844).
     *
     * @param string $kind     snapin or image
     * @param string $title    the card title
     * @param string $help     the help line under the title
     * @param string $tableId  the id of the grid
     * @param string $fileHead the header of the second column
     * @param bool   $withNewest add the Newest Copy column (images only)
     *
     * @return string
     */
    private function _itemCard(
        $kind,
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
        $buttons = '';
        if (self::mayPost($kind, 'itemswitch')) {
            $buttons = self::actionBox(self::itemSwitchButtons(self::_disableText($kind), null, $kind));
        }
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
            . $buttons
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
                . 'the edit page of the item after you create it.'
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
     * The seconds without a sign of the service after which the Overview shows
     * the time of the last sign of a Sync now that is active (#3848).
     *
     * @var int
     */
    const SYNC_NOW_SILENT = 600;

    /**
     * The kinds the Overview shows, in the order of the list. The key is the
     * value of the Type filter: fog.overview.js reads only numbers.
     *
     * Not SyncStateManager::KINDS. That is the list of the kinds that have
     * rows in syncStates, and an image has none (#3844).
     *
     * @var array
     */
    const OVERVIEW_KINDS = [1 => 'syncpath', 2 => 'snapin', 3 => 'image'];

    /**
     * The kinds that the user may view.
     *
     * @return array A part of OVERVIEW_KINDS, with the same keys.
     */
    private static function _viewableKinds()
    {
        return array_filter(
            self::OVERVIEW_KINDS,
            static function ($kind) {
                return Authorization::can($kind . '.view');
            }
        );
    }

    /**
     * The kinds that the user may add to a storage group from the Overview.
     *
     * The add is a post to the edit sub of the item's own page. A sync item
     * is not one of them: its storage groups are set on its own page.
     *
     * @return array A part of OVERVIEW_KINDS, with the same keys.
     */
    private static function _addToGroupKinds()
    {
        return array_filter(
            self::_viewableKinds(),
            static function ($kind) {
                return 'syncpath' !== $kind && self::mayPost($kind, 'edit');
            }
        );
    }

    /**
     * Reads and checks the kind of the request.
     *
     * The ids of the kinds overlap, so a selected item always carries its
     * kind. No kind means a sync item (the first of SyncStateManager::KINDS).
     * A kind that is not in OVERVIEW_KINDS answers 404. A snapin needs
     * snapin.view and an image needs image.view, the permission of its own
     * list: requirePagePermission() refuses the way every page refuses.
     *
     * @return string The kind.
     */
    private function _overviewKind()
    {
        $kind = trim((string)self::requestParam('kind', ''));
        if ('' === $kind) {
            $kind = SyncStateManager::KINDS[0];
        }
        if (!in_array($kind, self::OVERVIEW_KINDS, true)) {
            // jsonSend() exits.
            $this->jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(['error' => _('Unknown kind of item.')])
            );
        }
        if ('syncpath' !== $kind) {
            Authorization::requirePagePermission($kind, 'list');
        }

        return $kind;
    }

    /**
     * Storage Sync -> Overview: the sync items, snapins and images on the
     * left, one item's settings and per-node state on the right.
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
        // Answers 404 or 403 for a kind that the user cannot open.
        $this->_overviewKind();
        $this->title = _('Storage Sync Overview');
        $nodes = self::_onlyVisible(self::overviewNodes(), Authorization::scopedObjectIDs('storagenode'));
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
        $typeNames = [
            'syncpath' => _('Sync items'),
            'snapin' => _('Snapins'),
            'image' => _('Images')
        ];
        $typeOptions = [];
        foreach (self::_viewableKinds() as $type => $kind) {
            $typeOptions[] = [$type, $typeNames[$kind]];
        }
        $operations = BackgroundOperationOverview::operations();
        if ($operations) {
            echo '<div class="nav nav-tabs mb-3" role="tablist">'
                . '<button class="nav-link active" id="syncpath-storage-tab" type="button"'
                . ' role="tab" data-bs-toggle="tab" data-bs-target="#syncpath-storage-pane"'
                . ' aria-controls="syncpath-storage-pane" aria-selected="true">'
                . \Initiator::e(_('Sync Items, Snapins and Images')) . '</button>'
                . '<button class="nav-link" id="syncpath-operations-tab" type="button"'
                . ' role="tab" data-bs-toggle="tab" data-bs-target="#syncpath-operations-pane"'
                . ' aria-controls="syncpath-operations-pane" aria-selected="false">'
                . \Initiator::e(_('Background Operations')) . '</button></div>'
                . '<div class="tab-content"><div class="tab-pane active" id="syncpath-storage-pane"'
                . ' role="tabpanel" aria-labelledby="syncpath-storage-tab">';
        }
        $mayCreate = self::mayPost('syncpath', 'add');
        $addKinds = self::_addToGroupKinds();
        echo self::_overviewButtons($mayCreate, [] !== $addKinds);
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
                'listTitle' => _('Sync Items, Snapins and Images'),
                'searchLabel' => _('Search sync items, snapins and images'),
                'emptyText' => _('Select a sync item, a snapin or an image to see where it is copied.'),
                'filters' => [
                    [
                        // Not `type`: that is a global of the page classes.
                        'name' => 'itemtype',
                        'label' => _('Type'),
                        'options' => $typeOptions
                    ],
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
                    'noItems' => _('No sync item, snapin or image matches.'),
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
        if ($mayCreate) {
            echo $this->renderCreateModal();
        }
        if ($addKinds) {
            echo self::_addToGroupModal($addKinds);
        }
        if (self::mayPost('syncpath', 'syncnow')) {
            echo self::_syncNowModal();
        }
    }

    /**
     * The buttons above the Overview list (#3844).
     *
     * @param bool $create   Draw Create New Storage Sync Item.
     * @param bool $addGroup Draw Add image or snapin.
     *
     * @return string Empty when the user may use neither.
     */
    private static function _overviewButtons($create, $addGroup)
    {
        $html = '';
        if ($create) {
            $html .= self::makeButton(
                'createnew',
                _('Create New Storage Sync Item'),
                'btn btn-primary float-end',
                'type="button"'
            );
        }
        if ($addGroup) {
            $html .= self::makeButton(
                'syncpath-overview-additem',
                _('Add image or snapin'),
                // One primary button in a run: the one on the right.
                'btn ' . ($create ? 'btn-secondary' : 'btn-primary') . ' float-end',
                'type="button"'
            );
        }

        return '' === $html ? '' : '<div class="clearfix mb-3">' . $html . '</div>';
    }

    /**
     * The dialog that adds an image or a snapin to a storage group (#3844).
     *
     * fog.syncpath.overview.js fills Item from the Overview list of the kind,
     * and sends what the Storage Groups tab of the item sends. There is no
     * handler for it here: the page of the item checks the permission, the
     * scope and the item.
     *
     * @param array $kinds _addToGroupKinds(), not empty.
     *
     * @return string
     */
    private static function _addToGroupModal(array $kinds)
    {
        $names = array_intersect_key(
            ['snapin' => _('Snapin'), 'image' => _('Image')],
            array_flip($kinds)
        );
        $labelClass = 'col-sm-3 col-form-label';

        return self::makeModal(
            'syncpath-addgroup-modal',
            _('Add to a storage group'),
            self::formFields(
                [
                    self::makeLabel($labelClass, 'syncpath-addgroup-kind', _('Type'))
                        => self::selectForm(
                            'syncpath-addgroup-kind',
                            $names,
                            array_keys($names)[0],
                            true
                        ),
                    self::makeLabel($labelClass, 'syncpath-addgroup-item', _('Item'))
                        => '<select class="form-control" id="syncpath-addgroup-item"></select>',
                    self::makeLabel($labelClass, 'syncpath-addgroup-group', _('Storage Group'))
                        => (new StorageGroupManager())
                            ->buildSelectBox('', 'syncpath-addgroup-group')
                ]
            )
            . '<p class="text-danger mb-0" id="syncpath-addgroup-error" role="alert"'
            . ' data-required="'
            . \Initiator::e(_('Choose a type, an item and a storage group.'))
            . '"></p>',
            self::makeButton(
                'syncpath-addgroup-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'syncpath-addgroup-send',
                _('Add'),
                'btn btn-primary float-end',
                'type="button"'
            )
        );
    }

    /**
     * The dialog that asks for a copy of one sync item now (#3848).
     *
     * It ships empty. fog.syncpath.overview.js fills it from the plan of
     * getOverview() when it opens.
     *
     * @return string
     */
    private static function _syncNowModal()
    {
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'follows' => _('%1$s gets the files that %2$s has now.'),
            'noNodes' => _('No storage node can get this item now.'),
            'selectOne' => _('Select %s')
        ];
        $head = '<th><input type="checkbox" class="form-check-input" id="syncpath-syncnow-all"'
            . ' aria-label="' . \Initiator::e(_('Select all storage nodes')) . '"></th>';
        foreach (
            [_('Storage Node'), _('Storage Group'), _('Copied from'), _('State')] as $heading
        ) {
            $head .= '<th>' . \Initiator::e($heading) . '</th>';
        }

        return self::makeModal(
            'syncpath-syncnow-modal',
            _('Sync now'),
            '<div id="syncpath-syncnow" data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '">'
            . '<p class="mb-1"><strong id="syncpath-syncnow-name"></strong></p>'
            . '<p>' . \Initiator::e(_('Folder')) . ': <code id="syncpath-syncnow-path"></code></p>'
            . '<div class="table-responsive"><table class="table table-sm table-striped"'
            . ' id="syncpath-syncnow-nodes"><thead><tr>' . $head . '</tr></thead><tbody></tbody></table></div>'
            . '<div id="syncpath-syncnow-refused" hidden><p class="mb-1">'
            . \Initiator::e(_('These storage nodes cannot be selected:')) . '</p><ul></ul></div>'
            . '<p class="mb-1">'
            . \Initiator::e(_('FOG replaces the files that differ on the selected nodes.')) . ' '
            . \Initiator::e(_('The folder can hold old and new files while the copy runs.')) . '</p>'
            . '<p class="mb-1" id="syncpath-syncnow-replicate" hidden>'
            . \Initiator::e(_('The schedule also copies this item to its other nodes.')) . '</p>'
            . '<ul id="syncpath-syncnow-follows" aria-live="polite"></ul>'
            . '<p class="text-danger mb-0" id="syncpath-syncnow-error" role="alert"></p>'
            . '</div>',
            self::makeButton(
                'syncpath-syncnow-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'syncpath-syncnow-start',
                _('Start'),
                'btn btn-primary float-end',
                'type="button" disabled'
            ),
            '',
            'default',
            'modal-lg modal-dialog-scrollable'
        );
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
            'loading' => _('Loading background operations…'),
            'loadFail' => _('Unable to load background operations.'),
            'empty' => _('No background operations are visible.'),
            'noMatches' => _('No background operations match.'),
            'notAvailable' => _('Not available'),
            'countUnits' => [
                'remote-image-sync' => _('Remote image links'),
                'image-verification' => _('Image and storage node pairs'),
                'image-archive' => _('Retained archive generations'),
                'image-restore' => _('Restore requests'),
                'chunk-index' => _('Index availability per copy'),
                'storage-node-image-replication' => _('Replica observations per image and target node'),
            ],
            'truncated' => sprintf(
                _('Showing up to %d rows per operation. Metadata limits may leave some states unknown. Filters apply to the displayed snapshot.'),
                BackgroundOperationOverview::ROW_LIMIT
            )
        ];
        echo '<div class="tab-pane" id="syncpath-operations-pane" role="tabpanel"'
            . ' aria-labelledby="syncpath-operations-tab" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">'
            . '<div class="card"><div class="card-body">'
            . '<div class="row g-2 mb-3">'
            . '<div class="col-md-4"><label for="syncpath-operations-type" class="form-label">'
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
            . '<div id="syncpath-operations-summary" class="table-responsive mb-3" hidden>'
            . '<table class="table table-sm table-bordered mb-0">'
            . '<caption class="caption-top">' . \Initiator::e(_('Authorized recorded states and retained results')) . '</caption>'
            . '<thead><tr>';
        foreach ([
            _('Operation'), _('Queued'), _('Running (last reported)'), _('Completed'),
            _('Failed'), _('Next planned check'),
        ] as $label) {
            echo '<th scope="col">' . \Initiator::e($label) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table></div>'
            // Not table-responsive: DataTables puts the table in its own scroll box.
            . '<table id="syncpath-operations-table" class="display table table-bordered table-striped">'
            . '<thead><tr>';
        foreach ([
            _('Operation'), _('Source'), _('Destination'), _('Image'),
            _('Recorded Generation'), _('Current Local Generation'), _('Status'),
            _('Requested'), _('Automatic'), _('Last Attempt'), _('Last Success'), _('Details')
        ] as $label) {
            echo '<th scope="col">' . \Initiator::e($label) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table></div></div></div>';
    }

    /**
     * The settings card of one item's pane: Enabled, Replicate, and what the
     * user may do with the item (#3844).
     *
     * The buttons post to the page of the item, so they need the edit
     * permission of that page. A built-in item gets no button, because Storage
     * Sync never copies it. An image that uses the WIM file of another image
     * has no files of its own, so Image::save() refuses Replicate and a storage
     * group.
     *
     * @param string $kind The kind.
     * @param array  $item The item row.
     *
     * @return string
     */
    private static function _overviewSettings($kind, array $item)
    {
        $buttons = '';
        if (!$item['edition'] && in_array($kind, self::_addToGroupKinds(), true)) {
            $buttons .= self::makeButton(
                'syncpath-overview-addgroup',
                _('Add to a storage group'),
                'btn btn-primary float-end',
                'type="button"'
            );
        }
        if (!$item['builtIn'] && self::mayPost($kind, 'itemswitch')) {
            $current = ['isEnabled' => (int)$item['enabled']];
            if (!$item['edition']) {
                $current['toReplicate'] = (int)$item['replicate'];
            }
            $buttons .= self::itemSwitchButtons(self::_disableText($kind), $current, $kind);
        }
        $rows = '';
        foreach (
            [
                [_('Enabled'), $item['enabled']],
                [_('Replicate'), $item['replicate']]
            ] as list($label, $on)
        ) {
            $rows .= '<p class="mb-1">' . \Initiator::e($label)
                . ' <span class="badge text-bg-' . ($on ? 'success' : 'secondary') . '">'
                . \Initiator::e($on ? _('Yes') : _('No')) . '</span></p>';
        }

        return '<div class="card card-primary card-outline mb-3" id="syncpath-overview-settings"'
            . ' data-item-id="' . $item['id'] . '" data-kind="' . \Initiator::e($kind)
            . '" data-name="' . \Initiator::e($item['name']) . '">'
            . '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Settings')) . '</h4></div>'
            . '<div class="card-body">' . $rows . '</div>'
            . ('' === $buttons ? '' : '<div class="card-footer">' . $buttons . '</div>')
            . '</div>';
    }

    /**
     * One item's settings and per-node state, as an HTML fragment for the
     * Overview page.
     *
     * The markup ships with empty placeholders. fog.syncpath.overview.js
     * fills it from getOverview() every 10 minutes, and every 5 seconds while
     * a Sync now of the item runs.
     *
     * A custom sync item that is enabled and not set to replicate is manual
     * only: the schedule skips it and a Sync now copies it (#3848).
     *
     * An image has no sync state, so its pane has no tiles. It shows the
     * integrity of the image on each target node instead (#3844).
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
        $isImage = 'image' === $kind;
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=' . $kind . '&sub=' . ($isImage ? 'overview' : 'edit')
            . '&id=' . $itemID . '">'
            . \Initiator::e(self::_overviewLabel($kind, $item['name']))
            . '</a>';
        echo '</h3>';
        echo self::_overviewSettings($kind, $item);
        if ($item['manual']) {
            echo '<p class="text-muted">'
                . \Initiator::e(_('Manual only: the schedule skips this item. Use Sync now to copy it.'))
                . '</p>';
        } elseif (!$item['copied']) {
            echo '<p class="text-muted">'
                . \Initiator::e(
                    $item['builtIn']
                        ? _('The FOG server serves this built-in item from its script store. Storage Sync does not copy it.')
                        : _('Storage Sync does not copy this item: it is disabled or not set to replicate.')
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
        // A sync item that Sync now cannot copy, a built-in or a disabled one,
        // returned above.
        $syncNow = 'syncpath' === $kind;
        if ($syncNow) {
            $i18n['syncNow'] = [
                SyncNow::WAITING => _('Waiting'),
                SyncNow::COPYING => _('Copying'),
                SyncNow::CHECKING => _('Checking'),
                SyncNow::DONE => _('Done'),
                SyncNow::FAILED => _('Failed')
            ];
            $i18n['waitsFor'] = _('Waiting for the sync service of %s.');
            $i18n['lastSign'] = _('Last sign: %s');
            $i18n['tryAgain'] = _('Try again');
        }
        echo '<div id="syncpath-overview-card" data-item-id="' . $itemID
            . '" data-kind="' . \Initiator::e($kind) . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n)) . '">';
        if ($isImage) {
            echo '<p class="form-text">'
                . \Initiator::e(
                    _('FOG does not record a copy state for an image. This is the result of the last integrity check.')
                )
                . '</p>';
        } else {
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
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Nodes') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="syncpath-overview-nodes" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        $headings = $isImage
            ? [_('Storage Node'), _('Storage Group'), _('Role'), _('Integrity')]
            : [
                _('Storage Node'),
                _('Storage Group'),
                _('Role'),
                _('State'),
                _('Last Check'),
                _('Message')
            ];
        if ($syncNow) {
            $headings[] = _('Sync now');
        }
        foreach ($headings as $heading) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo $syncNow ? self::_syncNowFooter() : '';
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 minutes.')
            . ($syncNow ? ' ' . _('While a Sync now runs, it refreshes every 5 seconds.') : '')
            . '</p>';
        echo '</div>';
    }

    /**
     * The footer of the card Nodes of a sync item: the button Sync now, or why
     * there is none (#3848).
     *
     * The button ships disabled. The script turns it on when it has the plan
     * for the dialog.
     *
     * @return string Empty for a user who may not start a Sync now.
     */
    private static function _syncNowFooter()
    {
        if (!self::mayPost('syncpath', 'syncnow')) {
            return '';
        }
        $off = SyncNow::offReason();

        return '<div class="card-footer">'
            . (
                '' === $off
                    ? self::makeButton(
                        'syncpath-overview-syncnow',
                        _('Sync now'),
                        'btn btn-primary float-end',
                        'type="button" disabled'
                    )
                    : '<p class="form-text mb-0">' . \Initiator::e($off) . '</p>'
            )
            . '</div>';
    }

    /**
     * The sync items, snapins and images for the Overview list, as JSON.
     *
     * Snapins are listed only to a user who holds snapin.view, and images to
     * one who holds image.view, as the list page does. The group and node
     * filters keep an item that has a target in scope.
     *
     * @return void
     */
    public function getOverviewSyncItems()
    {
        header('Content-type: application/json');
        $kinds = self::_viewableKinds();
        $type = (int)self::requestParam('itemtype', 0);
        if (0 !== $type) {
            $kinds = array_intersect_key($kinds, [$type => true]);
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewItems(
                    trim((string)self::requestParam('search', '')),
                    $kinds,
                    (int)self::requestParam('group', 0),
                    (int)self::requestParam('storagenode', 0)
                )
            )
        );
    }

    /**
     * Dispatch anchor for sub=itemswitch. A GET never does the work.
     *
     * @return void
     */
    public function itemswitch()
    {
        self::methodNotAllowed();
    }
    /**
     * Sets Enabled or Replicate of the posted sync items. See
     * FOGPagePost::postItemSwitch().
     *
     * @return void
     */
    public function itemswitchPost()
    {
        $this->postItemSwitch();
    }
    /**
     * Dispatch anchor for sub=syncnow. A GET never does the work.
     *
     * @return void
     */
    public function syncnow()
    {
        self::methodNotAllowed();
    }

    /**
     * Asks for a copy of one sync item to the chosen storage nodes (#3848).
     *
     * The post has `item`, `path` and `nodes[<node ID>] = <source ID>`, as the
     * dialog showed them. Not `id`: FOGPage loads a SyncPath from it. The sub
     * takes syncpath.edit, as each POST that has no rule of its own.
     *
     * One bad node refuses the whole request. SyncNow::request() reads the
     * item and the nodes again, and no request stays without its audit row.
     *
     * @return void
     */
    public function syncnowPost()
    {
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Sync Now Fail');
        $itemID = max(0, (int)filter_var(self::requestParam('item', 0), FILTER_VALIDATE_INT));
        // As sent: the boot-time trim must not make another folder of it.
        $path = (string)self::rawRequestParam('path', '');
        $seen = self::_postedSyncNowNodes();
        $nodeIDs = array_keys($seen ?? []);
        $refused = static function ($outcome, $reason) use ($itemID, $path, $nodeIDs) {
            self::_recordSyncNow(
                $itemID,
                $outcome,
                sprintf(
                    'Sync now refused: %s Folder %s, nodes: %s',
                    SyncNow::storable($reason),
                    SyncNow::storable($path),
                    implode(', ', $nodeIDs)
                )
            );
        };
        try {
            if ($itemID < 1 || null === $seen) {
                throw new \Exception(
                    _('The request has an item or a storage node that is not a number.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // The two checks below answer and exit, and write no row.
            $outside = array_filter(
                $nodeIDs,
                static function ($id) {
                    return !Authorization::objectInScope('storagenode', $id);
                }
            );
            if ($outside || !Authorization::objectInScope('syncpath', $itemID)) {
                $refused(Audit::DENIED, 'out of scope.');
                Audit::markOutcome(Audit::DENIED, 'out of scope');
            }
            Authorization::requirePageObjectScope('syncpath', $itemID);
            Authorization::requirePageObjectScopeMass('storagenode', $nodeIDs);
            $off = SyncNow::offReason();
            if ('' !== $off) {
                throw new \Exception($off, HTTPResponseCodes::HTTP_CONFLICT);
            }
            list($new, $running) = self::_startSyncNow($itemID, $path, $seen);
        } catch (\Exception $e) {
            $refused(Audit::FAILED, $e->getMessage());
            self::sendFail($e, $title);
        }
        $lines = [];
        if ($new) {
            $lines[] = sprintf(_('These storage nodes wait for the copy now: %s.'), implode(', ', $new));
        }
        if ($running) {
            $lines[] = sprintf(_('A Sync now already runs on: %s.'), implode(', ', $running));
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(['msg' => implode(' ', $lines), 'title' => _('Sync now')])
        );
    }

    /**
     * Writes the requests of a Sync now and their audit row, or neither.
     *
     * @param int    $itemID The sync item.
     * @param string $path   Its folder, as the dialog showed it.
     * @param array  $seen   _postedSyncNowNodes().
     *
     * @throws \Exception when the request is refused or not recorded.
     *
     * @return array [names of the nodes that wait now, names of the nodes
     *               whose copy already runs], each by node ID
     */
    private static function _startSyncNow($itemID, $path, array $seen)
    {
        $visible = Authorization::scopedObjectIDs('storagenode');

        return self::$DB->retryTransaction(
            static function () use ($itemID, $path, $seen, $visible) {
                $asked = SyncNow::request($itemID, array_keys($seen), $path, $seen, Audit::actor(), $visible);
                // From the plan, not from states(): this transaction can be
                // older than the active row of another user.
                $names = array_map(
                    static function (array $entry): string {
                        return implode(', ', $entry['names']);
                    },
                    array_intersect_key(SyncNow::plan($itemID, $visible), $seen)
                );
                $new = array_intersect_key($names, array_flip($asked));
                $running = array_diff_key($names, $new);
                $audit = self::_recordSyncNow(
                    $itemID,
                    Audit::ALLOWED,
                    sprintf(
                        'Sync now of the folder %s. Nodes: %s. Already active: %s.',
                        $path,
                        implode(', ', $new) ?: 'none',
                        implode(', ', $running) ?: 'none'
                    ),
                    count($new)
                );
                if (!$audit) {
                    throw new \Exception(_('The audit log could not be written. Nothing was asked for.'));
                }

                return [$new, $running];
            }
        );
    }

    /**
     * Writes the audit row of one Sync now.
     *
     * @param int    $itemID  The sync item.
     * @param string $outcome An outcome of Audit.
     * @param string $text    What happened.
     * @param int    $count   The number of nodes that wait now.
     *
     * @return object|false Audit::recordAside().
     */
    private static function _recordSyncNow($itemID, $outcome, $text, $count = 0)
    {
        return Audit::recordAside(
            [
                'type' => Audit::SYNCPATH_SYNCNOW_REQUESTED,
                'subjectType' => 'syncpath',
                'subjectID' => $itemID,
                'subjectLabel' => self::_overviewItem('syncpath', $itemID)['name'] ?? '',
                'permission' => 'syncpath.edit',
                'outcome' => $outcome,
                'affectedCount' => $count,
                'renderable' => 1,
                'text' => $text
            ]
        );
    }

    /**
     * The posted nodes of a Sync now.
     *
     * @return array|null [nodeID => the source ID the dialog showed], null
     *                    when one of them is not a number.
     */
    private static function _postedSyncNowNodes()
    {
        $posted = self::requestParam('nodes', []);
        if (!is_array($posted)) {
            return null;
        }
        $out = [];
        foreach ($posted as $id => $source) {
            $source = filter_var($source, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (!is_int($id) || $id < 1 || false === $source) {
                return null;
            }
            $out[$id] = $source;
        }

        return $out;
    }

    /**
     * Sends one item's per-node state as JSON, for the poll of the pane.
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
        if ('image' === $kind) {
            return sprintf(_('Image: %s'), $name);
        }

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
     * The sync items, snapins or images, by name.
     *
     * A snapin and an image follow the scope of their own list.
     *
     * @param string $kind   The kind.
     * @param string $search Text the name must contain; '' for all.
     * @param int    $itemID One item, or 0 for all.
     *
     * @return array List of [id, name, path, enabled, replicate, builtIn,
     *               edition, copied, manual]. path is '' for a snapin and an
     *               image. builtIn is true for a built-in sync item. edition
     *               is true for an image that uses the WIM file of another
     *               image. copied is true when the item is enabled and set to
     *               replicate, and is not built-in. manual is true for a sync
     *               item that only a Sync now copies (#3848): the same, but
     *               not set to replicate.
     */
    private static function _overviewItemRows($kind, $search, $itemID = 0)
    {
        $scope = null;
        if ('snapin' === $kind) {
            $sql = 'SELECT `sID` AS `id`, `sName` AS `name`, '
                . '`sEnabled` AS `en`, `sReplicate` AS `rep` '
                . 'FROM `snapins` WHERE 1=1';
            $idCol = '`sID`';
            $nameCol = '`sName`';
            $scope = Authorization::scopedObjectWhere('snapin', '`snapins`.`sID`');
        } elseif ('image' === $kind) {
            $sql = 'SELECT `imageID` AS `id`, `imageName` AS `name`, '
                . '`imageEnabled` AS `en`, `imageReplicate` AS `rep`, '
                . '`imageWimSourceID` AS `src` '
                . 'FROM `images` WHERE 1=1';
            $idCol = '`imageID`';
            $nameCol = '`imageName`';
            $scope = Authorization::scopedObjectWhere('image', '`images`.`imageID`');
        } else {
            $sql = 'SELECT `spID` AS `id`, `spName` AS `name`, '
                . '`spIsEnabled` AS `en`, `spToReplicate` AS `rep`, '
                . '`spPath` AS `path` '
                . 'FROM `syncPaths` WHERE 1=1';
            $idCol = '`spID`';
            $nameCol = '`spName`';
        }
        if (null !== $scope) {
            $sql .= ' AND (' . $scope . ')';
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
            $enabled = '1' === (string)$row['en'];
            $replicate = '1' === (string)$row['rep'];
            $path = (string)($row['path'] ?? '');
            $builtIn = SyncPath::isBuiltInPath($path);
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'path' => $path,
                'enabled' => $enabled,
                'replicate' => $replicate,
                'builtIn' => $builtIn,
                'edition' => (int)($row['src'] ?? 0) > 0,
                'copied' => $enabled && $replicate && !$builtIn,
                'manual' => 'syncpath' === $kind && $enabled && !$replicate && !$builtIn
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
     * @return array|null A row of _overviewItemRows().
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
     * isPrimary marks the group that the service copies from. For an image
     * that is the group with the newest copy, when a capture landed outside
     * the primary group (#2961). ImageSource has that rule.
     *
     * @param string $kind The kind.
     *
     * @return array [itemID => [groupID => isPrimary]]
     */
    private static function _overviewAssoc($kind)
    {
        if ('image' === $kind) {
            $sql = 'SELECT `a`.`igaImageID` AS `item`, '
                . '`a`.`igaStorageGroupID` AS `grp`, '
                . '(`a`.`igaStorageGroupID` = '
                . ImageSource::sourceGroupSubquery('`a`.`igaImageID`')
                . ') AS `prim` FROM `imageGroupAssoc` `a`';
        } elseif ('snapin' === $kind) {
            $sql = 'SELECT `sgaSnapinID` AS `item`, `sgaStorageGroupID` AS `grp`, '
                . '`sgaPrimary` AS `prim` FROM `snapinGroupAssoc`';
        } else {
            $sql = 'SELECT `spgaSyncPathID` AS `item`, '
                . '`spgaStorageGroupID` AS `grp`, `spgaPrimary` AS `prim` '
                . 'FROM `syncPathGroupAssoc`';
        }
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
     * Leaves out the nodes that the user may not see.
     *
     * Call it after the targets are known. The rule for the targets needs
     * every node: a hidden master is still the source of its group.
     *
     * @param array      $nodes   overviewNodes(), or a part of it.
     * @param int[]|null $visible Authorization::scopedObjectIDs().
     *
     * @return array
     */
    private static function _onlyVisible(array $nodes, ?array $visible)
    {
        if (null === $visible) {
            return $nodes;
        }
        $visible = array_flip($visible);

        return array_values(
            array_filter(
                $nodes,
                static function (array $n) use ($visible): bool {
                    return isset($visible[$n['id']]);
                }
            )
        );
    }

    /**
     * The nodes the Storage Sync service copies an item to.
     *
     * SyncNow::sourceGroups() has the rule. Sync now uses the same one.
     *
     * @param array $nodes      overviewNodes().
     * @param array $assoc      [groupID => isPrimary] of the item.
     * @param bool  $everyGroup True for a sync item.
     *
     * @return array The nodes that are targets, in the order of $nodes.
     */
    public static function overviewTargets(array $nodes, array $assoc, $everyGroup)
    {
        $targets = SyncNow::sourceGroups($nodes, $assoc, (bool)$everyGroup);

        return array_values(
            array_filter(
                $nodes,
                static function (array $n) use ($targets): bool {
                    return isset($targets[$n['id']]);
                }
            )
        );
    }

    /**
     * What the service recorded for one kind. Nothing for an image.
     *
     * @param string $kind   The kind.
     * @param int    $itemID One item, or 0 for all.
     *
     * @return array [itemID => [nodeID => row]]
     */
    public static function overviewStates($kind, $itemID = 0)
    {
        if (!in_array($kind, SyncStateManager::KINDS, true)) {
            return [];
        }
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
     * @param string     $kind    The kind.
     * @param array      $item    The item row; 'copied' or 'manual' says that
     *                            the service can copy it.
     * @param array      $nodes   overviewNodes().
     * @param array      $assoc   The item's associated storage groups.
     * @param array      $states  The item's stored states, by node.
     * @param int[]|null $visible Authorization::scopedObjectIDs().
     * @param int        $group   Keep one storage group; 0 for all.
     * @param int        $node    Keep one storage node; 0 for all.
     *
     * @return array overviewRows() rows.
     */
    private static function _overviewItemTargetRows(
        $kind,
        array $item,
        array $nodes,
        array $assoc,
        array $states,
        ?array $visible,
        $group,
        $node
    ) {
        // An item the service does not copy has no target.
        $targets = $item['copied'] || $item['manual']
            ? self::overviewTargets($nodes, $assoc, 'syncpath' === $kind)
            : [];

        return self::overviewRows(self::_onlyVisible($targets, $visible), $states, $group, $node);
    }

    /**
     * The Overview list. An image has no recorded state, so it never has a
     * problem.
     *
     * @param string $search Text the name must contain; '' for all.
     * @param array  $kinds  The kinds to list, a part of OVERVIEW_KINDS. The
     *                       caller checks the view permission of each one.
     * @param int    $group  Keep items that target this group; 0 for all.
     * @param int    $node   Keep items that target this node; 0 for all.
     *
     * @return array ['items' => [id, kind, name, problems, badgeClass],
     *               'more' => bool]
     */
    public static function overviewItems($search, array $kinds, $group, $node)
    {
        $nodes = self::overviewNodes();
        $visible = Authorization::scopedObjectIDs('storagenode');
        $filtered = $group > 0 || $node > 0;
        $out = [];
        foreach ($kinds as $kind) {
            $items = self::_overviewItemRows($kind, $search);
            if (!$items) {
                continue;
            }
            // An image has no problem count, so only a filter needs its groups.
            // The page asks for this list every 10 seconds.
            $assoc = 'image' === $kind && !$filtered
                ? []
                : self::_overviewAssoc($kind);
            $states = self::overviewStates($kind);
            foreach ($items as $item) {
                $rows = self::_overviewItemTargetRows(
                    $kind,
                    $item,
                    $nodes,
                    $assoc[$item['id']] ?? [],
                    $states[$item['id']] ?? [],
                    $visible,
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
     * The last Sync now of an item, as the node table shows it.
     *
     * @param array $row One of SyncNow::states().
     *
     * @return array 'time' is the end, or the request when the row has no end.
     *               'lastSign' is '' unless an active row had no sign of its
     *               service for 10 minutes.
     */
    private static function _syncNowRow(array $row)
    {
        return [
            'state' => $row['state'],
            'active' => $row['active'],
            'time' => self::_overviewTime($row['ended']) ?: self::_overviewTime($row['time']),
            'by' => $row['by'],
            'message' => $row['message'],
            'source' => $row['sourceName'],
            'lastSign' => $row['active'] && $row['silence'] >= self::SYNC_NOW_SILENT
                ? self::_overviewTime($row['seen'])
                : ''
        ];
    }

    /**
     * What a Sync now can copy the item to, for the dialog (#3848).
     *
     * @param array $item   The item row.
     * @param array $plan   SyncNow::plan().
     * @param array $states The item's stored states, by node.
     *
     * @return array ['name', 'path', 'replicate', 'nodes', 'refused']. A
     *               refused entry has the name and the reason.
     */
    private static function _syncNowPlan(array $item, array $plan, array $states)
    {
        $nodes = [];
        $refused = [];
        foreach ($plan as $entry) {
            // Two records of one place get one copy.
            $name = implode(', ', $entry['names']);
            if ('' !== $entry['reason']) {
                $refused[] = ['name' => $name, 'reason' => $entry['reason']];
                continue;
            }
            $state = $states[$entry['id']] ?? [];
            $nodes[] = [
                'id' => $entry['id'],
                'ids' => $entry['ids'],
                'name' => $name,
                'group' => $entry['groupName'],
                'source' => $entry['source'],
                'sourceName' => $entry['sourceName'],
                'state' => $state['state'] ?? '',
                'lastChange' => self::_overviewTime($state['lastChange'] ?? '')
            ];
        }

        return [
            'name' => $item['name'],
            'path' => $item['path'],
            'replicate' => $item['replicate'],
            'nodes' => $nodes,
            'refused' => $refused
        ];
    }

    /**
     * The numbers and the node table of one item's pane. A row of an image
     * also has the integrity of the image on that node.
     *
     * A sync item that a Sync now can copy also has 'syncNow' in each row that
     * had one, and 'active' when one of them runs (#3848). 'plan' is there for
     * a user who can start one now. The group and node filters do not cut it.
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
        $states = self::overviewStates($kind, $itemID)[$itemID] ?? [];
        $visible = Authorization::scopedObjectIDs('storagenode');
        $rows = self::_overviewItemTargetRows(
            $kind,
            $item,
            self::overviewNodes(),
            $assoc[$itemID] ?? [],
            $states,
            $visible,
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
        // The derived state of the Integrity tab, as the Overview of the image
        // shows it. A node with no row is Not Verified.
        $isImage = 'image' === $kind;
        $integrity = $isImage
            ? array_column(ImageIntegrity::rows($itemID), 'state', 'nodeID')
            : [];
        $syncNow = 'syncpath' === $kind && ($item['copied'] || $item['manual']);
        $plan = $syncNow ? SyncNow::plan($itemID, $visible) : [];
        $results = $syncNow ? SyncNow::states($itemID, $visible) : [];
        // Two records of one place have one result, on the first of them.
        $firstOfPlace = [];
        foreach ($plan as $entry) {
            $firstOfPlace += array_fill_keys($entry['ids'], $entry['id']);
        }
        $active = false;
        $out = [];
        foreach ($rows as $r) {
            $row = [
                'id' => $r['id'],
                'name' => $r['name'],
                'group' => $r['groupName'],
                'master' => $r['master'],
                'state' => $r['state'],
                'lastCheck' => self::_overviewTime($r['lastCheck']),
                'lastChange' => self::_overviewTime($r['lastChange']),
                'message' => $r['message']
            ];
            if ($isImage) {
                $state = $integrity[$r['id']] ?? ImageIntegrity::NOT_VERIFIED;
                $row['integrity'] = [
                    'label' => ImageIntegrity::label($state),
                    'color' => ImageIntegrity::STATES[$state]
                ];
            }
            $result = $results[$firstOfPlace[$r['id']] ?? 0] ?? $results[$r['id']] ?? null;
            if (null !== $result) {
                $row['syncNow'] = self::_syncNowRow($result);
                $active = $active || $result['active'];
            }
            $out[] = $row;
        }
        $data = [
            'cycle' => self::_overviewTime($cycle),
            'total' => $sum['total'],
            'insync' => $sum['insync'],
            'problems' => $sum['problems'],
            'lastCopy' => self::_overviewTime($sum['lastCopy']),
            'rows' => $out
        ];
        if ($syncNow) {
            $data['active'] = $active;
            // The scope too, as syncnowPost(): the plan names the folder and the
            // sources, and a Start of an item out of scope is refused.
            if (self::mayPost('syncpath', 'syncnow')
                && '' === SyncNow::offReason()
                && Authorization::objectInScope('syncpath', $itemID)
            ) {
                $data['plan'] = self::_syncNowPlan($item, $plan, $states);
            }
        }

        return $data;
    }
}
