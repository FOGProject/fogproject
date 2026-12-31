<?php
/**
 * Quick Registration Profile management page.
 *
 * PHP version 7.4+
 *
 * A profile is a named set of the FOG_QUICKREG_* values. A machine that boots
 * with `mode=autoreg regprofile=<slug>` registers by that profile.
 *
 * @category RegProfileManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;
use FOG\Items\RegProfile;
use FOG\Managers\ImageManager;
use FOG\Util\WimEdition;

/**
 * Quick Registration Profile management page.
 *
 * @category RegProfileManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RegProfileManagement extends FOGPage
{
    /**
     * The node that uses this class
     *
     * @var string
     */
    public $node = 'regprofile';
    /**
     * A next-number change [new, shown] waiting for the profile to save.
     *
     * @var array|null
     */
    protected $pendingNextNumber = null;
    /**
     * Profile key => form field name, for the text fields.
     *
     * The one map _values() (what the form shows) and _fill() (what a POST
     * sets) both read, so the two cannot drift apart.
     */
    const TEXT_FIELDS = [
        'name' => 'regprofile',
        'slug' => 'slug',
        'description' => 'description',
        'mask' => 'mask',
        'nextNumber' => 'nextnumber',
        'imageID' => 'imageID'
    ];
    /**
     * Profile key => form field name, for the checkboxes.
     */
    const FLAG_FIELDS = [
        'productKey' => 'productKey',
        'deploy' => 'deploy',
        'shutdown' => 'shutdown',
        'enabled' => 'enabled',
        'manageMenu' => 'manageMenu'
    ];
    /**
     * What the create form shows before anything is posted.
     */
    const NEW_DEFAULTS = [
        'nextNumber' => '1',
        'enabled' => true,
        'manageMenu' => true
    ];
    /**
     * Initializes the profile page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Registration Profile Management');
        parent::__construct($name ?: $this->name);
        $this->headerData = [
            _('Name'),
            _('Slug'),
            _('Hostname Mask'),
            _('Enabled')
        ];
        $this->attributes = [
            [],
            [],
            [],
            []
        ];
    }
    /**
     * The values the form shows: what was posted, else what the profile
     * holds, else the defaults for a new profile.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _values($isNew)
    {
        $posted = 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '');
        $values = [];
        foreach (self::TEXT_FIELDS as $key => $field) {
            $value = filter_input(INPUT_POST, $field);
            if (null !== $value && $posted) {
                $values[$key] = $value;
            } else {
                $values[$key] = $isNew
                    ? (self::NEW_DEFAULTS[$key] ?? '')
                    : (string) $this->obj->get($key);
            }
        }
        foreach (self::FLAG_FIELDS as $key => $field) {
            if ($posted) {
                $values[$key] = null !== filter_input(INPUT_POST, $field);
            } else {
                $values[$key] = $isNew
                    ? (bool) (self::NEW_DEFAULTS[$key] ?? false)
                    : (bool) $this->obj->get($key);
            }
        }
        return $values;
    }
    /**
     * Builds the form fields, shared by create and the General tab.
     *
     * @param bool $isNew whether this is the create form
     *
     * @return array
     */
    private function _fields($isNew)
    {
        $v = $this->_values($isNew);
        $labelClass = 'col-sm-3 col-form-label';
        // On the General tab each input declares the model key it writes
        // (#2748). The create form shares these fields and declares nothing.
        $imageSelector = (new ImageManager())->buildSelectBox(
            $v['imageID'],
            'imageID',
            'name',
            '',
            false,
            'id',
            '',
            self::fogFieldIf(!$isNew, 'imageID')
        );
        $checkbox = function ($id, $on, $when = '') use ($isNew) {
            return self::makeInput(
                'regprofile' . strtolower($id) . '-input',
                $id,
                '',
                'checkbox',
                $id,
                '',
                false,
                false,
                -1,
                -1,
                ($on ? ' checked' : '') . self::fogFieldIf(!$isNew, $id) . $when
            );
        };
        $fields = [
            self::makeLabel(
                $labelClass,
                'regprofile',
                _('Name')
            ) => self::makeInput(
                'form-control regprofilename-input',
                'regprofile',
                _('Name'),
                'text',
                'regprofile',
                $v['name'],
                true,
                false,
                -1,
                -1,
                self::fogFieldIf(!$isNew, 'name')
            ),
            self::makeLabel(
                $labelClass,
                'slug',
                _('Slug')
            ) => self::makeInput(
                'form-control regprofileslug-input',
                'slug',
                'lab-a',
                'text',
                'slug',
                $v['slug'],
                true,
                false,
                -1,
                64,
                self::fogFieldIf(!$isNew, 'slug')
            )
            . '<p class="form-text">'
            . _(
                'Lower case letters, digits and hyphens. The boot option '
                . 'names the profile by this slug.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'description',
                _('Description')
            ) => self::makeTextarea(
                'form-control regprofiledescription-input',
                'description',
                _('Description'),
                'description',
                $v['description'],
                false,
                false,
                self::fogFieldIf(!$isNew, 'description')
            ),
            self::makeLabel(
                $labelClass,
                'mask',
                _('Hostname Mask')
            ) => self::makeInput(
                'form-control regprofilemask-input',
                'mask',
                'LAB-A-***',
                'text',
                'mask',
                $v['mask'],
                true,
                false,
                -1,
                -1,
                self::fogFieldIf(!$isNew, 'mask')
            )
            . '<p class="form-text">'
            . _(
                'Each * is one digit of the host number, padded with zeros. '
                . 'LAB-A-*** names the first host LAB-A-001.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'nextnumber',
                _('Next Number')
            ) => self::makeInput(
                'form-control regprofilenextnumber-input',
                'nextnumber',
                '1',
                'number',
                'nextnumber',
                $v['nextNumber'],
                false,
                false,
                -1,
                -1,
                // A stored profile's counter moves by compare-and-set after
                // save() (RegProfile::changeNextNumber()), which the edit
                // conflict check never compares, so it opts out (#2748).
                'min="0" step="1"' . ($isNew ? '' : self::fogNoField())
            )
            // The value this page showed. The save moves the counter only if
            // the box differs from it, and only while the counter still
            // holds it (RegProfile::changeNextNumber()). A guard value that
            // is never written, so it opts out (#2748).
            . ($isNew ? '' : self::makeInput(
                '',
                'nextnumbershown',
                '',
                'hidden',
                'nextnumbershown',
                (string) $this->obj->get('nextNumber'),
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )),
            self::makeLabel(
                $labelClass,
                'imageID',
                _('Image')
            ) => $imageSelector,
            self::makeLabel(
                $labelClass,
                'productKey',
                _('Collect BIOS Product Key')
            ) => $checkbox('productKey', $v['productKey']),
            self::makeLabel(
                $labelClass,
                'deploy',
                _('Deploy after registration')
            ) => $checkbox('deploy', $v['deploy']),
            self::makeLabel(
                $labelClass,
                'shutdown',
                _('Shutdown after deployment')
            ) => $checkbox(
                'shutdown',
                $v['shutdown'],
                self::fieldWhen(['deploy' => ['checked']])
            )
            . '<p class="form-text">'
            . _(
                'The computer powers off when this deployment is complete. '
                . 'Later tasks of the host do not change.'
            )
            . '</p>',
            self::makeLabel(
                $labelClass,
                'enabled',
                _('Enabled')
            ) => $checkbox('enabled', $v['enabled']),
            self::makeLabel(
                $labelClass,
                'manageMenu',
                _('Manage iPXE menu entry')
            ) => $checkbox('manageMenu', $v['manageMenu'])
            . '<p class="form-text">'
            . _(
                'Keeps one entry on the iPXE boot menu for this profile. '
                . 'Clear the box to delete that entry.'
            )
            . '</p>'
        ];
        if (!$isNew) {
            // The line to paste into the boot options of a PXE entry.
            $fields[self::makeLabel(
                $labelClass,
                'bootoptions',
                _('Boot options')
            )] = '<code id="bootoptions">'
                . \Initiator::e(
                    'mode=autoreg regprofile=' . $this->obj->get('slug')
                )
                . '</code>';
        }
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
     * Create a new profile.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'regprofile',
            _('Create New Registration Profile'),
            'REGPROFILE_ADD_FIELDS',
            'RegProfile'
        );
    }
    /**
     * Create a new profile, as a modal.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'regprofile',
            'REGPROFILE_ADD_FIELDS',
            'RegProfile'
        );
    }
    /**
     * Sets the posted values on a profile.
     *
     * The next number is set only on a new profile. A stored profile's
     * counter moves through RegProfile::changeNextNumber() alone.
     *
     * @param RegProfile $profile the profile to fill
     * @param bool       $isNew   whether the profile is being created
     *
     * @return RegProfile
     */
    private function _fill(RegProfile $profile, $isNew)
    {
        // A new image is checked like the image page. The stored one stays
        // allowed.
        $imageID = (int) filter_input(INPUT_POST, self::TEXT_FIELDS['imageID']);
        if ($imageID !== (int) $profile->get('imageID')) {
            WimEdition::requirePageMayGive($imageID);
        }
        foreach (self::TEXT_FIELDS as $key => $field) {
            if ('nextNumber' === $key && !$isNew) {
                continue;
            }
            $profile->set($key, trim((string) filter_input(INPUT_POST, $field)));
        }
        foreach (self::FLAG_FIELDS as $key => $field) {
            $profile->set($key, (int) (null !== filter_input(INPUT_POST, $field)));
        }
        return $profile;
    }
    /**
     * When submitted to add post this is what's run
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'RegProfile',
            'REGPROFILE_ADD',
            _('Registration profile added!'),
            _('Registration Profile Create Success'),
            _('Registration Profile Create Fail'),
            function (&$serverFault) {
                // save() refuses a bad slug, mask, image or group with an
                // InvalidArgumentException, which handleAddPost() turns into
                // a 400 carrying the message.
                $Profile = $this->_fill(new RegProfile(), true);
                if (!self::savePlainInsert($Profile, _('Add registration profile failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add registration profile failed!'));
                }
                return $Profile;
            }
        );
    }
    /**
     * Displays the profile general tab.
     *
     * @return void
     */
    public function regprofileGeneral()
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
            'REGPROFILE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'RegProfile' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('regprofile', $rendered, $buttons);
    }
    /**
     * Profile general post element
     *
     * @return void
     */
    public function regprofileGeneralPost()
    {
        self::checkAuthAndCSRF();
        $this->_fill($this->obj, false);
        $this->pendingNextNumber = null;
        $new = trim(
            (string) filter_input(
                INPUT_POST,
                self::TEXT_FIELDS['nextNumber']
            )
        );
        $shown = trim((string) filter_input(INPUT_POST, 'nextnumbershown'));
        if ('' === $shown) {
            return;
        }
        // Compare integers, not strings: "05" posted against a shown "5"
        // is no change, and would otherwise run a 0-row UPDATE that reads
        // as a false "changed after this page loaded" refusal.
        $options = ['options' => ['min_range' => 0]];
        $newInt = filter_var($new, FILTER_VALIDATE_INT, $options);
        $shownInt = filter_var($shown, FILTER_VALIDATE_INT, $options);
        if (false === $newInt || false === $shownInt) {
            throw new \InvalidArgumentException(
                RegProfile::nextNumberMessage()
            );
        }
        if ($newInt !== $shownInt) {
            $this->pendingNextNumber = [$newInt, $shownInt];
        }
    }
    /**
     * Moves the next number after the profile saved.
     *
     * Runs after save() so a refused save never moves the counter. If the
     * compare-and-set refuses, the other fields are already stored, and the
     * message says so.
     *
     * @throws \InvalidArgumentException when the counter moved meanwhile
     *
     * @return void
     */
    protected function applyPendingNextNumber()
    {
        if (null === $this->pendingNextNumber) {
            return;
        }
        list($new, $shown) = $this->pendingNextNumber;
        $this->pendingNextNumber = null;
        try {
            $this->obj->changeNextNumber($new, $shown);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(
                _('The other fields were saved. The next number was not.')
                . ' ' . $e->getMessage()
            );
        }
    }
    /**
     * Presents the groups list.
     *
     * @return void
     */
    public function regprofileGroups()
    {
        $this->renderAssocTab(
            'regprofile-group',
            _('Registration Profile Group Associations'),
            _('Group Name'),
            'group',
            'btn btn-primary float-end',
            '',
            'group'
        );
    }
    /**
     * Updates the profile's groups.
     *
     * @return void
     */
    public function regprofileGroupPost()
    {
        $this->assocPost('addGroup', 'removeGroup');
    }
    /**
     * The profile edit display method
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [];

        $tabData[] = [
            'name' => _('General'),
            'id' => 'regprofile-general',
            'generator' => function () {
                $this->regprofileGeneral();
            }
        ];
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Group Association'),
                        'id' => 'regprofile-group',
                        'generator' => function () {
                            $this->regprofileGroups();
                        }
                    ]
                ]
            ]
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit the edit function.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'RegProfile',
            'REGPROFILE_EDIT',
            _('Registration profile updated!'),
            _('Registration Profile Update Success'),
            _('Registration Profile Update Fail'),
            function (&$serverFault) {
                global $tab;
                switch ($tab) {
                    case 'regprofile-general':
                        $this->regprofileGeneralPost();
                        break;
                    case 'regprofile-group':
                        $this->regprofileGroupPost();
                        break;
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(
                        _('Registration profile update failed!')
                    );
                }
                $this->applyPendingNextNumber();
            }
        );
    }
    /**
     * Presents the groups list table.
     *
     * @return void
     */
    public function getGroupsList()
    {
        $this->assocItemsList(
            'group',
            'regprofilegroup',
            'regProfileGroups',
            '`groups`.`groupID`',
            '`regProfileGroups`.`rpgGroupID`',
            '`regProfileGroups`.`rpgProfileID`',
            [
                [
                    'db' => 'regprofileAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
}
