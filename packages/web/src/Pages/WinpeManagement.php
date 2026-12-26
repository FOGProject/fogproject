<?php
/**
 * WinPE boot media management page.
 *
 * PHP version 7.4+
 *
 * @category WinpeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Base\WimReadinessPage;
use FOG\Items\Image;
use FOG\Items\WinpeMedia;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\UploadLimit;
use FOG\Util\WinpeStore;

/**
 * WinPE boot media management page (#2914).
 *
 * A set of boot media is a name, a description and three files: a BCD store,
 * boot.sdi and boot.wim. The files go to the storage host over the SFTP
 * session of the Kernel Update path, under fixed names (WinpeStore). The page
 * never uses the name of an uploaded file. Every sub resolves in
 * Authorization::SUB_OVERRIDES under the `winpe` node.
 *
 * @category WinpeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WinpeManagement extends FOGPage
{
    use WimReadinessPage;
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'winpe';
    /**
     * Initializes the boot media page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('WinPE Boot Media Management');
        parent::__construct($name ?: $this->name);
        $this->headerData = [
            _('Name'),
            _('Description'),
            _('Status')
        ];
        $this->attributes = [[], [], []];
    }
    /**
     * The title of the create dialog (FOGPage::process()), as a whole
     * phrase. Protected, so no request can name it as a sub.
     *
     * @return string
     */
    protected function createModalTitle()
    {
        return _('Create New WinPE Boot Media');
    }
    /**
     * The words for the state of a media row.
     *
     * @param bool $complete whether all three files are recorded
     *
     * @return string
     */
    private static function _status(bool $complete): string
    {
        return $complete
            ? _('Ready')
            : _('Incomplete: upload all three files');
    }
    /**
     * Presents the media list.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('All WinPE Boot Media');
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $this->title . '</h4>';
        echo '</div>';
        echo '<div class="card-body" id="winpe-list">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'A set of boot media holds the three files a WinPE '
                    . 'client loads: a BCD store, boot.sdi and boot.wim. '
                    . 'A set shows Ready only when all three files are '
                    . 'stored.'
                )
            )
            . '</p>';
        $this->render(
            12,
            'dataTable',
            '',
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Serves the media as one JSON list.
     *
     * @return void
     */
    public function getWinpeList()
    {
        $data = [];
        $q = self::$DB->link()->prepare(
            'SELECT `wpmID`, `wpmName`, `wpmDescription`, '
            . '`wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`, '
            . '`wpmWimSHA256`, `wpmWimSize` '
            . 'FROM `winpeMedia` ORDER BY `wpmName`'
        );
        $q->execute();
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        foreach ($rows as $row) {
            $data[] = [
                'id' => (int)$row['wpmID'],
                'name' => (string)$row['wpmName'],
                'description' => (string)$row['wpmDescription'],
                'status' => self::_status(
                    WinpeMedia::valuesComplete(
                        [
                            'bcd' => [$row['wpmBcdSHA256'], $row['wpmBcdSize']],
                            'sdi' => [$row['wpmSdiSHA256'], $row['wpmSdiSize']],
                            'wim' => [$row['wpmWimSHA256'], $row['wpmWimSize']]
                        ]
                    )
                )
            ];
        }
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data], JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }
    /**
     * The posted WIM imaging flag (#3029): 1 when the box was checked.
     *
     * A browser sends a checkbox only when it is checked.
     *
     * @return int
     */
    private static function _postedWimImaging(): int
    {
        return null !== filter_input(INPUT_POST, 'wimImaging') ? 1 : 0;
    }
    /**
     * What the form says about the file a key holds now.
     *
     * @param string $key bcd, sdi or wim
     * @param bool   $new whether this is the create form
     *
     * @return string the help line under the input, escaped. Its ID is how
     *                fog.winpe.edit.js replaces it after a save
     */
    private function _fileHelp(string $key, bool $new): string
    {
        $rules = [
            'bcd' => _('The file must be a BCD store: a Windows registry hive that starts with "regf".'),
            'sdi' => _('The file must be a boot.sdi file that starts with "$SDI0001".'),
            'wim' => _('The file must be a boot.wim file, a Windows image that starts with "MSWIM".')
        ];
        $text = $rules[$key];
        if (!$new) {
            $hash = (string)$this->obj->get($key . 'SHA256');
            $text .= ' ' . ('' === $hash
                ? _('Not uploaded yet.')
                : sprintf(
                    _('Stored: %1$s bytes, SHA-256 %2$s. Choose a file only to replace it.'),
                    (string)(int)$this->obj->get($key . 'Size'),
                    $hash
                ));
        }
        return '<p class="form-text" id="winpe-help-' . $key . '">'
            . \Initiator::e($text)
            . '</p>';
    }
    /**
     * The name, the description and the three file inputs.
     *
     * The file inputs are not model columns, so each carries
     * data-fog-no-field. The browser sends the name of a file, and the
     * server ignores it.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _fields($isNew)
    {
        $name = $isNew ? '' : (string)$this->obj->get('name');
        $description = $isNew ? '' : (string)$this->obj->get('description');
        $wimImaging = !$isNew && 1 === (int)$this->obj->get('wimImaging')
            ? 'checked'
            : '';
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [
            self::makeLabel(
                $labelClass,
                'winpe',
                _('Name')
            ) => self::makeInput(
                'form-control winpename-input',
                'winpe',
                _('Name'),
                'text',
                'winpe',
                $name,
                true,
                false,
                -1,
                250,
                self::fogFieldIf(!$isNew, 'name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control winpedescription-input',
                'description',
                _('Description'),
                'description',
                $description,
                false,
                false,
                self::fogFieldIf(!$isNew, 'description')
            ),
            // The WIM imaging flag (#3029). Only a media built with the
            // WinPE PowerShell components can run the FOG script.
            self::makeLabel(
                $labelClass,
                'wimImaging',
                _('Use for WIM imaging')
            ) => self::makeInput(
                'winpewimimaging-input',
                'wimImaging',
                '',
                'checkbox',
                'wimImaging',
                '',
                false,
                false,
                -1,
                -1,
                $wimImaging . self::fogFieldIf(!$isNew, 'wimImaging')
            ) . '<p class="form-text">'
                . \Initiator::e(
                    _(
                        'A WIM deploy or capture task boots this media. The '
                        . 'media must hold the WinPE PowerShell components. '
                        . 'When more than one media is flagged, the oldest '
                        . 'one that shows Ready is used.'
                    )
                )
                . '</p>'
        ];
        $maxSize = UploadLimit::maxSizeNote();
        $label = '';
        foreach (WinpeStore::KEYS as $key) {
            $field = WinpeStore::FIELDS[$key];
            $accept = WinpeStore::ACCEPT[$key];
            $label = self::makeLabel(
                $labelClass,
                $field,
                WinpeStore::label($key) . $maxSize
            );
            $fields[$label] = self::makeInput(
                'form-control',
                $field,
                '',
                'file',
                $field,
                '',
                $isNew,
                false,
                -1,
                -1,
                self::fogNoField()
                . ('' !== $accept ? ' accept="' . $accept . '"' : '')
            ) . $this->_fileHelp($key, $isNew);
        }
        // $.apiCall draws the upload progress after this. Not on an input:
        // fog.common.js sets the value of each .filedisp to a file name.
        $fields[$label] .= '<div class="filedisp"></div>';
        return $fields;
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
     * Create new boot media.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'winpe',
            _('Create New WinPE Boot Media'),
            'WINPE_ADD_FIELDS',
            'WinpeMedia',
            null,
            'multipart/form-data'
        );
    }
    /**
     * Create new boot media, as the dialog of the list page. It posts to
     * addPost(), as the page does.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'winpe',
            'WINPE_ADD_FIELDS',
            'WinpeMedia',
            null,
            'multipart/form-data'
        );
    }
    /**
     * Stores the uploaded files of one media row, then records them.
     *
     * Runs after the row exists. Each file is described (SHA-256 and size)
     * before it goes up. The row records the values only after
     * WinpeStore::install() returned, so a failure leaves the row as it was.
     * A rollback that could not restore the old files empties the values, so
     * the row is incomplete and never usable.
     *
     * @param WinpeMedia $media the stored row
     * @param array      $files key => local temporary file
     *
     * @throws \RuntimeException with a message for the page
     *
     * @return void
     */
    private function _storeFiles(WinpeMedia $media, array $files)
    {
        $described = [];
        foreach ($files as $key => $local) {
            $described[$key] = WinpeStore::describe($local);
        }
        set_time_limit(0);
        // One change to a media's files at a time. Taken before the stored
        // values are read, so the values written back for a file this upload
        // keeps cannot be replaced underneath it by another edit.
        $lock = $media->lockFiles();
        if (null === $lock) {
            throw new \RuntimeException(
                _('Another change to this WinPE media is in progress. Try again when it finishes.')
            );
        }
        try {
            // A delete that held the lock first has removed the row and the
            // folder. Storing now would leave files with no row to name them.
            if (!$media->rowExists()) {
                throw new \RuntimeException(
                    _('This WinPE media was deleted. Its files were not stored.')
                );
            }
            $this->_storeFilesLocked($media, $files, $described);
        } finally {
            WinpeMedia::unlockFiles($lock);
        }
    }
    /**
     * The body of _storeFiles(), run while the media's lock is held.
     *
     * @param WinpeMedia $media     The row, saved, with an id.
     * @param array      $files     key => local path of each new file.
     * @param array      $described key => [sha256, size] of each new file.
     *
     * @throws \RuntimeException with a message for the page
     *
     * @return void
     */
    private function _storeFilesLocked(WinpeMedia $media, array $files, array $described)
    {
        // The stored values now, read fresh, for the files this upload does
        // not replace and for a rollback.
        $previous = $media->storedFiles();
        $cleared = false;
        $session = WinpeStore::transport();
        try {
            WinpeStore::install(
                $session,
                WinpeStore::baseDir(),
                (int)$media->get('id'),
                $files,
                // After the upload and before the first rename: the row is
                // incomplete while the folder holds a mixed set.
                function () use ($media, &$cleared) {
                    $cleared = true;
                    if (!$media->clearFiles()->writeFiles()) {
                        throw new \RuntimeException(
                            _('Failed to mark the media incomplete before replacing its files.')
                        );
                    }
                }
            );
        } catch (\RuntimeException $e) {
            if (WinpeStore::ROLLBACK_FAILED === $e->getCode()) {
                // The values stay empty: the folder holds no usable set.
                $media->clearFiles()->writeFiles();
                throw new \RuntimeException(
                    $e->getMessage()
                    . ' '
                    . _('The previous files could not be restored. The media is incomplete. Upload all three files again.')
                );
            }
            // The old files are back, so the old values are true again. If
            // this write fails the row stays incomplete, which is safe.
            if ($cleared) {
                $media->recordFiles($previous)->writeFiles();
            }
            throw $e;
        } finally {
            $session->close();
        }
        $media->recordFiles($previous)->recordFiles($described);
        if (!$media->writeFiles()) {
            $media->clearFiles()->writeFiles();
            throw new \RuntimeException(
                _('The files are stored, but the database was not updated. The media is incomplete.')
            );
        }
    }
    /**
     * When submitted to add post this is what's run
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'WinpeMedia',
            'WINPE_ADD',
            _('WinPE boot media added!'),
            _('WinPE Boot Media Create Success'),
            _('WinPE Boot Media Create Fail'),
            function (&$serverFault) {
                // The files are checked before any row exists. A refusal is
                // an InvalidArgumentException, which becomes a 400.
                $files = WinpeStore::collectUploads($_FILES);
                if (count($files) < count(WinpeStore::KEYS)) {
                    throw new \InvalidArgumentException(
                        _('Choose all three files: the BCD store, boot.sdi and boot.wim.')
                    );
                }
                // The row is made with empty hashes, so it is incomplete
                // until the files are in place.
                $Media = (new WinpeMedia())
                    ->set('name', trim((string)filter_input(INPUT_POST, 'winpe')))
                    ->set(
                        'description',
                        trim((string)filter_input(INPUT_POST, 'description'))
                    )
                    ->set('wimImaging', self::_postedWimImaging());
                if (!self::savePlainInsert($Media, _('Add WinPE boot media failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add WinPE boot media failed!'));
                }
                try {
                    $this->_storeFiles($Media, $files);
                } catch (\Throwable $e) {
                    $serverFault = true;
                    // Take the half-made row away. If that fails too, the
                    // row stays, shows Incomplete, and the edit page can
                    // upload the files again.
                    $Media->destroy();
                    throw new \Exception($e->getMessage());
                }
                return $Media;
            }
        );
    }
    /**
     * Displays the General tab.
     *
     * @return void
     */
    public function winpeGeneral()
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
            'WINPE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'WinpeMedia' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);
        $this->renderGeneralForm(
            'winpe',
            $rendered,
            $buttons,
            'multipart/form-data'
        );
        $this->wimReadinessBox();
    }
    /**
     * Every enabled storage node: the media is for all of them (#3670).
     *
     * @throws \Exception 404 when the media does not exist
     *
     * @return Image|null always null
     */
    protected function wimReadinessImage(): ?Image
    {
        if (!$this->obj->isValid()) {
            throw new \Exception(
                _('No such boot media.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        return null;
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
                'id' => 'winpe-general',
                'generator' => function () {
                    $this->winpeGeneral();
                }
            ]
        ];
        $this->renderEditTabs($tabData, $this->obj);
        $this->wimReadinessDialog();
    }
    /**
     * A description as the edit form can express it, to compare two.
     *
     * A browser sends a textarea with CRLF line breaks. A description
     * stored through the API may hold bare LF or outer spaces.
     *
     * @param string $text a posted or a stored description
     *
     * @return string
     */
    private static function _comparable(string $text): string
    {
        return trim((string)preg_replace('/\r\n?/', "\n", $text));
    }
    /**
     * The files chosen on the edit form, checked.
     *
     * A method of its own so a test can stand in for is_uploaded_file(),
     * which is true only for a real HTTP upload.
     *
     * @throws \InvalidArgumentException with the refusal
     *
     * @return array key => local temporary path
     */
    protected function _postedFiles()
    {
        return WinpeStore::collectUploads($_FILES);
    }
    /**
     * Submit the edit function.
     *
     * The name and the description are saved first, so a refusal (an empty
     * or a taken name) happens before any file moves. Then the files that
     * were chosen replace the stored ones. Any subset of the three may be
     * replaced.
     *
     * When the name, the description and the WIM imaging switch are as
     * stored and no file was chosen, nothing is written and the answer says
     * so (#3786). A chosen file is always stored, even an identical one.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'WinpeMedia',
            'WINPE_EDIT',
            _('WinPE boot media updated!'),
            _('WinPE Boot Media Update Success'),
            _('WinPE Boot Media Update Fail'),
            function (&$serverFault) {
                global $tab;
                if ('winpe-general' !== $tab) {
                    return;
                }
                $files = $this->_postedFiles();
                $name = trim((string)filter_input(INPUT_POST, 'winpe'));
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $wimImaging = self::_postedWimImaging();
                if (!count($files)
                    && $name === (string)$this->obj->get('name')
                    && self::_comparable($description) === self::_comparable(
                        (string)$this->obj->get('description')
                    )
                    && $wimImaging === (int)$this->obj->get('wimImaging')
                ) {
                    $this->editPostMessage = _('No changes to save.');
                    return;
                }
                $this->obj
                    ->set('name', $name)
                    ->set('description', $description)
                    ->set('wimImaging', $wimImaging);
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('WinPE boot media update failed!'));
                }
                if (!count($files)) {
                    return;
                }
                try {
                    $this->_storeFiles($this->obj, $files);
                } catch (\Throwable $e) {
                    $serverFault = true;
                    throw new \Exception(
                        _('The name and description were saved. The files were not replaced.')
                        . ' ' . $e->getMessage()
                    );
                }
                // The page stays open, so it needs the new "Stored" lines.
                $help = [];
                foreach (WinpeStore::KEYS as $key) {
                    $help[$key] = $this->_fileHelp($key, false);
                }
                $this->editPostReveal = ['fileHelp' => $help];
            }
        );
    }
    /**
     * Deletes the selected media, one after the other.
     *
     * Each one goes through WinpeMedia::destroy() and not through
     * Route::deletemass(): only destroy() removes the folder, refuses a media
     * that a menu entry uses, and deletes the media's own menu entry. A media
     * that is not deleted does not stop the others, and the answer names it
     * with the reason.
     *
     * @return void
     */
    public function deletemulti()
    {
        header('Content-type: application/json');
        $title = _('Remove Fail');
        $selected = self::_mediaIDs(
            filter_input(
                INPUT_POST,
                'remitems',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            )
        );
        if ([] === $selected) {
            self::sendFail(
                new \Exception(
                    _('No WinPE boot media is selected.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                ),
                $title
            );
        }
        Authorization::requirePageObjectScopeMass($this->node, $selected);
        $removing = $selected;
        self::$HookManager->processEvent(
            'MULTI_REMOVE',
            ['removing' => &$removing]
        );
        $removing = self::_mediaIDs($removing);
        // The selected media stay in the list, so the answer also names one
        // that a listener took out.
        $ids = $selected + $removing;
        $done = [];
        $failed = [];
        foreach ($ids as $id) {
            $media = new WinpeMedia($id);
            $name = $media->isValid()
                ? (string)$media->get('name')
                : sprintf(_('ID %d'), $id);
            $reason = isset($removing[$id])
                ? self::_deleteOne($media)
                : _('A plugin refused the delete.');
            if ('' === $reason) {
                $done[$id] = $name;
            } else {
                $failed[$id] = sprintf(
                    _('Not deleted: %1$s. %2$s'),
                    $name,
                    $reason
                );
            }
        }
        if (count($ids) > 1) {
            // Each destroy() put its media on the audit row of this request,
            // which would then name only the last one.
            Audit::identify($this->node, 0);
        }
        $outcome = Audit::ALLOWED;
        if ([] !== $failed) {
            $outcome = [] === $done ? Audit::FAILED : Audit::PARTIAL;
        }
        Audit::markOutcome(
            $outcome,
            sprintf(
                'deleted %d of %d boot media (IDs deleted: %s; not deleted: %s)',
                count($done),
                count($ids),
                implode(',', array_keys($done)) ?: 'none',
                implode(',', array_keys($failed)) ?: 'none'
            )
        );
        $lines = array_values($failed);
        if ([] !== $done) {
            array_unshift(
                $lines,
                sprintf(_('Deleted: %s.'), implode(', ', $done))
            );
        }
        $this->jsonSend(
            [] === $failed
                ? HTTPResponseCodes::HTTP_SUCCESS
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            (string)json_encode(
                [
                    [] === $failed ? 'msg' : 'error' => implode("\n", $lines),
                    'title' => [] === $failed ? _('Delete Success') : $title
                ],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * The media IDs in a list from a request or a hook listener.
     *
     * Not positiveIntIds(), which casts: '5 old' or true is no ID, and must
     * not delete media 5 or media 1.
     *
     * @param mixed $values the list; anything else has no IDs
     *
     * @return array<int, int> each ID one time, by ID
     */
    private static function _mediaIDs($values): array
    {
        $ids = [];
        foreach (is_array($values) ? $values : [] as $value) {
            $id = is_bool($value) ? false : filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if (false !== $id) {
                $ids[$id] = $id;
            }
        }
        return $ids;
    }
    /**
     * Deletes one media of the selection.
     *
     * The lock is held around destroy(), which takes it again: the database
     * counts the locks of one connection. So the row is read while no other
     * request can change the media, and a media that another request deleted
     * first is not reported as deleted by this one.
     *
     * @param WinpeMedia $media the media
     *
     * @return string why it was not deleted, or '' when it was
     */
    private static function _deleteOne(WinpeMedia $media): string
    {
        $gone = _('It does not exist any more.');
        if (!$media->isValid()) {
            return $gone;
        }
        $lock = $media->lockFiles();
        if (null === $lock) {
            return _('Another change to this WinPE media is in progress. Try again when it finishes.');
        }
        try {
            if (!$media->rowExists()) {
                return $gone;
            }
            if ($media->destroy()) {
                return '';
            }
        } catch (\InvalidArgumentException $e) {
            // The refusal of a media that a menu entry uses.
            return $e->getMessage();
        } catch (\Throwable $e) {
            self::logFault('WinPE media delete: ' . $e->getMessage());
        } finally {
            WinpeMedia::unlockFiles($lock);
        }
        return _('Its files on the storage host, or its record, could not be removed.');
    }
}
