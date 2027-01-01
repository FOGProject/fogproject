<?php
/**
 * Module management page
 *
 * PHP version 7.4+
 *
 * The module represented to the GUI
 *
 * @category ModuleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\ClientModulesPage;
use FOG\Base\FOGPage;
use FOG\Managers\ModuleAssociationManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * The node of the hosts of a client module (#4043).
 *
 * It shows the page "Agent/Client Settings", as node=service does, and only it
 * reads and changes the hosts of a module. FOG works with a fixed list of
 * modules, so the pages to create, rename, delete, import and export one are
 * gone. The class is still the REST API's import and export page of modules:
 * RouteImportExport calls importText() and exportJson() on it.
 *
 * It has no indexPost() and no listPost(): a POST to those subs needs only
 * module.view.
 *
 * @category ModuleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ModuleManagement extends FOGPage
{
    use ClientModulesPage;
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'module';
    /**
     * Initializes the module page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Agent/Client Settings');
        parent::__construct($this->name);
    }
    /**
     * Adds and removes hosts of the module: the two buttons of the hosts card.
     *
     * Only a host whose own setting is "on" is a host of the module here, as
     * in the grid. A host whose own setting is "off" is not ticked: Add turns
     * the module on for it, and Remove leaves its "off" as it is.
     *
     * @return void
     */
    protected function moduleHostPost()
    {
        self::checkAuthAndCSRF();
        $add = $this->_postedHosts('confirmadd', 'additems');
        $remove = $this->_postedHosts('confirmdel', 'remitems');
        // Before the first write: one host out of the user's sites refuses
        // the whole request.
        Route::assertRowsVisible('host', array_merge($add, $remove));
        $moduleID = (int)$this->obj->get('id');
        $added = array_values(array_diff($add, $this->_hostsOn($add)));
        if (count($added) > 0) {
            // Updates the row of a host that is off.
            (new ModuleAssociationManager())->insertBatch(
                ['hostID', 'moduleID', 'state'],
                array_map(
                    static function ($hostID) use ($moduleID) {
                        return [$hostID, $moduleID, 1];
                    },
                    $added
                )
            );
            $this->_hostsUpdated($added, []);
        }
        $removed = $this->_hostsOn($remove);
        if (count($removed) > 0) {
            Route::deletemass(
                'moduleassociation',
                [
                    'hostID' => $removed,
                    'moduleID' => $moduleID,
                    'state' => 1
                ]
            );
            $this->_hostsUpdated([], $removed);
        }
    }
    /**
     * The host IDs that the request names for one of the two buttons.
     *
     * @param string $confirm the field that says which button was used
     * @param string $field   the field with the IDs
     *
     * @return int[] empty when the other button was used
     */
    private function _postedHosts($confirm, $field): array
    {
        if (!isset($_POST[$confirm])) {
            return [];
        }
        $items = filter_input_array(
            INPUT_POST,
            [$field => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        return array_values(
            array_unique(self::positiveIntIds($items[$field] ?? []))
        );
    }
    /**
     * Those of the given hosts whose own setting turns this module on.
     *
     * @param int[] $hostIDs the hosts to look at
     *
     * @return int[]
     */
    private function _hostsOn(array $hostIDs): array
    {
        if (count($hostIDs) < 1) {
            return [];
        }
        return self::positiveIntIds(
            Route::getIds(
                'moduleassociation',
                [
                    'hostID' => $hostIDs,
                    'moduleID' => (int)$this->obj->get('id'),
                    'state' => 1
                ],
                'hostID'
            )
        );
    }
    /**
     * Fires the event that FOGController::_associationUpdated() fires for a
     * save of the model, which this page does not use.
     *
     * @param int[] $added   the hosts that now have the module on
     * @param int[] $removed the hosts that lost their own setting
     *
     * @return void
     */
    private function _hostsUpdated(array $added, array $removed)
    {
        self::$HookManager->processEvent(
            'ASSOCIATION_UPDATED',
            [
                'association' => 'ModuleAssociation',
                'owner' => $this->obj,
                'item' => 'host',
                'added' => $added,
                'removed' => $removed
            ]
        );
    }
    /**
     * Saves the hosts of the module. No other tab exists on this node.
     *
     * @return void
     */
    public function editPost()
    {
        global $tab;
        if ('module-host' !== $tab) {
            $this->_notOffered();
        }
        $this->handleEditPost(
            'Module',
            'MODULE_EDIT',
            _('Module updated!'),
            _('Module Update Success'),
            _('Module Update Fail'),
            function () {
                $this->moduleHostPost();
            }
        );
    }
    /**
     * Answers 404 to a request to create, change, delete, import or export a
     * module, and ends it.
     *
     * @return never
     */
    private function _notOffered()
    {
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_NOT_FOUND,
            [
                'error' => _('A client module cannot be created, changed, deleted, imported or exported here.'),
                'title' => _('Not found')
            ]
        );
    }
    /**
     * Not offered.
     *
     * @return void
     */
    public function add()
    {
        $this->_notOffered();
    }
    /**
     * Not offered.
     *
     * @return void
     */
    public function addModal()
    {
        $this->_notOffered();
    }
    /**
     * Not offered.
     *
     * @return void
     */
    public function addPost()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function delete()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function deletemulti()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function import()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function importPost()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function export()
    {
        $this->_notOffered();
    }
    /**
     * Not offered. FOGPage has a working one.
     *
     * @return void
     */
    public function exportAll()
    {
        $this->_notOffered();
    }
    /**
     * Not offered: the rows of the export page, with the default of each
     * module, which is a setting.
     *
     * @return void
     */
    public function getExportList()
    {
        $this->_notOffered();
    }
    /**
     * The hosts grid. It ticks a host whose own setting is "on", and no other.
     *
     * @return void
     */
    public function getHostsList()
    {
        return $this->assocItemsList(
            'host',
            'moduleassociation',
            'moduleStatusByHost',
            '`hosts`.`hostID`',
            '`moduleStatusByHost`.`msHostID`',
            '`moduleStatusByHost`.`msModuleID`',
            [
                [
                    'db' => 'moduleAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            null,
            '`moduleStatusByHost`.`msState` = 1'
        );
    }
}
