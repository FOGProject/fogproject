<?php
/**
 * Snapin management page
 *
 * PHP version 7.4+
 *
 * @category SnapinManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\SnapinStats;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\DuplicateKey;
use FOG\Exception\ServerFault;
use FOG\Exception\SnapinFileProtected;
use FOG\Exception\SnapinSaveException;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Managers\FileDeleteQueueManager;
use FOG\Managers\SnapinGroupAssociationManager;
use FOG\Managers\SnapinManager;
use FOG\Managers\StorageGroupManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\StoragePools;
use FOG\Util\UploadLimit;

/**
 * Snapin management page
 *
 * @category SnapinManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinManagement extends FOGPage
{
    /**
     * Arg types for snapin template
     *
     * @var array
     */
    private static $_argTypes = [
        'MSI' => ['msiexec.exe','/i','/quiet'],
        'Batch Script' => ['cmd.exe','/c', ''],
        'Bash Script' => ['/bin/bash', '', ''],
        'VB Script' => ['cscript.exe', '', ''],
        'Powershell (default)' => [
            'powershell.exe',
            '-ExecutionPolicy Bypass -NoProfile -File',
            ''
        ],
        'Powershell x64' => [
            '&quot;%SYSTEMROOT%\\sysnative\\windowspowershell\\v1.0\\powershell.exe&quot;',
            '-ExecutionPolicy Bypass -NoProfile -File',
            ''
        ],
        'Mono' => ['mono', '', ''],
        // GH-356. The client always injects the downloaded snapin file as a
        // quoted positional argument BETWEEN runWithArgs and args, so a
        // template can only work if the uploaded file is something the tool
        // consumes positionally. For Chocolatey that is a packages.config:
        // `choco install <pkg|packages.config>`, where any argument ending
        // in .config is read as a package list and may be an absolute path.
        // Installing from a .nupkg path is deprecated upstream, so the
        // config file is the shape that keeps working.
        'Chocolatey (packages.config)' => [
            '%ProgramData%\\chocolatey\\bin\\choco.exe',
            'install',
            '-y -r --no-progress'
        ]
    ];
    /**
     * Template for non-pack.
     *
     * @var string
     */
    private static $_template1;
    /**
     * Template for pack.
     *
     * @var string
     */
    private static $_template2;
    /**
     * An upload put on the node under a temporary name, waiting for save().
     * Null when no upload is pending. See snapinGeneralPost() (#2774).
     *
     * @var array|null tmp, dest, old (the aside path or null), oldfile,
     *                 nameChanged, storagegroups
     */
    private $_pendingSnapinFile = null;
    /**
     * The node this page operates off of.
     *
     * @var string
     */
    public $node = 'snapin';
    /**
     * Initializes the snapin page class
     *
     * @param string $name the name to pass
     *
     * @return void
     */
    public function __construct($name = '')
    {
        /**
         * The real name not using our name passer.
         */
        $this->name = _('Snapin Management');
        /**
         * Pull in the FOG Page class items.
         */
        parent::__construct($name);
        /**
         * Our template non-pack, as the create forms draw it.
         */
        self::$_template1 = self::_argTypesSelect();
        self::$_template2 = $this->_maker();
        $this->headerData = [
            _('Snapin Name'),
            _('Protected'),
            _('Enabled'),
            _('Replicate'),
            _('Is Pack')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            []
        ];
    }
    /**
     * Generates the selector for the non-pack command templates.
     *
     * The constructor stores it for the create forms. The edit form asks for
     * its own copy with an opt-out in $extra.
     *
     * @param string $extra raw attribute text for the select, such as
     *                      fogNoField(). Not escaped. Empty on create.
     *
     * @return string
     */
    private static function _argTypesSelect($extra = '')
    {
        ob_start();
        // The two template selects share one row, so each rule sits on a
        // wrapper and not on the select: a rule on a select hides its row.
        printf(
            '<div class="d-none"' . self::_packWhen('0') . '>'
            . '<select class="form-control" '
            . 'name="argTypes" id="argTypes"'
            . $extra
            . '>'
            . '<option value="">- %s -</option>',
            _('Please select an option')
        );
        foreach (self::$_argTypes as $type => &$cmd) {
            printf(
                '<option value="%s" rwargs="%s" args="%s">%s</option>',
                \Initiator::e($cmd[0]),
                \Initiator::e($cmd[1]),
                \Initiator::e($cmd[2]),
                \Initiator::e($type)
            );
            unset($cmd);
        }
        echo '</select></div>';
        return ob_get_clean();
    }
    /**
     * The attributes of a part that applies to one Snapin Type.
     *
     * @param string $type '0' for a normal snapin, '1' for a Snapin Pack
     *
     * @return string
     */
    private static function _packWhen($type)
    {
        return self::fieldWhen(['snapinpack' => $type]);
    }
    /**
     * Generates the selector for Snapin Packs.
     *
     * @return void
     */
    private function _maker()
    {
        $args = [
            'MSI' => [
                'msiexec.exe',
                '/i &quot;[FOG_SNAPIN_PATH]\\MyMSI.msi&quot;'
            ],
            'MSI + MST' => [
                'msiexec.exe',
                '/i &quot;[FOG_SNAPIN_PATH]\\MyMST.mst&quot;'
            ],
            _('Batch Script') => [
                'cmd.exe',
                '/c &quot;[FOG_SNAPIN_PATH]\\MyScript.bat&quot;'
            ],
            _('Bash Script') => [
                '/bin/bash',
                '&quot;[FOG_SNAPIN_PATH]/MyScript.sh&quot;'
            ],
            _('VB Script') => [
                'cscript.exe',
                '&quot;[FOG_SNAPIN_PATH]\\MyScript.vbs&quot;'
            ],
            _('PowerShell Script') => [
                'powershell.exe',
                '-ExecutionPolicy Bypass -NoProfile -File &quot;'
                .'[FOG_SNAPIN_PATH]\\MyScript.ps1&quot;'
            ],
            _('PowerShell x64 Script') => [
                '&quot;%WINDIR%\\sysnative\\windowspowershell'
                . '\\v1.0\\powershell.exe&quot;',
                '-ExecutionPolicy Bypass -NoProfile -File &quot;'
                .'[FOG_SNAPIN_PATH]\\MyScript.ps1&quot;'
            ],
            'EXE' => [
                '[FOG_SNAPIN_PATH]\\MyFile.exe'
            ],
            'Mono' => [
                'mono',
                '&quot;[FOG_SNAPIN_PATH]/MyFile.exe&quot;'
            ],
            // GH-356. A pack unzips on the client and nothing is appended
            // to the command, so here Chocolatey can be given package names
            // -- which is what makes the unpacked directory usable as an
            // offline `--source` holding the .nupkg files from the archive.
            _('Chocolatey (offline source)') => [
                '%ProgramData%\\chocolatey\\bin\\choco.exe',
                'install MyPackage --source=&quot;[FOG_SNAPIN_PATH]&quot; '
                . '-y -r --no-progress'
            ],
        ];
        ob_start();
        printf(
            '<div class="d-none"' . self::_packWhen('1') . '>'
            . '<select class="form-control" '
            . 'id="packTypes">'
            . '<option value="">- %s -</option>',
            _('Please select an option')
        );
        foreach ($args as $type => &$cmd) {
            printf(
                '<option file="%s" args="%s">%s</option>',
                \Initiator::e($cmd[0]),
                (
                    isset($cmd[1]) ?
                    \Initiator::e($cmd[1]) :
                    ''
                ),
                \Initiator::e($type)
            );
            unset($cmd);
        }
        echo '</select></div>';
        return ob_get_clean();
    }
    /**
     * Short inline-help snippets for the Snapin Pack fields.
     *
     * Keyed so _addFields() (create) and snapinGeneral() (edit) render
     * identical help. The 'packargs' note carries a rule that shows it only
     * when "Snapin Pack" is selected.
     *
     * @return array
     */
    private static function _packHelp()
    {
        return [
            'type' => '<p class="form-text">'
                . _(
                    'Normal runs a single uploaded file. A Snapin Pack '
                    . 'unzips an uploaded archive on the client, then runs '
                    . 'a file from inside it.'
                )
                . '</p>',
            'template' => '<p class="form-text">'
                . _(
                    'Optional. Pick a type to pre-fill the command fields '
                    . 'below; you can still edit them afterward. The '
                    . 'Chocolatey entry expects the uploaded file to be a '
                    . 'Chocolatey packages.config naming the packages to '
                    . 'install.'
                )
                . '</p>',
            'packargs' => '<p class="form-text d-none"'
                . self::_packWhen('1') . '>'
                . _(
                    'Use [FOG_SNAPIN_PATH] in the arguments to point at the '
                    . 'folder where the pack is unzipped on the client.'
                )
                . '</p>',
        ];
    }
    /**
     * Help under the "Run before software" checkbox. Shared so the create
     * form and the edit form cannot drift apart.
     *
     * @return string
     */
    private static function _beforeSoftwareHelp()
    {
        return '<p class="form-text">'
            . _(
                'When a host has software assigned, this snapin runs '
                . 'before the software instead of after. Use it for a '
                . 'snapin that a package would block, for example a '
                . 'PowerShell script that security software stops once '
                . 'installed. Needs FOG Agent v0.1.27 or later.'
            )
            . '</p>';
    }
    /**
     * The "Run on" select. Shared so the create form and the edit form
     * cannot drift apart. Empty is any OS (schema 466).
     *
     * @param string $selected the current value
     * @param string $extra    raw attribute text for the select, such as
     *                         fogField('os'). Not escaped. Empty on create.
     *
     * @return string
     */
    private static function _osSelect($selected, $extra = '')
    {
        // Literal _() calls, so the string extraction finds the labels. The
        // values are Snapin::OSES.
        $labels = [
            '' => _('Any'),
            'windows' => _('Windows'),
            'linux' => _('Linux'),
            'darwin' => _('macOS')
        ];
        $html = '<select class="form-control" name="os" id="snapinos"'
            . $extra
            . '>';
        foreach (Snapin::OSES as $value) {
            $html .= '<option value="' . $value . '"'
                . ((string)$selected === (string)$value ? ' selected' : '')
                . '>' . $labels[$value] . '</option>';
        }
        return $html . '</select>'
            . '<p class="form-text">'
            . _(
                'A host with agents on more than one OS runs this snapin '
                . 'only on the OS chosen here. Any runs it on all of them.'
            )
            . '</p>';
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $snapin = filter_input(INPUT_POST, 'snapin');
        $description = filter_input(INPUT_POST, 'description');
        $storagegroup = filter_input(INPUT_POST, 'storagegroup');
        $snapinfileexist = basename(
            (string)filter_input(INPUT_POST, 'snapinfileexist')
        );
        $packtype = (int)filter_input(INPUT_POST, 'packtype');
        $rw = filter_input(INPUT_POST, 'rw');
        $rwa = filter_input(INPUT_POST, 'rwa');
        $args = filter_input(INPUT_POST, 'args');
        $timeout = filter_input(INPUT_POST, 'timeout');
        $returnCodes = filter_input(INPUT_POST, 'returnCodes');
        $rerunLimit = filter_input(INPUT_POST, 'rerunLimit')
            ?: Snapin::REBOOT_RERUNS_DEFAULT;
        if ($storagegroup > 0) {
            $sgID = $storagegroup;
        } else {
            $sgID = Snapin::defaultStorageGroupID();
        }
        $StorageGroup = new StorageGroup($sgID);
        $StorageGroups = (new StorageGroupManager())
            ->buildSelectBox($sgID, '', 'id');
        self::$selected = '';
        self::$selected = $snapinfileexist;
        $filelist = self::_snapinFileNames(
            $StorageGroup->getMasterStorageNode()->get('snapinfiles'),
            $snapinfileexist
        );
        ob_start();
        array_map(self::$buildSelectBox, $filelist);
        $selectFiles = '<select class='
            . '"snapinfileexist-input cmdlet3 form-control fog-select2" '
            . 'name="snapinfileexist" id="snapinfileexist"'
            // An upload wins over the selector, so the selector applies only
            // while no file is chosen.
            . self::fieldWhen(['snapinfile' => ''], ['snapinfile' => ''])
            . '>'
            . '<option value="">- '
            . _('Please select an option')
            . ' -</option>'
            . ob_get_clean()
            . '</select>';
        $packtypes = '<select class="form-control" '
            . 'name="packtype" id="snapinpack">'
            . '<option value="0"'
            . (
                $packtype == 0 ?
                ' selected' :
                ''
            )
            . '>'
            . _('Normal Snapin')
            . '</option>'
            . '<option value="1"'
            . (
                $packtype > 0 ?
                ' selected' :
                ''
            )
            . '>'
            . _('Snapin Pack')
            . '</option>'
            . '</select>';

        $labelClass = 'col-sm-3 col-form-label';
        $help = self::_packHelp();

        return [
            self::makeLabel(
                $labelClass,
                'snapin',
                _('Snapin Name')
            ) => self::makeInput(
                'form-control snapinname-input',
                'snapin',
                _('Snapin Name'),
                'text',
                'snapin',
                $snapin,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Snapin Description')
            ) => self::makeTextarea(
                'form-control snapindescription-input',
                'description',
                _('Snapin Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'storagegroup',
                _('Storage Group')
            ) => $StorageGroups,
            self::makeLabel(
                $labelClass,
                'snapinpack',
                _('Snapin Type')
            ) => $packtypes . $help['type'],
            self::makeLabel(
                $labelClass . ' d-none',
                'argTypes',
                _('Snapin Template'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'packTypes',
                _('Snapin Pack Template'),
                self::_packWhen('1')
            ) => self::$_template1 . self::$_template2 . $help['template'],
            self::makeLabel(
                $labelClass . ' d-none',
                'snaprw',
                _('Snapin Run With'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'snaprw',
                _('Snapin Pack Run With'),
                self::_packWhen('1')
            ) => self::makeInput(
                'form-control snapinrw-input cmdlet1',
                'rw',
                '',
                'text',
                'snaprw',
                $rw
            ),
            self::makeLabel(
                $labelClass . ' d-none',
                'snaprwa',
                _('Snapin Run With Argument'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'snaprwa',
                _('Snapin Pack Arguments'),
                self::_packWhen('1')
            ) => self::makeInput(
                'form-control snapinrwa-input cmdlet2',
                'rwa',
                '',
                'text',
                'snaprwa',
                $rwa
            ) . $help['packargs'],
            self::makeLabel(
                $labelClass,
                'snapinfile',
                _('Snapin File') . UploadLimit::maxSizeNote()
            ) => '<div class="input-group">'
            . self::makeLabel(
                'btn btn-info',
                'snapinfile',
                _('Browse')
                . self::makeInput(
                    'd-none',
                    'snapinfile',
                    '',
                    'file',
                    'snapinfile',
                    ''
                )
            ) . self::makeInput(
                'form-control filedisp cmdlet3',
                '',
                '',
                'text',
                'snapinfiledisp',
                '',
                false,
                false,
                -1,
                -1,
                '',
                true
            )
            . '</div>',
            (
                count($filelist) > 0 ?
                self::makeLabel(
                    $labelClass,
                    'snapinfileexist',
                    _('Snapin File (exists)')
                ) :
                ''
            ) => (
                count($filelist) > 0 ?
                $selectFiles :
                ''
            ),
            self::makeLabel(
                $labelClass . ' d-none',
                'args',
                _('Snapin Arguments'),
                self::_packWhen('0')
            ) => self::makeInput(
                'form-control snapinargs-input cmdlet4',
                'args',
                '',
                'text',
                'args',
                $args,
                false,
                false,
                -1,
                -1,
                self::_packWhen('0')
            ),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Snapin Enabled')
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
                'checked'
            ),
            self::makeLabel(
                $labelClass,
                'toReplicate',
                _('Snapin Replicate')
            ) => self::makeInput(
                '',
                'toReplicate',
                '',
                'checkbox',
                'toReplicate',
                '',
                false,
                false,
                -1,
                -1,
                'checked'
            ),
            self::makeLabel(
                $labelClass,
                'isHidden',
                _('Snapin Arguments Hidden')
            ) => self::makeInput(
                '',
                'isHidden',
                '',
                'checkbox',
                'isHidden'
            ),
            self::makeLabel(
                $labelClass,
                'beforeSoftware',
                _('Run before software')
            ) => self::makeInput(
                '',
                'beforeSoftware',
                '',
                'checkbox',
                'beforeSoftware'
            )
            . self::_beforeSoftwareHelp(),
            self::makeLabel(
                $labelClass,
                'snapinos',
                _('Run on')
            ) => self::_osSelect(Snapin::cleanOS(filter_input(INPUT_POST, 'os'))),
            self::makeLabel(
                $labelClass,
                'timeout',
                _('Snapin Timeout')
                . '<br/>('
                . _('in seconds')
                . ')'
            ) => self::makeInput(
                'form-control snapintimeout-input',
                'timeout',
                '0',
                'number',
                'timeout',
                $timeout
            ),
            self::makeLabel(
                $labelClass,
                'returnCodes',
                _('Return Codes')
            ) => self::makeTextarea(
                'form-control snapinreturncodes-input',
                'returnCodes',
                "0=success\n1707=success\n3010=reboot\n1641=reboot\n1618=retry",
                'returnCodes',
                $returnCodes,
                false,
                false,
                'rows="5"'
            )
            . '<p class="form-text">'
            // The default comes from Snapin, so the text cannot drift from it.
            . sprintf(
                _(
                    'One per line, code=class. Classes: success, reboot '
                    . '(installed, reboot to finish), retry (try again next '
                    . 'check-in), reboot_rerun (reboot, then run this snapin '
                    . 'again; the Max reboot re-runs field sets how many '
                    . 'times, default %d), failed. Empty uses the '
                    . 'defaults shown; any '
                    . 'code not listed is failed. The defaults are Windows '
                    . 'codes: Linux and macOS keep only the low 8 bits of an '
                    . 'exit status, so list the code the program can return.'
                ),
                Snapin::REBOOT_RERUNS_DEFAULT
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'rerunLimit',
                _('Max reboot re-runs')
                . '<br/>('
                . sprintf(
                    _('%d to %d'),
                    Snapin::REBOOT_RERUNS_MIN,
                    Snapin::REBOOT_RERUNS_MAX
                )
                . ')'
            ) => self::makeInput(
                'form-control snapinrerunlimit-input',
                'rerunLimit',
                (string)Snapin::REBOOT_RERUNS_DEFAULT,
                'number',
                'rerunLimit',
                $rerunLimit,
                false,
                false,
                -1,
                -1,
                'min="' . Snapin::REBOOT_RERUNS_MIN . '" '
                . 'max="' . Snapin::REBOOT_RERUNS_MAX . '"'
            ),
            self::makeLabel(
                $labelClass,
                'noaction',
                _('No Action')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'noaction',
                '',
                false,
                false,
                -1,
                -1,
                'checked'
            ),
            self::makeLabel(
                $labelClass,
                'reboot',
                _('Reboot')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'reboot',
                'reboot'
            ),
            self::makeLabel(
                $labelClass,
                'shutdown',
                _('Shutdown')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'shutdown',
                'shutdown'
            ),
            self::makeLabel(
                $labelClass,
                'snapincmd',
                _('Snapin Command')
                . '<br/>('
                . _('read-only')
                . ')'
            ) => self::makeTextarea(
                'form-control snapincmd',
                'snapincmd',
                '',
                'snapincmd',
                '',
                false,
                false,
                '',
                true
            )
        ];
    }
    /**
     * The form to display when adding a new snapin
     * definition.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'snapin',
            _('Create New Snapin'),
            'SNAPIN_ADD_FIELDS',
            'Snapin',
            null,
            'multipart/form-data'
        );
    }
    /**
     * The form to display when adding a new snapin
     * definition.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'snapin',
            'SNAPIN_ADD_FIELDS',
            'Snapin',
            null,
            'multipart/form-data'
        );
    }
    /**
     * Actually sibmit the creation of the snapin.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('SNAPIN_ADD_POST');

        $serverFault = false;
        $Snapin = null;
        try {
            $Snapin = Snapin::uploadAndCreate($_POST, $_FILES);
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'SNAPIN_ADD_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Snapin added!'),
                    'title' => _('Snapin Create Success')
                ]
            );
        } catch (SnapinSaveException $e) {
            $serverFault = true;
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $hook = 'SNAPIN_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Snapin Create Fail')
                ]
            );
        } catch (DuplicateKey $e) {
            // #2756: plain INSERT create, a taken unique value. The field
            // names, never the value, and a 400 like the name check.
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'SNAPIN_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => _('Add snapin failed!') . ' ' . $e->sentence(),
                    'title' => _('Snapin Create Fail')
                ]
            );
        } catch (SnapinFileProtected $e) {
            // #3910: a snapin in Recently Deleted needs the file.
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $hook = 'SNAPIN_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Snapin Create Fail')
                ]
            );
        } catch (\Exception $e) {
            // Legacy UI behavior: SSH/SFTP RuntimeExceptions and
            // InvalidArgumentException both map to HTTP 400 here.
            // Route::createSnapinWithFile maps them differently.
            // See docs/adr/0001-api-ui-http-status-divergence.md.
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'SNAPIN_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Snapin Create Fail')
                ]
            );
        }
        //header(
        //    'Location: ../management/index.php?node=snapin&sub=edit&id='
        //    . $Snapin->get('id')
        //);
        // Mirrors handleAddPost(): fire the hook, then attach the created
        // object so a caller can act on the result without a second request.
        // This endpoint is hand-rolled rather than using that helper (the file
        // upload does not fit the closure), so the behavior is repeated here
        // deliberately -- a create should answer the same way whichever
        // scaffold built it.
        $args = [
            'Snapin' => &$Snapin,
            'hook' => &$hook,
            'code' => &$code,
            'msg' => &$msg,
            'serverFault' => &$serverFault
        ];
        self::$HookManager->processEvent($hook, $args);
        $msg = self::attachCreatedObject($msg, $Snapin);
        $this->jsonSend($code, $msg);
    }
    /**
     * Display snapin general edit elements.
     *
     * @return void
     */
    public function snapinGeneral()
    {
        $snapin = (
            filter_input(INPUT_POST, 'snapin') ?:
            $this->obj->get('name')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            $this->obj->get('description')
        );
        $packtype = (
            (int)filter_input(INPUT_POST, 'packtype') ?:
            $this->obj->get('packtype')
        );
        $snapinfileexists = basename(
            (string)filter_input(INPUT_POST, 'snapinfileexist') ?:
            $this->obj->get('file')
        );
        $rw = (
            filter_input(INPUT_POST, 'rw') ?:
            $this->obj->get('runWith')
        );
        $rwa = (
            filter_input(INPUT_POST, 'rwa') ?:
            $this->obj->get('runWithArgs')
        );
        $protected = (
            (int)isset($_POST['protected']) ?:
            $this->obj->get('protected')
        );
        $toReplicate = (
            (int)isset($_POST['toReplicate']) ?:
            $this->obj->get('toReplicate')
        );
        $isEnabled = (
            (int)isset($_POST['isEnabled']) ?:
            $this->obj->get('isEnabled')
        );
        $isHidden = (
            (int)isset($_POST['isHidden']) ?:
            $this->obj->get('hide')
        );
        $beforeSoftware = (
            (int)isset($_POST['beforeSoftware']) ?:
            $this->obj->get('beforeSoftware')
        );
        $isbefore = ($beforeSoftware ? 'checked' : '');
        $postedOS = filter_input(INPUT_POST, 'os');
        $snapinOS = null !== $postedOS
            ? Snapin::cleanOS($postedOS)
            : (string)$this->obj->get('os');
        $ishid = ($isHidden ? 'checked' : '');
        $isprot = ($protected ? 'checked' : '');
        $isen = ($isEnabled ? 'checked' : '');
        $isrep = ($toReplicate ? 'checked' : '');
        $action = filter_input(INPUT_POST, 'action');
        if (!$action) {
            $action = (
                $this->obj->get('shutdown') ?
                'shutdown' : (
                    $this->obj->get('reboot') ?
                    'reboot' :
                    ''
                )
            );
        }
        $reboot = $shutdown = $noaction = '';
        switch ($action) {
            case 'reboot':
                $reboot = 'checked';
                break;
            case 'shutdown':
                $shutdown = 'checked';
                break;
            default:
                $noaction = 'checked';
        }
        $args = (
            filter_input(INPUT_POST, 'args') ?:
            $this->obj->get('args')
        );
        $timeout = (
            filter_input(INPUT_POST, 'timeout') ?:
            $this->obj->get('timeout')
        );
        $returnCodes = (
            filter_input(INPUT_POST, 'returnCodes') ?:
            $this->obj->get('returnCodes')
        );
        $rerunLimit = (
            filter_input(INPUT_POST, 'rerunLimit') ?:
            $this->obj->get('rerunLimit') ?:
            Snapin::REBOOT_RERUNS_DEFAULT
        );

        list($fileOptions, $fileCount) = $this->_snapinFileOptions(
            $snapinfileexists
        );
        // The selector applies while no upload is chosen and the storage node
        // holds a file. The span states how many it holds.
        $fileWhen = ['snapinfile' => '', 'snapinfilecount' => ['min' => 1]];
        $selectFiles = '<select class='
            . '"snapinfileexist-input cmdlet3 form-control fog-select2" '
            . 'name="snapinfileexist" id="snapinfileexist"'
            . self::fogField('file')
            . self::fieldWhen($fileWhen, $fileWhen)
            . '>'
            . $fileOptions
            . '</select>'
            . '<span id="snapinfilecount" class="d-none" data-value="'
            . (int)$fileCount
            . '"></span>';

        $packtypes = '<select class="form-control" '
            . 'name="packtype" id="snapinpack"'
            . self::fogField('packtype')
            . '>'
            . '<option value="0"'
            . (
                $packtype == 0 ?
                ' selected' :
                ''
            )
            . '>'
            . _('Normal Snapin')
            . '</option>'
            . '<option value="1"'
            . (
                $packtype > 0 ?
                ' selected' :
                ''
            )
            . '>'
            . _('Snapin Pack')
            . '</option>'
            . '</select>';

        $labelClass = 'col-sm-3 col-form-label';
        $help = self::_packHelp();

        $fields = [
            self::makeLabel(
                $labelClass,
                'snapin',
                _('Snapin Name')
            ) => self::makeInput(
                'form-control snapinname-input',
                'snapin',
                _('Snapin Name'),
                'text',
                'snapin',
                $snapin,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Snapin Description')
            ) => self::makeTextarea(
                'form-control snapindescription-input',
                'description',
                _('Snapin Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'snapinpack',
                _('Snapin Type')
            ) => $packtypes . $help['type'],
            // The template picker only pre-fills the command fields in the
            // browser; it writes no column, so it opts out.
            self::makeLabel(
                $labelClass . ' d-none',
                'argTypes',
                _('Snapin Template'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'packTypes',
                _('Snapin Pack Template'),
                self::_packWhen('1')
            ) => self::_argTypesSelect(self::fogNoField())
            . self::$_template2 . $help['template'],
            self::makeLabel(
                $labelClass . ' d-none',
                'snaprw',
                _('Snapin Run With'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'snaprw',
                _('Snapin Pack Run With'),
                self::_packWhen('1')
            ) => self::makeInput(
                'form-control snapinrw-input cmdlet1',
                'rw',
                '',
                'text',
                'snaprw',
                $rw,
                false,
                false,
                -1,
                -1,
                self::fogField('runWith')
            ),
            self::makeLabel(
                $labelClass . ' d-none',
                'snaprwa',
                _('Snapin Run With Argument'),
                self::_packWhen('0')
            )
            . self::makeLabel(
                $labelClass . ' d-none',
                'snaprwa',
                _('Snapin Pack Arguments'),
                self::_packWhen('1')
            ) => self::makeInput(
                'form-control snapinrwa-input cmdlet2',
                'rwa',
                '',
                'text',
                'snaprwa',
                $rwa,
                false,
                false,
                -1,
                -1,
                self::fogField('runWithArgs')
            ) . $help['packargs'],
            // The upload is a file, not a column: the post turns it into the
            // file name, the hash and the size, so it opts out.
            self::makeLabel(
                $labelClass,
                'snapinfile',
                _('Snapin File') . UploadLimit::maxSizeNote()
            ) => '<div class="input-group">'
            . self::makeLabel(
                'btn btn-info',
                'snapinfile',
                _('Browse')
                . self::makeInput(
                    'd-none',
                    'snapinfile',
                    '',
                    'file',
                    'snapinfile',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
            ) . self::makeInput(
                'form-control filedisp cmdlet3',
                '',
                '',
                'text',
                'snapinfiledisp',
                '',
                false,
                false,
                -1,
                -1,
                // No name, so it posts nothing.
                self::fogNoField(),
                true
            )
            . '</div>',
            // Always rendered, so a refresh after an upload has a selector to
            // fill. Its rule hides the row while it holds no files.
            self::makeLabel(
                $labelClass,
                'snapinfileexist',
                _('Snapin File (exists)')
            ) => $selectFiles,
            self::makeLabel(
                $labelClass . ' d-none',
                'args',
                _('Snapin Arguments'),
                self::_packWhen('0')
            ) => self::makeInput(
                'form-control snapinargs-input cmdlet4',
                'args',
                '',
                'text',
                'args',
                $args,
                false,
                false,
                -1,
                -1,
                self::fogField('args') . self::_packWhen('0')
            ),
            self::makeLabel(
                $labelClass,
                'protected',
                _('Snapin Protected')
            ) => self::makeInput(
                '',
                'protected',
                '',
                'checkbox',
                'protected',
                '',
                false,
                false,
                -1,
                -1,
                $isprot . self::fogField('protected')
            ),
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Snapin Enabled')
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
                $isen . self::fogField('isEnabled')
            ),
            self::makeLabel(
                $labelClass,
                'allowRemotePull',
                _('Allow remote snapin pull')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'snapin-allow-remote-pull-info',
                    _('Another FOG server whose token has the snapin transfer permission can download this file.')
                )
            ) => self::makeInput(
                '',
                'allowRemotePull',
                '',
                'checkbox',
                'allowRemotePull',
                '',
                false,
                false,
                -1,
                -1,
                ($this->obj->get('allowRemotePull') ? 'checked' : '') . self::fogField('allowRemotePull')
            ),
            self::makeLabel(
                $labelClass,
                'toReplicate',
                _('Snapin Replicate')
            ) => self::makeInput(
                '',
                'toReplicate',
                '',
                'checkbox',
                'toReplicate',
                '',
                false,
                false,
                -1,
                -1,
                $isrep . self::fogField('toReplicate')
            ),
            self::makeLabel(
                $labelClass,
                'isHidden',
                _('Snapin Arguments Hidden')
            ) => self::makeInput(
                '',
                'isHidden',
                '',
                'checkbox',
                'isHidden',
                '',
                false,
                false,
                -1,
                -1,
                $ishid . self::fogField('hide')
            ),
            self::makeLabel(
                $labelClass,
                'beforeSoftware',
                _('Run before software')
            ) => self::makeInput(
                '',
                'beforeSoftware',
                '',
                'checkbox',
                'beforeSoftware',
                '',
                false,
                false,
                -1,
                -1,
                $isbefore . self::fogField('beforeSoftware')
            )
            . self::_beforeSoftwareHelp(),
            self::makeLabel(
                $labelClass,
                'snapinos',
                _('Run on')
            ) => self::_osSelect($snapinOS, self::fogField('os')),
            self::makeLabel(
                $labelClass,
                'timeout',
                _('Snapin Timeout')
                . '<br/>('
                . _('in seconds')
                . ')'
            ) => self::makeInput(
                'form-control snapintimeout-input',
                'timeout',
                '0',
                'number',
                'timeout',
                $timeout,
                false,
                false,
                -1,
                -1,
                self::fogField('timeout')
            ),
            self::makeLabel(
                $labelClass,
                'returnCodes',
                _('Return Codes')
            ) => self::makeTextarea(
                'form-control snapinreturncodes-input',
                'returnCodes',
                "0=success\n1707=success\n3010=reboot\n1641=reboot\n1618=retry",
                'returnCodes',
                $returnCodes,
                false,
                false,
                'rows="5"' . self::fogField('returnCodes')
            )
            . '<p class="form-text">'
            // The default comes from Snapin, so the text cannot drift from it.
            . sprintf(
                _(
                    'One per line, code=class. Classes: success, reboot '
                    . '(installed, reboot to finish), retry (try again next '
                    . 'check-in), reboot_rerun (reboot, then run this snapin '
                    . 'again; the Max reboot re-runs field sets how many '
                    . 'times, default %d), failed. Empty uses the '
                    . 'defaults shown; any '
                    . 'code not listed is failed. The defaults are Windows '
                    . 'codes: Linux and macOS keep only the low 8 bits of an '
                    . 'exit status, so list the code the program can return.'
                ),
                Snapin::REBOOT_RERUNS_DEFAULT
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'rerunLimit',
                _('Max reboot re-runs')
                . '<br/>('
                . sprintf(
                    _('%d to %d'),
                    Snapin::REBOOT_RERUNS_MIN,
                    Snapin::REBOOT_RERUNS_MAX
                )
                . ')'
            ) => self::makeInput(
                'form-control snapinrerunlimit-input',
                'rerunLimit',
                (string)Snapin::REBOOT_RERUNS_DEFAULT,
                'number',
                'rerunLimit',
                $rerunLimit,
                false,
                false,
                -1,
                -1,
                'min="' . Snapin::REBOOT_RERUNS_MIN . '" '
                . 'max="' . Snapin::REBOOT_RERUNS_MAX . '"'
                . self::fogField('rerunLimit')
            ),
            // The action radios set two columns, reboot and shutdown, so
            // they opt out.
            self::makeLabel(
                $labelClass,
                'noaction',
                _('No Action')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'noaction',
                '',
                false,
                false,
                -1,
                -1,
                $noaction . self::fogNoField()
            ),
            self::makeLabel(
                $labelClass,
                'reboot',
                _('Reboot')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'reboot',
                'reboot',
                false,
                false,
                -1,
                -1,
                $reboot . self::fogNoField()
            ),
            self::makeLabel(
                $labelClass,
                'shutdown',
                _('Shutdown')
            ) => self::makeInput(
                '',
                'action',
                '',
                'radio',
                'shutdown',
                'shutdown',
                false,
                false,
                -1,
                -1,
                $shutdown . self::fogNoField()
            ),
            // A read-only display of the built command: it writes no column.
            self::makeLabel(
                $labelClass,
                'snapincmd',
                _('Snapin Command')
                . '<br/>('
                . _('read-only')
                . ')'
            ) => self::makeTextarea(
                'form-control snapincmd',
                'snapincmd',
                '',
                'snapincmd',
                '',
                false,
                false,
                self::fogNoField(),
                true
            )
        ];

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
            'SNAPIN_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Snapin' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm(
            'snapin',
            $rendered,
            $buttons,
            'multipart/form-data'
        );
    }
    /**
     * Snapin General Post
     *
     * An upload is left pending, with the SSH session open: editPost() must
     * call _finishSnapinUpload() after save() succeeds, or
     * _abandonSnapinUpload() when it does not (#2774).
     *
     * @return void
     */
    public function snapinGeneralPost()
    {
        self::checkAuthAndCSRF();
        $snapin = trim((string)filter_input(INPUT_POST, 'snapin'));
        $description = trim((string)filter_input(INPUT_POST, 'description'));
        $packtype = trim((string)filter_input(INPUT_POST, 'packtype'));
        $runWith = trim((string)filter_input(INPUT_POST, 'rw'));
        $runWithArgs = trim((string)filter_input(INPUT_POST, 'rwa'));
        $snapinfile = basename(
            trim((string)filter_input(INPUT_POST, 'snapinfileexist'))
        );
        $uploadfile = basename(
            trim($_FILES['snapinfile']['name'])
        );
        if ($uploadfile) {
            $snapinfile = $uploadfile;
        }
        // PHP names a file it refused (over upload_max_filesize) but stores
        // nothing, so the error is checked before the name is used (#3662).
        $error = (int)($_FILES['snapinfile']['error'] ?? UPLOAD_ERR_NO_FILE);
        if (UPLOAD_ERR_OK !== $error && UPLOAD_ERR_NO_FILE !== $error) {
            throw new \InvalidArgumentException(
                UploadLimit::errorMessage($error, _('Snapin File'))
            );
        }
        $protected = (int)isset($_POST['protected']);
        $isEnabled = (int)isset($_POST['isEnabled']);
        $toReplicate = (int)isset($_POST['toReplicate']);
        $hide = (int)isset($_POST['isHidden']);
        $beforeSoftware = (int)isset($_POST['beforeSoftware']);
        $snapinOS = Snapin::cleanOS(filter_input(INPUT_POST, 'os'));
        $timeout = trim((string)filter_input(INPUT_POST, 'timeout'));
        $returnCodes = trim((string)filter_input(INPUT_POST, 'returnCodes'));
        // Same check as the create and the REST paths; a bad value reaches
        // the page's own error path like any other validation error.
        $rerunLimit = Snapin::parseRerunLimit(
            filter_input(INPUT_POST, 'rerunLimit')
        );
        $action = trim((string)filter_input(INPUT_POST, 'action'));
        $args = trim((string)filter_input(INPUT_POST, 'args'));

        $exists = (new SnapinManager())
            ->exists($snapin);
        if ($snapin != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A snapin already exists with this name!')
            );
        }
        if (!$snapinfile) {
            throw new \Exception(
                sprintf(
                    '%s, %s, %s!',
                    _('A file'),
                    _('either already selected or uploaded'),
                    _('must be specified')
                )
            );
        }
        // Same chokepoint as Snapin::uploadAndCreate() -- rejects the
        // reserved 'ssl' pattern and the '.'/'..' names that used to
        // point $dest at the snapin directory itself (035 / 2.3.1).
        // Throws InvalidArgumentException, which handleEditPost's
        // catch (Exception) already surfaces to the user.
        $snapinfile = Snapin::sanitizeSnapinFileName($snapinfile);
        $StorageNode = $this
            ->obj
            ->getStorageGroup()
            ->getMasterStorageNode();
        $src = sprintf(
            '%s/%s',
            dirname($_FILES['snapinfile']['tmp_name']),
            basename($_FILES['snapinfile']['tmp_name'])
        );
        set_time_limit(0);
        if ($uploadfile && file_exists($src)) {
            $hash = hash_file('sha512', $src);
            $size = self::getFilesize($src);
        } else {
            if ($snapinfile == $this->obj->get('file')) {
                $hash = $this->obj->get('hash');
                $size = $this->obj->get('size');
            } else {
                $hash = '';
                $size = 0;
            }
        }
        $destpath = sprintf(
            '/%s',
            trim(
                $StorageNode->get('snapinpath'),
                '/'
            )
        );
        $dest = $destpath . '/' . $snapinfile;
        if ($uploadfile) {
            // Scorecard row 62, edit page (row 22's rule): another snapin that names this
            // file in this group owns the bytes at $dest, and the rename
            // below would destroy them. Refuse before any node call, as the
            // 409 a unique key gives. This snapin may re-upload its own name,
            // unless a snapin in Recently Deleted needs that file (#3910).
            $group = (int)$this->obj->getStorageGroup()->get('id');
            $assertFileFree = function () use ($snapinfile, $group, $StorageNode): void {
                Snapin::assertFileFree(
                    $snapinfile,
                    $group,
                    $StorageNode,
                    'file',
                    (int)$this->obj->get('id')
                );
            };
            $assertFileFree();
            // * We must remove the prexisting file to overwrite
            // * So the only way is to phsyically delete it
            // * unforutnately.
            self::$FOGSSH->username = $StorageNode->get('user');
            self::$FOGSSH->password = $StorageNode->get('pass');
            self::$FOGSSH->host = $StorageNode->get('ip');
            // The node's own ssh port, not only FOG_SSH_PORT (forum 18303).
            if (!self::$FOGSSH->connect('', $StorageNode->sshPort())) {
                throw new \Exception(
                    sprintf(
                        '%s: %s: %s',
                        _('Storage Node'),
                        $StorageNode->get('ip'),
                        self::$FOGSSH->failureText(_('SSH Connection has failed') . '.')
                    )
                );
            }
            self::$FOGSSH->sftp();
            $rdir = $StorageNode->get('snapinpath');
            if (!self::$FOGSSH->exists($rdir)) {
                if (false === self::$FOGSSH->sftp_mkdir($rdir)) {
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        _('Failed to add snapin')
                        . ' ' . $rdir . ' '
                        . _('does not exist and cannot be created')
                    );
                }
            }
            // Two-phase upload (#2774). save() can still refuse this edit
            // (EditConflict, a 409 thrown before any write) or fail, so
            // nothing here may touch the node's current file or the delete
            // queue. The upload goes to a temporary name beside $dest and
            // the SSH session stays open. editPost() finishes the upload
            // (_finishSnapinUpload) after save() succeeds, or removes the
            // temporary file (_abandonSnapinUpload) when it does not. Same
            // order as StorageNode's _makeSoleMaster and Ipxe's
            // _makeSoleDefault (GH-1830): write the row, then the side
            // effects.
            //
            // The existing $dest is moved aside, not deleted, so a refused
            // save can put it back. A failure to move it throws here, before
            // any row write, so the row and the node stay consistent.
            $rand = bin2hex(random_bytes(6));
            $tmp = $dest . '.fogupload-' . $rand;
            $aside = null;
            try {
                Snapin::assertNotFolder($dest);
                self::$FOGSSH->put($src, $tmp);
                // The transfer can take minutes, so ask again: a remote pick
                // or another create can take the name in that time (#3089).
                // The file at $dest is then not this snapin's, so it must not
                // move aside.
                $assertFileFree();
                Snapin::takeBackDeletes([$snapinfile], $group, $StorageNode);
            } catch (\Throwable $e) {
                try {
                    self::$FOGSSH->unlinkFile($tmp);
                } catch (\Throwable $ignored) {
                }
                self::$FOGSSH->disconnect();
                throw $e;
            }
            if (self::$FOGSSH->exists($dest)) {
                $aside = $dest . '.fogold-' . $rand;
                if (!self::$FOGSSH->sftp_rename($dest, $aside)) {
                    self::$FOGSSH->unlinkFile($tmp);
                    self::$FOGSSH->disconnect();
                    throw new \Exception(
                        _('Failed to move the existing snapin file aside')
                        . ': ' . $dest
                    );
                }
            }
            $this->_pendingSnapinFile = [
                'tmp' => $tmp,
                'dest' => $dest,
                'old' => $aside,
                'file' => $snapinfile,
                'group' => $group,
                'node' => $StorageNode,
                'oldfile' => $this->obj->get('file'),
                'nameChanged' => $snapinfile != $this->obj->get('file'),
                'storagegroups' => $this->obj->get('storagegroups')
            ];
        }
        $this->obj
            ->set('name', $snapin)
            ->set('description', $description)
            ->set('packtype', $packtype)
            ->set('file', $snapinfile)
            ->set('args', $args)
            ->set('hash', $hash)
            ->set('size', $size)
            ->set('reboot', $action == 'reboot')
            ->set('shutdown', $action == 'shutdown')
            ->set('runWith', $runWith)
            ->set('runWithArgs', $runWithArgs)
            ->set('protected', $protected)
            ->set('isEnabled', $isEnabled)
            ->set('allowRemotePull', (int)isset($_POST['allowRemotePull']))
            ->set('toReplicate', $toReplicate)
            ->set('hide', $hide)
            ->set('beforeSoftware', $beforeSoftware)
            ->set('os', $snapinOS)
            ->set('timeout', $timeout)
            ->set('returnCodes', $returnCodes)
            ->set('rerunLimit', $rerunLimit);
    }
    /**
     * Display snapin storage groups.
     *
     * @return void
     */
    public function snapinStoragegroups()
    {
        // Storage Group Associations
        $this->renderAssocTab(
            'snapin-storagegroup',
            _('Snapin Storage Group Associations'),
            _('Storage Group Name'),
            'storagegroup',
            'btn btn-primary float-end'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'snapin-storagegroup',
                $this->obj->get('id')
            )
            . '" ';

        // Primary Storage Group
        $buttons = self::makeButton(
            'snapin-storagegroup-primary-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-info card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Snapin Primary Storage Group');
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
     * Snapin storage groups post.
     *
     * @return void
     */
    public function snapinStoragegroupPost()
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
            $primary = filter_input(
                INPUT_POST,
                'primary'
            );
            $storagegroups = array_diff(
                $this->obj->get('storagegroups'),
                [$primary]
            );
            (new SnapinGroupAssociationManager())->update(
                [
                    'snapinID' => $this->obj->get('id'),
                    'storagegroupID' => $storagegroups,
                    'primary' => '1'
                ],
                '',
                ['primary' => '0']
            );
            if ($primary) {
                (new SnapinGroupAssociationManager())->update(
                    [
                        'snapinID' => $this->obj->get('id'),
                        'storagegroupID' => $primary,
                        'primary' => ['0', '']
                    ],
                    '',
                    ['primary' => 1]
                );
            }
        }
    }
    /**
     * Present the hosts list.
     *
     * @return void
     */
    public function snapinHosts()
    {
        $this->renderAssocTab(
            'snapin-host',
            _('Snapin Host Associations'),
            _('Host Name'),
            'host'
        );
    }
    /**
     * Update host.
     *
     * @return void
     */
    public function snapinHostPost()
    {
        $this->assocPost('addHost', 'removeHost');
    }
    /**
     * Edit this snapin
     *
     * @return void
     */
    public function edit()
    {
        $this->notes = [
            _('Snapin') => $this->obj->get('name'),
            _('File') => $this->obj->get('file'),
            _('Filesize') => self::formatByteSize($this->obj->get('size'))
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value.
        $this->noteSources = [
            _('Snapin') => '#snapin'
        ];
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'snapin-general',
            'generator' => function () {
                $this->snapinGeneral();
            }
        ];

        // Associations
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Hosts'),
                        'id' => 'snapin-host',
                        'generator' => function () {
                            $this->snapinHosts();
                        }
                    ],
                    [
                        'name' => _('Storage Groups'),
                        'id' => 'snapin-storagegroup',
                        'generator' => function () {
                            $this->snapinStoragegroups();
                        }
                    ]
                ]
            ]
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
            'Snapin',
            'SNAPIN_EDIT',
            _('Snapin updated!'),
            _('Snapin Update Success'),
            _('Snapin Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'snapin-general':
                        $this->snapinGeneralPost();
                        break;
                    case 'snapin-storagegroup':
                        $loaded = $this->obj;
                        StoragePools::writePlaces([(int)$loaded->get('id')], function () use ($loaded): void {
                            // A run after a deadlock starts from what was read.
                            $this->obj = clone $loaded;
                            $this->snapinStoragegroupPost();
                            if (!$this->obj->save()) {
                                throw new ServerFault(_('Snapin update failed!'));
                            }
                        }, 'snapin');
                        return;
                    case 'snapin-host':
                        $this->snapinHostPost();
                }
                $saved = false;
                try {
                    $saved = $this->obj->save();
                } finally {
                    // A refused save (EditConflict) or a failed one leaves
                    // the node's file alone (#2774). The exception, if any,
                    // continues unchanged.
                    if (!$saved) {
                        $this->_abandonSnapinUpload();
                    }
                }
                if (!$saved) {
                    $serverFault = true;
                    throw new \Exception(_('Snapin update failed!'));
                }
                // The row is saved; a failure placing the file on the node
                // is the server's fault, not the request's (500, not 400).
                $serverFault = true;
                $this->_finishSnapinUpload();
                $serverFault = false;
            }
        );
    }
    /**
     * Move a pending upload into place after save() succeeded (#2774).
     *
     * Renames the temporary file to its place, drops the moved-aside
     * original, and queues the old file for deletion when the name changed
     * and no other snapin uses it.
     *
     * @throws \Exception
     *
     * @return void
     */
    private function _finishSnapinUpload()
    {
        if (null === $this->_pendingSnapinFile) {
            return;
        }
        $pending = $this->_pendingSnapinFile;
        $this->_pendingSnapinFile = null;
        $tmp = $pending['tmp'];
        $dest = $pending['dest'];
        try {
            // Another row can name the file since the last check. The file
            // moved aside is then that row's, so it goes back and is not
            // deleted (#3089).
            $taken = Snapin::fileNamedAtLocation(
                $pending['file'],
                $pending['group'],
                $pending['node'],
                (int)$this->obj->get('id')
            );
            if ($taken || !self::$FOGSSH->sftp_rename($tmp, $dest)) {
                // Put the original back; the row is saved, so the failure
                // is still reported, naming the uploaded file -- and the
                // original too, if putting it back failed as well.
                // One whole-sentence msgid per case, with numbered
                // placeholders, so a translator can place each path (#2827).
                if (null !== $pending['old']
                    && !self::$FOGSSH->sftp_rename($pending['old'], $dest)
                ) {
                    throw new \Exception(
                        sprintf(
                            _(
                                'Failed to move the uploaded snapin file into place. '
                                . 'It remains at: %1$s. The original file remains at: %2$s'
                            ),
                            $tmp,
                            $pending['old']
                        )
                    );
                }
                throw new \Exception(
                    sprintf(
                        _('Failed to move the uploaded snapin file into place. It remains at: %s'),
                        $tmp
                    )
                );
            }
            if (null !== $pending['old']) {
                // The moved-aside original; a failure leaves a stray file
                // only.
                self::$FOGSSH->unlinkFile($pending['old']);
            }
        } finally {
            self::$FOGSSH->disconnect();
        }
        if (!$pending['nameChanged']) {
            return;
        }
        // * At least here we can queue it
        // * So it could be stopped before
        // * Its actually deleted.
        $othersnapins = Route::getList(
            'snapin',
            ['file' => $pending['oldfile']]
        );
        $otherfiles = [];
        foreach ($othersnapins as $osnapin) {
            if ($osnapin->id == $this->obj->get('id')) {
                continue;
            }
            $otherfiles[] = $osnapin->file;
        }
        if (count($otherfiles ?: []) > 0) {
            return;
        }
        $insert_fields = [
            'path',
            'pathtype',
            'createdTime',
            'stateID',
            'createdBy',
            'storagegroupID'
        ];
        $insert_values = [];
        foreach ($pending['storagegroups'] as $storagegroupID) {
            $insert_values[] = [
                $pending['oldfile'],
                'Snapin',
                self::storageNow(),
                self::getQueuedState(),
                self::$FOGUser->get('name'),
                $storagegroupID
            ];
        }
        (new FileDeleteQueueManager())->insertBatch(
            $insert_fields,
            $insert_values
        );
    }
    /**
     * Remove a pending upload's temporary file and put the moved-aside
     * original back after a refused or failed save (#2774). The save's own
     * outcome is what the caller reports; a failure to put the original
     * back is logged with the path the file remains at.
     *
     * @return void
     */
    private function _abandonSnapinUpload()
    {
        if (null === $this->_pendingSnapinFile) {
            return;
        }
        $pending = $this->_pendingSnapinFile;
        $this->_pendingSnapinFile = null;
        try {
            self::$FOGSSH->unlinkFile($pending['tmp']);
        } catch (\Throwable $e) {
        }
        // The caller reports the save's own outcome (a 409 or a failure),
        // so a failure to put the original back cannot ride that response.
        // It is logged instead, naming where the original file now sits,
        // because the row still names $dest.
        $restored = true;
        try {
            if (null !== $pending['old']) {
                $restored = (bool)self::$FOGSSH->sftp_rename(
                    $pending['old'],
                    $pending['dest']
                );
            }
        } catch (\Throwable $e) {
            $restored = false;
        }
        // error_log(), not self::error(): that is gated on FOG_LOG_ERROR,
        // which is off by default, so the line would be dropped on a stock
        // install -- the case it exists to report. Same reason as the
        // listener-skip log in FOGBase.
        if (!$restored) {
            error_log(
                sprintf(
                    'FOG: snapin edit refused, and the original file could not'
                    . ' be put back: it remains at %s, expected at %s',
                    $pending['old'],
                    $pending['dest']
                )
            );
        }
        self::$FOGSSH->disconnect();
    }
    /**
     * Presents the storage groups list table.
     *
     * @return void
     */
    public function getStoragegroupsList()
    {
        $join = [
            'LEFT OUTER JOIN `snapinGroupAssoc` ON '
            . "`nfsGroups`.`ngID` = `snapinGroupAssoc`.`sgaStorageGroupID`"
            . "AND `snapinGroupAssoc`.`sgaSnapinID` = '" . $this->obj->get('id') . "'"
        ];
        $columns[] = [
            'db' => 'sgaStorageGroupID',
            'dt' => 'origID'
        ];
        $columns[] = [
            'db' => 'sgaPrimary',
            'dt' => 'primary'
        ];
        $columns[] = [
            'db' => 'snapinAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        return $this->obj->getItemsList(
            'storagegroup',
            'snapingroupassociation',
            $join,
            '',
            $columns
        );
    }
    /**
     * Snapin -> host membership list
     *
     * @return void
     */
    public function getHostsList()
    {
        return $this->assocItemsList(
            'host',
            'snapinassociation',
            'snapinAssoc',
            '`hosts`.`hostID`',
            '`snapinAssoc`.`saHostID`',
            '`snapinAssoc`.`saSnapinID`',
            [
                [
                    'db' => 'snapinAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Gets the storage group selector for setting primary storage groups.
     *
     * @return string
     */
    public function getSnapinPrimaryStoragegroups()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $storagegroupsAssigned = Route::getIds(
            'snapingroupassociation',
            ['snapinID' => $this->obj->get('id')],
            'storagegroupID'
        );
        if (!count($storagegroupsAssigned ?: [])) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'content' => _('No storagegroups assigned to this snapin'),
                    'disablebtn' => true
                ]
            ));
        }
        // getNames(): names() answers with its rows under a `data`
        // envelope, and this wants the rows.
        $storagegroupNames = Route::getNames(
            'storagegroup',
            ['id' => $storagegroupsAssigned]
        );
        foreach ($storagegroupNames as &$storagegroup) {
            $storagegroups[$storagegroup->id] = $storagegroup->name;
            unset($storagegroup);
        }
        unset($storagegroupNames);
        $primarystoragegroup = Route::getIds(
            'snapingroupassociation',
            [
                'snapinID' => $this->obj->get('id'),
                'primary' => '1'
            ],
            'storagegroupID'
        );
        $primarystoragegroup = array_shift($primarystoragegroup);
        $storagegroupSelector = self::selectForm(
            'storagegroup',
            $storagegroups,
            $primarystoragegroup,
            true,
            '',
            true
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $storagegroupSelector,
                'disablebtn' => false
            ]
        ));
    }
    /**
     * Gets the "Snapin File (exists)" options, re-read from the storage node.
     *
     * The general tab calls this after a save, so a file it just uploaded
     * shows in the list, selected, without a page reload.
     *
     * @return void
     */
    public function getSnapinFileSelector()
    {
        header('Content-type: application/json');
        list($options, $count) = $this->_snapinFileOptions(
            basename((string)$this->obj->get('file'))
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $options,
                'count' => $count
            ]
        ));
    }
    /**
     * The file names that a snapin file menu offers.
     *
     * An offline node gives no list ('' and not an array). The selected file
     * is then the only option, so that the snapin can still be saved.
     *
     * @param mixed  $files    What the node answered for 'snapinfiles'.
     * @param string $selected The file name the menu has selected.
     *
     * @return array
     */
    private static function _snapinFileNames($files, $selected)
    {
        $files = array_unique(
            array_filter(is_array($files) ? $files : [$selected])
        );
        natcasesort($files);
        return array_values($files);
    }
    /**
     * Builds the "Snapin File (exists)" options from the master storage node.
     *
     * Shared by the general tab and getSnapinFileSelector(), so the list the
     * page draws and the list it refreshes after an upload cannot drift.
     *
     * @param string $selected The file name to mark selected.
     *
     * @return array [string $options, int $count]
     */
    private function _snapinFileOptions($selected)
    {
        self::$selected = $selected;
        $filelist = self::_snapinFileNames(
            $this
                ->obj
                ->getStorageGroup()
                ->getMasterStorageNode()
                ->get('snapinfiles'),
            $selected
        );
        ob_start();
        array_map(self::$buildSelectBox, $filelist);
        return [
            '<option value="">- '
            . _('Please select an option')
            . ' -</option>'
            . ob_get_clean(),
            count($filelist)
        ];
    }

    /**
     * How many snapins the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_SNAPIN_ROWS = 200;

    /**
     * How many runs the Overview's recent runs card lists.
     *
     * @var int
     */
    const OVERVIEW_RECENT_RUNS = 10;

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
     * Sets Enabled or Replicate of the posted snapins. See
     * FOGPagePost::postItemSwitch().
     *
     * @return void
     */
    public function itemswitchPost()
    {
        $this->postItemSwitch();
    }
    /**
     * The four buttons of the list that set Enabled and Replicate (#3843).
     *
     * FOGPage::process() draws them for a user whose post is accepted. Static,
     * as massEditActions(): a public method that is not static is a sub.
     *
     * @return array ['button' => string, 'modal' => string]
     */
    public static function itemSwitchActions()
    {
        return ['button' => self::itemSwitchButtons(), 'modal' => ''];
    }
    /**
     * Snapins -> Overview: the snapins on the left, one snapin's summary on
     * the right. The shape of Images -> Overview (#2399).
     *
     * The page needs snapin.view, as List All Snapins does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with snapin N selected. The host counts and runs are site-scoped.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Snapins Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // The shell is shared with the other Overview pages; the selected
        // snapin's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'snapins',
                'node' => 'snapin',
                'listSub' => 'getOverviewSnapins',
                'itemsKey' => 'snapins',
                'badgeKey' => 'hosts',
                'selected' => $selected,
                'listTitle' => _('Snapins'),
                'searchLabel' => _('Search snapins'),
                'emptyText' => _('Select a snapin to see its summary.'),
                'i18n' => [
                    'noItems' => _('No snapin matches.'),
                    'more' => _('Showing the first %d snapins. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this snapin.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every
        // selection. The list the Hosts Assigned count opens.
        echo self::overviewListModal(['host']);
    }

    /**
     * One snapin's summary, as an HTML fragment for the Overview page.
     *
     * The markup ships with empty placeholders. fog.snapin.overview.js fills
     * it from getOverview() every 10 seconds.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        $snapinID = (int)$this->obj->get('id');
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'noGroups' => _('No storage group is assigned to this snapin.'),
            'noActivity' => sprintf(
                _('No snapin run in the last %d days.'),
                self::OVERVIEW_CHART_DAYS
            ),
            'noRun' => _('None in the last year'),
            'noRate' => _('No runs'),
            'noRecent' => _('No run has completed on a host you can see.'),
            'primary' => _('Primary'),
            'enabledOn' => _('This snapin is enabled.'),
            'enabledOff' => _('This snapin is disabled. FOG starts no new copy of it.'),
            'replicateOn' => _('Replicated to the other nodes of the group.'),
            'replicateOff' => _('Not replicated: Replicate is off for this snapin.')
        ];
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=snapin&sub=edit&id=' . $snapinID . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        echo '<div id="snapin-overview-card" data-snapin-id="' . $snapinID
            . '" data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        echo self::renderStatTiles(
            [
                [
                    'id' => 'snapin-overview-tile-hosts',
                    'value' => '—',
                    'label' => _('Hosts Assigned')
                ],
                [
                    'id' => 'snapin-overview-tile-last',
                    'value' => '—',
                    'label' => _('Last Run')
                ],
                [
                    'id' => 'snapin-overview-tile-failure',
                    'value' => '—',
                    'label' => sprintf(
                        _('Failure Rate, Last %d Days'),
                        self::OVERVIEW_CHART_DAYS
                    )
                ]
            ],
            4
        );
        // 2. Runs over time, one bar per day stacked by outcome.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . sprintf(
                _('Snapin Runs, Last %d Days'),
                self::OVERVIEW_CHART_DAYS
            )
            . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="snapin-overview-chart" class="d-flex align-items-end" '
            . 'style="height:120px;"></div>';
        echo '<p class="small mb-0 mt-2" id="snapin-overview-legend"></p>';
        echo '</div>';
        echo '</div>';
        // 3. The storage groups that hold the snapin file.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Storage') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="mb-0" id="snapin-overview-enabled"></p>';
        echo '<p class="mb-2" id="snapin-overview-replicate"></p>';
        echo '<table id="snapin-overview-groups" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach ([_('Storage Group'), _('Master Node')] as $heading) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '<p class="form-text mb-0">'
            . _('FOG does not record the size of a snapin on each node.')
            . '</p>';
        echo '</div>';
        // fog.snapin.overview.js binds the click, as in the image pane.
        if (self::mayPost('snapin', 'itemswitch')) {
            echo '<div class="card-footer">';
            echo self::itemSwitchButtons(
                '',
                [
                    'isEnabled' => (int)$this->obj->get('isEnabled'),
                    'toReplicate' => (int)$this->obj->get('toReplicate')
                ]
            );
            echo '</div>';
        }
        echo '</div>';
        // 4. The last completed runs.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Recent Runs') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="snapin-overview-runs" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Host'),
                _('Completed'),
                _('Return Code'),
                _('Result')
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
     * Paged recent runs for the selected snapin.
     *
     * @return void
     */
    public function getOverviewRunsGrid()
    {
        $id = (int)$this->obj->get('id');
        $scope = Authorization::scopedObjectWhere('host', '`snapinJobs`.`sjHostID`');
        $now = self::toDisplay('now');
        [$fields, $from, $where] = SnapinStats::recentRunGridSource(
            $id,
            (clone $now)->setTime(0, 0)->modify('-' . (SnapinStats::MAX_DAYS - 1) . ' days'),
            $now->setTime(23, 59, 59),
            $scope
        );
        $ok = self::overviewSqlText(_('Success'));
        $failed = self::overviewSqlText(_('Failed'));
        $fields['result'] = "IF(COALESCE({$fields['code']}, 0) = 0, $ok, $failed)";
        $this->sendOverviewAssetGrid(
            $fields,
            $from,
            $where,
            ['completed' => static function ($value) {
                return self::formatTime($value, self::displayFormat('datetime-short'));
            }],
            ['completed' => 'completedOrder'],
            '`st`.`stCompleteDate` DESC, `st`.`stID` DESC LIMIT ' . self::OVERVIEW_RECENT_RUNS
        );
    }

    /**
     * The snapin list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewSnapins()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewSnapins(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere('host', '`hosts`.`hostID`'),
                    Authorization::scopedObjectWhere('snapin', '`snapins`.`sID`')
                )
            )
        );
    }

    /**
     * The snapins, filtered by name.
     *
     * One query: the host count is a correlated COUNT, not a Snapin object
     * per row. It counts the snapinAssoc rows whose host exists, and only
     * the hosts the user's sites reach.
     *
     * @param string      $search      Text the name must contain; '' for all.
     * @param string|null $hostWhere   The host scope fragment, or null for
     *                                 none.
     * @param string|null $snapinWhere The snapin scope fragment, or null for
     *                                 none. Core does not scope snapins; a
     *                                 plugin may, as it does for the list.
     *
     * @return array ['snapins' => [id, name, hosts], 'more' => bool]
     */
    public static function overviewSnapins(
        $search,
        $hostWhere = null,
        $snapinWhere = null
    ) {
        $sql = 'SELECT `snapins`.`sID` AS `id`, `snapins`.`sName` AS `name`, '
            . '(SELECT COUNT(*) FROM `snapinAssoc` '
            . 'JOIN `hosts` ON `hosts`.`hostID` = `snapinAssoc`.`saHostID` '
            . 'WHERE `snapinAssoc`.`saSnapinID` = `snapins`.`sID`'
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')')
            . ') AS `hosts` '
            . 'FROM `snapins` WHERE 1=1'
            . (null === $snapinWhere ? '' : ' AND (' . $snapinWhere . ')');
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `snapins`.`sName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `snapins`.`sName` ASC LIMIT '
            . (self::OVERVIEW_SNAPIN_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_SNAPIN_ROWS) as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'hosts' => (int)$row['hosts']
            ];
        }
        return [
            'snapins' => $out,
            'more' => count($rows) > self::OVERVIEW_SNAPIN_ROWS
        ];
    }

    /**
     * How many hosts have this snapin assigned (snapinAssoc).
     *
     * A row whose host was deleted does not count.
     *
     * @param int         $snapinID  The snapin.
     * @param string|null $hostWhere The host scope fragment, or null for none.
     *
     * @return int
     */
    public static function overviewAssigned($snapinID, $hostWhere = null)
    {
        return (int)self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `snapinAssoc` '
            . 'JOIN `hosts` ON `hosts`.`hostID` = `snapinAssoc`.`saHostID` '
            . 'WHERE `snapinAssoc`.`saSnapinID` = :snapin'
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')'),
            [],
            [':snapin' => (int)$snapinID]
        )->fetch()->get('n');
    }

    /**
     * The hosts the Hosts Assigned tile counts, as JSON.
     *
     * The get prefix maps to snapin.view. The names are host names, so the
     * user also needs host.view, the permission of the host list.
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
                    'data' => self::overviewAssignedHosts(
                        (int)self::requestParam('id', 0),
                        Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                    )
                ]
            )
        );
    }

    /**
     * The hosts overviewAssigned() counts, by name. No LIMIT.
     *
     * @param int         $snapinID The snapin. A non-positive id has no hosts.
     * @param string|null $where    The host scope fragment, or null for none.
     *
     * @return array[] id, name
     */
    public static function overviewAssignedHosts($snapinID, $where = null)
    {
        if ((int)$snapinID < 1) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `hosts`.`hostID` AS `id`, `hosts`.`hostName` AS `name` '
            . 'FROM `snapinAssoc` '
            . 'JOIN `hosts` ON `hosts`.`hostID` = `snapinAssoc`.`saHostID` '
            . 'WHERE `snapinAssoc`.`saSnapinID` = :snapin'
            . (null === $where ? '' : ' AND (' . $where . ')')
            . ' ORDER BY `hosts`.`hostName` ASC',
            [],
            [':snapin' => (int)$snapinID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
        return $out;
    }

    /**
     * The snapin's storage groups and the enabled master node of each.
     *
     * Named columns only: `nfsGroupMembers` carries the node's credentials
     * in the same row.
     *
     * @param int $snapinID The snapin.
     *
     * @return array List of [id, name, primary, master]. master is the name
     *               of the group's enabled master node, '' when it has none.
     */
    public static function overviewGroups($snapinID)
    {
        $rows = self::$DB->query(
            'SELECT `nfsGroups`.`ngID` AS `gid`, `nfsGroups`.`ngName` AS `gname`, '
            . '`snapinGroupAssoc`.`sgaPrimary` AS `isprimary`, '
            . '(SELECT `nfsGroupMembers`.`ngmMemberName` FROM `nfsGroupMembers` '
            . 'WHERE `nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID` '
            . "AND `nfsGroupMembers`.`ngmIsMasterNode` = '1' "
            . "AND `nfsGroupMembers`.`ngmIsEnabled` = '1' "
            . 'ORDER BY `nfsGroupMembers`.`ngmID` ASC LIMIT 1) AS `master` '
            . 'FROM `snapinGroupAssoc` '
            . 'JOIN `nfsGroups` ON `nfsGroups`.`ngID` = '
            . '`snapinGroupAssoc`.`sgaStorageGroupID` '
            . 'WHERE `snapinGroupAssoc`.`sgaSnapinID` = :snapin '
            . 'ORDER BY `snapinGroupAssoc`.`sgaPrimary` DESC, '
            . '`nfsGroups`.`ngName` ASC',
            [],
            [':snapin' => (int)$snapinID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $groups = [];
        foreach ($rows as $row) {
            $groups[] = [
                'id' => (int)$row['gid'],
                'name' => (string)$row['gname'],
                'primary' => 1 === (int)$row['isprimary'],
                'master' => (string)($row['master'] ?? '')
            ];
        }
        return $groups;
    }

    /**
     * One snapin's runs: the chart, the last run, the failure rate and the
     * newest runs.
     *
     * Read off `snapinTasks` through SnapinStats, which owns the outcome
     * rule: a return code of 0 is a success and anything else is a failure.
     * The last run and the newest runs look back a year, the widest window
     * SnapinStats reads.
     *
     * A scoped user sees only the runs of hosts their sites reach. A run
     * whose job or host was deleted has no site, so it is hidden from them.
     *
     * @param int         $snapinID  The snapin.
     * @param string|null $hostWhere Authorization::scopedObjectWhere('host',
     *                               '`snapinJobs`.`sjHostID`'); null is none.
     *
     * @return array ['kinds' => [key, label, total, data], 'last' => string,
     *               'failureRate' => float|null, 'runs' => [hostID, host,
     *               completed, code, ok]]. data is [[date, count], ...].
     */
    public static function overviewActivity($snapinID, $hostWhere = null, bool $withRuns = true)
    {
        // The viewer's days, as DashboardPage::get30day() takes them.
        $end = self::toDisplay('now')->setTime(23, 59, 59);
        $start = self::toDisplay('now')
            ->setTime(0, 0, 0)
            ->modify('-' . (self::OVERVIEW_CHART_DAYS - 1) . ' days');
        $yearStart = self::toDisplay('now')->setTime(0, 0, 0)->modify(
            '-' . (SnapinStats::MAX_DAYS - 1) . ' days'
        );
        $labels = [
            'success' => _('Success'),
            'failed' => _('Failed')
        ];
        $kinds = [];
        $totals = [];
        foreach (
            SnapinStats::runsPerDayOfSnapin(
                $snapinID,
                $start,
                $end,
                $hostWhere
            ) as $kind => $series
        ) {
            $points = [];
            $total = 0;
            foreach ($series as $point) {
                $points[] = [$point['date'], (int)$point['count']];
                $total += (int)$point['count'];
            }
            $totals[$kind] = $total;
            $kinds[] = [
                'key' => $kind,
                'label' => $labels[$kind] ?? $kind,
                'total' => $total,
                'data' => $points
            ];
        }
        $runs = array_sum($totals);
        $last = SnapinStats::lastRunOfSnapin(
            $snapinID,
            $yearStart,
            $end,
            $hostWhere
        );
        $recent = [];
        foreach (
            $withRuns ? SnapinStats::recentRunsOfSnapin(
                $snapinID,
                $yearStart,
                $end,
                self::OVERVIEW_RECENT_RUNS,
                $hostWhere
            ) : [] as $row
        ) {
            $recent[] = [
                // NULL when the run's job is gone: no host, not host 0.
                'hostID' => null === $row['hostID'] ? null : (int)$row['hostID'],
                'host' => (string)$row['hostName'],
                'completed' => self::formatTime($row['completed'], self::displayFormat('datetime-short')),
                'code' => (int)$row['code'],
                'ok' => 0 === (int)$row['code']
            ];
        }
        return [
            'kinds' => $kinds,
            'last' => null === $last
                ? ''
                : self::formatTime($last, self::displayFormat('datetime-short')),
            'failureRate' => $runs > 0
                ? round(($totals['failed'] ?? 0) / $runs * 100, 1)
                : null,
            'runs' => $recent
        ];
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
        $snapinID = (int)$this->obj->get('id');
        // Only the hosts the user's sites reach: the host count and the runs.
        $activity = self::overviewActivity(
            $snapinID,
            Authorization::scopedObjectWhere('host', '`snapinJobs`.`sjHostID`'),
            !self::requestParam('overviewGrid')
        );
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'hosts' => self::overviewAssigned(
                        $snapinID,
                        Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                    ),
                    'lastRun' => $activity['last'],
                    'failureRate' => $activity['failureRate'],
                    'kinds' => $activity['kinds'],
                    'enabled' => (bool)$this->obj->get('isEnabled'),
                    'replicate' => (bool)$this->obj->get('toReplicate'),
                    'groups' => self::overviewGroups($snapinID),
                    'runs' => $activity['runs']
                ]
            )
        );
    }
}
