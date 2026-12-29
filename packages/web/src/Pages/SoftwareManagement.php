<?php
/**
 * Software management page
 *
 * PHP version 7.4+
 *
 * @category SoftwareManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Agent\SoftwareCache;
use FOG\Assign\Resolver;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Host;
use FOG\Items\Software;
use FOG\Managers\SoftwareManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Software management page
 *
 * Software is desired state, not a task: an entry says a package from a
 * backend (Chocolatey, Flatpak, Snap or WinGet) should be present (at a
 * version policy) or absent on a host, and the agent converges toward it and
 * reports the truth back (design 0003). This page is the CRUD surface
 * for that entry, modeled on SnapinManagement/PrinterManagement but with none of the
 * snapin's file-upload, storage-group, pack-type, run-with, reboot/
 * shutdown, replicate, hide or template machinery -- none of that applies
 * to a package a manager installs by name.
 *
 * @category SoftwareManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SoftwareManagement extends FOGPage
{
    /**
     * The node this page operates off of.
     *
     * @var string
     */
    public $node = 'software';
    /**
     * Initializes the software page class.
     *
     * @param string $name the name to pass
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Software Management');
        parent::__construct($name);
        $this->headerData = [
            _('Name'),
            _('Backend'),
            _('Package'),
            _('Version'),
            _('State'),
            _('Enabled')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            []
        ];
    }
    /**
     * Which UI value a stored `version` corresponds to.
     *
     * The inverse of _resolveVersion(): '' is any version, the literal
     * 'latest' tracks the source, and anything else is a pinned version
     * string -- the form shows that string back in the pinned input.
     *
     * @param string $version the stored version value
     *
     * @return string 'latest', 'pinned', or '' (any version)
     */
    private static function _versionPolicyFor($version)
    {
        if ('latest' === $version) {
            return 'latest';
        }
        if ('' === (string)$version) {
            return '';
        }
        return 'pinned';
    }
    /**
     * Resolves the posted version policy and its companion text field into
     * the single `version` value the model stores.
     *
     * @param string $versionPolicy 'latest', 'pinned', or '' (any version)
     * @param string $version       the pinned-version text field, only
     *                              meaningful when $versionPolicy is 'pinned'
     *
     * @throws \Exception when 'pinned' carries no version
     *
     * @return string the value to store in `version`
     */
    private function _resolveVersion($versionPolicy, $version)
    {
        switch ($versionPolicy) {
            case 'latest':
                return 'latest';
            case 'pinned':
                $version = trim((string)$version);
                if ('' === $version) {
                    throw new \Exception(
                        _('A pinned entry needs a version.')
                    );
                }
                return $version;
            default:
                return '';
        }
    }
    /**
     * Validates the fields common to add and edit before anything is set
     * on the object.
     *
     * @param string $name    the software name
     * @param string $package the package id
     * @param mixed  $timeout the posted timeout
     * @param string $state   the posted state
     * @param string $backend the posted backend
     * @param string $versionPolicy the posted version policy
     * @param array  $snapin        installSnapin, uninstallSnapin,
     *                              detectType, detectValue and revision as
     *                              posted
     *
     * @throws \Exception on the first thing wrong
     *
     * @return void
     */
    private function _validateSoftwarePost(
        $name,
        $package,
        $timeout,
        $state,
        $backend,
        $versionPolicy,
        array $snapin
    ) {
        if ('' === $name) {
            throw new \Exception(_('Please enter a software name.'));
        }
        if ('' === $package) {
            throw new \Exception(_('Please enter a package id.'));
        }
        if (false === filter_var(
            $timeout,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        )) {
            throw new \Exception(
                _('Timeout must be a whole number of seconds, zero or more.')
            );
        }
        if (!in_array($state, Software::STATES, true)) {
            throw new \Exception(_('Please select a valid state.'));
        }
        if (!array_key_exists($backend, Software::BACKENDS)) {
            throw new \Exception(_('Please select a valid backend.'));
        }
        if ('pinned' === $versionPolicy
            && in_array($backend, Software::UNPINNABLE, true)
        ) {
            throw new \Exception(Software::pinRefusal());
        }
        $why = Software::revisionRefusal($snapin['revision'] ?? '');
        if (null !== $why) {
            throw new \Exception($why);
        }
        if (Software::BACKEND_SNAPIN !== $backend) {
            return;
        }
        // The same rules, and the same messages, as Software::save().
        // A new entry checks both change-gated rules. On an edit they run
        // only when the post changes what they guard, so the page agrees
        // with save() for an entry whose snapin was deleted.
        $install = Software::snapinID($snapin['installSnapin'] ?? null);
        $uninstall = Software::snapinID($snapin['uninstallSnapin'] ?? null);
        $old = [];
        $selfID = 0;
        if (null !== $this->obj && (int)$this->obj->get('id') > 0) {
            $selfID = (int)$this->obj->get('id');
            $old = [
                'backend' => (string)$this->obj->get('backend'),
                'state' => (string)$this->obj->get('state'),
                'installSnapin' => $this->obj->get('installSnapin'),
                'uninstallSnapin' => $this->obj->get('uninstallSnapin')
            ];
        }
        $why = Software::snapinEntryRefusal(
            [
                'backend' => $backend,
                'package' => $package,
                'version' => 'latest' === $versionPolicy ? 'latest' : '',
                'state' => $state,
                'installSnapin' => $install,
                'uninstallSnapin' => $uninstall,
                'detectType' => $snapin['detectType'] ?? '',
                'detectValue' => $snapin['detectValue'] ?? ''
            ],
            $old,
            $selfID
        );
        if (null !== $why) {
            throw new \Exception($why);
        }
    }
    /**
     * The five snapin backend fields as posted.
     *
     * @return array installSnapin, uninstallSnapin, detectType,
     *               detectValue, revision
     */
    private function _snapinPost()
    {
        return [
            'installSnapin' => trim(
                (string)filter_input(INPUT_POST, 'installSnapin')
            ),
            'uninstallSnapin' => trim(
                (string)filter_input(INPUT_POST, 'uninstallSnapin')
            ),
            'detectType' => trim((string)filter_input(INPUT_POST, 'detectType')),
            'detectValue' => (string)filter_input(INPUT_POST, 'detectValue'),
            'revision' => trim((string)filter_input(INPUT_POST, 'revision'))
        ];
    }
    /**
     * The select of snapins a snapin entry can run, by name. The empty
     * option posts '', which save() stores as NULL, "no snapin". A disabled
     * snapin is offered only while it is the one selected, so a save does
     * not clear it.
     *
     * @param string $name     the field name
     * @param mixed  $selected the selected snapin id
     * @param string $none     the label of the empty option
     * @param string $extra    raw attribute text for the select, such as
     *                         fogField('key') on the General tab; the
     *                         create form passes none. Not escaped.
     *
     * @return string
     */
    private static function _snapinSelect($name, $selected, $none, $extra = '')
    {
        $selected = (int)$selected;
        $html = '<select class="form-control" id="' . \Initiator::e($name)
            . '" name="' . \Initiator::e($name) . '"'
            . $extra . '>'
            . '<option value="">- ' . \Initiator::e($none) . ' -</option>';
        foreach ((array)Route::getList('snapin') as $Snapin) {
            $id = (int)$Snapin->id;
            $disabled = isset($Snapin->isEnabled) && !$Snapin->isEnabled;
            if ($disabled && $id !== $selected) {
                continue;
            }
            $label = $disabled
                ? sprintf(_('%s (disabled)'), (string)$Snapin->name)
                : (string)$Snapin->name;
            $html .= '<option value="' . \Initiator::e($id) . '"'
                . ($id === $selected ? ' selected' : '')
                . '>' . \Initiator::e($label . ' - (' . $id . ')')
                . '</option>';
        }
        return $html . '</select>';
    }
    /**
     * Builds the field list shared by the create form and the General edit
     * tab -- the only difference between the two is where $v's values come
     * from (POST defaults for create, POST-or-object for edit).
     *
     * @param array $v values keyed name/description/backend/package/
     *                 versionPolicy/version/state/source/args/timeout/
     *                 returnCodes/enabledChecked/stopSnapinsChecked/
     *                 cacheChecked/installSnapin/uninstallSnapin/
     *                 detectType/detectValue/revision, plus the optional
     *                 cacheStatus HTML
     * @param bool  $edit true on the General tab: each input then declares
     *                    the model key it writes (#2748). The create form
     *                    passes nothing, and its markup does not change.
     *
     * @return array
     */
    private function _fieldsFor(array $v, $edit = false)
    {
        $labelClass = 'col-sm-3 col-form-label';

        $stateOptions = [
            'present' => _('Present'),
            'absent' => _('Absent')
        ];
        // One option per type the model accepts, so a new type in
        // Software::DETECT_TYPES cannot be missing here; an unlabeled one
        // shows its own name.
        $detectLabels = [
            'registry' => _('Registry value'),
            'fileversion' => _('File version'),
            'msi' => _('MSI product code'),
            'script' => _('Script')
        ];
        $detectTypeOptions = array_merge(
            array_combine(Software::DETECT_TYPES, Software::DETECT_TYPES),
            array_intersect_key(
                $detectLabels,
                array_flip(Software::DETECT_TYPES)
            )
        );
        $versionPolicyOptions = [
            '' => _('Any version'),
            'latest' => _('Latest (upgrade at each check)'),
            'pinned' => _('Pinned')
        ];
        $snapin = ['backend' => Software::BACKEND_SNAPIN];
        $pinned = ['versionPolicy' => 'pinned'];
        $snapinOnly = self::fieldWhen($snapin);
        $snapinNeeds = self::fieldWhen($snapin, $snapin);
        // The model checks the two snapin columns only on a new entry and on
        // a save that changes them, so that a deleted snapin blocks no later
        // save. The form requires them on the same rows.
        $required = function ($key) use ($edit) {
            return !$edit
                || Software::BACKEND_SNAPIN !== (string)$this->obj->get('backend')
                || (int)$this->obj->get($key) > 0;
        };

        return [
            self::makeLabel(
                $labelClass,
                'software',
                _('Name')
            ) => self::makeInput(
                'form-control softwarename-input',
                'software',
                _('Software Name'),
                'text',
                'software',
                $v['name'],
                true,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control softwaredescription-input',
                'description',
                _('Description'),
                'description',
                $v['description'],
                false,
                false,
                self::fogFieldIf($edit, 'description')
            ),
            self::makeLabel(
                $labelClass,
                'backend',
                _('Backend')
            ) => self::selectForm(
                'backend',
                Software::BACKENDS,
                $v['backend'],
                true,
                '',
                false,
                self::fogFieldIf($edit, 'backend')
            ),
            self::makeLabel(
                $labelClass,
                'package',
                _('Package')
            ) => self::makeInput(
                'form-control softwarepackage-input',
                'package',
                'googlechrome',
                'text',
                'package',
                $v['package'],
                true,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'package')
            )
            . '<p class="form-text">'
            . _('The id the package manager knows, e.g. googlechrome.')
            . '</p>',
            self::makeLabel(
                $labelClass,
                'versionPolicy',
                _('Version policy')
            ) => self::selectForm(
                'versionPolicy',
                $versionPolicyOptions,
                $v['versionPolicy'],
                true,
                '',
                false,
                // The policy and the pinned text both write version, so both
                // declare it. Under the pinned policy both are visible and a
                // client finds two inputs for the key and names none. Under
                // latest or any the text is hidden and the select is the one.
                self::fogFieldIf($edit, 'version')
            )
            . '<div class="softwareversion-pinned'
            . ('pinned' === $v['versionPolicy'] ? '' : ' d-none')
            . '"' . self::fieldWhen($pinned) . '>'
            . self::makeInput(
                'form-control softwareversion-input',
                'version',
                '1.2.3',
                'text',
                'version',
                $v['version'],
                // Required, unless its section is hidden.
                true,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'version')
            )
            . '</div>',
            self::makeLabel(
                $labelClass,
                'state',
                _('State')
            ) => self::selectForm(
                'state',
                $stateOptions,
                $v['state'],
                true,
                '',
                false,
                self::fogFieldIf($edit, 'state')
            )
            . '<p class="form-text">'
            . _('Absent removes the package if it is installed.')
            . '</p>',
            self::makeLabel(
                $labelClass,
                'source',
                _('Source')
            ) => self::makeInput(
                'form-control softwaresource-input',
                'source',
                '',
                'text',
                'source',
                $v['source'],
                false,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'source')
            )
            . '<p class="form-text">'
            . _(
                'Optional. Chocolatey: a feed URL, folder or share. '
                . 'Flatpak: a remote name (empty means flathub). '
                . 'Snap: a channel (empty means the snap\'s default). '
                . 'WinGet: a source name (empty means winget; msstore is '
                . 'not supported).'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'args',
                _('Extra arguments')
            ) => self::makeInput(
                'form-control softwareargs-input',
                'args',
                '',
                'text',
                'args',
                $v['args'],
                false,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'args')
            ),
            self::makeLabel(
                $labelClass,
                'timeout',
                _('Timeout')
                . '<br/>('
                . _('in seconds')
                . ')'
            ) => self::makeInput(
                'form-control softwaretimeout-input',
                'timeout',
                '900',
                'number',
                'timeout',
                $v['timeout'],
                false,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'timeout')
            ),
            self::makeLabel(
                $labelClass,
                'returnCodes',
                _('Return Codes')
            ) => self::makeTextarea(
                'form-control softwarereturncodes-input',
                'returnCodes',
                "0=success\n1707=success\n3010=reboot\n1641=reboot\n"
                . "350=reboot\n1618=retry",
                'returnCodes',
                $v['returnCodes'],
                false,
                false,
                'rows="5"' . self::fogFieldIf($edit, 'returnCodes')
            )
            . '<p class="form-text">'
            . _(
                'One per line, code=class. Classes: success, reboot '
                . '(installed, reboot to finish), retry (try again at '
                . 'the next check), failed. Empty uses the defaults '
                . 'shown; any code not listed is failed. The defaults '
                . 'are Windows codes: Linux and macOS keep only the low '
                . '8 bits of an exit status, so list the code the '
                . 'program can return.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Enabled')
            ) => self::makeInput(
                '',
                'isEnabled',
                '',
                'checkbox',
                'isEnabled',
                '',
                false,
                false,
                -1,
                -1,
                $v['enabledChecked'] . self::fogFieldIf($edit, 'isEnabled')
            )
            . '<p class="form-text">'
            . _(
                'A disabled entry stops being managed; it does not '
                . 'remove the package.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'stopSnapins',
                _('Stop snapins if this fails')
            ) => self::makeInput(
                '',
                'stopSnapins',
                '',
                'checkbox',
                'stopSnapins',
                '',
                false,
                false,
                -1,
                -1,
                $v['stopSnapinsChecked']
                . self::fogFieldIf($edit, 'stopSnapins')
            )
            . '<p class="form-text">'
            . _(
                'When this entry fails, the host\'s snapins wait. The '
                . 'agent tries the software again at the next check-in '
                . 'and runs the snapins once it succeeds. Use it for a '
                . 'package a later snapin, such as Sysprep, needs.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'cache',
                _('Cache on this server')
            ) => self::makeInput(
                '',
                'cache',
                '',
                'checkbox',
                'cache',
                '',
                false,
                false,
                -1,
                -1,
                $v['cacheChecked'] . self::fogFieldIf($edit, 'cache')
            )
            . '<p class="form-text">'
            . _(
                'WinGet only. The FOG server downloads the installer '
                . 'once and hosts download it from this server. Only '
                . 'for public winget-pkgs packages: anyone on the '
                . 'network can download a cached file.'
            )
            . '</p>'
            . ($v['cacheStatus'] ?? ''),
            // The snapin backend (#2793): the package is a snapin the entry
            // runs, held to its own detection rule and revision.
            self::makeLabel(
                $labelClass,
                'installSnapin',
                _('Install snapin')
            ) => self::_snapinSelect(
                'installSnapin',
                $v['installSnapin'],
                _('Please select an option'),
                self::fogFieldIf($edit, 'installSnapin')
                . self::fieldWhen(
                    $snapin,
                    $required('installSnapin') ? $snapin : []
                )
            )
            . '<p class="form-text">' . _('Snapin backend only.') . '</p>',
            self::makeLabel(
                $labelClass,
                'uninstallSnapin',
                _('Uninstall snapin')
            ) => self::_snapinSelect(
                'uninstallSnapin',
                $v['uninstallSnapin'],
                _('None'),
                self::fogFieldIf($edit, 'uninstallSnapin')
                . self::fieldWhen(
                    $snapin,
                    $required('uninstallSnapin')
                        ? $snapin + ['state' => 'absent']
                        : []
                )
            )
            . '<p class="form-text">' . _('Snapin backend only.') . '</p>',
            self::makeLabel(
                $labelClass,
                'detectType',
                _('Detection type')
            ) => self::selectForm(
                'detectType',
                $detectTypeOptions,
                $v['detectType'],
                true,
                '',
                false,
                self::fogFieldIf($edit, 'detectType') . $snapinNeeds
            )
            . '<p class="form-text">' . _('Snapin backend only.') . '</p>',
            self::makeLabel(
                $labelClass,
                'detectValue',
                _('Detection value')
            ) => self::makeTextarea(
                'form-control softwaredetectvalue-input',
                'detectValue',
                '',
                'detectValue',
                $v['detectValue'],
                false,
                false,
                'rows="5"' . self::fogFieldIf($edit, 'detectValue') . $snapinNeeds
            )
            . '<p class="form-text">' . _('Snapin backend only.') . '</p>',
            self::makeLabel(
                $labelClass,
                'revision',
                _('Revision')
            ) => self::makeInput(
                'form-control softwarerevision-input',
                'revision',
                '0',
                'number',
                'revision',
                $v['revision'],
                false,
                false,
                -1,
                -1,
                self::fogFieldIf($edit, 'revision') . $snapinOnly
            )
            . '<p class="form-text">' . _('Snapin backend only.') . '</p>'
        ];
    }
    /**
     * The cache status of one software entry, as escaped HTML.
     *
     * Reads the softwareCache row that the cache pass of FOGAgentReleaseSync
     * writes. Returns an empty string when the entry has no row yet.
     *
     * @param int $id The software entry id.
     *
     * @return string
     */
    private function _cacheStatus(int $id)
    {
        // A private source, or the sync service turned off, means the box
        // does nothing: say so, not a stale row's state.
        if ($this->obj->get('cache')) {
            $why = SoftwareCache::blockedReason(
                $this->obj->get('backend'),
                $this->obj->get('source'),
                self::getSetting('AGENTRELEASESYNCGLOBALENABLED')
            );
            if ('' !== $why) {
                return '<p class="form-text">' . \Initiator::e($why) . '</p>';
            }
        }
        $r = SoftwareCache::statusFor($id);
        if (null === $r) {
            return '';
        }
        // A NULL scCheckedAt means no check has run yet: show no time.
        $checked = (
            self::validDate((string)$r['scCheckedAt'])
            ? self::formatTime($r['scCheckedAt'], self::displayFormat('datetime'))
            : ''
        );
        $text = sprintf(
            '%s: %s; %s: %s; %s: %s; %s: %s',
            _('State'),
            \Initiator::e($r['scState']),
            _('Cached'),
            // The package too: after a package change it names what is held.
            // Nothing is held until a pass caches a version.
            \Initiator::e(
                SoftwareCache::holdsVersion($r)
                ? $r['scPackage'] . ' ' . $r['scVersion']
                : ''
            ),
            _('Message'),
            \Initiator::e($r['scMessage']),
            _('Checked'),
            \Initiator::e($checked)
        );
        return '<p class="form-text">' . $text . '</p>';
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
                'name' => filter_input(INPUT_POST, 'software'),
                'description' => filter_input(INPUT_POST, 'description'),
                'backend' => (
                    filter_input(INPUT_POST, 'backend') ?:
                    array_key_first(Software::BACKENDS)
                ),
                'package' => filter_input(INPUT_POST, 'package'),
                'versionPolicy' => (string)filter_input(
                    INPUT_POST,
                    'versionPolicy'
                ),
                'version' => filter_input(INPUT_POST, 'version'),
                'state' => (filter_input(INPUT_POST, 'state') ?: 'present'),
                'source' => filter_input(INPUT_POST, 'source'),
                'args' => filter_input(INPUT_POST, 'args'),
                'timeout' => (filter_input(INPUT_POST, 'timeout') ?: '900'),
                'returnCodes' => filter_input(INPUT_POST, 'returnCodes'),
                'enabledChecked' => 'checked',
                'stopSnapinsChecked' => (
                    isset($_POST['stopSnapins']) ? 'checked' : ''
                ),
                'cacheChecked' => (
                    isset($_POST['cache']) ? 'checked' : ''
                ),
                'installSnapin' => filter_input(INPUT_POST, 'installSnapin'),
                'uninstallSnapin' => filter_input(INPUT_POST, 'uninstallSnapin'),
                'detectType' => (string)filter_input(INPUT_POST, 'detectType'),
                'detectValue' => filter_input(INPUT_POST, 'detectValue'),
                'revision' => (filter_input(INPUT_POST, 'revision') ?: '0')
            ]
        );
    }
    /**
     * The form to display when adding a new software definition.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'software',
            _('Create New Software'),
            'SOFTWARE_ADD_FIELDS',
            'Software'
        );
    }
    /**
     * The form to display when adding a new software definition, for the
     * association-tab create modal.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'software',
            'SOFTWARE_ADD_FIELDS',
            'Software'
        );
    }
    /**
     * Actually submit the creation of the software entry.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Software',
            'SOFTWARE_ADD',
            _('Software added!'),
            _('Software Create Success'),
            _('Software Create Fail'),
            function (&$serverFault) {
                $name = trim((string)filter_input(INPUT_POST, 'software'));
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $backend = trim((string)filter_input(INPUT_POST, 'backend'));
                $package = trim((string)filter_input(INPUT_POST, 'package'));
                $versionPolicy = trim(
                    (string)filter_input(INPUT_POST, 'versionPolicy')
                );
                $version = filter_input(INPUT_POST, 'version');
                $state = trim((string)filter_input(INPUT_POST, 'state'));
                $source = trim((string)filter_input(INPUT_POST, 'source'));
                $args = trim((string)filter_input(INPUT_POST, 'args'));
                $timeout = filter_input(INPUT_POST, 'timeout');
                $returnCodes = trim(
                    (string)filter_input(INPUT_POST, 'returnCodes')
                );
                $isEnabled = (int)isset($_POST['isEnabled']);
                $stopSnapins = (int)isset($_POST['stopSnapins']);
                $cache = (int)isset($_POST['cache']);
                $snapin = $this->_snapinPost();

                $this->_validateSoftwarePost(
                    $name,
                    $package,
                    $timeout,
                    $state,
                    $backend,
                    $versionPolicy,
                    $snapin
                );
                if ((new SoftwareManager())->exists($name)) {
                    throw new \Exception(
                        _('A software entry already exists with this name!')
                    );
                }
                $version = $this->_resolveVersion($versionPolicy, $version);

                $Software = (new Software())
                    ->set('name', $name)
                    ->set('description', $description)
                    ->set('backend', $backend)
                    ->set('package', $package)
                    ->set('version', $version)
                    ->set('state', $state)
                    ->set('source', $source)
                    ->set('args', $args)
                    ->set('timeout', (int)$timeout)
                    ->set('returnCodes', $returnCodes)
                    ->set('isEnabled', $isEnabled)
                    ->set('stopSnapins', $stopSnapins)
                    ->set('cache', $cache)
                    ->set('installSnapin', $snapin['installSnapin'])
                    ->set('uninstallSnapin', $snapin['uninstallSnapin'])
                    ->set('detectType', $snapin['detectType'])
                    ->set('detectValue', $snapin['detectValue'])
                    ->set('revision', (int)$snapin['revision'])
                    ->set('createdBy', self::$FOGUser->get('name'));
                if (!self::savePlainInsert($Software, _('Add software failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add software failed!'));
                }
                return $Software;
            }
        );
    }
    /**
     * Display software general edit elements.
     *
     * @return void
     */
    public function softwareGeneral()
    {
        $versionPolicy = (
            filter_input(INPUT_POST, 'versionPolicy') ?:
            self::_versionPolicyFor($this->obj->get('version'))
        );
        $version = (
            filter_input(INPUT_POST, 'version') ?:
            $this->obj->get('version')
        );
        $isEnabled = (int)isset($_POST['isEnabled']) ?: $this->obj->get('isEnabled');
        $stopSnapins = (int)isset($_POST['stopSnapins'])
            ?: $this->obj->get('stopSnapins');
        $cache = (int)isset($_POST['cache'])
            ?: $this->obj->get('cache');

        $fields = $this->_fieldsFor(
            [
                'name' => (
                    filter_input(INPUT_POST, 'software') ?:
                    $this->obj->get('name')
                ),
                'description' => (
                    filter_input(INPUT_POST, 'description') ?:
                    $this->obj->get('description')
                ),
                'backend' => (
                    filter_input(INPUT_POST, 'backend') ?:
                    $this->obj->get('backend')
                ),
                'package' => (
                    filter_input(INPUT_POST, 'package') ?:
                    $this->obj->get('package')
                ),
                'versionPolicy' => $versionPolicy,
                // The pinned text only means something under that policy --
                // 'latest' and '' both store their policy name/empty string
                // verbatim in `version`, and showing that back in the text
                // field would read as a pinned value that was never pinned.
                'version' => ('pinned' === $versionPolicy ? $version : ''),
                'state' => (
                    filter_input(INPUT_POST, 'state') ?:
                    $this->obj->get('state')
                ),
                'source' => (
                    filter_input(INPUT_POST, 'source') ?:
                    $this->obj->get('source')
                ),
                'args' => (
                    filter_input(INPUT_POST, 'args') ?:
                    $this->obj->get('args')
                ),
                'timeout' => (
                    filter_input(INPUT_POST, 'timeout') ?:
                    $this->obj->get('timeout')
                ),
                'returnCodes' => (
                    filter_input(INPUT_POST, 'returnCodes') ?:
                    $this->obj->get('returnCodes')
                ),
                'enabledChecked' => ($isEnabled ? 'checked' : ''),
                'stopSnapinsChecked' => ($stopSnapins ? 'checked' : ''),
                'cacheChecked' => ($cache ? 'checked' : ''),
                'cacheStatus' => $this->_cacheStatus((int)$this->obj->get('id')),
                'installSnapin' => (
                    filter_input(INPUT_POST, 'installSnapin') ?:
                    $this->obj->get('installSnapin')
                ),
                'uninstallSnapin' => (
                    filter_input(INPUT_POST, 'uninstallSnapin') ?:
                    $this->obj->get('uninstallSnapin')
                ),
                'detectType' => (
                    filter_input(INPUT_POST, 'detectType') ?:
                    $this->obj->get('detectType')
                ),
                'detectValue' => (
                    filter_input(INPUT_POST, 'detectValue') ?:
                    $this->obj->get('detectValue')
                ),
                'revision' => (
                    filter_input(INPUT_POST, 'revision') ?:
                    $this->obj->get('revision')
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
            'btn btn-danger float-start'
        );

        self::$HookManager->processEvent(
            'SOFTWARE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Software' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm(
            'software',
            $rendered,
            $buttons
        );
    }
    /**
     * Software General Post
     *
     * @return void
     */
    public function softwareGeneralPost()
    {
        $name = trim((string)filter_input(INPUT_POST, 'software'));
        $description = trim((string)filter_input(INPUT_POST, 'description'));
        $backend = trim((string)filter_input(INPUT_POST, 'backend'));
        $package = trim((string)filter_input(INPUT_POST, 'package'));
        $versionPolicy = trim(
            (string)filter_input(INPUT_POST, 'versionPolicy')
        );
        $version = filter_input(INPUT_POST, 'version');
        $state = trim((string)filter_input(INPUT_POST, 'state'));
        $source = trim((string)filter_input(INPUT_POST, 'source'));
        $args = trim((string)filter_input(INPUT_POST, 'args'));
        $timeout = filter_input(INPUT_POST, 'timeout');
        $returnCodes = trim((string)filter_input(INPUT_POST, 'returnCodes'));
        $isEnabled = (int)isset($_POST['isEnabled']);
        $stopSnapins = (int)isset($_POST['stopSnapins']);
        $cache = (int)isset($_POST['cache']);
        $snapin = $this->_snapinPost();

        $this->_validateSoftwarePost(
            $name,
            $package,
            $timeout,
            $state,
            $backend,
            $versionPolicy,
            $snapin
        );
        $exists = (new SoftwareManager())->exists($name);
        if ($name != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A software entry already exists with this name!')
            );
        }
        $version = $this->_resolveVersion($versionPolicy, $version);

        $this->obj
            ->set('name', $name)
            ->set('description', $description)
            ->set('backend', $backend)
            ->set('package', $package)
            ->set('version', $version)
            ->set('state', $state)
            ->set('source', $source)
            ->set('args', $args)
            ->set('timeout', (int)$timeout)
            ->set('returnCodes', $returnCodes)
            ->set('isEnabled', $isEnabled)
            ->set('stopSnapins', $stopSnapins)
            ->set('cache', $cache)
            ->set('installSnapin', $snapin['installSnapin'])
            ->set('uninstallSnapin', $snapin['uninstallSnapin'])
            ->set('detectType', $snapin['detectType'])
            ->set('detectValue', $snapin['detectValue'])
            ->set('revision', (int)$snapin['revision']);
    }
    /**
     * Present the hosts list.
     *
     * @return void
     */
    public function softwareHosts()
    {
        $this->renderAssocTab(
            'software-host',
            _('Software Host Associations'),
            _('Host Name'),
            'host'
        );
    }
    /**
     * Update host.
     *
     * @return void
     */
    public function softwareHostPost()
    {
        $this->assocPost('addHost', 'removeHost');
    }
    /**
     * Present the reported status across hosts for this software entry.
     *
     * @return void
     */
    public function softwareStatus()
    {
        $this->renderHistoryTab(
            [
                _('Host'),
                _('Installed'),
                _('Status'),
                _('Exit code'),
                _('Checked'),
                _('Details')
            ],
            [
                [],
                [],
                [],
                [],
                [],
                []
            ],
            _('Software Status'),
            'software-status-table',
            true
        );
    }
    /**
     * Edit this software entry.
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'software-general',
            'generator' => function () {
                $this->softwareGeneral();
            }
        ];

        // Hosts
        $tabData[] = [
            'name' => _('Hosts'),
            'id' => 'software-host',
            'generator' => function () {
                $this->softwareHosts();
            }
        ];

        // Status
        $tabData[] = [
            'name' => _('Status'),
            'id' => 'software-status',
            'generator' => function () {
                $this->softwareStatus();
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
            'Software',
            'SOFTWARE_EDIT',
            _('Software updated!'),
            _('Software Update Success'),
            _('Software Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'software-general':
                        $this->softwareGeneralPost();
                        break;
                    case 'software-host':
                        $this->softwareHostPost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Software update failed!'));
                }
            }
        );
    }
    /**
     * Software -> host membership list
     *
     * @return void
     */
    public function getHostsList()
    {
        $this->assocItemsList(
            'host',
            'softwareassociation',
            'softwareAssoc',
            '`hosts`.`hostID`',
            '`softwareAssoc`.`swaHostID`',
            '`softwareAssoc`.`swaSoftwareID`',
            [
                [
                    'db' => 'softwareAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * The reported softwareStatus rows for this entry, across hosts.
     *
     * @return void
     */
    public function getStatusList()
    {
        header('Content-type: application/json');
        Route::listemGrid(
            'softwarestatus',
            ['softwareID' => $this->obj->get('id')]
        );
        echo Route::getData();
        exit;
    }
    /**
     * How many software entries the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_SOFTWARE_ROWS = 200;
    /**
     * How many hosts the Overview's host card lists.
     *
     * @var int
     */
    const OVERVIEW_HOST_ROWS = 200;
    /**
     * How many installed versions the Overview's version card lists.
     *
     * @var int
     */
    const OVERVIEW_VERSION_ROWS = 10;
    /**
     * Software -> Overview: the entries on the left, one entry's summary on
     * the right. The shape of Images -> Overview (#2399).
     *
     * The page needs software.view, as List All Software does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with entry N selected. Software entries are not site-scoped; the host
     * counts and the host rows are. The lists the host counts open also need
     * host.view (getOverviewHosts()).
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Software Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // The shell is shared with the other Overview pages; the selected
        // entry's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'software',
                'node' => 'software',
                'listSub' => 'getOverviewSoftware',
                'itemsKey' => 'software',
                'badgeKey' => 'hosts',
                'selected' => $selected,
                'listTitle' => _('Software'),
                'searchLabel' => _('Search software'),
                'emptyText' => _('Select a software entry to see its summary.'),
                'i18n' => [
                    'noItems' => _('No software entry matches.'),
                    'more' => _('Showing the first %d entries. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this software entry.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every
        // selection. This is the dialog the tile counts open. Its list is
        // uncapped, so a count gets a button only with host.view, and
        // getOverviewHosts() refuses without it.
        echo self::overviewListModal(['host']);
    }
    /**
     * The status buckets of the Overview, in tile order.
     *
     * The keys are the values the agent report writes to
     * softwareStatus.sstStatus (SoftwareSet::STATUSES, with a failed action
     * stored as its outcome: failed, retry or reboot), the labels of the
     * Software report, plus two buckets that are no stored value: a host
     * with no status row ('not_reported') and a value this list does not
     * know ('other'). `rank` orders the host card: problems first. 'other'
     * is a row fallback only: the agent report refuses any status outside
     * SoftwareSet::STATUSES, so the pane has no tile for it.
     *
     * @return array key => ['label', 'tone', 'rank']; tone is a Bootstrap
     *               color
     */
    public static function overviewBuckets()
    {
        return [
            'not_reported' => ['label' => _('Not reported yet'), 'tone' => 'secondary', 'rank' => 1],
            'converged' => ['label' => _('Converged'), 'tone' => 'success', 'rank' => 2],
            'installed' => ['label' => _('Installed'), 'tone' => 'success', 'rank' => 2],
            'upgraded' => ['label' => _('Upgraded'), 'tone' => 'success', 'rank' => 2],
            'removed' => ['label' => _('Removed'), 'tone' => 'success', 'rank' => 2],
            'reboot' => ['label' => _('Reboot'), 'tone' => 'warning', 'rank' => 0],
            'retry' => ['label' => _('Retry'), 'tone' => 'warning', 'rank' => 0],
            'failed' => ['label' => _('Failed'), 'tone' => 'danger', 'rank' => 0],
            'timeout' => ['label' => _('Timed Out'), 'tone' => 'danger', 'rank' => 0],
            'cannot_run' => ['label' => _('Cannot Run'), 'tone' => 'danger', 'rank' => 0],
            'other' => ['label' => _('Other'), 'tone' => 'secondary', 'rank' => 0]
        ];
    }
    /**
     * The bucket of one stored status.
     *
     * @param string|null $status The stored sstStatus; null for a host with
     *                            no status row.
     *
     * @return string A key of overviewBuckets().
     */
    public static function overviewBucket($status)
    {
        $status = (string)$status;
        if ('' === $status) {
            return 'not_reported';
        }
        $buckets = self::overviewBuckets();
        return 'not_reported' !== $status && isset($buckets[$status])
            ? $status
            : 'other';
    }
    /**
     * One software entry's summary, as an HTML fragment for the Overview.
     *
     * The markup ships with empty placeholders. fog.software.overview.js
     * fills it from getOverview() every 10 seconds.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        $softwareID = (int)$this->obj->get('id');
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'noHosts' => _('No host is targeted by this entry.'),
            'noVersions' => _('No targeted host has reported an installed version.'),
            'never' => _('Never')
        ];
        // The line under the title: backend, package, desired state, the
        // pinned version and whether the agent is sent the entry.
        $backend = strtolower(trim((string)$this->obj->get('backend')));
        if ('' === $backend) {
            $backend = Software::DEFAULT_BACKEND;
        }
        $line = [
            Software::BACKENDS[$backend] ?? $backend,
            (string)$this->obj->get('package'),
            'absent' === (string)$this->obj->get('state')
                ? _('Absent')
                : _('Present')
        ];
        $version = trim((string)$this->obj->get('version'));
        if ('latest' === $version) {
            $line[] = _('Latest version');
        } elseif ('' !== $version) {
            $line[] = sprintf(_('Version %s'), $version);
        }
        $line[] = (int)$this->obj->get('isEnabled')
            ? _('Enabled')
            : _('Disabled');
        echo '<h3 class="h5 mb-1">';
        echo '<a href="?node=software&sub=edit&id=' . $softwareID . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        echo '<p class="text-muted mb-3">'
            . \Initiator::e(implode(' · ', $line)) . '</p>';
        echo '<div id="software-overview-card" data-software-id="' . $softwareID
            . '" data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        $tiles = [
            [
                'id' => 'software-overview-tile-targeted',
                'value' => '—',
                'label' => _('Hosts Targeted')
            ]
        ];
        foreach (self::overviewBuckets() as $key => $bucket) {
            if ('other' === $key) {
                continue;
            }
            $tiles[] = [
                'id' => 'software-overview-tile-' . $key,
                'value' => '—',
                'label' => $bucket['label']
            ];
        }
        echo self::renderStatTiles($tiles, 3);
        // 2. The installed versions among the targeted hosts.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Installed Versions') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="software-overview-versions" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach ([_('Version'), _('Hosts')] as $heading) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        // 3. One row per targeted host, problems first.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Hosts') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="software-overview-hosts" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Host'),
                _('Status'),
                _('Installed'),
                _('Exit code'),
                _('Checked')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        self::renderOverviewAssetHeaders();
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p>';
        echo '</div>';
    }
    /**
     * The software list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewSoftware()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewSoftware(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                )
            )
        );
    }
    /**
     * The WHERE fragment for the hosts an entry targets, before the host
     * scope: the host has a direct link (softwareAssoc), or is a member of a
     * group that links the entry (groupSoftwareAssoc), or it gets the entry
     * from a bundle granted to the host or to one of its groups. It is the link step
     * of Resolver::resolveSoftwareDetail(), as one statement.
     *
     * @param string $softwareExpr An int, or a quoted column holding the id.
     *
     * @return string
     */
    private static function _overviewTargetWhere($softwareExpr)
    {
        // A temporary firmware host can hold a model, and so match its
        // bundles, but it gets no software (#3146).
        $regular = Host::regularHostWhere('`hosts`.`hostID`');
        return '(`hosts`.`hostID` IN (SELECT `swaHostID` FROM `softwareAssoc` '
            . 'WHERE `swaSoftwareID` = ' . $softwareExpr . ') '
            . 'OR `hosts`.`hostID` IN (SELECT `gmHostID` FROM `groupMembers` '
            // The join drops a row that points at a deleted group, as the
            // Resolver does (it reads groups through `groups`).
            . 'JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID` '
            . 'WHERE `gmGroupID` IN (SELECT `gswaGroupID` FROM '
            . '`groupSoftwareAssoc` WHERE `gswaSoftwareID` = '
            . $softwareExpr . '))'
            // A bundle (#2707) that holds the entry as software, granted to
            // the host (bundleAssoc) or to one of its groups
            // (groupBundleAssoc).
            . 'OR `hosts`.`hostID` IN (SELECT `baHostID` FROM `bundleAssoc` '
            . 'WHERE `baBundleID` IN (SELECT `biBundleID` FROM '
            . '`bundleItems` WHERE `biType` = \'software\' '
            . 'AND `biItemID` = ' . $softwareExpr . ')) '
            . 'OR `hosts`.`hostID` IN (SELECT `gmHostID` FROM `groupMembers` '
            . 'JOIN `groups` ON `groups`.`groupID` = `groupMembers`.`gmGroupID` '
            . 'WHERE `gmGroupID` IN (SELECT `gbaGroupID` FROM '
            . '`groupBundleAssoc` WHERE `gbaBundleID` IN (SELECT '
            . '`biBundleID` FROM `bundleItems` WHERE `biType` = \'software\' '
            . 'AND `biItemID` = ' . $softwareExpr . '))) '
            // The same bundle granted by the host's hardware model (#3178).
            // A grant that names an OS reaches only a host whose image has
            // that OS: a host with no image has no OS, so the subquery gives
            // NULL and the comparison is not true. The image is read in a
            // subquery, not a join: an outer column in the ON clause of a
            // join inside this subquery is an unknown column on MySQL.
            . 'OR EXISTS (SELECT 1 FROM `hardwareModelBundleAssoc` `hma` '
            . 'WHERE `hma`.`hmbaModelID` = `hosts`.`hostHardwareModelID` '
            . 'AND (`hma`.`hmbaOSID` IS NULL '
            . 'OR `hma`.`hmbaOSID` = (SELECT `hmi`.`imageOSID` FROM `images` '
            . '`hmi` WHERE `hmi`.`imageID` = `hosts`.`hostImage`)) '
            . 'AND `hma`.`hmbaBundleID` IN (SELECT `biBundleID` FROM '
            . '`bundleItems` WHERE `biType` = \'software\' '
            . 'AND `biItemID` = ' . $softwareExpr . ')))'
            . (null === $regular ? '' : ' AND ' . $regular);
    }
    /**
     * Whether another enabled entry has this entry's backend and package.
     *
     * Only such a sibling can make the Resolver drop this entry from a
     * host's set. One query reads every enabled entry and this one, and
     * Resolver::packageKey() decides. The match is not done in SQL: SQL
     * TRIM strips spaces only, and the key trims every PHP whitespace
     * character, so a SQL filter would miss a sibling the Resolver sees.
     *
     * @param int $softwareID The entry.
     *
     * @return bool False for a disabled or unknown entry: the Resolver keeps
     *              a disabled entry in the set.
     */
    private static function _overviewHasSibling($softwareID)
    {
        $rows = self::$DB->query(
            'SELECT `swID`, `swBackend`, `swPackage`, `swEnabled` FROM `software` '
            . 'WHERE `swEnabled` = 1 OR `swID` = :software',
            [],
            [':software' => (int)$softwareID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $key = null;
        foreach ($rows as $row) {
            if ((int)$row['swID'] === (int)$softwareID) {
                $key = (int)$row['swEnabled']
                    ? Resolver::packageKey($row['swBackend'], $row['swPackage'])
                    : null;
            }
        }
        if (null === $key) {
            return false;
        }
        foreach ($rows as $row) {
            if ((int)$row['swID'] !== (int)$softwareID
                && (int)$row['swEnabled']
                && $key === Resolver::packageKey($row['swBackend'], $row['swPackage'])
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * The software entries, filtered by name.
     *
     * Software entries are not site-scoped (as on List All Software), so the
     * list has no entry scope. One query: the badge is a correlated COUNT of
     * the hosts the entry targets, direct or through a group, and it counts
     * only the hosts the user's sites reach. The badge can exceed the pane's
     * Hosts Targeted only when another enabled entry has the same backend and
     * package, which the pane resolves per host and the badge does not.
     *
     * @param string      $search    Text the name must contain; '' for all.
     * @param string|null $hostWhere The host scope fragment, or null for none.
     *
     * @return array ['software' => [id, name, hosts], 'more' => bool]
     */
    public static function overviewSoftware($search, $hostWhere = null)
    {
        $sql = 'SELECT `software`.`swID` AS `id`, `software`.`swName` AS `name`, '
            . '(SELECT COUNT(*) FROM `hosts` WHERE '
            . self::_overviewTargetWhere('`software`.`swID`')
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')')
            . ') AS `hosts` '
            . 'FROM `software` WHERE 1=1';
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `software`.`swName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `software`.`swName` ASC LIMIT '
            . (self::OVERVIEW_SOFTWARE_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_SOFTWARE_ROWS) as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'hosts' => (int)$row['hosts']
            ];
        }
        return [
            'software' => $out,
            'more' => count($rows) > self::OVERVIEW_SOFTWARE_ROWS
        ];
    }
    /**
     * The hosts one entry targets, in the user's sites.
     *
     * The link step is one statement (_overviewTargetWhere()). It is exact
     * unless another enabled entry has the same backend and package: only
     * then can the Resolver drop this entry from a host's set. With such a
     * sibling the hosts go through Resolver::resolveSoftwareDetail(), the
     * call the agent's state fetch makes, and stay only if the entry is in
     * their resolved set. Without one the Resolver is not called, so a poll
     * costs no per-host work.
     *
     * @param int         $softwareID The entry.
     * @param string|null $hostWhere  The host scope fragment, or null.
     *
     * @return array List of [id, name].
     */
    public static function overviewTargets($softwareID, $hostWhere = null)
    {
        $softwareID = (int)$softwareID;
        $rows = self::$DB->query(
            'SELECT `hosts`.`hostID` AS `id`, `hosts`.`hostName` AS `name` '
            . 'FROM `hosts` WHERE '
            . self::_overviewTargetWhere((string)$softwareID)
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $names = [];
        foreach ($rows as $row) {
            $names[(int)$row['id']] = (string)$row['name'];
        }
        if (!$names) {
            return [];
        }
        $hosts = [];
        if (!self::_overviewHasSibling($softwareID)) {
            foreach ($names as $id => $name) {
                $hosts[] = ['id' => $id, 'name' => $name];
            }
            return $hosts;
        }
        foreach (Resolver::resolveSoftwareDetail(array_keys($names)) as $hostID => $links) {
            if (in_array($softwareID, array_column($links, 'id'), true)) {
                $hosts[] = ['id' => (int)$hostID, 'name' => $names[(int)$hostID]];
            }
        }
        return $hosts;
    }
    /**
     * What the given hosts last reported for one entry.
     *
     * @param int   $softwareID The entry.
     * @param array $hostIDs    The hosts.
     *
     * @return array hostID => [status, version, code, checked]
     */
    public static function overviewStatuses($softwareID, array $hostIDs)
    {
        $hostIDs = array_values(array_unique(array_filter(
            array_map('intval', $hostIDs),
            function ($id) {
                return $id > 0;
            }
        )));
        if (!$hostIDs) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `sstHostID` AS `host`, `sstStatus` AS `status`, '
            . '`sstInstalledVersion` AS `version`, `sstReturnCode` AS `code`, '
            . '`sstChecked` AS `checked` FROM `softwareStatus` '
            . 'WHERE `sstSoftwareID` = :software AND `sstHostID` IN ('
            . implode(',', $hostIDs) . ')',
            [],
            [':software' => (int)$softwareID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row['host']] = [
                'status' => (string)$row['status'],
                'version' => (string)$row['version'],
                'code' => (int)$row['code'],
                'checked' => (string)($row['checked'] ?? '')
            ];
        }
        return $out;
    }
    /**
     * The numbers of the Overview, from the targeted hosts and their rows.
     *
     * Pure: no query. A targeted host with no status row, or an empty
     * status, is 'not_reported'. The host rows are ordered problems first,
     * then not reported, then the successes, each by host name.
     *
     * @param array $hosts    List of [id, name], the targeted hosts.
     * @param array $statuses hostID => [status, version, code, checked].
     *
     * @return array ['targeted' => int, 'buckets' => key => int,
     *               'versions' => [[version, count]], 'rows' => [...]]
     */
    public static function overviewSummary(array $hosts, array $statuses, bool $withRows = true)
    {
        $buckets = self::overviewBuckets();
        $counts = array_fill_keys(array_keys($buckets), 0);
        $versions = [];
        $rows = [];
        foreach ($hosts as $host) {
            $stat = $statuses[(int)$host['id']] ?? null;
            $key = self::overviewBucket(null === $stat ? null : $stat['status']);
            ++$counts[$key];
            $version = null === $stat ? '' : (string)$stat['version'];
            if ('' !== $version) {
                $versions[$version] = ($versions[$version] ?? 0) + 1;
            }
            if (!$withRows) {
                continue;
            }
            $rows[] = [
                'id' => (int)$host['id'],
                'name' => (string)$host['name'],
                'bucket' => $key,
                'label' => 'other' === $key && null !== $stat
                    ? (string)$stat['status']
                    : $buckets[$key]['label'],
                'tone' => $buckets[$key]['tone'],
                'version' => $version,
                'code' => null === $stat ? null : (int)$stat['code'],
                'checked' => null === $stat ? '' : (string)$stat['checked']
            ];
        }
        usort(
            $rows,
            function ($a, $b) use ($buckets) {
                return $buckets[$a['bucket']]['rank'] <=> $buckets[$b['bucket']]['rank']
                    ?: strcasecmp($a['name'], $b['name'])
                    ?: $a['id'] <=> $b['id'];
            }
        );
        // The most common version first; a tie by version.
        $list = [];
        foreach ($versions as $version => $count) {
            $list[] = ['version' => (string)$version, 'count' => $count];
        }
        usort(
            $list,
            function ($a, $b) {
                return $b['count'] <=> $a['count']
                    ?: strcmp($a['version'], $b['version']);
            }
        );
        return [
            'targeted' => count($hosts),
            'buckets' => $counts,
            'versions' => array_slice($list, 0, self::OVERVIEW_VERSION_ROWS),
            'rows' => $rows
        ];
    }
    /**
     * Every targeted host with its bucket, as JSON, for the tile counts.
     *
     * The get prefix maps to software.view. This list is uncapped, so it
     * names hosts past the pane's own capped list: it also needs host.view.
     *
     * @return void
     */
    public function getOverviewHosts()
    {
        header('Content-type: application/json');
        if (Authorization::refuses('host.view')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to list hosts.')])
            );
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => self::overviewTargetHosts(
                        (int)self::requestParam('id', 0),
                        Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                    )
                ]
            )
        );
    }
    /**
     * Paged targeted hosts and their most recent recorded status.
     *
     * @return void
     */
    public function getOverviewHostGrid()
    {
        $id = (int)$this->obj->get('id');
        $scope = Authorization::scopedObjectWhere('host', '`hosts`.`hostID`');
        if (self::_overviewHasSibling($id)) {
            // Duplicate packages require the same precedence as the agent.
            $ids = array_column(self::overviewTargets($id, $scope), 'id');
            $where = '`hostID` IN (' . implode(',', $ids ?: [0]) . ')';
        } else {
            $where = self::_overviewTargetWhere((string)$id);
        }
        $buckets = self::overviewBuckets();
        $status = "CASE COALESCE(`sstStatus`, '')";
        $tone = "CASE COALESCE(`sstStatus`, '')";
        $rank = "CASE COALESCE(`sstStatus`, '')";
        foreach ($buckets as $key => $bucket) {
            if ($key === 'other') {
                continue;
            }
            $value = $key === 'not_reported' ? '' : $key;
            $label = self::overviewSqlText($bucket['label']);
            $status .= " WHEN '$value' THEN $label";
            $tone .= " WHEN '$value' THEN '{$bucket['tone']}'";
            $rank .= " WHEN '$value' THEN {$bucket['rank']}";
        }
        $status .= ' ELSE `sstStatus` END';
        $tone .= " ELSE 'secondary' END";
        $rank .= ' ELSE 0 END';
        $this->sendOverviewAssetGrid(
            [
                'id' => '`hostID`',
                'name' => '`hostName`',
                'status' => $status,
                'statusOrder' => "CONCAT($rank, ' ', COALESCE(`sstStatus`, ''), ' ', `hostName`)",
                'tone' => $tone,
                'version' => "COALESCE(`sstInstalledVersion`, '')",
                'code' => '`sstReturnCode`',
                'checked' => '`sstChecked`'
            ],
            "`hosts` LEFT JOIN `softwareStatus` ON `sstHostID` = `hostID` AND `sstSoftwareID` = $id",
            "$id > 0 AND ($where)" . ($scope === null ? '' : ' AND (' . $scope . ')'),
            ['checked' => static function ($value) {
                return self::validDate($value)
                    ? self::formatTime($value, self::displayFormat('datetime-short'))
                    : '';
            }],
            ['status' => 'statusOrder'],
            "$rank, `hostName`, `hostID` LIMIT " . self::OVERVIEW_HOST_ROWS
        );
    }

    /**
     * The rows of overviewSummary(), uncapped: the pane list stops at
     * OVERVIEW_HOST_ROWS, the tile counts do not.
     *
     * @param int         $softwareID The entry. A non-positive id has none.
     * @param string|null $hostWhere  The host scope fragment, or null.
     *
     * @return array[] id, name, bucket
     */
    public static function overviewTargetHosts($softwareID, $hostWhere = null)
    {
        $softwareID = (int)$softwareID;
        if ($softwareID < 1) {
            return [];
        }
        $hosts = self::overviewTargets($softwareID, $hostWhere);
        $summary = self::overviewSummary(
            $hosts,
            self::overviewStatuses($softwareID, array_column($hosts, 'id'))
        );
        $out = [];
        foreach ($summary['rows'] as $row) {
            $out[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'bucket' => $row['bucket']
            ];
        }
        return $out;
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
        $softwareID = (int)$this->obj->get('id');
        // Only the hosts the user's sites reach.
        $hosts = self::overviewTargets(
            $softwareID,
            Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
        );
        $summary = self::overviewSummary(
            $hosts,
            self::overviewStatuses($softwareID, array_column($hosts, 'id')),
            !self::requestParam('overviewGrid')
        );
        $rows = array_slice($summary['rows'], 0, self::OVERVIEW_HOST_ROWS);
        foreach ($rows as &$row) {
            $row['checked'] = '' === $row['checked']
                ? ''
                : self::formatTime($row['checked'], self::displayFormat('datetime-short'));
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'targeted' => $summary['targeted'],
                    'buckets' => $summary['buckets'],
                    'versions' => $summary['versions'],
                    'hosts' => $rows,
                    'more' => count($summary['rows']) > self::OVERVIEW_HOST_ROWS
                ]
            )
        );
    }
}
