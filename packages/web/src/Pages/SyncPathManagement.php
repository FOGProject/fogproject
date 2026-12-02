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
use FOG\Base\FOGPage;
use FOG\Items\StorageGroup;
use FOG\Items\SyncPath;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Storage Sync page (#2322).
 *
 * A sync path is a folder under a storage node's ftppath that FOG copies from
 * its primary storage group to the other groups it is associated with, as an
 * image is. The set is fixed by schema steps, so the page has no create and no
 * delete, and it shows the name and path read-only. An administrator turns an
 * item on or off, turns replication on or off, and chooses the storage groups
 * and the primary one.
 *
 * syncpath.edit equals admin: the primary group decides whose root-run
 * scripts replace the other groups' scripts (Authorization::coreRegistry()).
 * Every write is a page POST that goes through SyncPath::save(), which keeps
 * the path as stored. The model audits the field and association changes. A
 * change of the primary group is named on the request's audit row.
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
     * This grid does not select: there is nothing to delete or create.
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
            _('Base Folder'),
            _('Path'),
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
                $others = [];
                foreach ((array)$groups as $groupID) {
                    if ((int)$groupID === $primary) {
                        continue;
                    }
                    $others[] = \Initiator::e(
                        (string)(new StorageGroup($groupID))->get('name')
                    );
                }
                $row->primarygroup = $primary > 0
                    ? \Initiator::e(
                        (string)(new StorageGroup($primary))->get('name')
                    )
                    : _('None');
                $row->othergroups = implode(', ', $others);
                $row->path = \Initiator::e((string)$row->path);
                // "Snapin folder" beside ssl/CA, so the path reads in full.
                $row->base = \Initiator::e(
                    SyncPath::baseLabel((string)$row->base)
                );
                unset($row);
            }
            self::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
        }
        $this->title = _('Storage Sync');
        $this->indexDivDisplay();
    }
    /**
     * Answers that a sync path cannot be deleted.
     *
     * @return void
     */
    private static function _refuseDelete()
    {
        header('Content-type: application/json');
        self::jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('A sync path cannot be deleted. The set is fixed.'),
                    'title' => _('Delete Fail')
                ]
            )
        );
    }
    /**
     * Refuses a delete. The set of sync paths is fixed.
     *
     * @return void
     */
    public function delete()
    {
        self::_refuseDelete();
    }
    /**
     * Refuses a mass delete. The set of sync paths is fixed.
     *
     * @return void
     */
    public function deletemulti()
    {
        self::_refuseDelete();
    }
    /**
     * The General tab: enabled and replicate, with name and path read-only.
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
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [
            self::makeLabel(
                $labelClass,
                'syncpath-name',
                _('Name')
            ) => self::makeInput(
                'form-control',
                '',
                '',
                'text',
                'syncpath-name',
                (string)$this->obj->get('name'),
                false,
                false,
                -1,
                -1,
                '',
                true
            ),
            self::makeLabel(
                $labelClass,
                'syncpath-base',
                _('Base Folder')
            ) => self::makeInput(
                'form-control',
                '',
                '',
                'text',
                'syncpath-base',
                SyncPath::baseLabel((string)$this->obj->get('base')),
                false,
                false,
                -1,
                -1,
                '',
                true
            ),
            self::makeLabel(
                $labelClass,
                'syncpath-path',
                _('Path')
            ) => self::makeInput(
                'form-control',
                '',
                '',
                'text',
                'syncpath-path',
                (string)$this->obj->get('path'),
                false,
                false,
                -1,
                -1,
                '',
                true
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
        // Not renderGeneralForm(): that adds the delete modal, and a sync
        // path cannot be deleted.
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
     * Reads the General tab. The name, the base folder and the path are never
     * read.
     *
     * @return void
     */
    public function syncpathGeneralPost()
    {
        $this->obj
            ->set('isEnabled', (int)isset($_POST['isEnabled']))
            ->set('toReplicate', (int)isset($_POST['toReplicate']));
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
            }
        );
    }
}
