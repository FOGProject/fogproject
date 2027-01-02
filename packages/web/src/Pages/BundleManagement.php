<?php
/**
 * Bundle management page
 *
 * PHP version 7.4+
 *
 * @category BundleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Assign\SoftwareGrid;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Bundle;
use FOG\Items\BundleItem;
use FOG\Items\Software;
use FOG\Managers\BundleItemManager;
use FOG\Managers\BundleManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Bundle management page
 *
 * A bundle is a named list of software entries, snapins and printers that a
 * group or a host grants as one unit (#2707). This page is the CRUD surface
 * for the bundle, modeled on SoftwareManagement, plus one tab per kind of
 * item and a read-only "Granted to" tab.
 *
 * Every NEW item reaches the bundle through Bundle::addItems(), which runs
 * the grant-in-scope check. Order and state changes on items the bundle
 * already holds write the BundleItem rows directly, as the group and host
 * order setters do, because they reach nothing new.
 *
 * @category BundleManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BundleManagement extends FOGPage
{
    /**
     * The node this page operates off of.
     *
     * @var string
     */
    public $node = 'bundle';
    /**
     * Whether the item controls are locked for this request, once asked.
     *
     * @var bool|null
     */
    private $_itemsLockedCache = null;
    /**
     * Initializes the bundle page class.
     *
     * @param string $name the name to pass
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Bundle Management');
        parent::__construct($name);
        $this->headerData = [
            _('Name'),
            _('Description'),
            _('Software'),
            _('Snapins'),
            _('Printers'),
            _('Client Certificates'),
            _('Groups'),
            _('Hosts'),
            _('Hardware models')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];
        // The list answers the counts the listed objects do not carry.
        // HookManager accepts a Hook object or a closure, never a page's
        // own method: [$this, ...] is refused at register and only logged,
        // so the counts never arrived. A static closure is the page form.
        self::$HookManager->register(
            'AJAX_DATA_DISPLAY_CHANGE',
            self::_listCountsListener()
        );
    }
    /**
     * The AJAX_DATA_DISPLAY_CHANGE listener that adds the list counts.
     *
     * @return \Closure
     */
    private static function _listCountsListener()
    {
        return static function ($arguments) {
            self::listCounts($arguments);
        };
    }
    /**
     * Adds the item and grant counts to the list payload.
     *
     * @param array $arguments the hook arguments: data (the JSON string, by
     *                         reference) and childClass
     *
     * @return void
     */
    public static function listCounts($arguments)
    {
        if ('Bundle' !== ($arguments['childClass'] ?? '')) {
            return;
        }
        $decoded = json_decode((string)$arguments['data'], true);
        if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
            return;
        }
        $ids = [];
        foreach ($decoded['data'] as $row) {
            $ids[] = (int)($row['id'] ?? 0);
        }
        $counts = self::countsFor($ids);
        foreach ($decoded['data'] as $i => $row) {
            $c = $counts[(int)($row['id'] ?? 0)] ?? [];
            $decoded['data'][$i]['softwareCount'] = (int)($c['software'] ?? 0);
            $decoded['data'][$i]['snapinCount'] = (int)($c['snapin'] ?? 0);
            $decoded['data'][$i]['printerCount'] = (int)($c['printer'] ?? 0);
            $decoded['data'][$i]['certificateCount'] = (int)($c['certificate'] ?? 0);
            $decoded['data'][$i]['groupCount'] = (int)($c['groups'] ?? 0);
            $decoded['data'][$i]['hostCount'] = (int)($c['hosts'] ?? 0);
            $decoded['data'][$i]['modelCount'] = (int)($c['models'] ?? 0);
        }
        $encoded = json_encode($decoded);
        if (false !== $encoded) {
            $arguments['data'] = $encoded;
        }
    }
    /**
     * The item and grant counts of a set of bundles: one query per table.
     *
     * @param array $ids the bundle ids
     *
     * @return array bundleID => ['software', 'snapin', 'printer',
     *               'certificate', 'groups', 'hosts', 'models'] => int
     */
    public static function countsFor(array $ids)
    {
        $ids = self::positiveIntIds($ids);
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'software' => 0,
                'snapin' => 0,
                'printer' => 0,
                'certificate' => 0,
                'groups' => 0,
                'hosts' => 0,
                'models' => 0
            ];
        }
        if (count($ids) < 1) {
            return $out;
        }
        foreach (
            Route::getList('bundleitem', ['bundleID' => $ids], 'AND', 'id')
            as $item
        ) {
            // Count only a listed bundle and a known type.
            if (isset($out[(int)$item->bundleID][(string)$item->type])) {
                $out[(int)$item->bundleID][(string)$item->type]++;
            }
        }
        // Count only the groups and hosts the user may see (#3414).
        $grants = [
            'groups' => ['groupbundleassociation', 'groupID', 'group'],
            'hosts' => ['bundleassociation', 'hostID', 'host']
        ];
        foreach ($grants as $key => list($route, $field, $node)) {
            $scope = Authorization::scopedObjectIDs($node);
            $seen = null === $scope ? null : array_flip($scope);
            $rows = Route::getIds(
                $route,
                ['bundleID' => $ids],
                ['bundleID', $field],
                'AND',
                'id'
            );
            foreach ((array)$rows as $row) {
                if (null === $seen || isset($seen[(int)$row[$field]])) {
                    $out[(int)$row['bundleID']][$key]++;
                }
            }
        }
        $models = Route::getIds(
            'hardwaremodelbundleassociation',
            ['bundleID' => $ids],
            'bundleID',
            'AND',
            'id'
        );
        foreach ((array)$models as $bundleID) {
            $out[(int)$bundleID]['models']++;
        }
        return $out;
    }
    /**
     * Splits grantor ids into the ones in the user's scope and a count of
     * the others.
     *
     * @param array      $ids   the group or host ids that grant the bundle
     * @param array|null $scope Authorization::scopedObjectIDs(): null means
     *                          no boundary, an array is the ids in scope (an
     *                          empty one means none)
     *
     * @return array [visible ids, int count outside the scope]
     */
    public static function splitByScope(array $ids, $scope)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (null === $scope) {
            return [$ids, 0];
        }
        $allowed = array_flip(array_map('intval', (array)$scope));
        $visible = [];
        foreach ($ids as $id) {
            if (isset($allowed[$id])) {
                $visible[] = $id;
            }
        }
        return [$visible, count($ids) - count($visible)];
    }
    /**
     * Whether the items are locked (add, remove, state, order, delete): a
     * grantor of this bundle is outside the user's sites, so the server
     * would refuse any of them.
     *
     * @return bool
     */
    private function _itemsLocked()
    {
        if (null === $this->_itemsLockedCache) {
            $this->_itemsLockedCache = (bool)$this->obj->hasGrantorsOutsideScope();
        }
        return $this->_itemsLockedCache;
    }
    /**
     * Prints the callout that explains locked items (add, remove, state,
     * order, delete), when they are locked.
     *
     * @return void
     */
    private function _lockCallout()
    {
        if (!$this->_itemsLocked()) {
            return;
        }
        // A class, not an id: the callout prints once per item tab.
        echo '<div class="alert alert-warning bundle-add-locked" '
            . 'role="alert">'
            . \Initiator::e(
                _(
                    'This bundle is granted to hosts outside your sites. '
                    . 'Only an administrator with access to those sites can '
                    . 'change its items or delete it.'
                )
            )
            . '</div>';
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        return $this->_fieldsFor(
            [
                'name' => filter_input(INPUT_POST, 'bundle'),
                'description' => filter_input(INPUT_POST, 'description')
            ]
        );
    }
    /**
     * Builds the field list shared by the create form and the General tab.
     *
     * @param array $v    values keyed name and description
     * @param bool  $edit true on the General tab: each input then declares the
     *                    model key it writes (#2748). The create form passes
     *                    nothing, and its markup does not change.
     *
     * @return array
     */
    private function _fieldsFor(array $v, $edit = false)
    {
        $labelClass = 'col-sm-3 col-form-label';
        $f = static function ($key) use ($edit) {
            return $edit ? self::fogField($key) : '';
        };
        return [
            self::makeLabel(
                $labelClass,
                'bundle',
                _('Name')
            ) => self::makeInput(
                'form-control bundlename-input',
                'bundle',
                _('Bundle Name'),
                'text',
                'bundle',
                $v['name'],
                true,
                false,
                -1,
                -1,
                $f('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control bundledescription-input',
                'description',
                _('Description'),
                'description',
                $v['description'],
                false,
                false,
                $f('description')
            )
        ];
    }
    /**
     * Checks a posted name.
     *
     * @param string $name the trimmed name
     *
     * @throws \Exception when it is empty or too long
     *
     * @return void
     */
    private function _validateName($name)
    {
        if ('' === $name) {
            throw new \Exception(_('Please enter a bundle name.'));
        }
        if (mb_strlen($name) > 250) {
            throw new \Exception(
                _('A bundle name cannot be longer than 250 characters.')
            );
        }
    }
    /**
     * The form to display when adding a new bundle.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'bundle',
            _('Create New Bundle'),
            'BUNDLE_ADD_FIELDS',
            'Bundle'
        );
    }
    /**
     * The create form for the association-tab create modal.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'bundle',
            'BUNDLE_ADD_FIELDS',
            'Bundle'
        );
    }
    /**
     * Actually submit the creation of the bundle.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Bundle',
            'BUNDLE_ADD',
            _('Bundle added!'),
            _('Bundle Create Success'),
            _('Bundle Create Fail'),
            function (&$serverFault) {
                $name = trim((string)filter_input(INPUT_POST, 'bundle'));
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $this->_validateName($name);
                if ((new BundleManager())->exists($name)) {
                    throw new \Exception(
                        _('A bundle already exists with this name!')
                    );
                }
                $Bundle = (new Bundle())
                    ->set('name', $name)
                    ->set('description', $description)
                    ->set('createdBy', self::$FOGUser->get('name'));
                if (!self::savePlainInsert($Bundle, _('Add bundle failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add bundle failed!'));
                }
                return $Bundle;
            }
        );
    }
    /**
     * Display the bundle general edit elements.
     *
     * @return void
     */
    public function bundleGeneral()
    {
        $fields = $this->_fieldsFor(
            [
                'name' => (
                    filter_input(INPUT_POST, 'bundle') ?:
                    $this->obj->get('name')
                ),
                'description' => (
                    filter_input(INPUT_POST, 'description') ?:
                    $this->obj->get('description')
                )
            ],
            true
        );
        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger float-start',
            $this->_itemsLocked() ? ' disabled="disabled" ' : ''
        );
        self::$HookManager->processEvent(
            'BUNDLE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Bundle' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        $this->renderGeneralForm(
            'bundle',
            $rendered,
            $buttons
        );
    }
    /**
     * Bundle General Post
     *
     * @return void
     */
    public function bundleGeneralPost()
    {
        $name = trim((string)filter_input(INPUT_POST, 'bundle'));
        $description = trim((string)filter_input(INPUT_POST, 'description'));
        $this->_validateName($name);
        if ($name != $this->obj->get('name')
            && (new BundleManager())->exists($name)
        ) {
            throw new \Exception(
                _('A bundle already exists with this name!')
            );
        }
        $this->obj
            ->set('name', $name)
            ->set('description', $description);
    }
    /**
     * Prints a run-order card for one item tab. The script fills the list.
     *
     * @param string $slug  the tab slug, e.g. 'bundle-snapin'
     * @param string $title the card title
     * @param string $help  the help line
     *
     * @return void
     */
    private function _orderCard($slug, $title, $help)
    {
        $props = ' method="post" action="'
            . self::makeTabUpdateURL($slug, $this->obj->get('id'))
            . '" ';
        $orderButton = self::makeButton(
            $slug . '-order-save',
            _('Save order'),
            'btn btn-primary float-end',
            $this->_itemsLocked()
                ? $props . ' disabled="disabled" data-items-locked="1" '
                : $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $title;
        echo '</h4>';
        echo '<p class="form-text">';
        echo $help;
        echo '</p>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<ol id="' . $slug . '-order-list" class="list-group"></ol>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $orderButton;
        echo '</div>';
        echo '</div>';
    }
    /**
     * The Software tab: the one grid the group Software tab uses, over this
     * bundle's software items.
     *
     * @return void
     */
    public function bundleSoftware()
    {
        $this->_lockCallout();
        $this->renderSoftwareGrid(
            'bundle-software',
            'bundle',
            _(
                'Software in this bundle applies to every host that gets the '
                . 'bundle, from a group or from the host itself. An action '
                . 'set here applies unless the host links the software '
                . 'itself or an earlier link sets one.'
            ),
            $this->_itemsLocked()
        );
    }
    /**
     * Software tab post.
     *
     * @return void
     */
    public function bundleSoftwarePost()
    {
        $this->_itemsPost(BundleItem::TYPE_SOFTWARE, 'softwareorder');
        // The order and the per-item states post together (one request).
        $states = filter_input(
            INPUT_POST,
            'softwarestate',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        if (is_array($states) && count($states) > 0) {
            $this->_setSoftwareStates($states);
        }
    }
    /**
     * The Snapins tab.
     *
     * @return void
     */
    public function bundleSnapins()
    {
        $locked = $this->_itemsLocked();
        $this->_lockCallout();
        $this->renderAssocTab(
            'bundle-snapin',
            _('Bundle Snapin Assignment'),
            _('Snapin Name'),
            'snapin',
            'btn btn-primary float-end',
            _(
                'A snapin in this bundle reaches every host that gets the '
                . 'bundle. Adding it does not run it; deploy it from the '
                . 'Tasks tab when you want it to run.'
            ),
            'snapin',
            '',
            true,
            '',
            $locked
        );
        $this->_orderCard(
            'bundle-snapin',
            _('Snapin Run Order'),
            _(
                'The order this bundle\'s snapins run in. Order only changes '
                . 'execution when "Abort snapin sequence on failure" is '
                . 'enabled for the task.'
            )
        );
    }
    /**
     * Snapins tab post.
     *
     * @return void
     */
    public function bundleSnapinPost()
    {
        $this->_itemsPost(BundleItem::TYPE_SNAPIN, 'snapinorder');
    }
    /**
     * The Printers tab.
     *
     * @return void
     */
    public function bundlePrinters()
    {
        $locked = $this->_itemsLocked();
        $this->_lockCallout();
        $this->renderAssocTab(
            'bundle-printer',
            _('Bundle Printer Assignment'),
            _('Printer Name'),
            'printer',
            'btn btn-primary float-end',
            _(
                'A printer in this bundle is added to every host that gets '
                . 'the bundle. A bundle never sets the default printer.'
            ),
            'printer',
            '',
            true,
            '',
            $locked
        );
        $this->_orderCard(
            'bundle-printer',
            _('Printer Order'),
            _('The order this bundle\'s printers are added in.')
        );
    }
    /**
     * Printers tab post.
     *
     * @return void
     */
    public function bundlePrinterPost()
    {
        $this->_itemsPost(BundleItem::TYPE_PRINTER, 'printerorder');
    }
    /**
     * The Client Certificates tab (#4440). A certificate list has no order.
     *
     * @return void
     */
    public function bundleCertificates()
    {
        $locked = $this->_itemsLocked();
        $this->_lockCallout();
        $this->renderCertificateTab(
            'bundle-certificate',
            _('Bundle Client Certificate Assignment'),
            _(
                'Every host that gets the bundle gets its certificates. A '
                . 'bundle with a certificate needs the permission '
                . 'certificate.edit to grant or remove it.'
            ),
            $locked
        );
        echo self::addDialog(
            'bundle-certificate-dialog',
            _('Add certificates to the bundle'),
            _(
                'This bundle then holds a client certificate. Only a user with '
                . 'the permission certificate.edit can grant the bundle to a '
                . 'host, a group or a hardware model, or remove it from one.'
            )
        );
    }
    /**
     * Certificates tab post.
     *
     * @return void
     */
    public function bundleCertificatePost()
    {
        $this->_itemsPost(BundleItem::TYPE_CERTIFICATE, 'certificateorder');
    }
    /**
     * The certificates list, flagged with the ones the bundle holds.
     *
     * @return void
     */
    public function getCertificatesList()
    {
        $this->certificateItemsList(
            'bundleitem',
            'bundleItems',
            'biItemID',
            'biBundleID',
            'bundleAssoc',
            "`bundleItems`.`biType` = '" . BundleItem::TYPE_CERTIFICATE . "'"
        );
    }
    /**
     * Reads one posted array.
     *
     * @param string $field the POST field
     *
     * @return array
     */
    private function _postedArray($field)
    {
        $got = filter_input_array(
            INPUT_POST,
            [$field => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        return (array)($got[$field] ?? []);
    }
    /**
     * The shared item-tab POST: add, remove and order of one item type.
     *
     * A new item goes through Bundle::addItems(), which scope-checks every
     * new key before it writes any row. Remove and order are refused the
     * same way (assertItemsChangeable()) when a grantor is outside the
     * user's sites.
     *
     * @param string $type       software, snapin or printer
     * @param string $orderField the POST field carrying the ordered ids
     *
     * @return void
     */
    private function _itemsPost($type, $orderField)
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $items = $this->_postedArray('additems');
            if (count($items) > 0) {
                $this->obj->addItems($type, $items);
            }
        }
        if (isset($_POST['confirmdel'])) {
            $items = $this->_postedArray('remitems');
            if (count($items) > 0) {
                $this->obj->removeItems($type, $items);
            }
        }
        if (isset($_POST[$orderField])) {
            $order = $this->_postedArray($orderField);
            if (count($order) > 0) {
                $this->_setItemOrder($type, $order);
            }
        }
    }
    /**
     * Sets the run order of the items of one type the bundle holds.
     *
     * @param string $type    software, snapin or printer
     * @param array  $itemIDs the ordered item ids (first runs first)
     *
     * @return void
     */
    private function _setItemOrder($type, array $itemIDs)
    {
        $bundleID = (int)$this->obj->get('id');
        if ($bundleID < 1 || !in_array($type, BundleItem::TYPES, true)) {
            return;
        }
        // An order change reaches every grantor's hosts: refused, before
        // any row is written, when one is outside the user's sites.
        $this->obj->assertItemsChangeable();
        $sequence = 0;
        foreach ($itemIDs as $itemID) {
            $itemID = (int)$itemID;
            if ($itemID < 1) {
                continue;
            }
            ++$sequence;
            (new BundleItemManager())
                ->update(
                    [
                        'bundleID' => $bundleID,
                        'type' => $type,
                        'itemID' => $itemID
                    ],
                    '',
                    ['sequence' => $sequence]
                );
        }
    }
    /**
     * Sets the Present/Absent state on the software the bundle holds.
     *
     * '' clears the state (NULL: use the entry's own); 'present' or 'absent'
     * sets it. Anything else is ignored. Only a held item is touched.
     *
     * @param array $states softwareID => '' | 'present' | 'absent'
     *
     * @return void
     */
    private function _setSoftwareStates(array $states)
    {
        $bundleID = (int)$this->obj->get('id');
        if ($bundleID < 1) {
            return;
        }
        // A state change (absent uninstalls) reaches every grantor's hosts.
        $this->obj->assertItemsChangeable();
        foreach ($states as $softwareID => $given) {
            $softwareID = (int)$softwareID;
            if ($softwareID < 1 || !is_string($given)) {
                continue;
            }
            $state = '' === $given ? null : Software::linkState($given);
            if (null === $state && '' !== $given) {
                continue;
            }
            (new BundleItemManager())
                ->update(
                    [
                        'bundleID' => $bundleID,
                        'type' => BundleItem::TYPE_SOFTWARE,
                        'itemID' => $softwareID
                    ],
                    '',
                    ['state' => $state]
                );
        }
    }
    /**
     * The Granted to tab: the groups and hosts that grant this bundle, in
     * the user's scope, and a count of the others.
     *
     * Read only. A '*' user has no boundary, so sees every row and no count.
     *
     * @return void
     */
    public function bundleGrantedTo()
    {
        $this->_grantCard(
            'bundle-granted-groups',
            _('Groups that grant this bundle'),
            _('Not granted to any group.'),
            'group',
            $this->_grantorIds('groupbundleassociation', 'groupID')
        );
        $this->_grantCard(
            'bundle-granted-hosts',
            _('Hosts that grant this bundle'),
            _('Not granted to any host.'),
            'host',
            $this->_grantorIds('bundleassociation', 'hostID')
        );
        // A model is not site-scoped, so every granting model is listed.
        $this->_grantCard(
            'bundle-granted-models',
            _('Hardware models that grant this bundle'),
            _('Not granted to any hardware model.'),
            'hardwaremodel',
            $this->_grantorIds('hardwaremodelbundleassociation', 'modelID')
        );
    }
    /**
     * The ids that grant this bundle, in scope or not.
     *
     * @param string $class the grant class
     * @param string $field the grantor field on it
     *
     * @return array
     */
    protected function _grantorIds($class, $field)
    {
        return (array)Route::getIds(
            $class,
            ['bundleID' => (int)$this->obj->get('id')],
            $field,
            'AND',
            'id'
        );
    }
    /**
     * The user's site boundary for a node: null for none, else the ids in
     * scope. Authorization alone answers who is bounded.
     *
     * @param string $node group or host
     *
     * @return array|null
     */
    protected function _scopeFor($node)
    {
        return Authorization::scopedObjectIDs($node);
    }
    /**
     * The names of the visible grantors.
     *
     * @param string $node group or host
     * @param array  $ids  the ids to name
     *
     * @return array id => name
     */
    protected function _grantNames($node, array $ids)
    {
        $names = [];
        foreach (Route::getList($node, ['id' => $ids]) as $item) {
            $names[(int)$item->id] = (string)$item->name;
        }
        return $names;
    }
    /**
     * Prints one read-only grantor table.
     *
     * @param string $id    the element id of the card
     * @param string $title the card title
     * @param string $none  the text for no rows
     * @param string $node  group or host
     * @param array  $ids   every grantor id, in scope or not
     *
     * @return void
     */
    private function _grantCard($id, $title, $none, $node, array $ids)
    {
        list($visible, $hidden) = self::splitByScope(
            $ids,
            $this->_scopeFor($node)
        );
        $names = count($visible) > 0
            ? $this->_grantNames($node, $visible)
            : [];
        echo '<div class="card card-primary card-outline" id="' . $id . '">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $title . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        if (count($visible) > 0) {
            $rows = '';
            foreach ($visible as $gid) {
                $rows .= '<tr><td>'
                    . self::entityLink($node, $gid, $names[$gid] ?? '')
                    . '</td></tr>';
            }
            echo self::listTable($id . '-table', [_('Name')], $rows);
        } elseif (0 === $hidden) {
            echo '<p class="form-text">' . \Initiator::e($none) . '</p>';
        }
        if ($hidden > 0) {
            echo '<p class="form-text" id="' . $id . '-hidden">'
                . \Initiator::e(
                    sprintf(_('%d more outside your sites'), $hidden)
                )
                . '</p>';
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Edit this bundle.
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [];
        $tabData[] = [
            'name' => _('General'),
            'id' => 'bundle-general',
            'generator' => function () {
                $this->bundleGeneral();
            }
        ];
        $tabData[] = [
            'name' => _('Software'),
            'id' => 'bundle-software',
            'generator' => function () {
                $this->bundleSoftware();
            }
        ];
        $tabData[] = [
            'name' => _('Snapins'),
            'id' => 'bundle-snapin',
            'generator' => function () {
                $this->bundleSnapins();
            }
        ];
        $tabData[] = [
            'name' => _('Printers'),
            'id' => 'bundle-printer',
            'generator' => function () {
                $this->bundlePrinters();
            }
        ];
        if (Authorization::can('certificate.view')) {
            $tabData[] = [
                'name' => _('Client Certificates'),
                'id' => 'bundle-certificate',
                'generator' => function () {
                    $this->bundleCertificates();
                }
            ];
        }
        $tabData[] = [
            'name' => _('Granted to'),
            'id' => 'bundle-granted',
            'generator' => function () {
                $this->bundleGrantedTo();
            }
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit for update.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Bundle',
            'BUNDLE_EDIT',
            _('Bundle updated!'),
            _('Bundle Update Success'),
            _('Bundle Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'bundle-general':
                        $this->bundleGeneralPost();
                        break;
                    case 'bundle-software':
                        $this->bundleSoftwarePost();
                        break;
                    case 'bundle-snapin':
                        $this->bundleSnapinPost();
                        break;
                    case 'bundle-printer':
                        $this->bundlePrinterPost();
                        break;
                    case 'bundle-certificate':
                        $this->bundleCertificatePost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Bundle update failed!'));
                }
            }
        );
    }
    /**
     * The snapins list, flagged with the ones the bundle holds.
     *
     * @return void
     */
    public function getSnapinsList()
    {
        $this->_itemsList(BundleItem::TYPE_SNAPIN);
    }
    /**
     * The printers list, flagged with the ones the bundle holds.
     *
     * @return void
     */
    public function getPrintersList()
    {
        $this->_itemsList(BundleItem::TYPE_PRINTER);
    }
    /**
     * Builds the association list for one item type.
     *
     * The join names the type, so a snapin and a software entry that share an
     * id are not mistaken for each other.
     *
     * @param string $type snapin or printer
     *
     * @return void
     */
    private function _itemsList($type)
    {
        $this->assocItemsList(
            $type,
            'bundleitem',
            'bundleItems',
            $type === BundleItem::TYPE_SNAPIN ? '`snapins`.`sID`' : '`printers`.`pID`',
            '`bundleItems`.`biItemID`',
            '`bundleItems`.`biBundleID`',
            [
                [
                    'db' => 'bundleAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            null,
            "`bundleItems`.`biType` = '" . $type . "'"
        );
    }
    /**
     * Returns the Software tab grid: the software this bundle holds in run
     * order, and the entries the Link modal can offer.
     *
     * A GET, so the 'get' prefix makes it view permission.
     *
     * @return void
     */
    public function getSoftwareGrid()
    {
        $links = [];
        foreach ($this->_heldItems(BundleItem::TYPE_SOFTWARE) as $item) {
            $links[] = [
                'id' => (int)$item->itemID,
                'state' => $item->state
            ];
        }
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
     * The items of one type the bundle holds, in run order.
     *
     * @param string $type software, snapin or printer
     *
     * @return array
     */
    private function _heldItems($type)
    {
        return Route::getList(
            'bundleitem',
            ['bundleID' => $this->obj->get('id'), 'type' => $type],
            'AND',
            'sequence'
        );
    }
    /**
     * The snapins this bundle holds, in run order.
     *
     * @return void
     */
    public function getSnapinOrderList()
    {
        $this->_orderList(BundleItem::TYPE_SNAPIN);
    }
    /**
     * The printers this bundle holds, in order.
     *
     * @return void
     */
    public function getPrinterOrderList()
    {
        $this->_orderList(BundleItem::TYPE_PRINTER);
    }
    /**
     * Answers {data: [{id, name}, ...]} for one item type.
     *
     * Only ids that resolve to a real item are listed, so a stale row is
     * not orderable.
     *
     * @param string $type snapin or printer
     *
     * @return void
     */
    private function _orderList($type)
    {
        $itemIDs = [];
        foreach ($this->_heldItems($type) as $item) {
            $itemIDs[] = (int)$item->itemID;
        }
        $names = [];
        if (count($itemIDs) > 0) {
            foreach (Route::getList($type, ['id' => $itemIDs]) as $item) {
                $names[(int)$item->id] = (string)$item->name;
            }
        }
        $data = [];
        foreach ($itemIDs as $itemID) {
            if (!isset($names[$itemID])) {
                continue;
            }
            $data[] = ['id' => $itemID, 'name' => $names[$itemID]];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['data' => $data])
        );
    }
}
