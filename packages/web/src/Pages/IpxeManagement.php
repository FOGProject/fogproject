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

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Boot\IpxeScriptCheck;
use FOG\Items\PXEMenuOptions;
use FOG\Items\PxeMenuPassword;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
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
            _('Hot Key')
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
                $params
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
                $default ? 'checked' : ''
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
                $keysequence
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
     *
     * @return array label => field
     */
    private static function _passwordFields($labelClass, $canEdit, $menuID, $isSet)
    {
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
        );
        $help = _('A password the technician types at the iPXE menu before '
            . 'this item opens. Leave it empty to keep the current one. '
            . 'A password protects only a boot over HTTPS.');
        if ($menuID > 0) {
            $field .= '<p class="form-text" id="menu-password-status"'
                . ' data-set="' . \Initiator::e(_('A password is set.')) . '"'
                . ' data-none="' . \Initiator::e(_('No password is set.')) . '">'
                . \Initiator::e(
                    $isSet ? _('A password is set.') : _('No password is set.')
                )
                . '</p>';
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
     *
     * @return array label => field
     */
    private static function _submenuFields($labelClass, $submenu, $parent, $selfID)
    {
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
                $submenu ? 'checked' : ''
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
            . 'class="form-control" autocomplete="off">'
            . $options
            . '</select>'
        ];
    }
    /**
     * The Display Order input and its help text (add and edit forms).
     *
     * @param string $order The order to show, '' for none.
     *
     * @return string
     */
    private static function _orderInput($order)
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
            [[_('Create New Ipxe Menu'), $rendered]],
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
        return self::_messageWithWarnings(
            $msg,
            (object)[
                'id' => (int)$ownID,
                'name' => self::_postedName(),
                'parent' => (int)self::_postedParent(),
                'params' => self::_postedParams(),
                'submenu' => null !== filter_input(INPUT_POST, 'submenu') ? 1 : 0,
            ],
            $ownID
        );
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
        $after = [];
        foreach ($before as $stored) {
            if ((int)$ownID < 1 || (int)$stored->id !== (int)$ownID) {
                $after[] = $stored;
            }
        }
        $after[] = $row;
        return trim(
            $msg . ' ' . implode(
                ' ',
                IpxeScriptCheck::changeWarnings($before, $after, $ownID)
            )
        );
    }
    /**
     * The params the form posted, trimmed.
     *
     * @return string
     */
    private static function _postedParams()
    {
        return trim((string)filter_input(INPUT_POST, 'params'));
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
                    ->set('parent', $parent);
                if (!$iPXE->save()) {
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
     * Refuses a change to the name or params of a managed menu entry.
     *
     * @param PXEMenuOptions $item   the stored entry
     * @param string         $name   the name the form posted
     * @param string         $params the params the form posted
     *
     * @throws \Exception when a registration profile owns the entry and the
     *                    form changes its name or params
     *
     * @return void
     */
    private static function _refuseManagedEdit(
        PXEMenuOptions $item,
        $name,
        $params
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
        ) {
            throw new \Exception(
                self::_managedNote(reset($owners))
                . '. '
                . _('Change the name and params on the profile.')
            );
        }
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
                self::_managedNote(reset($owners))
                . '. '
                . _(
                    'Delete the profile, or clear its '
                    . '"Manage iPXE menu entry" box, instead.'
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
            try {
                self::_refuseManagedDelete([(int)$this->obj->get('id')]);
            } catch (\Exception $e) {
                self::checkAuthAndCSRF();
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
        // A registration profile that owns this entry keeps its name and
        // params, so the form shows the stored values read-only.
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
        if ($managed) {
            $ipxe = (string)$this->obj->get('name');
            $params = (string)$this->obj->get('params');
        }
        $options = (
            filter_input(INPUT_POST, 'options') ?:
            ($this->obj->get('args') ?: '')
        );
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
                '',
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
                '',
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
                $default ? 'checked' : ''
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
                $keysequence
            ),
            self::makeLabel(
                $labelClass,
                'displayorder',
                _('Display Order')
            ) => self::_orderInput($order)
        ];
        $fields += self::_submenuFields(
            $labelClass,
            null !== filter_input(INPUT_POST, 'submenu') ?: (bool)$this->obj->get('submenu'),
            (string)(
                filter_input(INPUT_POST, 'parentmenu') ?:
                ($this->obj->get('parent') ?: '')
            ),
            (int)$this->obj->get('id')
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
            $hasPassword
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
        // Posts the form with clearpassword, which removes the password.
        // Hidden while the item has none; the page script shows it again
        // after a password is set.
        if ($canPassword) {
            $buttons .= self::makeButton(
                'clear-menu-password',
                _('Remove password'),
                'btn btn-danger float-start',
                $hasPassword ? '' : 'style="display:none"'
            );
        }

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
        // A profile that owns this entry decides its name and params.
        self::_refuseManagedEdit($this->obj, $ipxe, $params);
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
            ->set('parent', $parent);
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
            $db = self::$DB->link();
            // One transaction: a refused item rolls back the items before
            // it, so a refused save changes nothing.
            $db->beginTransaction();
            try {
                $warnings = PXEMenuOptions::saveTree($plan);
                $db->commit();
            } catch (\Throwable $e) {
                // rollBack() throws when the server already ended the
                // transaction, which is the same end state.
                try {
                    $db->rollBack();
                } catch (\PDOException $ignored) {
                    // No transaction left to roll back.
                }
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
                    $copy = $this->obj->cloneItem();
                    // The password is in its own table, so the row copy does
                    // not carry it. A copy of a protected item must not be
                    // open: copy the hash, and if that fails, remove the copy
                    // and refuse. has() is true when the store cannot be
                    // read, so an unreadable store refuses too (#2254).
                    $fromID = (int)$this->obj->get('id');
                    if (PxeMenuPassword::has($fromID)
                        && !PxeMenuPassword::copy(
                            $fromID,
                            (int)$copy->get('id'),
                            (int)self::$FOGUser->get('id')
                        )
                    ) {
                        $copy->destroy();
                        throw new \Exception(
                            _('Copying the password failed, so the clone was removed.')
                        );
                    }
                    return $copy;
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
                switch ($tab) {
                    case 'ipxe-general':
                        $this->ipxeGeneralPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Menu update failed!'));
                }
                self::_applyPassword((int)$this->obj->get('id'), $password);
                if ($this->obj->get('default')) {
                    self::_makeSoleDefault($this->obj);
                }
            }
        );
    }
}
