<?php
/**
 * The Bootmenu Management Page
 *
 * PHP version 7.4+
 *
 * @category IpxeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Boot\IpxeScriptCheck;
use FOG\Items\PXEMenuOptions;
use FOG\Items\PxeMenuPassword;
use FOG\Items\RecycleBin;
use FOG\Items\WinpeMedia;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Net\NetworkScopes;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\IpxeImport;
use FOG\Util\PxeMenuOrder;

/**
 * The Bootmenu Management Page
 *
 * @category IpxeManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class IpxeManagement extends FOGPage
{
    /**
     * The node this works off of.
     *
     * @var string
     */
    public $node = 'ipxe';
    /**
     * The scope ids the posted form limits the entry to, for editPost() to
     * write once the entry saved. null means the form changes nothing.
     *
     * @var int[]|null
     */
    private $_networks = null;
    /**
     * Initializes the ipxe class.
     *
     * @param string $name The name to load this as.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('iPXE Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Name'),
            _('Description'),
            _('Default'),
            _('Display With'),
            _('Hot Key Enabled'),
            _('Hot Key'),
            _('Networks')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $ipxe = filter_input(INPUT_POST, 'ipxe');
        $description = filter_input(INPUT_POST, 'description');
        $params = filter_input(INPUT_POST, 'params');
        $options = filter_input(INPUT_POST, 'options');
        $regmenu = filter_input(INPUT_POST, 'regmenu');
        $default = isset($_POST['default']);
        $hotkey = isset($_POST['hotkey']);
        $keysequence = filter_input(INPUT_POST, 'keysequence');

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'ipxe',
                _('Menu Name')
            ) => self::makeInput(
                'form-control ipxename-input',
                'ipxe',
                'fog.customname',
                'text',
                'ipxe',
                $ipxe,
                true
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Menu Description')
            ) => self::makeTextarea(
                'form-control ipxedesc-input',
                'description',
                _('Some nice description, should be short.'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'params',
                _('Menu Parameters')
            ) => self::makeTextarea(
                'form-control ipxeparam-input',
                'params',
                "echo hello world\nsleep 3",
                'params',
                $params,
                false,
                false,
                self::_scriptEditorAttr() . self::_appliesWhen('params')
            ),
            self::makeLabel(
                $labelClass,
                'options',
                _('Boot Options')
            ) => self::makeInput(
                'form-control ipxeoption-input',
                'options',
                'debug loglevel=7 isdebug=yes',
                'text',
                'options',
                $options
            ),
            self::makeLabel(
                $labelClass,
                'regmenu',
                _('Show with')
            ) => (new PXEMenuOptionsManager())->regSelect(
                $regmenu,
                'regmenu'
            ),
            self::makeLabel(
                $labelClass,
                'isDefault',
                _('Default Choice')
            ) => self::makeInput(
                'default-choice',
                'default',
                '',
                'checkbox',
                'isDefault',
                '',
                false,
                false,
                -1,
                -1,
                ($default ? 'checked' : '') . self::_appliesWhen('default')
            ),
            self::makeLabel(
                $labelClass,
                'hotkey',
                _('Hotkey Enabled')
            ) => self::makeInput(
                'hotkey-enabled',
                'hotkey',
                '',
                'checkbox',
                'hotkey',
                '',
                false,
                false,
                -1,
                -1,
                $hotkey ? 'checked' : ''
            ),
            self::makeLabel(
                $labelClass,
                'keysequence',
                _('Menu Keysequence')
            ) => self::makeInput(
                'form-control ipxekey-input',
                'keysequence',
                'w',
                'text',
                'keysequence',
                $keysequence,
                false,
                false,
                -1,
                -1,
                self::_appliesWhen('keysequence')
            ),
            self::makeLabel(
                $labelClass,
                'displayorder',
                _('Display Order')
            ) => self::_orderInput(
                (string)filter_input(INPUT_POST, 'displayorder')
            )
        ];

        return $fields + self::_submenuFields(
            $labelClass,
            null !== filter_input(INPUT_POST, 'submenu'),
            (string)filter_input(INPUT_POST, 'parentmenu'),
            0
        ) + self::_winpeFields(
            $labelClass,
            self::_postedWinpe()
        ) + self::_passwordFields(
            $labelClass,
            Authorization::can('ipxe.edit'),
            0,
            false
        );
    }
    /**
     * The Password field (add and edit forms).
     *
     * Shown only to a user who holds ipxe.edit, which is also what the save
     * checks. The field is always empty: the hash is never rendered, and
     * nothing here can read it. On an item that exists a line says whether a
     * password is set, and its two texts ride along as data attributes so the
     * page script can update the line after a save without a reload.
     *
     * The caller asks for the permission and for the password once per
     * render and passes both in.
     *
     * @param string $labelClass the label column class
     * @param bool   $canEdit    whether the user holds ipxe.edit
     * @param int    $menuID     the item, 0 for a new one
     * @param bool   $isSet      whether the item has a password
     * @param string $extra      raw attribute text for the input, such as
     *                           fogNoField(). Not escaped. Empty on create.
     *
     * @return array label => field
     */
    private static function _passwordFields(
        $labelClass,
        $canEdit,
        $menuID,
        $isSet,
        $extra = ''
    ) {
        if (!$canEdit) {
            return [];
        }
        $field = self::makeInput(
            'form-control ipxepassword-input',
            'menupassword',
            '',
            'password',
            'menupassword',
            '',
            false,
            false,
            -1,
            -1,
            'autocomplete="new-password"'
            . $extra
        );
        $help = _('A password the technician types at the iPXE menu before '
            . 'this item opens. Leave it empty to keep the current one. '
            . 'A password protects only a boot over HTTPS.');
        if ($menuID > 0) {
            // Remove password sits on the status line of the field it acts
            // on, as a small outline button, away from the solid Delete in
            // the footer (#2445). It is type="button": above the footer it
            // would be the form's first submit button, so Enter in any field
            // would press it. Hidden while the item has none; the page script
            // shows it again after a password is set.
            $field .= '<div class="d-flex align-items-center gap-2 mt-1">'
                . '<span class="form-text mt-0" id="menu-password-status"'
                . ' data-set="' . \Initiator::e(_('A password is set.')) . '"'
                . ' data-none="' . \Initiator::e(_('No password is set.')) . '">'
                . \Initiator::e(
                    $isSet ? _('A password is set.') : _('No password is set.')
                )
                . '</span>'
                . self::makeButton(
                    'clear-menu-password',
                    _('Remove password'),
                    'btn btn-sm btn-outline-danger',
                    'type="button"' . ($isSet ? '' : ' style="display:none"')
                )
                . '</div>';
        }
        return [
            self::makeLabel(
                $labelClass,
                'menupassword',
                _('Password')
            ) => $field
            . '<small class="form-text text-muted">'
            . \Initiator::e($help)
            . '</small>'
        ];
    }
    /**
     * The password the form posted, checked before anything is saved.
     *
     * Read exactly as typed (rawRequestParam), because a password keeps its
     * edge spaces. A user without ipxe.edit gets an empty one: the form never
     * showed them the field, and a hand-made post is ignored.
     *
     * @throws \Exception When the password is longer than the store takes.
     *
     * @return string
     */
    private static function _postedPassword()
    {
        if (!Authorization::can('ipxe.edit')) {
            return '';
        }
        $password = (string)self::rawRequestParam('menupassword', '');
        if (strlen($password) > PxeMenuPassword::MAX_BYTES) {
            throw new \Exception(
                sprintf(
                    _('The password can be at most %d bytes.'),
                    PxeMenuPassword::MAX_BYTES
                )
            );
        }
        return $password;
    }
    /**
     * Sets or removes the password of a saved item.
     *
     * Runs after the item saved. A removal wins over a typed password. An
     * empty password keeps the current one.
     *
     * @param int    $menuID   the saved item
     * @param string $password the posted password, from _postedPassword()
     *
     * @throws \Exception When the store refused the change.
     *
     * @return void
     */
    private static function _applyPassword($menuID, $password)
    {
        if (!Authorization::can('ipxe.edit')) {
            return;
        }
        if (null !== filter_input(INPUT_POST, 'clearpassword')) {
            if (!PxeMenuPassword::clear($menuID)) {
                throw new \Exception(_('Removing the password failed!'));
            }
            return;
        }
        if ('' !== $password
            && !PxeMenuPassword::set(
                $menuID,
                $password,
                (int)self::$FOGUser->get('id')
            )
        ) {
            throw new \Exception(_('Setting the password failed!'));
        }
    }
    /**
     * The Submenu checkbox and the Parent menu select (add and edit forms).
     *
     * @param string $labelClass the label column class
     * @param bool   $submenu    whether the item is a submenu
     * @param string $parent     the selected parent id, '' for the top level
     * @param int    $selfID     this item's id, 0 for a new item. It is left
     *                           out of the list: an item is not its own parent.
     * @param bool   $edit       true on the edit page: each input then declares
     *                           the column it writes (#2748). The create form
     *                           passes false and emits no declaration.
     *
     * @return array label => field
     */
    private static function _submenuFields(
        $labelClass,
        $submenu,
        $parent,
        $selfID,
        $edit = false
    ) {
        $submenuTag = $edit ? self::fogField('submenu') : '';
        $parentTag = $edit ? self::fogField('parent') : '';
        $options = '<option value="">'
            . \Initiator::e(_('None -- top level'))
            . '</option>';
        foreach (Route::getList('pxemenuoptions', ['submenu' => 1], 'AND', 'id')
            as $Menu
        ) {
            if ((int)$Menu->id === (int)$selfID) {
                continue;
            }
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                (int)$Menu->id,
                (string)(int)$Menu->id === $parent ? ' selected' : '',
                \Initiator::e($Menu->name)
            );
        }
        return [
            self::makeLabel(
                $labelClass,
                'submenu',
                _('Submenu')
            ) => self::makeInput(
                'submenu-enabled',
                'submenu',
                '',
                'checkbox',
                'submenu',
                '',
                false,
                false,
                -1,
                -1,
                ($submenu ? 'checked' : '') . $submenuTag
            )
            . '<small class="form-text text-muted">'
            . \Initiator::e(
                _('A submenu shows the items that name it as their parent. '
                . 'Its Parameters are not used.')
            )
            . '</small>',
            self::makeLabel(
                $labelClass,
                'parentmenu',
                _('Parent menu')
            ) => '<select name="parentmenu" id="parentmenu" '
            . 'class="form-control" autocomplete="off"'
            . $parentTag
            . '>'
            . $options
            . '</select>'
        ];
    }
    /**
     * The WinPE media select (add and edit forms, #2914).
     *
     * Choosing media makes the entry a WinPE entry: the boot menu then boots
     * wimboot with that media's three files and never reads the Parameters.
     * The list holds names and the Ready or Incomplete state only. It needs
     * no winpe permission: the page already needs ipxe.edit or ipxe.create to
     * save an entry, and a name and a state grant no access to the files.
     * The select is Select2, anchored to its modal by fog.common.js.
     *
     * @param string $labelClass the label column class
     * @param string $selected   the selected media id, '' for none
     * @param bool   $edit       true on the edit page: the input then
     *                           declares the column it writes (#2748)
     *
     * @return array label => field
     */
    private static function _winpeFields($labelClass, $selected, $edit = false)
    {
        $winpeTag = $edit ? self::fogField('winpeID') : '';
        $options = '<option value="">'
            . \Initiator::e(_('(none)'))
            . '</option>';
        $q = self::$DB->link()->prepare(
            'SELECT `wpmID`, `wpmName`, '
            . '`wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`, '
            . '`wpmWimSHA256`, `wpmWimSize` '
            . 'FROM `winpeMedia` ORDER BY `wpmName`'
        );
        $q->execute();
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        foreach ($rows as $row) {
            $complete = WinpeMedia::valuesComplete(
                [
                    'bcd' => [$row['wpmBcdSHA256'], $row['wpmBcdSize']],
                    'sdi' => [$row['wpmSdiSHA256'], $row['wpmSdiSize']],
                    'wim' => [$row['wpmWimSHA256'], $row['wpmWimSize']]
                ]
            );
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                (int)$row['wpmID'],
                (string)(int)$row['wpmID'] === $selected ? ' selected' : '',
                \Initiator::e(
                    sprintf(
                        '%s (%s)',
                        $row['wpmName'],
                        $complete ? _('Ready') : _('Incomplete')
                    )
                )
            );
        }
        return [
            self::makeLabel(
                $labelClass,
                'winpe',
                _('WinPE media')
            ) => '<select name="winpe" id="winpe" '
            . 'class="form-control fog-select2" autocomplete="off"'
            . $winpeTag
            . self::_appliesWhen('winpe')
            . '>'
            . $options
            . '</select>'
            . '<small class="form-text text-muted">'
            . \Initiator::e(
                _('Media makes this a WinPE entry. Its Parameters are not '
                . 'used. An entry whose media is not Ready is not shown in '
                . 'the boot menu. WinPE boots on x86 clients only.')
            )
            . '</small>'
        ];
    }
    /**
     * The Display Order input and its help text (add and edit forms).
     *
     * @param string $order The order to show, '' for none.
     * @param string $extra Raw attribute text for the input, such as
     *                      fogField('order'). Not escaped. Empty on create.
     *
     * @return string
     */
    private static function _orderInput($order, $extra = '')
    {
        return self::makeInput(
            'form-control ipxeorder-input',
            'displayorder',
            '',
            'number',
            'displayorder',
            $order,
            false,
            false,
            -1,
            -1,
            'min="0" step="1"'
            . $extra
        )
        . '<small class="form-text text-muted">'
        . \Initiator::e(
            _('Lower numbers show first. Items with the same number show '
            . 'in the order they were created. A blank number shows after '
            . 'every numbered item.')
        )
        . '</small>';
    }
    /**
     * Presents for creating a new menu item.
     *
     * @return void
     */
    public function add()
    {
        $fields = $this->_addFields();

        $buttons = self::makeButton(
            'send',
            _('Create'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'IPXE_ADD_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Ipxe' => new PXEMenuOptions()
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderCreateForm(
            'ipxe',
            [[_('Create New iPXE Menu'), $rendered]],
            $buttons
        );
    }
    /**
     * Presents for creating a new menu entry.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'ipxe',
            'IPXE_ADD_FIELDS',
            'Ipxe',
            'PXEMenuOptions'
        );
    }
    /**
     * Adds the label check's warnings to a success message (#2254).
     *
     * A goto with no label in the item does not block the save, because the
     * boot menu may define it. The administrator sees the warnings in the
     * success message instead. The check reads the posted fields the same
     * way the save does. The message is shown only when the save succeeds.
     *
     * The menu is checked as it will be after the save: this item with its
     * posted name, parent and params. So a move or a rename that breaks
     * another item's goto is reported too (IpxeScriptCheck::changeWarnings()).
     *
     * The warnings are not escaped here: the toast writes the message with
     * textContent (fog.common.js), so an escape would show as entities.
     *
     * @param string $msg   The success message.
     * @param int    $ownID The item's id, when it already exists.
     *
     * @return string The message with each warning appended.
     */
    private static function _withWarnings($msg, $ownID = 0)
    {
        $submenu = null !== filter_input(INPUT_POST, 'submenu');
        $msg = self::_messageWithWarnings(
            $msg,
            (object)[
                'id' => (int)$ownID,
                'name' => self::_postedName(),
                'parent' => (int)self::_postedParent(),
                'params' => self::_postedParams(),
                'submenu' => $submenu ? 1 : 0,
            ],
            $ownID
        );
        // A password check left in the script while the menu password is on
        // (#2260). A confirmed save reaches this message, so it still says
        // what was kept.
        $legacy = self::_postedLegacyPassword($ownID);
        if ($legacy) {
            $msg = trim(
                $msg . ' ' . implode(' ', array_column($legacy, 'message'))
            );
        }
        return $msg;
    }
    /**
     * The password checks left in the posted script, for this request.
     *
     * The save message and the save refusal both read this, so they agree.
     *
     * @param int $ownID The item's id, 0 for a new item.
     *
     * @return array IpxeScriptCheck::legacyPassword() entries, or [].
     */
    private static function _postedLegacyPassword($ownID)
    {
        return self::_legacyPasswordFound(
            $ownID,
            (string)filter_input(INPUT_POST, 'params'),
            null !== filter_input(INPUT_POST, 'submenu'),
            '' !== (string)self::rawRequestParam('menupassword', '')
        );
    }
    /**
     * The password checks left in a script while the menu password is on.
     *
     * The inputs are arguments, so a test can drive the decision. The
     * script is the untrimmed post, as the editor checks it, so the line
     * numbers match the lines on screen. A submenu's params never run, so
     * it gets none.
     *
     * @param int    $ownID       The item's id, 0 for a new item.
     * @param string $script      The posted params, untrimmed.
     * @param bool   $submenu     True for a submenu.
     * @param bool   $newPassword True when the form carries a new password.
     *
     * @return array IpxeScriptCheck::legacyPassword() entries, or [].
     */
    private static function _legacyPasswordFound(
        $ownID,
        $script,
        $submenu,
        $newPassword
    ) {
        if ($submenu || !self::_passwordOn($ownID, $newPassword)) {
            return [];
        }
        return IpxeScriptCheck::legacyPassword($script);
    }
    /**
     * The label of the box that keeps a script's own password check.
     *
     * One msgid for the box and for the refusal that names it.
     *
     * @return string
     */
    private static function _keepLegacyLabel()
    {
        return _('Keep the script password check');
    }
    /**
     * Refuses a save that keeps a password check in the script, unconfirmed.
     *
     * With the menu password on, a `login` or an `iseq ${password}` left in
     * the script asks twice and holds a password as plain text. A save that
     * keeps it must be a decision: the user ticks the box the script panel
     * shows, which posts keeplegacypassword (#2260). Called in the add and
     * edit handlers, before anything is saved.
     *
     * @param int $ownID The item's id, 0 for a new item.
     *
     * @throws \Exception When the script keeps the check, unconfirmed.
     *
     * @return void
     */
    private static function _confirmLegacyPassword($ownID)
    {
        $refusal = self::_legacyPasswordRefusal(
            self::_undecidedLegacyPassword(
                $ownID,
                (string)filter_input(INPUT_POST, 'params'),
                self::_postedLegacyPassword($ownID)
            ),
            null !== filter_input(INPUT_POST, 'keeplegacypassword')
        );
        if ('' !== $refusal) {
            throw new \Exception($refusal);
        }
    }
    /**
     * The found checks that still need a decision, read against the store.
     *
     * A decision is asked once, when the conflict is new, not on every
     * save: a question asked every time is clicked through by habit. So the
     * stored item is the record of the last decision. Every check needs one
     * on a new item and when the menu password is turned on; otherwise only
     * a check line that the stored script does not have.
     *
     * Reaches the store only when a check was found, which needs ipxe.edit
     * (_passwordOn()), so it tells no one else anything.
     *
     * @param int    $ownID  The item's id, 0 for a new item.
     * @param string $script The posted params, untrimmed.
     * @param array  $legacy _legacyPasswordFound() entries for $script.
     *
     * @return array The entries that need a decision.
     */
    private static function _undecidedLegacyPassword($ownID, $script, array $legacy)
    {
        if (!$legacy) {
            return [];
        }
        $ownID = (int)$ownID;
        $stored = $ownID > 0 && PxeMenuPassword::has($ownID);
        return self::_newLegacyChecks(
            $script,
            $legacy,
            $stored,
            $stored ? (string)(new PXEMenuOptions($ownID))->get('params') : ''
        );
    }
    /**
     * The found checks that the stored item did not already keep.
     *
     * The inputs are arguments, so a test can drive the decision. A line is
     * compared by its trimmed text, so a move or an indent is not new; the
     * text is compared only, never shown.
     *
     * @param string $script         The posted params, untrimmed.
     * @param array  $legacy         _legacyPasswordFound() entries.
     * @param bool   $passwordStored True when the item has a stored password.
     * @param string $storedScript   The stored params.
     *
     * @return array The entries that need a decision.
     */
    private static function _newLegacyChecks(
        $script,
        array $legacy,
        $passwordStored,
        $storedScript
    ) {
        if (!$passwordStored) {
            return $legacy;
        }
        $kept = self::_lineTexts(
            (string)$storedScript,
            IpxeScriptCheck::legacyPassword((string)$storedScript)
        );
        $texts = self::_lineTexts((string)$script, $legacy);
        $new = [];
        foreach ($legacy as $index => $entry) {
            if (!in_array($texts[$index], $kept, true)) {
                $new[] = $entry;
            }
        }
        return $new;
    }
    /**
     * The trimmed text of each entry's line.
     *
     * @param string $script The script.
     * @param array  $found  Entries with a 1-based 'line'.
     *
     * @return array
     */
    private static function _lineTexts($script, array $found)
    {
        $lines = IpxeScriptCheck::lines((string)$script);
        $texts = [];
        foreach ($found as $entry) {
            $texts[] = trim((string)($lines[$entry['line'] - 1] ?? ''));
        }
        return $texts;
    }
    /**
     * The refusal _confirmLegacyPassword() throws, or '' to save.
     *
     * @param array $legacy    _undecidedLegacyPassword() entries.
     * @param bool  $confirmed True when the keep box is ticked.
     *
     * @return string
     */
    private static function _legacyPasswordRefusal(array $legacy, $confirmed)
    {
        if ($confirmed || !$legacy) {
            return '';
        }
        // One line can hold both a login and an iseq: name it once.
        $lines = array_values(array_unique(array_column($legacy, 'line')));
        return sprintf(
            ngettext(
                'The script checks a password itself, on line %1$s, and the menu password is on. Remove that line, or tick "%2$s" and save again.',
                'The script checks a password itself, on lines %1$s, and the menu password is on. Remove those lines, or tick "%2$s" and save again.',
                count($lines)
            ),
            implode(', ', $lines),
            self::_keepLegacyLabel()
        );
    }
    /**
     * Whether the menu password is on for an item after this request.
     *
     * Only a user who may edit passwords gets an answer other than false:
     * the page shows the password field and its state to no one else, and
     * _postedPassword() ignores the field for anyone else, so the script
     * check must not tell them either (#2260). For that user, a posted
     * clearpassword turns it off, first, as _applyPassword() lets a removal
     * win over a typed password. A new password turns it on. Otherwise the
     * stored state counts.
     *
     * @param int  $ownID       The item's id, 0 for a new item.
     * @param bool $newPassword True when the form carries a new password.
     *
     * @return bool
     */
    private static function _passwordOn($ownID, $newPassword)
    {
        if (!Authorization::can('ipxe.edit')) {
            return false;
        }
        if (null !== filter_input(INPUT_POST, 'clearpassword')) {
            return false;
        }
        if ($newPassword) {
            return true;
        }
        return (int)$ownID > 0 && PxeMenuPassword::has((int)$ownID);
    }
    /**
     * A message with the warnings one planned item adds (#2254).
     *
     * The add, edit and clone pages all plan one row: the stored items
     * without the owned one, plus the planned row. The warnings follow the
     * message, joined by one space, as orderPost() does.
     *
     * @param string $msg   The success message.
     * @param object $row   The planned item: id, name, parent, params, submenu.
     * @param int    $ownID The id of the stored item the row replaces, 0 for
     *                      a new item.
     *
     * @return string
     */
    private static function _messageWithWarnings($msg, $row, $ownID = 0)
    {
        $before = (array)Route::getList('pxemenuoptions');
        $after = self::_plannedScreen($before, $row, $ownID);
        return trim(
            $msg . ' ' . implode(
                ' ',
                IpxeScriptCheck::changeWarnings($before, $after, $ownID)
            )
        );
    }
    /**
     * The menu as it will be: the stored items without the owned one, plus
     * the planned row. The save warnings and the script editor's check both
     * judge this list, so they cannot disagree (#2260).
     *
     * @param array  $stored The stored menu items.
     * @param object $row    The planned item: id, name, parent, params,
     *                       submenu.
     * @param int    $ownID  The id of the stored item the row replaces, 0 for
     *                       a new item.
     *
     * @return array
     */
    private static function _plannedScreen(array $stored, $row, $ownID = 0)
    {
        $items = [];
        foreach ($stored as $item) {
            if ((int)$ownID < 1 || (int)$item->id !== (int)$ownID) {
                $items[] = $item;
            }
        }
        $items[] = $row;
        return $items;
    }
    /**
     * The params the form posted, with LF line ends, trimmed.
     *
     * A browser posts a textarea with CRLF. Keeping the CR rewrote the stored
     * params on a save that changed nothing in them (#3054).
     *
     * @return string
     */
    private static function _postedParams()
    {
        return trim(
            str_replace(
                ["\r\n", "\r"],
                "\n",
                (string)filter_input(INPUT_POST, 'params')
            )
        );
    }
    /**
     * The posted menu item name, read the same way by every save path.
     *
     * @return string
     */
    private static function _postedName()
    {
        return trim((string)filter_input(INPUT_POST, 'ipxe'));
    }
    /**
     * The posted parent menu id, read the same way by the save and by the
     * label warnings, so both judge the same screen.
     *
     * @return string
     */
    private static function _postedParent()
    {
        return trim((string)filter_input(INPUT_POST, 'parentmenu'));
    }
    /**
     * The posted WinPE media id, '' for none (#2914). PXEMenuOptions::save()
     * checks that the media exists.
     *
     * @return string
     */
    private static function _postedWinpe()
    {
        return trim((string)filter_input(INPUT_POST, 'winpe'));
    }
    /**
     * Creates the new menu item.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Ipxe',
            'IPXE_ADD',
            self::_withWarnings(_('Menu added!')),
            _('iPXE Menu Create Success'),
            _('iPXE Menu Create Fail'),
            function (&$serverFault) {
                $ipxe = self::_postedName();
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $params = self::_postedParams();
                $options = trim(
                    (string)filter_input(INPUT_POST, 'options')
                );
                $regmenu = trim(
                    (string)filter_input(INPUT_POST, 'regmenu')
                );
                $default = isset($_POST['default']);
                $hotkey = isset($_POST['hotkey']);
                $keysequence = trim(
                    (string)filter_input(INPUT_POST, 'keysequence')
                );
                $order = self::_postedOrder();
                $submenu = null !== filter_input(INPUT_POST, 'submenu');
                $parent = self::_postedParent();
                // Checked first: a password that cannot be stored must not
                // leave a saved item without it.
                $password = self::_postedPassword();
                // A password check kept in the script needs the box (#2260).
                self::_confirmLegacyPassword(0);
                $exists = (new PXEMenuOptionsManager())
                    ->exists($ipxe);
                if ($exists) {
                    throw new \Exception(
                        _('A menu entry already exists with this name!')
                    );
                }
                $iPXE = (new PXEMenuOptions())
                    ->set('name', $ipxe)
                    ->set('description', $description)
                    ->set('params', $params)
                    ->set('args', $options)
                    ->set('regMenu', $regmenu)
                    ->set('default', intval($default))
                    ->set('hotkey', intval($hotkey))
                    ->set('keysequence', $keysequence)
                    ->set('order', $order)
                    ->set('submenu', intval($submenu))
                    ->set('parent', $parent)
                    ->set('winpeID', self::_postedWinpe());
                if (!self::savePlainInsert($iPXE, _('Add menu failed!'))) {
                    $serverFault = true;
                    throw new \Exception(_('Add menu failed!'));
                }
                self::_applyPassword((int)$iPXE->get('id'), $password);
                if ($default) {
                    self::_makeSoleDefault($iPXE);
                }
                return $iPXE;
            }
        );
    }
    /**
     * The registration profiles that own these menu entries.
     *
     * A registration profile owns the one entry whose id its rpMenuID holds
     * (#2201). The profile keeps that entry's name and params in step with
     * its own, so the entry's own page must not change them.
     *
     * @param array $ids the menu entry ids
     *
     * @return array menu entry id => the owning profile's name
     */
    private static function _ownerNames(array $ids)
    {
        $params = [];
        $marks = [];
        $ids = array_values(array_filter(array_map('intval', $ids)));
        foreach ($ids as $i => $id) {
            $marks[] = ':id' . $i;
            $params[':id' . $i] = $id;
        }
        if (!count($marks)) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `rpMenuID`,`rpName` FROM `regProfiles` '
            . 'WHERE `rpMenuID` IN (' . implode(',', $marks) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $owners = [];
        foreach ((array)$rows as $row) {
            $owners[(int)$row['rpMenuID']] = (string)$row['rpName'];
        }
        return $owners;
    }
    /**
     * The note shown for a menu entry a registration profile owns.
     *
     * @param string $profile the owning profile's name
     *
     * @return string
     */
    private static function _managedNote($profile)
    {
        return sprintf(
            _('Managed by registration profile %s'),
            $profile
        );
    }
    /**
     * Refuses a change to the name, params or boot options of a managed
     * menu entry.
     *
     * @param PXEMenuOptions $item    the stored entry
     * @param string         $name    the name the form posted
     * @param string         $params  the params the form posted
     * @param string         $options the boot options the form posted
     *
     * @throws \Exception when a registration profile owns the entry and the
     *                    form changes its name, params or boot options
     *
     * @return void
     */
    private static function _refuseManagedEdit(
        PXEMenuOptions $item,
        $name,
        $params,
        $options
    ) {
        $owners = self::_ownerNames([(int)$item->get('id')]);
        if (!count($owners)) {
            return;
        }
        // A textarea posts CRLF; the stored params hold LF.
        $params = str_replace("\r\n", "\n", $params);
        if ($name !== trim((string)$item->get('name'))
            || $params !== trim(
                str_replace("\r\n", "\n", (string)$item->get('params'))
            )
            || $options !== trim((string)$item->get('args'))
        ) {
            throw new \Exception(
                sprintf(
                    _('Managed by registration profile %s. Change the profile instead: its slug sets the name and boot options.'),
                    reset($owners)
                )
            );
        }
    }
    /**
     * The Networks field of the edit form (#2313).
     *
     * Empty shows the entry on every network. A managed entry shows the
     * field read-only: the scopes of its registration profile decide where
     * it shows, so a disabled field posts nothing.
     *
     * @param string      $labelClass the label column class
     * @param int[]       $selected   the scope ids the entry is limited to
     * @param string|null $owner      the owning profile's name, null when
     *                                none owns the entry
     *
     * @return array label => field
     */
    private static function _networkFields($labelClass, array $selected, $owner)
    {
        $options = '';
        foreach ((new NetworkScopeManager())->listing() as $scope) {
            $isSelected = in_array((int)$scope['id'], $selected, true);
            $name = $scope['name'];
            if (!NetworkScopes::hasNetwork($scope)) {
                // No client is in it, so it is not a choice. A stored one
                // stays in the list: without it, a save would post no
                // networks and show the entry on every network (#3688).
                if (!$isSelected) {
                    continue;
                }
                $name = sprintf(_('%s (no network)'), $name);
            }
            $options .= sprintf(
                '<option value="%d"%s>%s</option>',
                (int)$scope['id'],
                $isSelected ? ' selected' : '',
                \Initiator::e($name)
            );
        }
        $help = null === $owner
            ? _('Empty shows the entry on every network.')
            : sprintf(
                _('The networks of registration profile %s decide where this entry shows.'),
                $owner
            );
        return [
            self::makeLabel(
                $labelClass,
                'networks',
                _('Networks')
            ) => '<select name="networks[]" id="networks" '
            . 'class="form-control" multiple="multiple" autocomplete="off"'
            // The networks are scope associations, not a column of the
            // entry: editPost() writes them to their own table (#2748).
            . self::fogNoField()
            . (null === $owner ? '' : ' disabled') . '>'
            . $options
            . '</select>'
            . '<small class="form-text text-muted">'
            . \Initiator::e($help)
            . '</small>'
        ];
    }
    /**
     * Reads and checks the networks the form limits an entry to (#2313).
     *
     * Nothing is written here: editPost() writes after the entry saved. A
     * field that is not posted limits the entry to none, so it shows on
     * every network. A managed entry posts no field, and a post that names
     * networks for it must name the stored ones.
     *
     * @param PXEMenuOptions $item the stored entry
     *
     * @throws \Exception when a scope id is not a scope or has no network, or
     *                    the form changes the networks of a managed entry
     *
     * @return int[]|null the scope ids to store, null for no change
     */
    private static function _postedNetworks(PXEMenuOptions $item)
    {
        $manager = new NetworkScopeManager();
        $existing = [];
        $noNetwork = [];
        foreach ($manager->listing() as $scope) {
            $existing[] = (int)$scope['id'];
            if (!NetworkScopes::hasNetwork($scope)) {
                $noNetwork[] = (int)$scope['id'];
            }
        }
        // null when absent, false when it is not an array.
        $raw = filter_input(
            INPUT_POST,
            'networks',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $posted = NetworkScopes::menuScopes($raw, $existing);
        $owners = self::_ownerNames([(int)$item->get('id')]);
        if (count($owners)) {
            if (null !== $raw
                && ('' !== $posted['error']
                || $posted['ids'] !== $manager->menuScopeIDs((int)$item->get('id')))
            ) {
                throw new \Exception(
                    sprintf(
                        _('Managed by registration profile %s. Change the scopes of the profile instead.'),
                        reset($owners)
                    )
                );
            }
            return null;
        }
        if ('' !== $posted['error']) {
            throw new \Exception(_('Choose the networks from the list.'));
        }
        if ([] !== array_intersect($posted['ids'], $noNetwork)) {
            throw new \Exception(NetworkScopeManager::noNetworkLimitText());
        }
        return $posted['ids'];
    }
    /**
     * Writes the networks an entry is limited to, and audits a change.
     *
     * @param int $menuID the saved entry
     *
     * @throws \Throwable when the write failed
     *
     * @return void
     */
    private function _applyNetworks($menuID)
    {
        if (null === $this->_networks) {
            return;
        }
        $manager = new NetworkScopeManager();
        if ($manager->menuScopeIDs($menuID) === $this->_networks) {
            return;
        }
        $manager->setMenuScopes($menuID, $this->_networks);
        PxeMenuPassword::audit(
            Audit::IPXEMENU_NETWORKS_SET,
            $menuID,
            [] === $this->_networks
                ? 'shown on every network'
                : 'limited to networks ' . implode(',', $this->_networks),
            ['permission' => 'ipxe.edit']
        );
    }
    /**
     * Refuses to delete a managed menu entry.
     *
     * @param array $ids the menu entry ids to delete
     *
     * @throws \Exception when a registration profile owns any of them
     *
     * @return void
     */
    private static function _refuseManagedDelete(array $ids)
    {
        $owners = self::_ownerNames($ids);
        if (count($owners)) {
            throw new \Exception(
                sprintf(
                    _('Managed by registration profile %s. Delete the profile, or clear its "Manage iPXE menu entry" box, instead.'),
                    reset($owners)
                )
            );
        }
    }
    /**
     * Deletes the menu entry, unless a registration profile owns it.
     *
     * @return void
     */
    public function delete()
    {
        if ('POST' === strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
            self::checkAuthAndCSRF();
            try {
                self::_refuseManagedDelete([(int)$this->obj->get('id')]);
            } catch (\Exception $e) {
                header('Content-type: application/json');
                self::jsonSend(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        [
                            'error' => $e->getMessage(),
                            'title' => _('Delete Fail')
                        ]
                    )
                );
            }
        }
        parent::delete();
    }
    /**
     * Deletes the selected menu entries, unless a registration profile owns
     * one of them. The whole request is refused, as one bad id would
     * otherwise delete the rest and leave the page unsure what happened.
     *
     * @return void
     */
    public function deletemulti()
    {
        // First, as delete() does: the refusal names the owning profile, so
        // it must not reach a caller who has not passed the check.
        self::checkAuthAndCSRF();
        $posted = filter_input_array(
            INPUT_POST,
            ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        try {
            self::_refuseManagedDelete((array)($posted['remitems'] ?? []));
        } catch (\Exception $e) {
            header('Content-type: application/json');
            self::jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    [
                        'error' => $e->getMessage(),
                        'title' => _('Remove Fail')
                    ]
                )
            );
        }
        parent::deletemulti();
    }
    /**
     * The iPXE general edit page.
     *
     * @return void
     */
    public function ipxeGeneral()
    {
        // A registration profile that owns this entry keeps its name,
        // params and boot options, so the form shows the stored values
        // read-only.
        $owners = self::_ownerNames([(int)$this->obj->get('id')]);
        $managed = count($owners) > 0;
        $ipxe = (
            filter_input(INPUT_POST, 'ipxe') ?:
            ($this->obj->get('name') ?: '')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            ($this->obj->get('description') ?: '')
        );
        $params = (
            filter_input(INPUT_POST, 'params') ?:
            ($this->obj->get('params') ?: '')
        );
        $options = (
            filter_input(INPUT_POST, 'options') ?:
            ($this->obj->get('args') ?: '')
        );
        if ($managed) {
            $ipxe = (string)$this->obj->get('name');
            $params = (string)$this->obj->get('params');
            $options = (string)$this->obj->get('args');
        }
        $regmenu = (
            filter_input(INPUT_POST, 'regmenu') ?:
            ($this->obj->get('regMenu') ?? '')
        );
        $default = (
            isset($_POST['default']) ?:
            ($this->obj->get('default') ?: '')
        );
        $hotkey = (
            isset($_POST['hotkey']) ?:
            ($this->obj->get('hotkey') ?: '')
        );
        $keysequence = (
            filter_input(INPUT_POST, 'keysequence') ?:
            ($this->obj->get('keysequence') ?: '')
        );
        // 0 is a real order, so it cannot go through ?: like the rest.
        $posted = filter_input(INPUT_POST, 'displayorder');
        $order = (
            null !== $posted && false !== $posted ?
            $posted :
            (string)($this->obj->get('order') ?? '')
        );

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'ipxe',
                _('Menu Name')
            ) => self::makeInput(
                'form-control ipxename-input',
                'ipxe',
                'fog.customname',
                'text',
                'ipxe',
                $ipxe,
                true,
                false,
                -1,
                -1,
                self::fogField('name'),
                $managed
            ) . (
                $managed ?
                '<p class="form-text">'
                . \Initiator::e(self::_managedNote(reset($owners)))
                . '</p>' :
                ''
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Menu Description')
            ) => self::makeTextarea(
                'form-control ipxedesc-input',
                'description',
                _('Some nice description, should be short.'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            self::makeLabel(
                $labelClass,
                'params',
                _('Menu Parameters')
            ) => self::makeTextarea(
                'form-control ipxeparam-input',
                'params',
                "echo hello world\nsleep 3",
                'params',
                $params,
                false,
                false,
                self::_scriptEditorAttr() . self::fogField('params')
                    . self::_appliesWhen('params'),
                $managed
            ),
            self::makeLabel(
                $labelClass,
                'options',
                _('Boot Options')
            ) => self::makeInput(
                'form-control ipxeoption-input',
                'options',
                'debug loglevel=7 isdebug=yes',
                'text',
                'options',
                $options,
                false,
                false,
                -1,
                -1,
                self::fogField('args'),
                $managed
            ),
            self::makeLabel(
                $labelClass,
                'regmenu',
                _('Show with')
            ) => (new PXEMenuOptionsManager())->regSelect(
                $regmenu,
                'regmenu',
                self::fogField('regMenu')
            ),
            self::makeLabel(
                $labelClass,
                'isDefault',
                _('Default Choice')
            ) => self::makeInput(
                'default-choice',
                'default',
                '',
                'checkbox',
                'isDefault',
                '',
                false,
                false,
                -1,
                -1,
                ($default ? 'checked' : '') . self::fogField('default')
                    . self::_appliesWhen('default')
            ),
            self::makeLabel(
                $labelClass,
                'hotkey',
                _('Hotkey Enabled')
            ) => self::makeInput(
                'hotkey-enabled',
                'hotkey',
                '',
                'checkbox',
                'hotkey',
                '',
                false,
                false,
                -1,
                -1,
                ($hotkey ? 'checked' : '') . self::fogField('hotkey')
            ),
            // The key sequence is a plain key name, such as "w". It is not a
            // secret, so a 409 may show its value.
            self::makeLabel(
                $labelClass,
                'keysequence',
                _('Menu Keysequence')
            ) => self::makeInput(
                'form-control ipxekey-input',
                'keysequence',
                'w',
                'text',
                'keysequence',
                $keysequence,
                false,
                false,
                -1,
                -1,
                self::fogField('keysequence') . self::_appliesWhen('keysequence')
            ),
            self::makeLabel(
                $labelClass,
                'displayorder',
                _('Display Order')
            ) => self::_orderInput($order, self::fogField('order'))
        ];
        $fields += self::_submenuFields(
            $labelClass,
            null !== filter_input(INPUT_POST, 'submenu') ?: (bool)$this->obj->get('submenu'),
            (string)(
                filter_input(INPUT_POST, 'parentmenu') ?:
                ($this->obj->get('parent') ?: '')
            ),
            (int)$this->obj->get('id'),
            true
        );
        $fields += self::_winpeFields(
            $labelClass,
            self::_postedWinpe()
            ?: ((int)$this->obj->get('winpeID') > 0
                ? (string)(int)$this->obj->get('winpeID')
                : ''),
            true
        );
        $fields += self::_networkFields(
            $labelClass,
            (new NetworkScopeManager())->menuScopeIDs((int)$this->obj->get('id')),
            $managed ? reset($owners) : null
        );
        // Asked once for the whole render: the field and the button both
        // read the answers.
        $canPassword = Authorization::can('ipxe.edit');
        $hasPassword = $canPassword
            && PxeMenuPassword::has((int)$this->obj->get('id'));
        $fields += self::_passwordFields(
            $labelClass,
            $canPassword,
            (int)$this->obj->get('id'),
            $hasPassword,
            // The menu password is a separate store (PxeMenuPassword), not a
            // column of the entry, and a secret: it opts out (#2748).
            self::fogNoField()
        );

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        // Clone is a create, so only a holder of ipxe.create sees it
        // (#2254). It is emitted after Update: in a block container the
        // first float-end lands rightmost, so Update stays the rightmost
        // button and Clone sits beside it as the secondary.
        if (Authorization::can('ipxe.create')) {
            $buttons .= self::makeButton(
                'general-clone',
                _('Clone'),
                'btn btn-secondary float-end'
            );
        }
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger float-start'
        );

        self::$HookManager->processEvent(
            'IPXE_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Ipxe' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('ipxe', $rendered, $buttons);
    }
    /**
     * Actually updates the information.
     *
     * @return void
     */
    public function ipxeGeneralPost()
    {
        self::checkAuthAndCSRF();
        $ipxe = self::_postedName();
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $params = self::_postedParams();
        $options = trim(
            (string)filter_input(INPUT_POST, 'options')
        );
        $regmenu = trim(
            (string)filter_input(INPUT_POST, 'regmenu')
        );
        $default = isset($_POST['default']);
        $hotkey = isset($_POST['hotkey']);
        $keysequence = trim(
            (string)filter_input(INPUT_POST, 'keysequence')
        );
        $order = self::_postedOrder();
        $submenu = null !== filter_input(INPUT_POST, 'submenu');
        $parent = self::_postedParent();
        // A profile that owns this entry decides its name, params and boot
        // options.
        self::_refuseManagedEdit($this->obj, $ipxe, $params, $options);
        // The networks are checked with the rest, and written by editPost()
        // once the entry saved.
        $this->_networks = self::_postedNetworks($this->obj);
        $exists = (new PXEMenuOptionsManager())
            ->exists($ipxe);
        if ($this->obj->get('name') != $ipxe && $exists) {
            throw new \Exception(
                _('A menu entry already exists with this name!')
            );
        }
        $this->obj
            ->set('name', $ipxe)
            ->set('description', $description)
            ->set('params', $params)
            ->set('args', $options)
            ->set('regMenu', $regmenu)
            ->set('default', intval($default))
            ->set('hotkey', intval($hotkey))
            ->set('keysequence', $keysequence)
            ->set('order', $order)
            ->set('submenu', intval($submenu))
            ->set('parent', $parent)
            ->set('winpeID', self::_postedWinpe());
    }
    /**
     * Make this menu item the only default one.
     *
     * Runs after a successful save. Clearing the others first left the
     * menu with no default when the save then failed (GH-1830).
     *
     * @param PXEMenuOptions $item The saved menu item.
     *
     * @return void
     */
    private static function _makeSoleDefault(PXEMenuOptions $item)
    {
        $manager = $item->getManager();
        $manager->update(['default' => 1], '', ['default' => 0]);
        $manager->update(['id' => $item->get('id')], '', ['default' => 1]);
    }
    /**
     * The Display Order the add and edit forms posted.
     *
     * Blank is no order (NULL). Anything but a whole number from 0 up
     * throws, so the add and edit handlers answer 400 with the message.
     * PXEMenuOptions::save() holds the same rule for the REST routes. The
     * forms check here as well so a bad value is refused before the name
     * checks run, and the form reports it first.
     *
     * @throws \InvalidArgumentException When the value is not valid.
     *
     * @return int|null
     */
    private static function _postedOrder()
    {
        return PxeMenuOrder::parseOrder(
            filter_input(INPUT_POST, 'displayorder')
        );
    }
    /**
     * Every menu item, in display order.
     *
     * @return array
     */
    private static function _orderedMenus()
    {
        return PxeMenuOrder::sort(
            (array)Route::getList('pxemenuoptions', false, 'AND', 'id')
        );
    }
    /**
     * Every menu item's parent now.
     *
     * @return array item id => parent id, 0 for the top level
     */
    private static function _currentParents()
    {
        $parents = [];
        foreach (self::_orderedMenus() as $Menu) {
            $parents[(int)$Menu->id] = (int)($Menu->parent ?? 0);
        }
        return $parents;
    }
    /**
     * The page that sets the display order of the boot menu items.
     *
     * Gated on ipxe.edit for the view as well as the save
     * (Authorization::SUB_OVERRIDES): the page exists only to change the
     * order, so a role that cannot edit has nothing to do here.
     *
     * @return void
     */
    public function order()
    {
        $this->title = _('Boot Menu Order');
        $data = [];
        foreach (self::_orderedMenus() as $i => $Menu) {
            $order = PxeMenuOrder::orderOf($Menu);
            $data[] = [
                'id' => (int)$Menu->id,
                'pos' => $i + 1,
                'name' => (string)$Menu->name,
                'description' => (string)$Menu->description,
                // '' for none: the grid reads a null cell as a missing field.
                'order' => $order ?? '',
                // The tree (#2254): the script nests the rows by these.
                'parent' => (int)($Menu->parent ?? 0),
                'submenu' => (int)($Menu->submenu ?? 0)
            ];
        }
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'dragTitle' => _('Drag to reorder'),
            'moveUp' => _('Move up'),
            'moveDown' => _('Move down'),
            'moveIn' => _('Move into the submenu above'),
            'moveOut' => _('Move out of this submenu'),
            'empty' => _('There are no boot menu items.'),
            'saved' => _('Boot menu order saved!')
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo \Initiator::e(_('Boot Menu Order'));
        echo '</h4><br/>';
        echo \Initiator::e(
            _('Drag a row, or use the arrows, then save. A row dropped '
            . 'under a submenu goes into it, and a row dropped under '
            . 'another row joins that row\'s level. The side arrows move '
            . 'a row into the submenu above it or out of its submenu. '
            . 'Saving numbers the items 1, 2, 3 in the order shown, so '
            . 'items that shared a number no longer do.')
        );
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table id="ipxe-order-grid" class="table table-hover" '
            . 'data-rows="'
            . \Initiator::e((string)json_encode($data))
            . '" data-i18n="'
            . \Initiator::e((string)json_encode($i18n))
            . '"><thead><tr>';
        echo '<th>' . \Initiator::e(_('Move')) . '</th>';
        echo '<th>' . \Initiator::e(_('Position')) . '</th>';
        echo '<th>' . \Initiator::e(_('Name')) . '</th>';
        echo '<th>' . \Initiator::e(_('Description')) . '</th>';
        echo '<th>' . \Initiator::e(_('Display Order')) . '</th>';
        echo '</tr></thead><tbody></tbody></table>';
        echo self::makeButton(
            'ipxe-order-save',
            _('Save order'),
            'btn btn-primary float-end'
        );
        echo '</div></div>';
    }
    /**
     * Saves the display order the order page posts.
     *
     * The page posts the item ids in the order shown, and the parent of each
     * item (#2254). The items take the orders 1 to N in that order. Each is
     * saved through PXEMenuOptions::save(), so a drop that breaks a submenu
     * rule is refused with the model's message. All writes run in one
     * transaction, so a refusal or a failure leaves the old order whole.
     *
     * @return void
     */
    public function orderPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $serverFault = false;
        try {
            $posted = filter_input(
                INPUT_POST,
                'ids',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            );
            $current = array_map(
                function ($Menu) {
                    return (int)$Menu->id;
                },
                self::_orderedMenus()
            );
            $ids = PxeMenuOrder::parseIds($posted, $current);
            // The parent of each item (#2254). The server sets order and
            // parent through the model, so its rules refuse a bad drop.
            // One read of the stored parents, so both steps see the same.
            $stored = self::_currentParents();
            $parents = PxeMenuOrder::parseParents(
                filter_input(
                    INPUT_POST,
                    'parents',
                    FILTER_DEFAULT,
                    FILTER_REQUIRE_ARRAY
                ),
                $stored
            );
            $plan = PxeMenuOrder::plan($ids, $parents, $stored);
            // One transaction: a refused item rolls back the items before
            // it, so a refused save changes nothing.
            try {
                $warnings = self::$DB->transaction(
                    static function () use ($plan) {
                        return PXEMenuOptions::saveTree($plan);
                    }
                );
            } catch (\Throwable $e) {
                // A driver message names tables and columns: the page gets
                // the plain one.
                if ($e instanceof \PDOException) {
                    $serverFault = true;
                    throw new \Exception(_('Saving the order failed!'));
                }
                // A rule that refused the drop is the page's fault (400).
                // Any other failure of a write is the server's (500).
                if (!($e instanceof \InvalidArgumentException)) {
                    $serverFault = true;
                }
                throw $e;
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    // Warnings of moved items follow, as _withWarnings()
                    // does on the edit page. They do not block the save.
                    'msg' => trim(
                        _('Boot menu order saved!')
                        . ' ' . implode(' ', $warnings)
                    ),
                    'title' => _('Boot Menu Order Success')
                ]
            );
        } catch (\Exception $e) {
            $code = (
                $serverFault ?
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Boot Menu Order Fail')
                ]
            );
        }
        self::jsonSend($code, $msg);
    }
    /**
     * The clone success message, with the warnings the copy adds (#2254).
     *
     * The copy is not saved yet, so its row is built from the original and
     * the name cloneName() will give it. It does not block the clone. A
     * missing item has no copy: the build refuses it, so the message is plain.
     *
     * @param PXEMenuOptions $item The item to clone.
     *
     * @return string
     */
    private static function _cloneMessage(PXEMenuOptions $item)
    {
        $msg = _('Menu cloned!');
        try {
            $name = $item->cloneName();
        } catch (\Exception $e) {
            return $msg;
        }
        return self::_messageWithWarnings(
            $msg,
            (object)[
                'id' => 0,
                'name' => $name,
                'parent' => (int)$item->get('parent'),
                'params' => (string)$item->get('params'),
                'submenu' => (int)$item->get('submenu'),
            ]
        );
    }
    /**
     * When a field of the add and edit forms applies.
     *
     * The save refuses a default choice on a submenu or a child, and WinPE
     * media on a submenu. Those two stay on the screen while they hold a
     * value, and still post it: the save then refuses it, with the field there
     * to fix. Nothing is cleared for the user. The other two keep posting
     * while they are hidden.
     *
     * @param string $field default, winpe, params or keysequence
     *
     * @return string raw attribute text
     */
    private static function _appliesWhen($field)
    {
        switch ($field) {
            case 'default':
                return self::fieldWhen(
                    [
                        ['submenu' => 'unchecked', 'parentmenu' => ''],
                        ['isDefault' => 'checked']
                    ]
                );
            case 'winpe':
                return self::fieldWhen(
                    [
                        ['submenu' => 'unchecked'],
                        ['winpe' => ['not' => ['']]]
                    ]
                );
            case 'params':
                return self::fieldWhen(['submenu' => 'unchecked', 'winpe' => '']);
            default:
                return self::fieldWhen(['hotkey' => 'checked']);
        }
    }
    /**
     * The params textarea attribute that carries the script editor's text.
     *
     * fog.ipxe.script.js reads it to label the check panel (#2260). The JSON
     * is escaped for the attribute; jQuery's data() decodes it.
     *
     * @return string
     */
    private static function _scriptEditorAttr()
    {
        $i18n = [
            'none' => _('No problems found.'),
            'errors' => _('Errors: %d'),
            'warnings' => _('Warnings: %d'),
            'previous' => _('Previous problem'),
            'next' => _('Next problem'),
            'gotoLine' => _('Go to line %d'),
            'firstLine' => _('First definition, line %d'),
            'failed' => _('The script check could not run.'),
            // The replacements a warning suggests, each with a Copy button.
            'fixLine' => _('Recommended line:'),
            'fixAddress' => _('Address only, keeps this line\'s arguments and handlers:'),
            'copy' => _('Copy'),
            'copied' => _('Copied'),
            'copyFailed' => _('Copy failed: select the text and copy it'),
            // The box that confirms a password check kept in the script.
            'keepLegacy' => self::_keepLegacyLabel(),
        ];
        return 'data-i18n="' . \Initiator::e((string)json_encode($i18n)) . '"';
    }
    /**
     * Checks the script as it is typed. POST only (#2260).
     *
     * The dispatcher resolves the sub to a bare method before it adds the
     * Post suffix, so this method has to exist. The permission is ipxe.view
     * (Authorization::SUB_OVERRIDES).
     *
     * @return void
     */
    public function checkscript()
    {
        self::methodNotAllowed();
    }
    /**
     * Answers the label and goto check for the posted params (#2260).
     *
     * The script editor calls this while the administrator types, and lists
     * the errors and warnings with their lines. The labels the rest of the
     * screen defines count, as on save: the stored items, without the one
     * being edited, plus that item with its posted name and parent. The item
     * id comes in the POST body as ownid, not as the page id, so the add
     * page can call this too. Nothing is written.
     *
     * @return never
     */
    public function checkscriptPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $ownID = (int)filter_input(
            INPUT_POST,
            'ownid',
            FILTER_VALIDATE_INT
        );
        $parent = (int)self::_postedParent();
        // A checkbox: set when it is posted at all, as on save.
        $submenu = null !== filter_input(INPUT_POST, 'submenu');
        $items = self::_plannedScreen(
            (array)Route::getList('pxemenuoptions'),
            (object)[
                'id' => $ownID,
                'name' => self::_postedName(),
                'parent' => $parent,
                'params' => '',
                'submenu' => (int)$submenu,
            ],
            $ownID
        );
        // Not trimmed, unlike on save: a trim drops leading blank lines, and
        // the line numbers would then not match the lines on screen.
        $script = (string)filter_input(INPUT_POST, 'params');
        $result = IpxeScriptCheck::check(
            $script,
            IpxeScriptCheck::labelsOnScreen($items, $parent, $ownID)
        );
        // A password check left in the script while the menu password is on
        // (#2260). The editor posts newpassword when the password field has
        // a value, never the value itself.
        // The same gate the save runs, so the two agree.
        $legacy = self::_legacyPasswordFound(
            $ownID,
            $script,
            $submenu,
            null !== filter_input(INPUT_POST, 'newpassword')
        );
        $result['warnings'] = array_merge($result['warnings'], $legacy);
        // Whether the save would ask for the keep box: the editor shows the
        // box only then (#2260).
        $result['confirm'] = (bool)self::_undecidedLegacyPassword(
            $ownID,
            $script,
            $legacy
        );
        // A submenu's params are never emitted, so the save shows it no
        // warnings (IpxeScriptCheck::_warningsByItem()). Its errors still
        // block the save, so they stay.
        if ($submenu) {
            $result['warnings'] = [];
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_OK,
            (string)json_encode($result)
        );
    }
    /**
     * Clone this menu item. POST only.
     *
     * The dispatcher resolves the sub to a bare method before it adds the
     * Post suffix, so this method has to exist (FOGPagePost::methodNotAllowed()).
     * The permission is ipxe.create (Authorization::SUB_OVERRIDES).
     *
     * @return void
     */
    public function clonemenu()
    {
        self::methodNotAllowed();
    }
    /**
     * Saves a copy of this menu item and answers with it (#2254).
     *
     * @return void
     */
    public function clonemenuPost()
    {
        $this->handleAddPost(
            'Ipxe',
            'IPXE_ADD',
            self::_cloneMessage($this->obj),
            _('iPXE Menu Create Success'),
            _('iPXE Menu Create Fail'),
            function (&$serverFault) {
                try {
                    // The model copies the password too, or removes the
                    // copy and refuses: a clone is never open (#2254).
                    return $this->obj->cloneItem(
                        (int)self::$FOGUser->get('id')
                    );
                } catch (\InvalidArgumentException $e) {
                    throw $e;
                } catch (\Exception $e) {
                    $serverFault = true;
                    throw $e;
                }
            }
        );
    }
    /**
     * Edit this menu item.
     *
     * @return void
     */
    public function edit()
    {
        $tabData = [];

        $tabData[] = [
            'name' => _('General'),
            'id' => 'ipxe-general',
            'generator' => function () {
                $this->ipxeGeneral();
            }
        ];
        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Submit save/update the menu item.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'Ipxe',
            'IPXE_EDIT',
            self::_withWarnings(
                _('Menu updated!'),
                (int)$this->obj->get('id')
            ),
            _('Menu Update Success'),
            _('Menu Update Fail'),
            function (&$serverFault) {
                global $tab;
                // Checked before anything is saved, as in addPost().
                $password = self::_postedPassword();
                // A password check kept in the script needs the box (#2260).
                self::_confirmLegacyPassword((int)$this->obj->get('id'));
                switch ($tab) {
                    case 'ipxe-general':
                        $this->ipxeGeneralPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Menu update failed!'));
                }
                self::_applyPassword((int)$this->obj->get('id'), $password);
                $this->_applyNetworks((int)$this->obj->get('id'));
                if ($this->obj->get('default')) {
                    self::_makeSoleDefault($this->obj);
                }
            }
        );
    }
    /**
     * The import page title (#2272). The generic one names the class.
     *
     * @return string
     */
    protected function importTitle(): string
    {
        return _('Import iPXE Menu Items');
    }
    /**
     * The import needs a header row, so the page has no header box.
     *
     * @return bool
     */
    protected function importHeaderOption(): bool
    {
        return false;
    }
    /**
     * The file format the iPXE import takes.
     *
     * @return string
     */
    protected function importFormatNote(): string
    {
        return _('The file must be an iPXE menu export, CSV with a header row or JSON.');
    }
    /**
     * Reads the rows of an uploaded CSV or JSON file (#2272).
     *
     * Unlike the generic import, the CSV must have a header row, because a
     * menu item names its parent and an order of columns would be a guess.
     * The CSV row number counts the header as row 1, as a spreadsheet shows
     * it. The JSON row #1 is the first object. A file is JSON by
     * FOGPage::isJsonImport().
     *
     * @param resource $fh  The open file, past any BOM (openImportUpload()).
     * @param string   $ext The extension of the uploaded name.
     *
     * @throws \Exception When no row can be read from the file, or when the
     *                    header has no name column.
     *
     * @return array ['header' => string[], 'rows' => array[], 'errors' =>
     *               string[]]: the lowercase columns, row number => column =>
     *               text, and row number => message for a row that cannot be
     *               read.
     */
    protected static function readImportRows($fh, string $ext): array
    {
        $header = [];
        $rows = [];
        $errors = [];
        if (self::isJsonImport($fh, $ext)) {
            // "ipxe" is the type the export writes. Files exported before
            // that say "pxemenuoptions" (#2276).
            list($header, $positional, $errors) = self::parseJsonImport(
                (string)stream_get_contents($fh),
                ['ipxe', 'pxemenuoptions']
            );
            foreach ($positional as $n => $cells) {
                $rows[$n] = [];
                foreach ($cells as $idx => $value) {
                    $rows[$n][$header[$idx]] = $value;
                }
            }
        } else {
            $first = fgetcsv($fh, 0, ',');
            if (false === $first) {
                throw new \Exception(_('The file has no rows to import.'));
            }
            foreach ($first as $idx => $cell) {
                $cell = strtolower(trim((string)$cell));
                if ('' !== $cell && !in_array($cell, $header, true)) {
                    $header[$idx] = $cell;
                }
            }
            $n = 1;
            while (false !== ($data = fgetcsv($fh, 0, ','))) {
                $n++;
                // A blank line reads as one null cell.
                if ([null] === $data) {
                    continue;
                }
                if (count($data) > count($first)) {
                    $errors[$n] = _('The row has more cells than the header.');
                    $rows[$n] = [];
                    continue;
                }
                $rows[$n] = [];
                foreach ($header as $idx => $col) {
                    $rows[$n][$col] = isset($data[$idx]) ? (string)$data[$idx] : '';
                }
            }
            if ([] === $rows) {
                throw new \Exception(_('The file has no rows to import.'));
            }
        }
        if (!in_array('name', $header, true)) {
            throw new \Exception(
                sprintf(_('Header is missing the required "%s" column'), 'name')
            );
        }
        return [
            'header' => array_values($header),
            'rows' => $rows,
            'errors' => $errors,
        ];
    }
    /**
     * Imports menu items from CSV or JSON text, all or nothing (#2272).
     *
     * The generic import writes row by row and cannot name a parent. This one
     * checks the whole file first (IpxeImport::plan()) and writes nothing when
     * a row has an error. Otherwise it creates the items in one transaction,
     * a submenu before the items inside it, each through
     * PXEMenuOptions::save(), so the model rules apply. A refusal rolls back
     * the whole import. A name that is on the server is skipped. The password
     * of an item is never imported.
     *
     * The same text-in, result-out shape as FOGPage::importText(), which this
     * replaces for the iPXE menu. FOGPage::importPost() reads the upload and
     * calls it, and so does the REST API for POST /pxemenuoptions/import
     * (#2279).
     *
     * @param string $text   The file contents.
     * @param bool   $isJson True for a JSON document, false for a CSV.
     *
     * @return array [int $httpStatus, array $body]
     */
    public function importText(string $text, bool $isJson, bool $remote = false): array
    {
        $serverFault = false;
        try {
            $fh = self::importStream($text);
            try {
                $read = self::readImportRows($fh, $isJson ? 'json' : 'csv');
            } finally {
                fclose($fh);
            }
            // The server now: name => id, submenu flag and depth, and the
            // default. The depth is how many submenus hold the item, bounded
            // at MAX_DEPTH like PXEMenuOptions::ancestors().
            $stored = (array)Route::getList('pxemenuoptions');
            $parentOf = [];
            foreach ($stored as $item) {
                $parentOf[(int)$item->id] = (int)($item->parent ?? 0);
            }
            $existing = [];
            $hasDefault = false;
            foreach ($stored as $item) {
                $depth = 0;
                $up = (int)($item->parent ?? 0);
                while ($up > 0 && $depth < PXEMenuOptions::MAX_DEPTH) {
                    $depth++;
                    $up = $parentOf[$up] ?? 0;
                }
                $existing[(string)$item->name] = [
                    'id' => (int)$item->id,
                    'submenu' => (int)($item->submenu ?? 0),
                    'depth' => $depth,
                ];
                $hasDefault = $hasDefault || (int)($item->default ?? 0) > 0;
            }
            $plan = IpxeImport::plan(
                $read['rows'],
                $read['header'],
                $existing,
                $hasDefault,
                $read['errors']
            );
            if (count($plan['errors']) > 0) {
                throw new \InvalidArgumentException(
                    implode("\n", $plan['errors'])
                );
            }
            $current = null;
            $ids = [];
            $gotos = [];
            try {
                // One transaction: a refusal rolls back every item before it.
                self::$DB->transaction(
                    function () use ($plan, $read, $stored, &$current, &$ids, &$gotos) {
                        $after = $stored;
                        foreach ($plan['plan'] as $step) {
                            $current = $step;
                            $parent = $step['parentRow'] > 0
                                ? $ids[$step['parentRow']]
                                : $step['parentID'];
                            $new = new PXEMenuOptions();
                            foreach ($step['fields'] as $field => $value) {
                                $new->set($field, $value);
                            }
                            $new->set('name', $step['name']);
                            if ($parent > 0) {
                                $new->set('parent', $parent);
                            }
                            if (!$new->save()) {
                                throw new \Exception(_('Add menu failed!'));
                            }
                            $ids[$step['row']] = (int)$new->get('id');
                            // The hook the generic import fires per item.
                            // Here 'data' is keyed by column name, not by
                            // position: this import always has a header.
                            $rowValues = $read['rows'][$step['row']];
                            self::$HookManager->processEvent(
                                'PXEMENUOPTIONS_IMPORT',
                                [
                                    'data' => &$rowValues,
                                    'PXEMenuOptions' => &$new
                                ]
                            );
                            $after[] = (object)[
                                'id' => $ids[$step['row']],
                                'name' => $step['name'],
                                'parent' => $parent,
                                'params' => $step['fields']['params'],
                                'submenu' => $step['fields']['submenu'],
                            ];
                        }
                        $current = null;
                        // The goto warnings the edit form shows, for every
                        // new item.
                        $gotos = IpxeScriptCheck::changeWarnings(
                            $stored,
                            $after,
                            array_values($ids)
                        );
                    }
                );
            } catch (\Throwable $e) {
                $where = null === $current ? '' : sprintf(
                    _('Row #%d: %s: '),
                    $current['row'],
                    $current['name']
                );
                // A driver message names tables and columns: the page gets
                // the plain one.
                if ($e instanceof \PDOException) {
                    $serverFault = true;
                    throw new \Exception(
                        $where . _('The import failed. Nothing was imported.')
                    );
                }
                if (!($e instanceof \InvalidArgumentException)) {
                    $serverFault = true;
                }
                throw new \Exception($where . self::errorSentence($e));
            }
            $warnings = array_merge($plan['warnings'], $gotos);
            $lines = [
                sprintf(_('%d menu items imported.'), count($ids))
            ];
            // A skipped name is a warning: the file did not all land.
            if (count($plan['skipped']) > 0) {
                $lines[] = sprintf(
                    _('Skipped, already on this server: %s'),
                    implode(', ', $plan['skipped'])
                );
            }
            // The plan's warnings and skips, and the goto warnings the
            // writes found.
            $warned = $plan['warned'] || count($gotos) > 0;
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'IMPORT_SUCCESS';
            $body = [
                $warned ? 'warning' : 'msg' => implode(
                    "\n",
                    array_merge($lines, $warnings)
                ),
                'title' => $warned
                    ? _('Import Succeeded With Warnings')
                    : _('Import Succeeded'),
            ];
        } catch (\Exception $e) {
            list($code, $body) = self::importFailure($e, $serverFault);
            $hook = 'IMPORT_FAILED';
        }
        return [$code, $body];
    }
    /**
     * The Deleted Menu Items list: iPXE menu items that were deleted and can
     * be restored (#2445).
     *
     * Same shape as BootPinManagement::index(): a registerTable() grid fed by ajax, with
     * client-side paging, and a confirm modal of its own for the permanent
     * delete. The sub is gated on ipxe.view by GLOBAL_SUB_OVERRIDES. A
     * restore needs ipxe.create and a permanent delete needs ipxe.delete, and
     * each Post method checks that again.
     *
     * @return void
     */
    public function recentlydeleted()
    {
        // "Deleted Menu Items", not "Recently Deleted": the page holds iPXE
        // menu items only, and #3034 keeps the broader name for a recycle bin
        // that covers every record.
        $this->title = _('Deleted Menu Items');

        if (!Authorization::can('ipxe.view')) {
            echo $this->_box(
                _('Deleted Menu Items'),
                '<p>' . _('You do not have permission to view deleted iPXE menu items.')
                . '</p>',
                ['color' => 'warning']
            );
            return;
        }

        $this->headerData = [
            _('Name'),
            _('Type'),
            _('Original ID'),
            _('Deleted by'),
            _('Deleted at'),
            _('Password'),
            _('Networks')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];

        // Both act on the ticked rows, so both are on the left.
        $buttons = '';
        if (Authorization::can('ipxe.delete')) {
            $buttons .= self::makeButton(
                'recentlyDeletedPurge',
                _('Delete permanently'),
                'btn btn-danger float-start'
            );
        }
        if (Authorization::can('ipxe.create')) {
            $buttons .= self::makeButton(
                'recentlyDeletedRestore',
                _('Restore selected'),
                'btn btn-secondary float-start'
            );
        }

        $modals = '';
        if (Authorization::can('ipxe.delete')) {
            $modals .= self::makeModal(
                'recentlyDeletedPurgeModal',
                _('Confirm delete'),
                '<p>' . _('The selected items are removed for good. This cannot be undone.')
                . '</p>',
                self::makeButton(
                    'closeRecentlyDeletedPurgeModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmRecentlyDeletedPurge',
                    _('Delete {0} {node}'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }

        echo $this->_box(
            _('Deleted Menu Items'),
            '<p>'
            . _('Deleted iPXE menu items stay here for the number of days '
                . 'in FOG_RECYCLEBIN_RETENTION_DAYS (default 30). '
                . 'Restoring an item does not restore files.')
            . '</p>'
            . $this->process(
                12,
                'dataTable',
                $buttons,
                'display table table-bordered table-striped'
            ),
            ['footer' => $modals]
        );
    }
    /**
     * Dispatch anchor for sub=recentlydeletedlist. See _postOnlyRefusal().
     *
     * A read, so it answers a GET with the same rows.
     *
     * @return void
     */
    public function recentlydeletedlist()
    {
        $this->recentlydeletedlistPost();
    }
    /**
     * Dispatch anchor for sub=recentlydeletedrestore. See _postOnlyRefusal().
     *
     * @return void
     */
    public function recentlydeletedrestore()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Restore Failed')
            ]
        );
    }
    /**
     * Dispatch anchor for sub=recentlydeletedpurge. See _postOnlyRefusal().
     *
     * @return void
     */
    public function recentlydeletedpurge()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Delete Failed')
            ]
        );
    }
    /**
     * The Deleted Menu Items grid's rows, as DataTables JSON.
     *
     * Never the snapshot: the password hash stays on the server. A row says
     * only whether a password and networks were set.
     *
     * @return void
     */
    public function recentlydeletedlistPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('ipxe.view')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to view deleted iPXE menu items.'),
                    'title' => _('Deleted Menu Items Failed')
                ]
            );
        }

        $rows = [];
        foreach (RecycleBin::listMenus() as $item) {
            $rows[] = [
                'id' => $item['id'],
                // The grid escapes this text (fog.ipxe.recentlydeleted.js):
                // a menu item is named by whoever made it.
                'name' => $item['name'],
                'type' => _('iPXE menu item'),
                'objectID' => $item['objectID'],
                'deletedBy' => '' !== $item['deletedBy']
                    ? $item['deletedBy']
                    : _('Unknown'),
                // Storage zone in the table; shown in the viewer's zone.
                'deletedAt' => self::formatTime(
                    $item['deletedAt'],
                    'Y-m-d H:i:s'
                ),
                'password' => $item['hasPassword'] ? _('Yes') : _('No'),
                'networks' => $item['hasNetworks'] ? _('Yes') : _('No')
            ];
        }

        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'draw' => (int)filter_input(INPUT_POST, 'draw') ?: 0,
                    'recordsTotal' => count($rows),
                    'recordsFiltered' => count($rows),
                    'data' => $rows
                ]
            )
        );
    }
    /**
     * Restores every selected item and says what happened to each.
     *
     * Shaped as remitems[] so the shared grid helpers can drive it. Each
     * item answers on its own: a refusal for one does not stop the rest.
     *
     * @return void
     */
    public function recentlydeletedrestorePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('ipxe.create')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to restore iPXE menu items.'),
                    'title' => _('Restore Failed')
                ]
            );
        }

        $messages = [];
        $restored = 0;
        // Parents first, so a submenu and its items restore in one batch.
        foreach (RecycleBin::restoreOrder(self::postedRemItems()) as $doID) {
            $result = RecycleBin::restore($doID);
            $messages[] = $result['message'];
            if ($result['ok']) {
                $restored++;
            }
        }
        $text = implode("\n", $messages);
        if (count($messages) < 1) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('Select at least one item to restore.'),
                    'title' => _('Restore Failed')
                ]
            );
        }
        if ($restored < 1) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['error' => $text, 'title' => _('Restore Failed')]
            );
        }
        // Some refused: a warning, so the toast does not read as all done.
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            $restored < count($messages)
                ? ['warning' => $text, 'title' => _('Restore Partly Done')]
                : ['msg' => $text, 'title' => _('Restored')]
        );
    }
    /**
     * Removes every selected item from the bin for good.
     *
     * @return void
     */
    public function recentlydeletedpurgePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('ipxe.delete')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to delete iPXE menu items.'),
                    'title' => _('Delete Failed')
                ]
            );
        }

        $purged = 0;
        $failed = 0;
        foreach (self::postedRemItems() as $doID) {
            $result = RecycleBin::purge($doID);
            if (null === $result) {
                $failed++;
            } elseif ($result) {
                $purged++;
            }
        }

        // An item that is still there must not read as gone or as deleted.
        if ($failed > 0) {
            $this->_jsonExit(
                $purged > 0
                    ? HTTPResponseCodes::HTTP_SUCCESS
                    : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                $purged > 0
                    ? [
                        'warning' => sprintf(
                            _('%1$d item(s) deleted permanently. FOG could not delete %2$d item(s). The FOG error log has the cause.'),
                            $purged,
                            $failed
                        ),
                        'title' => _('Delete Partly Done')
                    ]
                    : [
                        'error' => sprintf(
                            _('Nothing was deleted. FOG could not delete %d item(s). The FOG error log has the cause.'),
                            $failed
                        ),
                        'title' => _('Delete Failed')
                    ]
            );
        }
        // Nothing purged is not a success: the toast must not read as done.
        if ($purged < 1) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('Nothing was deleted. The items may already be gone.'),
                    'title' => _('Delete Failed')
                ]
            );
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(_('%d item(s) deleted permanently.'), $purged),
                'title' => _('Deleted Menu Items')
            ]
        );
    }
}
