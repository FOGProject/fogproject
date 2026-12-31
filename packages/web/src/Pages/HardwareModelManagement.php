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
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Base\SmbiosIdentity;
use FOG\Exception\DuplicateKey;
use FOG\Items\Bundle;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareModel;
use FOG\Items\HardwareModelBundleAssociation;
use FOG\Items\HardwareModelImageAssociation;
use FOG\Items\HardwareModelRule;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\User;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Router\RouteQuery;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareCompliance;
use FOG\Util\HardwareCatalogJson;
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
            case HardwareModelMatcher::BLANK:
                return _('the inventory is blank');
        }
        return '';
    }
    /**
     * A select element from a value => label map.
     *
     * @param string $id       the id and the name, '' for neither
     * @param array  $options  value => label
     * @param string $selected the value to select
     * @param string $extra    more attributes, with a leading space
     *
     * @return string
     */
    private static function _select($id, array $options, $selected = '', $extra = '')
    {
        $names = '' === $id
            ? ''
            : ' id="' . \Initiator::e($id) . '" name="' . \Initiator::e($id) . '"';
        $html = '<select class="form-control"' . $names . $extra . '>';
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
            HardwareCatalogJson::rows(
                'SELECT `hwfID`, `hwfName` FROM `hardwareManufacturers` '
                . 'ORDER BY `hwfName`'
            ) as $row
        ) {
            $out[(int)$row['hwfID']] = (string)$row['hwfName'];
        }
        return $out;
    }
    /**
     * One line of the rule form: the source, the mode and the pattern of a
     * condition, and the button that removes it.
     *
     * It is a template that the script copies for each condition, so the parts
     * have data- attributes and no id. The script hides AND on the first line.
     *
     * @return string
     */
    private static function _conditionLine()
    {
        $words = HardwareModelRule::words();
        return '<div data-condition class="mb-2">'
            . '<div data-and class="fw-bold mb-1">'
            . \Initiator::e(_('AND')) . '</div>'
            . '<div class="input-group">'
            . self::_select('', $words['source'], '', ' data-field="source" aria-label="'
                . \Initiator::e(_('Source')) . '"')
            . self::_select('', $words['mode'], '', ' data-field="mode" aria-label="'
                . \Initiator::e(_('Mode')) . '"')
            . '<input type="text" class="form-control" data-field="pattern"'
            . ' aria-label="' . \Initiator::e(_('Pattern')) . '" maxlength="'
            . HardwareModelMatcher::MAX_LENGTH . '" spellcheck="false">'
            . '<button type="button" class="btn btn-secondary" data-remove'
            . ' title="' . \Initiator::e(_('Remove condition')) . '"'
            . ' aria-label="' . \Initiator::e(_('Remove condition')) . '">'
            . '<i class="fas fa-xmark" aria-hidden="true"></i></button>'
            . '</div>'
            . '<p class="form-text text-warning-emphasis d-none" data-placeholder>'
            . \Initiator::e(
                _(
                    'Firmware has this value when nobody set the field, so many '
                    . 'machines can have it.'
                )
            )
            . '</p>'
            . '</div>';
    }
    /**
     * The rule form: the manufacturer and the conditions (#3828).
     *
     * Shared by the Rules tab and the Create rule dialog of the unassigned
     * page, so the two cannot drift apart. The ids carry a prefix so both
     * can live in one document. $.registerRuleConditions() (fog.common.js)
     * draws the lines of the conditions.
     *
     * @param string $prefix  the id prefix
     * @param string $modelID the model, for the dialog's own select
     *
     * @return string
     */
    private static function _ruleFields($prefix, $modelID = '')
    {
        $labelClass = 'col-sm-3 col-form-label';
        // Any manufacturer is a choice of its own, never the default.
        $makers = [
            '' => '- ' . _('Please select an option') . ' -',
            0 => _('Any manufacturer')
        ] + self::_manufacturerOptions();
        $fields = [];
        if ('' === $modelID) {
            $models = [
                '' => '- ' . _('Please select an option') . ' -'
            ];
            foreach (
                HardwareCatalogJson::rows(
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
        // For the script: how many lines there can be, and the firmware values
        // to warn about, in the form the matcher compares.
        $fields['<span class="' . $labelClass . '" id="' . \Initiator::e($prefix)
            . '-conditions-label">' . \Initiator::e(_('Conditions')) . '</span>'
        ] = '<div id="' . \Initiator::e($prefix) . '-conditions" role="group"'
            . ' aria-labelledby="' . \Initiator::e($prefix) . '-conditions-label"'
            . self::dataAttributes([
                'max' => (string)HardwareModelMatcher::MAX_CONDITIONS,
                'placeholders' => (string)json_encode(
                    array_map(
                        [HardwareModelMatcher::class, 'normalize'],
                        SmbiosIdentity::PLACEHOLDERS
                    )
                )
            ]) . '></div>'
            . '<template id="' . \Initiator::e($prefix) . '-condition">'
            . self::_conditionLine() . '</template>'
            . self::makeButton(
                $prefix . '-condition-add',
                _('Add condition (AND)'),
                'btn btn-secondary'
            )
            . '<p class="form-text">'
            . \Initiator::e(
                _(
                    'The rule matches when all of its conditions match. A '
                    . 'pattern is plain text, with no wildcard character. Letter '
                    . 'case and extra spaces do not matter. A mode other than '
                    . 'Equals needs at least 4 characters. A rule can have at '
                    . 'most 5 conditions.'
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
        $data = [
            'by-rule' => _('Rules'),
            'by-person' => _('A person'),
            'any-os' => _('Any'),
            'yes' => _('Yes'),
            'no' => _('No'),
            // What the Delete selected confirm button names: "hardware
            // models". The node name reads badly there.
            'noun' => _('hardware model'),
            'confirm-apply' => _('Run the rules now over every host that is set to Automatic?'),
            'pick-model' => _('Choose a hardware model first.'),
            'pick-maker' => _('Choose a manufacturer first.'),
            'edit-title' => _('Edit rule'),
            'edit-commit' => _('Update rule'),
            'apply-failed' => _(
                'The rule is saved, but applying the rules failed. Hosts '
                . 'can keep an old model until the rules run again.'
            )
        ];
        return self::dataAttributes($data);
    }
    /**
     * The box in the rule dialog of the Rules tab that runs the rules after
     * the save, or '' for a user who may not run them.
     *
     * @return string
     */
    private static function _applyField()
    {
        if (!self::canApply()) {
            return '';
        }
        return self::formFields([
            self::makeLabel(
                'col-sm-3 col-form-label',
                'hwm-rule-apply',
                _('Apply the rules to existing hosts now')
            ) => self::makeInput(
                '',
                'hwm-rule-apply',
                '',
                'checkbox',
                'hwm-rule-apply'
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'Runs all rules, not only this one, on every host '
                        . 'that is set to Automatic. A host keeps a model '
                        . 'that a person chose.'
                    )
                )
                . '</p>'
        ]);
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
            // Amber: it can change the model of many hosts.
            'btn btn-warning float-start'
        );
    }
    /**
     * The confirm modal of a Remove selected button on an edit tab.
     *
     * Its own modal: the shared #deleteModal of a list page is not on the
     * edit page, and the General tab's Delete uses its own. The page script
     * points $.deleteSelected or $.confirmDelete at this one.
     *
     * @param string $prefix the id prefix, e.g. hardwaremodel-rule
     * @param string $note   the sentence that says what the removal does
     *
     * @return string
     */
    private static function _removeModal($prefix, $note)
    {
        return self::makeModal(
            $prefix . '-delete-modal',
            _('Confirm delete'),
            '<p>' . \Initiator::e($note) . '</p>',
            self::makeButton(
                $prefix . '-delete-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                $prefix . '-delete-confirm',
                _('Delete {0} selected'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'danger'
        );
    }
    /**
     * The modal that an Add button on an edit tab opens.
     *
     * @param string $prefix the id prefix, e.g. hardwaremodel-rule
     * @param string $title  the modal title
     * @param string $body   the form fields
     * @param string $commit the label of the commit button
     * @param string $size   the size class of the dialog
     * @param string $props  more attributes of the commit button
     *
     * @return string
     */
    private static function _addModal($prefix, $title, $body, $commit, $size = '', $props = '')
    {
        return self::makeModal(
            $prefix . '-modal',
            '<h4 class="modal-title">' . \Initiator::e($title) . '</h4>',
            $body,
            self::makeButton(
                $prefix . '-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                $prefix . '-commit',
                $commit,
                'btn btn-primary float-end',
                $props
            ),
            '',
            'primary',
            $size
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
     * The hosts this page counts and lists: inside the host scope of the
     * caller, and no temporary firmware host (#3146), which is in no list.
     *
     * @return string|null a WHERE fragment on `hosts`.`hostID`, or null
     */
    private static function _hostScope(): ?string
    {
        return RouteQuery::_andWhere(
            Authorization::scopedObjectWhere('host', '`hosts`.`hostID`'),
            Host::regularHostWhere('`hosts`.`hostID`')
        );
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
        $scope = self::_hostScope();
        foreach (
            HardwareCatalogJson::rows(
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
            HardwareCatalogJson::rows(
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
            HardwareCatalogJson::rows(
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
        $this->jsonSend(...HardwareCatalogJson::listing($data));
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
     * The fields of a model, for create and the General tab.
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
                . '</p>',
            self::makeLabel(
                $labelClass,
                'shutdown',
                _('Shut down after deploy')
            ) => self::makeInput(
                'hardwaremodelshutdown-input',
                'shutdown',
                '',
                'checkbox',
                'shutdown',
                '',
                false,
                false,
                -1,
                -1,
                (!$isNew && $this->obj->get('shutdown') ? 'checked' : '')
                . self::fogFieldIf(!$isNew, 'shutdown')
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'Applies to Deploy by Hardware Model on the boot menu '
                        . 'only, not to the tasks of registered hosts.'
                    )
                )
                . '</p>',
            self::makeLabel(
                $labelClass,
                'ipxeDriver',
                _('Use the network driver of iPXE')
            ) => self::makeInput(
                'hardwaremodelipxedriver-input',
                'ipxeDriver',
                '',
                'checkbox',
                'ipxeDriver',
                '',
                false,
                false,
                -1,
                -1,
                (!$isNew && $this->obj->get('ipxeDriver') ? 'checked' : '')
                . self::fogFieldIf(!$isNew, 'ipxeDriver')
            )
                . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'Turn this on when the screen stays black after '
                        . 'init.xz at a network boot. The boot menu then loads '
                        . 'ipxe.efi before it goes on. UEFI computers only. It '
                        . 'applies to registered and unregistered computers of '
                        . 'this model.'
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
                    )
                    // An unchecked box posts nothing (#3584).
                    ->set('shutdown', (int)(null !== filter_input(INPUT_POST, 'shutdown')))
                    ->set('ipxeDriver', (int)(null !== filter_input(INPUT_POST, 'ipxeDriver')));
                // A create with a policy is a change from '', so it needs
                // firmware.approve (the page copy of
                // RouteEntityWrite::_assertFirmwarePolicyOf). A disabled select posts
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
        $this->_firmwareMinimums();
    }
    /**
     * The firmware devices that computers of the model reported, as far as
     * the caller may see them: that needs host.view and the host scope, as on
     * the Hosts tab.
     *
     * @return array the rows of FirmwareCompliance::knownDevices()
     */
    private function _minimumDevices(): array
    {
        return self::canSeeHosts()
            ? FirmwareCompliance::knownDevices((int)$this->obj->get('id'), self::_hostScope())
            : [];
    }
    /**
     * Displays the firmware minimums below the General form: the grid, and
     * the dialogs that add, edit and remove one.
     *
     * The script fills the grid from getMinimumList().
     *
     * @return void
     */
    private function _firmwareMinimums(): void
    {
        // FirmwareCompliance::setMinimum() refuses the rest.
        $mayChange = Authorization::can('hardwaremodel.edit')
            && Authorization::can('firmware.approve');
        $this->headerData = [
            _('Device'),
            _('Device GUID'),
            _('Minimum version'),
            _('Version format')
        ];
        $this->attributes = [[], [], [], []];
        echo '<div class="card card-primary card-outline mt-3" id="hardwaremodel-minimums"'
            . self::dataAttributes([
                'empty' => _('No firmware minimum is configured.'),
                'edit-title' => _('Edit firmware minimum'),
                'no-answer' => _('The server gave no answer.')
            ]) . '>';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Firmware minimums')) . '</h4></div>';
        echo '<div class="card-body">';
        $this->render(
            12,
            'hardwaremodel-minimums-table',
            !$mayChange ? '' : self::makeButton(
                'hardwaremodel-minimum-remove',
                _('Remove selected'),
                'btn btn-danger float-start',
                'type="button" disabled="disabled"'
            ) . self::makeButton(
                'hardwaremodel-minimum-edit',
                _('Edit selected'),
                'btn btn-secondary float-start',
                'type="button" disabled="disabled" data-hint="' . \Initiator::e(_('Select one row')) . '"'
            ) . self::makeButton(
                'hardwaremodel-minimum-add',
                _('Add firmware minimum'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            'display table table-bordered table-striped',
            false
        );
        echo '</div></div>';
        if ($mayChange) {
            echo $this->_minimumModal();
            echo self::_removeModal(
                'hardwaremodel-minimum',
                _('Remove the selected firmware minimums? Deployments to hosts of this model no longer check these devices.')
            );
        }
    }
    /**
     * The dialog that adds or edits a firmware minimum.
     *
     * Every field writes a row of another table, not a column of the model,
     * so each opts out of the edit declaration (#2748).
     *
     * @return string
     */
    private function _minimumModal(): string
    {
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [];
        $devices = $this->_minimumDevices();
        if ($devices) {
            $options = '<option value="">'
                . \Initiator::e(_('Choose a device that a computer of this model reported')) . '</option>';
            foreach ($devices as $device) {
                // The script picks the GUID: one that has a minimum comes
                // first, so a second save changes that minimum.
                $options .= '<option value="' . \Initiator::e($device['guids'][0]) . '"'
                    . self::dataAttributes([
                        'guids' => (string)json_encode($device['guids']),
                        'format' => $device['versionFormat']
                    ]) . '>'
                    . \Initiator::e(sprintf(
                        _('%s (newest installed version: %s)'),
                        $device['name'],
                        $device['version']
                    )) . '</option>';
            }
            $fields[self::makeLabel($labelClass, 'firmware-minimum-device', _('Device'))]
                = '<select class="form-select" id="firmware-minimum-device"' . self::fogNoField() . '>'
                . $options . '</select>';
        }
        $fields[self::makeLabel($labelClass, 'firmware-minimum-guid', _('Device GUID'))] = self::makeInput(
            'form-control',
            'firmwareMinimumGuid',
            '',
            'text',
            'firmware-minimum-guid',
            '',
            true,
            false,
            -1,
            36,
            self::fogNoField()
        );
        $fields[self::makeLabel($labelClass, 'firmware-minimum-version', _('Minimum version'))] = self::makeInput(
            'form-control',
            'firmwareMinimumVersion',
            '',
            'text',
            'firmware-minimum-version',
            '',
            false,
            false,
            -1,
            -1,
            self::fogNoField()
        );
        $formats = '<option value="">' . \Initiator::e(_('Choose the fwupd version format')) . '</option>';
        foreach (FirmwareCompliance::versionFormats() as $format) {
            $formats .= '<option value="' . \Initiator::e($format) . '">' . \Initiator::e($format) . '</option>';
        }
        $fields[self::makeLabel($labelClass, 'firmware-minimum-format', _('Version format'))]
            = '<select class="form-select" id="firmware-minimum-format" name="firmwareMinimumFormat"'
            . self::fogNoField() . '>' . $formats . '</select>';
        return self::_addModal(
            'hardwaremodel-minimum',
            _('Add firmware minimum'),
            self::makeFormTag(
                '',
                'hardwaremodel-minimum-form',
                self::makeTabUpdateURL('hardwaremodel-minimums', (int)$this->obj->get('id')),
                'post',
                'application/x-www-form-urlencoded',
                true
            ) . self::formFields($fields) . '</form>',
            _('Save firmware minimum'),
            '',
            // Outside the form, and still its submit button: Enter saves.
            'type="submit" form="hardwaremodel-minimum-form"'
        );
    }
    /**
     * Serves the firmware minimums of the model as one JSON list. The id of a
     * row is its device GUID.
     *
     * @return void
     */
    public function getMinimumList()
    {
        try {
            $minimums = FirmwareCompliance::minimums((int)$this->obj->get('id'));
        } catch (\RuntimeException $e) {
            // An empty list would say that the model has no minimum.
            header('Content-type: application/json');
            self::sendFail($e, _('Firmware minimums'));
        }
        $names = FirmwareCompliance::deviceNames($this->_minimumDevices());
        $data = [];
        foreach ($minimums as $minimum) {
            $data[] = [
                'id' => $minimum['guid'],
                'device' => (string)($names[$minimum['guid']] ?? ''),
                'guid' => $minimum['guid'],
                'version' => $minimum['version'],
                'versionFormat' => $minimum['versionFormat']
            ];
        }
        $this->jsonSend(...HardwareCatalogJson::listing($data));
    }
    /**
     * General tab post: the name, the description, the firmware policy, shut
     * down after deploy and the network driver of iPXE.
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
            )
            // An unchecked box posts nothing (#3584).
            ->set('shutdown', (int)(null !== filter_input(INPUT_POST, 'shutdown')))
            ->set('ipxeDriver', (int)(null !== filter_input(INPUT_POST, 'ipxeDriver')));
        $this->_applyFirmwarePolicy($this->obj);
    }
    /**
     * Sets the posted firmware policy on a model, or refuses (#2651).
     *
     * A policy decides which firmware a host flashes, so a CHANGED value
     * needs firmware.approve on top of hardwaremodel.edit. This mirrors
     * RouteEntityWrite::_assertFirmwarePolicyOf: a post of the stored value, and a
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
     * Displays the Rules tab: the grid, and the dialog that adds or edits a
     * rule.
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
            . \Initiator::e(self::_firstMatchText() . ' '
                . _(
                    'A rule applies to a host when the manufacturer string of '
                    . 'the host names the manufacturer of the rule, or the '
                    . 'rule is for Any manufacturer. The position counts the '
                    . 'rules of all models. A new rule goes to the end.'
                ))
            . ' <a href="../management/index.php?node=hardwaremodel&sub=ruleorder">'
            . \Initiator::e(_('Rule order'))
            . '</a></p>';
        $this->headerData = [
            _('Position'),
            _('Manufacturer'),
            _('Conditions')
        ];
        $this->attributes = [[], [], []];
        // Each button posts to its own sub: addrule needs create, editrule
        // needs edit and deleterule needs delete.
        $mayAdd = self::mayPost('hardwaremodel', 'addrule');
        $mayEdit = self::mayPost('hardwaremodel', 'editrule');
        $mayRemove = self::mayPost('hardwaremodel', 'deleterule');
        $buttons = '';
        if ($mayRemove) {
            $buttons .= self::makeButton(
                'hardwaremodel-rule-remove',
                _('Remove selected'),
                'btn btn-danger float-start'
            );
        }
        $buttons .= self::_applyButton();
        if ($mayEdit) {
            $buttons .= self::makeButton(
                'hardwaremodel-rule-edit',
                _('Edit selected'),
                'btn btn-secondary float-start'
            );
        }
        if ($mayAdd) {
            $buttons .= self::makeButton(
                'hardwaremodel-rule-add',
                _('Add rule'),
                'btn btn-primary float-end'
            );
        }
        $this->render(
            12,
            'hardwaremodel-rules-table',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        // Outside any form: the modals post through the page script. One
        // dialog adds and edits: the script sets the words of an edit.
        if ($mayAdd || $mayEdit) {
            echo self::_addModal(
                'hardwaremodel-rule',
                _('Add a rule'),
                self::_ruleFields('hwm-rule', (string)$this->obj->get('id'))
                . self::_applyField(),
                _('Add rule'),
                'modal-lg'
            );
        }
        if ($mayRemove) {
            echo self::_removeModal(
                'hardwaremodel-rule',
                _('Remove the selected rules? Hosts keep their model until the rules run again.')
            );
        }
        echo '</div>';
    }
    /**
     * How FOG uses the rules and their conditions, for the Rules tab and the
     * Rule order page.
     *
     * @return string
     */
    private static function _firstMatchText()
    {
        return _(
            'Any one rule is enough (OR). All conditions of a rule must match '
            . '(AND). FOG tries the rules from the top and stops at the first '
            . 'match.'
        );
    }
    /**
     * Every rule of every model, in the order FOG tries them.
     *
     * A rule whose manufacturer or model is gone matches no machine. It is in
     * the list too, because Save order needs the id of every rule.
     *
     * @return array each id, position, modelID, model, manufacturerID (null
     *               for any), manufacturer, and conditions and text
     *               (HardwareModelRule::shown())
     */
    private static function _allRules()
    {
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `hwrID`, `hwrModelID`, `hwmName`, `hwrManufacturerID`, '
                . '`hwfName`, `hwrSource`, `hwrMode`, `hwrPattern`, '
                . HardwareModelRule::CONDITIONS_COLUMN . ' '
                . 'FROM `hardwareModelRules` LEFT JOIN `hardwareManufacturers` '
                . 'ON `hwfID` = `hwrManufacturerID` LEFT JOIN `hardwareModels` '
                . 'ON `hwmID` = `hwrModelID` ORDER BY '
                . HardwareModelRule::LIST_ORDER
            ) as $i => $row
        ) {
            $any = null === $row['hwrManufacturerID'];
            $data[] = [
                'id' => (int)$row['hwrID'],
                'position' => $i + 1,
                'modelID' => (int)$row['hwrModelID'],
                'model' => (string)$row['hwmName'],
                'manufacturerID' => $any ? null : (int)$row['hwrManufacturerID'],
                'manufacturer' => $any
                    ? _('Any manufacturer')
                    : (string)$row['hwfName']
            ] + HardwareModelRule::shown($row);
        }
        return $data;
    }
    /**
     * Serves the rules of the model as one JSON list, each with its position
     * in the list of all rules.
     *
     * @return void
     */
    public function getRuleList()
    {
        $modelID = (int)$this->obj->get('id');
        $data = array_filter(
            self::_allRules(),
            static function ($rule) use ($modelID) {
                return $modelID === $rule['modelID']
                    && '' !== $rule['manufacturer'];
            }
        );
        $this->jsonSend(...HardwareCatalogJson::listing(array_values($data)));
    }
    /**
     * Presents every rule in the order FOG tries them (#3829).
     *
     * The script moves the rows and posts the whole list to
     * sub=saveruleorder. A user who may not save sees the list and no
     * control.
     *
     * @return void
     */
    public function ruleorder()
    {
        $this->title = _('Rule order');
        $rules = self::_allRules();
        $maySave = self::mayPost('hardwaremodel', 'saveruleorder');
        // Text for the script, so it is translated here.
        $texts = [
            'drag' => _('Drag to move'),
            'top' => _('To the top'),
            'up' => _('Up'),
            'down' => _('Down'),
            'bottom' => _('To the bottom'),
            /* translators: {0} is a position in a list, {1} the length of the list */
            'moved' => _('Position {0} of {1}'),
            'empty' => _('There are no rules.')
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e($this->title) . '</h4></div>';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(self::_firstMatchText() . ' '
                . _(
                    'Put a rule for a few machines above a general rule that '
                    . 'matches them too. A new order changes no host until the '
                    . 'inventory is read again or you press Apply rules now.'
                ))
            . '</p>';
        if ($maySave) {
            echo '<p>'
                . \Initiator::e(
                    _(
                        'Drag a row, or use its buttons, then press Save order. '
                        . 'Nothing changes before you save.'
                    )
                )
                . '</p>';
        }
        $heads = [
            _('Position'),
            _('Model'),
            _('Manufacturer'),
            _('Conditions')
        ];
        if ($maySave) {
            array_unshift($heads, _('Move'));
        }
        echo '<div class="table-responsive"><table id="hardwaremodel-order-table" '
            . 'class="table table-bordered table-striped" data-rows="'
            . \Initiator::e((string)json_encode($rules, JSON_INVALID_UTF8_SUBSTITUTE))
            . '" data-texts="'
            . \Initiator::e((string)json_encode($texts, JSON_INVALID_UTF8_SUBSTITUTE))
            . '"><thead><tr>';
        foreach ($heads as $head) {
            echo '<th>' . \Initiator::e($head) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table></div>';
        echo '</div>';
        if ($maySave) {
            echo '<div class="card-footer">';
            // Tells a screen reader where a button moved the row to.
            echo '<div id="hardwaremodel-order-status" '
                . 'class="visually-hidden" role="status"></div>';
            echo self::makeButton(
                'hardwaremodel-order-save',
                _('Save order'),
                'btn btn-primary float-end'
            );
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * Dispatch anchor for sub=saveruleorder. A GET never does the work.
     *
     * @return void
     */
    public function saveruleorder()
    {
        self::methodNotAllowed();
    }
    /**
     * Saves the order of all rules.
     *
     * `ids` is one field with the id of every rule, first to last, separated
     * by commas. A field for each id would lose the ids past max_input_vars.
     * HardwareModelRule::saveOrder() answers 409 when the ids are not the
     * rules that exist now, and 403 for an order the caller may not make.
     *
     * @return void
     */
    public function saveruleorderPost()
    {
        self::checkAuthAndCSRF();
        try {
            $posted = (string)filter_input(INPUT_POST, 'ids');
            HardwareModelRule::saveOrder('' === $posted ? [] : explode(',', $posted));
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure($e, _('Rule Order Fail'))
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Rule order saved! Hosts keep their model until the rules run again.'),
                _('Rule Order Success')
            )
        );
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
        $this->headerData = [_('Bundle'), _('Image OS')];
        $this->attributes = [[], []];
        // Both buttons show only to a caller who may change a grant.
        // Grant is emitted first: it lands rightmost, and the destructive
        // button sits on the left.
        $buttons = '';
        if ($canChange) {
            $buttons = self::makeButton(
                'hardwaremodel-bundle-add',
                _('Grant bundle'),
                'btn btn-primary float-end'
            );
            $buttons .= self::makeButton(
                'hardwaremodel-bundle-remove',
                _('Remove selected'),
                'btn btn-danger float-start'
            );
        }
        $this->render(
            12,
            'hardwaremodel-bundles-table',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        if ($canChange) {
            $bundles = [
                '' => '- ' . _('Please select an option') . ' -'
            ];
            foreach (
                HardwareCatalogJson::rows(
                    'SELECT `bID`, `bName` FROM `bundles` ORDER BY `bName`'
                ) as $row
            ) {
                $bundles[(int)$row['bID']] = (string)$row['bName'];
            }
            $systems = ['' => _('Any')];
            foreach (
                HardwareCatalogJson::rows(
                    'SELECT `osID`, `osName` FROM `os` ORDER BY `osName`'
                ) as $row
            ) {
                $systems[(int)$row['osID']] = (string)$row['osName'];
            }
            $labelClass = 'col-sm-3 col-form-label';
            // Outside any form: the modals post through the page script.
            echo self::_addModal(
                'hardwaremodel-bundle',
                _('Grant a bundle'),
                self::formFields(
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
                ),
                _('Grant bundle')
            );
            echo self::_removeModal(
                'hardwaremodel-bundle',
                _('Remove the selected bundle grants? Hosts of this model lose the bundles.')
            );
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
            HardwareCatalogJson::rows(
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
        $this->jsonSend(...HardwareCatalogJson::listing($data));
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
                    HardwareCatalogJson::rows(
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
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Bundle Grant Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Bundle granted!'),
                _('Hardware Model Bundle Grant Success'),
                [],
                HTTPResponseCodes::HTTP_CREATED
            )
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
     * The posted ids of rows of this model, as the filter to delete them.
     *
     * $.deleteSelected posts the selected row ids as remitems[]. The filter
     * names the model as well as the ids, so the id of a row of another
     * model removes nothing.
     *
     * @param string $class   the Route class of the rows
     * @param string $missing the 404 sentence for ids that match no row
     * @param bool   $whole   refuse an id that is not a whole number (400)
     *
     * @throws \InvalidArgumentException 404 when no id names a row here
     *
     * @return array the filter for Route::deletemass()
     */
    private function _ownedRows($class, $missing, $whole = false)
    {
        if (!$this->obj->isValid()) {
            throw new \InvalidArgumentException(
                _('The hardware model does not exist.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        $posted = filter_input_array(
            INPUT_POST,
            ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        $raw = (array)($posted['remitems'] ?? []);
        if ($whole) {
            HardwareModelBundleAssociation::assertWholeIds($raw);
        }
        $where = [
            'id' => HardwareModelMatcher::positiveIDs($raw),
            'modelID' => (int)$this->obj->get('id')
        ];
        if (!count($where['id']) || !count(Route::getIds($class, $where))) {
            throw new \InvalidArgumentException(
                $missing,
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        return $where;
    }
    /**
     * Removes the selected bundle grants of this model. The caller must be
     * allowed to change a grant.
     *
     * @return void
     */
    public function deletebundlePost()
    {
        self::checkAuthAndCSRF();
        try {
            HardwareModelBundleAssociation::assertChangeable();
            Route::deletemass(
                'hardwaremodelbundleassociation',
                $this->_ownedRows(
                    'hardwaremodelbundleassociation',
                    _('The bundle grant does not exist.'),
                    true
                )
            );
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Bundle Grant Delete Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Selected bundle grants removed!'),
                _('Hardware Model Bundle Grant Delete Success')
            )
        );
    }
    /**
     * Displays the Images tab: the images of the model, and the form that
     * adds one (#3584).
     *
     * The boot menu deploys these images, with no login, to any unregistered
     * or pending machine that reports the model. The form and the Remove
     * button show only to a caller who may change them
     * (HardwareModelImageAssociation::canChange()).
     *
     * @return void
     */
    public function hardwaremodelImages()
    {
        $canChange = HardwareModelImageAssociation::canChange();
        echo '<div id="hardwaremodel-images" data-model="'
            . (int)$this->obj->get('id') . '" data-can-change="'
            . ($canChange ? '1' : '0') . '"'
            . self::_scriptTexts() . '>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">'
            . _('Images') . '</h4></div>';
        echo '<div class="card-body">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'These images deploy with no login to any unregistered '
                    . 'machine that reports this model.'
                )
            )
            . '</p>';
        $this->headerData = [_('Image'), _('Enabled')];
        $this->attributes = [[], []];
        // Add is emitted first: it lands rightmost, and the destructive
        // button sits on the left.
        $buttons = '';
        if ($canChange) {
            $buttons = self::makeButton(
                'hardwaremodel-image-add',
                _('Add image'),
                'btn btn-primary float-end'
            );
            $buttons .= self::makeButton(
                'hardwaremodel-image-remove',
                _('Remove selected'),
                'btn btn-danger float-start'
            );
        }
        $this->render(
            12,
            'hardwaremodel-images-table',
            $buttons,
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        if ($canChange) {
            $images = [
                '' => '- ' . _('Please select an option') . ' -'
            ];
            foreach (
                HardwareCatalogJson::rows(
                    'SELECT `imageID`, `imageName` FROM `images` '
                    . 'ORDER BY `imageName`'
                ) as $row
            ) {
                $images[(int)$row['imageID']] = (string)$row['imageName'];
            }
            // Outside any form: the modals post through the page script.
            echo self::_addModal(
                'hardwaremodel-image',
                _('Add an image'),
                self::formFields(
                    [
                        self::makeLabel(
                            'col-sm-3 col-form-label',
                            'hwm-image-image',
                            _('Image')
                        ) => self::_select('hwm-image-image', $images)
                    ]
                ),
                _('Add image')
            );
            echo self::_removeModal(
                'hardwaremodel-image',
                _('Remove the selected images from this model? The boot menu no longer deploys them to it.')
            );
        }
        echo '</div>';
    }
    /**
     * Answers 403 to the image list for a caller without image.view.
     *
     * @return void
     */
    private function _requireImageView()
    {
        // refuses() records the inline DENIED row (#2559).
        if (!Authorization::refuses('image.view')) {
            return;
        }
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_FORBIDDEN,
            (string)json_encode(
                [
                    'error' => _(
                        'Listing images needs the permission to view images.'
                    ),
                    'title' => _('Images Fail')
                ]
            )
        );
    }
    /**
     * Serves the images of the model as one JSON list.
     *
     * @return void
     */
    public function getImageList()
    {
        $this->_requireImageView();
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `hmiaID`, `hmiaImageID`, `imageName`, `imageEnabled` '
                . 'FROM `hardwareModelImageAssoc` '
                . 'INNER JOIN `images` ON `imageID` = `hmiaImageID` '
                . 'WHERE `hmiaModelID` = ? ORDER BY `imageName`',
                [(int)$this->obj->get('id')]
            ) as $row
        ) {
            $data[] = [
                'id' => (int)$row['hmiaID'],
                'imageID' => (int)$row['hmiaImageID'],
                'image' => (string)$row['imageName'],
                'enabled' => (int)$row['imageEnabled']
            ];
        }
        $this->jsonSend(...HardwareCatalogJson::listing($data));
    }
    /**
     * Dispatch anchor for sub=addimage. A GET never does the work.
     *
     * @return void
     */
    public function addimage()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds an image to a model.
     *
     * The caller must be allowed to change the images
     * (HardwareModelImageAssociation::assertChangeable()). The model and the
     * image must exist (404). An id that is not a whole number is a 400. An
     * image the model already has gives a 409.
     *
     * @return void
     */
    public function addimagePost()
    {
        self::checkAuthAndCSRF();
        try {
            HardwareModelImageAssociation::assertChangeable();
            $raw = [
                'modelID' => filter_input(INPUT_POST, 'modelID'),
                'imageID' => filter_input(INPUT_POST, 'imageID')
            ];
            HardwareModelImageAssociation::assertWholeIds(array_values($raw));
            $model = new HardwareModel((int)$raw['modelID']);
            if (!$model->isValid()) {
                throw new \InvalidArgumentException(
                    _('The hardware model does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $image = new Image((int)$raw['imageID']);
            if (!$image->isValid()) {
                throw new \InvalidArgumentException(
                    _('The image does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $row = (new HardwareModelImageAssociation())
                ->plainInsert()
                ->set('modelID', (int)$model->get('id'))
                ->set('imageID', (int)$image->get('id'));
            try {
                $saved = $row->save();
            } catch (DuplicateKey $e) {
                // Say it in words: DuplicateKey::sentence() names columns.
                throw new \InvalidArgumentException(
                    _('This model already has this image.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$saved) {
                throw new \Exception(_('Add image failed!'));
            }
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Image Add Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Image added!'),
                _('Hardware Model Image Add Success'),
                [],
                HTTPResponseCodes::HTTP_CREATED
            )
        );
    }
    /**
     * Dispatch anchor for sub=deleteimage. A GET never does the work.
     *
     * @return void
     */
    public function deleteimage()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes the selected images from this model. The caller must be
     * allowed to change them.
     *
     * @return void
     */
    public function deleteimagePost()
    {
        self::checkAuthAndCSRF();
        try {
            HardwareModelImageAssociation::assertChangeable();
            Route::deletemass(
                'hardwaremodelimageassociation',
                $this->_ownedRows(
                    'hardwaremodelimageassociation',
                    _('The model does not have this image.'),
                    true
                )
            );
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Image Remove Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Selected images removed!'),
                _('Hardware Model Image Remove Success')
            )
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
        $scope = self::_hostScope();
        $data = [];
        foreach (
            HardwareCatalogJson::rows(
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
        $this->jsonSend(...HardwareCatalogJson::listing($data));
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
            ],
            [
                'name' => _('BIOS Profiles'),
                'id' => 'hardwaremodel-bios-profiles-tab',
                'generator' => function () {
                    $this->_biosProfiles();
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
        // The Images tab (#3584) lists images, so it needs image.view.
        if (Authorization::can('image.view')) {
            $tabData[] = [
                'name' => _('Images'),
                'id' => 'hardwaremodel-images-tab',
                'generator' => function () {
                    $this->hardwaremodelImages();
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

    /** Render the model-local editor. Device-supplied values are data only. */
    private function _biosProfiles(): void
    {
        $id = (int)$this->obj->get('id');
        $catalog = \FOG\Util\BiosProfileCatalog::class;
        $cursor = (string)filter_input(INPUT_GET, 'biosObservationCursor');
        try {
            $data = $catalog::editor($id, 24, $cursor);
        } catch (\Throwable $e) {
            self::logFault('BIOS profile catalog: ' . $e->getMessage());
            self::displayAlert(_('BIOS Profiles'), _('The BIOS profile catalog could not be loaded.'), 'warning');
            return;
        }
        $labels = [
            'new' => _('New profile'), 'snapshot' => _('Choose an observation'),
            'unmanaged' => _('Not managed'), 'required' => _('Required'), 'optional' => _('Optional'),
            'unknown' => _('Unknown'), 'read-only' => _('Read-only'),
            'reported-writable' => _('Driver reports write access'), 'unsupported' => _('Unsupported'),
            'incompatible' => _('Choose an observation with compatible settings for this model variant and provider.'),
            'rename' => _('Rename BIOS profile'),
            'archive' => _('Delete this profile? Tasks retain their pinned revision.'),
        ];
        $mayEdit = Authorization::can($catalog::EDIT)
            && Authorization::scopedObjectIDs('host') === null && !\FOG\Service\NodeWrites::active();
        echo '<div id="hardwaremodel-bios-profiles" class="card" data-editor="'
            . base64_encode(json_encode($data + ['labels' => $labels], JSON_THROW_ON_ERROR)) . '">';
        $rows = '';
        foreach ($data['profiles'] as $profile) {
            $rows .= '<tr><td><button type="button" class="btn btn-link bios-profile-open" data-profile="'
                . (int)$profile['id'] . '">' . \Initiator::e($profile['name']) . '</button></td><td>'
                . (int)$profile['revision'] . '</td><td>' . ($profile['default'] ? \Initiator::e(_('Default')) : '')
                . '</td></tr>';
        }
        echo '<div class="card-body">';
        if ($mayEdit) {
            echo self::actionBox(
                '<button type="button" class="btn btn-primary" id="bios-profile-new">' . \Initiator::e(_('New profile')) . '</button> '
                . '<button type="button" class="btn btn-outline-secondary" id="bios-profile-rename" disabled>'
                . \Initiator::e(_('Rename')) . '</button> '
                . '<button type="button" class="btn btn-outline-danger" id="bios-profile-delete" disabled>'
                . \Initiator::e(_('Delete')) . '</button>'
            );
        }
        echo self::listTable('bios-profile-list', [_('Profile'), _('Revision'), _('Default')], $rows);
        echo '</div>';
        echo self::makeFormTag(
            '',
            'hardwaremodel-bios-form',
            '?node=hardwaremodel&sub=biosprofiles&id=' . $id,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card-body"><div class="row g-3">';
        echo '<div class="col-md-6"><label class="form-label" for="bios-profile-observation">'
            . \Initiator::e(_('Capability observation')) . '</label><select class="form-select" id="bios-profile-observation"></select></div>';
        echo '<div class="col-md-6">';
        foreach (['prevCursor' => _('Previous observations'), 'nextCursor' => _('Next observations')] as $key => $label) {
            if ($data['observationPage'][$key] !== null) {
                $url = self::makeTabUpdateURL('hardwaremodel-bios-profiles', $id) . '&biosObservationCursor='
                    . rawurlencode($data['observationPage'][$key]) . '#hardwaremodel-bios-profiles-tab';
                echo '<a class="btn btn-outline-secondary me-2" href="' . \Initiator::e($url) . '">'
                    . \Initiator::e($label) . '</a>';
            }
        }
        echo '</div>';
        echo '<div class="col-md-6"><label class="form-label" for="bios-profile-name">'
            . \Initiator::e(_('Profile name')) . '</label><input class="form-control" id="bios-profile-name" maxlength="128" required'
            . ($mayEdit ? '' : ' readonly') . '></div>';
        echo '<div class="col-md-6"><div class="form-check pt-4"><input class="form-check-input" '
            . 'type="checkbox" id="bios-profile-default"' . ($mayEdit ? '' : ' disabled') . '>'
            . '<label class="form-check-label" for="bios-profile-default">' . \Initiator::e(_('Model default'))
            . '</label></div></div></div>';
        if (!$data['observations']) {
            echo '<p class="mt-3">' . \Initiator::e(_('Run a BIOS Profile Read and Compare task on a host of this model to collect capabilities.')) . '</p>';
        }
        echo '<p class="mt-3" id="bios-profile-status" role="status"></p><div id="bios-profile-settings"></div>'
            . '<input type="hidden" name="biosProfile" id="bios-profile-body">'
            . '<input type="hidden" name="profileID" id="bios-profile-id">'
            . '<input type="hidden" name="action" id="bios-profile-action"></div>';
        if ($mayEdit) {
            echo '<div class="card-footer clearfix"><button type="submit" class="btn btn-primary float-end" '
                . 'id="bios-profile-save" disabled>' . \Initiator::e(_('Save revision')) . '</button></div>';
        }
        echo '</form></div>';
    }

    public function biosprofiles()
    {
        self::methodNotAllowed();
    }

    public function biosprofilesPost()
    {
        self::checkAuthAndCSRF();
        try {
            $modelID = (int)$this->obj->get('id');
            $rawID = filter_input(INPUT_POST, 'profileID');
            $profileID = $rawID === '' || $rawID === null ? null
                : filter_var($rawID, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $action = filter_input(INPUT_POST, 'action');
            $payload = (string)filter_input(INPUT_POST, 'biosProfile');
            $body = strlen($payload) <= 262144 ? json_decode($payload, false, 16) : null;
            if (!$modelID || $profileID === false || !$body instanceof \stdClass) {
                throw new \InvalidArgumentException(_('Enter a valid BIOS profile revision.'), 400);
            }
            if ($action === 'save') {
                \FOG\Router\RouteBiosProfiles::saveBody($modelID, $body, $profileID);
            } elseif ($profileID !== null && ($action === 'delete' || ($action === 'rename' && is_string($body->name ?? null)))) {
                \FOG\Util\BiosProfileCatalog::change($modelID, $profileID, $action === 'delete' ? null : $body->name);
            } else {
                throw new \InvalidArgumentException(_('Choose a BIOS profile action.'), 400);
            }
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && in_array($e->getCode(), [404, 409], true)) {
                $e = new \InvalidArgumentException($e->getMessage(), $e->getCode(), $e);
            }
            $this->jsonSend(...HardwareCatalogJson::failure($e, _('BIOS Profile Update Failed')));
        }
        $this->jsonSend(...HardwareCatalogJson::done(_('BIOS profile updated.'), _('BIOS Profile Updated')));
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
                    case 'hardwaremodel-minimums':
                        FirmwareCompliance::setMinimum(
                            (int)$this->obj->get('id'),
                            trim((string)filter_input(INPUT_POST, 'firmwareMinimumGuid')),
                            '1' === filter_input(INPUT_POST, 'firmwareMinimumRemove')
                                ? null : (string)filter_input(INPUT_POST, 'firmwareMinimumVersion'),
                            (string)filter_input(INPUT_POST, 'firmwareMinimumFormat')
                        );
                        return;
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
     * The manufacturer a rule form posted.
     *
     * @throws \InvalidArgumentException 400 when it is empty, 404 when it
     *                                   does not exist
     *
     * @return int the manufacturer id, 0 for any manufacturer
     */
    private static function _postedManufacturerID()
    {
        $posted = trim((string)filter_input(INPUT_POST, 'manufacturerID'));
        if ('' === $posted) {
            throw new \InvalidArgumentException(
                _('Choose a manufacturer first.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ('0' === $posted) {
            return 0;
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
        return (int)$maker->get('id');
    }
    /**
     * Puts the posted conditions in a rule.
     *
     * `source`, `mode` and `pattern` are the first one, and `conditions` has
     * the others as JSON text. A post without `conditions` leaves those as
     * they are.
     *
     * @param HardwareModelRule $rule the rule
     *
     * @return void
     */
    private static function _setPostedConditions(HardwareModelRule $rule)
    {
        foreach (['source', 'mode', 'pattern'] as $field) {
            $rule->set($field, (string)filter_input(INPUT_POST, $field));
        }
        $others = filter_input(INPUT_POST, 'conditions');
        if (null !== $others) {
            // false is no list, so save() refuses text that is no JSON. A
            // field sent as an array is false already.
            $rule->set('conditions', json_decode((string)$others, true) ?? false);
        }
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
     * The model and the manufacturer must exist. A manufacturer of 0 is any
     * manufacturer, and an empty one is refused with a 400. The rule refuses
     * its conditions with a 400 (HardwareModelRule::save()), and a rule that
     * exists with a 409.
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
            $makerID = self::_postedManufacturerID();
            HardwareModelRule::assertWritable($model->get('id'), $makerID);
            $rule = (new HardwareModelRule())
                ->plainInsert()
                ->set('modelID', (int)$model->get('id'))
                ->set('manufacturerID', $makerID);
            self::_setPostedConditions($rule);
            if (!$rule->save()) {
                throw new \Exception(_('Add rule failed!'));
            }
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Rule Create Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Rule added!'),
                _('Hardware Model Rule Create Success'),
                [],
                HTTPResponseCodes::HTTP_CREATED
            )
        );
    }
    /**
     * Dispatch anchor for sub=editrule. A GET never does the work.
     *
     * @return void
     */
    public function editrule()
    {
        self::methodNotAllowed();
    }
    /**
     * Changes one rule of this model. The model of the rule stays.
     *
     * A rule that does not exist or belongs to another model is a 404. The
     * refusals of addrulePost() apply. The hosts keep their model until the
     * rules run again, and the message says so, unless the page runs them
     * after this save (apply=1).
     *
     * @return void
     */
    public function editrulePost()
    {
        self::checkAuthAndCSRF();
        try {
            $modelID = (int)$this->obj->get('id');
            $rule = new HardwareModelRule(
                (int)filter_input(INPUT_POST, 'ruleID', FILTER_VALIDATE_INT)
            );
            if (!$this->obj->isValid()
                || !$rule->isValid()
                || $modelID !== (int)$rule->get('modelID')
            ) {
                throw new \InvalidArgumentException(
                    _('The rule does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $makerID = self::_postedManufacturerID();
            HardwareModelRule::assertWritable($modelID, $makerID);
            $rule->set('manufacturerID', $makerID);
            self::_setPostedConditions($rule);
            if (!$rule->save()) {
                throw new \Exception(_('Update rule failed!'));
            }
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Rule Update Fail')
                )
            );
        }
        $applies = self::canApply()
            && '1' === (string)filter_input(INPUT_POST, 'apply');
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                $applies
                    ? _('Rule updated!')
                    : _('Rule updated! Hosts keep their model until the rules run again.'),
                _('Hardware Model Rule Update Success')
            )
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
     * Removes the selected rules of this model. The hosts keep their model
     * until the rules run again.
     *
     * @return void
     */
    public function deleterulePost()
    {
        self::checkAuthAndCSRF();
        try {
            Route::deletemass(
                'hardwaremodelrule',
                $this->_ownedRows(
                    'hardwaremodelrule',
                    _('The rule does not exist.')
                )
            );
        } catch (\Throwable $e) {
            $this->jsonSend(
                ...HardwareCatalogJson::failure(
                    $e,
                    _('Hardware Model Rule Delete Fail')
                )
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                _('Selected rules removed!'),
                _('Hardware Model Rule Delete Success')
            )
        );
    }
    /**
     * The old Manufacturers page, kept so a bookmark still lands.
     *
     * The page is the list of the hardwaremanufacturer node now. The sidebar
     * links there directly (FOGPage::MENU_SUB_NODE).
     *
     * @return void
     */
    public function manufacturers()
    {
        self::redirect(
            '../management/index.php?node=hardwaremanufacturer&sub=list'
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
                    'These hosts have an inventory and no model. Select a host '
                    . 'and press Create rule from selected to open a rule '
                    . 'with the strings of the host filled in. Select '
                    . 'hosts and press Assign model to selected to give '
                    . 'them a model by hand.'
                )
            )
            . '</p>';
        $this->headerData = [
            _('Host'),
            _('Manufacturer string'),
            _('System product'),
            _('System version'),
            _('Board product name'),
            _('Why no model')
        ];
        $this->attributes = [[], [], [], [], [], []];
        // Assign model to selected (#3205) acts on the ticked hosts and
        // writes the host, so it needs host.edit.
        $canAssign = Authorization::can('host.edit');
        // Create rule posts to sub=addrule.
        $mayAdd = self::mayPost('hardwaremodel', 'addrule');
        // Create rule needs a ticked row, but it makes a new rule, so it is
        // on the right.
        $this->render(
            12,
            'hardwaremodel-unassigned-table',
            self::_applyButton()
            . ($canAssign ? self::makeButton(
                'hardwaremodel-assign',
                _('Assign model to selected'),
                'btn btn-secondary float-start'
            ) : '')
            . ($mayAdd ? self::makeButton(
                'hardwaremodel-create-rule',
                _('Create rule from selected'),
                'btn btn-primary float-end'
            ) : ''),
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        if ($canAssign) {
            echo self::makeModal(
                'hardwaremodel-assign-modal',
                '<h4 class="modal-title">' . _('Assign model') . '</h4>',
                '<p>' . _(
                    'The model is set on every selected host as a manual '
                    . 'choice, so the rules do not change it.'
                ) . '</p>'
                . HostManagement::bulkModelSelect('hwm-assign-choice', false),
                self::makeButton(
                    'hardwaremodel-assign-cancel',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'hardwaremodel-assign-commit',
                    _('Assign model'),
                    'btn btn-primary float-end'
                ),
                '',
                'default'
            );
        }
        if ($mayAdd) {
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
                'default',
                'modal-lg'
            );
        }
    }
    /**
     * Serves the hosts with an inventory and no model, inside the host scope.
     *
     * Each row names the manufacturer of the catalog the manufacturer string
     * resolves to, and the reason no rule gave the host a model, so Create
     * rule can pre-fill the form. The inventory endpoint stored the strings
     * HTML-escaped in earlier versions (#4546), so they are decoded here and
     * the page escapes them once.
     *
     * The list pages on the server (#3203): the count, the search, the order
     * and the page are SQL, and the matcher runs for the rows of the current
     * page only. The host columns are orderable and searchable; Why no model
     * is neither, because the matcher computes it after the page is cut.
     * The column boxes and the Filter button (SearchBuilder) are SQL too,
     * through FOGManagerController::filter() (#3324).
     *
     * @return void
     */
    public function getUnassignedList()
    {
        $this->_requireHostView();
        $scope = self::_hostScope();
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
        // The paging, the order and the search of DataTables (server side).
        $draw = (int)self::requestParam('draw', 0);
        $start = max(0, (int)self::requestParam('start', 0));
        $length = (int)self::requestParam('length', 10);
        $search = self::requestParam('search', []);
        $search = trim(
            is_array($search) ? (string)($search['value'] ?? '') : ''
        );
        // The orderable columns, by the data name the grid sends for each
        // column. The last column (Why no model) is computed by the matcher
        // for the rows of one page, so it is neither orderable nor searchable.
        $by = [
            'name' => '`hostName`',
            // The text as the page shows it: the stored text can differ in
            // its entities for two rows that read the same.
            'sysman' => '`sysman`',
            'sysproduct' => '`sysproduct`',
            'sysversion' => '`sysversion`',
            'mbproductname' => '`mbproductname`'
        ];
        $order = self::requestParam('order', []);
        $columns = self::requestParam('columns', []);
        $orderBy = HardwareCatalogJson::gridOrder($order, $columns, $by, 'name');
        // A host a person set to None is a choice, not a gap: only
        // automatic hosts with no model are listed. The scope is the site
        // scope of the caller: it bounds the total, the filtered count and
        // the rows alike.
        $base = 'FROM `hosts` INNER JOIN `inventory` '
            . 'ON `inventory`.`iHostID` = `hosts`.`hostID` '
            . 'WHERE `hostHardwareModelID` IS NULL '
            . 'AND `hostHardwareModelManual` = 0'
            . (null === $scope ? '' : ' AND (' . $scope . ')')
            . ' GROUP BY `hostID`, `hostName`, `hostHardwareModelManual`';
        // One row per host, with the inventory strings as stored, and each
        // string again as the page shows it, under the data name of its
        // grid column. The inventory endpoint stores the strings
        // HTML-escaped, so the entities are undone in SQL (&amp; last). The
        // old FILTER_SANITIZE_STRING rows hold &#39; and &#34;, which the
        // grid also decodes. Every filter (the search, a column box and
        // SearchBuilder) matches the shown text: A&B finds the stored
        // A&amp;B, amp does not, and a stored &amp;#39; stays the text &#39;.
        $shown = static function ($col, $as) {
            return 'REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE('
                . 'REPLACE(MIN(' . $col . ')'
                . ", '&lt;', '<'), '&gt;', '>'), '&quot;', '\"'), "
                . "'&#039;', CHAR(39)), '&#39;', CHAR(39)), "
                . "'&#34;', '\"'), '&amp;', '&') AS `" . $as . '`';
        };
        $grouped = 'SELECT `hostID`, `hostName`, `hostHardwareModelManual`, '
            . 'MIN(`iSysman`) AS `iSysman`, '
            . 'MIN(`iSysproduct`) AS `iSysproduct`, '
            . 'MIN(`iSysversion`) AS `iSysversion`, '
            . 'MIN(`iMbproductname`) AS `iMbproductname`, '
            // For the matcher and the Create rule dialog; no grid column.
            . 'MIN(`iSysserial`) AS `iSysserial`, '
            . 'MIN(`iCaseasset`) AS `iCaseasset`, '
            . $shown('`iSysman`', 'sysman') . ', '
            . $shown('`iSysproduct`', 'sysproduct') . ', '
            . $shown('`iSysversion`', 'sysversion') . ', '
            . $shown('`iMbproductname`', 'mbproductname') . ' ' . $base;
        // The grid columns the filters may name: the allowlist of the column
        // boxes and of SearchBuilder (#3324). A rule on any other column,
        // Why no model included, is dropped by FOGManagerController::filter().
        // The column type is read for the hosts table: hostName is a
        // varchar there, and the shown strings are no column of it, so they
        // are strings too.
        $gridColumns = [
            ['dt' => 'name', 'db' => 'hostName'],
            ['dt' => 'sysman', 'db' => 'sysman'],
            ['dt' => 'sysproduct', 'db' => 'sysproduct'],
            ['dt' => 'sysversion', 'db' => 'sysversion'],
            ['dt' => 'mbproductname', 'db' => 'mbproductname']
        ];
        $bindings = [];
        $parts = [];
        if ('' !== $search) {
            // A LIKE wildcard in the search is plain text.
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $any = [];
            foreach ($gridColumns as $column) {
                $any[] = '`' . $column['db'] . '` LIKE '
                    . FOGManagerController::bind(
                        $bindings,
                        $like,
                        \PDO::PARAM_STR
                    );
            }
            $parts[] = '(' . implode(' OR ', $any) . ')';
        }
        // The column boxes and SearchBuilder (#3324), through the shared
        // filter. The global search is left out of the request, because it
        // is built above with its wildcards escaped. A column the request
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
            'hosts'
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
            'SELECT COUNT(*) AS `n` FROM (' . $grouped . ') `g`'
        )[0]['n'] ?? 0);
        $filtered = '' === $where ? $total : (int)(HardwareCatalogJson::rows(
            'SELECT COUNT(*) AS `n` FROM (' . $grouped . ') `g`' . $where,
            $params
        )[0]['n'] ?? 0);
        $sql = 'SELECT * FROM (' . $grouped . ') `g`' . $where
            . ' ORDER BY ' . $orderBy . ', `hostID` ASC';
        // A length of -1 asks for every row.
        if ($length > 0) {
            $sql .= ' LIMIT ' . $length . ' OFFSET ' . $start;
        }
        $data = [];
        // The matcher runs for the rows of this page only.
        foreach (HardwareCatalogJson::rows($sql, $params) as $row) {
            $fields = [
                'sysman' => $decode($row['iSysman']),
                'sysproduct' => $decode($row['iSysproduct']),
                'sysversion' => $decode($row['iSysversion']),
                'mbproductname' => $decode($row['iMbproductname']),
                'sysserial' => $decode($row['iSysserial']),
                'caseasset' => $decode($row['iCaseasset'])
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
                    // boxes, as complex() sends them (#3324). Why no model
                    // is absent, so the picker does not offer it.
                    '_searchtypes' => FOGManagerController::searchTypes(
                        'hosts',
                        $gridColumns
                    ),
                    '_groupable' => array_fill_keys(array_keys($by), true)
                        + ['reason' => false]
                ],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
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
            $this->jsonSend(
                ...HardwareCatalogJson::failure($e, _('Apply Rules Fail'))
            );
        }
        $this->jsonSend(
            ...HardwareCatalogJson::done(
                sprintf(
                    _('%1$d changed, %2$d unchanged, %3$d with no match.'),
                    $counts[HardwareModelAssignment::CHANGED],
                    $counts[HardwareModelAssignment::UNCHANGED],
                    $counts[HardwareModelAssignment::NOMATCH]
                ),
                _('Apply Rules Success'),
                ['counts' => $counts]
            )
        );
    }
}
