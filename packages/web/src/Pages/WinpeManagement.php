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
use FOG\Router\Route;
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
     * The three files of a media row, as WinpeMedia::valuesComplete() reads
     * them.
     *
     * @param array $row a row of `winpeMedia` with the hash and size columns
     *
     * @return array key (bcd, sdi, wim) => [sha256, size]
     */
    private static function _rowFiles(array $row): array
    {
        return [
            'bcd' => [$row['wpmBcdSHA256'], $row['wpmBcdSize']],
            'sdi' => [$row['wpmSdiSHA256'], $row['wpmSdiSize']],
            'wim' => [$row['wpmWimSHA256'], $row['wpmWimSize']]
        ];
    }
    /**
     * The keys of the files that a media does not have.
     *
     * @param array $files key (bcd, sdi, wim) => [sha256, size]
     *
     * @return string[]
     */
    private static function _missingFiles(array $files): array
    {
        return array_values(
            array_filter(
                WinpeStore::KEYS,
                static function (string $key) use ($files): bool {
                    // The one rule of "complete", asked about one file: a set
                    // of three files like this one.
                    return !WinpeMedia::valuesComplete(
                        array_fill_keys(WinpeStore::KEYS, $files[$key])
                    );
                }
            )
        );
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
     * How many media the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_MEDIA_ROWS = 200;
    /**
     * WinPE Boot Media -> Overview: the WIM imaging readiness of the server,
     * then the media on the left and one media's summary on the right
     * (#3842). The shape of Snapins -> Overview.
     *
     * The page needs winpe.view, as the list does. With ?id=N the page opens
     * with media N selected.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('WinPE Boot Media Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // Here and not in the pane: the pane is replaced on every selection.
        // The shell is not a card, so the gap between two cards needs a
        // class.
        echo '<div class="mb-3">';
        $this->wimReadinessBox(true);
        echo '</div>';
        // The shell is shared with the other Overview pages; the selected
        // media's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'winpe-media',
                'node' => 'winpe',
                'listSub' => 'getOverviewMedia',
                'itemsKey' => 'media',
                'badgeKey' => 'missing',
                'selected' => $selected,
                'listTitle' => _('WinPE Boot Media'),
                'searchLabel' => _('Search boot media'),
                'emptyText' => _('Select a boot media to see its summary.'),
                'i18n' => [
                    'noItems' => _('No boot media matches.'),
                    'more' => _('Showing the first %d boot media. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this boot media.'),
                    'gone' => _('This boot media no longer exists.')
                ]
            ]
        );
        $this->wimReadinessDialog();
    }
    /**
     * One media's summary, as an HTML fragment for the Overview page.
     *
     * @return void
     */
    public function overviewPane()
    {
        $this->_requireMedia();
        echo $this->_overviewHtml();
    }
    /**
     * The same summary as JSON, for the refresh of the pane.
     *
     * @return void
     */
    public function getOverview()
    {
        $this->_requireMedia();
        header('Content-type: application/json');
        static::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(
                ['content' => $this->_overviewHtml()],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * Answers 404 for a request that names no media. An ID that no media has
     * gets its 404 from the constructor of FOGPage.
     *
     * @return void
     */
    private function _requireMedia(): void
    {
        if (!$this->obj->isValid()) {
            header('Content-type: application/json');
            static::jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                (string)json_encode(['error' => _('No such boot media.')])
            );
        }
    }
    /**
     * The summary of the loaded media: its status, its files and what uses
     * it.
     *
     * fog.winpe.overview.js asks for it again every 10 seconds and draws it
     * only when it is not the same.
     *
     * @return string
     */
    private function _overviewHtml(): string
    {
        $id = (int)$this->obj->get('id');
        $description = trim((string)$this->obj->get('description'));
        $files = $this->obj->storedFiles();
        $missing = self::_missingFiles($files);
        $size = array_sum(array_column($files, 1));
        $html = '<div id="winpe-overview-card" data-media-id="' . $id . '">'
            . '<h3 class="h5 mb-3"><a href="?node=winpe&sub=edit&id=' . $id . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a></h3>';
        if ('' !== $description) {
            $html .= '<p>' . nl2br(\Initiator::e($description)) . '</p>';
        }
        $html .= self::renderStatTiles(
            [
                [
                    // Not _status(): its long text does not fit a tile, and
                    // the Files card names what is missing.
                    'value' => [] === $missing ? _('Ready') : _('Incomplete'),
                    'label' => _('Status')
                ],
                [
                    'value' => 1 === (int)$this->obj->get('wimImaging')
                        ? _('On')
                        : _('Off'),
                    'label' => _('WIM imaging')
                ],
                [
                    'value' => $size > 0 ? self::formatByteSize($size) : 0,
                    'label' => _('Total size')
                ]
            ],
            4
        );
        $html .= '<div class="card card-primary card-outline">'
            . '<div class="card-header"><h4 class="card-title">'
            . _('Files') . '</h4></div>'
            . '<div class="card-body table-responsive">'
            . '<table class="table table-sm table-striped mb-0"><thead><tr>';
        foreach ([_('File'), _('Size'), _('SHA-256')] as $heading) {
            $html .= '<th scope="col">' . \Initiator::e($heading) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach (WinpeStore::KEYS as $key) {
            list($hash, $bytes) = $files[$key];
            $html .= '<tr><td>' . \Initiator::e(WinpeStore::label($key)) . '</td>'
                . (in_array($key, $missing, true)
                    ? '<td colspan="2">' . \Initiator::e(_('Not uploaded yet.')) . '</td>'
                    : '<td class="text-nowrap">'
                        . \Initiator::e(self::formatByteSize($bytes))
                        . '</td><td><code class="text-break">'
                        . \Initiator::e($hash) . '</code></td>')
                . '</tr>';
        }
        $html .= '</tbody></table></div></div>'
            . '<div class="card card-primary card-outline">'
            . '<div class="card-header"><h4 class="card-title">'
            . _('Used by') . '</h4></div>'
            . '<div class="card-body">' . $this->_overviewEntries($id);
        $task = WinpeMedia::forWimTask(false, false);
        return $html . '<p class="mb-0">' . \Initiator::e(
            (null !== $task && $id === (int)$task->get('id')
                ? _('A WIM deploy or capture task boots this media now.')
                : _('A WIM deploy or capture task does not boot this media now.'))
            . ' '
            . _('An ARM client and a 32-bit UEFI client cannot run a WIM task.')
        ) . '</p></div></div>'
            . '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p></div>';
    }
    /**
     * The iPXE menu entries that boot the loaded media.
     *
     * A user without ipxe.view gets the names with no link.
     *
     * @param int $id the ID of the media
     *
     * @return string
     */
    private function _overviewEntries(int $id): string
    {
        $names = $this->obj->menuEntryNames();
        if ([] === $names) {
            return '<p>' . _('No iPXE menu entry boots this media.') . '</p>';
        }
        // A list for each name: two entries can have the same one.
        $entryIDs = [];
        if (Authorization::can('ipxe.view')) {
            foreach (Route::getNames('pxemenuoptions', ['winpeID' => $id]) as $entry) {
                $entryIDs[(string)$entry->name][] = (int)$entry->id;
            }
        }
        $html = '<ul class="list-unstyled">';
        foreach ($names as $name) {
            $text = \Initiator::e($name);
            if (!empty($entryIDs[$name])) {
                $text = '<a href="?node=ipxe&sub=edit&id='
                    . array_shift($entryIDs[$name]) . '">' . $text . '</a>';
            }
            if (WinpeMedia::menuEntryName($id) === $name) {
                // ms-1 and not a space: the page output drops a space
                // between two tags.
                $text .= '<span class="badge text-bg-secondary ms-1">'
                    . _('Automatic') . '</span>';
            }
            $html .= '<li class="mb-1">' . $text . '</li>';
        }
        return $html . '</ul>';
    }
    /**
     * The media list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewMedia()
    {
        header('Content-type: application/json');
        static::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(
                self::overviewMedia(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere('winpe', '`winpeMedia`.`wpmID`')
                ),
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * The media, filtered by name, each with the number of files it does not
     * have. A media that is Ready has 0, which draws no badge.
     *
     * @param string      $search     Text the name must contain; '' for all.
     * @param string|null $mediaWhere The media scope fragment, or null for
     *                                none. Core does not scope media; a
     *                                plugin may.
     *
     * @return array ['media' => [id, name, missing, badgeClass], 'more' => bool]
     */
    public static function overviewMedia($search, $mediaWhere = null)
    {
        $sql = 'SELECT `wpmID`, `wpmName`, '
            . '`wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`, '
            . '`wpmWimSHA256`, `wpmWimSize` '
            . 'FROM `winpeMedia` WHERE 1=1'
            . (null === $mediaWhere ? '' : ' AND (' . $mediaWhere . ')');
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `wpmName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `wpmName` ASC, `wpmID` ASC LIMIT '
            . (self::OVERVIEW_MEDIA_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $media = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_MEDIA_ROWS) as $row) {
            $media[] = [
                'id' => (int)$row['wpmID'],
                'name' => (string)$row['wpmName'],
                'missing' => count(self::_missingFiles(self::_rowFiles($row))),
                'badgeClass' => 'text-bg-warning'
            ];
        }
        return [
            'media' => $media,
            'more' => count($rows) > self::OVERVIEW_MEDIA_ROWS
        ];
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
                    WinpeMedia::valuesComplete(self::_rowFiles($row))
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
     * The Overview asks with no media (#3842). A request that names a media
     * which does not exist gets its 404 from the constructor of FOGPage.
     *
     * @return Image|null always null
     */
    protected function wimReadinessImage(): ?Image
    {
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
