<?php
/**
 * Hardware Model management page.
 *
 * PHP version 7.4+
 *
 * A hardware model names a kind of machine. Rules over the SMBIOS strings of
 * the inventory say which hosts hold it (ADR 0056).
 *
 * @category HardwareModelManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\DuplicateKey;
use FOG\Items\Bundle;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareManufacturerAlias;
use FOG\Items\HardwareModel;
use FOG\Items\HardwareModelBundleAssociation;
use FOG\Items\HardwareModelRule;
use FOG\Items\User;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\FirmwareApproval;
use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;

/**
 * Hardware Model management page.
 *
 * The catalog (models, rules, manufacturers and aliases) is global
 * configuration with no site scope (ADR 0056 D8). Every list of hosts, every
 * count of hosts and Apply rules now use the host scope of the caller.
 *
 * Every sub resolves in Authorization::SUB_OVERRIDES. A write to a rule, a
 * manufacturer or an alias takes the verb the REST class of the same row
 * takes. Apply rules now needs hardwaremodel.edit at the gate and host.edit
 * in the handler, because it writes the model of hosts.
 *
 * @category HardwareModelManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModelManagement extends FOGPage
{
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'hardwaremodel';
    /**
     * The grids are client side and have no row selection.
     *
     * @var bool
     */
    public $selectable = false;
    /**
     * Initializes the hardware model page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Hardware Model Management');
        parent::__construct($name ?: $this->name);
        $this->headerData = [
            _('Name'),
            _('Description'),
            _('Rules'),
            _('Hosts'),
            _('Firmware policy')
        ];
        $this->attributes = [[], [], [], [], []];
    }
    /**
     * Whether the caller may run Apply rules now.
     *
     * It writes the model of hosts, so it needs the permission to edit a
     * model and the permission to edit a host. The route gate holds the
     * first; the handler holds both, and the button shows only for both.
     *
     * @return bool
     */
    public static function canApply()
    {
        return Authorization::can('hardwaremodel.edit')
            && Authorization::can('host.edit');
    }
    /**
     * Whether the caller may see hosts through this page.
     *
     * The Hosts tab and the unassigned view list hosts and their inventory
     * strings, so they need host.view as well as the hardwaremodel verb.
     * The host counts on the model list need hardwaremodel.view only.
     *
     * @return bool
     */
    public static function canSeeHosts()
    {
        return Authorization::can('host.view');
    }
    /**
     * Answers 403 to a host-listing sub for a caller without host.view.
     *
     * @return void
     */
    private function _requireHostView()
    {
        // refuses() records the inline DENIED row (#2559).
        if (!Authorization::refuses('host.view')) {
            return;
        }
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_FORBIDDEN,
            (string)json_encode(
                [
                    'error' => _(
                        'Listing hosts needs the permission to view hosts.'
                    ),
                    'title' => _('Hosts Fail')
                ]
            )
        );
    }
    /**
     * The words for a reason the matcher gives.
     *
     * One place, so the host Inventory tab and this page say the same.
     *
     * @param string $reason a HardwareModelMatcher reason constant
     *
     * @return string
     */
    public static function reasonLabel($reason)
    {
        switch ($reason) {
            case HardwareModelMatcher::MATCHED:
                return _('a rule matches');
            case HardwareModelMatcher::NO_MANUFACTURER:
                return _('the manufacturer is not in the catalog');
            case HardwareModelMatcher::NO_RULE:
                return _('no rule matches');
            case HardwareModelMatcher::AMBIGUOUS:
                return _('rules of more than one model match');
            case HardwareModelMatcher::BLANK:
                return _('the inventory is blank');
        }
        return '';
    }
    /**
     * Reads rows with one query.
     *
     * @param string $sql    the statement
     * @param array  $params the values to bind
     *
     * @return array
     */
    private static function _rows($sql, array $params = [])
    {
        $q = self::$DB->link()->prepare($sql);
        $q->execute($params);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        return is_array($rows) ? $rows : [];
    }
    /**
     * Sends a list as {"data": [...]}.
     *
     * @param array $data the rows
     *
     * @return void
     */
    private function _sendList(array $data)
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data], JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }
    /**
     * Sends the answer of a write that worked.
     *
     * @param string $msg   the message
     * @param string $title the toast title
     * @param array  $extra more keys for the page script
     * @param int    $code  the status
     *
     * @return never
     */
    private function _sendDone(
        $msg,
        $title,
        array $extra = [],
        $code = HTTPResponseCodes::HTTP_SUCCESS
    ) {
        header('Content-type: application/json');
        $this->jsonSend(
            $code,
            (string)json_encode(
                ['msg' => $msg, 'title' => $title] + $extra,
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * Sends the answer of a write that failed. Never a blank 500.
     *
     * A refusal the model threw (a 400 for a bad rule, a 409 for a
     * manufacturer that rules still name) keeps its status and its words. A
     * taken unique value is a 409. Anything else is logged and answered with
     * one sentence, so a database message never reaches the page.
     *
     * @param \Throwable $e     what stopped the write
     * @param string     $title the toast title
     *
     * @return never
     */
    private function _sendFail(\Throwable $e, $title)
    {
        header('Content-type: application/json');
        if ($e instanceof DuplicateKey) {
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $text = $e->sentence();
        } elseif (in_array(
            (int)$e->getCode(),
            [HTTPResponseCodes::HTTP_FORBIDDEN, HTTPResponseCodes::HTTP_BAD_REQUEST],
            true
        )) {
            // A refusal of who asked (assertChangeable(), a permission) or
            // of an id that is not a whole number (assertWholeIds()).
            $code = (int)$e->getCode();
            $text = $e->getMessage();
        } elseif ($e instanceof \InvalidArgumentException) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $text = $e->getMessage();
        } else {
            self::error('Hardware model page: ' . $e->getMessage());
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $text = _('The change failed. See the server log.');
        }
        $this->jsonSend(
            $code,
            (string)json_encode(
                ['error' => $text, 'title' => $title],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * A select element from a value => label map.
     *
     * @param string $id       the id and the name
     * @param array  $options  value => label
     * @param string $selected the value to select
     * @param string $extra    more attributes, with a leading space
     *
     * @return string
     */
    private static function _select($id, array $options, $selected = '', $extra = '')
    {
        $html = '<select class="form-control" id="' . \Initiator::e($id)
            . '" name="' . \Initiator::e($id) . '"' . $extra . '>';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . \Initiator::e((string)$value) . '"'
                . ((string)$value === (string)$selected ? ' selected' : '')
                . '>' . \Initiator::e($label) . '</option>';
        }
        return $html . '</select>';
    }
    /**
     * The manufacturers as id => name.
     *
     * @return array
     */
    private static function _manufacturerOptions()
    {
        $out = [];
        foreach (
            self::_rows(
                'SELECT `hwfID`, `hwfName` FROM `hardwareManufacturers` '
                . 'ORDER BY `hwfName`'
            ) as $row
        ) {
            $out[(int)$row['hwfID']] = (string)$row['hwfName'];
        }
        return $out;
    }
    /**
     * The source and mode labels, one map for the form and the grid.
     *
     * @return array source and mode, each value => label
     */
    private static function _ruleWords()
    {
        return [
            'source' => [
                'sysproduct' => _('System product'),
                'sysversion' => _('System version'),
                'mbproductname' => _('Board product name')
            ],
            'mode' => [
                'exact' => _('Equals'),
                'prefix' => _('Starts with'),
                'suffix' => _('Ends with'),
                'contains' => _('Contains')
            ]
        ];
    }
    /**
     * The rule form: manufacturer, source, mode and pattern.
     *
     * Shared by the Rules tab and the Create rule dialog of the unassigned
     * page, so the two cannot drift apart. The ids carry a prefix so both
     * can live in one document.
     *
     * @param string $prefix  the id prefix
     * @param string $modelID the model, for the dialog's own select
     *
     * @return string
     */
    private static function _ruleFields($prefix, $modelID = '')
    {
        $labelClass = 'col-sm-3 col-form-label';
        $words = self::_ruleWords();
        $makers = [
            '' => '- ' . _('Please select an option') . ' -'
        ] + self::_manufacturerOptions();
        $fields = [];
        if ('' === $modelID) {
            $models = [
                '' => '- ' . _('Please select an option') . ' -'
            ];
            foreach (
                self::_rows(
                    'SELECT `hwmID`, `hwmName` FROM `hardwareModels` '
                    . 'ORDER BY `hwmName`'
                ) as $row
            ) {
                $models[(int)$row['hwmID']] = (string)$row['hwmName'];
            }
            $fields[self::makeLabel(
                $labelClass,
                $prefix . '-model',
                _('Hardware model')
            )] = self::_select($prefix . '-model', $models);
        }
        $fields[self::makeLabel(
            $labelClass,
            $prefix . '-manufacturer',
            _('Manufacturer')
        )] = self::_select($prefix . '-manufacturer', $makers);
        $fields[self::makeLabel(
            $labelClass,
            $prefix . '-source',
            _('Source')
        )] = self::_select($prefix . '-source', $words['source']);
        $fields[self::makeLabel(
            $labelClass,
            $prefix . '-mode',
            _('Mode')
        )] = self::_select($prefix . '-mode', $words['mode']);
        $fields[self::makeLabel(
            $labelClass,
            $prefix . '-pattern',
            _('Pattern')
        )] = self::makeInput(
            'form-control',
            $prefix . '-pattern',
            '',
            'text',
            $prefix . '-pattern',
            '',
            false,
            false,
            -1,
            HardwareModelMatcher::MAX_LENGTH,
            'spellcheck="false"'
        )
            . '<p class="form-text">'
            . \Initiator::e(
                _(
                    'A plain text, with no wildcard character. Letter case '
                    . 'and extra spaces do not matter. A mode other than '
                    . 'Equals needs at least 4 characters.'
                )
            )
            . '</p>';
        return self::formFields($fields);
    }
    /**
     * The texts the page scripts show, as data- attributes.
     *
     * @return string
     */
    private static function _scriptTexts()
    {
        $words = self::_ruleWords();
        $data = [
            'by-rule' => _('Rules'),
            'by-person' => _('A person'),
            'remove' => _('Remove'),
            'confirm-remove-rule' => _('Remove this rule? Hosts keep their model until the rules run again.'),
            'confirm-remove-bundle' => _('Remove this bundle grant? Hosts of this model lose the bundle.'),
            'any-os' => _('Any'),
            'confirm-remove-alias' => _('Remove this alias?'),
            'confirm-remove-maker' => _('Delete this manufacturer and its aliases?'),
            'confirm-apply' => _('Run the rules now over every host that is set to Automatic?'),
            'create-rule' => _('Create rule'),
            'rename' => _('Rename'),
            'add-alias' => _('Add alias'),
            'aliases-none' => _('No aliases'),
            'modal-rename' => _('Rename the manufacturer'),
            'modal-alias' => _('Add an alias'),
            'pick-model' => _('Choose a hardware model first.'),
            'pick-maker' => _('Choose a manufacturer first.')
        ];
        foreach ($words['source'] as $key => $label) {
            $data['source-' . $key] = $label;
        }
        foreach ($words['mode'] as $key => $label) {
            $data['mode-' . $key] = $label;
        }
        return self::dataAttributes($data);
    }
    /**
     * The Apply rules now button, or '' for a user who may not run it.
     *
     * @return string
     */
    private static function _applyButton()
    {
        if (!self::canApply()) {
            return '';
        }
        return self::makeButton(
            'hardwaremodel-apply',
            _('Apply rules now'),
            'btn btn-warning float-end'
        );
    }
    /**
     * Presents the model list.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('All Hardware Models');
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $this->title . '</h4>';
        echo '</div>';
        echo '<div class="card-body" id="hardwaremodel-list"'
            . self::_scriptTexts() . '>';
        echo '<p>'
            . \Initiator::e(
                _(
                    'A model names a kind of machine. Rules over the '
                    . 'inventory strings of a host give it a model when its '
                    . 'inventory is read. Editing a rule changes no host '
                    . 'until the inventory is read again or you press '
                    . 'Apply rules now.'
                )
            )
            . '</p>';
        $this->render(
            12,
            'dataTable',
            self::_applyButton(),
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the models with their rule and host counts as one JSON list.
     *
     * The host count is inside the host scope of the caller.
     *
     * @return void
     */
    public function getModelList()
    {
        $hosts = [];
        $scope = Authorization::scopedObjectWhere(
            'host',
            '`hosts`.`hostID`'
        );
        foreach (
            self::_rows(
                'SELECT `hostHardwareModelID` AS `m`, COUNT(*) AS `n` '
                . 'FROM `hosts` WHERE `hostHardwareModelID` IS NOT NULL'
                . (null === $scope ? '' : ' AND (' . $scope . ')')
                . ' GROUP BY `hostHardwareModelID`'
            ) as $row
        ) {
            $hosts[(int)$row['m']] = (int)$row['n'];
        }
        $rules = [];
        foreach (
            self::_rows(
                'SELECT `hwrModelID` AS `m`, COUNT(*) AS `n` '
                . 'FROM `hardwareModelRules` GROUP BY `hwrModelID`'
            ) as $row
        ) {
            $rules[(int)$row['m']] = (int)$row['n'];
        }
        $data = [];
        $words = FirmwareApproval::policyLabels();
        // The global mode, read once for every row.
        $global = FirmwareApproval::mode();
        foreach (
            self::_rows(
                'SELECT `hwmID`, `hwmName`, `hwmDescription`, '
                . '`hwmFirmwarePolicy` '
                . 'FROM `hardwareModels` ORDER BY `hwmName`'
            ) as $row
        ) {
            $id = (int)$row['hwmID'];
            $policy = (string)($row['hwmFirmwarePolicy'] ?? '');
            $data[] = [
                'id' => $id,
                'name' => (string)$row['hwmName'],
                'description' => (string)$row['hwmDescription'],
                'rules' => $rules[$id] ?? 0,
                'hosts' => $hosts[$id] ?? 0,
                // The stored policy. A policy that the global setting
                // beats (the effective mode is stricter than the stored
                // one) says so. An equal mode is not beaten.
                'policy' => '' === $policy
                    || FirmwareApproval::effectiveMode($global, $policy) === $policy
                    ? ($words[$policy] ?? $policy)
                    : sprintf(
                        _('%1$s (the global setting is stricter)'),
                        $words[$policy] ?? $policy
                    )
            ];
        }
        $this->_sendList($data);
    }
    /**
     * Builds the create-form fields (shared by add()).
     *
     * @return array
     */
    protected function _addFields()
    {
        return $this->_fields(true);
    }
    /**
     * The name and description fields, for create and the General tab.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _fields($isNew)
    {
        $name = $isNew ? '' : (string)$this->obj->get('name');
        $description = $isNew ? '' : (string)$this->obj->get('description');
        $labelClass = 'col-sm-3 col-form-label';
        $policy = $isNew ? '' : (string)$this->obj->get('firmwarePolicy');
        $words = FirmwareApproval::policyLabels();
        $global = FirmwareApproval::mode();
        $effective = FirmwareApproval::effectiveMode($global, $policy);
        // A policy changes which firmware a host flashes, so the select is
        // live only for a user who may approve firmware (ADR 0057).
        $policyAttrs = self::fogFieldIf(!$isNew, 'firmwarePolicy')
            . (Authorization::can('firmware.approve') ? '' : ' disabled');
        return [
            self::makeLabel(
                $labelClass,
                'hardwaremodel',
                _('Name')
            ) => self::makeInput(
                'form-control hardwaremodelname-input',
                'hardwaremodel',
                _('Name'),
                'text',
                'hardwaremodel',
                $name,
                true,
                false,
                -1,
                HardwareModelMatcher::MAX_LENGTH,
                self::fogFieldIf(!$isNew, 'name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control hardwaremodeldescription-input',
                'description',
                _('Description'),
                'description',
                $description,
                false,
                false,
                self::fogFieldIf(!$isNew, 'description')
            ),
            self::makeLabel(
                $labelClass,
                'firmwarePolicy',
                _('Firmware policy')
            ) => self::_select(
                'firmwarePolicy',
                $words,
                $policy,
                $policyAttrs
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    sprintf(
                        _(
                            'Effective: %1$s. The global setting is %2$s; '
                            . 'the stricter of the two applies.'
                        ),
                        $words[$effective] ?? $effective,
                        $words[$global] ?? $global
                    )
                )
                . '</p>'
        ];
    }
    /**
     * Create a new hardware model.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'hardwaremodel',
            _('Create New Hardware Model'),
            'HARDWAREMODEL_ADD_FIELDS',
            'HardwareModel'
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
            'HardwareModel',
            'HARDWAREMODEL_ADD',
            _('Hardware model added!'),
            _('Hardware Model Create Success'),
            _('Hardware Model Create Fail'),
            function (&$serverFault) {
                // save() refuses an empty or a long name with an
                // InvalidArgumentException, which handleAddPost() turns into
                // a 400 carrying the message.
                $Model = (new HardwareModel())
                    ->set(
                        'name',
                        trim((string)filter_input(INPUT_POST, 'hardwaremodel'))
                    )
                    ->set(
                        'description',
                        trim((string)filter_input(INPUT_POST, 'description'))
                    );
                // A create with a policy is a change from '', so it needs
                // firmware.approve (the page copy of
                // Route::_assertFirmwarePolicyOf). A disabled select posts
                // nothing, which reads as ''.
                $this->_applyFirmwarePolicy($Model);
                if (!self::savePlainInsert($Model, _('Add hardware model failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add hardware model failed!'));
                }
                return $Model;
            }
        );
    }
    /**
     * Displays the General tab.
     *
     * @return void
     */
    public function hardwaremodelGeneral()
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
            'HARDWAREMODEL_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'HardwareModel' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        $this->renderGeneralForm('hardwaremodel', $rendered, $buttons);
    }
    /**
     * General tab post: the name and the description.
     *
     * @return void
     */
    public function hardwaremodelGeneralPost()
    {
        self::checkAuthAndCSRF();
        $this->obj
            ->set('name', trim((string)filter_input(INPUT_POST, 'hardwaremodel')))
            ->set(
                'description',
                trim((string)filter_input(INPUT_POST, 'description'))
            );
        $this->_applyFirmwarePolicy($this->obj);
    }
    /**
     * Sets the posted firmware policy on a model, or refuses (#2651).
     *
     * A policy decides which firmware a host flashes, so a CHANGED value
     * needs firmware.approve on top of hardwaremodel.edit. This mirrors
     * Route::_assertFirmwarePolicyOf: a post of the stored value, and a
     * create with '', need nothing extra. A post with no value (the select
     * is disabled without the permission) leaves the policy as it is.
     * assertPermission() writes the inline DENIED row (#2559). Its 403
     * exception is what handleEditPost() and handleAddPost() answer as a
     * refusal.
     *
     * @param HardwareModel $model the model to set the policy on
     *
     * @throws \Exception code 403 when the value changed and the user lacks
     *                    firmware.approve
     *
     * @return void
     */
    private function _applyFirmwarePolicy(HardwareModel $model)
    {
        $posted = filter_input(INPUT_POST, 'firmwarePolicy');
        if (!is_string($posted)) {
            return;
        }
        $posted = trim($posted);
        if ($posted === (string)$model->get('firmwarePolicy')) {
            return;
        }
        Authorization::assertPermission(
            'firmware.approve',
            _('You do not have permission to change a firmware policy.')
        );
        $model->set('firmwarePolicy', $posted);
    }
    /**
     * Displays the Rules tab: the grid, and the form that adds a rule.
     *
     * @return void
     */
    public function hardwaremodelRules()
    {
        echo '<div id="hardwaremodel-rules" data-model="'
            . (int)$this->obj->get('id') . '"'
            . self::_scriptTexts() . '>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Rules') . '</h4></div>';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'A host gets this model when its manufacturer string '
                    . 'names the manufacturer of a rule and the rule matches '
                    . 'the source. An Equals match beats the other modes. '
                    . 'Two models that match at the same level give no '
                    . 'model.'
                )
            )
            . '</p>';
        echo '<table id="hardwaremodel-rules-table" class="display table '
            . 'table-bordered table-striped"><thead><tr>';
        foreach (
            [
                _('Manufacturer'),
                _('Source'),
                _('Mode'),
                _('Pattern'),
                ''
            ] as $title
        ) {
            echo '<th>' . \Initiator::e($title) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Add a rule') . '</h4></div>';
        echo '<div class="card-body" id="hardwaremodel-rule-form">';
        echo self::_ruleFields('hwm-rule', (string)$this->obj->get('id'));
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeButton(
            'hardwaremodel-rule-add',
            _('Add rule'),
            'btn btn-primary float-end'
        );
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the rules of the model as one JSON list.
     *
     * @return void
     */
    public function getRuleList()
    {
        $data = [];
        foreach (
            self::_rows(
                'SELECT `hwrID`, `hwrManufacturerID`, `hwfName`, '
                . '`hwrSource`, `hwrMode`, `hwrPattern` '
                . 'FROM `hardwareModelRules` INNER JOIN `hardwareManufacturers` '
                . 'ON `hwfID` = `hwrManufacturerID` WHERE `hwrModelID` = ? '
                . 'ORDER BY `hwfName`, `hwrSource`, `hwrMode`, `hwrPattern`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hwrID'],
                'manufacturerID' => (int)$row['hwrManufacturerID'],
                'manufacturer' => (string)$row['hwfName'],
                'source' => (string)$row['hwrSource'],
                'mode' => (string)$row['hwrMode'],
                'pattern' => (string)$row['hwrPattern']
            ];
        }
        $this->_sendList($data);
    }
    /**
     * Displays the Bundles tab: the bundles the model grants, and the form
     * that grants one (#3178).
     *
     * Every host of the model gets a granted bundle. An Image OS narrows a
     * grant to the hosts whose image has that OS. The form and the Remove
     * buttons show only to a caller who may change a grant
     * (HardwareModelBundleAssociation::canChange()).
     *
     * @return void
     */
    public function hardwaremodelBundles()
    {
        $canChange = HardwareModelBundleAssociation::canChange();
        echo '<div id="hardwaremodel-bundles" data-model="'
            . (int)$this->obj->get('id') . '" data-can-change="'
            . ($canChange ? '1' : '0') . '"'
            . self::_scriptTexts() . '>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Bundles') . '</h4></div>';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'Every host of this model gets the bundles listed here. '
                    . 'An Image OS limits a grant to the hosts whose image '
                    . 'has that OS. A host with no image gets only the '
                    . 'grants for any OS. A bundle that the host or its '
                    . 'groups already grant keeps its place.'
                )
            )
            . '</p>';
        echo '<table id="hardwaremodel-bundles-table" class="display table '
            . 'table-bordered table-striped"><thead><tr>';
        foreach ([_('Bundle'), _('Image OS'), ''] as $title) {
            echo '<th>' . \Initiator::e($title) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        if ($canChange) {
            $bundles = [
                '' => '- ' . _('Please select an option') . ' -'
            ];
            foreach (
                self::_rows(
                    'SELECT `bID`, `bName` FROM `bundles` ORDER BY `bName`'
                ) as $row
            ) {
                $bundles[(int)$row['bID']] = (string)$row['bName'];
            }
            $systems = ['' => _('Any')];
            foreach (
                self::_rows(
                    'SELECT `osID`, `osName` FROM `os` ORDER BY `osName`'
                ) as $row
            ) {
                $systems[(int)$row['osID']] = (string)$row['osName'];
            }
            $labelClass = 'col-sm-3 col-form-label';
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header"><h4 class="card-title">'
                . _('Grant a bundle') . '</h4></div>';
            echo '<div class="card-body" id="hardwaremodel-bundle-form">';
            echo self::formFields(
                [
                    self::makeLabel(
                        $labelClass,
                        'hwm-bundle-bundle',
                        _('Bundle')
                    ) => self::_select('hwm-bundle-bundle', $bundles),
                    self::makeLabel(
                        $labelClass,
                        'hwm-bundle-os',
                        _('Image OS')
                    ) => self::_select('hwm-bundle-os', $systems)
                ]
            );
            echo '</div>';
            echo '<div class="card-footer">';
            echo self::makeButton(
                'hardwaremodel-bundle-add',
                _('Grant bundle'),
                'btn btn-primary float-end'
            );
            echo '</div>';
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * Serves the bundles the model grants as one JSON list.
     *
     * @return void
     */
    public function getBundleList()
    {
        $data = [];
        foreach (
            self::_rows(
                'SELECT `hmbaID`, `hmbaBundleID`, `bName`, `hmbaOSID`, '
                . '`osName` FROM `hardwareModelBundleAssoc` '
                . 'INNER JOIN `bundles` ON `bID` = `hmbaBundleID` '
                . 'LEFT JOIN `os` ON `osID` = `hmbaOSID` '
                . 'WHERE `hmbaModelID` = ? ORDER BY `hmbaID`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hmbaID'],
                'bundleID' => (int)$row['hmbaBundleID'],
                'bundle' => (string)$row['bName'],
                'osID' => null === $row['hmbaOSID']
                    ? null
                    : (int)$row['hmbaOSID'],
                'os' => (string)($row['osName'] ?? '')
            ];
        }
        $this->_sendList($data);
    }
    /**
     * Dispatch anchor for sub=addbundle. A GET never does the work.
     *
     * @return void
     */
    public function addbundle()
    {
        self::methodNotAllowed();
    }
    /**
     * Grants a bundle to a model.
     *
     * The caller must be allowed to change a grant
     * (HardwareModelBundleAssociation::assertChangeable()). The model, the
     * bundle and a named OS must exist (404). An id that is not a whole
     * number is a 400. An empty or zero OS is Any. A model and bundle that
     * are already granted give a 409.
     *
     * @return void
     */
    public function addbundlePost()
    {
        self::checkAuthAndCSRF();
        try {
            HardwareModelBundleAssociation::assertChangeable();
            $raw = [
                'modelID' => filter_input(INPUT_POST, 'modelID'),
                'bundleID' => filter_input(INPUT_POST, 'bundleID'),
                'osID' => filter_input(INPUT_POST, 'osID')
            ];
            HardwareModelBundleAssociation::assertWholeIds(array_values($raw));
            $model = new HardwareModel((int)$raw['modelID']);
            if (!$model->isValid()) {
                throw new \InvalidArgumentException(
                    _('The hardware model does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $bundle = new Bundle((int)$raw['bundleID']);
            if (!$bundle->isValid()) {
                throw new \InvalidArgumentException(
                    _('The bundle does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $osID = (int)$raw['osID'];
            if ($osID > 0
                && count(
                    self::_rows(
                        'SELECT `osID` FROM `os` WHERE `osID` = ?',
                        [$osID]
                    )
                ) < 1
            ) {
                throw new \InvalidArgumentException(
                    _('The image OS does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $grant = (new HardwareModelBundleAssociation())
                ->plainInsert()
                ->set('modelID', (int)$model->get('id'))
                ->set('bundleID', (int)$bundle->get('id'))
                ->set('osID', $osID > 0 ? $osID : null);
            try {
                $saved = $grant->save();
            } catch (DuplicateKey $e) {
                // The unique key is the model and bundle, whatever the OS.
                // Say that in words: DuplicateKey::sentence() names columns.
                throw new \InvalidArgumentException(
                    _('This bundle is already granted to this model. To change its image OS, remove the grant and add it again.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$saved) {
                throw new \Exception(_('Grant bundle failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Hardware Model Bundle Grant Fail'));
        }
        $this->_sendDone(
            _('Bundle granted!'),
            _('Hardware Model Bundle Grant Success'),
            [],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * Dispatch anchor for sub=deletebundle. A GET never does the work.
     *
     * @return void
     */
    public function deletebundle()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes one bundle grant. The caller must be allowed to change a grant.
     *
     * @return void
     */
    public function deletebundlePost()
    {
        self::checkAuthAndCSRF();
        try {
            HardwareModelBundleAssociation::assertChangeable();
            $raw = filter_input(INPUT_POST, 'grantID');
            HardwareModelBundleAssociation::assertWholeIds([$raw]);
            $grant = new HardwareModelBundleAssociation((int)$raw);
            if (!$grant->isValid()) {
                throw new \InvalidArgumentException(
                    _('The bundle grant does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (false === $grant->destroy()) {
                throw new \Exception(_('Remove bundle grant failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Hardware Model Bundle Grant Delete Fail'));
        }
        $this->_sendDone(
            _('Bundle grant removed!'),
            _('Hardware Model Bundle Grant Delete Success')
        );
    }
    /**
     * Displays the Hosts tab: the hosts that hold the model.
     *
     * @return void
     */
    public function hardwaremodelHosts()
    {
        echo '<div id="hardwaremodel-hosts" data-model="'
            . (int)$this->obj->get('id') . '"'
            . self::_scriptTexts() . '>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Hosts with this model') . '</h4></div>';
        echo '<div class="card-body">';
        echo '<table id="hardwaremodel-hosts-table" class="display table '
            . 'table-bordered table-striped"><thead><tr>';
        foreach ([_('Host'), _('Model set by')] as $title) {
            echo '<th>' . \Initiator::e($title) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the hosts that hold the model, inside the host scope.
     *
     * @return void
     */
    public function getModelHosts()
    {
        $this->_requireHostView();
        $scope = Authorization::scopedObjectWhere(
            'host',
            '`hosts`.`hostID`'
        );
        $data = [];
        foreach (
            self::_rows(
                'SELECT `hostID`, `hostName`, `hostHardwareModelManual` '
                . 'FROM `hosts` WHERE `hostHardwareModelID` = ?'
                . (null === $scope ? '' : ' AND (' . $scope . ')')
                . ' ORDER BY `hostName`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hostID'],
                'name' => (string)$row['hostName'],
                'manual' => (int)$row['hostHardwareModelManual']
            ];
        }
        $this->_sendList($data);
    }
    /**
     * The profile edit display method
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [
            [
                'name' => _('General'),
                'id' => 'hardwaremodel-general',
                'generator' => function () {
                    $this->hardwaremodelGeneral();
                }
            ],
            [
                'name' => _('Rules'),
                'id' => 'hardwaremodel-rules-tab',
                'generator' => function () {
                    $this->hardwaremodelRules();
                }
            ]
        ];
        // The Bundles tab (#3178) lists bundles, so it needs bundle.view.
        if (Authorization::can('bundle.view')) {
            $tabData[] = [
                'name' => _('Bundles'),
                'id' => 'hardwaremodel-bundles-tab',
                'generator' => function () {
                    $this->hardwaremodelBundles();
                }
            ];
        }
        // The Hosts tab lists hosts, so it also needs host.view.
        if (self::canSeeHosts()) {
            $tabData[] = [
                'name' => _('Hosts'),
                'id' => 'hardwaremodel-hosts-tab',
                'generator' => function () {
                    $this->hardwaremodelHosts();
                }
            ];
        }
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit the edit function.
     *
     * Only the General tab posts a form. The rules, the manufacturers and
     * Apply rules now have their own subs.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'HardwareModel',
            'HARDWAREMODEL_EDIT',
            _('Hardware model updated!'),
            _('Hardware Model Update Success'),
            _('Hardware Model Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'hardwaremodel-general':
                        $this->hardwaremodelGeneralPost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Hardware model update failed!'));
                }
            }
        );
    }
    /**
     * Dispatch anchor for sub=addrule. A GET never does the work.
     *
     * @return void
     */
    public function addrule()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds a rule to a model.
     *
     * The model and the manufacturer must exist. The rule refuses an unknown
     * source or mode, an empty pattern and a short wildcard pattern with a
     * 400, and a rule that exists with a 409.
     *
     * @return void
     */
    public function addrulePost()
    {
        self::checkAuthAndCSRF();
        try {
            $model = new HardwareModel(
                (int)filter_input(INPUT_POST, 'modelID', FILTER_VALIDATE_INT)
            );
            if (!$model->isValid()) {
                throw new \InvalidArgumentException(
                    _('The hardware model does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $maker = new HardwareManufacturer(
                (int)filter_input(INPUT_POST, 'manufacturerID', FILTER_VALIDATE_INT)
            );
            if (!$maker->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $rule = (new HardwareModelRule())
                ->plainInsert()
                ->set('modelID', (int)$model->get('id'))
                ->set('manufacturerID', (int)$maker->get('id'))
                ->set('source', (string)filter_input(INPUT_POST, 'source'))
                ->set('mode', (string)filter_input(INPUT_POST, 'mode'))
                ->set('pattern', (string)filter_input(INPUT_POST, 'pattern'));
            if (!$rule->save()) {
                throw new \Exception(_('Add rule failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Hardware Model Rule Create Fail'));
        }
        $this->_sendDone(
            _('Rule added!'),
            _('Hardware Model Rule Create Success'),
            [],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * Dispatch anchor for sub=deleterule. A GET never does the work.
     *
     * @return void
     */
    public function deleterule()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes one rule. The hosts keep their model until the rules run again.
     *
     * @return void
     */
    public function deleterulePost()
    {
        self::checkAuthAndCSRF();
        try {
            $rule = new HardwareModelRule(
                (int)filter_input(INPUT_POST, 'ruleID', FILTER_VALIDATE_INT)
            );
            if (!$rule->isValid()) {
                throw new \InvalidArgumentException(
                    _('The rule does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (false === $rule->destroy()) {
                throw new \Exception(_('Remove rule failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Hardware Model Rule Delete Fail'));
        }
        $this->_sendDone(
            _('Rule removed!'),
            _('Hardware Model Rule Delete Success')
        );
    }
    /**
     * Presents the manufacturers and their aliases.
     *
     * @return void
     */
    public function manufacturers()
    {
        $this->title = _('Manufacturers and Aliases');
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Add a manufacturer') . '</h4></div>';
        echo '<div class="card-body" id="hardwaremanufacturer-form">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'The name is what the manufacturer string of the '
                    . 'inventory reports, such as Dell Inc. An alias is '
                    . 'another spelling of the same name.'
                )
            )
            . '</p>';
        echo self::formFields(
            [
                self::makeLabel(
                    'col-sm-3 col-form-label',
                    'hardwaremanufacturer-name',
                    _('Name')
                ) => self::makeInput(
                    'form-control',
                    'hardwaremanufacturer-name',
                    _('Name'),
                    'text',
                    'hardwaremanufacturer-name',
                    '',
                    false,
                    false,
                    -1,
                    HardwareModelMatcher::MAX_LENGTH,
                    'spellcheck="false"'
                )
            ]
        );
        echo '</div>';
        echo '<div class="card-footer">'
            . self::makeButton(
                'hardwaremanufacturer-add',
                _('Add manufacturer'),
                'btn btn-primary float-end'
            )
            . '</div>';
        echo '</div>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Manufacturers') . '</h4></div>';
        echo '<div class="card-body" id="hardwaremanufacturer-list"'
            . self::_scriptTexts() . '>';
        echo '<table id="hardwaremanufacturer-table" class="display table '
            . 'table-bordered table-striped"><thead><tr>';
        foreach (
            [_('Name'), _('Aliases'), _('Rules'), ''] as $title
        ) {
            echo '<th>' . \Initiator::e($title) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo self::makeModal(
            'hardwaremanufacturer-text-modal',
            '<h4 class="modal-title" id="hardwaremanufacturer-text-title"></h4>',
            self::makeInput(
                'form-control',
                'hardwaremanufacturer-text',
                '',
                'text',
                'hardwaremanufacturer-text',
                '',
                false,
                false,
                -1,
                HardwareModelMatcher::MAX_LENGTH,
                'spellcheck="false"'
            ),
            self::makeButton(
                'hardwaremanufacturer-text-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'hardwaremanufacturer-text-commit',
                _('Update'),
                'btn btn-primary float-end'
            ),
            '',
            'default'
        );
    }
    /**
     * Serves the manufacturers, with aliases and rule counts, as one list.
     *
     * @return void
     */
    public function getManufacturerList()
    {
        $aliases = [];
        foreach (
            self::_rows(
                'SELECT `hwaID`, `hwaManufacturerID`, `hwaAlias` '
                . 'FROM `hardwareManufacturerAliases` ORDER BY `hwaAlias`'
            ) as $row
        ) {
            $aliases[(int)$row['hwaManufacturerID']][] = [
                'id' => (int)$row['hwaID'],
                'alias' => (string)$row['hwaAlias']
            ];
        }
        $rules = [];
        foreach (
            self::_rows(
                'SELECT `hwrManufacturerID` AS `m`, COUNT(*) AS `n` '
                . 'FROM `hardwareModelRules` GROUP BY `hwrManufacturerID`'
            ) as $row
        ) {
            $rules[(int)$row['m']] = (int)$row['n'];
        }
        $data = [];
        foreach (
            self::_rows(
                'SELECT `hwfID`, `hwfName` FROM `hardwareManufacturers` '
                . 'ORDER BY `hwfName`'
            ) as $row
        ) {
            $id = (int)$row['hwfID'];
            $data[] = [
                'id' => $id,
                'name' => (string)$row['hwfName'],
                'aliases' => $aliases[$id] ?? [],
                'rules' => $rules[$id] ?? 0
            ];
        }
        $this->_sendList($data);
    }
    /**
     * Dispatch anchor for sub=addmanufacturer. A GET never does the work.
     *
     * @return void
     */
    public function addmanufacturer()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds a manufacturer.
     *
     * @return void
     */
    public function addmanufacturerPost()
    {
        self::checkAuthAndCSRF();
        try {
            $maker = (new HardwareManufacturer())
                ->plainInsert()
                ->set('name', (string)filter_input(INPUT_POST, 'name'));
            if (!$maker->save()) {
                throw new \Exception(_('Add manufacturer failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Manufacturer Create Fail'));
        }
        $this->_sendDone(
            _('Manufacturer added!'),
            _('Manufacturer Create Success'),
            [],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * Dispatch anchor for sub=editmanufacturer. A GET never does the work.
     *
     * @return void
     */
    public function editmanufacturer()
    {
        self::methodNotAllowed();
    }
    /**
     * Renames a manufacturer.
     *
     * @return void
     */
    public function editmanufacturerPost()
    {
        self::checkAuthAndCSRF();
        try {
            $maker = new HardwareManufacturer(
                (int)filter_input(INPUT_POST, 'manufacturerID', FILTER_VALIDATE_INT)
            );
            if (!$maker->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $maker->set('name', (string)filter_input(INPUT_POST, 'name'));
            if (!$maker->save()) {
                throw new \Exception(_('Update manufacturer failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Manufacturer Update Fail'));
        }
        $this->_sendDone(
            _('Manufacturer updated!'),
            _('Manufacturer Update Success')
        );
    }
    /**
     * Dispatch anchor for sub=deletemanufacturer. A GET never does the work.
     *
     * @return void
     */
    public function deletemanufacturer()
    {
        self::methodNotAllowed();
    }
    /**
     * Deletes a manufacturer and its aliases.
     *
     * A manufacturer that a rule names is refused with a 409 and the count
     * of rules (HardwareManufacturer::destroy()).
     *
     * @return void
     */
    public function deletemanufacturerPost()
    {
        self::checkAuthAndCSRF();
        try {
            $maker = new HardwareManufacturer(
                (int)filter_input(INPUT_POST, 'manufacturerID', FILTER_VALIDATE_INT)
            );
            if (!$maker->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (false === $maker->destroy()) {
                throw new \Exception(_('Delete manufacturer failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Manufacturer Delete Fail'));
        }
        $this->_sendDone(
            _('Manufacturer deleted!'),
            _('Manufacturer Delete Success')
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
     * Adds an alias to a manufacturer.
     *
     * @return void
     */
    public function addaliasPost()
    {
        self::checkAuthAndCSRF();
        try {
            $maker = new HardwareManufacturer(
                (int)filter_input(INPUT_POST, 'manufacturerID', FILTER_VALIDATE_INT)
            );
            if (!$maker->isValid()) {
                throw new \InvalidArgumentException(
                    _('The manufacturer does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $alias = (new HardwareManufacturerAlias())
                ->plainInsert()
                ->set('manufacturerID', (int)$maker->get('id'))
                ->set('alias', (string)filter_input(INPUT_POST, 'alias'));
            if (!$alias->save()) {
                throw new \Exception(_('Add alias failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Alias Create Fail'));
        }
        $this->_sendDone(
            _('Alias added!'),
            _('Alias Create Success'),
            [],
            HTTPResponseCodes::HTTP_CREATED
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
     * Removes one alias.
     *
     * @return void
     */
    public function deletealiasPost()
    {
        self::checkAuthAndCSRF();
        try {
            $alias = new HardwareManufacturerAlias(
                (int)filter_input(INPUT_POST, 'aliasID', FILTER_VALIDATE_INT)
            );
            if (!$alias->isValid()) {
                throw new \InvalidArgumentException(
                    _('The alias does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (false === $alias->destroy()) {
                throw new \Exception(_('Remove alias failed!'));
            }
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Alias Delete Fail'));
        }
        $this->_sendDone(
            _('Alias removed!'),
            _('Alias Delete Success')
        );
    }
    /**
     * Presents the hosts that have an inventory and no model.
     *
     * @return void
     */
    public function unassigned()
    {
        // A page, not a data call: refused by the dispatcher's own page gate
        // for the host list (host.view), so it is audited and ends the way
        // every page refusal does. The data subs answer a JSON 403 instead.
        Authorization::requirePagePermission('host', 'list');
        $this->title = _('Hosts With No Model');
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . $this->title . '</h4></div>';
        echo '<div class="card-body" id="hardwaremodel-unassigned"'
            . self::_scriptTexts() . '>';
        echo '<p>'
            . \Initiator::e(
                _(
                    'These hosts have an inventory and no model. Create rule '
                    . 'opens a rule with the strings of the host filled in.'
                )
            )
            . '</p>';
        echo '<table id="hardwaremodel-unassigned-table" class="display '
            . 'table table-bordered table-striped"><thead><tr>';
        foreach (
            [
                _('Host'),
                _('Manufacturer string'),
                _('System product'),
                _('System version'),
                _('Board product name'),
                _('Why no model'),
                ''
            ] as $title
        ) {
            echo '<th>' . \Initiator::e($title) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '<div class="card-footer">' . self::_applyButton() . '</div>';
        echo '</div>';
        echo self::makeModal(
            'hardwaremodel-unassigned-modal',
            '<h4 class="modal-title">' . _('Create rule') . '</h4>',
            self::_ruleFields('hwm-new'),
            self::makeButton(
                'hardwaremodel-unassigned-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'hardwaremodel-unassigned-commit',
                _('Add rule'),
                'btn btn-primary float-end'
            ),
            '',
            'default'
        );
    }
    /**
     * Serves the hosts with an inventory and no model, inside the host scope.
     *
     * Each row names the manufacturer of the catalog the manufacturer string
     * resolves to, and the reason no rule gave the host a model, so Create
     * rule can pre-fill the form. The inventory endpoint stores the strings
     * HTML-escaped, so they are decoded here and the page escapes them once.
     *
     * @return void
     */
    public function getUnassignedList()
    {
        $this->_requireHostView();
        $scope = Authorization::scopedObjectWhere(
            'host',
            '`hosts`.`hostID`'
        );
        $catalog = HardwareModelAssignment::catalog();
        $names = [];
        foreach ($catalog['manufacturers'] as $id => $maker) {
            foreach (
                array_merge([$maker['name']], $maker['aliases']) as $name
            ) {
                $normal = HardwareModelMatcher::normalize((string)$name);
                if ('' !== $normal && !isset($names[$normal])) {
                    $names[$normal] = (int)$id;
                }
            }
        }
        $decode = static function ($value) {
            return html_entity_decode(
                (string)$value,
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
        };
        $data = [];
        foreach (
            self::_rows(
                'SELECT `hostID`, `hostName`, `hostHardwareModelManual`, '
                . 'MIN(`iSysman`) AS `iSysman`, '
                . 'MIN(`iSysproduct`) AS `iSysproduct`, '
                . 'MIN(`iSysversion`) AS `iSysversion`, '
                . 'MIN(`iMbproductname`) AS `iMbproductname` '
                . 'FROM `hosts` INNER JOIN `inventory` '
                . 'ON `inventory`.`iHostID` = `hosts`.`hostID` '
                // A host a person set to None is a choice, not a gap: only
                // automatic hosts with no model are listed.
                . 'WHERE `hostHardwareModelID` IS NULL '
                . 'AND `hostHardwareModelManual` = 0'
                . (null === $scope ? '' : ' AND (' . $scope . ')')
                . ' GROUP BY `hostID`, `hostName`, `hostHardwareModelManual` '
                . 'ORDER BY `hostName`'
            ) as $row
        ) {
            $fields = [
                'sysman' => $decode($row['iSysman']),
                'sysproduct' => $decode($row['iSysproduct']),
                'sysversion' => $decode($row['iSysversion']),
                'mbproductname' => $decode($row['iMbproductname'])
            ];
            $found = HardwareModelMatcher::match(
                $fields['sysman'],
                $fields,
                $catalog
            );
            $data[] = [
                'id' => (int)$row['hostID'],
                'name' => (string)$row['hostName'],
                'manufacturerID' => $names[
                    HardwareModelMatcher::normalize($fields['sysman'])
                ] ?? 0,
                'reason' => self::reasonLabel($found['reason'])
            ] + $fields;
        }
        $this->_sendList($data);
    }
    /**
     * Dispatch anchor for sub=applyrules. A GET never does the work.
     *
     * @return void
     */
    public function applyrules()
    {
        self::methodNotAllowed();
    }
    /**
     * Runs the rules now over every automatic host in the caller's scope.
     *
     * The route gate holds hardwaremodel.edit. The handler also needs
     * host.edit, because it writes the model of hosts, and answers 403
     * without it. A host a person chose a model for is never changed. A
     * failure answers with a message, never a blank 500.
     *
     * @return void
     */
    public function applyrulesPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (!self::canApply()) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                (string)json_encode(
                    [
                        'error' => _(
                            'Apply rules now needs the permission to edit '
                            . 'hardware models and the permission to edit '
                            . 'hosts.'
                        ),
                        'title' => _('Apply Rules Fail')
                    ]
                )
            );
        }
        try {
            $counts = HardwareModelAssignment::applyAll(
                Authorization::scopedObjectIDs('host'),
                (string)User::sessionAuthSource()
            );
        } catch (\Throwable $e) {
            $this->_sendFail($e, _('Apply Rules Fail'));
        }
        $this->_sendDone(
            sprintf(
                _('%1$d changed, %2$d unchanged, %3$d with no match, %4$d ambiguous.'),
                $counts[HardwareModelAssignment::CHANGED],
                $counts[HardwareModelAssignment::UNCHANGED],
                $counts[HardwareModelAssignment::NOMATCH],
                $counts[HardwareModelAssignment::AMBIGUOUS]
            ),
            _('Apply Rules Success'),
            ['counts' => $counts]
        );
    }
}
