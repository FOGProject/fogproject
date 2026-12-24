<?php
/**
 * Hardware Manufacturer management page.
 *
 * PHP version 7.4+
 *
 * A hardware manufacturer is the name an inventory reports, such as Dell
 * Inc. Every rule of a hardware model names one (ADR 0056).
 *
 * @category HardwareManufacturerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareManufacturerAlias;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\HardwareCatalogJson;
use FOG\Util\HardwareModelMatcher;

/**
 * Hardware Manufacturer management page.
 *
 * It was the Manufacturers and Aliases page of the Hardware Models node. It
 * has a node of its own so the list, the create form and the edit page are
 * the shared ones. It has no permission node of its own:
 * Authorization::NODE_ALIASES maps it onto hardwaremodel, and every sub
 * resolves in SUB_OVERRIDES['hardwaremodel'], to the verb the sub of the old
 * page had. Adding an alias is a create and removing one is a delete, so the
 * Aliases tab posts to addalias and deletealias and never to the edit POST.
 *
 * A manufacturer that a rule still names is refused with a 409 that counts
 * the rules, on delete and on delete selected.
 *
 * @category HardwareManufacturerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareManufacturerManagement extends FOGPage
{
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'hardwaremanufacturer';
    /**
     * Initializes the hardware manufacturer page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Hardware Manufacturer Management');
        parent::__construct($name ?: $this->name);
        $this->headerData = [
            _('Name'),
            _('Aliases'),
            _('Alias count'),
            _('Rules')
        ];
        $this->attributes = [
            [],
            [],
            ['width' => 5],
            ['width' => 5]
        ];
    }
    /**
     * The title of the create dialog (FOGPage::process()), as a whole
     * phrase. Protected, so no request can name it as a sub.
     *
     * @return string
     */
    protected function createModalTitle()
    {
        return _('Create New Hardware Manufacturer');
    }
    /**
     * The list page: the shared grid shell. The rows come from getList().
     *
     * @param mixed ...$args unused
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('All Hardware Manufacturers');
        $this->indexDivDisplay();
    }
    /**
     * Serves the manufacturers to the list grid, server side: the paging, the
     * order and the search of DataTables, with the alias and rule counts and
     * the aliases as one string of each row.
     *
     * It is a sub of this page and not a column of Route::_gridColumns(), so
     * the REST list of the class stays as it is. A search for a name or an
     * alias finds its manufacturer, and the row shows every alias of it.
     * The column boxes and the Filter button (SearchBuilder) are SQL too,
     * through FOGManagerController::filter() (#3324).
     *
     * @return void
     */
    public function getList()
    {
        $draw = (int)self::requestParam('draw', 0);
        $start = max(0, (int)self::requestParam('start', 0));
        $length = (int)self::requestParam('length', 10);
        $search = self::requestParam('search', []);
        $search = trim(
            is_array($search) ? (string)($search['value'] ?? '') : ''
        );
        // The order column by the data name the grid sends: a user can drag
        // a column (ColReorder), which changes its index and not its name.
        $order = self::requestParam('order', []);
        $columns = self::requestParam('columns', []);
        $by = [
            'mainlink' => '`hwfName`',
            'aliases' => '`aliases`',
            'aliascount' => '`aliascount`',
            'rulecount' => '`rulecount`'
        ];
        $key = is_array($order) && isset($order[0]['column'])
            && is_array($columns)
            ? (string)($columns[(int)$order[0]['column']]['data'] ?? '')
            : '';
        $dir = is_array($order) && isset($order[0]['dir'])
            && 'desc' === strtolower((string)$order[0]['dir'])
            ? 'DESC'
            : 'ASC';
        // The grid columns the column boxes and the Filter button
        // (SearchBuilder) may name (#3324). Aliases is a relationship: a
        // rule matches a manufacturer by any one of its aliases, and a
        // negated rule means no alias matches. The two counts are computed
        // per row, so they are not offered and a rule on them is dropped.
        $gridColumns = [
            ['dt' => 'mainlink', 'db' => 'hwfName'],
            [
                'dt' => 'aliases',
                'sqlfilter' => [
                    'table' => 'hardwareManufacturerAliases',
                    'column' => 'hwaAlias',
                    'match' => 'EXISTS (SELECT 1 FROM '
                        . '`hardwareManufacturerAliases` WHERE '
                        . '`hwaManufacturerID` = `hwfID` AND (%s))'
                ]
            ]
        ];
        $bindings = [];
        $parts = [];
        if ('' !== $search) {
            // A LIKE wildcard in the search is plain text.
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $parts[] = '(`hwfName` LIKE '
                . FOGManagerController::bind(
                    $bindings,
                    $like,
                    \PDO::PARAM_STR
                )
                . ' OR EXISTS (SELECT 1 FROM '
                . '`hardwareManufacturerAliases` WHERE `hwaManufacturerID` '
                . '= `hwfID` AND `hwaAlias` LIKE '
                . FOGManagerController::bind(
                    $bindings,
                    $like,
                    \PDO::PARAM_STR
                )
                . '))';
        }
        // The column boxes and SearchBuilder, through the shared filter.
        // The global search is left out of the request, because it is
        // built above with its wildcards escaped. A column the request
        // sends without its search keys is read as not searched.
        $request = ['columns' => []];
        foreach (is_array($columns) ? $columns : [] as $column) {
            $column = is_array($column) ? $column : [];
            $box = is_array($column['search'] ?? null)
                ? $column['search']
                : [];
            $request['columns'][] = [
                'data' => (string)($column['data'] ?? ''),
                'searchable' => (string)($column['searchable'] ?? 'false'),
                'search' => ['value' => (string)($box['value'] ?? '')]
            ];
        }
        $builder = self::requestParam('searchBuilder', []);
        if (is_array($builder)) {
            $request['searchBuilder'] = $builder;
        }
        $shared = FOGManagerController::filter(
            $request,
            $gridColumns,
            $bindings,
            'hardwareManufacturers'
        );
        if ('' !== $shared) {
            $parts[] = '(' . preg_replace('/^WHERE /', '', $shared) . ')';
        }
        $where = $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
        $params = [];
        foreach ($bindings as $binding) {
            $params[$binding['key']] = $binding['val'];
        }
        $total = (int)(HardwareCatalogJson::rows(
            'SELECT COUNT(*) AS `n` FROM `hardwareManufacturers`'
        )[0]['n'] ?? 0);
        $filtered = (int)(HardwareCatalogJson::rows(
            'SELECT COUNT(*) AS `n` FROM `hardwareManufacturers`' . $where,
            $params
        )[0]['n'] ?? 0);
        // The counts are subqueries, so the alias join and the rule join do
        // not multiply each other's rows.
        $sql = 'SELECT `hwfID`, `hwfName`, '
            . '(SELECT COUNT(*) FROM `hardwareManufacturerAliases` '
            . 'WHERE `hwaManufacturerID` = `hwfID`) AS `aliascount`, '
            . '(SELECT COUNT(*) FROM `hardwareModelRules` '
            . 'WHERE `hwrManufacturerID` = `hwfID`) AS `rulecount`, '
            . "(SELECT GROUP_CONCAT(`hwaAlias` ORDER BY `hwaAlias` "
            . "SEPARATOR ', ') FROM `hardwareManufacturerAliases` "
            . 'WHERE `hwaManufacturerID` = `hwfID`) AS `aliases` '
            . 'FROM `hardwareManufacturers`' . $where
            . ' ORDER BY ' . ($by[$key] ?? $by['mainlink'])
            . ' ' . $dir . ', `hwfID` ASC';
        // A length of -1 asks for every row.
        if ($length > 0) {
            $sql .= ' LIMIT ' . $length . ' OFFSET ' . $start;
        }
        $data = [];
        foreach (HardwareCatalogJson::rows($sql, $params) as $row) {
            $data[] = [
                'id' => (int)$row['hwfID'],
                'name' => (string)$row['hwfName'],
                'mainlink' => self::entityLink(
                    'hardwaremanufacturer',
                    $row['hwfID'],
                    $row['hwfName']
                ),
                'aliases' => (string)$row['aliases'],
                'aliascount' => (int)$row['aliascount'],
                'rulecount' => (int)$row['rulecount']
            ];
        }
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(
                [
                    'draw' => $draw,
                    'recordsTotal' => $total,
                    'recordsFiltered' => $filtered,
                    'data' => $data,
                    // The column types for the Filter button and the column
                    // boxes, as complex() sends them (#3324).
                    '_searchtypes' => FOGManagerController::searchTypes(
                        'hardwareManufacturers',
                        $gridColumns
                    )
                ],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * The name field, for the create form and the General tab.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _fields($isNew)
    {
        $name = $isNew ? '' : (string)$this->obj->get('name');
        return [
            self::makeLabel(
                'col-sm-3 col-form-label',
                'hardwaremanufacturer',
                _('Name')
            ) => self::makeInput(
                'form-control hardwaremanufacturername-input',
                'hardwaremanufacturer',
                _('Name'),
                'text',
                'hardwaremanufacturer',
                $name,
                true,
                false,
                -1,
                HardwareModelMatcher::MAX_LENGTH,
                self::fogFieldIf(!$isNew, 'name') . ' spellcheck="false"'
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'The name is what the manufacturer string of the '
                        . 'inventory reports, such as Dell Inc. An alias is '
                        . 'another spelling of the same name.'
                    )
                )
                . '</p>'
        ];
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        return $this->_fields(true);
    }
    /**
     * Create a new hardware manufacturer.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'hardwaremanufacturer',
            _('Create New Hardware Manufacturer'),
            'HARDWAREMANUFACTURER_ADD_FIELDS',
            'HardwareManufacturer'
        );
    }
    /**
     * Create a new hardware manufacturer, as the modal of the list page.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'hardwaremanufacturer',
            'HARDWAREMANUFACTURER_ADD_FIELDS',
            'HardwareManufacturer'
        );
    }
    /**
     * When submitted to add post this is what's run
     *
     * This does what handleAddPost() does, with the hooks and the created
     * object, and answers through HardwareCatalogJson::failure(). It does
     * not use handleAddPost() for one reason: it keeps the 409 of an exact
     * duplicate name (a DuplicateKey), which failureCode() would turn into a
     * 400, as the old Manufacturers page answered. save() refuses an empty
     * name, a long one, a near duplicate and one that an alias holds with an
     * InvalidArgumentException, which stays a 400 with its message.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        self::$HookManager->processEvent('HARDWAREMANUFACTURER_ADD_POST');
        $Maker = null;
        $serverFault = false;
        try {
            $Maker = (new HardwareManufacturer())
                ->plainInsert()
                ->set(
                    'name',
                    trim(
                        (string)filter_input(
                            INPUT_POST,
                            'hardwaremanufacturer'
                        )
                    )
                );
            if (!$Maker->save()) {
                $serverFault = true;
                throw new \Exception(_('Add manufacturer failed!'));
            }
            $hook = 'HARDWAREMANUFACTURER_ADD_SUCCESS';
            list($code, $msg) = HardwareCatalogJson::done(
                _('Manufacturer added!'),
                _('Manufacturer Create Success'),
                [],
                HTTPResponseCodes::HTTP_CREATED
            );
        } catch (\Throwable $e) {
            $hook = 'HARDWAREMANUFACTURER_ADD_FAIL';
            list($code, $msg) = HardwareCatalogJson::failure(
                $e,
                _('Manufacturer Create Fail')
            );
        }
        self::$HookManager->processEvent(
            $hook,
            [
                'HardwareManufacturer' => &$Maker,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ]
        );
        // After the hook, as handleAddPost() does: a listener that replaces
        // the message cannot drop the created object.
        $this->jsonSend($code, self::attachCreatedObject($msg, $Maker));
    }
    /**
     * Displays the General tab.
     *
     * @return void
     */
    public function hardwaremanufacturerGeneral()
    {
        $fields = $this->_fields(false);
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
            'HARDWAREMANUFACTURER_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'HardwareManufacturer' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        $this->renderGeneralForm('hardwaremanufacturer', $rendered, $buttons);
    }
    /**
     * General tab post: the name.
     *
     * @return void
     */
    public function hardwaremanufacturerGeneralPost()
    {
        self::checkAuthAndCSRF();
        $name = trim((string)filter_input(INPUT_POST, 'hardwaremanufacturer'));
        HardwareManufacturer::assertRenamable($this->obj->get('id'), $name);
        $this->obj->set('name', $name);
    }
    /**
     * Displays the Aliases tab: the aliases of the manufacturer, and the
     * buttons below them to add one and to remove the selected ones.
     *
     * @return void
     */
    public function hardwaremanufacturerAliases()
    {
        $this->headerData = [_('Alias')];
        $this->attributes = [[]];
        // Add alias posts to sub=addalias, which needs create, and Remove
        // selected to sub=deletealias, which needs delete. Neither needs edit.
        $mayAdd = self::mayPost($this->node, 'addalias');
        $mayRemove = self::mayPost($this->node, 'deletealias');
        // Add is emitted first: of two bare float-end siblings the first
        // lands rightmost, and the destructive button sits on the left.
        $buttons = '';
        if ($mayAdd) {
            $buttons .= self::makeButton(
                'hardwaremanufacturer-alias-add',
                _('Add alias'),
                'btn btn-primary float-end'
            );
        }
        if ($mayRemove) {
            $buttons .= self::makeButton(
                'hardwaremanufacturer-alias-remove',
                _('Remove selected'),
                'btn btn-danger float-start'
            );
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'An alias is another spelling of the name that the '
                    . 'inventory can report. A host whose inventory reports '
                    . 'an alias is matched as this manufacturer.'
                )
            )
            . '</p>';
        $this->render(
            12,
            'hardwaremanufacturer-aliases-table',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        // Outside any form: the modal posts through the page script.
        echo '<div class="card-footer">';
        if ($mayAdd) {
            echo self::makeModal(
                'hardwaremanufacturer-alias-modal',
                '<h4 class="modal-title">' . \Initiator::e(_('Add an alias'))
                . '</h4>',
                self::makeInput(
                    'form-control',
                    'hardwaremanufacturer-alias',
                    _('Alias'),
                    'text',
                    'hardwaremanufacturer-alias',
                    '',
                    false,
                    false,
                    -1,
                    HardwareModelMatcher::MAX_LENGTH,
                    'spellcheck="false"'
                ),
                self::makeButton(
                    'hardwaremanufacturer-alias-cancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'hardwaremanufacturer-alias-commit',
                    _('Add'),
                    'btn btn-primary float-end'
                ),
                '',
                'primary'
            );
        }
        // Its own confirm modal: the shared #deleteModal of this page
        // deletes the manufacturer, and $.confirmDelete would unbind the
        // General tab's delete button from it.
        if ($mayRemove) {
            echo self::makeModal(
                'hardwaremanufacturer-alias-delete-modal',
                _('Confirm delete'),
                '<p>' . _('This cannot be undone.') . '</p>',
                self::makeButton(
                    'hardwaremanufacturer-alias-delete-cancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'hardwaremanufacturer-alias-delete-confirm',
                    _('Delete {0} selected'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the aliases of the manufacturer as one JSON list.
     *
     * @return void
     */
    public function getAliasList()
    {
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `hwaID`, `hwaAlias` FROM `hardwareManufacturerAliases` '
                . 'WHERE `hwaManufacturerID` = ? ORDER BY `hwaAlias`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hwaID'],
                'alias' => (string)$row['hwaAlias']
            ];
        }
        $this->jsonSend(...HardwareCatalogJson::listing($data));
    }
    /**
     * Displays the Rules tab: the rules that name the manufacturer. Read
     * only. A rule belongs to its model, so a rule is moved or removed on the
     * page of the model.
     *
     * @return void
     */
    public function hardwaremanufacturerRules()
    {
        $this->headerData = [
            _('Hardware model'),
            _('Source'),
            _('Mode'),
            _('Pattern')
        ];
        $this->attributes = [[], [], [], []];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'These rules name this manufacturer. A manufacturer that '
                    . 'a rule names cannot be deleted. Remove or move the '
                    . 'rules on the page of their hardware model.'
                )
            )
            . '</p>';
        $this->render(
            12,
            'hardwaremanufacturer-rules-table',
            '',
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the rules that name the manufacturer as one JSON list.
     *
     * @return void
     */
    public function getRuleList()
    {
        $source = [
            'sysproduct' => _('System product'),
            'sysversion' => _('System version'),
            'mbproductname' => _('Board product name'),
            'sysserial' => _('Serial number'),
            'caseasset' => _('Asset tag')
        ];
        $mode = [
            'exact' => _('Equals'),
            'prefix' => _('Starts with'),
            'suffix' => _('Ends with'),
            'contains' => _('Contains')
        ];
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `hwrID`, `hwrModelID`, `hwmName`, `hwrSource`, '
                . '`hwrMode`, `hwrPattern` '
                . 'FROM `hardwareModelRules` INNER JOIN `hardwareModels` '
                . 'ON `hwmID` = `hwrModelID` WHERE `hwrManufacturerID` = ? '
                . 'ORDER BY `hwmName`, `hwrSource`, `hwrMode`, `hwrPattern`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hwrID'],
                'modelID' => (int)$row['hwrModelID'],
                'model' => (string)$row['hwmName'],
                'source' => $source[$row['hwrSource']] ?? (string)$row['hwrSource'],
                'mode' => $mode[$row['hwrMode']] ?? (string)$row['hwrMode'],
                'pattern' => (string)$row['hwrPattern']
            ];
        }
        $this->jsonSend(...HardwareCatalogJson::listing($data));
    }
    /**
     * The edit display method
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [
            [
                'name' => _('General'),
                'id' => 'hardwaremanufacturer-general',
                'generator' => function () {
                    $this->hardwaremanufacturerGeneral();
                }
            ],
            [
                'name' => _('Aliases'),
                'id' => 'hardwaremanufacturer-aliases',
                'generator' => function () {
                    $this->hardwaremanufacturerAliases();
                }
            ],
            [
                'name' => _('Rules'),
                'id' => 'hardwaremanufacturer-rules',
                'generator' => function () {
                    $this->hardwaremanufacturerRules();
                }
            ]
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit the edit function.
     *
     * Only the General tab posts a form. The aliases have their own subs.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'HardwareManufacturer',
            'HARDWAREMANUFACTURER_EDIT',
            _('Manufacturer updated!'),
            _('Manufacturer Update Success'),
            _('Manufacturer Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'hardwaremanufacturer-general':
                        $this->hardwaremanufacturerGeneralPost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Manufacturer update failed!'));
                }
            }
        );
    }
    /**
     * Dispatch anchor for sub=addalias. A GET never does the work.
     *
     * @return void
     */
    public function addalias()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds an alias to the manufacturer of the URL.
     *
     * @return void
     */
    public function addaliasPost()
    {
        self::checkAuthAndCSRF();
        try {
            if (!$this->obj->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            HardwareManufacturerAlias::assertWritable($this->obj->get('id'));
            $alias = (new HardwareManufacturerAlias())
                ->plainInsert()
                ->set('manufacturerID', (int)$this->obj->get('id'))
                ->set('alias', (string)filter_input(INPUT_POST, 'alias'));
            if (!$alias->save()) {
                throw new \Exception(_('Add alias failed!'));
            }
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure($e, _('Alias Create Fail'))
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Alias added!'),
                _('Alias Create Success'),
                [],
                HTTPResponseCodes::HTTP_CREATED
            )
        );
    }
    /**
     * Dispatch anchor for sub=deletealias. A GET never does the work.
     *
     * @return void
     */
    public function deletealias()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes the selected aliases of the manufacturer of the URL.
     *
     * The ids come as remitems[], as $.deleteSelected posts them. The delete
     * names the manufacturer as well as the ids, so an id of another
     * manufacturer's alias removes nothing.
     *
     * @return void
     */
    public function deletealiasPost()
    {
        self::checkAuthAndCSRF();
        try {
            if (!$this->obj->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $posted = filter_input_array(
                INPUT_POST,
                ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $where = [
                'id' => HardwareModelMatcher::positiveIDs(
                    (array)($posted['remitems'] ?? [])
                ),
                'manufacturerID' => (int)$this->obj->get('id')
            ];
            if (!count($where['id'])
                || !count(Route::getIds('hardwaremanufactureralias', $where))
            ) {
                throw new \InvalidArgumentException(
                    _('The alias does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            Route::deletemass('hardwaremanufactureralias', $where);
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure($e, _('Alias Delete Fail'))
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Selected aliases removed!'),
                _('Alias Delete Success')
            )
        );
    }
    /**
     * Perform the actual delete.
     *
     * This overrides FOGPage::delete() for one reason: it keeps the 409. A
     * manufacturer that rules still name is a 409 with the count
     * (HardwareManufacturer::destroy()), and failureCode() would turn it
     * into a 400. HardwareCatalogJson::failure() keeps the status.
     *
     * @return void
     */
    public function delete()
    {
        // The 405 is written inline, as FOGPage::delete() does. The helper
        // for it makes a body read as a dispatch anchor to
        // ajax-subs-are-dispatchable, which then wants a deletePost().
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
        self::$HookManager->processEvent(
            'HARDWAREMANUFACTURER_DELETE_POST',
            [$this->childClass => &$this->obj]
        );
        $serverFault = false;
        try {
            $name = (string)$this->obj->get('name');
            if (false === $this->obj->destroy()) {
                $serverFault = true;
                throw new \Exception(_('Delete manufacturer failed!'));
            }
            $hook = 'HARDWAREMANUFACTURER_DELETE_SUCCESS';
            list($code, $msg) = HardwareCatalogJson::done(
                _('Successfully deleted') . ': ' . \Initiator::e($name),
                _('Delete Success')
            );
        } catch (\Throwable $e) {
            $hook = 'HARDWAREMANUFACTURER_DELETE_FAIL';
            list($code, $msg) = HardwareCatalogJson::failure(
                $e,
                _('Delete Fail')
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
     * Actually performs the deletion of the selected manufacturers.
     *
     * This overrides FOGPage::deletemulti() for one reason: it keeps the 409.
     * All or nothing: HardwareManufacturer::assertNoRulesLeft() takes the
     * whole id list, so one manufacturer that a rule names refuses the
     * batch with a 409, and failureCode() would turn that into a 400.
     *
     * @return void
     */
    public function deletemulti()
    {
        $posted = filter_input_array(
            INPUT_POST,
            ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        $remitems = HardwareModelMatcher::positiveIDs(
            (array)($posted['remitems'] ?? [])
        );
        Authorization::requirePageObjectScopeMass($this->node, $remitems);
        self::$HookManager->processEvent(
            'MULTI_REMOVE',
            ['removing' => &$remitems]
        );
        try {
            // An empty list must never reach the delete as a filter.
            if (!count($remitems)) {
                throw new \InvalidArgumentException(
                    _('No manufacturer is selected.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            Route::deletemass('hardwaremanufacturer', ['id' => $remitems]);
            list($code, $msg) = HardwareCatalogJson::done(
                _('Successfully deleted'),
                _('Delete Success')
            );
        } catch (\Throwable $e) {
            list($code, $msg) = HardwareCatalogJson::failure(
                $e,
                _('Remove Fail')
            );
        }
        $this->jsonSend($code, $msg);
    }
}
