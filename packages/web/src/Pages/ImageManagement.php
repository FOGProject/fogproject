<?php
/**
 * Image management page
 *
 * PHP version 7.4+
 *
 * @category ImageManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Audit\ImagingStats;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGPage;
use FOG\Base\WimReadinessPage;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Exception\ServerFault;
use FOG\Items\Architecture;
use FOG\Items\BootPin;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\TaskType;
use FOG\Managers\ArchitectureManager;
use FOG\Managers\ImageAssociationManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImagePartitionTypeManager;
use FOG\Managers\ImageTypeManager;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\OSManager;
use FOG\Managers\RemoteImageManager;
use FOG\Managers\StorageGroupManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Util\CaptureFacts;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageEngineChange;
use FOG\Util\ImageEngineJob;
use FOG\Util\ImageMoveJob;
use FOG\Util\ImageGenerations;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\WimEdition;
use FOG\Util\WimImport;

/**
 * Image management page
 *
 * @category ImageManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageManagement extends FOGPage
{
    use WimReadinessPage;
    /**
     * The node this works off of.
     *
     * @var string
     */
    public $node = 'image';
    /**
     * Initializes the image class.
     *
     * @param string $name The name to load this as.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Image Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Image Name'),
            _('Architecture'),
            _('Sector Size'),
            _('Protected'),
            _('Enabled'),
            _('Replicate'),
            _('Captured')
        ];
        // Each <th> carries its DataTables data key, the same contract the
        // host grid uses. fog.image.list.js builds both its column list and
        // its columnDefs targets from these rather than from hardcoded
        // indexes: the renders here used to be pinned to targets 1 and 2, so
        // inserting Architecture at position 1 slid the lock render onto the
        // new column and the enabled render onto Protected, silently. Names
        // cannot slide.
        $this->attributes = [
            ['data-col' => 'mainlink'],
            ['data-col' => 'arch'],
            ['data-col' => 'sectorsize'],
            ['data-col' => 'protected'],
            ['data-col' => 'isEnabled'],
            ['data-col' => 'toReplicate'],
            ['data-col' => 'deployed']
        ];
    }
    /**
     * The folder in front of the image path, as the start of an input group.
     *
     * @param string $path the folder, empty for none
     *
     * @return string
     */
    private static function _pathPrefix(string $path): string
    {
        return '' === $path
            ? ''
            : '<span class="input-group-text mw-100 text-wrap text-break text-start">' . \Initiator::e(rtrim($path, '/') . '/') . '</span>';
    }
    /**
     * The row "Storage pool" of the create form, and the folder of the default
     * pool. The row is empty when there is only one pool.
     *
     * @param int $groupID the storage group of the form, 0 for the first one
     *
     * @return array{row: array<string, string>, path: string}
     */
    private static function _poolChoices(int $groupID): array
    {
        $groupID = $groupID ?: self::minId(Route::getIds('storagegroup', false));
        $nodeID = StorageNode::groupMasterID((int)$groupID);
        $pools = null === $nodeID ? [] : StoragePools::imagePools((int)$groupID, $nodeID);
        $path = '';
        $options = '';
        foreach ($pools as $pool) {
            $folder = \Initiator::e($pool['path']);
            if ($pool['default']) {
                $path = $pool['path'];
            }
            $options .= '<option value="' . ($pool['default'] ? '' : $pool['id']) . '"'
                . ' data-path="' . $folder . '">'
                . ($pool['default'] ? sprintf(_('Default pool (%s)'), $folder) : $folder)
                . '</option>';
            // No folder: FOG chooses it when the image is saved.
            $options .= $pool['default'] ? '<option value="auto">' . _('Automatic (most free space)') . '</option>' : '';
        }
        $row = [];
        if (count($pools) > 1) {
            $label = self::makeLabel('col-sm-3 col-form-label', 'storagePoolID', _('Storage pool'));
            $row[$label] = '<select name="storagePoolID" id="storagePoolID" class="form-control">'
                . $options
                . '</select><p class="form-text">'
                . sprintf(
                    _('This sets the folder on %s. Other storage nodes use their own default pool.'),
                    \Initiator::e((new StorageNode($nodeID))->get('name'))
                )
                . ' ' . _('Automatic chooses when you save the image. The image then stays in that pool.')
                . '</p>';
        }
        return ['row' => $row, 'path' => $path];
    }
    /**
     * The row "Storage pool" and the path prefix for another storage group of
     * the create form.
     *
     * @return void
     */
    public function addPoolChoices()
    {
        header('Content-type: application/json');
        try {
            $choices = self::_poolChoices((int)filter_input(INPUT_GET, 'storagegroup'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Storage pool'));
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['row' => self::formFields($choices['row']), 'path' => $choices['path']])
        );
    }
    /**
     * The attribute of a field that only one imaging engine uses (#3385).
     *
     * A WIM image (#3029) has no image type, partition, Image Manager or
     * compression. FOS never deploys it, so it has no boot entry cleanup
     * (#3567). WIM Compression (#3384) and the recovery partition option
     * (#3578) are only for a WIM image. A hidden field still posts its value.
     *
     * @param string $engine ImagingEngine::PARTCLONE or ImagingEngine::WIM
     *
     * @return string
     */
    private static function _forEngine($engine)
    {
        return self::fieldWhen(['engine' => [$engine]]);
    }
    /**
     * The label and tooltip of the cleanBootEntries setting, the same on the
     * add and edit forms (#3567).
     *
     * @param string $labelClass the label class of the form
     *
     * @return string
     */
    private static function _cleanBootEntriesLabel($labelClass)
    {
        return self::makeLabel(
            $labelClass,
            'cleanBootEntries',
            _('Remove dead UEFI boot entries')
            . '&nbsp;&nbsp;'
            . self::makeInfoTooltip(
                'icon fas fa-circle-info fa-lg hand',
                'image-clean-boot-entries-info',
                _(
                    'After a deploy of the whole image, FOS removes a UEFI'
                    . ' boot entry when this deploy removed its partition, or'
                    . ' when its boot file is missing from the disk. The'
                    . ' additional choice also removes known system loader'
                    . ' entries for partitions on no connected disk. This'
                    . ' includes a system on a disk unplugged during the'
                    . ' deploy. The setting does nothing in BIOS mode.'
                )
            )
        );
    }

    /**
     * The boot entry cleanup select shared by the image forms.
     *
     * @param int    $selected the cleanup setting
     * @param string $extra    additional field attributes
     *
     * @return string
     */
    private static function _cleanBootEntriesSelect($selected, $extra = '')
    {
        $labels = [
            _('Off'),
            _('Remove dead UEFI boot entries'),
            _('Also remove disconnected disk entries'),
        ];
        // Disabled too, not only hidden, so a WIM image posts no value and
        // stores Off.
        $when = ['engine' => [ImagingEngine::PARTCLONE]];
        $select = '<select id="cleanBootEntries" name="cleanBootEntries" class="form-control"'
            . $extra . self::fieldWhen($when, [], $when) . '>';
        foreach ($labels as $value => $label) {
            $select .= '<option value="' . $value . '"'
                . ($value === $selected ? ' selected' : '')
                . '>' . $label . '</option>';
        }
        return $select . '</select>';
    }

    /**
     * Read the form mode, including the empty value of the old checkbox.
     *
     * @return int
     */
    private static function _postedCleanBootEntries(): int
    {
        $value = $_POST['cleanBootEntries'] ?? null;
        if ('2' === $value) {
            return 2;
        }
        return (int)in_array($value, ['', '1', 'on'], true);
    }
    /**
     * The WIM Compression select of the add and edit forms (#3384).
     *
     * @param mixed  $selected The level to select; any other value selects
     *                         the default
     * @param string $extra    More attributes: the edit form declares the
     *                         column with fogField()
     *
     * @return string
     */
    private static function _wimCompressSelect($selected, $extra = '')
    {
        if (!in_array($selected, ImagingEngine::WIM_COMPRESS_LEVELS, true)) {
            $selected = ImagingEngine::WIM_COMPRESS_DEFAULT;
        }
        $labels = [
            'none' => _('None'),
            'fast' => _('Fast (XPRESS)'),
            'max' => _('Maximum (LZX)'),
        ];
        $select = '<select id="wimCompress" name="wimCompress" class="form-control"'
            . $extra . self::_forEngine(ImagingEngine::WIM) . '>';
        foreach (ImagingEngine::WIM_COMPRESS_LEVELS as $level) {
            $select .= '<option value="' . $level . '"'
                . ($level === $selected ? ' selected' : '')
                . '>' . $labels[$level] . '</option>';
        }
        return $select . '</select>';
    }
    /**
     * The label and tooltip of the wimRecovery checkbox, the same on the add
     * and edit forms (#3578).
     *
     * @param string $labelClass the label class of the form
     *
     * @return string
     */
    private static function _wimRecoveryLabel($labelClass)
    {
        return self::makeLabel(
            $labelClass,
            'wimRecovery',
            _('Create a recovery partition')
            . '&nbsp;&nbsp;'
            . self::makeInfoTooltip(
                'icon fas fa-circle-info fa-lg hand',
                'image-wim-recovery-info',
                _(
                    'The deploy adds a recovery partition with the Windows'
                    . ' repair tools (WinRE). It uses about 1 GB of the disk.'
                )
            )
        );
    }
    /**
     * The label and tooltip of the wimFastStartupOff checkbox, the same on the
     * add and edit forms (#3790). Both engines have it (#4014). The field name
     * keeps "wim" because the API has it.
     *
     * @param string $labelClass the label class of the form
     *
     * @return string
     */
    private static function _wimFastStartupOffLabel($labelClass)
    {
        return self::makeLabel(
            $labelClass,
            'wimFastStartupOff',
            _('Turn off Fast Startup')
            . '&nbsp;&nbsp;'
            . self::makeInfoTooltip(
                'icon fas fa-circle-info fa-lg hand',
                'image-wim-fast-startup-off-info',
                _(
                    'The deploy turns off Fast Startup in the deployed Windows,'
                    . ' so a shutdown there is a full shutdown. This affects'
                    . ' Windows images only. It changes the deployed computer,'
                    . ' not the image and not the source computer. A Partclone'
                    . ' deploy needs a FOS that knows this option.'
                )
            )
        );
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $image = filter_input(INPUT_POST, 'image');
        $description = filter_input(INPUT_POST, 'description');
        $storagegroup = (int)filter_input(INPUT_POST, 'storagegroup');
        $os = (int)filter_input(INPUT_POST, 'os');
        $imagetype = (int)filter_input(INPUT_POST, 'imagetype');
        $imagepartitiontype = (int)filter_input(INPUT_POST, 'imagepartitiontype');
        $compress = (int)filter_input(INPUT_POST, 'compression');
        $imagemanage = filter_input(INPUT_POST, 'imagemanage');
        $path = filter_input(INPUT_POST, 'path');
        // Kept on a failed submit, as the other fields are.
        $engine = filter_input(INPUT_POST, 'engine');
        if ($storagegroup > 0) {
            $sgID = $storagegroup;
        } else {
            $sgID = self::minId(Route::getIds('storagegroup', false));
        }
        $StorageGroups = (new StorageGroupManager())
            ->buildSelectBox(
                $sgID,
                '',
                'id'
            );
        $pools = self::_poolChoices((int)$sgID);
        $OSs = (new OSManager())
            ->buildSelectBox($os);
        $itID = 1;
        if ($imagetype > 0) {
            $itID = $imagetype;
        }
        $ImageTypes = (new ImageTypeManager())
            ->buildSelectBox(
                $itID,
                '',
                'id',
                '',
                false,
                'id',
                '',
                self::_forEngine(ImagingEngine::PARTCLONE)
            );
        $iptID = 1;
        if ($imagepartitiontype > 0) {
            $iptID = $imagepartitiontype;
        } else {
            $iptID = 1;
        }
        $ImagePartitionTypes = (new ImagePartitionTypeManager())
            ->buildSelectBox(
                $iptID,
                '',
                'id',
                '',
                false,
                'id',
                '',
                self::_forEngine(ImagingEngine::PARTCLONE)
            );
        $compression = self::getSetting('FOG_PIGZ_COMP');
        if ($compress < 0 || $compress > 22) {
            $compression = $compress;
        }
        if (!isset($imagemanage)) {
            $imagemanage = self::getSetting('FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT');
        }
        $format = sprintf(
            '<select name="imagemanage" id="imagemanage" class="form-control"'
            . self::_forEngine(ImagingEngine::PARTCLONE)
            . '>'
            . '<option value="0"%s>%s</option>'
            . '<option value="1"%s>%s</option>'
            . '<option value="2"%s>%s</option>'
            . '<option value="3"%s>%s</option>'
            . '<option value="4"%s>%s</option>'
            . '<option value="5"%s>%s</option>'
            . '<option value="6"%s>%s</option>'
            . '</select>',
            (
                $imagemanage == 0 ?
                ' selected' :
                ''
            ),
            _('Partclone Gzip'),
            (
                $imagemanage == 1 ?
                ' selected' :
                ''
            ),
            _('Partimage'),
            (
                $imagemanage == 2 ?
                ' selected' :
                ''
            ),
            _('Partclone Gzip Split 200MiB'),
            (
                $imagemanage == 3 ?
                ' selected' :
                ''
            ),
            _('Partclone Uncompressed'),
            (
                $imagemanage == 4 ?
                ' selected' :
                ''
            ),
            _('Partclone Uncompressed Split 200MiB'),
            (
                !$imagemanage || $imagemanage == 5 ?
                ' selected' :
                ''
            ),
            _('Partclone Zstd'),
            (
                $imagemanage == 6 ?
                ' selected' :
                ''
            ),
            _('Partclone Zstd Split 200MiB')
        );

        $labelClass = 'col-sm-3 col-form-label';

        return [
            // Input/Textarea elements
            self::makeLabel(
                $labelClass,
                'image',
                _('Image Name')
            ) => self::makeInput(
                'form-control imagename-input',
                'image',
                _('Image Name'),
                'text',
                'image',
                $image,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Image Description')
            ) => self::makeTextarea(
                'form-control imagedescription-input',
                'description',
                _('Image Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'path',
                _('Image Path')
            ) => '<div class="input-group">'
            . self::_pathPrefix($pools['path'])
            . self::makeInput(
                'form-control imagepath-input',
                'path',
                _('Image Path'),
                'text',
                'path',
                $path,
                true
            )
            . '</div>',
            self::makeLabel(
                $labelClass,
                'compression',
                _('Image Compression Rating')
            ) => self::makeInput(
                'form-control slider imagecompression-input',
                'compression',
                '19',
                'text',
                'compression',
                $compression,
                false,
                false,
                -1,
                -1,
                'data-slider-min="0" '
                . 'data-slider-max="22" '
                . 'data-slider-step="1" '
                . 'data-slider-value="' . $compression . '" '
                . 'data-slider-orientation="horizontal" '
                . 'data-slider-selection="before" '
                . 'data-slider-tooltip="show" '
                . 'data-slider-id="blue" '
                . self::_forEngine(ImagingEngine::PARTCLONE)
            ),
            // Image Select elements.
            self::makeLabel(
                $labelClass,
                'storagegroup',
                _('Image Storage Group')
            ) => $StorageGroups
        ] + $pools['row'] + [
            self::makeLabel(
                $labelClass,
                'os',
                _('Image Operating System')
            ) => $OSs,
            self::makeLabel(
                $labelClass,
                'imagetype',
                _('Image Type')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'image-type-info',
                    sprintf(
                        _(
                            'Image Type is a very important setting and can have'
                            . ' a major impact on how your imaging works or fails.'
                            . ' Please read more about the different image types'
                            . ' and how to use them'
                            . ' %1$sin our wiki%2$s before you choose!'
                        ),
                        '<a href="https://wiki.fogproject.org/wiki/index.php'
                        . '?title=Managing_FOG#Images" target="_blank">',
                        '</a>'
                    )
                )
            ) => $ImageTypes,
            // WIM images are captured and deployed through WinPE (#3029).
            // A save cannot change the engine later (Image::save()), only
            // changeengine() can.
            self::makeLabel($labelClass, 'engine', _('Imaging Engine')) =>
                '<select id="engine" name="engine" class="form-control">'
                . '<option value="' . ImagingEngine::PARTCLONE . '"'
                . (ImagingEngine::WIM !== $engine ? ' selected' : '')
                . '>Partclone</option>'
                . '<option value="' . ImagingEngine::WIM . '"'
                . (ImagingEngine::WIM === $engine ? ' selected' : '')
                . '>' . _('WIM (WinPE)') . '</option></select>',
            self::makeLabel($labelClass, 'wimCompress', _('WIM Compression')) =>
                self::_wimCompressSelect(filter_input(INPUT_POST, 'wimCompress')),
            // Off by default: it changes the disk layout.
            self::_wimRecoveryLabel($labelClass) => self::makeInput(
                'imagewimrecovery-input',
                'wimRecovery',
                '',
                'checkbox',
                'wimRecovery',
                '',
                false,
                false,
                -1,
                -1,
                self::_forEngine(ImagingEngine::WIM)
            ),
            // Off by default: it changes a setting of the deployed Windows.
            self::_wimFastStartupOffLabel($labelClass) => self::makeInput(
                'imagewimfaststartupoff-input',
                'wimFastStartupOff',
                '',
                'checkbox',
                'wimFastStartupOff'
            ),
            self::makeLabel(
                $labelClass,
                'imagepartitiontype',
                _('Image Partition')
            ) => $ImagePartitionTypes,
            self::makeLabel(
                $labelClass,
                'imagemanage',
                _('Image Manager')
            ) => $format,
            // Checkboxes
            self::makeLabel(
                $labelClass,
                'isEnabled',
                _('Image Enabled')
            ) => self::makeInput(
                'imageenabled-input',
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
                _('Image Replicate')
            ) => self::makeInput(
                'imagereplicate-input',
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
            // Off by default: nothing is shared until the admin ticks it.
            self::makeLabel(
                $labelClass,
                'allowRemotePull',
                _('Allow remote pull')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'image-allow-remote-pull-info',
                    _(
                        'An independent FOG server that holds an image'
                        . ' transfer token can pull this image.'
                    )
                )
            ) => self::makeInput(
                'imageallowremotepull-input',
                'allowRemotePull',
                '',
                'checkbox',
                'allowRemotePull',
                '',
                false,
                false,
                -1,
                -1,
                ''
            ),
            // Off by default: a deploy leaves the firmware entries alone.
            self::_cleanBootEntriesLabel($labelClass) => self::_cleanBootEntriesSelect(0)
        ];
    }
    /**
     * The form to display when adding a new image
     * definition.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'image',
            _('Create New Image'),
            'IMAGE_ADD_FIELDS',
            'Image'
        );
    }
    /**
     * The form to display when adding a new image
     * definition.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'image',
            'IMAGE_ADD_FIELDS',
            'Image'
        );
    }
    /**
     * Refuses a missing required field and names it. Without this the model
     * fails the save, and the page answers 500 (#3495).
     *
     * @param string $name  the posted name, trimmed
     * @param string $path  the posted path, trimmed
     * @param int    $osID  the posted operating system id
     * @param int    $itID  the posted image type id
     * @param int    $iptID the posted partition type id
     *
     * @return void
     */
    private static function _assertRequiredFields($name, $path, $osID, $itID, $iptID)
    {
        if ('' === $name) {
            throw new \Exception(_('An image name is required'));
        }
        if ('' === $path) {
            throw new \Exception(_('An image path is required'));
        }
        if ($osID < 1) {
            throw new \Exception(_('An image operating system is required'));
        }
        if ($itID < 1) {
            throw new \Exception(_('An image type is required'));
        }
        if ($iptID < 1) {
            throw new \Exception(_('An image partition type is required'));
        }
    }
    /**
     * Actually save the new node.
     *
     * @return void
     */
    public function addPost()
    {
        /** @var array{nodeID: int, chosen: bool}|null $choice What StoragePools::automaticPool() gave, null when it was not asked. */
        $choice = null;
        $this->handleAddPost(
            'Image',
            'IMAGE_ADD',
            _('Image added!'),
            _('Image Create Success'),
            _('Image Create Fail'),
            function () use (&$choice) {
                $image = trim(
                    (string)filter_input(INPUT_POST, 'image')
                );
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $storagegroup = (int)trim(
                    (string)filter_input(INPUT_POST, 'storagegroup')
                );
                if (!$storagegroup) {
                    $storagegroup = self::minId(Route::getIds('storagegroup', false));
                }
                $os = (int)trim(
                    (string)filter_input(INPUT_POST, 'os')
                );
                $path = trim(
                    (string)filter_input(INPUT_POST, 'path')
                );
                $imagetype = (int)trim(
                    (string)filter_input(INPUT_POST, 'imagetype')
                );
                $imagepartitiontype = (int)trim(
                    (string)filter_input(INPUT_POST, 'imagepartitiontype')
                );
                $isEnabled = (int)isset($_POST['isEnabled']);
                $toReplicate = (int)isset($_POST['toReplicate']);
                $allowRemotePull = (int)isset($_POST['allowRemotePull']);
                $cleanBootEntries = self::_postedCleanBootEntries();
                $wimRecovery = (int)isset($_POST['wimRecovery']);
                $wimFastStartupOff = (int)isset($_POST['wimFastStartupOff']);
                $compress = (int)trim(
                    (string)filter_input(INPUT_POST, 'compression')
                );
                $imagemanage = (int)trim(
                    (string)filter_input(INPUT_POST, 'imagemanage')
                );
                self::_assertRequiredFields($image, $path, $os, $imagetype, $imagepartitiontype);
                $poolID = filter_input(INPUT_POST, 'storagePoolID', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                // The first choice of the select is empty.
                if (false === $poolID && !in_array(filter_input(INPUT_POST, 'storagePoolID'), ['', 'auto'], true)) {
                    throw new \Exception(_('Choose a storage pool from the list.'));
                }
                // The select offers 0 to 6 only; refuse a forged value as
                // the other bad input here is refused (#2694).
                if ($imagemanage < Image::FORMAT_MIN
                    || $imagemanage > Image::FORMAT_MAX
                ) {
                    throw new \Exception(
                        _('format must be a number from 0 to 6')
                    );
                }
                $exists = (new ImageManager())
                    ->exists($image);
                if ($exists) {
                    throw new \Exception(
                        _('An image already exists with this name!')
                    );
                }
                // The folder, not the text: `dev/` is `dev` too.
                if (in_array(implode('/', StorageNode::pathParts($path)), Image::RESERVED_FOLDERS, true)) {
                    throw new \Exception(
                        _('Please choose a different filename/path as this is reserved')
                    );
                }
                $Image = (new Image())
                    ->set('name', $image)
                    ->set('description', $description)
                    ->set('osID', $os)
                    ->set('path', $path)
                    ->set('imageTypeID', $imagetype)
                    ->set(
                        'engine',
                        filter_has_var(INPUT_POST, 'engine')
                            ? filter_input(INPUT_POST, 'engine') : ImagingEngine::PARTCLONE
                    )
                    ->set(
                        'wimCompress',
                        filter_has_var(INPUT_POST, 'wimCompress')
                            ? filter_input(INPUT_POST, 'wimCompress')
                            : ImagingEngine::WIM_COMPRESS_DEFAULT
                    )
                    ->set('wimRecovery', $wimRecovery)
                    ->set('wimFastStartupOff', $wimFastStartupOff)
                    ->set('imagePartitionTypeID', $imagepartitiontype)
                    ->set('compress', $compress)
                    ->set('isEnabled', $isEnabled)
                    ->set('format', $imagemanage)
                    ->set('toReplicate', $toReplicate)
                    ->set('allowRemotePull', $allowRemotePull)
                    ->set('cleanBootEntries', $cleanBootEntries)
                    ->addGroup($storagegroup);
                try {
                    if (false === $poolID && 'auto' === filter_input(INPUT_POST, 'storagePoolID')) {
                        // Before the transaction: the node can answer late.
                        $groupID = (int)$storagegroup;
                        StoragePools::assertGroupsSeen([$groupID]);
                        $nodeID = StoragePools::assertMaster([$groupID], StorageNode::groupMasterID($groupID));
                        $choice = StoragePools::automaticPool($groupID, $nodeID);
                    }
                    // All or nothing: a refused storage pool leaves no image.
                    return self::$DB->retryTransaction(static function () use ($Image, $storagegroup, $poolID, $choice): Image {
                        // A new object for each try: a save gives it an ID.
                        $New = clone $Image;
                        if (!self::savePlainInsert($New, _('Add image failed!'))) {
                            throw new ServerFault(_('Add image failed!'));
                        }
                        /**
                         * During image creation we only allow a single group anyway.
                         * This will set it to be the primary master.
                         */
                        Image::setPrimaryGroup($storagegroup, $New->get('id'));
                        $newID = (int)$New->get('id');
                        StoragePools::assertItemSeen($newID);
                        if ($poolID) {
                            list($groupIDs, $nodeID) = StoragePools::groupsAndMaster($newID);
                            StoragePools::assignNewImage($newID, $groupIDs, $nodeID, $poolID);
                        } elseif (null !== $choice) {
                            StoragePools::assignAutomatic($newID, $choice);
                        }
                        return $New;
                    });
                } catch (\PDOException $e) {
                    if (StoragePools::isGroupMissing()) {
                        throw StoragePools::groupNotFound($e);
                    }
                    // The driver's text names the SQL, so it goes to the log.
                    Problem::logInternal($e, 'image add');
                    throw new ServerFault(_('Add image failed!'), 0, $e);
                }
            },
            static function (Image $New) use (&$choice): string {
                if (null === $choice || !$choice['chosen']) {
                    return '';
                }
                $node = new StorageNode($choice['nodeID']);
                return sprintf(
                    _('FOG chose the storage pool %1$s on %2$s, because it has the most free space above its minimum.'),
                    StoragePaths::placement($New, $node)['path'],
                    $node->get('name')
                );
            }
        );
    }
    /**
     * Where the image is on the master node of its primary storage group. A user
     * who cannot see that node gets no folder, and nothing about a pool.
     *
     * @return string[] the folder, empty when it cannot be used, and the text
     *                  of the line "Storage pool"
     */
    private function _shownPool(): array
    {
        try {
            $nodeID = $this->obj->masterNodeID();
            if (null === $nodeID) {
                return ['', _('The primary storage group of this image has no enabled master node.')];
            }
            if (!Authorization::objectInScope('storagenode', $nodeID)) {
                return ['', _('You cannot see the storage node of this image.')];
            }
            $folder = StoragePaths::placement($this->obj, new StorageNode($nodeID))['path'];
            return [$folder, $folder];
        } catch (\PDOException $e) {
            // The text of a database error holds the statement.
            Problem::logInternal($e, 'image storage pool');
            return ['', _('The storage pool of this image could not be read.')];
        } catch (\RuntimeException $e) {
            return ['', $e->getMessage()];
        }
    }
    /**
     * Diplay image general information.
     *
     * @return void
     */
    public function imageGeneral()
    {
        if (WimEdition::isEdition($this->obj)) {
            $this->_editionGeneral();
            return;
        }
        $image = (
            filter_input(INPUT_POST, 'image') ?:
            ($this->obj->get('name') ?: '')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            ($this->obj->get('description') ?: '')
        );
        list($folder, $poolText) = $this->_shownPool();
        $osID = (int)(
            filter_input(INPUT_POST, 'os') ?:
            ($this->obj->get('osID') ?: '')
        );
        $OSs = (new OSManager())
            ->buildSelectBox($osID, '', 'id', '', false, 'id', '', self::fogField('osID'));
        $path = (
            filter_input(INPUT_POST, 'path') ?:
            ($this->obj->get('path') ?: '')
        );
        $itID = (int)(
            filter_input(INPUT_POST, 'imagetype') ?:
            ($this->obj->get('imageTypeID') ?: '')
        );
        $ImageTypes = (new ImageTypeManager())
            ->buildSelectBox($itID, '', 'id', '', false, 'id', '', self::fogField('imageTypeID') . self::_forEngine(ImagingEngine::PARTCLONE));
        $iptID = (int)(
            filter_input(INPUT_POST, 'imagepartitiontype') ?:
            ($this->obj->get('imagePartitionTypeID') ?: '')
        );
        $ImagePartitionTypes = (new ImagePartitionTypeManager())
            ->buildSelectBox($iptID, '', 'id', '', false, 'id', '', self::fogField('imagePartitionTypeID') . self::_forEngine(ImagingEngine::PARTCLONE));
        // The architectures an admin may pick on an IMAGE, which is what
        // `architectures.archIsAccess` is for -- the same flag taskTypes uses
        // to say a task type belongs to hosts, to groups, or to both. An
        // architecture flagged host-only never appears here.
        //
        // Editable, unlike the read-only Information card it replaces. A
        // capture stamps this from the capturing host and always wins, but
        // every image captured before schema step 370 reads "not recorded"
        // and keeps reading that until someone recaptures it -- hours of work
        // to record one fact the admin already knows. Setting it by hand is
        // how those images join the compatibility check.
        //
        // Edit form only. An image being created has been captured from
        // nothing, so the add form and its modal have nothing to offer but a
        // guess.
        //
        // buildSelectBox() treats an empty filter as "no filter" and would
        // then offer every row, so an empty pick list has to be spelled as an
        // id that matches nothing rather than as nothing.
        $archID = (
            filter_input(INPUT_POST, 'archID') ?:
            ($this->obj->get('archID') ?: '')
        );
        $archIds = array_keys(Architecture::pickable('image'));
        if (count($archIds) < 1) {
            $archIds = [0];
        }
        $Architectures = (new ArchitectureManager())
            ->buildSelectBox($archID, 'archID', 'name', $archIds, false, 'id', '', self::fogField('archID'));
        $isprot = (
            isset($_POST['isProtected']) ? 'checked' :
            ($this->obj->get('protected') ? 'checked' : '')
        );
        $isen = (
            isset($_POST['isEnabled']) ? 'checked' :
            ($this->obj->get('isEnabled') ? 'checked' : '')
        );
        $torep = (
            isset($_POST['toReplicate']) ? 'checked' :
            ($this->obj->get('toReplicate') ? 'checked' : '')
        );
        $allowpull = (
            isset($_POST['allowRemotePull']) ? 'checked' :
            ($this->obj->get('allowRemotePull') ? 'checked' : '')
        );
        $cleanboot = isset($_POST['cleanBootEntries'])
            ? self::_postedCleanBootEntries()
            : (int)$this->obj->get('cleanBootEntries');
        $compression = (int)(
            filter_input(INPUT_POST, 'compress') ?:
            ($this->obj->get('compress') ?: '')
        );
        $imagemanage = (int)(
            filter_input(INPUT_POST, 'imagemanage') ?:
            ($this->obj->get('format') ?: '')
        );
        $format = sprintf(
            '<select name="imagemanage" id="imagemanage" class="form-control"'
            . self::fogField('format')
            . self::_forEngine(ImagingEngine::PARTCLONE)
            . '>'
            . '<option value="0"%s>%s</option>'
            . '<option value="1"%s>%s</option>'
            . '<option value="2"%s>%s</option>'
            . '<option value="3"%s>%s</option>'
            . '<option value="4"%s>%s</option>'
            . '<option value="5"%s>%s</option>'
            . '<option value="6"%s>%s</option>'
            . '</select>',
            (
                !$imagemanage ?
                ' selected' :
                ''
            ),
            _('Partclone Gzip'),
            (
                $imagemanage == 1 ?
                ' selected' :
                ''
            ),
            _('Partimage'),
            (
                $imagemanage == 2 ?
                ' selected' :
                ''
            ),
            _('Partclone Gzip Split 200MiB'),
            (
                $imagemanage == 3 ?
                ' selected' :
                ''
            ),
            _('Partclone Uncompressed'),
            (
                $imagemanage == 4 ?
                ' selected' :
                ''
            ),
            _('Partclone Uncompressed Split 200MiB'),
            (
                $imagemanage == 5 ?
                ' selected' :
                ''
            ),
            _('Partclone Zstd'),
            (
                $imagemanage == 6 ?
                ' selected' :
                ''
            ),
            _('Partclone Zstd Split 200MiB')
        );

        // NULL reads back as '', and '' saves NULL.
        $archiveKeep = trim((string)(
            filter_has_var(INPUT_POST, 'archiveKeep')
            ? filter_input(INPUT_POST, 'archiveKeep')
            : $this->obj->get('archiveKeep')
        ));

        $labelClass = 'col-sm-3 col-form-label';

        // A save cannot change the engine, and a change of it (changeengine())
        // loads the page again. So only a WIM image gets the WIM Compression
        // and recovery partition rows (#3384, #3578).
        $engine = $this->obj->get('engine') ?: ImagingEngine::PARTCLONE;
        // The card of a change that runs has its own buttons (#3643).
        $engineJob = $this->_engineJob();
        $mayChangeEngine = null === $engineJob && self::mayPost('image', 'changeengine');
        $wimFields = [];
        if (ImagingEngine::WIM === $engine) {
            $wimFields[
                self::makeLabel($labelClass, 'wimCompress', _('WIM Compression'))
            ] = self::_wimCompressSelect(
                filter_input(INPUT_POST, 'wimCompress')
                    ?: $this->obj->get('wimCompress'),
                self::fogField('wimCompress')
            );
            $wimrecovery = (
                isset($_POST['wimRecovery']) ? 'checked' :
                ($this->obj->get('wimRecovery') ? 'checked' : '')
            );
            $wimFields[self::_wimRecoveryLabel($labelClass)] = self::makeInput(
                'imagewimrecovery-input',
                'wimRecovery',
                '',
                'checkbox',
                'wimRecovery',
                '',
                false,
                false,
                -1,
                -1,
                $wimrecovery
                . self::fogField('wimRecovery')
                . self::_forEngine(ImagingEngine::WIM)
            );
        }
        $wimfaststartupoff = (
            isset($_POST['wimFastStartupOff']) ? 'checked' :
            ($this->obj->get('wimFastStartupOff') ? 'checked' : '')
        );

        $fields = [
            // Input/Textarea elements
            self::makeLabel(
                $labelClass,
                'image',
                _('Image Name')
            ) => self::makeInput(
                'form-control imagename-input',
                'image',
                _('Image Name'),
                'text',
                'image',
                $image,
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Image Description')
            ) => self::makeTextarea(
                'form-control imagedescription-input',
                'description',
                _('Image Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'path',
                _('Image Path')
            ) => '<div class="input-group">'
            . self::_pathPrefix($folder)
            . self::makeInput(
                'form-control imagepath-input',
                'path',
                _('Image Path'),
                'text',
                'path',
                $path,
                true,
                false,
                -1,
                -1,
                self::fogField('path')
            )
            . '</div>',
            self::makeLabel($labelClass, 'storage-pool', _('Storage pool')) =>
                '<p class="form-control-plaintext text-break" id="storage-pool">'
                . \Initiator::e($poolText)
                . '</p>',
            self::makeLabel(
                $labelClass,
                'compression',
                _('Image Compression Rating')
            ) => self::makeInput(
                'form-control slider imagecompression-input',
                'compression',
                '19',
                'text',
                'compression',
                $compression,
                false,
                false,
                -1,
                -1,
                'data-slider-min="0" '
                . 'data-slider-max="22" '
                . 'data-slider-step="1" '
                . 'data-slider-value="' . $compression . '" '
                . 'data-slider-orientation="horizontal" '
                . 'data-slider-selection="before" '
                . 'data-slider-tooltip="show" '
                . 'data-slider-id="blue" '
                . self::fogField('compress')
                . self::_forEngine(ImagingEngine::PARTCLONE)
            ),
            // Image Select elements.
            self::makeLabel(
                $labelClass,
                'os',
                _('Image Operating System')
            ) => $OSs,
            self::makeLabel(
                $labelClass,
                'imagetype',
                _('Image Type')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'image-type-info',
                    sprintf(
                        _(
                            'Image Type is a very important setting and can have'
                            . ' a major impact on how your imaging works or fails.'
                            . ' Please read more about the different image types'
                            . ' and how to use them'
                            . ' %1$sin our wiki%2$s before you choose!'
                        ),
                        '<a href="https://wiki.fogproject.org/wiki/index.php'
                        . '?title=Managing_FOG#Images" target="_blank">',
                        '</a>'
                    )
                )
            ) => $ImageTypes,
            self::makeLabel(
                $labelClass,
                'imagepartitiontype',
                _('Image Partition')
            ) => $ImagePartitionTypes,
            self::makeLabel(
                $labelClass,
                'archID',
                _('Architecture')
            ) => $Architectures,
            // Read-only: a save cannot change the engine, and changeengine()
            // can (#3690). data-value makes it the controller of the fields
            // that declare _forEngine().
            self::makeLabel($labelClass, 'engine', _('Imaging Engine')) =>
                '<span id="engine" data-value="' . \Initiator::e($engine) . '">'
                . self::_engineName($engine)
                . '</span>'
                . (
                    $mayChangeEngine
                    ? ' ' . self::makeButton(
                        'image-engine-change',
                        _('Change engine'),
                        'btn btn-secondary btn-sm',
                        'type="button"'
                    )
                    : ''
                )
        ] + $wimFields + [
            self::_wimFastStartupOffLabel($labelClass) => self::makeInput(
                'imagewimfaststartupoff-input',
                'wimFastStartupOff',
                '',
                'checkbox',
                'wimFastStartupOff',
                '',
                false,
                false,
                -1,
                -1,
                $wimfaststartupoff
                . self::fogField('wimFastStartupOff')
            ),
            self::makeLabel(
                $labelClass,
                'imagemanage',
                _('Image Manager')
            ) => $format,
            // The keep number of the archive tier (S5, #2331). Empty saves
            // NULL, which inherits the global setting.
            self::makeLabel(
                $labelClass,
                'archiveKeep',
                _('Generations to keep')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'image-archive-keep-info',
                    _(
                        'How many older generations of this image FOG keeps'
                        . ' when it is captured again. Empty uses the global'
                        . ' setting. 0 keeps no new history for this image.'
                        . ' A change takes effect at the next archived'
                        . ' capture of this image. Protected generations do'
                        . ' not count.'
                    )
                )
            ) => self::makeInput(
                'form-control imagearchivekeep-input',
                'archiveKeep',
                sprintf(
                    _('Inherit (global %d)'),
                    (int)self::getSetting('IMAGEARCHIVEGENERATIONS')
                ),
                'number',
                'archiveKeep',
                $archiveKeep,
                false,
                false,
                -1,
                -1,
                'min="0" max="100" step="1" '
                . self::fogField('archiveKeep')
            ),
            // Checkboxes
            self::makeLabel(
                $labelClass,
                'isProtected',
                _('Image Protected')
            ) => self::makeInput(
                'imageprotected-input',
                'isProtected',
                '',
                'checkbox',
                'isProtected',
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
                _('Image Enabled')
            ) => self::makeInput(
                'imageenabled-input',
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
                'toReplicate',
                _('Image Replicate')
            ) => self::makeInput(
                'imagereplicaet-input',
                'toReplicate',
                '',
                'checkbox',
                'toReplicate',
                '',
                false,
                false,
                -1,
                -1,
                $torep . self::fogField('toReplicate')
            ),
            self::makeLabel(
                $labelClass,
                'allowRemotePull',
                _('Allow remote pull')
                . '&nbsp;&nbsp;'
                . self::makeInfoTooltip(
                    'icon fas fa-circle-info fa-lg hand',
                    'image-allow-remote-pull-info',
                    _(
                        'An independent FOG server that holds an image'
                        . ' transfer token can pull this image.'
                    )
                )
            ) => self::makeInput(
                'imageallowremotepull-input',
                'allowRemotePull',
                '',
                'checkbox',
                'allowRemotePull',
                '',
                false,
                false,
                -1,
                -1,
                $allowpull . self::fogField('allowRemotePull')
            ),
            self::_cleanBootEntriesLabel($labelClass) => self::_cleanBootEntriesSelect(
                $cleanboot,
                self::fogField('cleanBootEntries')
            )
        ];

        // A pulled image says where it comes from (ADR 0055, slice 3b), and
        // why it may stay disabled (Image::save() refuses to enable it).
        $linked = (int)$this->obj->get('id') > 0
            ? (new RemoteImageManager())->linkOf((int)$this->obj->get('id'))
            : null;
        if (null !== $linked) {
            $fields[
                self::makeLabel($labelClass, 'pulled-from', _('Pulled from'))
            ] = '<p class="form-control-plaintext" id="pulled-from">'
                . \Initiator::e(
                    sprintf(
                        _('Pulled from %1$s (%2$s)'),
                        $linked['serverName'],
                        $linked['remoteName']
                    )
                )
                . (
                    (new RemoteImageManager())->enableLocked((int)$this->obj->get('id'))
                    ? '<br>' . \Initiator::e(
                        _('This image stays disabled until its first pull finishes, and while its files move.')
                    )
                    : ''
                )
                . '</p>';
        }

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        // Left of Update, so secondary. The label is the task type's, as on
        // the list; data-label is the picker's text for a disabled image.
        $multicast = new TaskType(TaskType::MULTICAST);
        // FOG refuses a multicast of a WIM image (#3730).
        if (ImagingEngine::WIM !== $this->obj->get('engine')
            && self::mayCreateSession()
            && $multicast->isValid()
        ) {
            $buttons .= self::makeButton(
                'image-multicast',
                '<i class="fas fa-' . \Initiator::e($multicast->get('icon'))
                . '"></i> ' . \Initiator::e($multicast->get('name')),
                'btn btn-secondary float-end',
                'type="button" data-image="' . (int)$this->obj->get('id')
                . '" data-label="' . \Initiator::e(
                    $this->obj->get('name') . ' - (' . $this->obj->get('id') . ')'
                ) . '"'
            );
        }
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger float-start'
        );

        self::$HookManager->processEvent(
            'IMAGE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Image' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $noData = ImagingEngine::dataRefusal($this->obj, false);
        if (null !== $engineJob) {
            echo self::_engineJobCard($engineJob);
        } elseif ('' !== $noData) {
            echo '<div class="alert alert-warning" id="image-no-data">'
                . \Initiator::e($noData)
                . '</div>';
        }
        $this->renderGeneralForm('image', $rendered, $buttons);
        if ($mayChangeEngine) {
            // Not in the form: a button in it could save the form.
            echo self::_engineModal();
        }
    }
    /**
     * The name of an imaging engine, as a person reads it.
     *
     * @param string $engine the engine
     *
     * @return string
     */
    private static function _engineName(string $engine): string
    {
        return ImagingEngine::WIM === $engine ? _('WIM (WinPE)') : 'Partclone';
    }
    /**
     * The dialog of the Change engine button (#3690). It ships empty, and
     * fog.image.edit.js fills it from the answer of enginepreview.
     *
     * @return string
     */
    private static function _engineModal(): string
    {
        return self::makeModal(
            'image-engine-modal',
            '<h4 class="card-title">' . _('Change imaging engine') . '</h4>',
            '<div id="image-engine-text" data-i18n="'
            . \Initiator::e((string)json_encode(self::_engineI18n()))
            . '">'
            . '<p id="image-engine-question"></p>'
            . '<ul id="image-engine-refusals"></ul>'
            // This and the name are for an image with data (#3643).
            . '<p id="image-engine-folders-text"></p>'
            . '<ul id="image-engine-folders"></ul>'
            . '<p id="image-engine-generations"></p>'
            . '<ul id="image-engine-warnings"></ul>'
            . '<p id="image-engine-schedules-text"></p>'
            . '<ul id="image-engine-schedules"></ul>'
            . '<p id="image-engine-not-checked"></p>'
            . '<div class="d-none" id="image-engine-confirm">'
            . self::makeLabel('form-label', 'image-engine-name', _('Type the name of the image'))
            . self::makeInput(
                'form-control',
                'image-engine-name',
                '',
                'text',
                '',
                '',
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )
            . '</div>'
            . '<div class="alert alert-danger d-none" id="image-engine-error"></div>'
            . '</div>',
            self::makeButton(
                'image-engine-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'image-engine-send',
                _('Change engine'),
                'btn btn-primary float-end d-none',
                'type="button"'
            )
            // On the right, unlike a red button on a page: float-start is the
            // place and the style of the dismiss button here.
            . self::makeButton(
                'image-engine-delete',
                _('Delete files and change engine'),
                'btn btn-danger float-end d-none',
                'type="button" disabled'
            )
        );
    }
    /**
     * The change of the engine that deletes the files of this image (#3643).
     *
     * @throws \Exception when it cannot be read
     *
     * @return array|null as ImageEngineJob::view(). null also for an image
     *                    that was deleted since the page loaded it
     */
    private function _engineJob(): ?array
    {
        try {
            return ImageEngineJob::view((int)$this->obj->get('id'));
        } catch (\Exception $e) {
            if (HTTPResponseCodes::HTTP_NOT_FOUND !== $e->getCode()) {
                throw $e;
            }
            return null;
        }
    }
    /**
     * The card of a change that deletes files first (#3643). It is complete
     * without a script. fog.image.edit.js draws it again from the answers of
     * enginestatus.
     *
     * @param array $job The job, as ImageEngineJob::view() gives it.
     *
     * @return string
     */
    private static function _engineJobCard(array $job): string
    {
        $i18n = self::_engineJobI18n();
        $body = self::_engineJobBody($job);
        // In one pass, so a user name with "{time}" in it stays as it is.
        $fill = static function (string $text, array $values): string {
            return \Initiator::e(strtr($text, $values));
        };
        $buttons = '';
        if (self::mayPost('image', 'cancelengine')) {
            $buttons .= self::makeButton(
                'image-engine-job-cancel',
                _('Cancel change'),
                'btn btn-danger float-start',
                'type="button"'
            );
        }
        // Hidden and not left out: the job can stop while the page is open.
        if (self::mayPost('image', 'retryengine') && Authorization::can('image.edit')) {
            $buttons .= self::makeButton(
                'image-engine-job-retry',
                _('Retry'),
                'btn btn-primary float-end' . ($job['canRetry'] ? '' : ' d-none'),
                'type="button"'
            );
        }
        return '<div class="alert alert-' . ($job['needsHelp'] ? 'danger' : 'warning') . '" id="image-engine-job"'
            . ' data-started="' . ($job['started'] ? '1' : '0') . '"'
            . ' data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '">'
            . '<h4 class="alert-heading" id="image-engine-job-title">'
            . $fill($i18n['title'], ['{from}' => $body['fromName'], '{to}' => $body['toName']])
            . '</h4>'
            . '<p class="mb-1"><strong id="image-engine-job-step">'
            . \Initiator::e($i18n['steps'][$job['state']] ?? '')
            . '</strong></p>'
            . '<p id="image-engine-job-message">' . \Initiator::e($job['message']) . '</p>'
            // Both are empty for a change that FOG has no record of.
            . '<p class="mb-1" id="image-engine-job-by">'
            . ('' === $body['created'] ? '' : $fill(
                $i18n['by'],
                ['{user}' => $job['createdBy'], '{time}' => $body['created']]
            ))
            . '</p>'
            . '<p class="mb-1" id="image-engine-job-updated">'
            . ('' === $body['updated'] ? '' : $fill($i18n['updated'], ['{time}' => $body['updated']]))
            . '</p>'
            . ('' === $buttons ? '' : '<div class="clearfix">' . $buttons . '</div>')
            . '</div>';
    }
    /**
     * The texts of that card, translated here and not in JS.
     *
     * @return array
     */
    private static function _engineJobI18n(): array
    {
        return [
            'title' => _('Imaging engine change: {from} to {to}'),
            'by' => _('Started by {user}, {time}'),
            'updated' => _('Last change: {time}'),
            'steps' => [
                ImageEngineJob::QUEUED => _('Waiting to start'),
                ImageEngineJob::FILES => _('Deleting files'),
                ImageEngineJob::ARCHIVES => _('Deleting archived generations'),
                ImageEngineJob::SETTLING => _('Last check'),
                ImageEngineJob::FAILED => _('Stopped')
            ],
            'cancel' => _('Cancel the change? No file is deleted yet, so the image stays as it is.'),
            'cancelStarted' => _('Cancel the change? FOG deleted files already. The image keeps its engine, and you must capture it again.'),
            'retry' => _('Retry? FOG deletes the files that are still in the folders confirmed at the start, also files that came back.')
        ];
    }
    /**
     * The texts of the dialog of _engineModal(), translated here and not in
     * JS. The words in braces are filled in there.
     *
     * @return array
     */
    private static function _engineI18n(): array
    {
        return [
            'loading' => _('Checking the image and the storage nodes...'),
            'toWim' => _('Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture or import before you can deploy it.'),
            'toPartclone' => _('Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture before you can deploy it.'),
            'delete' => _('Change the imaging engine of {name} from {from} to {to}? FOG first deletes the files of this image. You cannot undo this.'),
            'folders' => _('FOG deletes these folders:'),
            'folder' => _('{folder} on {node}'),
            'folderOutside' => _('{folder} on {node} (this storage node is not in a storage group of the image)'),
            'generations' => _('FOG deletes these archived generations: {numbers}'),
            'deleteNotes' => [
                _('Boot PINs of this image are revoked now, also when you cancel later. Until the change is done, nobody can deploy or capture this image.'),
                _('FOG does not find files that are still at an older path of this image. Copies on Remote FOG servers are not changed.'),
                _('Do not copy files into the folder of this image while the change runs. FOG can delete them.'),
                _('FOG deletes archived generations on a disabled storage node when that node is enabled again.')
            ],
            'reset' => _('FOG resets the image manager, the compression, the WIM compression, the recovery partition option, the boot entry cleanup, the sizes and the architecture to their defaults. It revokes the boot PINs of this image and stops the copies of this image that other FOG servers make now.'),
            'unsaved' => _('Unsaved changes on this page are lost.'),
            'schedules' => _('These schedules cannot run with the new engine. They stay, and FOG refuses them:'),
            'notChecked' => _('Not checked, because they are disabled: %s. Old files can still be there. Delete them before you enable the node again.'),
            'refused' => _('FOG cannot change the engine of this image now:'),
            'failed' => _('The server did not answer. Close this dialog and try again.')
        ];
    }
    /**
     * imageGeneral() for an edition (#3571): only what an edit can change, and
     * two lines that say what the image is.
     *
     * @return void
     */
    private function _editionGeneral()
    {
        $labelClass = 'col-sm-3 col-form-label';
        $checkbox = static function ($class, $name, $on, $field) {
            return self::makeInput(
                $class,
                $name,
                '',
                'checkbox',
                $name,
                '',
                false,
                false,
                -1,
                -1,
                ($on ? 'checked' : '') . self::fogField($field)
            );
        };
        $ownerID = WimEdition::visibleOwnerID($this->obj);
        $uses = $ownerID > 0
            ? sprintf(
                _('Uses the WIM file of image %s.'),
                (string)(new Image($ownerID))->get('name')
            )
            : _('Uses the WIM file of another image.');
        $fields = [
            self::makeLabel($labelClass, 'image', _('Image Name')) => self::makeInput(
                'form-control imagename-input',
                'image',
                _('Image Name'),
                'text',
                'image',
                (string)$this->obj->get('name'),
                true,
                false,
                -1,
                -1,
                self::fogField('name')
            ),
            self::makeLabel($labelClass, 'description', _('Image Description')) => self::makeTextarea(
                'form-control imagedescription-input',
                'description',
                _('Image Description'),
                'description',
                (string)$this->obj->get('description'),
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel($labelClass, 'wim-source', _('WIM File')) =>
                '<p class="form-control-plaintext" id="wim-source">'
                . \Initiator::e($uses)
                . '</p>',
            self::makeLabel($labelClass, 'isProtected', _('Image Protected')) => $checkbox(
                'imageprotected-input',
                'isProtected',
                $this->obj->get('protected'),
                'protected'
            ),
            self::makeLabel($labelClass, 'isEnabled', _('Image Enabled')) => $checkbox(
                'imageenabled-input',
                'isEnabled',
                $this->obj->get('isEnabled'),
                'isEnabled'
            )
        ];
        $buttons = self::makeButton('general-send', _('Update'), 'btn btn-primary float-end')
            . self::makeButton('general-delete', _('Delete'), 'btn btn-danger float-start');
        self::$HookManager->processEvent(
            'IMAGE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Image' => &$this->obj
            ]
        );
        $this->renderGeneralForm('image', self::formFields($fields), $buttons);
    }
    /**
     * imageGeneralPost() for an edition: it reads only the fields that
     * _editionGeneral() shows.
     *
     * @return void
     */
    private function _editionGeneralPost()
    {
        $name = trim((string)filter_input(INPUT_POST, 'image'));
        if ('' === $name) {
            throw new \Exception(_('An image name is required'));
        }
        if ($this->obj->get('name') != $name && (new ImageManager())->exists($name)) {
            throw new \Exception(_('An image with this name already exists!'));
        }
        $this->obj
            ->set('name', $name)
            ->set('description', trim((string)filter_input(INPUT_POST, 'description')))
            ->set('protected', (int)isset($_POST['isProtected']))
            ->set('isEnabled', (int)isset($_POST['isEnabled']));
    }
    /**
     * Update the general post
     *
     * @return void
     */
    public function imageGeneralPost()
    {
        self::checkAuthAndCSRF();
        if (WimEdition::isEdition($this->obj)) {
            $this->_editionGeneralPost();
            return;
        }
        $image = trim(
            (string)filter_input(INPUT_POST, 'image')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $osID = (int)trim(
            (string)filter_input(INPUT_POST, 'os')
        );
        $path = trim(
            (string)filter_input(INPUT_POST, 'path')
        );
        $itID = (int)trim(
            (string)filter_input(INPUT_POST, 'imagetype')
        );
        $iptID = (int)trim(
            (string)filter_input(INPUT_POST, 'imagepartitiontype')
        );
        // The blank "- Please select -" option means "not recorded", which is
        // a real value here and not the absence of one: Architecture::canRun()
        // reads it as "nothing to contradict" and allows the deploy. Stored as
        // NULL rather than 0 so it reads the same as an image nobody has ever
        // touched.
        $archID = trim(
            (string)filter_input(INPUT_POST, 'archID')
        );
        $archID = '' === $archID ? null : (int)$archID;
        // The keep number: empty is NULL (inherit the global setting). Any
        // other text goes to Image::save(), which refuses all but 0 to 100.
        $archiveKeep = trim((string)filter_input(INPUT_POST, 'archiveKeep'));
        $archiveKeep = '' === $archiveKeep ? null : $archiveKeep;
        $protected = (int)isset($_POST['isProtected']);
        $isEnabled = (int)isset($_POST['isEnabled']);
        $toReplicate = (int)isset($_POST['toReplicate']);
        $allowRemotePull = (int)isset($_POST['allowRemotePull']);
        $cleanBootEntries = self::_postedCleanBootEntries();
        self::_assertRequiredFields($image, $path, $osID, $itID, $iptID);
        $exists = (new ImageManager())->exists($image);
        $compress = (int)trim(
            (string)filter_input(INPUT_POST, 'compression')
        );
        if ($this->obj->get('name') != $image && $exists) {
            throw new \Exception(_('An image with this name already exists!'));
        }
        $imagemanage = (int)trim(
            (string)filter_input(INPUT_POST, 'imagemanage')
        );
        // As in the create path (#2694).
        if ($imagemanage < Image::FORMAT_MIN || $imagemanage > Image::FORMAT_MAX) {
            throw new \Exception(_('format must be a number from 0 to 6'));
        }
        // Only the form of a WIM image has this field (#3384). Image::save()
        // refuses a value that is not in the list.
        if (filter_has_var(INPUT_POST, 'wimCompress')) {
            $this->obj->set('wimCompress', filter_input(INPUT_POST, 'wimCompress'));
        }
        // A clear box posts nothing, so the engine says whether the form had
        // it (#3578).
        if (ImagingEngine::WIM === $this->obj->get('engine')) {
            $this->obj->set('wimRecovery', (int)isset($_POST['wimRecovery']));
        }
        $this->obj
            ->set('name', $image)
            ->set('description', $description)
            ->set('osID', $osID)
            ->set('path', $path)
            ->set('imageTypeID', $itID)
            ->set('imagePartitionTypeID', $iptID)
            ->set('archID', $archID)
            ->set('archiveKeep', $archiveKeep)
            ->set('format', $imagemanage)
            ->set('protected', $protected)
            ->set('compress', $compress)
            ->set('isEnabled', $isEnabled)
            ->set('toReplicate', $toReplicate)
            ->set('allowRemotePull', $allowRemotePull)
            ->set('cleanBootEntries', $cleanBootEntries)
            ->set('wimFastStartupOff', (int)isset($_POST['wimFastStartupOff']));
    }
    /**
     * Display image storage groups.
     *
     * @return void
     */
    public function imageStoragegroups()
    {
        // Storage Group Associations
        $this->renderAssocTab(
            'image-storagegroup',
            _('Image Storage Group Associations'),
            _('Storage Group Name'),
            'storagegroup',
            'btn btn-primary float-end',
            _('Replication copies from the group with the newest copy.')
            . ' ' . _('With no newer copy, that is the primary group.')
            . ' ' . _('The primary group is where a capture goes when the host has no site master, and where deploys go outside every site.'),
            '',
            '',
            true,
            '',
            false,
            true,
            '',
            self::primaryGroupColumn('image-storagegroup')
        );
        $canEdit = Authorization::can('image.edit');
        if ($canEdit) {
            echo self::singleDialog(
                'image-primary-modal',
                _('Make primary'),
                _('%1$s becomes the primary group. When no group has a newer copy, FOG copies this image from %1$s to the other groups and replaces their files. Make sure that %1$s has the right copy.')
            );
        }

        // Hidden until fog.image.edit.js knows of a newer copy (#2961).
        echo '<div class="card card-primary card-outline d-none" id="image-newest-card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Newest Copy');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<span class="badge text-bg-info" id="image-storagegroup-newest"></span>';
        echo '</div>';
        if ($canEdit) {
            echo '<div class="card-footer d-none">';
            echo self::makeButton(
                'image-newest-confirm-open',
                _('Confirm branch copy'),
                'btn btn-primary float-end',
                'type="button"'
            );
            echo self::makeButton(
                'image-newest-primary-open',
                _('Use primary copy'),
                'btn btn-danger float-start',
                'type="button"'
            );
            echo '</div>';
        }
        echo '</div>';
        // The two confirmations of a stuck landing (#2961). They ship empty:
        // fog.image.edit.js fills the text and the group from the page's
        // own answer, and shows the buttons only when the landing is stuck.
        // Only a user with image.edit gets them.
        if (Authorization::can('image.edit')) {
            echo $this->_newestCopyModal(
                'image-newest-confirm-modal',
                _('Confirm branch copy'),
                'image-newest-confirm-send',
                'btn btn-primary float-end'
            );
            echo $this->_newestCopyModal(
                'image-newest-primary-modal',
                _('Use primary copy'),
                'image-newest-primary-send',
                'btn btn-danger float-end'
            );
        }
    }
    /**
     * One confirmation modal of a stuck landing: a title, an empty text and
     * the Cancel and commit buttons.
     *
     * @param string $id       The modal id.
     * @param string $title    The title and the commit label.
     * @param string $sendID   The commit button id.
     * @param string $sendClass The commit button classes.
     *
     * @return string
     */
    private function _newestCopyModal($id, $title, $sendID, $sendClass)
    {
        return self::makeModal(
            $id,
            '<h4 class="card-title">' . $title . '</h4>',
            '<p id="' . $id . '-text"></p>',
            self::makeButton(
                $id . '-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                $sendID,
                $title,
                $sendClass,
                'type="button"'
            )
        );
    }
    /**
     * Image storage groups post.
     *
     * @param int[] $groups The associated groups, as the database holds them.
     *
     * @return void
     */
    public function imageStoragegroupPost(array $groups)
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
            $primary = (string)filter_input(
                INPUT_POST,
                'primary'
            );
            if (!$primary) {
                (new ImageAssociationManager())->update(
                    ['imageID' => $this->obj->get('id')],
                    '',
                    ['primary' => '0']
                );
            } elseif (in_array($primary, array_map('strval', $groups), true)) {
                Image::setPrimaryGroup((int)$primary, $this->obj->get('id'));
            } else {
                throw new \InvalidArgumentException(
                    _('This storage group is not associated. Nothing was changed.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
    }
    /**
     * Image hosts tab
     *
     * @return void
     */
    public function imageHosts()
    {
        $this->renderAssocTab(
            'image-host',
            _('Image Host Associations'),
            _('Host name'),
            'host'
        );
    }
    /**
     * Image host post elements
     *
     * @return void
     */
    public function imageHostPost()
    {
        self::checkAuthAndCSRF();
        // An edition needs its owner in scope too, unless each host has the
        // image already (#3571). A remove is not checked.
        $hosts = isset($_POST['confirmadd'])
            ? self::positiveIntIds(filter_input(INPUT_POST, 'additems', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY))
            : [];
        $id = (int)$this->obj->get('id');
        if (count($hosts) > 0 && Image::isNewFor($id, $hosts)) {
            Authorization::requirePageObjectScopeMass('image', WimEdition::scopeImageIDs([$id]));
        }
        $this->assocPost('addHost', 'removeHost');
    }
    /**
     * The name of the group that holds the newest copy of this image, when
     * that is not the primary group (#2961). Empty when the primary group is
     * the replication source.
     *
     * @return string
     */
    private function _newestGroupName()
    {
        $imageID = (int)$this->obj->get('id');
        $source = ImageSource::sourceGroupID($imageID);
        $primary = (int)$this->obj->getPrimaryStorageGroup()->get('id');
        if ($source < 1 || $source === $primary) {
            return '';
        }
        $group = Route::getItem('storagegroup', $source);
        return $group ? (string)$group->name : '';
    }
    /**
     * Edit this image
     *
     * @return void
     */
    public function edit()
    {
        $this->notes = [
            _('Image') => $this->obj->get('name'),
            _('OS') => $this->obj->getOS()->get('name'),
            _('Image Type') => $this->obj->getImageType()->get('name'),
            _('Last Captured') => self::dateOrNever(
                $this->obj->get('deployed'),
                'images',
                'imageLastDeploy'
            ),
            _('Size on Server') => self::formatByteSize($this->obj->get('srvsize')),
            _('Primary Storage Group') => $this->obj->getStorageGroup()->get('name')
        ];
        // Shown only when a capture landed outside the primary group.
        $newest = $this->_newestGroupName();
        if ('' !== $newest) {
            $this->notes[_('Newest copy')] = null === ImageSource::stuckLanding(
                (int)$this->obj->get('id')
            )
                ? $newest
                : sprintf(_('%s (landing not confirmed)'), $newest);
        }
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value. No control changes the
        // size: the Import of the WIM File tab does.
        $this->noteSources = [
            _('Image') => '#image',
            _('OS') => '#os',
            _('Image Type') => '#imagetype',
            _('Size on Server') => ['id' => 'image-note-srvsize'],
            _('Primary Storage Group') => ['id' => 'image-note-primary']
        ];
        // An edition (#3571) has no files: no storage group, no check of the
        // files, no generation and no boot PIN. Its form has the name only.
        $isEdition = WimEdition::isEdition($this->obj);
        if ($isEdition) {
            unset($this->notes[_('Primary Storage Group')]);
            $this->noteSources = [_('Image') => '#image'];
        }
        $tabData = [];

        $tabData[] = [
            'name' => _('General'),
            'id' => 'image-general',
            'generator' => function () {
                $this->imageGeneral();
            }
        ];
        if (Authorization::can('image.edit') && ImagingEngine::WIM !== $this->obj->get('engine')) {
            $tabData[] = [
                'name' => _('Scripts'),
                'id' => 'image-scripts',
                'generator' => function (): void {
                    $this->imageScripts();
                },
            ];
        }

        // WIM File (#3574). Both of its buttons need image.edit, so a viewer
        // has no use for the tab.
        if (ImagingEngine::WIM === $this->obj->get('engine') && Authorization::can('image.edit')) {
            $tabData[] = [
                'name' => _('WIM File'),
                'id' => 'image-wimfile',
                'generator' => function () {
                    $this->imageWimFile();
                }
            ];
        }

        // WIM imaging readiness (#3670).
        $hasReadiness = $this->_hasWimReadiness();
        if ($hasReadiness) {
            $tabData[] = [
                'name' => _('WIM imaging readiness'),
                'id' => 'image-wimreadiness',
                'generator' => function () {
                    $this->wimReadinessBox();
                }
            ];
        }

        // Associations
        $assocTabs = [
            [
                'name' => _('Hosts'),
                'id' => 'image-host',
                'generator' => function () {
                    $this->imageHosts();
                }
            ]
        ];
        if (!$isEdition) {
            $assocTabs[] = [
                'name' => _('Storage Groups'),
                'id' => 'image-storagegroup',
                'generator' => function () {
                    $this->imageStoragegroups();
                }
            ];
        }
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => $assocTabs
            ]
        ];

        if (!$isEdition) {
            // Move Image (#3128). Read-only for a viewer; the choice and the
            // buttons are drawn only for a user who may edit the image.
            if (!\FOG\Service\NodeWrites::active() && ImageMoveJob::hasPlaces((int)$this->obj->get('id'))) {
                $tabData[] = [
                    'name' => _('Move Image'),
                    'id' => 'image-current-move',
                    'generator' => function () {
                        $this->_imageCurrentMove();
                    }
                ];
            }
            // Integrity (#2429). Read-only for a viewer; the Verify Image
            // button inside it is drawn only for a user who may edit the
            // image.
            $tabData[] = [
                'name' => _('Integrity'),
                'id' => 'image-integrity',
                'generator' => function () {
                    $this->imageIntegrity();
                }
            ];

            // Generations (#2331, S4). The archived generations of the image
            // and their restore requests. The tab reads through the
            // generations sub (image.view); its Restore and Delete buttons
            // are drawn only for a user who may create or delete images.
            $tabData[] = [
                'name' => _('Generations'),
                'id' => 'image-generations',
                'generator' => function () {
                    $this->imageGenerations();
                }
            ];
        }

        // Boot PIN (#2213). A PIN deploys this image to any host that types
        // it at the iPXE menu, so the tab exists only for a user who may task.
        if (!$isEdition && Authorization::can('task.task')) {
            $tabData[] = [
                'name' => _('Boot PIN'),
                'id' => 'image-bootpin',
                'generator' => function () {
                    $this->imageBootPin();
                }
            ];
        }

        // Information
        $tabData[] = [
            'name' => _('Information'),
            'id' => 'image-information',
            'generator' => function () {
                $this->imageInformation();
            }
        ];
        $this->renderEditTabs($tabData, $this->obj);
        // After the tabs: a modal inside a pane sits in its stacking context.
        if (self::mayCreateSession()) {
            echo self::sessionCreateDialog();
        }
        if ($hasReadiness) {
            $this->wimReadinessDialog();
        }
    }
    /**
     * Whether this image has the box "WIM imaging readiness" (#3670).
     *
     * The storage nodes of an edition are those of the image that holds its
     * file. A user who may not see that image cannot deploy the edition, and
     * gets no box for it.
     *
     * @return bool
     */
    private function _hasWimReadiness(): bool
    {
        return $this->obj->isValid()
            && ImagingEngine::WIM === $this->obj->get('engine')
            && WimEdition::mayGive((int)$this->obj->get('id'));
    }
    /**
     * This image, when FOG can run a WIM task with it (#3670).
     *
     * @throws \Exception 404 for any other image
     *
     * @return Image|null never null
     */
    protected function wimReadinessImage(): ?Image
    {
        if (!$this->_hasWimReadiness()) {
            throw new \Exception(
                _('No such image.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        return $this->obj;
    }
    /**
     * The image list's Multi-Cast button and its dialog. The list toolbar
     * reads this name, as it does for hosts and groups; images have no
     * Queue Task.
     *
     * @return array
     */
    public function queueTaskActions()
    {
        $items = self::quickTaskItems(
            Authorization::resolvePagePermission('image', 'multicast', true),
            [TaskType::MULTICAST],
            [TaskType::MULTICAST => _('Select one image that is not a WIM image')]
        );
        return [
            'items' => $items,
            'modal' => [] === $items ? '' : self::sessionCreateDialog()
        ];
    }
    /**
     * What the WIM File tab shows of the image, also after a save.
     *
     * @return array ['folder', 'nodeName', 'error' ('' when there is a
     *               place), 'index' (0 for no import)]
     */
    private function _wimPlace(): array
    {
        try {
            $place = WimImport::place((int)$this->obj->get('id')) + ['error' => ''];
        } catch (\Exception $e) {
            $place = ['folder' => '', 'nodeName' => '', 'error' => $e->getMessage()];
        }
        return $place + ['index' => WimImport::importedIndex($this->obj)];
    }
    /**
     * Shows the ordered FOS assignments for the visible script owners.
     *
     * @return void
     */
    public function imageScripts(): void
    {
        try {
            $view = \FOG\Util\ImagePostDownloadScripts::view($this->obj);
        } catch (\Exception $error) {
            error_log('Image post-download script assignments: ' . $error->getMessage());
            echo '<div class="alert alert-warning" role="alert">'
                . _('Image script assignments are currently unavailable.')
                . '</div>';
            return;
        }
        $saved = [];
        foreach ($view['assignments'] as $entry) {
            $saved[$entry['ownerGroupId']][$entry['scriptName']] = $entry;
        }
        echo self::makeFormTag('', 'image-scripts-form', self::makeTabUpdateURL('image-scripts', $this->obj->get('id')));
        echo '<input type="hidden" name="_csrf"' . self::fogNoField()
            . ' value="' . \Initiator::e(\FOG\Auth\CSRF::token()) . '">';
        echo '<input type="hidden" name="revision"' . self::fogNoField() . ' value="'
            . \Initiator::e(\FOG\Util\ImagePostDownloadScripts::revision($view)) . '">';
        echo '<div class="card"><div class="card-body">';
        echo '<p>' . _('Image scripts run after the storage group dispatcher. Remove any existing calls to these scripts from that dispatcher before enabling the assignments.') . '</p>';
        if ($view['editable']) {
            echo '<p>' . _('Set the order to zero to leave a script unassigned.') . '</p>';
        }
        foreach ($view['groups'] as $group) {
            $owner = $group['id'];
            $entries = $saved[$owner] ?? [];
            $names = array_unique(array_merge(array_keys($entries), $group['scripts']));
            echo '<h4>' . \Initiator::e($group['name']) . '</h4>';
            if ($group['stale']) {
                echo '<div class="alert alert-warning" role="alert">'
                    . _('This storage group now uses the scripts of another storage group. A deploy of this image is refused while one of these assignments is enabled.');
                if ($view['editable']) {
                    echo ' ' . _('Set the order to zero to remove an assignment.');
                }
                echo '</div>';
            }
            if ($group['unused']) {
                echo '<div class="alert alert-warning" role="alert">'
                    . ($view['editable']
                        ? _('This image does not use this storage group. Set the order to zero to remove its assignments before you save.')
                        : _('This image does not use this storage group.'))
                    . '</div>';
            }
            foreach ($names as $name) {
                $entry = $entries[$name] ?? ['position' => 0, 'enabled' => false];
                echo '<div class="row py-1 align-items-center" data-script="' . \Initiator::e($name)
                    . '" data-owner="' . (int)$owner . '">';
                echo '<span class="col">' . \Initiator::e($name) . '</span>';
                if ($view['editable']) {
                    echo '<label class="col">' . _('Order') . ' <input class="form-control" type="number" min="0" max="1000"'
                        . self::fogNoField() . ' value="' . (int)$entry['position'] . '"></label>';
                    echo '<label class="col"><input type="checkbox" class="form-check-input"' . self::fogNoField() . ' '
                        . ($entry['enabled'] ? 'checked' : '') . '> ' . _('Enabled') . '</label>';
                } else {
                    echo '<span class="col">' . (int)$entry['position'] . '</span><span class="col">'
                        . ($entry['enabled'] ? _('Enabled') : _('Disabled')) . '</span>';
                }
                echo '</div>';
            }
        }
        if ($view['editable']) {
            echo '<button type="submit" class="btn btn-primary">' . _('Save scripts') . '</button>';
        }
        echo '<p class="mt-2" role="status"></p></div></div></form>';
    }

    /**
     * Creates the WIM File tab and the controls for reading and importing
     * one index of an image.wim (#3574).
     *
     * @return void
     */
    public function imageWimFile()
    {
        $place = $this->_wimPlace();
        $index = $place['index'];
        $hidden = ' d-none';
        $isEdition = WimEdition::isEdition($this->obj);
        $i18n = [
            'uses' => _('This image uses index %d of the imported file.'),
            'none' => $isEdition
                ? _('Choose the edition again')
                : _('This image has no imported file.'),
            'again' => _('Choose the edition again')
        ];
        // An admin who may not see the owner gets no line about its folder.
        $showPlace = !$isEdition || WimEdition::visibleOwnerID($this->obj) > 0;
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('WIM File');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body table-responsive">';
        if ($showPlace) {
            // Both are drawn: a save of the path can show the other one.
            echo '<p id="image-wim-place" class="' . ('' === $place['error'] ? '' : $hidden) . '">';
            echo _('Storage Node') . ': <strong>' . \Initiator::e($place['nodeName']) . '</strong><br/>';
            echo _('Folder') . ': <code>' . \Initiator::e($place['folder']) . '</code>';
            echo '</p>';
            echo '<p id="image-wim-no-place" class="text-danger' . ('' === $place['error'] ? $hidden : '') . '">';
            echo \Initiator::e($place['error']);
            echo '</p>';
        }
        echo '<p id="image-wim-status">';
        echo \Initiator::e($index > 0 ? sprintf($i18n['uses'], $index) : $i18n['none']);
        echo '</p>';
        echo '<p>';
        echo $isEdition
            ? _('Click Read file, then select an edition.')
            : _('Copy the file to this folder as image.wim, then click Read file.');
        echo '</p>';
        // Why the last Read file or Import was refused. It stays, so that a
        // command in it can be copied.
        echo '<p id="image-wim-error" class="text-danger text-break d-none" role="alert"></p>';
        // Hidden until a file is read.
        echo '<table id="image-wim-table" '
            . 'class="table table-sm table-striped mb-0 d-none" data-i18n="'
            . \Initiator::e((string)json_encode($i18n))
            . '">';
        echo '<thead><tr><th></th>';
        foreach (
            [
                _('Index'),
                _('Name'),
                _('Edition'),
                _('Architecture'),
                _('Size')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        // Drawn but hidden with no import: an import shows them, with no reload.
        $mayCreate = !$isEdition && Authorization::can('image.create');
        $noImport = $index > 0 ? '' : $hidden;
        if (!$isEdition) {
            $this->_wimEditions($mayCreate, $noImport);
        }
        echo '</div>';
        // All float right in a block footer, so the first is the rightmost.
        echo '<div class="card-footer">';
        echo self::makeButton(
            'image-wim-import',
            $isEdition ? _('Use this edition') : _('Import'),
            'btn btn-primary float-end',
            'type="button" disabled'
        );
        if ($mayCreate) {
            echo self::makeButton(
                'image-wim-new',
                _('New image from this edition'),
                'btn btn-secondary float-end image-wim-imported' . $noImport,
                'type="button" disabled'
            );
        }
        echo self::makeButton(
            'image-wim-read',
            _('Read file'),
            'btn btn-secondary float-end',
            'type="button"'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * The part of the WIM File tab with the other images of this file
     * (#3571): the name of a new one, and the list of those that exist.
     *
     * fog.image.edit.js adds a row for a new image, so the list is there but
     * hidden when it is empty.
     *
     * @param bool   $mayCreate Whether the user may create an image.
     * @param string $noImport  The class that hides the name field, or ''.
     *
     * @return void
     */
    private function _wimEditions($mayCreate, $noImport)
    {
        $visible = [];
        $hidden = 0;
        foreach (WimEdition::editionsOf($this->obj) as $edition) {
            if (Authorization::objectInScope('image', $edition['id'])) {
                $visible[] = $edition;
            } else {
                $hidden++;
            }
        }
        if ($mayCreate) {
            echo '<div class="mt-3 image-wim-imported' . $noImport . '">';
            echo self::makeLabel('form-label', 'image-wim-name', _('Name of the new image'));
            echo self::makeInput(
                'form-control',
                'image-wim-name',
                _('Name of the new image'),
                'text',
                'image-wim-name',
                '',
                false,
                false,
                -1,
                ImageGenerations::NAME_MAX
            );
            echo '</div>';
        }
        echo '<div id="image-wim-editions" class="mt-3'
            . (count($visible) + $hidden > 0 ? '' : ' d-none') . '">';
        echo '<p>';
        echo _('After an import, choose the edition of each of these images again.');
        echo '</p>';
        echo '<table class="table table-sm table-striped mb-0">';
        echo '<thead><tr><th>' . _('Name') . '</th><th>' . _('Index') . '</th><th></th></tr></thead>';
        echo '<tbody>';
        foreach ($visible as $edition) {
            echo '<tr><td><a href="?node=image&sub=edit&id=' . $edition['id'] . '">'
                . \Initiator::e($edition['name']) . '</a></td>';
            echo '<td>' . $edition['index'] . '</td>';
            echo '<td class="image-wim-again">'
                . ($edition['current'] ? '' : _('Choose the edition again')) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($hidden > 0) {
            echo '<p class="mt-2 mb-0">';
            printf(
                ngettext(
                    '%d image outside your scope uses this file too.',
                    '%d images outside your scope use this file too.',
                    $hidden
                ),
                $hidden
            );
            echo '</p>';
        }
        echo '</div>';
    }
    /**
     * Creates the boot PIN tab: one button that requests a PIN for this
     * image, and the modal that shows it.
     *
     * The tab holds no form, so nothing it renders can submit one. The
     * click is bound in fog.image.edit.js; the Content Security Policy
     * refuses an inline handler.
     *
     * @return void
     */
    public function imageBootPin()
    {
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Deploy Image by PIN');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p>';
        echo _('A PIN lets a technician deploy this image from the iPXE '
            . 'menu with no username and no password.');
        echo ' ';
        echo _('At the menu, pick Deploy Image by PIN and type the PIN.');
        echo '</p>';
        echo '<p>';
        echo _('The PIN works for any number of hosts until it expires or '
            . 'is revoked. It deploys this image only. A host keeps its own '
            . 'assigned image.');
        echo '</p>';
        echo '</div>';
        // BootPin::issueForImage() also asks for the Deploy task type.
        if (Authorization::can(
            Authorization::resolvePagePermission('image', 'requestpin', true)
        )
            && Authorization::canTaskType(TaskType::DEPLOY)
        ) {
            echo '<div class="card-footer">';
            echo self::makeButton(
                'image-request-pin',
                _('Request PIN'),
                'btn btn-primary float-end',
                'type="button"'
            );
            echo '</div>';
        }
        echo '</div>';
        echo $this->_bootPinModal();
    }
    /**
     * The sentence under a newly requested image PIN.
     *
     * An image PIN keeps an encrypted copy only when the server has a
     * Reveal PIN key (BootPin::revealKey()), so the text depends on it.
     *
     * @param bool $canReveal Whether the server can keep a copy.
     *
     * @return string
     */
    public static function pinResultNote($canReveal)
    {
        return $canReveal
            ? _('A user with the Reveal PIN permission can show it again '
                . 'from Boot PINs, while it is still '
                . 'active.')
            : _('This is the only time it is shown.');
    }
    /**
     * The modal that shows a requested boot PIN.
     *
     * The PIN lands here and nowhere else, and closing the modal clears it,
     * because the server cannot show it again.
     *
     * @return string
     */
    private function _bootPinModal()
    {
        return self::makeModal(
            'image-boot-pin-modal',
            '<h4 class="card-title">'
            . _('Boot PIN')
            . '</h4>',
            // Two states in one modal. The request state asks how long the
            // PIN works and issues nothing; the result state shows the PIN.
            // fog.image.edit.js swaps them with d-none.
            self::bootPinRequestFields('image-boot-pin')
            . self::_bootPinModeFields()
            . '<div id="image-boot-pin-result" class="d-none">'
            . '<p>'
            . _('Type this PIN at the iPXE menu, under Deploy Image by '
                . 'PIN. It deploys this image only.')
            . '</p>'
            . '<input type="text" class="form-control form-control-lg '
            . 'text-center" readonly id="image-boot-pin-value"/>'
            . '<p class="mt-3">'
            . _('Expires')
            . ': <span id="image-boot-pin-expires"></span></p>'
            . '<p>'
            . self::pinResultNote(null !== BootPin::revealKey())
            . '</p>'
            . '</div>',
            // A dismiss takes the outline secondary on the left and the
            // commit takes the primary on the right; the footer is flex, so
            // the classes place them, not the order. Done replaces both once
            // the PIN is shown.
            self::makeButton(
                'image-boot-pin-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'image-boot-pin-submit',
                _('Request PIN'),
                'btn btn-primary float-end',
                'type="button"'
            )
            . self::makeButton(
                'image-boot-pin-close',
                _('Done'),
                'btn btn-outline-secondary float-start d-none',
                'data-bs-dismiss="modal"'
            ),
            '',
            'success'
        );
    }
    /**
     * The Unattended deploy box of the image PIN request state (#2639).
     *
     * Unticked by default. While it is ticked, fog.image.edit.js shows the
     * warning line with the expiry the lifetime fields give: lifetime()'s
     * expires, or now plus the default lifetime when the fields are empty,
     * or no date while the lifetime is an error. The warning blocks
     * nothing; the administrator decides what lifetime to accept. The texts
     * are rendered here with _() into data- attributes, so the JS carries
     * no English.
     *
     * @return string
     */
    private static function _bootPinModeFields()
    {
        $data = [
            'default-minutes' => (string)BootPin::pinMinutes(),
            // %1$s is the expiry, in this computer's clock.
            'warning' => _('Any computer that boots this PIN is erased and '
                . 'deployed with no confirmation, until %1$s. A longer '
                . 'lifetime gives more time to guess the PIN.'),
            'warning-no-date' => _('Any computer that boots this PIN is '
                . 'erased and deployed with no confirmation, until the PIN '
                . 'expires. A longer lifetime gives more time to guess the '
                . 'PIN.')
        ];
        return '<div id="image-boot-pin-mode" class="mt-3">'
            . '<div class="form-check">'
            . '<input class="form-check-input" type="checkbox" '
            . 'id="image-boot-pin-unattended"/>'
            . '<label class="form-check-label" '
            . 'for="image-boot-pin-unattended">'
            . _('Unattended deploy: skip the image confirmation')
            . '</label>'
            . '</div>'
            . '<p class="form-text">'
            . _('The deploy starts as soon as the PIN is entered. The disk '
                . 'checks still run.')
            . '</p>'
            . '<div id="image-boot-pin-unattended-warning" '
            . 'class="alert alert-warning d-none" role="alert"'
            . self::dataAttributes($data)
            . '></div>'
            . '</div>';
    }
    /**
     * Dispatch anchor for sub=requestpin. A GET never does the work.
     *
     * FOGPageManager::render() looks the BASE method up first, so a sub that
     * exists only as requestpinPost() would fall through to the node's
     * default page and answer 200 (see TaskManagement::requestpin()).
     *
     * @return void
     */
    public function requestpin()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Boot PIN Failed')
                ]
            )
        );
    }
    /**
     * Requests a boot PIN for one image.
     *
     * The route-level permission is task.task (Authorization::SUB_OVERRIDES).
     * BootPin::issueForImage() adds the Deploy task type, the same gate Deploy
     * Image applies, and the PIN is returned in this answer only.
     *
     * @return void
     */
    public function requestpinPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // "imageid", not "id", the name the task page also avoids: the
            // page constructor loads `id` as this page's own object and
            // answers 404 for one that does not exist, before this sub runs.
            $id = (int)filter_input(INPUT_POST, 'imageid', FILTER_VALIDATE_INT);
            // No value means the default lifetime. Text that is not an int
            // becomes false, which issueForImage() refuses with 400
            // rather than quietly using the default.
            $minutes = filter_input(INPUT_POST, 'minutes');
            $minutes = (null === $minutes || '' === $minutes)
                ? null
                : filter_var($minutes, FILTER_VALIDATE_INT);
            // The Unattended deploy box (#2639). Anything that is not a
            // true value, or no value, issues an interactive PIN.
            $unattended = true === filter_input(
                INPUT_POST,
                'unattended',
                FILTER_VALIDATE_BOOLEAN
            );
            // issueForImage() answers 404 for an id this user cannot see.
            $issued = BootPin::issueForImage(
                $id,
                (int)self::$FOGUser->get('id'),
                $minutes,
                $unattended
            );
            $code = HTTPResponseCodes::HTTP_CREATED;
            $msg = json_encode(
                [
                    'msg' => _('Boot PIN issued.'),
                    'title' => _('Boot PIN'),
                    'pin' => $issued['pin'],
                    'expires' => self::formatTime(
                        $issued['expires'],
                        'Y-m-d H:i:s'
                    )
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The text the integrity table needs, translated here and not in JS.
     *
     * Shared by the Integrity tab and the Images Overview, which draw the
     * same badge from the same derived state.
     *
     * @return array
     */
    private static function _integrityI18n()
    {
        $states = [];
        foreach (array_keys(ImageIntegrity::STATES) as $state) {
            $states[$state] = ImageIntegrity::label($state);
        }
        return [
            'states' => $states,
            'colors' => ImageIntegrity::STATES,
            'none' => _('No storage node is assigned to this image.'),
            'loading' => _('Loading...'),
            'loadFail' => _('The list could not be read. Click Refresh to try again.'),
            'never' => _('Never'),
            'seconds' => _('seconds'),
            'noFailures' => _('None'),
            'master' => _('Master node'),
            'replica' => _('Replica node'),
            'disabled' => _('Disabled'),
            'primary' => _('Primary'),
            'staleGeneration' => _('Checked at generation {checked}. The image is now at generation {current}.'),
            // The script picks one by the count. ngettext() with 1 and with
            // 2 gives the translator's singular and plural form.
            'failureCountOne' => ngettext('{count} problem', '{count} problems', 1),
            'failureCount' => ngettext('{count} problem', '{count} problems', 2),
            'failureCapped' => _('Showing the first {shown} of {count}.'),
            'problems' => [
                'missing' => _('Missing'),
                'size' => _('Size differs'),
                'checksum' => _('Checksum differs'),
                'extra' => _('Extra file')
            ]
        ];
    }
    /**
     * The rows of ImageIntegrity::rows() for the Integrity tab. A node that
     * the newest copy of the image waits for has the text 'wait' (#4190). So
     * has one that FOG refuses to copy to, while its row shows the result of
     * a check that found problems (#4338). A storage pool that is turned off
     * comes before both, unless the node has the current copy (#4353).
     *
     * @param int $imageID the image
     *
     * @throws \PDOException when the rows cannot be read: no rows would say
     *                       that the image has no storage node
     *
     * @return array
     */
    private static function _integrityRows(int $imageID): array
    {
        $throwing = PDODB::$throwOnQueryError;
        PDODB::$throwOnQueryError = true;
        try {
            $rows = ImageIntegrity::rows($imageID);
        } finally {
            PDODB::$throwOnQueryError = $throwing;
        }
        try {
            $waits = (new ImageCopyWaitManager())->forImage($imageID);
        } catch (\Throwable $e) {
            // The states of the copies are of use without it.
            self::logFault('Integrity tab: ' . $e->getMessage());
            $waits = [];
        }
        try {
            $offPools = StoragePaths::offPools($imageID);
        } catch (\Throwable $e) {
            self::logFault('Integrity tab: ' . $e->getMessage());
            $offPools = [];
        }
        foreach ($rows as &$row) {
            $nodeID = (int)$row['nodeID'];
            $wait = $waits[$nodeID] ?? null;
            if (isset($offPools[$nodeID])
                && !in_array($row['state'] ?? null, [ImageIntegrity::VERIFIED, ImageIntegrity::EXPIRED], true)
            ) {
                $row['wait'] = StoragePaths::canName($nodeID)
                    ? sprintf(_('The storage pool %s is turned off.'), $offPools[$nodeID])
                    : _('The storage pool of the image is turned off.');
            } elseif (null !== $wait) {
                $row['wait'] = sprintf(
                    null === $wait['refusal']
                        ? _('Waits for the newest copy since %1$s: %2$s')
                        : _('Not copied to this storage node since %1$s: %2$s'),
                    ImageIntegrity::timeDisplay($wait['since']),
                    $wait['refusal'] ?? ImageCopyWaitManager::reasonText($wait['reason']) ?? $wait['reason']
                );
            }
        }
        unset($row);
        return $rows;
    }
    /**
     * The rows of the Integrity tab, as {"data": [...]}.
     *
     * The dispatcher asked for image.view and the scope of the image.
     *
     * @return void
     */
    public function getIntegrityList()
    {
        header('Content-type: application/json');
        try {
            $rows = self::_integrityRows((int)$this->obj->get('id'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Image Integrity'));
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $rows], JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }
    /**
     * Creates the image integrity tab: one row for each storage node, and the
     * button that asks each enabled node to verify the image again.
     *
     * The tab holds no form. fog.image.edit.js loads the rows from
     * getIntegrityList() and binds the click; the Content Security Policy
     * refuses an inline handler. The service does the hashing, so the button
     * only asks and the rows say Pending until the service next runs.
     *
     * @return void
     */
    public function imageIntegrity()
    {
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Image Integrity');
        echo '</h4>';
        echo '<br/>';
        echo _('FOG records the checksum of every file of this image when the image is captured.');
        echo ' ';
        echo _('Each storage node compares the files it holds with that record.');
        echo '</div>';
        // Not table-responsive: DataTables puts the table in its own scroll box.
        echo '<div class="card-body">';
        echo '<table id="image-integrity-table" '
            . 'class="display table table-bordered table-striped"'
            . self::dataAttributes(['i18n' => (string)json_encode(self::_integrityI18n())])
            . '>';
        echo '<thead><tr>';
        foreach (
            [
                _('Storage Node'),
                _('Storage Group'),
                _('State'),
                _('Generation'),
                _('Last Attempt'),
                _('Last Success'),
                _('Last Full Read'),
                _('Duration'),
                _('Problems')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '<p class="form-text mb-0">';
        echo _('A node checks its images on a schedule. Verify Image asks each enabled node to check this image again now. Click Refresh to see the result.');
        echo '</p>';
        echo '</div>';
        if (Authorization::can('image.edit')) {
            echo '<div class="card-footer">';
            echo self::makeButton(
                'image-verify',
                _('Verify Image'),
                'btn btn-primary float-end',
                'type="button"'
            );
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * The text the Generations tab needs, translated here and not in JS.
     *
     * @return array
     */
    private static function _generationsI18n()
    {
        return [
            // imageArchive.iaState
            'states' => [
                'pending' => _('Waiting to be chunked (full size)'),
                'archived' => _('Archived'),
                'broken' => _('Broken'),
                'deleting' => _('Deleting')
            ],
            // imageRestore.irState
            'restoreStates' => [
                'queued' => _('Queued'),
                'running' => _('Running'),
                'placing' => _('Placing'),
                'done' => _('Done'),
                'failed' => _('Failed')
            ],
            // What the files were checked against: S3's `checked`.
            'checked' => [
                'manifest' => _('recorded manifest'),
                'ingest' => _('no recorded manifest')
            ],
            'generationHeadings' => [
                _('Generation'),
                _('State'),
                _('Size'),
                _('Checked against'),
                _('Created'),
                _('Label')
            ],
            'restoreHeadings' => [
                _('Generation'),
                _('New image'),
                _('State'),
                _('Checked against'),
                _('Message'),
                _('Created')
            ],
            'empty' => _('No archived generations.'),
            'off' => _('Generation history is off. Set IMAGEARCHIVEGENERATIONS under FOG Configuration.'),
            'offImage' => _('Generation history is off for this image.'),
            'protectedBadge' => _('Protected'),
            'noRestores' => _('No restore requests.'),
            'loadFail' => _('Unable to load the generations of this image.'),
            'noAnswer' => _('The server gave no answer.'),
            'restore' => _('Restore'),
            'delete' => _('Delete'),
            // Why a button is off for the ticked rows.
            'deleteProtected' => _('A selected generation is protected. Remove the protection first.'),
            'restoreBroken' => _('A broken generation cannot be restored.'),
            'confirmDelete' => _('Delete generation {generation} of this image? It cannot be restored afterward.'),
            'confirmDeleteMany' => _('Delete generations {numbers} of this image? They cannot be restored afterward.'),
            // S6: the free space the restore needs, when the manifest gives
            // the sizes; with no manifest, only the question.
            'confirmRestore' => _('Restore generation {generation} as a new image? It needs about {size} free on the storage node.'),
            'confirmRestoreNoSize' => _('Restore generation {generation} as a new image?')
        ];
    }
    /**
     * Creates the generations tab (#2331, S4): the archived generations of
     * this image and the requests to restore one of them.
     *
     * The method draws two tables with no rows. fog.image.edit.js fills them
     * from the generations sub when the tab opens. The buttons act on the
     * ticked rows and post the restoregeneration, deletegeneration and
     * updategeneration subs. Those subs check the permission; here it only
     * decides which buttons and dialogs are drawn.
     *
     * @return void
     */
    public function imageGenerations()
    {
        $i18n = self::_generationsI18n();
        $mayRestore = Authorization::can('image.create');
        $mayDelete = Authorization::can('image.delete');
        $mayEdit = Authorization::can('image.edit');
        // 0, or no settings row, archives no new generation (the setting's
        // own description). History already kept still lists. The number is
        // the image's own, else the global one (S5).
        $off = 0 === ImageGenerations::keepFor($this->obj);
        $inherits = ImageGenerations::inherits($this->obj);
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Archived Generations');
        echo '</h4>';
        echo '<br/>';
        echo _('When an image is captured again, FOG keeps the replaced files as an archived generation.');
        echo ' ';
        echo _('Restore makes a new, disabled image from a generation.');
        echo '</div>';
        // Not table-responsive: it cuts off the menu of the button group.
        echo '<div class="card-body">';
        echo self::_generationsTable(
            'image-generations-table',
            $i18n['generationHeadings'],
            self::dataAttributes([
                'can-restore' => $mayRestore ? '1' : '0',
                'can-delete' => $mayDelete ? '1' : '0',
                'can-edit' => $mayEdit ? '1' : '0',
                'history-off' => $off ? '1' : '0',
                'inherits' => $inherits ? '1' : '0',
                'i18n' => (string)json_encode($i18n)
            ])
        );
        echo self::_generationButtons($mayDelete, $mayRestore, $mayEdit);
        echo '</div>';
        echo '</div>';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Restore Requests');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo self::_generationsTable('image-restores-table', $i18n['restoreHeadings']);
        echo '</div>';
        echo '</div>';
        if ($mayDelete) {
            echo self::_generationModal(
                'delete',
                _('Delete Generation'),
                '',
                $i18n['delete'],
                'btn btn-outline-secondary float-end',
                'danger'
            );
        }
        if ($mayRestore) {
            echo self::_generationModal('restore', _('Restore Generation'), '', $i18n['restore']);
        }
        if ($mayEdit) {
            // Outside any form, and not a column of the image.
            echo self::_generationModal(
                'label',
                _('Edit label'),
                self::makeLabel('form-label', 'image-generation-label-text', _('Label'))
                . self::makeInput(
                    'form-control',
                    '',
                    '',
                    'text',
                    'image-generation-label-text',
                    '',
                    false,
                    false,
                    -1,
                    ImageGenerations::LABEL_MAX,
                    self::fogNoField()
                ),
                _('Save label')
            );
        }
    }
    /**
     * A table of the Generations tab, with its headings and no rows.
     *
     * @param string $id         the ID of the table
     * @param array  $headings   the text of each heading
     * @param string $attributes more attributes, escaped
     *
     * @return string
     */
    private static function _generationsTable($id, array $headings, $attributes = '')
    {
        return '<table id="' . $id . '" class="display table table-bordered table-striped"'
            . $attributes . '><thead><tr><th>'
            . implode('</th><th>', array_map(['Initiator', 'e'], $headings))
            . '</th></tr></thead><tbody></tbody></table>';
    }
    /**
     * The buttons below the archived generations. They act on the ticked rows,
     * and each is off until a row that it applies to is ticked.
     *
     * @param bool $mayDelete  may the user delete a generation
     * @param bool $mayRestore may the user restore a generation
     * @param bool $mayEdit    may the user protect or name a generation
     *
     * @return string '' when the user may do none of these
     */
    private static function _generationButtons($mayDelete, $mayRestore, $mayEdit)
    {
        $off = static function ($hint) {
            return 'disabled="disabled" data-hint="' . \Initiator::e($hint) . '"';
        };
        $buttons = '';
        if ($mayDelete) {
            $buttons .= self::makeButton(
                'image-generation-delete',
                _('Delete selected'),
                'btn btn-danger float-start',
                'type="button" disabled="disabled"'
            );
        }
        if ($mayRestore) {
            $buttons .= self::makeButton(
                'image-generation-restore',
                _('Restore selected'),
                'btn btn-secondary float-start',
                'type="button" ' . $off(_('Select one archived generation'))
            );
        }
        if ($mayEdit) {
            $buttons .= self::makeActionGroup(
                [
                    [
                        'id' => 'image-generation-protect',
                        'text' => _('Protect selected'),
                        'props' => $off(_('Select one or more rows that are not protected'))
                    ],
                    [
                        'id' => 'image-generation-unprotect',
                        'text' => _('Unprotect selected'),
                        'props' => $off(_('Select one or more protected rows'))
                    ],
                    [
                        'id' => 'image-generation-label',
                        'text' => _('Edit label'),
                        'props' => $off(_('Select one row'))
                    ]
                ],
                'left'
            );
        }
        return self::actionBox($buttons);
    }
    /**
     * A dialog of the Generations tab. The script writes the question.
     *
     * @param string $action      delete, restore or label: a part of each ID
     * @param string $title       the title
     * @param string $body        the body, '' for a dialog that asks a question
     * @param string $commit      the text of the button that posts
     * @param string $commitClass the classes of that button
     * @param string $type        the type of the dialog
     *
     * @return string
     */
    private static function _generationModal(
        $action,
        $title,
        $body,
        $commit,
        $commitClass = 'btn btn-primary float-end',
        $type = 'primary'
    ) {
        $prefix = 'image-generation-' . $action;
        return self::makeModal(
            $prefix . '-modal',
            '<h4 class="modal-title">' . \Initiator::e($title) . '</h4>',
            $body ?: '<p class="mb-0" id="' . $prefix . '-question"></p>',
            self::makeButton(
                $prefix . '-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                $prefix . '-confirm',
                $commit,
                $commitClass,
                'type="button"'
            ),
            '',
            $type
        );
    }
    /**
     * Dispatch anchor for sub=readwim, as verifyimage().
     *
     * @return void
     */
    public function readwim()
    {
        $this->_postOnly(_('Read WIM File Failed'));
    }
    /**
     * Dispatch anchor for sub=importwim, as verifyimage().
     *
     * @return void
     */
    public function importwim()
    {
        $this->_postOnly(_('Import WIM File Failed'));
    }
    /**
     * Reads the editions of the image.wim in the image's folder (#3574).
     *
     * The route-level permission is image.edit: it opens an SSH session to
     * the storage node.
     *
     * @return void
     */
    public function readwimPost()
    {
        $this->_generationSub(
            _('Read WIM File Failed'),
            function ($Image, $id) {
                $body = WimImport::read($id);
                foreach ($body['editions'] as &$edition) {
                    $edition['size'] = self::formatByteSize($edition['appliedBytes']);
                }
                unset($edition);
                // The title and msg are what $.notifyFromAPI reads.
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    $body + ['title' => _('Read WIM File'), 'msg' => _('Select the index to import.')]
                ];
            }
        );
    }
    /**
     * Imports one index of that file.
     *
     * The route-level permission is image.edit.
     *
     * @return void
     */
    public function importwimPost()
    {
        $this->_generationSub(
            _('Import WIM File Failed'),
            function ($Image, $id) {
                $index = $this->_requiredWimIndex();
                // The index is of the file that the tab showed.
                $body = WimImport::import($id, $index, $this->_postedWimFileId());
                // The page shows it with no reload (#3730). $Image was read
                // before the import.
                $body['serverSize'] = self::formatByteSize((new Image($id))->get('srvsize'));
                // As RouteImages::imageWimImport() does.
                Audit::record(WimImport::auditRow($id, (string)$Image->get('name'), $index));
                return [
                    HTTPResponseCodes::HTTP_ACCEPTED,
                    $body + [
                        'title' => _('Import WIM File'),
                        'msg' => WimEdition::isEdition($Image)
                            ? _('Image updated!')
                            : _('Image imported. It can be deployed after the storage node has verified it.')
                    ]
                ];
            }
        );
    }
    /**
     * Dispatch anchor for sub=createwimedition, as verifyimage().
     *
     * @return void
     */
    public function createwimedition()
    {
        $this->_postOnly(_('Image Create Fail'));
    }
    /**
     * Makes a new image of one index of the file of this image (#3571).
     *
     * The route-level permission is image.create. This also reads the file of
     * the owner, so image.edit is asked here, as
     * RouteImages::imageWimEdition() does.
     *
     * @return void
     */
    public function createwimeditionPost()
    {
        $this->_generationSub(
            _('Image Create Fail'),
            function ($Image, $id) {
                Authorization::assertPermission('image.edit');
                $index = $this->_requiredWimIndex();
                $name = trim($this->_postedWimName());
                // As importwimPost(): the index is of the file that the tab
                // showed.
                $newID = WimEdition::create($id, $name, $index, $this->_postedWimFileId());
                Audit::record(WimEdition::auditRow($newID, $name, $index));
                return [
                    HTTPResponseCodes::HTTP_CREATED,
                    [
                        'id' => $newID,
                        'name' => $name,
                        'index' => $index,
                        'title' => _('Image Create Success'),
                        'msg' => _('Image added!')
                    ]
                ];
            }
        );
    }
    /**
     * Dispatch anchor for sub=enginepreview, as verifyimage().
     *
     * @return void
     */
    public function enginepreview()
    {
        $this->_postOnly(_('Change Imaging Engine Failed'));
    }
    /**
     * Dispatch anchor for sub=changeengine, as verifyimage().
     *
     * @return void
     */
    public function changeengine()
    {
        $this->_postOnly(_('Change Imaging Engine Failed'));
    }
    /**
     * Answers if the imaging engine can change, and everything that stops it
     * (#3690). It changes nothing.
     *
     * The route-level permission is image.edit: it opens an SSH session to
     * each storage node.
     *
     * @return void
     */
    public function enginepreviewPost()
    {
        $this->_generationSub(
            _('Change Imaging Engine Failed'),
            function ($Image, $id) {
                // A storage node can answer late, and every other page of
                // this user waits for a session that is open.
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                $mayDelete = Authorization::can('image.delete');
                $body = ImageEngineChange::preview($id, $mayDelete);
                $stops = array_column($body['refusals'], 'code');
                if (!$mayDelete && [] !== $stops && [] === array_diff($stops, ['data', 'generations'])) {
                    $body['refusals'][] = [
                        'code' => 'permission',
                        'text' => _('You also need the permission to delete images.')
                    ];
                }
                // No title and no msg: the dialog is the answer, and
                // fog.image.edit.js shows no toast for it (#3773).
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    $body + [
                        'fromName' => self::_engineName($body['from']),
                        'toName' => self::_engineName($body['to'])
                    ]
                ];
            }
        );
    }
    /**
     * Changes the imaging engine of an image that has no data. With
     * deletedata it starts the job that deletes the data first (#3643).
     *
     * The route-level permission is image.edit. A delete also needs
     * image.delete, the scope of a delete of the image, and its typed name.
     *
     * @return void
     */
    public function changeenginePost()
    {
        $this->_generationSub(
            _('Change Imaging Engine Failed'),
            function ($Image, $id) {
                // The session stays open, unlike in the preview: the audit
                // rows of the change and of each revoked boot PIN read from
                // it how the user signed in.
                if ($this->_postedDeleteData()) {
                    Authorization::assertPermission('image.delete');
                    Image::assertDeleteInScope([$id]);
                    $name = (string)$Image->get('name');
                    if (trim($this->_postedConfirmName()) !== trim($name)) {
                        throw new \Exception(
                            _('Type the name of the image to confirm the delete.'),
                            HTTPResponseCodes::HTTP_BAD_REQUEST
                        );
                    }
                    $job = ImageEngineJob::request($id, $this->_postedEngine(), $this->_postedEngineToken());
                    Audit::record(
                        ImageEngineJob::auditRow(
                            Audit::IMAGE_ENGINE_DELETE_REQUESTED,
                            $id,
                            $name,
                            $job['from'],
                            $job['to']
                        )
                    );
                    return self::_engineJobStarted($job);
                }
                $body = ImageEngineChange::change($id, $this->_postedEngine(), $this->_postedEngineToken());
                Audit::record(
                    ImageEngineChange::auditRow(
                        $id,
                        (string)$Image->get('name'),
                        $body['from'],
                        $body['engine']
                    )
                );
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    $body + [
                        'title' => _('Change Imaging Engine'),
                        'msg' => ImagingEngine::WIM === $body['engine']
                            ? _('Imaging engine changed. Capture or import the image before you deploy it.')
                            : _('Imaging engine changed. Capture the image before you deploy it.')
                    ]
                ];
            }
        );
    }

    /**
     * Prints the card that shows where the image is, and that moves its current
     * copy to another pool of the same storage node (#3128). It shows only the
     * nodes, the pools and the job that the user can see. fog.image.edit.js
     * draws it again from the answers of currentmovestatus.
     *
     * @return void
     */
    private function _imageCurrentMove(): void
    {
        $body = self::_moveBody((int)$this->obj->get('id'));
        $isHidden = static function (bool $hidden): string {
            return $hidden ? ' d-none' : '';
        };
        echo '<div id="image-move-panel" class="card" data-places="' . $body['placesKey'] . '"><div class="card-body">'
            . '<p>' . _('Archived generations stay in the old pool.') . ' '
            . _('Until the image is in its new pool, this storage node cannot deploy or capture it.') . '</p>'
            . '<div id="image-move-places">' . $body['places'] . '</div>'
            . '<div id="image-move-job" role="status" class="alert ' . ($body['needsHelp'] ? 'alert-danger' : 'alert-warning') . ' mt-3'
            . $isHidden(!$body['isActive']) . '">'
            . '<p class="mb-1"><strong id="image-move-step">' . \Initiator::e($body['step']) . '</strong></p>'
            . '<p class="mb-1" id="image-move-message">' . \Initiator::e($body['message']) . '</p>'
            . '<p class="mb-1" id="image-move-by">' . \Initiator::e($body['by']) . '</p>'
            . '<p class="mb-0" id="image-move-updated">' . \Initiator::e($body['updated']) . '</p></div>'
            . '<div id="image-move-kept" role="status" class="alert alert-info mt-3 text-break' . $isHidden('' === $body['kept']) . '">'
            . \Initiator::e($body['kept']) . '</div>'
            . '<div id="image-move-canceled" role="status" class="alert alert-info mt-3 d-none"></div>';
        // The permission of a start, a cancel and a retry is one and the same.
        if (!self::mayPost('image', 'movecurrent')) {
            echo '</div></div>';
            return;
        }
        echo '<label for="image-move-target" class="mt-3">' . _('Destination storage node and pool') . '</label>'
            . '<select id="image-move-target" class="form-select"' . self::fogNoField() . '>' . $body['options'] . '</select>'
            . '</div><div class="card-footer">'
            . self::makeButton(
                'image-move-cancel',
                \Initiator::e($body['cancel']),
                'btn btn-danger float-start' . $isHidden(!$body['isActive']),
                'type="button"'
            )
            . self::makeButton('image-move-start', _('Move current image'), 'btn btn-primary float-end', 'type="button" disabled')
            . self::makeButton('image-move-retry', _('Retry'), 'btn btn-secondary float-end' . $isHidden(!$body['canRetry']), 'type="button"')
            . '</div></div>';
    }

    /**
     * What the card of the move shows, in the words of the page. The nodes, the
     * pools and the job come from ImageMoveJob, as for the API.
     *
     * @return array{places: string, options: string, placesKey: string, step: string, message: string, by: string, updated: string, cancel: string, close: string, confirm: string, shown: string, kept: string, needsHelp: bool, canRetry: bool, canCancel: bool, isActive: bool, isRunning: bool}
     *         places, options, confirm: escaped HTML. placesKey changes when
     *         places or options does. shown: the page sends it with a cancel
     *         and a retry, see ImageMoveJob::status(). kept: why the last move
     *         left the old files, '' when it did not. isActive: there is a job, so no other one
     *         can start. isRunning: the answer can change by itself, so the page
     *         asks again
     */
    private static function _moveBody(int $id): array
    {
        $job = ImageMoveJob::status($id);
        $steps = [
            ImageMoveJob::QUEUED => _('Waits for earlier writes to end'),
            ImageMoveJob::COPYING => _('Copies the files'),
            ImageMoveJob::STAGED => _('Changes the pool'),
            ImageMoveJob::SWITCHED => _('Checks before the old files are removed'),
            ImageMoveJob::RETIRING => _('Removes the old files'),
            ImageMoveJob::FAILED => _('Stopped')
        ];
        $step = $job ? ($steps[$job['state']] ?? $job['state']) : '';
        $rows = '';
        $options = '<option value="">' . _('Choose a destination pool') . '</option>';
        foreach (ImageMoveJob::places($id) as $node) {
            $rows .= '<tr><td>' . \Initiator::e($node['name']) . '</td><td>' . \Initiator::e($node['pool']['path']) . '</td><td>'
                . \Initiator::e($job && $job['nodeID'] === $node['id'] ? $step : _('No move')) . '</td></tr>';
            foreach ($node['targets'] as $pool) {
                $options .= '<option value="' . $node['id'] . ':' . $pool['id'] . '">'
                    . \Initiator::e($node['name'] . ' · ' . $pool['path']) . '</option>';
            }
        }
        $places = self::listTable('image-move-places-table', [_('Storage Node'), _('Storage Pool'), _('State')], $rows);
        $body = [
            'places' => $places, 'options' => $options, 'placesKey' => md5($places . $options),
            'step' => $step, 'message' => '', 'by' => '', 'updated' => '', 'cancel' => '', 'close' => _('Close'), 'confirm' => '', 'shown' => '', 'kept' => '',
            'needsHelp' => false, 'canRetry' => false, 'canCancel' => false, 'isActive' => false, 'isRunning' => false
        ];
        if (!$job) {
            $kept = ImageMoveJob::lastKept($id);
            if ($kept) {
                $body['kept'] = strtr(_('The last move, {time}, on storage node {node}: {text}'), [
                    '{time}' => self::_shownTime($kept['time']), '{node}' => $kept['node'], '{text}' => $kept['text']
                ]);
            }
            return $body;
        }
        $isNew = in_array($job['state'], [ImageMoveJob::SWITCHED, ImageMoveJob::RETIRING], true);
        $confirm = [$isNew ? _('Keep the old files? The image stays in its new pool.') : _('Cancel the move? The image stays in its old pool.')];
        if ($job['folders']) {
            if (1 === count($job['folders'])) {
                $confirm[] = $isNew ? _('The old files can stay in this folder:') : _('Files can stay in this folder:');
            } else {
                $confirm[] = $isNew ? _('The old files can stay in these folders:') : _('Files can stay in these folders:');
            }
            $isIncomplete = false;
            foreach ($job['folders'] as $folder) {
                $confirm[] = $folder['path'];
                $isIncomplete = $isIncomplete || $folder['incomplete'];
            }
            if ($isIncomplete) {
                $confirm[] = _('This folder can be incomplete.');
            }
            if ('' !== $job['snapins']) {
                $confirm[] = $job['snapins'];
            }
        }
        return array_merge($body, [
            'message' => $job['message'],
            'by' => strtr(_('Started by {user}, {time}'), ['{user}' => $job['createdBy'], '{time}' => self::_shownTime($job['created'])]),
            'updated' => strtr(_('Last change: {time}'), ['{time}' => self::_shownTime($job['updated'])]),
            'cancel' => $isNew ? _('Keep the old files') : _('Cancel move'),
            'confirm' => implode('<br>', array_map([\Initiator::class, 'e'], $confirm)),
            'shown' => $job['shown'],
            'needsHelp' => $job['needsHelp'],
            'canRetry' => $job['canRetry'],
            'canCancel' => $job['canCancel'],
            'isActive' => true,
            // A cancel that waits for other work can be ready soon.
            'isRunning' => ImageMoveJob::FAILED !== $job['state'] || !$job['canCancel']
        ]);
    }

    /**
     * Dispatch anchor for sub=movecurrent, as verifyimage().
     *
     * @return void
     */
    public function movecurrent()
    {
        $this->_postOnly(_('Move Image Failed'));
    }
    /**
     * Dispatch anchor for sub=cancelmove, as verifyimage().
     *
     * @return void
     */
    public function cancelmove()
    {
        $this->_postOnly(_('Cancel Move Failed'));
    }
    /**
     * Dispatch anchor for sub=retrymove, as verifyimage().
     *
     * @return void
     */
    public function retrymove()
    {
        $this->_postOnly(_('Move Image Failed'));
    }
    /**
     * Dispatch anchor for sub=currentmovestatus, as verifyimage().
     *
     * @return void
     */
    public function currentmovestatus()
    {
        $this->_postOnly(_('Move Image Status Failed'));
    }

    /**
     * Starts a move of the current copy to another pool of its storage node
     * (#3128). FOGFileDeleter does the work.
     *
     * @return void
     */
    public function movecurrentPost()
    {
        $this->_generationSub(_('Move Image Failed'), static function ($image, $id): array {
            $node = (int)filter_input(INPUT_POST, 'nodeid', FILTER_VALIDATE_INT);
            $pool = (int)filter_input(INPUT_POST, 'poolid', FILTER_VALIDATE_INT);
            ImageMoveJob::request($id, $node, $pool);
            return [HTTPResponseCodes::HTTP_ACCEPTED, self::_moveBody($id) + [
                'title' => _('Move Image'),
                'msg' => _('FOG moves the image in the background. This page shows how far the move is.')
            ]];
        });
    }

    /** The move that the page showed for this click. A post without it is refused. */
    private static function _postedMoveShown(): string
    {
        return (string)filter_input(INPUT_POST, 'shown');
    }

    /**
     * Ends a move (#3128). `canceled` names the folders that can stay. The page
     * shows it until the user leaves.
     */
    public function cancelmovePost()
    {
        $this->_generationSub(_('Cancel Move Failed'), static function ($image, $id): array {
            $left = ImageMoveJob::cancel($id, self::_postedMoveShown())['text'];
            return [HTTPResponseCodes::HTTP_OK, self::_moveBody($id) + [
                'canceled' => trim(_('FOG ended the move.') . ' ' . $left),
                'title' => _('Move Image'),
                'msg' => _('FOG ended the move.')
            ]];
        });
    }

    /** Starts a failed move again (#3128). */
    public function retrymovePost()
    {
        $this->_generationSub(_('Move Image Failed'), static function ($image, $id): array {
            ImageMoveJob::retry($id, self::_postedMoveShown());
            return [HTTPResponseCodes::HTTP_ACCEPTED, self::_moveBody($id) + [
                'title' => _('Move Image'),
                'msg' => _('FOG starts the move again.')
            ]];
        });
    }

    /**
     * What the card of the move shows (#3128). The page asks for it with no
     * message, so the answer has no title and msg.
     *
     * @return void
     */
    public function currentmovestatusPost()
    {
        $this->_generationSub(_('Move Image Status Failed'), static function ($image, $id): array {
            return [HTTPResponseCodes::HTTP_OK, self::_moveBody($id)];
        });
    }
    /**
     * Dispatch anchor for sub=retryengine, as verifyimage().
     *
     * @return void
     */
    public function retryengine()
    {
        $this->_postOnly(_('Change Imaging Engine Failed'));
    }
    /**
     * Dispatch anchor for sub=cancelengine, as verifyimage().
     *
     * @return void
     */
    public function cancelengine()
    {
        $this->_postOnly(_('Change Imaging Engine Failed'));
    }
    /**
     * Dispatch anchor for sub=enginestatus, as verifyimage().
     *
     * @return void
     */
    public function enginestatus()
    {
        $this->_postOnly(_('Change Imaging Engine Failed'));
    }
    /**
     * Starts a stopped change of the engine again (#3643). It deletes files,
     * so it asks what the start asked, the name aside.
     *
     * The route-level permission is image.delete.
     *
     * @return void
     */
    public function retryenginePost()
    {
        $this->_generationSub(
            _('Change Imaging Engine Failed'),
            function ($Image, $id) {
                // Both here: the route-level permission is one of the two.
                Authorization::assertPermission('image.edit');
                Authorization::assertPermission('image.delete');
                Image::assertDeleteInScope([$id]);
                $job = ImageEngineJob::retry($id);
                Audit::record(
                    ImageEngineJob::auditRow(
                        Audit::IMAGE_ENGINE_DELETE_RETRIED,
                        $id,
                        (string)$Image->get('name'),
                        $job['from'],
                        $job['to'],
                        $job['started']
                    )
                );
                return self::_engineJobStarted($job);
            }
        );
    }
    /**
     * Ends a change of the engine that deletes files, and keeps the engine
     * (#3643).
     *
     * The route-level permission is image.edit.
     *
     * @return void
     */
    public function cancelenginePost()
    {
        $this->_generationSub(
            _('Change Imaging Engine Failed'),
            function ($Image, $id) {
                // Read first: the cancel removes the job, and the audit row
                // names both engines.
                $job = ImageEngineJob::view($id);
                if (null === $job) {
                    throw new \Exception(
                        _('The imaging engine of this image is not being changed.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                $body = ImageEngineJob::cancel($id);
                Audit::record(
                    ImageEngineJob::auditRow(
                        Audit::IMAGE_ENGINE_DELETE_CANCELED,
                        $id,
                        (string)$Image->get('name'),
                        $job['from'],
                        $job['to'],
                        $body['deleted']
                    )
                );
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    $body + [
                        'title' => _('Change Imaging Engine'),
                        'msg' => $body['deleted']
                            ? _('The change is canceled. Files were deleted already, so capture the image again before you deploy it.')
                            : _('The change is canceled. The image is as it was. Its boot PINs stay revoked.')
                    ]
                ];
            }
        );
    }
    /**
     * Answers what a change of the engine that deletes files does now
     * (#3643). It reads the database only.
     *
     * The route-level permission is image.view.
     *
     * @return void
     */
    public function enginestatusPost()
    {
        $this->_generationSub(
            _('Change Imaging Engine Failed'),
            function ($Image, $id) {
                $job = ImageEngineJob::view($id);
                // No title and no msg, as in the preview.
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    null === $job ? ['job' => null] : self::_engineJobBody($job)
                ];
            }
        );
    }
    /**
     * The answer for a job that starts, or starts again.
     *
     * @param array $job The job, as ImageEngineJob::view() gives it.
     *
     * @return array [code, body]
     */
    private static function _engineJobStarted(array $job): array
    {
        return [
            HTTPResponseCodes::HTTP_ACCEPTED,
            self::_engineJobBody($job) + [
                'title' => _('Change Imaging Engine'),
                'msg' => _('FOG deletes the files of this image now. The page shows the progress.')
            ]
        ];
    }
    /**
     * A job, and beside it what a person reads in another form: the names of
     * the engines, and the times in the zone and format of the reader.
     *
     * @param array $job The job, as ImageEngineJob::view() gives it.
     *
     * @return array
     */
    private static function _engineJobBody(array $job): array
    {
        return [
            'job' => $job,
            'fromName' => self::_engineName($job['from']),
            'toName' => self::_engineName($job['to']),
            'created' => self::_shownTime($job['created']),
            'updated' => self::_shownTime($job['updated'])
        ];
    }
    /**
     * A stored time in the zone and format of the reader.
     *
     * @param string $stored The time, as the database has it.
     *
     * @return string '' for none
     */
    private static function _shownTime($stored): string
    {
        return self::validDate($stored)
            ? self::formatTime($stored, self::displayFormat('datetime'))
            : '';
    }
    /**
     * Did the dialog ask to delete the data of the image? A method of its
     * own, as _postedWimIndex() is.
     *
     * @return bool false for any value that is not 1, and for a list
     */
    protected function _postedDeleteData()
    {
        return '1' === filter_input(INPUT_POST, 'deletedata');
    }
    /**
     * The name that confirms the delete. A method of its own, as
     * _postedWimIndex() is.
     *
     * @return string '' when it is missing or a list
     */
    protected function _postedConfirmName()
    {
        return (string)filter_input(INPUT_POST, 'confirmname');
    }
    /**
     * The engine that the dialog posts. A method of its own, as
     * _postedWimIndex() is.
     *
     * @return string '' when it is missing or a list, which is no engine
     */
    protected function _postedEngine()
    {
        return (string)filter_input(INPUT_POST, 'engine');
    }
    /**
     * The token of the enginepreview answer. A method of its own, as
     * _postedWimIndex() is.
     *
     * @return string '' when it is missing
     */
    protected function _postedEngineToken()
    {
        return (string)filter_input(INPUT_POST, 'token');
    }
    /**
     * The posted index, or a refusal.
     *
     * @throws \Exception code 400
     *
     * @return int
     */
    private function _requiredWimIndex()
    {
        $index = $this->_postedWimIndex();
        if ($index < 1) {
            throw new \Exception(
                _('index must be a whole number, 1 or more.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $index;
    }
    /**
     * The index an Import click posts. A method of its own so a test can
     * post one without a web server, as _postedImageID() is.
     *
     * @return int 0 when it is no whole number
     */
    protected function _postedWimIndex()
    {
        return (int)filter_input(INPUT_POST, 'index', FILTER_VALIDATE_INT);
    }
    /**
     * The name of the new image. A method of its own, as _postedWimIndex().
     *
     * @return string
     */
    protected function _postedWimName()
    {
        return (string)filter_input(INPUT_POST, 'name');
    }
    /**
     * The fileId of the Read file answer, as a click on Import or on New
     * image from this edition posts it. A method of its own, as
     * _postedWimIndex() is.
     *
     * @return string '' when it is missing, which matches no file
     */
    protected function _postedWimFileId()
    {
        return (string)filter_input(INPUT_POST, 'fileId');
    }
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
     * Sets Enabled or Replicate of the posted images. See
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
        return ['button' => self::itemSwitchButtons(self::_disableText()), 'modal' => ''];
    }
    /**
     * What Disable also does to an image, for the question before it.
     *
     * @return string
     */
    private static function _disableText()
    {
        return _('FOG refuses a deploy of a disabled image.');
    }
    /**
     * Dispatch anchor for sub=verifyimage. A GET never does the work.
     *
     * FOGPageManager::render() looks the BASE method up first, so a sub that
     * exists only as verifyimagePost() would fall through to the node's
     * default page and answer 200 (see requestpin()).
     *
     * @return void
     */
    public function verifyimage()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Verify Image Failed')
                ]
            )
        );
    }
    /**
     * The image id a Verify Image click posts.
     *
     * "imageid", not "id": the page constructor loads `id` as this page's
     * own object, as requestpinPost() explains. A method of its own so a
     * test can post an id without a web server.
     *
     * @return int
     */
    protected function _postedImageID()
    {
        return (int)filter_input(INPUT_POST, 'imageid', FILTER_VALIDATE_INT);
    }
    /**
     * Asks each enabled storage node of the image to verify it, and answers
     * with the rows so the tab can redraw.
     *
     * The route-level permission is image.edit (Authorization::SUB_OVERRIDES).
     *
     * @return void
     */
    public function verifyimagePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $id = $this->_postedImageID();
            // An image this user cannot see (site scope) is not one they can
            // ask for a verify, and the answer is the one for a missing
            // image. objectInScope() is the predicate behind
            // requireApiObjectScope(), which guards the REST route for the
            // same request. The permission alone (image.edit) is not the
            // scope.
            // The image is loaded only after the scope check, as before.
            $Image = null;
            if ($id < 1
                || !Authorization::objectInScope('image', $id)
                || !($Image = new Image($id))->isValid()
            ) {
                throw new \Exception(
                    _('No such image.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            // No files to verify (#3690).
            $reason = ImagingEngine::dataRefusal($Image, false);
            if ('' !== $reason) {
                throw new \Exception($reason, HTTPResponseCodes::HTTP_CONFLICT);
            }
            ImageIntegrity::request($id);
            // The request is the one thing an administrator does in the
            // integrity feature, so it gets its own row (#2429, ADR 0021).
            // The actor is the signed-in user, which record() fills in. The
            // permission is the one the route required.
            Audit::record(
                ImageIntegrity::requestAuditRow($id, $Image->get('name'))
            );
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $answer = [
                'msg' => _('Verification requested.'),
                'title' => _('Verify Image')
            ];
            try {
                $answer['rows'] = self::_integrityRows($id);
            } catch (\PDOException $e) {
                // The request is recorded. The tab keeps its rows, and
                // Refresh reads them again.
                self::logFault('Integrity tab: ' . $e->getMessage());
            }
            $msg = (string)json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Verify Image Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Dispatch anchor for sub=generations. A GET never does the work. See
     * verifyimage() for why the base method must exist.
     *
     * @return void
     */
    public function generations()
    {
        $this->_postOnly(_('Generations Failed'));
    }
    /**
     * Dispatch anchor for sub=restoregeneration. A GET never does the work.
     *
     * @return void
     */
    public function restoregeneration()
    {
        $this->_postOnly(_('Restore Generation Failed'));
    }
    /**
     * Dispatch anchor for sub=deletegeneration. A GET never does the work.
     *
     * @return void
     */
    public function deletegeneration()
    {
        $this->_postOnly(_('Delete Generation Failed'));
    }
    /**
     * Dispatch anchor for sub=updategeneration. A GET never does the work.
     *
     * @return void
     */
    public function updategeneration()
    {
        $this->_postOnly(_('Update Generation Failed'));
    }
    /**
     * Answers 405 for a generation sub reached by GET.
     *
     * @param string $title the failure title
     *
     * @return void
     */
    private function _postOnly($title)
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => $title
                ]
            )
        );
    }
    /**
     * The generation a restore or delete click posts.
     *
     * @return int
     */
    protected function _postedGeneration()
    {
        return (int)filter_input(INPUT_POST, 'generation', FILTER_VALIDATE_INT);
    }
    /**
     * The keys an update click posts: protected (1 or 0) and label, each
     * only when it was posted.
     *
     * @return array
     */
    protected function _postedGenerationUpdate()
    {
        $body = [];
        if (filter_has_var(INPUT_POST, 'protected')) {
            $body['protected'] = (string)filter_input(INPUT_POST, 'protected');
        }
        if (filter_has_var(INPUT_POST, 'label')) {
            $body['label'] = (string)filter_input(INPUT_POST, 'label');
        }
        return $body;
    }
    /**
     * The archived generations and restore requests of an image.
     *
     * The route-level permission is image.view (Authorization::SUB_OVERRIDES).
     * Nothing is written, so no audit row.
     *
     * @return void
     */
    public function generationsPost()
    {
        $this->_generationSub(
            _('Generations Failed'),
            function ($Image, $id) {
                $lists = ImageGenerations::listFor($id);
                // Shown to the person, so in their zone and format. The API
                // sends the stored value.
                foreach ($lists as &$rows) {
                    foreach ($rows as &$row) {
                        // The tables sort by the stored value.
                        $row['createdSort'] = $row['created'];
                        $row['created'] = self::_shownTime($row['created']);
                    }
                    unset($row);
                }
                unset($rows);
                return [HTTPResponseCodes::HTTP_SUCCESS, $lists];
            }
        );
    }
    /**
     * Asks for an archived generation to be restored as a new image.
     *
     * The route-level permission is image.create.
     *
     * @return void
     */
    public function restoregenerationPost()
    {
        $this->_generationSub(
            _('Restore Generation Failed'),
            function ($Image, $id) {
                $generation = $this->_postedGeneration();
                $body = ImageGenerations::requestRestore($Image, $generation);
                // The request gets its own row, as verifyimagePost() does.
                Audit::record(
                    ImageGenerations::restoreAuditRow(
                        $id,
                        $Image->get('name'),
                        $generation
                    )
                );
                return [HTTPResponseCodes::HTTP_ACCEPTED, $body];
            }
        );
    }
    /**
     * Asks for an archived generation to be deleted.
     *
     * The route-level permission is image.delete.
     *
     * @return void
     */
    public function deletegenerationPost()
    {
        $this->_generationSub(
            _('Delete Generation Failed'),
            function ($Image, $id) {
                $generation = $this->_postedGeneration();
                $body = ImageGenerations::requestDelete($id, $generation);
                Audit::record(
                    ImageGenerations::deleteAuditRow(
                        $id,
                        $Image->get('name'),
                        $generation
                    )
                );
                return [HTTPResponseCodes::HTTP_ACCEPTED, $body];
            }
        );
    }
    /**
     * Protects or unprotects an archived generation, or names it (S5).
     *
     * The route-level permission is image.edit. The body keys are the
     * REST ones: protected (1 or 0) and label.
     *
     * @return void
     */
    public function updategenerationPost()
    {
        $this->_generationSub(
            _('Update Generation Failed'),
            function ($Image, $id) {
                $generation = $this->_postedGeneration();
                $row = ImageGenerations::requestUpdate(
                    $id,
                    $generation,
                    $this->_postedGenerationUpdate()
                );
                Audit::record(
                    ImageGenerations::updateAuditRow(
                        $id,
                        $Image->get('name'),
                        $generation
                    )
                );
                // The title and msg are what $.notifyFromAPI reads: a bare
                // row shows a red "Bad Response". The row stays in the body.
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    array_merge(
                        $row,
                        [
                            'title' => _('Generation Updated'),
                            'msg' => sprintf(
                                _('Generation %d updated.'),
                                $generation
                            )
                        ]
                    )
                ];
            }
        );
    }
    /**
     * Dispatch anchor for sub=confirmnewestcopy. A GET never does the work.
     *
     * @return void
     */
    public function confirmnewestcopy()
    {
        $this->_postOnly(_('Confirm Branch Copy Failed'));
    }
    /**
     * Dispatch anchor for sub=useprimarycopy. A GET never does the work.
     *
     * @return void
     */
    public function useprimarycopy()
    {
        $this->_postOnly(_('Use Primary Copy Failed'));
    }
    /**
     * The group a stuck-landing click posts.
     *
     * @return int
     */
    protected function _postedGroupID()
    {
        return (int)filter_input(INPUT_POST, 'groupid', FILTER_VALIDATE_INT);
    }
    /**
     * The audit row of a stuck-landing action.
     *
     * @param string $type  The Audit type.
     * @param int    $id    The image.
     * @param string $name  The name of the image.
     * @param int    $group The group the admin saw stuck.
     *
     * @return array
     */
    private static function _newestCopyAuditRow($type, $id, $name, $group)
    {
        return [
            'type' => $type,
            'subjectType' => 'image',
            'subjectID' => (int)$id,
            'subjectLabel' => (string)$name,
            'permission' => 'image.edit',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('group %d', (int)$group)
        ];
    }
    /**
     * The admin confirms that the stuck branch copy landed (#2961).
     *
     * The route-level permission is image.edit, as the image save. The
     * flag changes only while the landing is still stuck on that group.
     *
     * @return void
     */
    public function confirmnewestcopyPost()
    {
        $this->_newestCopyAction(
            _('Confirm Branch Copy Failed'),
            [ImageSource::class, 'confirmLanding'],
            Audit::IMAGE_NEWEST_COPY_CONFIRMED,
            _('Branch Copy Confirmed'),
            _('The branch copy is the newest copy. It hands back after the primary group has it.')
        );
    }
    /**
     * The admin drops the stuck branch copy for the primary copy (#2961).
     *
     * The route-level permission is image.edit. The flag clears only while
     * the landing is still stuck on that group.
     *
     * @return void
     */
    public function useprimarycopyPost()
    {
        $this->_newestCopyAction(
            _('Use Primary Copy Failed'),
            [ImageSource::class, 'usePrimaryCopy'],
            Audit::IMAGE_NEWEST_COPY_PRIMARY_USED,
            _('Primary Copy Restored'),
            _('The primary group\'s copy is the newest copy again.')
        );
    }
    /**
     * One stuck-landing action: the ImageSource call, the audit row, the
     * answer. The call is conditional: it changes nothing, and answers 409,
     * once the landing is no longer stuck on the posted group.
     *
     * @param string   $failTitle The title of a failure.
     * @param callable $action    The ImageSource call (image, group): bool.
     * @param string   $auditType The Audit type of the success.
     * @param string   $title     The title of the success.
     * @param string   $msg       The message of the success.
     *
     * @return void
     */
    private function _newestCopyAction(
        $failTitle,
        callable $action,
        $auditType,
        $title,
        $msg
    ) {
        $this->_generationSub(
            $failTitle,
            function ($Image, $id) use ($action, $auditType, $title, $msg) {
                $group = $this->_postedGroupID();
                if (!$action($id, $group)) {
                    throw new \Exception(
                        _('The landing is not stuck any more. Nothing changed.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                Audit::record(
                    self::_newestCopyAuditRow(
                        $auditType,
                        $id,
                        $Image->get('name'),
                        $group
                    )
                );
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    ['title' => $title, 'msg' => $msg]
                ];
            }
        );
    }
    /**
     * Runs one generation sub: auth and CSRF, then the scope of the posted
     * image, then the work, and answers with its JSON.
     *
     * An image this user cannot see (site scope) is answered like a missing
     * image, as verifyimagePost() does: objectInScope() is the predicate
     * behind requireApiObjectScope(), which guards the REST routes. The
     * permission alone is not the scope. The image is loaded only after the
     * scope check.
     *
     * @param string   $failTitle the title of a refusal
     * @param callable $work      function (Image, int id): [code, body]
     *
     * @return void
     */
    private function _generationSub($failTitle, callable $work)
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $id = $this->_postedImageID();
            $Image = null;
            if ($id < 1
                || !Authorization::objectInScope('image', $id)
                || !($Image = new Image($id))->isValid()
            ) {
                throw new \Exception(
                    _('No such image.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            list($code, $body) = $work($Image, $id);
            $msg = json_encode($body);
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => $failTitle
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The card "Disks and Partitions" of the Information tab (#4031): what the
     * last capture reported. FOS does not capture a WIM image, so it has no
     * such report. An edition has the engine of its owner.
     *
     * @return void
     */
    private function _disksCard(): void
    {
        if (ImagingEngine::WIM === $this->obj->get('engine')) {
            return;
        }
        $id = (int)$this->obj->get('id');
        $disks = CaptureFacts::forImages([$id])[$id] ?? [];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Disks and Partitions');
        echo '</h4>';
        echo '<div class="card-tools float-end">';
        echo self::$FOGCollapseBox;
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body table-responsive">';
        if (!$disks) {
            echo '<span class="text-muted">';
            echo _('Not known');
            echo ' &mdash; ';
            echo _('FOG records this at the next capture, with a FOS version that sends it.');
            echo '</span>';
        } else {
            echo '<table class="table table-sm table-striped mb-0">';
            echo '<thead><tr>';
            foreach (
                [
                    _('Partition'),
                    _('Size'),
                    _('File System'),
                    _('Encryption'),
                    _('Capture'),
                    _('Can Be Resized'),
                    _('Stored Data Encrypted')
                ] as $heading
            ) {
                echo '<th>' . \Initiator::e($heading) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach (self::_byNumber($disks) as $disk) {
                self::_diskRows($disk);
            }
            echo '</tbody></table>';
            echo '<p class="form-text mb-0">';
            echo _('The computer reported this at the capture.');
            echo '</p>';
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * The heading row of one disk, and a row for each of its partitions.
     *
     * @param array $disk the disk, from CaptureFacts::forImages()
     *
     * @return void
     */
    private static function _diskRows(array $disk): void
    {
        $unknown = _('Not known');
        $size = static function (?int $bytes) use ($unknown): string {
            return null === $bytes ? $unknown : self::formatByteSize($bytes);
        };
        $flag = static function (?bool $value) use ($unknown): string {
            return null === $value ? $unknown : ($value ? _('Yes') : _('No'));
        };
        $encryption = [
            'bitlocker' => 'BitLocker',
            'luks' => 'LUKS',
            'none' => _('None'),
            'unknown' => _('Unknown')
        ];
        $method = [
            'used' => _('Used blocks'),
            'raw' => _('Raw copy'),
            'mixed' => _('Used blocks and raw copy'),
            'uuid' => _('UUID only')
        ];
        echo '<tr><th colspan="7">';
        echo \Initiator::e(sprintf(_('Disk %1$d (%2$s)'), $disk['number'], $size($disk['size'])));
        echo '</th></tr>';
        if (!$disk['partitions']) {
            echo '<tr><td colspan="7" class="text-muted">' . _('No partitions') . '</td></tr>';
        }
        foreach (self::_byNumber($disk['partitions']) as $part) {
            $reason = '' === $part['reason']
                ? ''
                : '<div class="text-muted">' . \Initiator::e($part['reason']) . '</div>';
            $fs = $part['fs'] ?? $unknown;
            echo '<tr>';
            echo '<td>' . \Initiator::e($part['number']) . '</td>';
            echo '<td>' . \Initiator::e($size($part['size'])) . '</td>';
            echo '<td>' . \Initiator::e('LVM2_member' === $fs ? 'LVM' : $fs) . '</td>';
            echo '<td>' . \Initiator::e($encryption[(string)$part['encryption']] ?? $unknown) . '</td>';
            echo '<td>' . \Initiator::e($method[(string)$part['method']] ?? $unknown) . $reason . '</td>';
            echo '<td>' . \Initiator::e($flag($part['resize'])) . '</td>';
            echo '<td>' . \Initiator::e($flag($part['encrypted'])) . '</td>';
            echo '</tr>';
        }
    }
    /**
     * Disks or partitions in the order of their numbers. The report can have
     * them in another order.
     *
     * @param array $rows the disks or the partitions
     *
     * @return array
     */
    private static function _byNumber(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            return $a['number'] <=> $b['number'];
        });
        return $rows;
    }
    /**
     * Creates the image information tab.
     *
     * @return void
     */
    public function imageInformation()
    {
        $this->_disksCard();
        // Architecture. Read-only HERE -- it is stamped from the capturing
        // host by TaskQueue::_moveUpload(), so what this tab shows is an
        // observation. The picker on the General tab is for the other case:
        // an image captured before schema step 370, which has no observation
        // and never will unless it is recaptured.
        //
        // Named rather than blank when unrecorded: a blank cell reads as x86
        // to anyone scanning, which is the assumption this whole relation
        // exists to stop.
        $imgArch = (string)$this->obj->get('arch')->get('name');
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Architecture');
        echo '</h4>';
        echo '<br/>';
        echo _('The architecture of the machine this image was captured from.');
        echo ' ';
        echo _('FOG refuses to deploy an image to a host that cannot run it.');
        echo '<div class="card-tools float-end">';
        echo self::$FOGCollapseBox;
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        if ('' === $imgArch) {
            echo '<span class="text-muted">';
            echo _('Not recorded');
            echo ' &mdash; ';
            echo _('captured before FOG tracked this. Set it on the General tab, or it will be set the next time this image is captured.');
            echo '</span>';
        } else {
            echo '<code>' . htmlentities($imgArch, ENT_QUOTES, 'utf-8') . '</code>';
        }
        echo '</div>';
        echo '</div>';
        // Sector size. The other half of "can this image go on that disk",
        // and the half FOS has been refusing on since ADR-0005 without the
        // server ever being able to show it.
        $sectorLabel = Image::sectorSizeLabel($this->obj->get('sectorsize'));
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Sector Size');
        echo '</h4>';
        echo '<br/>';
        echo _('The logical sector size of the disk this image was captured from.');
        echo ' ';
        echo _('An image cannot be deployed to a disk with a different logical sector size -- partition and filesystem geometry cannot be translated between them.');
        echo '<div class="card-tools float-end">';
        echo self::$FOGCollapseBox;
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        if ('' === $sectorLabel) {
            echo '<span class="text-muted">';
            echo _('Not recorded');
            echo ' &mdash; ';
            echo _('captured before FOG tracked this, or by a FOS build whose partition dump predates the sector-size field. It will be set the next time this image is captured.');
            echo '</span>';
        } else {
            echo '<code>' . htmlentities($sectorLabel, ENT_QUOTES, 'utf-8') . '</code>';
        }
        echo '</div>';
        echo '</div>';
        // Size on server
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('On Server Size');
        echo '</h4>';
        echo '<br/>';
        echo _('This is the amount of physical disk space');
        echo ' ';
        echo _('this image is taking on the server.');
        echo _('Please note, the data here does not indicate');
        echo ' ';
        echo _('that there is or is not an issue. It just gives you an idea');
        echo ' ';
        echo _('of how much disk space the image is using.');
        echo '<div class="card-tools float-end">';
        echo self::$FOGCollapseBox;
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body" id="image-info-srvsize">';
        echo self::formatByteSize($this->obj->get('srvsize'));
        echo '</div>';
        echo '</div>';
        // Client Size needed
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Host HDD Size');
        echo '</h4>';
        echo '<br/>';
        echo _('This is the minimum space for the host this is deploying to.');
        echo ' ';
        echo _('Please note, the data here does not indicate');
        echo ' ';
        echo _('that there is or is not an issue. It just gives you an idea');
        echo ' ';
        echo _('of how big a disk the image will need.');
        echo '<div class="card-tools float-end">';
        echo self::$FOGCollapseBox;
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        echo self::formatByteSize(
            array_sum(
                array_map('intval', explode(':', $this->obj->get('size')) ?? [0])
            )
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Submit save/update the image.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Image',
            'IMAGE_EDIT',
            _('Image updated!'),
            _('Image Update Success'),
            _('Image Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'image-scripts':
                        \FOG\Auth\CSRF::requireForStateChanging();
                        $rows = json_decode((string)filter_input(INPUT_POST, 'assignments'), true);
                        if (!is_array($rows)) {
                            throw new \RuntimeException(_('Invalid image script assignments.'));
                        }
                        \FOG\Util\ImagePostDownloadScripts::replace(
                            $this->obj,
                            $rows,
                            (string)filter_input(INPUT_POST, 'revision')
                        );
                        return;
                    case 'image-general':
                        $this->imageGeneralPost();
                        break;
                    case 'image-storagegroup':
                        $loaded = $this->obj;
                        $id = (int)$loaded->get('id');
                        StoragePools::writePlaces([$id], function () use ($loaded, $id): void {
                            StoragePools::writeGroups($id, function (array $groups) use ($loaded): void {
                                // A run after a deadlock starts from what was read.
                                $this->obj = clone $loaded;
                                $this->imageStoragegroupPost($groups);
                                if (!$this->obj->save()) {
                                    throw new ServerFault(_('Image update failed!'));
                                }
                            }, _('Image update failed!'));
                        });
                        return;
                    case 'image-host':
                        $this->imageHostPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Image update failed!'));
                }
                // Another path clears the import. The user has image.edit,
                // as the WIM File tab asks.
                if ('image-general' === $tab && ImagingEngine::WIM === $this->obj->get('engine')) {
                    $this->editPostReveal = ['wimFile' => $this->_wimPlace()];
                }
            }
        );
    }
    /**
     * The image select of the forms that make a multicast (#3730).
     *
     * It has no WIM image: ImagingEngine refuses a multicast of one. The
     * server still checks the image that a form posts.
     *
     * @param mixed $imageID The image to select. A WIM image is not selected.
     *
     * @return string
     */
    public static function multicastImageSelect($imageID): string
    {
        $offered = array_map('intval', (array)Route::getIds('image', ['engine' => ImagingEngine::PARTCLONE]));
        // buildSelectBox() keeps the selected image in the list, and reads an
        // empty filter as no filter.
        return (new ImageManager())->buildSelectBox(
            ImagingEngine::WIM === (new Image((int)$imageID))->get('engine') ? '' : $imageID,
            'image',
            'name',
            $offered ?: [0]
        );
    }
    /** Generation options keyed by the image selected in the native form. */
    public static function multicastGenerationSelect(): string
    {
        $catalog = [];
        $archives = new ImageArchiveManager();
        $offered = [];
        foreach (Route::getList('image', ['isEnabled' => 1]) as $image) {
            $id = (int)$image->id;
            if (!Authorization::objectInScope('image', $id)) {
                continue;
            }
            $choices = $archives->deploymentChoices($id);
            if ($choices) {
                $offered[$id] = $choices;
            }
        }
        $sizes = (new ImageManifestFileManager())->generationSizes(array_keys($offered));
        foreach ($offered as $id => $choices) {
            foreach ($archives->forImage($id) as $archive) {
                $generation = $archive['generation'];
                if (!array_key_exists($generation, $choices)) {
                    continue;
                }
                // The size of the files a client gets, from the manifest.
                // iaBytes is only what the archive added to the chunk store.
                // The status is the Generations tab's "Checked against".
                $size = $sizes[$id][$generation] ?? null;
                $catalog[$id]['archive:' . $generation] = ImageArchiveManager::multicastOption(
                    $generation,
                    $choices[$generation],
                    $size,
                    [
                        $archive['created'],
                        null === $size ? '' : self::formatByteSize($size),
                        $archive['label'],
                        null === $size ? '' : _('Checked against: capture manifest'),
                    ]
                );
            }
        }
        $select = self::selectForm('archiveGeneration', ['current' => _('Current')], 'current', true);
        return str_replace(
            '<select ',
            '<select data-multicast-generations="' . \Initiator::e(json_encode($catalog, JSON_THROW_ON_ERROR)) . '" ',
            $select
        );
    }

    /**
     * May the user create a named multicast session? The two checks of the
     * create post: the permission of the image multicast POST, and the
     * Multi-Cast task type sessionCreate() asserts.
     *
     * @return bool
     */
    public static function mayCreateSession(): bool
    {
        return self::mayPost('image', 'multicast')
            && Authorization::canTaskType(TaskType::MULTICAST);
    }

    /**
     * Does Tasks > Active Multicast Tasks give the user all that the old
     * Multicast Image page gave: see the sessions and cancel them? Only then
     * does that page give way to the tab.
     *
     * @return bool
     */
    public static function tasksTabReplacesPage(): bool
    {
        return Authorization::can(
            Authorization::resolvePagePermission('task', 'activemulticast', false)
        ) && self::mayPost('task', 'activemulticast');
    }

    /**
     * The empty create session dialog of the image list, the image edit page
     * and the Tasks tab. $.registerSessionCreate() fetches the form into it
     * each time it opens.
     *
     * @return string
     */
    public static function sessionCreateDialog(): string
    {
        return self::makeModal(
            'session-create-modal',
            _('Create new Session Task'),
            '<div id="session-create-holder"></div>',
            self::makeButton(
                'session-create-dismiss',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'session-create-confirm',
                _('Create'),
                'btn btn-outline-secondary float-end',
                'type="button"'
            ),
            '',
            'success'
        );
    }

    /**
     * The create session form alone, for the dialog above.
     *
     * @return void
     */
    public function sessionCreateModal()
    {
        // The permission gate asks image.task of this sub; the post also
        // asks for the task type.
        if (!Authorization::canTaskType(TaskType::MULTICAST)) {
            $this->jsonSend(HTTPResponseCodes::HTTP_FORBIDDEN, json_encode(
                [
                    'error' => _('You do not have permission to do that.'),
                    'title' => _('Session Create Fail')
                ]
            ));
        }
        echo $this->_sessionCreateForm();
    }

    /**
     * Creates the session create form.
     *
     * @return string
     */
    private function _sessionCreateForm()
    {
        $sessionname = filter_input(INPUT_POST, 'sessionname');
        $sessioncount = filter_input(INPUT_POST, 'sessioncount');
        $sessiontimeout = (int)filter_input(INPUT_POST, 'sessiontimeout');
        $shutdown = (
            isset($_POST['sessionshutdown']) ?
            ' checked' :
            ''
        );
        $image = filter_input(INPUT_POST, 'image');

        $images = self::multicastImageSelect($image);

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'sessionname',
                _('Session Name')
            ) => self::makeInput(
                'form-control sessionname-input',
                'sessionname',
                _('Session Name'),
                'text',
                'sessionname',
                $sessionname,
                true
            ),
            self::makeLabel(
                $labelClass,
                'sessioncount',
                _('Client Count')
            ) => self::makeInput(
                'form-control sessioncount-input',
                'sessioncount',
                '0',
                'number',
                'sessioncount',
                $sessioncount
            ),
            self::makeLabel(
                $labelClass,
                'sessiontimeout',
                _('Session Timeout')
                . '<br/>('
                . _('minutes')
                . ')'
            ) => self::makeInput(
                'form-control sessiontimeout-input',
                'sessiontimeout',
                '0',
                'number',
                'sessiontimeout',
                $sessiontimeout
            ),
            self::makeLabel(
                $labelClass,
                'image',
                _('Session Image')
            ) => $images,
            self::makeLabel($labelClass, 'archiveGeneration', _('Image generation'))
                => self::multicastGenerationSelect(),
            self::makeLabel(
                $labelClass,
                'shutdown',
                _('Session Shutdown')
            ) => self::makeInput(
                'form-control sessionshutdown-input',
                'sessionshutdown',
                '',
                'checkbox',
                'shutdown',
                '',
                false,
                false,
                -1,
                -1,
                $shutdown
            )
        ];
        $siteField = self::_sessionSiteField(
            (string)filter_input(INPUT_POST, 'sessionsite')
        );
        if ('' !== $siteField) {
            $fields[self::makeLabel($labelClass, 'sessionsite', _('Session Site'))]
                = $siteField;
        }
        self::$HookManager
            ->processEvent(
                'IMAGE_MULTICAST_SESSION_FIELDS',
                ['fields' => &$fields]
            );

        $rendered = self::formFields($fields);
        unset($fields);

        ob_start();
        // The Create new form.
        echo self::makeFormTag(
            '',
            'session-create-form',
            // Named in full: the form is also fetched for other pages.
            '../management/index.php?node=image&sub=multicast&tab=session-create',
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo $rendered;
        echo '</form>';
        return ob_get_clean();
    }
    /**
     * What architecture every IMAGE is, plus the deploys that cannot work.
     *
     * Three things, in the order an admin needs them: which architectures
     * this server knows about and which side of a deploy each may be picked
     * on, any host assigned an image it cannot run, and every image with the
     * architecture it was captured for.
     *
     * It does NOT inventory hosts. It used to, and that table repeated Host
     * Management's own list, which carries an Architecture column of its own
     * -- the only host rows worth showing here are the mismatches, so those
     * are the only ones it shows, and only when there are some.
     *
     * A mismatch still has to be found from this side, though. A per-image
     * tab cannot show which machines an image is pointed at, and a per-host
     * tab cannot show whether the image assigned to it is one it could run,
     * which is how an x86 image gets assigned to an ARM host and stays that
     * way until somebody deploys.
     *
     * Server-rendered rather than a DataTables endpoint: this is a report
     * read occasionally, not a grid that needs paging and sorting, and two
     * joined queries answer it outright with no per-row lookups.
     *
     * Compatibility is decided by Architecture::canRun(), never re-implemented
     * here in SQL. It is the same call Host::createImagePackage() refuses on,
     * so what this page flags and what a deploy rejects cannot drift apart.
     *
     * @return void
     */
    public function architectures()
    {
        $this->title = _('Architectures');

        // Refuse to render against a database that has not been migrated.
        //
        // Not hypothetical: this page was reachable on a live 1.6 server
        // sitting at schema version 368 while FOG_SCHEMA still said 368, so
        // the updater never offered steps 369/370. The queries below then
        // failed with 1054 Unknown column, PDODB swallowed the exception and
        // returned false, and the tables rendered one blank row each -- which
        // looks like "no data" rather than "broken", and is the worst of both.
        //
        // tableColumns() returns [] when it cannot read the table at all, and
        // its contract is that empty means "don't know", so only a populated
        // list missing the column counts as proof of an unmigrated database.
        $hostCols = DatabaseManager::tableColumns('hosts');
        $imageCols = DatabaseManager::tableColumns('images');
        if ((count($hostCols) && !in_array('hostarchid', $hostCols))
            || (count($imageCols) && !in_array('imagearchid', $imageCols))
        ) {
            echo '<div class="alert alert-warning">';
            echo '<strong>' . _('Database update required.') . '</strong> ';
            echo _('The architecture columns do not exist yet. Run the Database Schema Installer / Updater, then reload this page.');
            echo '</div>';
            return;
        }

        // Hosts are read for ONE purpose here: to find the ones assigned an
        // image they cannot run. This page does not inventory hosts -- Host
        // Management already lists every host with its architecture -- so the
        // only host rows that reach the page are the exceptions.
        //
        // INNER JOIN on `images`, because a host with no image has nothing to
        // mismatch against. The two `architectures` joins stay LEFT: an
        // unrecorded architecture on either side is ordinary on an upgraded
        // server, and canRun() treats it as compatible rather than as a fault,
        // so those rows must reach the filter to be dismissed by it.
        //
        // Both queries name only the hosts the person may see (#3414).
        $hostScope = Authorization::scopedObjectWhere('host', '`hosts`.`hostID`');
        $rows = self::$DB->query(
            "SELECT `hosts`.`hostID` AS `id`, `hosts`.`hostName` AS `host`, "
            . "`ha`.`archName` AS `hostArch`, "
            . "`images`.`imageName` AS `image`, "
            . "`ia`.`archName` AS `imageArch` "
            . "FROM `hosts` "
            . "INNER JOIN `images` "
            . "ON `hosts`.`hostImage` = `images`.`imageID` "
            . "LEFT OUTER JOIN `architectures` `ha` "
            . "ON `ha`.`archID` = `hosts`.`hostArchID` "
            . "LEFT OUTER JOIN `architectures` `ia` "
            . "ON `ia`.`archID` = `images`.`imageArchID` "
            . (null === $hostScope ? '' : "WHERE ($hostScope) ")
            . "ORDER BY `hosts`.`hostName`"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];

        $images = self::$DB->query(
            "SELECT `images`.`imageID` AS `id`, "
            . "`images`.`imageName` AS `image`, "
            . "`ia`.`archName` AS `imageArch`, "
            . "`images`.`imageSectorSize` AS `sectorsize`, "
            . "`images`.`imageDateTime` AS `captured`, "
            . "COUNT(`hosts`.`hostID`) AS `assigned` "
            . "FROM `images` "
            . "LEFT OUTER JOIN `hosts` "
            . "ON `hosts`.`hostImage` = `images`.`imageID` "
            // On the join, so an image with no visible host still shows.
            . (null === $hostScope ? '' : "AND ($hostScope) ")
            . "LEFT OUTER JOIN `architectures` `ia` "
            . "ON `ia`.`archID` = `images`.`imageArchID` "
            . "GROUP BY `images`.`imageID`, `images`.`imageName`, "
            . "`ia`.`archName`, `images`.`imageSectorSize`, "
            . "`images`.`imageDateTime` "
            . "ORDER BY `images`.`imageName`"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $images = is_array($images) ? $images : [];

        // Counted in PHP off the same rows the tables render, so the summary
        // and the detail cannot disagree.
        //
        // The per-architecture tiles count IMAGES, not hosts: this page is
        // about what the server holds and what it can be deployed to, and the
        // host side of that question is answered by Host Management's own
        // list, which carries an Architecture column.
        $byArch = [];
        $unknownImages = 0;
        foreach ($images as $img) {
            $imageArch = Architecture::normalizeName($img['imageArch'] ?? '');
            if ('' === $imageArch) {
                $unknownImages++;
                continue;
            }
            if (!isset($byArch[$imageArch])) {
                $byArch[$imageArch] = 0;
            }
            $byArch[$imageArch]++;
        }
        ksort($byArch);

        $mismatched = [];
        foreach ($rows as $row) {
            if (!Architecture::canRun($row['imageArch'] ?? '', $row['hostArch'] ?? '')) {
                $mismatched[] = $row;
            }
        }

        // --- summary ---------------------------------------------------
        echo '<div class="row">';
        foreach ($byArch as $arch => $count) {
            $this->_archStat($count, sprintf(_('%s images'), $arch), false);
        }
        $this->_archStat($unknownImages, _('architecture not recorded'), false);
        $this->_archStat(count($mismatched), _('mismatched'), count($mismatched) > 0);
        echo '</div>';

        // --- mismatches ------------------------------------------------
        // An exception list, not a host inventory: only the hosts whose
        // assigned image cannot run on them, and nothing at all when there
        // are none. The full host-by-host table this replaced repeated Host
        // Management's own list, which already carries an Architecture
        // column, so the only rows it added were these.
        //
        // Short, and a standard table like every other list (#4328).
        if (count($mismatched) > 0) {
            echo '<div class="card card-danger card-outline">';
            echo '<div class="card-header"><h4 class="card-title">';
            printf(
                _('%d host(s) are assigned an image they cannot run'),
                count($mismatched)
            );
            echo '</h4><br/>';
            echo _('FOG will refuse these deploy tasks. Assign an image built for the same architecture, or capture one.');
            echo '</div>';
            echo '<div class="card-body">';
            $list = '';
            foreach ($mismatched as $row) {
                $list .= '<tr class="table-danger">'
                    . '<td>' . htmlentities($row['host'], ENT_QUOTES, 'utf-8') . '</td>'
                    . '<td>'
                    . $this->_archCell(
                        Architecture::normalizeName($row['hostArch'] ?? ''),
                        _('Not yet seen')
                    )
                    . '</td>'
                    . '<td>' . htmlentities($row['image'], ENT_QUOTES, 'utf-8') . '</td>'
                    . '<td>'
                    . $this->_archCell(
                        Architecture::normalizeName($row['imageArch'] ?? ''),
                        _('Not recorded')
                    )
                    . '</td></tr>';
            }
            echo self::listTable(
                'imageArchMismatchTable',
                [_('Host'), _('Architecture'), _('Assigned image'), _('Image architecture')],
                $list
            );
            echo '</div></div>';
        }

        // --- the architectures themselves ------------------------------
        // Where `archIsAccess` is actually set. Same shape as
        // taskTypes.ttIsAccess, which the Task Type Edit plugin exposes on
        // each task type's own form; there is no architecture management node
        // to hang a form off, and adding one to carry three rows would be a
        // node, a menu entry, a list grid and a permission entry for a table
        // nobody adds to. It lives here instead, on the page that already
        // exists to answer "what architectures does this server know about".
        //
        // Name is not editable. It is not a label -- IpxeBootMenu matches the
        // string iPXE reports against it, and Architecture::normalizeName()
        // folds FOS's spellings onto it -- so renaming a row would silently
        // stop hosts from ever matching it again. Adding and removing rows is
        // out for the same reason: an architecture FOG cannot boot or capture
        // is not made real by a row saying so.
        $Archs = Route::getList('architecture', false, 'AND', 'name');
        echo self::makeFormTag(
            '',
            'architectures-form',
            '../management/index.php?node=image&sub=architectures',
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo _('Architectures');
        echo '</h4><br/>';
        echo _('Which side of a deploy each architecture may be picked on. An architecture set to Hosts only is not offered on an image, and one set to Images only is not offered on a host. This never affects what a host reports at boot or what a capture records -- only what a person may choose.');
        echo '</div>';
        echo '<div class="card-body table-responsive">';
        // NOT a DataTable, unlike the Images table below, and it must not
        // become one: every row here is a pair of form inputs, and DataTables
        // removes the rows it has paged away from the DOM -- so anything past
        // page one would silently stop being submitted. Three rows need no
        // paging anyway.
        echo '<table class="table table-hover"><thead><tr>';
        echo '<th>' . _('Architecture') . '</th>';
        echo '<th>' . _('Description') . '</th>';
        echo '<th>' . _('Selectable on') . '</th>';
        echo '</tr></thead><tbody>';
        $accessLabels = [
            'both' => _('Hosts and images'),
            'host' => _('Hosts only'),
            'image' => _('Images only')
        ];
        foreach ((array)$Archs as $Arch) {
            $aid = (int)$Arch->id;
            echo '<tr>';
            echo '<td><code>'
                . htmlentities((string)$Arch->name, ENT_QUOTES, 'utf-8')
                . '</code></td>';
            echo '<td><input type="text" class="form-control" name="description['
                . $aid
                . ']" value="'
                . htmlentities((string)$Arch->description, ENT_QUOTES, 'utf-8')
                . '"/></td>';
            echo '<td><select class="form-control" name="access[' . $aid . ']">';
            foreach ($accessLabels as $value => $label) {
                echo '<option value="' . $value . '"'
                    . ($value === (string)$Arch->access ? ' selected' : '')
                    . '>'
                    . htmlentities($label, ENT_QUOTES, 'utf-8')
                    . '</option>';
            }
            echo '</select></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        if (self::mayPost('image', 'architectures')) {
            echo self::makeButton(
                'architectures-send',
                _('Update'),
                'btn btn-primary float-end'
            );
        }
        echo '</div></div>';
        echo '</form>';

        // --- images ----------------------------------------------------
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo _('Images');
        echo '</h4></div>';
        // No table-responsive here: it would cut off the menus of the toolbar.
        echo '<div class="card-body">';
        echo '<table id="architectures-images" '
            . 'class="display table table-bordered table-striped">';
        echo '<thead><tr>';
        echo '<th>' . _('Image') . '</th>';
        echo '<th>' . _('Architecture') . '</th>';
        echo '<th>' . _('Sector Size') . '</th>';
        echo '<th>' . _('Captured') . '</th>';
        echo '<th>' . _('Hosts assigned') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($images as $img) {
            $arch = Architecture::normalizeName($img['imageArch'] ?? '');
            echo '<tr>';
            echo '<td><a href="../management/index.php?node=image&sub=edit&id='
                . (int)$img['id'] . '">'
                . htmlentities($img['image'], ENT_QUOTES, 'utf-8')
                . '</a></td>';
            echo '<td>' . $this->_archCell($arch, _('Not recorded')) . '</td>';
            // Sector size is not compared against anything here: the server
            // never learns a host disk's sector size, so unlike architecture
            // there is no mismatch to flag. FOS does that check at deploy.
            echo '<td>'
                . $this->_archCell(
                    Image::sectorSizeLabel($img['sectorsize'] ?? 0),
                    _('Not recorded')
                )
                . '</td>';
            echo '<td>' . htmlentities((string)$img['captured'], ENT_QUOTES, 'utf-8') . '</td>';
            echo '<td>' . (int)$img['assigned'] . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
    }
    /**
     * Saves the per-architecture flags from the Architectures page.
     *
     * Only `access` and `description` are writable. The name is the string
     * IpxeBootMenu matches an iPXE report against, so renaming a row would stop
     * hosts matching it with no error anywhere; rows cannot be added or
     * removed here for the same reason. See architectures().
     *
     * @return void
     */
    public function architecturesPost()
    {
        self::checkAuthAndCSRF();
        $access = (array)filter_input(
            INPUT_POST,
            'access',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $descriptions = (array)filter_input(
            INPUT_POST,
            'description',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $valid = ['both', 'host', 'image'];
        $saved = 0;
        $failed = 0;
        foreach ($access as $id => $value) {
            $id = (int)$id;
            // A value outside the enum is skipped rather than clamped to a
            // default: MySQL stores an unknown enum member as '' with only a
            // warning, and '' matches neither side of the pickable() query,
            // so a typo'd POST would quietly remove an architecture from both
            // pickers with nothing on screen to say why.
            // It counts as not saved, and so does a row that is gone.
            $Arch = new Architecture($id);
            if ($id < 1 || !in_array($value, $valid, true) || !$Arch->isValid()) {
                $failed++;
                continue;
            }
            $Arch->set('access', $value);
            if (array_key_exists($id, $descriptions)) {
                $Arch->set('description', trim((string)$descriptions[$id]));
            }
            $Arch->save() ? $saved++ : $failed++;
        }
        header('Content-type: application/json');
        self::jsonSend(
            $failed || $saved < 1
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_ACCEPTED,
            json_encode(
                $failed || $saved < 1
                ? [
                    'error' => $failed
                        ? sprintf(_('%d architecture(s) could not be saved.'), $failed)
                        : _('No architecture was sent, so nothing was saved.'),
                    'title' => _('Architectures')
                ]
                : [
                    'msg' => sprintf(_('%d architecture(s) updated.'), $saved),
                    'title' => _('Architectures')
                ]
            )
        );
    }
    /**
     * One summary tile on the architectures page.
     *
     * @param int    $value the number
     * @param string $label what it counts
     * @param bool   $warn  render it as a problem
     *
     * @return void
     */
    private function _archStat($value, $label, $warn)
    {
        // A card, not AdminLTE's `small-box`. small-box is built for a
        // saturated background with white text forced on top of it, so
        // `bg-light` -- the only neutral in that family -- paints a near-white
        // box that the dark theme then writes its light text onto, and the
        // number is invisible. Nothing else in FOG used small-box, so there
        // was no house tile to inherit a fix from.
        //
        // The card idiom below is the one the Images and Hosts cards on this
        // same page already use. The theme styles cards in both modes, so this
        // needs no color of its own and cannot drift from the rest of the
        // page. Only the warning tile takes a color, and it takes it from
        // card-danger, which forces its own contrast.
        echo '<div class="col-sm-6 col-md-3">';
        echo '<div class="card '
            . ($warn && $value > 0 ? 'card-danger' : 'card-primary')
            . ' card-outline">';
        echo '<div class="card-body text-center">';
        echo '<h3 class="mb-0">' . (int)$value . '</h3>';
        echo '<p class="mb-0 text-muted">'
            . htmlentities($label, ENT_QUOTES, 'utf-8')
            . '</p>';
        echo '</div></div></div>';
    }
    /**
     * An architecture table cell.
     *
     * Unknown is spelled out rather than left blank on purpose: an empty cell
     * reads as x86 to anyone scanning a list, which is the exact assumption
     * these columns exist to stop.
     *
     * @param string $arch    the normalized architecture, '' when unknown
     * @param string $unknown what to say when it is unknown
     *
     * @return string
     */
    private function _archCell($arch, $unknown)
    {
        if ('' === $arch) {
            return '<span class="text-muted">'
                . htmlentities($unknown, ENT_QUOTES, 'utf-8')
                . '</span>';
        }

        return '<code>' . htmlentities($arch, ENT_QUOTES, 'utf-8') . '</code>';
    }
    /**
     * Presents the form to created named multicast
     * sessions.
     *
     * @return void
     */
    public function multicast()
    {
        // 302, not 308: it depends on the user's permissions.
        if (self::tasksTabReplacesPage()) {
            self::redirect('?node=task&sub=activemulticast', 302);
            return;
        }
        $this->title = _('Multicast');

        // This is for the actual current tasks.
        $this->headerData = [
            _('Session Name'),
            _('Image Name'),
            _('Client Count'),
            _('Progress')
        ];
        $this->attributes = [
            [],
            [],
            [],
            []
        ];
        if (SiteScope::sitesInUse()) {
            $this->headerData[] = _('Site');
            $this->attributes[] = [];
        }

        echo '<!-- Create New Multicast Session -->';
        echo '<div id="multicastsessions">';

        // The Current running tasks.
        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'session-cancel'
            )
            . '" ';

        $buttons = '';
        // sessionCreate() needs the Multi-Cast task type.
        if (Authorization::canTaskType(TaskType::MULTICAST)) {
            $buttons .= self::makeButton(
                'session-create',
                _('Create'),
                'btn btn-primary float-end'
            );
        }

        $buttons .= self::makeButton(
            'session-cancel',
            _('Cancel Selected'),
            'btn btn-danger float-start',
            $props
        );
        // One self-relabeling toggle, not a pause/resume pair -- pausing the
        // auto-refresh destroys nothing so it never belonged on the left with
        // Cancel Selected, and only ever one of the two was pressable. Create
        // holds primary as the rightmost of this cluster, so the toggle is
        // secondary; bare float-end siblings in this block footer land
        // first-emitted-rightmost, hence Create is emitted before it.
        $buttons .= self::makeReloadToggle(
            'session-reload-toggle',
            'btn btn-secondary float-end'
        );

        $modalBtns = self::makeButton(
            'cancelModalBtn',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $modalBtns .= self::makeButton(
            'confirmModalBtn',
            _('Confirm'),
            'btn btn-outline-secondary float-end'
        );

        $modalCreateBtns = self::makeButton(
            'createCancelModalBtn',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $modalCreateBtns .= self::makeButton(
            'createConfirmModalBtn',
            _('Create'),
            'btn btn-outline-secondary float-end',
            ' method="post" action="'
            . self::makeTabUpdateURL(
                'session-create'
            )
            . '" '
        );

        $buttons .= self::makeModal(
            'cancelModal',
            _('Cancel Selected Tasks'),
            _('Cancel the selected tasks.'),
            $modalBtns,
            '',
            'danger'
        );
        $buttons .= self::makeModal(
            'createModal',
            _('Create new Session Task'),
            $this->_sessionCreateForm(),
            $modalCreateBtns,
            '',
            'success'
        );

        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Multicast Sessions');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'multicast-sessions-table', $buttons);
        echo '</div>';
        echo '</div>';

        echo '</div>';
    }
    /**
     * Create new session.
     *
     * @return MulticastSession
     */
    public function sessionCreate()
    {
        $sessionname = trim(
            (string)filter_input(INPUT_POST, 'sessionname')
        );
        $image = (int)trim(
            (string)filter_input(INPUT_POST, 'image')
        );
        // The form asks for minutes. maxwait is seconds to every reader:
        // udp-sender --max-wait and isJoinable()'s join window. Stored raw,
        // a 10-minute session closed its join after 10 seconds. Forum
        // topic 18323.
        $sessiontimeout = 60 * (int)trim(
            (string)filter_input(INPUT_POST, 'sessiontimeout')
        );
        $sessioncount = (int)trim(
            (string)filter_input(INPUT_POST, 'sessioncount')
        );
        $sessionshutdown = (int)isset($_POST['sessionshutdown']);
        // A session is a multicast deploy, so it needs that task type.
        Authorization::assertTaskType(TaskType::MULTICAST, 'image', $image);
        if (!$image) {
            throw new \Exception(_('Please choose an image'));
        }
        // The id comes from the browser: checked like the image page.
        Authorization::requirePageObjectScope('image', $image);
        $Image = new Image($image);
        if (!$Image->isValid()) {
            throw new \Exception(
                _('Please select a valid image')
            );
        }
        // As the host and group forms do, for Current and for an archive.
        if (!$Image->get('isEnabled')) {
            throw new \FOG\Exception\DeployRefused(_('Image is not enabled'));
        }
        $generation = HostManagement::archiveGenerationFor(self::requestParam('archiveGeneration', 'current'), false, true);
        // For Current and for an archived generation: the user must be able to
        // see the image the session sends.
        Authorization::requirePageObjectScope('image', $image);
        if (null === $generation) {
            ImagingEngine::assertAllowed($Image, true);
        }
        if ((new MulticastSessionManager())->exists($sessionname)) {
            throw new \Exception(_('Session with that name already exists!'));
        }
        if ($sessioncount < 1) {
            $sessioncount = Route::getCount('host');
        }
        if (!$sessiontimeout) {
            $sessiontimeout = self::getSetting('FOG_UDPCAST_MAXWAIT') * 60;
        }
        MulticastSession::assertCapacity();
        $StorageGroup = $Image->getStorageGroup();
        $StorageNode = $StorageGroup->getMasterStorageNode();
        if (null !== $generation) {
            // No host here, so no site node: the master, else the holder.
            $holder = MulticastSession::archiveHolderTarget(
                $Image,
                $StorageNode,
                (new ImageArchiveManager())->deploymentNodeIDs($image, $generation)
            );
            if ($holder) {
                list($StorageGroup, $StorageNode) = $holder;
            }
        } else {
            // Under Require Verified the sender would refuse it on each pass
            // (#4643). The policy does not cover an archived generation.
            DeployPolicy::assertSessionVerified($Image, $StorageNode);
        }
        $session = (new MulticastSession())
            ->set('name', $sessionname)
            ->set('port', MulticastSession::allocatePort())
            ->set('image', $Image->get('id'))
            // QUEUED, and never NULL or 0. Same reason as
            // Group::createImagePackage()'s session: the daemon selects on
            // `stateID IN getQueuedStates()`, and the NULL schema step 386
            // introduced matches no IN list, so nothing ever started the
            // sender. Forum topic 18238.
            ->set('stateID', self::getQueuedState())
            ->set('sessclients', $sessioncount)
            ->set('isDD', $Image->get('imageTypeID'))
            ->set('starttime', self::storageNow())
            ->set('interface', $StorageNode->get('interface'))
            ->set('logpath', $Image->get('path'))
            ->set('storagegroupID', $StorageGroup->get('id'))
            ->set('clients', -2)
            ->set('maxwait', $sessiontimeout)
            ->set('shutdown', $sessionshutdown)
            ->set(
                'siteID',
                self::_sessionSite((string)filter_input(INPUT_POST, 'sessionsite'))
            );
        if (null !== $generation) {
            $session->set('nodeID', $StorageNode->get('id'))->set('archiveGeneration', $generation);
        }
        return $session;
    }
    /**
     * The site control of the create form (#3535), '' when there is none. A
     * user limited to one site sees it as text, a user limited to several
     * picks one of them, and any other user may also pick all sites.
     *
     * @param string $selected The value posted back.
     *
     * @return string
     */
    private static function _sessionSiteField(string $selected): string
    {
        if (!SiteScope::sitesInUse()) {
            return '';
        }
        $names = MulticastSession::siteNames();
        $mine = MulticastSession::limitedSites();
        if (null !== $mine) {
            $names = array_intersect_key($names, array_flip($mine));
            if (count($names) < 2) {
                return $names
                    ? '<p class="form-control-plaintext" id="sessionsite">'
                        . \Initiator::e((string)reset($names)) . '</p>'
                    : '';
            }
        }
        $options = sprintf(
            '<option value="">%s</option>',
            \Initiator::e(
                null === $mine ? _('All sites') : _('Please select a site')
            )
        );
        foreach ($names as $id => $name) {
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                $id,
                (string)$id === $selected ? ' selected' : '',
                \Initiator::e($name)
            );
        }
        return sprintf(
            '<select class="form-control sessionsite-input" id="sessionsite" '
            . 'name="sessionsite"%s>%s</select>',
            null === $mine ? '' : ' required',
            $options
        );
    }
    /**
     * The site of the session the form creates (#3535). Null is all sites.
     *
     * @param string $posted The posted site.
     *
     * @throws \Exception When the user may not name that site.
     *
     * @return int|null
     */
    private static function _sessionSite(string $posted): ?int
    {
        if (!SiteScope::sitesInUse()) {
            return null;
        }
        $mine = MulticastSession::writerSites();
        $site = ctype_digit($posted) ? (int)$posted : 0;
        if (null === $mine) {
            if ('' === $posted || $site === SiteScope::catchAllID()) {
                return null;
            }
            if (isset(MulticastSession::siteNames()[$site])) {
                return $site;
            }
        } else {
            // One site needs no choice: the form shows it as text. A user
            // with no site, or several, is refused when none is posted.
            if ('' === $posted || !$mine) {
                return MulticastSession::unnamedSite();
            }
            if (in_array($site, $mine, true)) {
                return $site;
            }
        }
        throw new \Exception(_('Please select a valid site'));
    }
    /**
     * Cancels the selected/passed sessions.
     *
     * @return void
     */
    public function sessionCancel()
    {
        // A public page method: sub=sessionCancel dispatches straight to it,
        // and FOGPageManager checks CSRF only for *Post, *Ajax and delete.
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'IMAGE_MULTICAST_TASK_CANCEL'
        );
        try {
            self::requireCancelConfirm();
        } catch (\Exception $e) {
            self::sendFail($e, _('Session Cancel Fail'));
        }
        $tasks = filter_input_array(
            INPUT_POST,
            [
                'tasks' => [
                    'flags' => FILTER_REQUIRE_ARRAY
                ]
            ]
        );
        $tasks = $tasks['tasks'];
        // Every session first: one out of scope refuses the request.
        Authorization::requirePageObjectScopeMass(
            'host',
            Route::rowHostIDs('multicastsession', (array)$tasks)
        );
        if (!(new MulticastSessionManager())->cancel($tasks)) {
            self::sendFail(
                new \Exception(_('The cancel did not finish. Try again.')),
                _('Session Cancel Fail')
            );
        }
    }
    /**
     * Submit the mutlicast form.
     *
     * @return void
     */
    public function multicastPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'IMAGE_MULTICAST_SESSION_POST'
        );
        global $tab;

        $serverFault = false;
        $titleFail = _('Multicast Session Fail');
        try {
            switch ($tab) {
                default:
                    throw new \Exception(_('The request names no action.'));
                case 'session-create':
                    $msgSuccess = _('Session created!');
                    $titleSuccess = _('Session Create Success');
                    $titleFail = _('Session Create Fail');

                    // sessionCreate() picks the port, so the pick and the save
                    // run under the one port lock.
                    MulticastSession::withPortLock(
                        function () use (&$serverFault) {
                            $MulticastSession = $this->sessionCreate();
                            $generation = $MulticastSession->archiveGeneration();
                            if (null !== $generation) {
                                $node = $MulticastSession->siteNode();
                                if (null === $node) {
                                    throw new \FOG\Exception\DeployRefused(_('The multicast sender is unavailable'));
                                }
                                $serverFault = true;
                                try {
                                    $MulticastSession->saveArchived($node, $generation);
                                } catch (\FOG\Exception\DeployRefused $refused) {
                                    $serverFault = false;
                                    throw $refused;
                                }
                            } elseif (!$MulticastSession->save()) {
                                $serverFault = true;
                                throw new \Exception(_('Failed to create Session'));
                            }
                        }
                    );

                    // The port was already chosen by
                    // MulticastSession::allocatePort() above. This used to
                    // then overwrite FOG_UDPCAST_STARTINGPORT with a fresh
                    // random port -- a second, independent copy of a rotation
                    // that allocatePort() was doing as well, clobbering an
                    // admin-editable setting from two places at once. The
                    // allocator now picks the lowest free port in a bounded
                    // window and the setting is left alone as the base of it.
                    break;
                case 'session-cancel':
                    $this->sessionCancel();
                    $msgSuccess = _('Sessions canceled!');
                    $titleSuccess = _('Session Cancel Success');
                    $titleFail = _('Session Cancel Fail');
            }
            $msg = json_encode(
                [
                    'msg' => $msgSuccess,
                    'title' => $titleSuccess
                ]
            );
            $code = 201;
            $hook = 'IMAGE_MULTICAST_SESSION_SUCCESS';
        } catch (\Exception $e) {
            // Before the status: a server fault sets $serverFault here.
            $error = self::taskFailureText($e, $serverFault);
            $code = ($serverFault ? 500 : 400);
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                $code = MulticastSession::busyStatus();
            }
            $hook = 'IMAGE_MULTICAST_SESSION_FAIL';
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => $titleFail
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Presents the storage groups list table.
     *
     * @return void
     */
    public function getStoragegroupsList()
    {
        $associated = count($this->obj->ownStorageGroups());
        $primary = $associated ? (int)$this->obj->getPrimaryStorageGroup()->get('id') : 0;
        $join = [
            'LEFT OUTER JOIN `imageGroupAssoc` ON '
            . "`nfsGroups`.`ngID` = `imageGroupAssoc`.`igaStorageGroupID` "
            . "AND `imageGroupAssoc`.`igaImageID` = '" . $this->obj->get('id') . "'"
        ];
        $columns[] = [
            'db' => 'igaStoragegroupID',
            'dt' => 'origID'
        ];
        $columns[] = [
            'db' => 'igaPrimary',
            'dt' => 'primary',
            // The stored flag is not the answer: with no flag, the lowest
            // associated group is the primary one.
            'nosearch' => true,
            'nogroup' => true,
            'formatter' => static function ($flag, $row) use ($primary) {
                return $primary > 0 && (int)$row['ngID'] === $primary;
            }
        ];
        // Read only: the group that holds the newest copy (#2961).
        $columns[] = [
            'db' => 'igaNewest',
            'dt' => 'newest'
        ];
        $columns[] = [
            'db' => 'imageAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        return $this->obj->getItemsList(
            'storagegroup',
            'imageassociation',
            $join,
            '',
            $columns,
            '',
            '',
            '',
            '',
            ['recordsAssociated' => $associated]
        );
    }
    /**
     * Image -> host list
     *
     * @return void
     */
    public function getHostsList()
    {
        return $this->assocItemsList(
            'host',
            'image',
            'images',
            '`images`.`imageID`',
            '`hosts`.`hostImage`',
            '`hosts`.`hostImage`',
            [
                [
                    'db' => 'imageAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * The Site column of a session grid, for this page and the Tasks tab. A
     * user limited to sites reads the name of their own sites only.
     *
     * @return array
     */
    public static function sessionSiteColumn(): array
    {
        $names = MulticastSession::siteNames();
        $mine = MulticastSession::limitedSites();
        if (null !== $mine) {
            $names = array_intersect_key($names, array_flip($mine));
        }
        return [
            'db' => 'msSiteID',
            'dt' => 'sitename',
            // Every site with no name here reads as blank.
            'order' => 'CASE WHEN COALESCE(`msSiteID`, 0) = 0 THEN -1 WHEN `msSiteID` IN ('
                . implode(',', array_map('intval', array_keys($names)) ?: [0])
                . ') THEN `msSiteID` ELSE 0 END',
            'formatter' => function ($siteID) use ($names) {
                return $siteID ? ($names[(int)$siteID] ?? '') : _('All sites');
            }
        ];
    }
    /**
     * Get the current active tasks.
     *
     * @return void
     */
    public function getSessionsList()
    {
        header('Content-type: application/json');

        $join = [
            'INNER JOIN `images` ON '
            . '`multicastSessions`.`msImage` = `images`.`imageID`'
        ];
        // The page is for every image, so the list is too (#3527).
        $where = '`multicastSessions`.`msState` IN ('
            . implode(',', array_map('intval', MulticastSession::activeStates()))
            . ')';
        $imageScope = Authorization::scopedObjectWhere('image', '`images`.`imageID`');
        if ($imageScope) {
            $where .= " AND ($imageScope)";
        }
        // The rule of sessionCancel(), for a user who may not see every host.
        $sessionScope = MulticastSession::scopeWhere(false);
        if (null !== $sessionScope) {
            $where .= " AND $sessionScope";
        }

        // The multicast sessions datatable renders the image link from
        // row.imageid / row.imagename, which come from the joined images
        // table -- surface them as extra columns (the primary manager only
        // exposes the numeric msImage id).
        $columns = [
            [
                'db' => 'imageID',
                'dt' => 'imageid'
            ],
            [
                'db' => 'imageName',
                'dt' => 'imagename'
            ]
        ];
        if (SiteScope::sitesInUse()) {
            $columns[] = self::sessionSiteColumn();
        }

        return $this->obj->getItemsList(
            'multicastsession',
            '',
            $join,
            $where,
            $columns,
            '',
            '',
            // sprintf() reads this one, so a % of a plugin's scope is doubled.
            "SELECT COUNT(`%s`) FROM `%s` {$join[0]} WHERE "
                . str_replace('%', '%%', $where)
        );
    }
    /**
     * The Newest Copy card of the Storage Groups tab: its badge, and the two
     * actions of a stuck landing.
     *
     * @return void
     */
    public function getImagePrimaryStoragegroups()
    {
        header('Content-type: application/json');
        // A read-only badge: the group that holds the newest copy, when it
        // is not the primary group (#2961). The browser escapes it.
        $newest = $this->_newestGroupName();
        // A landing that never confirmed (#2961) adds the marker, and the
        // two actions the page then offers. The texts are built here, so the
        // script carries no English. The browser escapes them.
        $stuck = '' === $newest
            ? null
            : ImageSource::stuckLanding((int)$this->obj->get('id'));
        $answer = [
            'newest' => '' === $newest
                ? ''
                : sprintf(
                    null === $stuck
                        ? _('Newest copy: %s')
                        : _('Newest copy: %s (landing not confirmed)'),
                    $newest
                )
        ];
        // The two actions need image.edit, as the sub that does them does.
        // A viewer gets the marker and nothing to click.
        if (null !== $stuck && Authorization::can('image.edit')) {
            $answer['stuck'] = [
                'group' => $stuck['group'],
                'confirmText' => sprintf(
                    _('The copy in %1$s becomes the newest copy. The primary group\'s copy will be replaced by it, then %1$s hands back.'),
                    $newest
                ),
                'primaryText' => sprintf(
                    _('The primary group\'s copy becomes the newest copy again. The copy in %s will be replaced by it.'),
                    $newest
                )
            ];
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($answer));
    }
    /**
     * How many images the Overview's list shows for one search.
     *
     * @var int
     */
    const OVERVIEW_IMAGE_ROWS = 200;
    /**
     * Images -> Overview (#2399): the images on the left, one image's
     * summary on the right. The shape of Groups -> Overview (#2379).
     *
     * The page needs image.view, as List All Images does:
     * Authorization::_subToAction() maps a GET of 'overview',
     * 'overviewPane' and every 'get*' sub to view. With ?id=N the page opens
     * with image N selected. Images are not site-scoped; the host counts are.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Images Overview');
        $selected = isset($this->obj) && $this->obj->isValid()
            ? (int)$this->obj->get('id')
            : 0;
        // The shell is shared with the other Overview pages; the selected
        // image's summary is fetched from overviewPane().
        echo self::renderOverviewShell(
            [
                'slug' => 'images',
                'node' => 'image',
                'listSub' => 'getOverviewImages',
                'itemsKey' => 'images',
                'badgeKey' => 'hosts',
                'selected' => $selected,
                'listTitle' => _('Images'),
                'searchLabel' => _('Search images'),
                'emptyText' => _('Select an image to see its summary.'),
                'i18n' => [
                    'noItems' => _('No image matches.'),
                    'more' => _('Showing the first %d images. Search to narrow the list.'),
                    'loadFail' => _('Unable to load this image.')
                ]
            ]
        );
        // Once, here, not in the pane: the pane is replaced on every
        // selection. The list the Hosts Assigned count opens.
        echo self::overviewListModal(['host']);
    }
    /**
     * One image's summary, as an HTML fragment for the Overview page.
     *
     * The markup ships with empty placeholders. fog.image.overview.js fills
     * it from getOverview() every 10 seconds.
     *
     * @return void
     */
    public function overviewPane()
    {
        if (!isset($this->obj) || !$this->obj->isValid()) {
            return;
        }
        $imageID = (int)$this->obj->get('id');
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'noNodes' => _('No storage group is assigned to this image.'),
            'noActivity' => sprintf(
                _('No imaging run in the last %d days.'),
                self::OVERVIEW_CHART_DAYS
            ),
            'noRun' => _('None in the last year'),
            'master' => _('Master node'),
            'replica' => _('Replica node'),
            'enabled' => _('Enabled'),
            'disabled' => _('Disabled'),
            'enabledOn' => _('This image is enabled.'),
            'enabledOff' => _('This image is disabled. FOG refuses a deploy of it and starts no new copy.'),
            'replicateOn' => _('Replicated to the other nodes of the group.'),
            'replicateOff' => _('Not replicated: Replicate is off for this image.'),
            'primary' => _('Primary')
        ];
        echo '<h3 class="h5 mb-3">';
        echo '<a href="?node=image&sub=edit&id=' . $imageID . '">'
            . \Initiator::e((string)$this->obj->get('name')) . '</a>';
        echo '</h3>';
        echo '<div id="image-overview-card" data-image-id="' . $imageID
            . '" data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '">';
        // 1. Stat tiles. Initial value is a dash; the script fills them in.
        echo self::renderStatTiles(
            [
                [
                    'id' => 'image-overview-tile-hosts',
                    'value' => '—',
                    'label' => _('Hosts Assigned')
                ],
                [
                    'id' => 'image-overview-tile-capture',
                    'value' => '—',
                    'label' => _('Last Capture')
                ],
                [
                    'id' => 'image-overview-tile-deploy',
                    'value' => '—',
                    'label' => _('Last Deploy')
                ]
            ],
            4
        );
        // 2. Deploys over time, one bar per day stacked by job kind.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . sprintf(
                _('Imaging Runs, Last %d Days'),
                self::OVERVIEW_CHART_DAYS
            )
            . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="image-overview-chart" class="d-flex align-items-end" '
            . 'style="height:120px;"></div>';
        echo '<p class="small mb-0 mt-2" id="image-overview-legend"></p>';
        echo '</div>';
        echo '</div>';
        // 3. Size and replication, per storage node.
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Storage') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="mb-0" id="image-overview-enabled"></p>';
        echo '<p class="mb-2" id="image-overview-replicate"></p>';
        echo '<table id="image-overview-nodes" '
            . 'class="table table-sm table-striped mb-0">';
        echo '<thead><tr>';
        foreach (
            [
                _('Storage Group'),
                _('Storage Node'),
                _('Role'),
                _('Status'),
                _('Size'),
                _('Integrity')
            ] as $heading
        ) {
            echo '<th>' . \Initiator::e($heading) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '<p class="form-text mb-0">'
            . _('FOG stores one size per image, measured on the master node. It does not record what each node holds.')
            . '</p>';
        echo '</div>';
        // The same request as the Verify Image button of the Integrity tab:
        // every node of the image checks it again. fog.image.overview.js
        // binds the click; the Content Security Policy refuses an inline
        // handler.
        if (Authorization::can('image.edit')) {
            echo '<div class="card-footer">';
            echo self::makeButton(
                'image-overview-verify',
                _('Verify Image'),
                'btn btn-primary float-end',
                'type="button"'
            );
            if (self::mayPost('image', 'itemswitch')) {
                $current = ['isEnabled' => (int)$this->obj->get('isEnabled')];
                // Image::save() refuses Replicate for an image that uses the WIM
                // file of another image: it has no files of its own.
                if (!WimEdition::isEdition($this->obj)) {
                    $current['toReplicate'] = (int)$this->obj->get('toReplicate');
                }
                echo self::itemSwitchButtons(self::_disableText(), $current);
            }
            echo '</div>';
        }
        echo '</div>';
        echo '<p class="form-text">' . _('Refreshes every 10 seconds.') . '</p>';
        echo '</div>';
    }
    /**
     * The image list for the Overview page, as JSON.
     *
     * @return void
     */
    public function getOverviewImages()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                self::overviewImages(
                    trim((string)self::requestParam('search', '')),
                    Authorization::scopedObjectWhere('host', '`hosts`.`hostID`'),
                    Authorization::scopedObjectWhere('image', '`images`.`imageID`')
                )
            )
        );
    }
    /**
     * The images, filtered by name.
     *
     * One query: the host count is a correlated COUNT, not an Image object per row, and
     * it counts only the hosts the user's sites reach.
     *
     * @param string      $search     Text the name must contain; '' for all.
     * @param string|null $hostWhere  The host scope fragment, or null for none.
     * @param string|null $imageWhere The image scope fragment, or null for
     *                                none. Core does not scope images; a
     *                                plugin may, as it does for the list.
     *
     * @return array ['images' => [id, name, hosts], 'more' => bool]
     */
    public static function overviewImages($search, $hostWhere = null, $imageWhere = null)
    {
        $sql = 'SELECT `images`.`imageID` AS `id`, `images`.`imageName` AS `name`, '
            . '(SELECT COUNT(*) FROM `hosts` '
            . 'WHERE `hosts`.`hostImage` = `images`.`imageID`'
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')')
            . ') AS `hosts` '
            . 'FROM `images` WHERE 1=1';
        if (null !== $imageWhere) {
            $sql .= ' AND (' . $imageWhere . ')';
        }
        $binds = [];
        if ('' !== $search) {
            // A literal match: % and _ in the search are not wildcards.
            $sql .= " AND `images`.`imageName` LIKE :search ESCAPE '!'";
            $binds[':search'] = '%'
                . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)
                . '%';
        }
        $sql .= ' ORDER BY `images`.`imageName` ASC LIMIT '
            . (self::OVERVIEW_IMAGE_ROWS + 1);
        $rows = self::$DB->query($sql, [], $binds)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach (array_slice($rows, 0, self::OVERVIEW_IMAGE_ROWS) as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'hosts' => (int)$row['hosts']
            ];
        }
        return [
            'images' => $out,
            'more' => count($rows) > self::OVERVIEW_IMAGE_ROWS
        ];
    }
    /**
     * How many hosts have this image assigned (hosts.hostImage).
     *
     * Pending hosts count: the image's Hosts tab lists them too.
     *
     * @param int         $imageID   The image.
     * @param string|null $hostWhere The host scope fragment, or null for none.
     *
     * @return int
     */
    public static function overviewAssigned($imageID, $hostWhere = null)
    {
        return (int)self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `hosts` WHERE `hosts`.`hostImage` = :image'
            . (null === $hostWhere ? '' : ' AND (' . $hostWhere . ')'),
            [],
            [':image' => (int)$imageID]
        )->fetch()->get('n');
    }
    /**
     * The hosts the Hosts Assigned tile counts, as JSON.
     *
     * The get prefix maps to image.view. The names are host names, so the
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
     * The hosts overviewAssigned() counts, by name: every host with this
     * image assigned, pending ones included. No LIMIT.
     *
     * @param int         $imageID The image. A non-positive id has no hosts.
     * @param string|null $where   The host scope fragment, or null for none.
     *
     * @return array[] id, name
     */
    public static function overviewAssignedHosts($imageID, $where = null)
    {
        if ((int)$imageID < 1) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `hostID` AS `id`, `hostName` AS `name` FROM `hosts` '
            . 'WHERE `hosts`.`hostImage` = :image'
            . (null === $where ? '' : ' AND (' . $where . ')')
            . ' ORDER BY `hostName` ASC',
            [],
            [':image' => (int)$imageID]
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
     * The image's storage groups and their nodes.
     *
     * Named columns only: `nfsGroupMembers` carries the node's credentials
     * in the same row (StorageStats says the same).
     *
     * @param int $imageID The image.
     *
     * @return array List of [id, name, primary, nodes => [id, name, master,
     *               enabled]]. A group with no node has an empty list.
     */
    public static function overviewNodes($imageID)
    {
        $rows = self::$DB->query(
            'SELECT `nfsGroups`.`ngID` AS `gid`, `nfsGroups`.`ngName` AS `gname`, '
            . '`imageGroupAssoc`.`igaPrimary` AS `isprimary`, '
            . '`nfsGroupMembers`.`ngmID` AS `nid`, '
            . '`nfsGroupMembers`.`ngmMemberName` AS `nname`, '
            . '`nfsGroupMembers`.`ngmIsMasterNode` AS `master`, '
            . '`nfsGroupMembers`.`ngmIsEnabled` AS `enabled` '
            . 'FROM `imageGroupAssoc` '
            . 'JOIN `nfsGroups` ON `nfsGroups`.`ngID` = '
            . '`imageGroupAssoc`.`igaStorageGroupID` '
            . 'LEFT OUTER JOIN `nfsGroupMembers` ON '
            . '`nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID` '
            . 'WHERE `imageGroupAssoc`.`igaImageID` = :image '
            . 'ORDER BY `imageGroupAssoc`.`igaPrimary` DESC, '
            . '`nfsGroups`.`ngName` ASC, `nfsGroupMembers`.`ngmIsMasterNode` DESC, '
            . '`nfsGroupMembers`.`ngmMemberName` ASC',
            [],
            [':image' => (int)$imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $groups = [];
        foreach ($rows as $row) {
            $gid = (int)$row['gid'];
            if (!isset($groups[$gid])) {
                $groups[$gid] = [
                    'id' => $gid,
                    'name' => (string)$row['gname'],
                    'primary' => 1 === (int)$row['isprimary'],
                    'nodes' => []
                ];
            }
            // The LEFT JOIN gives a group with no node one row of NULLs.
            if (null !== $row['nid']) {
                $groups[$gid]['nodes'][] = [
                    'id' => (int)$row['nid'],
                    'name' => (string)$row['nname'],
                    'master' => '1' === (string)$row['master'],
                    'enabled' => '1' === (string)$row['enabled']
                ];
            }
        }
        return array_values($groups);
    }
    /**
     * One image's imaging runs: the chart and the last capture and deploy.
     *
     * Read off the imaging log through ImagingStats, the dashboard chart's
     * query narrowed to the image (the name each run recorded). The last
     * runs look back a year, the widest window ImagingStats reads.
     *
     * A scoped user sees only the runs of hosts their sites reach. A run
     * whose host was deleted (or never registered) has no site, so it is
     * hidden from them too.
     *
     * @param string      $imageName The image's name.
     * @param int         $imageID   The image's id. A run is the image's by
     *                               the id it recorded, so a rename keeps its
     *                               runs (#2402). Required.
     * @param string|null $hostWhere Authorization::scopedObjectWhere('host',
     *                               '`taskLog`.`logHostID`'); null is none.
     *
     * @return array ['kinds' => [key, label, total, data], 'last' =>
     *               [capture, deploy]] where data is [[date, count], ...].
     */
    public static function overviewActivity(
        $imageName,
        $imageID,
        $hostWhere = null
    ) {
        // The chart is the shared one; the last runs look back a year.
        $kinds = self::overviewImagingKinds($hostWhere, $imageName, $imageID);
        // The viewer's days, as DashboardPage::get30day() takes them.
        $end = self::toDisplay('now')->setTime(23, 59, 59);
        $last = ImagingStats::lastRunsOfImage(
            $imageName,
            $imageID,
            self::toDisplay('now')->setTime(0, 0, 0)->modify(
                '-' . (ImagingStats::MAX_DAYS - 1) . ' days'
            ),
            $end,
            $hostWhere
        );
        foreach ($last as $kind => $when) {
            $last[$kind] = null === $when
                ? ''
                : self::formatTime($when, self::displayFormat('datetime-short'));
        }
        return ['kinds' => $kinds, 'last' => $last];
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
        $imageID = (int)$this->obj->get('id');
        // The integrity badge of each node (#2429), from the same derived
        // state as the Integrity tab. A node with no row is Not Verified.
        $groups = self::overviewNodes($imageID);
        $integrity = [];
        foreach (ImageIntegrity::rows($imageID) as $row) {
            $integrity[$row['nodeID']] = [
                'state' => $row['state'],
                'label' => $row['label'],
                'color' => ImageIntegrity::STATES[$row['state']]
            ];
        }
        foreach ($groups as &$group) {
            foreach ($group['nodes'] as &$node) {
                $node['integrity'] = $integrity[$node['id']] ?? [
                    'state' => ImageIntegrity::NOT_VERIFIED,
                    'label' => ImageIntegrity::label(ImageIntegrity::NOT_VERIFIED),
                    'color' => ImageIntegrity::STATES[ImageIntegrity::NOT_VERIFIED]
                ];
                unset($node);
            }
            unset($group);
        }
        // Only the hosts the user's sites reach: the host count and the runs.
        $activity = self::overviewActivity(
            (string)$this->obj->get('name'),
            $imageID,
            Authorization::scopedObjectWhere('host', '`taskLog`.`logHostID`')
        );
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'hosts' => self::overviewAssigned(
                        $imageID,
                        Authorization::scopedObjectWhere('host', '`hosts`.`hostID`')
                    ),
                    'lastCapture' => $activity['last']['capture'],
                    'lastDeploy' => $activity['last']['deploy'],
                    'kinds' => $activity['kinds'],
                    'enabled' => (bool)$this->obj->get('isEnabled'),
                    'replicate' => (bool)$this->obj->get('toReplicate'),
                    'size' => self::formatByteSize($this->obj->get('srvsize')),
                    'groups' => $groups
                ]
            )
        );
    }
}
