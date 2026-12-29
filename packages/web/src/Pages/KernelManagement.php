<?php
/**
 * Kernels and Inits.
 *
 * PHP version 7.4+
 *
 * @category KernelManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\UpdateInformation;

/**
 * Kernels and Inits.
 *
 * Its own node rather than two tabs on the About/FOG Configuration page, so it
 * can sit in the sidebar's Imaging section with the other boot pages.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `kernels` onto `settings`, which is what `about` maps to, and the
 * node-scoped SUB_OVERRIDES['settings'] entries for the bootfile* subs follow
 * the alias, so whoever could use a sub before still can.
 *
 * @category KernelManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class KernelManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'kernels';
    /**
     * Initializes the kernels and inits page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Kernels & Inits');
        parent::__construct($this->name);
    }
    /**
     * The node's default entry point: the kernel page.
     *
     * A redirect and not a render, because render() looks for
     * fog.kernels.list.js on an empty sub, and the scripts this node has are
     * fog.kernels.kernel.js and fog.kernels.initrd.js. Rendering here would
     * load the page with no script.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        self::redirect('?node=kernels&sub=kernel');
    }
    /**
     * Show the kernel update page.
     *
     * @return void
     */
    public function kernel()
    {
        $this->_downloadView('kernel');
    }
    /**
     * Process the kernel download request.
     *
     * @return void
     */
    public function kernelPost()
    {
        $this->_downloadPost('kernel');
    }
    /**
     * Show the initrd update page.
     *
     * @return void
     */
    public function initrd()
    {
        $this->_downloadView('initrd');
    }
    /**
     * Process the initrd download request.
     *
     * @return void
     */
    public function initrdPost()
    {
        $this->_downloadPost('initrd');
    }
    /**
     * Dispatch anchor for sub=bootfilekeep. See _postOnlyRefusal().
     *
     * @return void
     */
    public function bootfilekeep()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * Dispatch anchor for sub=bootfiledefault. See _postOnlyRefusal().
     *
     * @return void
     */
    public function bootfiledefault()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * Dispatch anchor for sub=bootfiledelete. See _postOnlyRefusal().
     *
     * @return void
     */
    public function bootfiledelete()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * Resolves a posted filename to a real file in the boot directory.
     *
     * basename() and then a membership test against the directory listing,
     * rather than trusting the name: every one of these endpoints turns a
     * request parameter into a filesystem path, and "../../etc/passwd" is
     * the first thing anybody tries. The listing is the allow-list.
     *
     * @param string $name posted filename
     *
     * @return array|null the bootFileInfo() record, or null
     */
    private static function _bootFileNamed($name)
    {
        $name = basename(trim((string)$name));
        if ('' === $name || '.' === $name || '..' === $name || self::isFogCode($name)) {
            return null;
        }
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        if ('' === $dir || !is_dir($dir)) {
            return null;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            return null;
        }

        return self::bootFileInfo($path);
    }
    /**
     * Marks a boot file as one no pruner may remove, or unmarks it.
     *
     * Records the intention only. Nothing prunes boot files yet, so there is
     * nothing for this to protect it from today -- the pruner, and the copy
     * into the customizations tree that survives a rebuild of the web root,
     * arrive with the retention work. Writing the flag here means the tab
     * that shows it is also the thing that sets it.
     *
     * @return void
     */
    public function bootfilekeepPost()
    {
        self::checkAuthAndCSRF();
        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change boot '
                        . 'files.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $info = self::_bootFileNamed(filter_input(INPUT_POST, 'name'));
        if (null === $info) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('No such file in the boot directory.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $keep = (bool)(int)filter_input(INPUT_POST, 'keep');
        if (!self::bootFileSetPinned($info['name'], $keep)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => _('The record could not be written.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        Audit::record(
            [
                'type' => $keep ? 'bootfile.keep' : 'bootfile.unkeep',
                'subjectType' => 'bootfile',
                'subjectLabel' => $info['name'],
                'permission' => 'settings.edit',
                'renderable' => 1
            ]
        );
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => $keep
                    ? sprintf(_('%s will be kept.'), $info['name'])
                    : sprintf(_('%s is no longer kept.'), $info['name']),
                'title' => _('Boot File Updated')
            ]
        );
    }
    /**
     * Points one default-pointer setting at this file.
     *
     * The setting remains what boots -- this writes the same key FOG
     * Settings writes, and IpxeBootMenu keeps reading exactly one place.
     * What it adds is choosing from the files that actually exist, which is
     * how "put the default back on the kernel that worked" stops being a
     * filename typed from memory.
     *
     * The key is validated against the roles' own list, so a payload cannot
     * be installed as a boot kernel through a hand-made request.
     *
     * @return void
     */
    public function bootfiledefaultPost()
    {
        self::checkAuthAndCSRF();
        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change boot '
                        . 'files.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $info = self::_bootFileNamed(filter_input(INPUT_POST, 'name'));
        if (null === $info) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('No such file in the boot directory.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $key = trim((string)filter_input(INPUT_POST, 'key'));
        $allowed = self::_defaultKeysFor($info['role']);
        if (!isset($allowed[$key])) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('%s cannot be used as %s.'),
                        $info['name'],
                        $key
                    ),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        self::setSetting($key, $info['name']);
        Audit::record(
            [
                'type' => 'bootfile.default',
                'subjectType' => 'setting',
                'subjectLabel' => $key,
                'permission' => 'settings.edit',
                'text' => $info['name'],
                'renderable' => 1
            ]
        );
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('%s is now %s.'),
                    $info['name'],
                    $allowed[$key]
                ),
                'title' => _('Boot File Updated')
            ]
        );
    }
    /**
     * Removes a boot file from the directory.
     *
     * Refused for a file a default points at and for one marked kept. The
     * Delete button is off in those cases; this refuses it anyway, because a
     * button that is off is a courtesy and not a rule.
     *
     * Deleted over the same SSH/SFTP connection kernelfetch() uses to put
     * files there, not with unlink(). That is where the writes go, the TFTP
     * host may not be this machine, and using the write path for the delete
     * means the two cannot disagree about which directory is real.
     *
     * @return void
     */
    public function bootfiledeletePost()
    {
        self::checkAuthAndCSRF();
        if (Authorization::refuses('settings.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change boot '
                        . 'files.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $info = self::_bootFileNamed(filter_input(INPUT_POST, 'name'));
        if (null === $info) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('No such file in the boot directory.'),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        if ($info['pinned']) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('%s is marked to be kept. Stop keeping it first.'),
                        $info['name']
                    ),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        if (self::isFogBootAsset($info['name'])) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('%s is part of FOG, and the boot menu uses it.'),
                        $info['name']
                    ),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        $pointing = [];
        foreach (self::_defaultPointers() as $key => $points) {
            if ($points === $info['name']) {
                $pointing[] = $key;
            }
        }
        if (count($pointing)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('%s is in use as %s. Point that at another file '
                            . 'first.'),
                        $info['name'],
                        implode(', ', $pointing)
                    ),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        try {
            self::bootFileRemove($info['name']);
        } catch (\Throwable $e) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => $e->getMessage(),
                    'title' => _('Boot File Failed')
                ]
            );
        }
        Audit::record(
            [
                'type' => 'bootfile.delete',
                'subjectType' => 'bootfile',
                'subjectLabel' => $info['name'],
                'permission' => 'settings.edit',
                'renderable' => 1
            ]
        );
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(_('%s deleted.'), $info['name']),
                'title' => _('Boot File Deleted')
            ]
        );
    }
    /**
     * The default-pointer settings a file of this role may be set as.
     *
     * The settings stay authoritative for what boots -- IpxeBootMenu reads
     * them and nothing here changes that. This tab is a second setter for
     * them, next to the files it is choosing between, because "put the
     * default back on the kernel that worked" is otherwise a trip to FOG
     * Settings and a filename typed from memory.
     *
     * Keyed by role, because FOG_MEMTEST_KERNEL names a Boot Payload and
     * offering it a FOS kernel is the bug this whole change set is about.
     *
     * @param string $role one of FOGPage::BOOT_ROLE_*
     *
     * @return array setting key => label
     */
    private static function _defaultKeysFor($role)
    {
        switch ($role) {
            case self::BOOT_ROLE_KERNEL:
                return [
                    'FOG_TFTP_PXE_KERNEL' => _('Default kernel, x86_64'),
                    'FOG_TFTP_PXE_KERNEL_32' => _('Default kernel, i386'),
                    'FOG_TFTP_PXE_KERNEL_ARM' => _('Default kernel, ARM64')
                ];
            case self::BOOT_ROLE_INIT:
                return [
                    'FOG_PXE_BOOT_IMAGE' => _('Default init, x86_64'),
                    'FOG_PXE_BOOT_IMAGE_32' => _('Default init, i386'),
                    'FOG_PXE_BOOT_IMAGE_ARM' => _('Default init, ARM64')
                ];
            case self::BOOT_ROLE_PAYLOAD:
                return ['FOG_MEMTEST_KERNEL' => _('Memtest payload')];
        }

        return [];
    }
    /**
     * Every default-pointer setting, with the filename it currently names.
     *
     * @return array setting key => filename
     */
    private static function _defaultPointers()
    {
        $keys = array_merge(
            array_keys(self::_defaultKeysFor(self::BOOT_ROLE_KERNEL)),
            array_keys(self::_defaultKeysFor(self::BOOT_ROLE_INIT)),
            array_keys(self::_defaultKeysFor(self::BOOT_ROLE_PAYLOAD))
        );
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = trim((string)self::getSetting($key));
        }

        return $out;
    }
    /**
     * Why the boot directory cannot be listed.
     *
     * The page shows this in place of the table, and getBootFileList()
     * answers it.
     *
     * @return string '' when the directory can be read
     */
    private static function _bootDirProblem()
    {
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        if ('' !== $dir && is_dir($dir) && is_readable($dir)) {
            return '';
        }

        return _('The boot directory cannot be read.')
            . ' '
            . $dir
            . ' '
            . _('Check FOG_TFTP_PXE_KERNEL_DIR.');
    }
    /**
     * Serves the rows of the Local files tab, as {"data": [...]}.
     *
     * @return void
     */
    public function getBootFileList()
    {
        $problem = self::_bootDirProblem();
        if ('' !== $problem) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => $problem,
                    'title' => _('Boot File Failed')
                ]
            );
        }
        header('Content-type: application/json');
        // One file name that is not UTF-8 must not empty the list.
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(
                ['data' => self::_bootFileList()],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * What is in the boot directory, and what each file is for.
     *
     * Deliberately the same listing on both the kernel and the initrd page
     * rather than one filtered per page. The role is what makes it legible,
     * and a file whose role is not what an admin expected is exactly what
     * they came to look at -- filtering it out of the page they happened to
     * open would hide the answer.
     *
     * The values are not escaped: the script does that.
     *
     * @return array one row for each file, in the order that the page shows
     */
    private static function _bootFileList()
    {
        $dir = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));
        $roles = [
            self::BOOT_ROLE_KERNEL => _('FOS Kernel'),
            self::BOOT_ROLE_INIT => _('FOS Init'),
            self::BOOT_ROLE_PAYLOAD => _('Boot Payload'),
            self::BOOT_ROLE_OTHER => _('Unclassified')
        ];
        $roleOrder = array_flip(array_keys($roles));
        $files = [];
        foreach (@scandir($dir) ?: [] as $name) {
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (self::isFogCode($name) || !is_file($path)) {
                continue;
            }
            $files[] = self::bootFileInfo($path);
        }
        usort(
            $files,
            static function ($a, $b) use ($roleOrder) {
                return ($roleOrder[$a['role']] ?? 9) <=> ($roleOrder[$b['role']] ?? 9)
                    ?: substr_count($a['name'], '.') <=> substr_count($b['name'], '.')
                    ?: strnatcasecmp($b['name'], $a['name']);
            }
        );
        /**
         * Two names with the same checksum are the same kernel. Saying so is
         * what stops "keep three versions" meaning three copies of one --
         * and an admin looking at bzImage next to bzImage.<release> has no
         * other way to tell whether an update actually changed anything.
         */
        $byChecksum = [];
        foreach ($files as $file) {
            if ('' !== $file['checksum']) {
                $byChecksum[$file['checksum']][] = $file['name'];
            }
        }
        $pointers = self::_defaultPointers();
        $rows = [];
        foreach ($files as $file) {
            $name = $file['name'];
            $inUse = array_keys($pointers, $name, true);
            $settings = [];
            foreach (self::_defaultKeysFor($file['role']) as $key => $label) {
                $settings[] = ['key' => $key, 'label' => $label];
            }
            $rows[] = [
                'name' => $name,
                'same' => array_values(
                    array_diff($byChecksum[$file['checksum']] ?? [], [$name])
                ),
                'role' => $file['role'],
                'roleLabel' => $roles[$file['role']] ?? $file['role'],
                'roleOrder' => $roleOrder[$file['role']] ?? 9,
                'version' => $file['kernelVersion'],
                'release' => $file['releaseTag'],
                'releaseReason' => $file['tagReason'],
                'size' => $file['size'],
                'sizeText' => self::formatByteSize($file['size']),
                'mtime' => $file['mtime'],
                'modified' => self::formatTime(
                    '@' . $file['mtime'],
                    self::displayFormat('datetime-short')
                ),
                'inUse' => $inUse,
                'pinned' => $file['pinned'],
                'settings' => $settings,
                // bootfiledeletePost() refuses the same files.
                'canDelete' => !$file['pinned']
                    && !count($inUse)
                    && !self::isFogBootAsset($name)
            ];
        }

        return $rows;
    }
    /**
     * Draws the table of the Local files tab, its buttons and its dialogs.
     *
     * setupBootFiles() of fog.common.js loads the rows from
     * getBootFileList() and works the buttons.
     *
     * @return void
     */
    private function _bootFileTable()
    {
        $problem = self::_bootDirProblem();
        if ('' !== $problem) {
            echo '<div class="alert alert-warning">'
                . \Initiator::e($problem)
                . '</div>';
            return;
        }
        $mayEdit = Authorization::can('settings.edit');
        // The other tab has columns of its own, and is drawn by now.
        $this->headerData = [
            _('File'),
            _('Role'),
            _('Version'),
            _('FOS Release'),
            _('Size'),
            _('Modified'),
            _('In use as'),
            _('Keep')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        // The script fills in the {name} and {names} of a file.
        echo '<div id="bootfiles"'
            . self::dataAttributes([
                'i18n' => (string)json_encode([
                    'same' => _('same contents as {names}'),
                    'notReadable' => _('not readable'),
                    'kept' => _('Kept'),
                    'empty' => _('No files in the boot directory.'),
                    'loadFail' => _('Unable to load the list.'),
                    'deleteKept' => _('{name} is kept. Stop keeping it first.'),
                    'deleteUsed' => _('A setting uses {name}. Point that setting at another file first.'),
                    'deleteFog' => _('FOG needs {name} for the boot menu.'),
                    'unclassified' => _('No setting can use an unclassified file.'),
                    'choose' => _('Choose the setting that points at {name}.'),
                    'select' => _('Please select an option'),
                    'failed' => _('Boot File Failed'),
                    'noAnswer' => _('The server gave no answer.')
                ])
            ]) . '>';
        $this->render(
            12,
            'bootfile-table',
            $mayEdit ? self::_bootFileButtons() : '',
            'display table table-bordered table-striped',
            false
        );
        if ($mayEdit) {
            echo self::_bootFileModals();
        }
        echo '</div>';
    }
    /**
     * The buttons below the local files. They act on the ticked rows, and
     * each is off until a row that it applies to is ticked.
     *
     * @return string
     */
    private static function _bootFileButtons()
    {
        $off = static function ($hint) {
            return 'disabled="disabled" data-hint="' . \Initiator::e($hint) . '"';
        };

        return self::makeButton(
            'bootfile-delete',
            _('Delete selected'),
            'btn btn-danger float-start',
            'type="button" disabled="disabled"'
        )
        . self::makeActionGroup(
            [
                [
                    'id' => 'bootfile-keep',
                    'text' => _('Keep selected'),
                    'props' => $off(_('Select one or more files that are not kept'))
                ],
                [
                    'id' => 'bootfile-unkeep',
                    'text' => _('Stop keeping selected'),
                    'props' => $off(_('Select one or more kept files'))
                ]
            ],
            'left'
        )
        . self::makeButton(
            'bootfile-default',
            _('Set as default'),
            'btn btn-secondary float-start',
            'type="button" ' . $off(_('Select one row'))
        );
    }
    /**
     * The two dialogs of the Local files tab. The script names the files.
     *
     * @return string
     */
    private static function _bootFileModals()
    {
        $dismiss = 'type="button" data-bs-dismiss="modal"';

        return self::makeModal(
            'bootfile-delete-modal',
            '<h4 class="modal-title">' . _('Delete boot files') . '</h4>',
            '<p>'
            . _('Delete from the boot directory? This cannot be undone.')
            . '</p><ul class="mb-0" id="bootfile-delete-list"></ul>',
            self::makeButton(
                'bootfile-delete-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                $dismiss
            )
            . self::makeButton(
                'bootfile-delete-confirm',
                _('Delete'),
                'btn btn-outline-secondary float-end',
                'type="button"'
            ),
            '',
            'danger'
        )
        . self::makeModal(
            'bootfile-default-modal',
            '<h4 class="modal-title">' . _('Set as default') . '</h4>',
            '<p id="bootfile-default-question"></p>'
            . self::makeLabel('form-label', 'bootfile-default-key', _('Setting'))
            . '<select class="form-select" id="bootfile-default-key"'
            . self::fogNoField()
            . '></select>',
            self::makeButton(
                'bootfile-default-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                $dismiss
            )
            . self::makeButton(
                'bootfile-default-confirm',
                _('Set as default'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            '',
            'primary'
        );
    }
    /**
     * Render the kernel/initrd download view.
     *
     * kernel() and initrd() were byte-for-byte identical except for the words
     * "kernel"/"initrd" and the name-input id. Both JS files target the same
     * element ids (download-send, downloadModal, confirmDownload, dataTable),
     * differing only on {type}-name, so the markup is fully shared here.
     *
     * @param string $type 'kernel' or 'initrd'.
     *
     * @return void
     */
    private function _downloadView($type)
    {
        $isKernel = ($type === 'kernel');
        $this->title = $isKernel
            ? _('Kernel Update')
            : _('initrd (Initial Ramdisk) Update');

        $this->headerData = [
            _('Tag Name'),
            _('Version'),
            _('Architecture'),
            _('Type'),
            _('Date')
        ];
        $this->attributes = [[], [], [], [], []];

        $buttons = '';
        if (self::mayPost('kernels', $type)) {
            $buttons .= self::makeButton(
                'download-send',
                _('Download'),
                'btn btn-primary float-end'
            );
        }
        $confirmDownloadBtn = self::makeButton(
            'confirmDownload',
            _('Download'),
            'btn btn-primary float-end'
        );
        $cancelDownloadBtn = self::makeButton(
            'cancelDownload',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );

        if ($isKernel) {
            $confirmNew = _('Confirm you would like to download a new kernel');
            $nameForNew =
                _('Use the input below to set the name for your new kernel.');
            $help = sprintf(
                '%s %s %s. %s, %s, %s %s. %s, %s %s, %s.',
                _('This section allows you to update'),
                _('the Linux kernel which is used to'),
                _('boot the client computers'),
                _('In FOG'),
                _('this kernel holds all the drivers for the client computer'),
                _('so if you are unable to boot a client you may wish to'),
                _('update to a newer kernel which may have more drivers built in'),
                _('This installation process may take a few minutes'),
                _('as FOG will attempt to go out to the internet'),
                _('to get the requested Kernel'),
                _('so if it seems like the process is hanging please be patient')
            );
        } else {
            $confirmNew = _('Confirm you would like to download a new initrd');
            $nameForNew =
                _('Use the input below to set the name for your new initrd.');
            $help = sprintf(
                '%s %s %s. %s, %s %s, %s.',
                _('This section allows you to update'),
                _('the initrd (initial ramdisk) which is alongside the'),
                _('kernel to boot the client computers'),
                _('This installation process may take a few minutes'),
                _('as FOG will attempt to go out to the internet'),
                _('to get the requested initrd'),
                _('so if it seems like the process is hanging please be patient')
            );
        }

        // The other half of the pair (#2344) comes from the same catalog.
        // The JS shows the option when the tag and architecture match.
        $companion = $isKernel ? 'initrd' : 'kernel';
        $companionLabel = $isKernel
            ? _('Also download the matching initrd from this release')
            : _('Also download the matching kernel from this release');
        $companionName = $isKernel
            ? _('Name for the new initrd')
            : _('Name for the new kernel');
        $companionNone = $isKernel
            ? _('This release has no matching initrd.')
            : _('This release has no matching kernel.');
        $companionBlock = '<div id="companion-block" class="mt-3">'
            . '<div class="form-check">'
            . '<input type="checkbox" class="form-check-input" '
            . 'id="download-companion" checked>'
            . '<label class="form-check-label" for="download-companion">'
            . $companionLabel
            . '</label>'
            . '</div>'
            . '<div id="companion-input" class="mt-2"'
            . self::fieldWhen(['download-companion' => 'checked']) . '>'
            . '<label class="form-label" for="' . $companion . '-name">'
            . $companionName
            . '</label>'
            . self::makeInput(
                'form-control',
                $companion . '-name',
                '',
                'text',
                $companion . '-name',
                '',
                // Required, unless its section is hidden.
                true
            )
            . '</div>'
            . '</div>'
            . '<p id="companion-none" class="form-text mt-3 d-none">'
            . $companionNone
            . '</p>';

        $downloadModal = self::makeModal(
            'downloadModal',
            _('Confirm Download'),
            '<p class="form-text">'
            . $confirmNew
            . ' '
            . _('to your fog storage node.')
            . ' '
            . $nameForNew
            . '</p>'
            . '<div class="' . $type . '-input">'
            . self::makeInput(
                'form-control',
                $type . '-name',
                '',
                'text',
                $type . '-name',
                '',
                true
            )
            . '</div>'
            . '<p id="download-fos-build" class="form-text mt-2"></p>'
            . $companionBlock,
            $confirmDownloadBtn . $cancelDownloadBtn,
            '',
            'info'
        );

        /**
         * Two tabs in the card that used to hold one table. The releases
         * available to download were the only thing this page could say, so
         * "what do I already have, and what is it" had nowhere to be asked.
         *
         * The release table stays tab one, and stays the active pane on
         * arrival: its DataTable initializes at page load and computes
         * column widths, which it cannot do correctly while hidden.
         *
         * false, not the default -1: that would ask getClass() to resolve an
         * entity for node 'kernels', and there is none. certificates() on the
         * FOG Configuration page passes false for the same reason.
         */
        $tabData = [
            [
                'name' => _('Available downloads'),
                'id' => $type . '-releases',
                'generator' => function () use ($buttons) {
                    echo $this->_fosChannelSelector();
                    echo $this->process(
                        12,
                        'dataTable',
                        $buttons,
                        'display table table-bordered table-striped'
                    );
                }
            ],
            [
                'name' => _('Local files'),
                'id' => $type . '-local',
                'generator' => function () {
                    $this->_bootFileTable();
                }
            ]
        ];

        echo $this->_box(
            $this->title,
            self::tabFields($tabData, false),
            [
                'id' => $type . '-update',
                'help' => $help,
                'footer' => $downloadModal
            ]
        );
    }
    /**
     * Select a native FOS channel or browse the existing release history.
     *
     * @return string
     */
    private function _fosChannelSelector()
    {
        $default = UpdateInformation::defaultFosChannel(FOG_VERSION);
        $options = ['release' => _('FOS Release'), 'latest' => _('Latest'), 'all' => _('Release history')];
        $messages = [
            'loading' => _('Loading FOS versions…'),
            'unavailable' => _('FOS release information could not be loaded.'),
            'missing' => _('No FOS release is published for this selection.'),
            'empty' => _('No downloads are available for this selection.'),
            'resolved' => _('Release tag'),
        ];
        $html = '<div class="d-flex flex-wrap align-items-center gap-2 mb-3">'
            . '<label for="fos-update-channel" class="form-label mb-0">' . _('FOS channel') . '</label>'
            . '<select id="fos-update-channel" class="form-select w-auto">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . $value . '"' . ($default === $value ? ' selected' : '')
                . '>' . \Initiator::e($label) . '</option>';
        }
        $html .= '</select><span id="fos-update-status" class="text-body-secondary" role="status"';
        foreach ($messages as $state => $message) {
            $html .= ' data-' . $state . '="' . \Initiator::e($message) . '"';
        }
        return $html . '></span></div>';
    }

    /**
     * Process a kernel/initrd download request.
     *
     * kernelPost()/initrdPost() were identical except for the session-key
     * names; those are reconstructed from $type to match the readers in
     * fogpage.class.php (allow_ajax_kdl/idl, {dest,tmp,dl}-{type}-file).
     *
     * @param string $type 'kernel' or 'initrd'.
     *
     * @return void
     */
    private function _downloadPost($type)
    {
        self::checkAuthAndCSRF();
        $dstName = filter_input(INPUT_POST, 'dstName');
        $file = trim(base64_decode((string)filter_input(INPUT_POST, 'file')));
        // With Secure Boot signing configured, a KERNEL download has to land in
        // the staging directory the root signing helper works on -- the helper
        // takes no arguments, so the path is how it is told what to sign.
        //
        // Kernels only. dev-branch had separate kernelPost()/initrdPost() so
        // this distinction was implicit there; here the two share one method,
        // and routing an initrd into the staging directory would hand the
        // signer a file that must never be signed. Nothing verifies the
        // initramfs under Secure Boot -- on any distribution -- so there is
        // nothing to gain and a wrong-file signature to lose.
        $stagedir = ($type === 'kernel') ? self::secureBootStagingDir() : '';
        // Unique per download. This path is carried in the session across the
        // three requests the update takes (post -> fetch dl -> fetch tftp), so
        // a name shared by every run let two concurrent updates -- two admins,
        // or two tabs -- write the same file: the second download would land
        // under the first one's destination name, and with signing on, whatever
        // happened to be there at sign time is what got signed and shipped. A
        // lock cannot cover a window that spans three requests, so the file
        // itself has to be private to each one; secureBootSign() borrows the
        // helper's fixed name for the instant it is actually signing.
        //
        // Unpredictable, not merely unique: the old system-temp name was
        // basename($dstName), so a local user could pre-plant a symlink at
        // /tmp/bzImage and redirect the web server's write.
        $unique = bin2hex(random_bytes(8));
        if ($stagedir) {
            // 'kernel-' prefix, and the helper's shared name is a bare
            // 'kernel' -- the sweep below must never match a file mid-signing.
            $tmpFile = $stagedir . DS . 'kernel-' . $unique;
            self::purgeStaleDownloads($stagedir, 'kernel-');
        } else {
            $tmpFile = sys_get_temp_dir() . DS . 'fog-' . $type . '-' . $unique;
            self::purgeStaleDownloads(sys_get_temp_dir(), 'fog-' . $type . '-');
        }
        $abbr = ($type === 'kernel') ? 'kdl' : 'idl';
        $_SESSION['allow_ajax_' . $abbr] = true;
        $_SESSION['dest-' . $type . '-file'] = basename(trim($dstName));
        $_SESSION['tmp-' . $type . '-file'] = $tmpFile;
        $_SESSION['dl-' . $type . '-file'] = $file;
        try {
            if (empty($dstName)) {
                throw new \Exception(_('A filename is required!'));
            }
            if (self::isFogCode($dstName)) {
                throw new \Exception(_('Choose a file name that does not end in .php.'));
            }
            if (empty($file)) {
                throw new \Exception(
                    _('No external data to download the file from')
                );
            }
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_SUCCESS,
                [
                    'msg' => _('Starting download'),
                    'title' => _('Download Starting')
                ]
            );
        } catch (\Exception $e) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => $e->getMessage(),
                    'title' => _('Start Download Fail')
                ]
            );
        }
    }
}
