<?php
/**
 * User management page.
 *
 * PHP version 7.4+
 *
 * @category UserManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\ServerFault;
use FOG\Items\APIToken;
use FOG\Items\OAuthClient;
use FOG\Items\Site;
use FOG\Items\User;
use FOG\Managers\APITokenManager;
use FOG\Managers\OAuthClientManager;
use FOG\Managers\UserManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\OpenAPI;
use FOG\Util\PasswordPolicy;
use FOG\Util\TokenIssueForm;

/**
 * User management page.
 *
 * @category UserManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UserManagement extends FOGPage
{
    /**
     * The node this works off of.
     *
     * @var string
     */
    public $node = 'user';
    /**
     * What a username may look like on the add and edit forms.
     *
     * One copy, because the browser and the server both enforce it: the
     * forms render it into beRegexTo and the POST handlers preg_match it.
     * "@" is allowed so that an email address can be a username. Identity
     * providers commonly send one as the username claim.
     *
     * @var string
     */
    const USERNAME_REGEX = '(?=^.{3,50}$)^(?!.*[_\s\-\.]{2,})[A-Za-z\d][\w\s\-\.@]*[A-Za-z\d]$';
    /**
     * Initializes the user class.
     *
     * @param string $name The name to load this as.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('User Management');
        parent::__construct($this->name);
        $this->headerData = [
            _('Username'),
            _('Friendly Name'),
            _('API?'),
            // Separate from API? rather than folded into it: they are
            // independent flags and every combination is real. API? is
            // whether fog-user-token works for this account; this is
            // whether the account can sign in at all. An account can be
            // API-only with API? off -- a service account reachable only
            // through an issued Bearer token -- and collapsing the two into
            // one cell would make that state unreadable.
            _('API Only?'),
            // Whether the account may be used at all (#3158 U5a).
            _('Enabled?')
        ];
        $this->attributes = [
            [],
            [],
            ['width' => 22],
            ['width' => 22],
            ['width' => 22]
        ];
        $types = [];
        self::$HookManager->processEvent(
            'USER_TYPES_FILTER',
            ['types' => &$types]
        );
        return $this;
    }
    /**
     * Builds the create-form fields (shared by add() and addModal()).
     *
     * @return array
     */
    protected function _addFields()
    {
        $user = filter_input(INPUT_POST, 'user');
        $display = filter_input(INPUT_POST, 'display');

        $labelClass = 'col-sm-3 col-form-label';
        // An API-only account takes no password, so nothing of one posts.
        $takesPassword = ['apionly' => 'unchecked'];
        $passwordWhen = self::fieldWhen($takesPassword, [], $takesPassword);

        $fields = [
            self::makeLabel(
                $labelClass,
                'user',
                _('User Name')
            ) => self::makeInput(
                'form-control username-input',
                'user',
                _('User Name'),
                'text',
                'user',
                $user,
                true,
                false,
                3,
                50,
                'beRegexTo="'
                . self::USERNAME_REGEX . '"'
                . ' requirements="'
                . _('Username must begin with 2 numbers or letters.')
                . ' '
                . _('Username must end with a number or letter.')
                . ' '
                . _('You may use _, ., -, @, or a space between.')
                . ' '
                . _('It must be between 3 and 50 characters.')
                . '"'
            ),
            self::makeLabel(
                $labelClass,
                'display',
                _('Friendly Name')
            ) => self::makeInput(
                'form-control userdisplay-input',
                'display',
                _('Friendly Name'),
                'text',
                'display',
                $display,
                false,
                false
            ),
            self::makeLabel(
                $labelClass,
                'password',
                _('User Password')
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control password1-input',
                'password',
                _('User Password'),
                'password',
                'password',
                '',
                true,
                false,
                (int)self::getSetting(PasswordPolicy::MIN_LENGTH),
                -1,
                'beRegexTo="'
                . self::getSetting(PasswordPolicy::PATTERN)
                . '" requirements="'
                . _(self::getSetting(PasswordPolicy::HELP))
                . '"'
                . $passwordWhen
            )
            . '</div>',
            self::makeLabel(
                $labelClass,
                'password_name',
                _('User Password')
                . '<br/>('
                . _('confirm')
                . ')'
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control password2-input',
                'password_name',
                _('User Password'),
                'password',
                'password_name',
                '',
                true,
                false,
                -1,
                -1,
                'beEqualTo="password"' . $passwordWhen
            )
            . '</div>',
            self::makeLabel(
                $labelClass,
                'apienabled',
                _('User API Enable')
                . '<br/>('
                . _('legacy fog-user-token header and HTTP Basic; not '
                    . 'needed for fog_ bearer tokens')
                . ')'
            ) => self::makeInput(
                'apienabled-input',
                'apienabled',
                '',
                'checkbox',
                'apienabled',
                '',
                false,
                false,
                -1,
                -1,
                (isset($_POST['apienabled']) ? 'checked' : '')
            ),
            /*
             * Offered at creation, not only on edit, because the account
             * this exists for is created for the purpose: an unattended
             * integration that wants roles and a token and never a browser.
             * Creating it interactive and then turning the sign-in off is
             * the same end state reached through a window in which the
             * password chosen here is a working login nobody is watching.
             *
             * Ticking this hides and disables the password fields above (their
             * fieldWhen() rule) and addPost() generates an unusable random one instead. It is
             * NOT left blank: uPass is NOT NULL, and User::set() bcrypts
             * whatever it is handed -- so an empty string becomes a VALID
             * hash OF the empty string, which password_verify('', ...)
             * accepts. Storing that would leave the account one unticked box
             * away from a blank-password login. The flag is the policy; the
             * random password is the backstop behind it.
             */
            self::makeLabel(
                $labelClass,
                'apionly',
                _('API Only Account')
                . '<br/>('
                . _('a service account: it may hold API tokens and can '
                    . 'never sign in to this interface')
                . ')'
            ) => self::makeInput(
                'apionly-input',
                'apionly',
                '',
                'checkbox',
                'apionly',
                '',
                false,
                false,
                -1,
                -1,
                (isset($_POST['apionly']) ? 'checked' : '')
            )
            // Shown when the box is ticked, in place of the password rows
            // that then hide. Says where the credential
            // actually comes from, because the answer is not on this form:
            // tokens are issued from the user's API tab or FOG
            // Configuration -> API Tokens, after the account exists.
            . '<div class="form-text d-none" id="apionly-password-note"'
            . self::fieldWhen(['apionly' => 'checked']) . '>'
            . _('No password is needed. Issue this account a token from its '
                . 'API tab, or from FOG Configuration &rarr; API Tokens, '
                . 'once it has been created.')
            . '</div>'
        ];

        // A user created into no site at all sees nothing, so this one
        // matters more than the group/usergroup equivalents.
        return self::fastmerge($fields, self::siteAddField($labelClass));
    }
    /**
     * Page to enable creating a new user.
     *
     * @return void
     */
    public function add()
    {
        $this->renderAddForm(
            'user',
            _('Create New User'),
            'USER_ADD_FIELDS',
            'User'
        );
    }
    /**
     * Page to enable creating a new user.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'user',
            'USER_ADD_FIELDS',
            'User'
        );
    }
    /**
     * Actually create the new user.
     *
     * @return void
     */
    public function addPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('USER_ADD_POST');
        $userPat = '/' . self::USERNAME_REGEX . '/';
        $userErr =  _('Username must begin with 2 numbers or letters.')
            . ' '
            . _('Username must end with a number or letter.')
            . ' '
            . _('You may use _, ., -, @, or a space between.')
            . ' '
            . _('It must be between 3 and 50 characters.');
        $user = strtolower(
            trim(
                (string)filter_input(INPUT_POST, 'user')
            )
        );
        // Cast before trim(). The API-only toggle DISABLES this field, and a
        // disabled input is not submitted at all -- so filter_input() answers
        // null here, which is a PHP 8.1 deprecation straight into trim() (the
        // null-to-internal-param class), invisible on a distro php.ini that
        // hides deprecations.
        $password = trim(
            (string)filter_input(INPUT_POST, 'password')
        );
        $friendly = trim(
            (string)filter_input(INPUT_POST, 'display')
        );
        $apien = (int)isset($_POST['apienabled']);
        $apionly = (int)isset($_POST['apionly']);
        $token = self::createSecToken();

        /*
         * An API-only account is not asked for a password -- the form hides
         * the fields -- so one is generated here and never shown to anybody.
         *
         * It is NOT left empty. User::set() bcrypts whatever it is given, so
         * ''; would be stored as a perfectly valid hash of the empty string
         * and password_verify('', $hash) would return true. isAPIOnly()
         * refuses the sign-in either way, but that leaves the account one
         * unticked box away from a blank-password login by somebody who
         * later decides the service account should be interactive after all.
         * 256 bits of CSPRNG output cannot be typed back in.
         */
        // A generated password is not held to the rules (#2514): nobody
        // chose it, and a pattern that requires an uppercase letter would
        // refuse hex.
        $generated = $apionly && '' === $password;
        if ($generated) {
            $password = bin2hex(random_bytes(32));
        }

        $serverFault = false;
        $User = null;
        try {
            if (!preg_match($userPat, $user)) {
                throw new \Exception($userErr);
            }
            $policyError = $generated ? null : PasswordPolicy::error($password);
            if (null !== $policyError) {
                throw new \Exception($policyError);
            }
            // The confirm field is required while the account takes a
            // password. It is not a column, so no model rule can name it.
            if (!$apionly
                && '' === trim((string)filter_input(INPUT_POST, 'password_name'))
            ) {
                throw new \Exception(_('Confirm the password.'));
            }
            $exists = (new UserManager())
                ->exists($user);
            if ($exists) {
                throw new \Exception(
                    _('A username already exists with this name!')
                );
            }
            // Before the insert, so a refused post creates nothing.
            $this->assertPostedSiteAllowed('user');
            $User = (new User())
                ->set('name', $user)
                ->set('password', $password)
                ->set('display', $friendly)
                ->set('api', $apien)
                ->set('apionly', $apionly)
                ->set('type', 0)
                ->set('token', $token);
            $this->saveNewWithSite('user', $User, _('Add user failed!'));
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'USER_ADD_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => trim(_('User added!') . ' ' . Site::unsitedNote()),
                    'title' => _('User Create Success'),
                    'id' => $User->get('id')
                ]
            );
        } catch (\Exception $e) {
            // A failed site write in siteAddPost is the server's fault.
            if ($e instanceof ServerFault) {
                $serverFault = true;
            }
            // Code 403 is a refusal (a site the user may not manage).
            $code = self::failureCode($e, $serverFault);
            $hook = 'USER_ADD_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('User Create Fail')
                ]
            );
        }
        $args = [
            'User' => &$User,
            'hook' => &$hook,
            'code' => &$code,
            'msg' => &$msg,
            'serverFault' => &$serverFault
        ];
        self::$HookManager->processEvent($hook, $args);
        // The Create New window on a Site page reads the new id from here.
        $msg = self::attachCreatedObject($msg, $User);
        $this->jsonSend($code, $msg);
    }
    /**
     * User general div element.
     *
     * @return void
     */
    public function userGeneral()
    {
        $user = (
            filter_input(INPUT_POST, 'user') ?:
            $this->obj->get('name')
        );

        $display = (
            filter_input(INPUT_POST, 'display') ?:
            $this->obj->get('display')
        );

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'user',
                _('User Name')
            ) => self::makeInput(
                'form-control username-input',
                'user',
                _('User Name'),
                'text',
                'user',
                $user,
                true,
                false,
                3,
                50,
                'beRegexTo="'
                . self::USERNAME_REGEX . '"'
                . ' requirements="'
                . _('Username must begin with 2 numbers or letters.')
                . ' '
                . _('Username must end with a number or letter.')
                . ' '
                . _('You may use _, ., -, @, or a space between.')
                . ' '
                . _('It must be between 3 and 50 characters.')
                . '"'
                . self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'display',
                _('Friendly Name')
            ) => self::makeInput(
                'form-control userdisplay-input',
                'display',
                _('Friendly Name'),
                'text',
                'display',
                $display,
                false,
                false,
                -1,
                -1,
                self::fogField('display')
            )
        ];

        /*
         * Whether the account may be used at all (#3158 U5a).
         *
         * Shown as Enabled, the state somebody looks for, and stored as
         * users.uDisabled, so the value is inverted before it is written and
         * the input opts out of the field match (fogNoField()). Your own
         * account shows the box ticked and locked: User::save() refuses to
         * disable it, and userGeneralPost() does not write it for you.
         */
        $isSelf = $this->_isSelf();
        $fields[self::makeLabel(
            $labelClass,
            'enabled',
            _('Enabled')
            . '<br/>('
            . (
                $isSelf
                ? _('you cannot disable your own account')
                : _('a disabled account cannot sign in or use the API')
            )
            . ')'
        )] = self::makeInput(
            'enabled-input',
            'enabled',
            '',
            'checkbox',
            'enabled',
            '',
            false,
            false,
            -1,
            -1,
            ($this->obj->isDisabled() ? '' : ' checked')
                . ($isSelf ? ' disabled' : '')
                . self::fogNoField()
        );

        /*
         * Whether this account may sign in at all.
         *
         * Editable here rather than read-only like the auth source below,
         * because unlike an auth source this IS a plain two-state
         * administrative decision with no external system behind it, and
         * both directions are safe to expose: setting it is guarded by
         * User::save(), clearing it only ever gives a sign-in back.
         *
         * A password is not offered alongside it and the Password tab
         * disappears while it is set (see edit()), so there is no way to
         * arrive at "I set them a password" for an account that could never
         * use one.
         */
        $fields[self::makeLabel(
            $labelClass,
            'apionly',
            _('API Only Account')
            . '<br/>('
            . _('a service account: it may hold API tokens and can never '
                . 'sign in to this interface')
            . ')'
        )] = self::makeInput(
            'apionly-input',
            'apionly',
            '',
            'checkbox',
            'apionly',
            '',
            false,
            false,
            -1,
            -1,
            ($this->obj->isAPIOnly() ? ' checked' : '')
                . self::fogField('apionly')
        );

        /*
         * Where this account authenticates, read-only.
         *
         * Shown because of what it takes AWAY: an account with an auth
         * source has no Password tab (see edit()), and without this field
         * the tab is simply missing with nothing on the page to explain
         * why. Read-only rather than editable -- clearing it hands the
         * account back to local password login, which is an auth decision
         * and not a text box.
         */
        $authSource = trim((string)$this->obj->get('authsource'));
        if ('' !== $authSource) {
            $fields[self::makeLabel(
                $labelClass,
                'authsource',
                _('Signs In With')
            )] = self::makeInput(
                'form-control',
                'authsource',
                '',
                'text',
                'authsource',
                $authSource,
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true
            );
            /*
             * Hand the account back to FOG's own password.
             *
             * Until this existed the only way to do it was a REST call or
             * a hand-written UPDATE, which is a bad place to be standing
             * when the reason you want it is that the directory is down.
             *
             * A checkbox that takes effect on Update, rather than a button
             * of its own: it is two deliberate acts, it reuses the form's
             * CSRF and its existing handler, and it is undone by not
             * pressing Update. User::save() permits the clear -- it is the
             * recovery direction the break-glass guard exists to keep open
             * -- so nothing here can reduce the number of administrators
             * able to sign in without a directory.
             *
             * The warning is not boilerplate. Whether the account can
             * still sign in through its provider afterward depends on how
             * that provider works, and core cannot tell which kind this is:
             * a provider that vouches through USER_LOGGING_IN (LDAP) is
             * refused once the stamp is gone, because passwordValidate()
             * honors that vouching ONLY for stamped accounts -- that
             * restriction is what stops a plugin authenticating a local
             * account. A provider that establishes the session itself
             * (OIDC) never reaches passwordValidate() and is unaffected.
             * So the safe instruction is the same either way: set a
             * password immediately.
             */
            $fields[self::makeLabel(
                $labelClass,
                'returnlocal',
                _('Return To Local Login')
                . '<br/>('
                . sprintf(
                    _('lets this account use a FOG password again; sign-in through %s may stop working, so set a password straight afterward'),
                    \Initiator::e($authSource)
                )
                . ')'
            )] = self::makeInput(
                'returnlocal-input',
                'returnlocal',
                '',
                'checkbox',
                'returnlocal',
                '',
                false,
                false,
                -1,
                -1,
                (isset($_POST['returnlocal']) ? ' checked' : '')
                    . self::fogField('authsource')
            );
        }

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
            'USER_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'User' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderGeneralForm('user', $rendered, $buttons);
    }
    /**
     * User General Post
     *
     * @return void
     */
    public function userGeneralPost()
    {
        self::checkAuthAndCSRF();
        $userPat = '/' . self::USERNAME_REGEX . '/';
        $userErr =  _('Username must begin with 2 numbers or letters.')
            . ' '
            . _('Username must end with a number or letter.')
            . ' '
            . _('You may use _, ., -, @, or a space between.')
            . ' '
            . _('It must be between 3 and 50 characters.');
        $user = strtolower(
            trim(
                (string)filter_input(INPUT_POST, 'user')
            )
        );
        $display = trim(
            (string)filter_input(INPUT_POST, 'display')
        );
        if (!preg_match($userPat, $user)) {
            throw new \Exception($userErr);
        }
        // Pass this account's own id, so the check cannot find this row.
        // The name is lowercased above and uName compares case-insensitively,
        // so a mixed-case name such as an IdP's "Rahman@Example.com" matched
        // itself, and no save of that account could succeed.
        $exists = (new UserManager())
            ->exists($user, $this->obj->get('id'));
        if ($user != $this->obj->get('name')
            && $exists
        ) {
            throw new \Exception(
                _('A user already exists with this name')
            );
        }
        $this->obj
            ->set('name', $user)
            ->set('display', $display)
            /*
             * Set from presence, like every other checkbox on this form.
             * Both directions run on every Update, which is what makes the
             * box able to clear the flag as well as set it -- and the
             * refusal that protects the last interactive administrator
             * lives in User::save(), so it applies to the REST and CSV
             * paths identically rather than only to this one.
             */
            ->set('apionly', (int)isset($_POST['apionly']));
        /*
         * The Enabled box, inverted into users.uDisabled (#3158 U5a). Not
         * for your own account: its box is locked and posts nothing, so
         * reading that as "untick" would disable you. User::save() refuses
         * that anyway, and the last enabled administrator, whatever the
         * path.
         */
        if (!$this->_isSelf()) {
            $this->obj->set('disabled', isset($_POST['enabled']) ? 0 : 1);
        }

        /*
         * Return the account to FOG's own password, if asked.
         *
         * Only ever clears. There is no path here that SETS an auth source
         * -- writing one takes local password login away from an account,
         * which is the direction that can lock an install out of itself,
         * and it is not something a general-details form should be able to
         * do as a side effect. Clearing is the recovery direction and
         * User::save() lets it through unconditionally.
         *
         * Guarded on there being one to clear so an unrelated Update on a
         * local account cannot mark the field dirty.
         */
        if (isset($_POST['returnlocal'])
            && '' !== trim((string)$this->obj->get('authsource'))
        ) {
            $this->obj->set('authsource', '');
        }
    }
    /**
     * Change password div element.
     *
     * @return void
     */
    public function userChangePW()
    {
        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'password',
                _('User Password')
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control password1-input',
                'password',
                _('User Password'),
                'password',
                'password',
                '',
                true,
                false,
                (int)self::getSetting(PasswordPolicy::MIN_LENGTH),
                -1,
                'beRegexTo="'
                . self::getSetting(PasswordPolicy::PATTERN)
                . '" requirements="'
                . _(self::getSetting(PasswordPolicy::HELP))
                . '"'
                . self::fogNoField()
            )
            . '</div>',
            self::makeLabel(
                $labelClass,
                'password_name',
                _('User Password')
                . '<br/>('
                . _('confirm')
                . ')'
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control password2-input',
                'password_name',
                _('User Password'),
                'password',
                'password_name',
                '',
                true,
                false,
                -1,
                -1,
                'beEqualTo="password"' . self::fogNoField()
            )
            . '</div>'
        ];

        $buttons = self::makeButton(
            'changepw-send',
            _('Update'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'USER_CHANGEPW_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'User' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            'user-changepw-form',
            self::makeTabUpdateURL(
                'user-changepw',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * User change password post.
     *
     * @return void
     */
    public function userChangePWPost()
    {
        self::checkAuthAndCSRF();
        /*
         * The tab is not rendered for this account (see edit()), so this
         * refusal is what makes that removal mean something rather than
         * merely look like it: the tab-update URL is guessable and a stale
         * page left open still holds the form.
         *
         * It is not a security boundary -- a password stored here would be
         * inert either way, because passwordValidate() refuses a local
         * credential for an account with an auth source. It is an honesty
         * one. Silently accepting the write is how an admin comes to
         * believe a directory account has a working local password.
         */
        $authSource = trim((string)$this->obj->get('authsource'));
        if ('' !== $authSource) {
            throw new \Exception(
                sprintf(
                    _('%s signs in through %s, so a password stored here would never be accepted. Clear the authentication source first.'),
                    $this->obj->get('name'),
                    $authSource
                )
            );
        }
        $password = trim(
            (string)filter_input(INPUT_POST, 'password')
        );
        // The browser checks the rules too, but a direct post skips it.
        $policyError = PasswordPolicy::error($password);
        if (null !== $policyError) {
            throw new \Exception($policyError);
        }
        $this->obj
            ->set('password', $password);
    }
    /**
     * API div element.
     *
     * @return void
     */
    public function userAPI()
    {
        $apienabled = (
            isset($_POST['apienabled']) ?
            ' checked' :
            (
                $this->obj->get('api') ?
                ' checked' :
                ''
            )
        );
        // Write-only (#2776): the stored token never reaches the page
        // source. The input renders empty, and an empty post keeps it.
        $tokenPlaceholder = '' !== (string)$this->obj->get('token')
            ? _('Unchanged - use Reset Token to replace')
            : _('User API Token');
        if (!$this->_mayHandToken()) {
            $tokenPlaceholder = _('Only a user with full access can set the token of another user');
        }

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'apienabled',
                _('User API Enable')
                . '<br/>('
                . _('legacy fog-user-token header and HTTP Basic; not '
                    . 'needed for fog_ bearer tokens')
                . ')'
            ) => self::makeInput(
                'apienabled-input',
                'apienabled',
                '',
                'checkbox',
                'apienabled',
                '',
                false,
                false,
                -1,
                -1,
                $apienabled . self::fogField('api')
            ) . $this->_apiOffNote(),
            self::makeLabel(
                $labelClass,
                'apitoken',
                _('User API Token')
            ) => '<div class="input-group">'
            . self::makeInput(
                'form-control token',
                'apitoken',
                $tokenPlaceholder,
                'text',
                'apitoken',
                '',
                false,
                false,
                -1,
                -1,
                self::fogField('token'),
                true,
                false
            )
            // Hidden from a caller the save would refuse (userAPIPost()).
            . ($this->_mayHandToken() ? self::makeButton(
                'resettoken',
                _('Reset Token'),
                'btn btn-warning resettoken'
            ) : '')
            . '</div>'
        ];

        $buttons = self::makeButton(
            'api-send',
            _('Update'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'USER_API_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'User' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            'user-api-form',
            self::makeTabUpdateURL(
                'user-api',
                $this->obj->get('id')
            ),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
        $this->_userBearerTokens();
        $this->_userOAuthClients();
    }
    /**
     * Says who keeps the API access of a user off (#4226). A local account
     * with no sign-in to blame gets no text. A local account can also be linked
     * to an identity provider, and then a sign-in can turn its access off.
     *
     * Only with a listener for USER_API_LIMIT: an older sign-in plugin has
     * none, and it still writes its own setting at each sign-in.
     *
     * @return string the markup, '' when there is nothing to say
     */
    private function _apiOffNote()
    {
        $bySignIn = User::API_OFF_BY_SIGN_IN === $this->obj->get('apiOffBy');
        $source = trim((string)$this->obj->get('authsource'));
        if ($this->obj->get('api')
            || (!$bySignIn && '' === $source)
            || !self::$HookManager->hasListeners('USER_API_LIMIT')
        ) {
            return '';
        }
        return '<div class="form-text" id="api-off-note">'
            . (
                $bySignIn
                ? _('A sign-in keeps API access off: the directory does not allow it, or did not answer. A later sign-in can turn it on. To keep it off, turn it on and off again, and click Update each time.')
                : _('API access is off, and no sign-in turns it on, also when "Allow API" is on. To give it, turn it on here.')
            )
            . '</div>';
    }
    /**
     * What the sign-in plugins say about API access that was just turned on:
     * the next sign-in can turn it off again (#4226).
     *
     * @param User $user the user, already saved
     *
     * @return string[] the sentences, none when no plugin has one
     */
    private function _apiLimitNotes(User $user)
    {
        $notes = [];
        try {
            self::$HookManager->processEvent(
                'USER_API_LIMIT',
                [
                    'User' => &$user,
                    'notes' => &$notes
                ]
            );
        } catch (\Throwable $e) {
            // The user is saved, so a listener that fails says nothing.
            self::logFault('USER_API_LIMIT: ' . $e->getMessage());
        }
        return array_filter((array)$notes, 'is_string');
    }
    /**
     * Whether the account on this page is the one signed in (#3158 U5a).
     *
     * The Enabled box's render and its post must agree on this, so both ask
     * here.
     *
     * @return bool
     */
    private function _isSelf()
    {
        return (int)$this->obj->get('id') === (int)self::$FOGUser->get('id');
    }
    /**
     * The Bearer token card: issue, list, disable and delete APITokens.
     *
     * A SEPARATE card from the one above, deliberately. The field above is
     * users.uAPIToken -- write-only, stored as a hash (#3169), sent as
     * fog-user-token beside fog-api-token. These are ADR 0027 tokens, and
     * the only thing Authorization: Bearer accepts.
     * Two credentials with different properties should not share a card and
     * read as one setting.
     *
     * @return void
     */
    private function _userBearerTokens()
    {
        $uid = (int)$this->obj->get('id');

        // Gated on apitoken.*, NOT on the user.edit that got us to this
        // page. Otherwise the central pane's permissions are decorative:
        // anyone who could edit a user could delete their credentials from
        // here regardless of holding apitoken.delete.
        if (!Authorization::can('apitoken.view')) {
            return;
        }
        $mayEdit = Authorization::can('apitoken.edit');
        $mayCreate = Authorization::can('apitoken.create');
        $mayDelete = Authorization::can('apitoken.delete');

        // A DATATABLE, like every other list in FOG, and like the central
        // pane. This was a hand-built <table> of checkboxes posted through
        // the tab form: no sorting, no search, and a shape that exists
        // nowhere else in the UI. An account with thirty integrations was
        // unreadable and there was no way to act on a subset.
        //
        // The whole card is now AJAX rather than a form. That removes the
        // hidden tokenaction=manage discriminator and _userBearerTokensPost()
        // with it -- both existed only because this card shared a POST
        // target with the legacy uAPIToken card above, which is exactly the
        // arrangement that made an absent checkbox read as "unticked" and
        // risked wiping uAPIToken as a side effect of touching a Bearer
        // token (the GH-987 defect class). Nothing shares a target now.
        //
        // Its own table id, not 'dataTable': the user edit page already
        // carries association grids on other tabs, and registerTable()
        // passes `retrieve: true` to DataTables -- a second init on a
        // duplicate id would silently hand back the FIRST table's instance.
        $body = '<p>'
            . _('Sent as an Authorization: Bearer header, on its own '
                . '&mdash; no fog-api-token header is needed alongside it. '
                . 'Each token acts with this user\'s roles.')
            . '</p>';

        $buttons = '';
        if ($mayDelete) {
            $buttons .= self::makeButton(
                'apitoken-delete-selected',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
        }
        if ($mayEdit) {
            $buttons .= self::makeActionGroup([
                ['id' => 'apitoken-enable-selected', 'text' => _('Enable selected')],
                ['id' => 'apitoken-disable-selected', 'text' => _('Disable selected')]
            ], 'left');
        }
        if ($mayCreate) {
            $buttons .= self::makeButton(
                'issuetoken',
                _('Issue Token'),
                'btn btn-primary float-end'
            );
        }

        $table = '<table id="user-apitoken-table" '
            . 'class="display table table-bordered table-striped">';
        $table .= '<thead><tr class="header">'
            . '<th>' . _('Name') . '</th>'
            . '<th>' . _('Created') . '</th>'
            . '<th>' . _('Created By') . '</th>'
            . '<th>' . _('Last Used') . '</th>'
            . '<th>' . _('Scope') . '</th>'
            . '<th>' . _('Expires') . '</th>'
            . '<th width="22">' . _('Enabled') . '</th>'
            . '</tr></thead><tbody></tbody></table>';

        $modals = '';
        if ($mayCreate) {
            $issueBody = '<div class="row mb-3">';
            $issueBody .= self::makeLabel(
                'col-sm-3 col-form-label',
                'newtokenname',
                _('Name')
                . '<br/>('
                . _('what this token is for')
                . ')'
            );
            $issueBody .= '<div class="col-sm-9">'
                . self::makeInput(
                    'form-control',
                    'newtokenname',
                    _('e.g. nightly inventory script'),
                    'text',
                    'newtokenname',
                    '',
                    true,
                    false,
                    1,
                    255
                )
                . '</div>';
            $issueBody .= '</div>';
            // Access mode, the Custom permission grid and the expiry date.
            $issueBody .= TokenIssueForm::fields(
                (int)$this->obj->get('id'),
                (int)self::$FOGUser->get('id')
            );
            $issueBody .= '<p class="form-text mb-0">'
                . _('Required, and unique for this account &mdash; it is the '
                    . 'only thing that tells one token from another when it '
                    . 'comes time to revoke one.')
                . '</p>';

            $modals .= self::makeModal(
                'userIssueTokenModal',
                _('Issue a Bearer token'),
                $issueBody,
                self::makeButton(
                    'closeUserIssueModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmUserIssueToken',
                    _('Issue Token'),
                    'btn btn-primary float-end'
                ),
                '',
                'primary',
                'modal-xl'
            );

            // The plaintext reaches the browser once, in the reply to the
            // click that created it. It is not carried in the session and
            // not re-rendered on any later page load, so a back button, a
            // refresh, or a second admin opening the same user cannot
            // surface it. Its own modal rather than an inline alert because
            // it has to be DISMISSED: closing it is the moment the grid
            // reloads, and a banner nobody closes leaves a credential on
            // screen behind whatever happens next.
            $freshBody = '<p>'
                . _('This is the only time it will be shown. FOG stores only '
                    . 'a hash of it and cannot show it again. If you lose it, '
                    . 'delete this token and issue another.')
                . '</p>'
                . '<input type="text" class="form-control" readonly '
                . 'id="apitoken-fresh-value"/>'
                . '<p class="mt-2 mb-0"><code>Authorization: Bearer '
                . '<span id="apitoken-fresh-header"></span></code></p>';
            $modals .= self::makeModal(
                'userFreshTokenModal',
                _('Copy this token now'),
                $freshBody,
                self::makeButton(
                    'closeUserFreshToken',
                    _('Done'),
                    'btn btn-primary float-end',
                    'data-bs-dismiss="modal"'
                ),
                '',
                'success'
            );
        }
        if ($mayDelete) {
            // The confirm dialog $.deleteSelected opens before every delete.
            // Without it $.confirmDelete calls modal('show') on an empty
            // jQuery set: nothing opens, nothing is deleted, nothing is
            // logged.
            //
            // Its OWN id, not the shared 'deleteModal'. This page already
            // renders one of those -- the one that deletes the account --
            // and reusing the id put two of them in the DOM: the confirm
            // helper resolved the account's, so the confirm read "delete
            // this user", and its deleteConfirmButton.off('click') tore the
            // General tab's delete-user handler off for the rest of the
            // page's life.
            $modals .= self::makeModal(
                'apitokenDeleteModal',
                _('Confirm delete'),
                '<p>' . _('This cannot be undone.') . '</p>',
                self::makeButton(
                    'closeAPITokenDeleteModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmAPITokenDelete',
                    _('Delete {0} {node}'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }

        echo '<div class="card">';
        echo '<div class="card-header">' . _('Bearer API Tokens') . '</div>';
        echo '<div class="card-body">';
        echo $body;
        echo $table;
        echo self::actionBox($buttons);
        echo '</div>';
        echo '</div>';
        echo $modals;
    }
    /**
     * The OAuth clients card: create, list, enable, disable, rotate, delete.
     *
     * Its own card beside the Bearer token card (ADR 0054 D6), and its own
     * endpoints, gated on oauthclient.* and not on the user.edit that reaches
     * the page. UI only: there is no REST class for a client, so one API
     * credential cannot mint another through the API.
     *
     * @return void
     */
    private function _userOAuthClients()
    {
        if (!Authorization::can('oauthclient.view')) {
            return;
        }
        $mayEdit = Authorization::can('oauthclient.edit');
        $mayCreate = Authorization::can('oauthclient.create');
        $mayDelete = Authorization::can('oauthclient.delete');

        $body = '<p>'
            // The URL is the v1 document's server base plus /oauth/token,
            // so it is right when the webroot is not /fog/.
            . sprintf(
                _('A machine client exchanges its client ID and secret for a '
                    . 'short-lived Bearer token at %s. '
                    . 'Each token acts with this user\'s roles, limited to the '
                    . 'permissions listed here.'),
                \Initiator::e(OpenAPI::tokenUrl())
            )
            . '</p>';
        if (!$this->obj->isAPIOnly()) {
            $body .= '<p class="text-warning">'
                . _('Clients can be created only for an API-only user, and '
                    . 'clients of a user who is no longer API-only stop '
                    . 'working.')
                . '</p>';
        }

        $buttons = '';
        if ($mayDelete) {
            $buttons .= self::makeButton(
                'oauthclient-delete-selected',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
        }
        if ($mayEdit) {
            // Amber: the old secret stops working at once.
            $buttons .= self::makeButton(
                'oauthclient-rotate-selected',
                _('Rotate secret'),
                'btn btn-warning float-start'
            );
            $buttons .= self::makeActionGroup([
                ['id' => 'oauthclient-enable-selected', 'text' => _('Enable selected')],
                ['id' => 'oauthclient-disable-selected', 'text' => _('Disable selected')]
            ], 'left');
        }
        if ($mayCreate) {
            $buttons .= self::makeButton(
                'oauthclient-create',
                _('Create Client'),
                'btn btn-primary float-end'
            );
        }

        $table = '<table id="user-oauthclient-table" '
            . 'class="display table table-bordered table-striped">';
        $table .= '<thead><tr class="header">'
            . '<th>' . _('Name') . '</th>'
            . '<th>' . _('Client ID') . '</th>'
            . '<th>' . _('Scope') . '</th>'
            . '<th>' . _('Created') . '</th>'
            . '<th>' . _('Created By') . '</th>'
            . '<th>' . _('Last Used') . '</th>'
            . '<th width="22">' . _('Enabled') . '</th>'
            . '</tr></thead><tbody></tbody></table>';

        $modals = '';
        if ($mayCreate) {
            $createBody = '<div class="row mb-3">';
            $createBody .= self::makeLabel(
                'col-sm-3 col-form-label',
                'newclientname',
                _('Name') . '<br/>(' . _('what this client is for') . ')'
            );
            $createBody .= '<div class="col-sm-9">'
                . self::makeInput(
                    'form-control',
                    'newclientname',
                    _('e.g. nightly inventory script'),
                    'text',
                    'newclientname',
                    '',
                    true,
                    false,
                    1,
                    255
                )
                . '</div></div>';
            $createBody .= '<div class="row mb-3">';
            $createBody .= self::makeLabel(
                'col-sm-3 col-form-label',
                'newclientmode-full',
                _('Access')
            );
            $createBody .= '<div class="col-sm-9">';
            $createBody .= TokenIssueForm::accessRadios(
                'newclientmode',
                [
                    TokenIssueForm::MODE_FULL
                        => _('Everything this client can hold'),
                    TokenIssueForm::MODE_READONLY => _('Read-only'),
                    TokenIssueForm::MODE_CUSTOM => _('Custom')
                ]
            );
            $createBody .= '<small class="form-text text-muted d-block">'
                . _('Everything this client can hold: every permission this '
                    . 'user and you both hold, except managing users, user '
                    . 'groups, roles, API tokens and OAuth clients. It is '
                    . 'saved as a list, so a permission added later, for '
                    . 'example by a plugin, is not included. Read-only keeps '
                    . 'only the view permissions. Custom keeps the '
                    . 'permissions you pick. The agent.* scopes are for '
                    . 'tokens only: a token needs one to mint an agent '
                    . 'enrollment token, decide an enrollment, or revoke '
                    . 'an agent credential. host.* does not include them.')
                . '</small></div></div>';
            $createBody .= '<div class="row mb-3 d-none" '
                . 'id="newclientscopes-row"'
                . self::fieldWhen(['newclientmode-custom' => 'checked']) . '>';
            // The grid is wide, so it takes a row of its own.
            $createBody .= '<div class="col-12">'
                . '<div class="form-label fw-bold">'
                . \Initiator::e(_('Permissions')) . '</div>'
                . TokenIssueForm::scopeMatrix(
                    'newclientscopes',
                    'newclientscopes[]',
                    TokenIssueForm::clientScopeChoices(),
                    APIToken::heldScopes(
                        (int)$this->obj->get('id'),
                        (int)self::$FOGUser->get('id'),
                        true
                    )
                )
                . '</div></div>';
            $modals .= self::makeModal(
                'userOAuthCreateModal',
                _('Create an OAuth client'),
                $createBody,
                self::makeButton(
                    'closeUserOAuthCreateModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmUserOAuthCreate',
                    _('Create Client'),
                    'btn btn-primary float-end'
                ),
                '',
                'primary',
                'modal-xl'
            );
        }
        if ($mayCreate || $mayEdit) {
            // Shown once, for create and for rotate. The secret is hashed
            // at rest and cannot be read again.
            $freshBody = '<p>'
                . _('This is the only time the secret will be shown. FOG '
                    . 'stores only a hash of it. If you lose it, rotate the '
                    . 'secret.')
                . '</p>'
                // The third value a client needs (#2942). Same source as
                // the card intro, so it holds for a webroot other than
                // /fog/. Rendered here, not by the JS: it never changes.
                . '<label for="oauthclient-fresh-url">' . _('Token URL')
                . '</label>'
                . '<input type="text" class="form-control mb-2" readonly '
                . 'id="oauthclient-fresh-url" value="'
                . \Initiator::e(OpenAPI::tokenUrl()) . '"/>'
                . '<label for="oauthclient-fresh-id">' . _('Client ID')
                . '</label>'
                . '<input type="text" class="form-control mb-2" readonly '
                . 'id="oauthclient-fresh-id"/>'
                . '<label for="oauthclient-fresh-secret">' . _('Client secret')
                . '</label>'
                . '<input type="text" class="form-control" readonly '
                . 'id="oauthclient-fresh-secret"/>';
            $modals .= self::makeModal(
                'userOAuthFreshModal',
                _('Copy this secret now'),
                $freshBody,
                self::makeButton(
                    'closeUserOAuthFresh',
                    _('Done'),
                    'btn btn-primary float-end',
                    'data-bs-dismiss="modal"'
                ),
                '',
                'success'
            );
        }
        if ($mayEdit) {
            $modals .= self::makeModal(
                'oauthClientRotateModal',
                _('Confirm rotate'),
                '<p>'
                . _('The old secret stops working at once, and every token '
                    . 'this client already holds is disabled.')
                . '</p>',
                self::makeButton(
                    'closeOAuthClientRotateModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmOAuthClientRotate',
                    _('Rotate secret'),
                    'btn btn-warning float-end'
                ),
                '',
                'warning'
            );
        }
        if ($mayDelete) {
            // Its own id, for the reason the token card's is: the shared
            // deleteModal deletes the account.
            $modals .= self::makeModal(
                'oauthClientDeleteModal',
                _('Confirm delete'),
                '<p>'
                . _('This cannot be undone. Every token the client issued '
                    . 'is deleted with it.')
                . '</p>',
                self::makeButton(
                    'closeOAuthClientDeleteModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmOAuthClientDelete',
                    _('Delete {0} {node}'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }

        echo '<div class="card">';
        echo '<div class="card-header">' . _('OAuth Clients') . '</div>';
        echo '<div class="card-body">';
        echo $body;
        echo $table;
        echo self::actionBox($buttons);
        echo '</div>';
        echo '</div>';
        echo $modals;
    }
    /**
     * This user's OAuth clients, as DataTables JSON.
     *
     * @return void
     */
    public function userOAuthClientList()
    {
        $this->userOAuthClientListPost();
    }
    /**
     * @return void
     */
    public function userOAuthClientListPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('oauthclient.view')) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to view OAuth clients.')
            );
        }
        $rows = [];
        if ($this->_oauthUserInScope()) {
            foreach (
                (new OAuthClientManager())
                    ->forUser((int)$this->obj->get('id')) as $client
            ) {
                $scopes = $client->scopes();
                $rows[] = [
                    'id' => (int)$client->get('id'),
                    'name' => (string)$client->get('name'),
                    'clientID' => (string)$client->get('clientID'),
                    'scopes' => implode(', ', $scopes),
                    'createdTime' => (string)$client->get('createdTime'),
                    'createdBy' => (string)$client->get('createdBy'),
                    'lastUsed' => '' === trim((string)$client->get('lastUsed'))
                        ? _('Never')
                        : (string)$client->get('lastUsed'),
                    'enabled' => (int)$client->get('enabled') > 0 ? 1 : 0
                ];
            }
        }
        self::jsonSend(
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
     * Creates a client and returns its id and secret, once.
     *
     * @return void
     */
    public function userOAuthClientCreate()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userOAuthClientCreatePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (Authorization::refuses('oauthclient.create')) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to create OAuth clients.')
            );
        }
        if (!$this->_oauthUserInScope()) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to manage this user.')
            );
        }
        $name = trim((string)filter_input(INPUT_POST, 'newclientname'));
        if ('' === $name) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                _('Give the client a name saying what it is for.')
            );
        }
        // A client for ANOTHER user hands its secret holder that user's
        // reach, so their permissions and sites must be inside the actor's.
        // Refused before any write, and before the scope list is computed
        // from the target's permissions, so a caller outside the rule gets
        // the 403 and the DENIED row, not a 400. Self and a '*' holder pass.
        $denial = TokenIssueForm::subsetDenial(
            (int)self::$FOGUser->get('id'),
            (int)$this->obj->get('id'),
            Audit::OAUTH_CLIENT_CREATED,
            (string)$this->obj->get('name'),
            'oauthclient.create'
        );
        if ('' !== $denial) {
            self::_oauthRefuse(HTTPResponseCodes::HTTP_FORBIDDEN, $denial);
        }
        $picked = filter_input(
            INPUT_POST,
            'newclientscopes',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $resolved = TokenIssueForm::clientScopesFor(
            (int)$this->obj->get('id'),
            trim((string)filter_input(INPUT_POST, 'newclientmode')),
            is_array($picked) ? $picked : [],
            (int)self::$FOGUser->get('id')
        );
        if (isset($resolved['error'])) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                $resolved['error']
            );
        }
        $scopes = $resolved['scopes'];
        $made = OAuthClient::create(
            (int)$this->obj->get('id'),
            $name,
            $scopes,
            (int)self::$FOGUser->get('id')
        );
        if (OAuthClient::NOT_API_ONLY === $made) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                _('Clients can be created only for an API-only user.')
            );
        }
        if (APIToken::SCOPE_EXCLUDED === $made) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                _('A client cannot hold a permission that manages users, '
                    . 'user groups, roles, API tokens or OAuth clients.')
            );
        }
        $refusal = TokenIssueForm::refusal($made);
        if (null !== $refusal) {
            self::_oauthRefuse(HTTPResponseCodes::HTTP_BAD_REQUEST, $refusal);
        }
        if (!is_array($made)) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                _('Could not create the client!')
            );
        }
        // The secret is in this response and nowhere else.
        self::jsonSend(
            HTTPResponseCodes::HTTP_CREATED,
            json_encode(
                [
                    'msg' => _('OAuth client created!'),
                    'title' => _('OAuth Client Created'),
                    'clientID' => $made['clientID'],
                    'secret' => $made['secret']
                ]
            )
        );
    }
    /**
     * Enables or disables the selected clients.
     *
     * @return void
     */
    public function userOAuthClientEnable()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userOAuthClientEnablePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (Authorization::refuses('oauthclient.edit')) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to change OAuth clients.')
            );
        }
        $enabled = (int)filter_input(INPUT_POST, 'enabled') === 1;
        $changed = 0;
        $clients = $this->_oauthPosted();
        // Disabling hands nothing over; enabling follows the issuer rule.
        if ($enabled) {
            $this->_oauthAssertMayHandOver($clients, Audit::OAUTH_CLIENT_ENABLED);
        }
        foreach ($clients as $client) {
            if ($client->setEnabled($enabled)) {
                $changed++;
            }
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'msg' => sprintf(
                        $enabled
                            ? _('%d client(s) enabled.')
                            : _('%d client(s) disabled.'),
                        $changed
                    ),
                    'title' => _('OAuth Clients Updated')
                ]
            )
        );
    }
    /**
     * Replaces one client's secret and returns the new one, once.
     *
     * @return void
     */
    public function userOAuthClientRotate()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userOAuthClientRotatePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (Authorization::refuses('oauthclient.edit')) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to change OAuth clients.')
            );
        }
        $clients = $this->_oauthPosted();
        if (1 !== count($clients)) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                _('Select one client to rotate.')
            );
        }
        $this->_oauthAssertMayHandOver($clients, Audit::OAUTH_CLIENT_ROTATED);
        $secret = $clients[0]->rotate();
        if (!is_string($secret)) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                _('Could not rotate the secret!')
            );
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'msg' => _('Secret rotated!'),
                    'title' => _('OAuth Client Updated'),
                    'clientID' => (string)$clients[0]->get('clientID'),
                    'secret' => $secret
                ]
            )
        );
    }
    /**
     * Deletes the selected clients and every token they issued.
     *
     * @return void
     */
    public function userOAuthClientDelete()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userOAuthClientDeletePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (Authorization::refuses('oauthclient.delete')) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to delete OAuth clients.')
            );
        }
        $deleted = 0;
        foreach ($this->_oauthPosted() as $client) {
            if ($client->revoke()) {
                $deleted++;
            }
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'msg' => sprintf(_('%d client(s) deleted.'), $deleted),
                    'title' => _('OAuth Clients Deleted')
                ]
            )
        );
    }
    /**
     * The posted client ids that belong to the user on this page.
     *
     * The ids arrive from a form, an untrusted list, so each is loaded and
     * kept only when its bound user is the account being edited and the acting
     * user may reach that account. Anything else is skipped silently, as
     * APITokenManager::_resolve() skips, so a refusal does not say which ids
     * exist.
     *
     * @return array OAuthClient objects.
     */
    private function _oauthPosted()
    {
        if (!$this->_oauthUserInScope()) {
            self::_oauthRefuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to manage this user.')
            );
        }
        $out = [];
        foreach ((array)self::requestParam('remitems', []) as $id) {
            $client = new OAuthClient((int)$id);
            if ($client->isValid()
                && (int)$client->get('userID') === (int)$this->obj->get('id')
            ) {
                $out[] = $client;
            }
        }
        return $out;
    }
    /**
     * Ends the request with a 403 unless the acting user may hand over every
     * one of these clients (ADR 0054 D6, the issuer rule of D3).
     *
     * Rotating hands the holder of the new secret the client's scopes, and
     * enabling brings a client back to life, so both follow the rule create
     * follows: the actor holds every scope the client carries, and the bound
     * user's permissions nest inside the actor's (APIToken::ownerNestsInside(),
     * rule 5 of APIToken::_checkScopes()). Disable and delete hand nothing
     * over and stay open to oauthclient.edit and oauthclient.delete. A
     * refusal writes an access.inline DENIED row through
     * Authorization::recordInlineDenied(), the writer refuses() uses.
     * Nothing is changed before the check ends: every client is tested first.
     * A client bound to ANOTHER user also needs that user's permissions and
     * sites inside the actor's (TokenIssueForm::subsetDenial()).
     *
     * @param array  $clients OAuthClient objects.
     * @param string $type    The audit type of the subset refusal row.
     *
     * @return void
     */
    private function _oauthAssertMayHandOver(array $clients, $type)
    {
        $actorPerms = Authorization::getPermissions(
            (int)self::$FOGUser->get('id')
        );
        foreach ($clients as $client) {
            $allowed = APIToken::ownerNestsInside(
                Authorization::ownerPermissions((int)$client->get('userID')),
                $actorPerms
            );
            foreach ($client->scopes() as $scope) {
                if (!Authorization::covers($actorPerms, $scope)) {
                    $allowed = false;
                }
            }
            if (!$allowed) {
                Authorization::recordInlineDenied(
                    'oauthclient.edit',
                    'oauthclient',
                    (int)$client->get('id')
                );
                self::_oauthRefuse(
                    HTTPResponseCodes::HTTP_FORBIDDEN,
                    _('You cannot rotate or enable a client that holds more than you do.')
                );
            }
            // The permission checks above leave the SITE half: the bound
            // user must not reach a site the actor does not.
            $denial = TokenIssueForm::subsetDenial(
                (int)self::$FOGUser->get('id'),
                (int)$client->get('userID'),
                $type,
                (string)(new User((int)$client->get('userID')))->get('name'),
                'oauthclient.edit'
            );
            if ('' !== $denial) {
                self::_oauthRefuse(HTTPResponseCodes::HTTP_FORBIDDEN, $denial);
            }
        }
    }
    /**
     * May the acting user reach the account on this page?
     *
     * The same boundary the token card applies.
     *
     * @return bool
     */
    private function _oauthUserInScope()
    {
        return (new APITokenManager())->userInScope(
            (int)$this->obj->get('id'),
            (int)self::$FOGUser->get('id')
        );
    }
    /**
     * Ends the request with a JSON error.
     *
     * @param int    $status The HTTP status.
     * @param string $text   The message.
     *
     * @return void
     */
    private static function _oauthRefuse($status, $text)
    {
        self::jsonSend(
            $status,
            json_encode(
                ['error' => $text, 'title' => _('OAuth Client Failed')]
            )
        );
    }
    /**
     * This user's Bearer tokens, as DataTables JSON.
     *
     * Not Route::listem(). APIToken is deliberately absent from
     * Route::$validClasses -- a token-management REST surface would let one
     * API credential mint another -- so the REST layer cannot answer this
     * and should not be taught to.
     *
     * @return void
     */
    public function userAPITokenList()
    {
        $this->userAPITokenListPost();
    }
    /**
     * @return void
     */
    public function userAPITokenListPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.view')) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    [
                        'error' => _('You do not have permission to view API '
                            . 'tokens.'),
                        'title' => _('API Token Failed')
                    ]
                )
            );
        }

        $uid = (int)$this->obj->get('id');
        $rows = [];
        // visibleTo() applies the acting user's object scope; the userID
        // filter here narrows it to the account being edited. Both, not
        // either: scope decides what this administrator may see at all, and
        // the id decides which of that belongs on this page.
        foreach (
            (new APITokenManager())
                ->visibleTo((int)self::$FOGUser->get('id')) as $token
        ) {
            if ($token['userID'] !== $uid) {
                continue;
            }
            $rows[] = [
                'id' => $token['id'],
                'name' => $token['name'],
                'createdTime' => $token['createdTime'],
                'createdBy' => $token['createdBy'],
                // "Never" is a different fact from "used at the epoch", and
                // the column exists precisely to tell them apart.
                'lastUsed' => '' === $token['lastUsed']
                    ? _('Never')
                    : $token['lastUsed'],
                // 'scopes' is null for a full-access token, else the list;
                // 'expires' is "Never" or a date in the display zone.
                'enabled' => $token['enabled'] ? 1 : 0,
                // A token an OAuth client's secret was exchanged for: the
                // grid marks it, and the server refuses to enable it.
                'oauth' => $token['clientID'] > 0 ? 1 : 0
            ] + TokenIssueForm::gridFields($token);
        }

        self::jsonSend(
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
     * Revokes the selected tokens. See FOGPage::_postOnlyRefusal() for
     * why a base method has to exist at all.
     *
     * @return void
     */
    public function userAPITokenDelete()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userAPITokenDeletePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.delete')) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    [
                        'error' => _('You do not have permission to revoke '
                            . 'API tokens.'),
                        'title' => _('API Token Failed')
                    ]
                )
            );
        }

        // The owner id is passed, so this card can only ever act on the
        // account it is displayed under. Without it anyone who may edit one
        // user could revoke any token on the server by posting its number.
        $revoked = (new APITokenManager())->revokeMany(
            array_map('intval', (array)self::requestParam('remitems', [])),
            (int)self::$FOGUser->get('id'),
            (int)$this->obj->get('id')
        );

        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'msg' => sprintf(_('%d token(s) revoked.'), $revoked),
                    'title' => _('API Tokens Revoked')
                ]
            )
        );
    }
    /**
     * Enables or disables the selected tokens.
     *
     * @return void
     */
    public function userAPITokenEnable()
    {
        $this->_tokenPostOnly();
    }
    /**
     * @return void
     */
    public function userAPITokenEnablePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.edit')) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    [
                        'error' => _('You do not have permission to change '
                            . 'API tokens.'),
                        'title' => _('API Token Failed')
                    ]
                )
            );
        }

        $enabled = (int)filter_input(INPUT_POST, 'enabled') === 1;
        $changed = (new APITokenManager())->setEnabledMany(
            array_map('intval', (array)self::requestParam('remitems', [])),
            $enabled,
            (int)self::$FOGUser->get('id'),
            (int)$this->obj->get('id')
        );

        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'msg' => sprintf(
                        $enabled
                            ? _('%d token(s) enabled.')
                            : _('%d token(s) disabled.'),
                        $changed
                    ),
                    'title' => _('API Tokens Updated')
                ]
            )
        );
    }
    /**
     * Refuses a GET on an endpoint that only acts on POST.
     *
     * These base methods exist because of how FOGPageManager::render()
     * dispatches: it looks the BASE method up FIRST and rewrites $method to
     * 'index' when it is missing, so a sub implemented only as fooPost()
     * never reaches the .Post test and quietly renders the node's default
     * page instead -- HTTP 200, wrong body, nothing logged.
     *
     * @return void
     */
    private function _tokenPostOnly()
    {
        header('Content-type: application/json');
        self::jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('API Token Failed')
                ]
            )
        );
    }
    /**
     * User Change API Post
     *
     * @return void
     */
    public function userAPIPost()
    {
        self::checkAuthAndCSRF();
        // The Bearer card used to post to this same tab URL and had to be
        // routed off first, or its submits -- carrying none of the legacy
        // card's fields -- would read an absent apienabled checkbox as
        // "unticked" and an absent apitoken as empty, silently disabling
        // fog-user-token and wiping uAPIToken as a side effect of touching
        // a Bearer token (the GH-987 defect class exactly). That card is
        // now a DataTable driven by its own endpoints and shares no POST
        // target with this one, so the discriminator is gone with it.
        $apien = (int)isset($_POST['apienabled']);
        $apitoken = trim(
            (string)base64_decode(
                (string)filter_input(INPUT_POST, 'apitoken')
            )
        );
        // The gate runs only on a real change of another user's token. An
        // empty post, or the stored value posted back by an old cached page,
        // changes nothing here. User::save() judges a change of apienabled.
        // Every check is before any set(), so a refusal changes nothing.
        $callerID = (int)self::$FOGUser->get('id');
        $targetID = (int)$this->obj->get('id');
        if ('' !== $apitoken
            && self::apiTokenHash($apitoken) !== (string)$this->obj->get('token')
            && $callerID !== $targetID
        ) {
            $this->_assertMayHandToken();
        }
        // Write-only (#2776): an empty field, or one that decodes to
        // spaces only, keeps the stored token.
        if ('' !== $apitoken) {
            $this->obj->set('token', $apitoken);
        }
        $this->_setApiAccess($apien);
    }
    /**
     * Sets the API access of the user, for the API tab and for the user list.
     * User::save() decides whether the caller may do it.
     *
     * The legacy header needs a stored token to match. Opening the page used
     * to mint one for every account that lacked it (row 73). Now it is minted
     * here, when API access is saved as on and the account has none.
     *
     * @param int $on 1 for on, 0 for off
     *
     * @return void
     */
    private function _setApiAccess($on)
    {
        $this->obj->set('api', $on);
        if ($on && '' === (string)$this->obj->get('token')) {
            $this->obj->set('token', self::createSecToken());
        }
    }
    /**
     * The actions of the user list that change the ticked users, and their
     * dialog. fog.user.list.js sends one post for each user to accessPost().
     *
     * An action with a question asks it first. Every action shows its progress
     * in the dialog.
     *
     * @return array ['items' => array, 'modal' => string]
     */
    public static function accessActions()
    {
        $items = [];
        foreach ([
            ['userEnable', _('Enable selected'), 'enabled', 1, ''],
            [
                'userDisable',
                _('Disable selected'),
                'enabled',
                0,
                _('These users are signed out at their next request. Their API tokens stop until you enable the accounts again.')
            ],
            ['userApiOn', _('Turn on API access'), 'api', 1, ''],
            [
                'userApiOff',
                _('Turn off API access'),
                'api',
                0,
                _('The User API Token and Basic sign-in of these users stop. Bearer tokens that start with fog_ keep working. To stop those, disable the accounts or the tokens. API access stays off when a directory user signs in again.')
            ]
        ] as list($id, $text, $field, $value, $question)) {
            $items[] = [
                'id' => $id,
                'text' => $text,
                'props' => 'data-field="' . $field . '" data-value="' . $value . '"'
                    . ('' === $question ? '' : ' data-question="' . \Initiator::e($question) . '"')
                    . ' disabled'
            ];
        }
        // The texts of fog.user.list.js, which also writes the title, the
        // list, the question and the text of the confirm button.
        $texts = '';
        foreach ([
            'progress' => _('%1$d of %2$d'),
            'changed' => _('Changed: %s.'),
            'no-answer' => _('The server gave no answer.')
        ] as $key => $text) {
            $texts .= ' data-' . $key . '="' . \Initiator::e($text) . '"';
        }
        $modal = self::makeModal(
            'userAccessModal',
            '<h4 class="modal-title" id="userAccessTitle"></h4>',
            '<div id="userAccess"' . $texts . '>'
            . '<ul class="text-break" id="userAccessList" style="max-height: 15em; overflow: auto"></ul>'
            . '<p id="userAccessQuestion"></p>'
            . '<p class="mb-0" id="userAccessProgress" role="status"></p>'
            . '</div>',
            self::makeButton(
                'cancelUserAccess',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            ) . self::makeButton(
                'confirmUserAccess',
                _('Disable selected'),
                'btn btn-primary float-end'
            ),
            '',
            'secondary'
        );
        return ['items' => $items, 'modal' => $modal];
    }
    /**
     * Turns one account, or its API access, on or off. POST only.
     *
     * @return void
     */
    public function access()
    {
        self::methodNotAllowed();
    }
    /**
     * The post of accessActions(), for the one user in the URL.
     *
     * Post: field (enabled or api) and value (0 or 1). It sets the value and
     * is no toggle. The dispatcher checks user.edit and the scope of the user,
     * as for the edit page, and User::save() holds the other rules: the own
     * account, the last administrator, and a user with more access than the
     * caller.
     *
     * @return void
     */
    public function accessPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('User Update Fail');
        // With no ID the page has an empty user, and a save would make one.
        if (!$this->obj->isValid()) {
            self::sendFail(
                new \Exception(_('This user no longer exists.')),
                $title,
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        $field = filter_input(INPUT_POST, 'field');
        $value = filter_input(INPUT_POST, 'value');
        if (!in_array($field, ['enabled', 'api'], true)
            || !in_array($value, ['0', '1'], true)
        ) {
            self::sendFail(
                new \Exception(_('Nothing was changed. The request does not name a setting and a value of 0 or 1.')),
                $title,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->handleEditPost(
            'User',
            'USER_EDIT',
            _('User updated!'),
            _('User Update Success'),
            $title,
            function (&$serverFault) use ($field, $value) {
                $on = (int)$value;
                if ('api' === $field) {
                    // Also when the value is the same: an off is a decision,
                    // and no sign-in turns it on again.
                    Authorization::assertCanChangeSignIn((int)$this->obj->get('id'));
                    $this->_setApiAccess($on);
                } else {
                    $this->obj->set('disabled', 1 - $on);
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('User update failed!'));
                }
                if ('api' === $field && 1 === $on) {
                    $this->editPostReveal = [
                        'notes' => array_values($this->_apiLimitNotes($this->obj))
                    ];
                }
            }
        );
    }
    /**
     * Refuses (403) unless the caller may set another user's legacy token.
     *
     * A legacy token is a working credential for that user. It has no scope
     * list, so it cannot keep to what the caller holds when that user gains
     * more. assertPermission() writes the DENIED row.
     *
     * @throws \Exception 403 on a refusal.
     *
     * @return void
     */
    private function _assertMayHandToken()
    {
        Authorization::assertPermission(
            '*',
            _('Only a user with full access can set the User API Token of another user. Issue a fog_ token instead.')
        );
    }
    /**
     * Whether Reset Token is offered for this user: the caller is the user,
     * or _assertMayHandToken() would pass. Writes no audit row.
     *
     * @return bool
     */
    private function _mayHandToken()
    {
        return (int)self::$FOGUser->get('id') === (int)$this->obj->get('id')
            || Authorization::can('*');
    }
    /**
     * Issues one API token and returns its plaintext, once.
     *
     * Its own endpoint rather than part of the tab form, for the reasons set
     * out where the Issue Token button is emitted. Modeled on the Reset
     * Token control beside it, which has always been a direct AJAX call.
     *
     * The plaintext is written to this response and nowhere else -- not the
     * session, not a log, not the row. If the caller loses it, the token is
     * unrecoverable by design and the answer is to delete it and issue
     * another.
     *
     * @return void
     */
    public function issueAPIToken()
    {
        // State-changing and it mints a credential, so it gets the same gate
        // as any other POST here. Ordinary role checks still apply: reaching
        // this page at all requires user.edit.
        self::checkAuthAndCSRF();
        if (Authorization::refuses('apitoken.create')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to issue '
                        . 'API tokens.'),
                    'title' => _('API Token Failed')
                ]
            );
        }
        // Not optional. Without it jQuery reads the body as text, hands
        // $.notifyFromAPI a STRING, and every res.<key> lookup is undefined
        // -- so the caller sees no token and no error, just a notification
        // that says nothing. Every other JSON endpoint here sets it too.
        header('Content-type: application/json');

        $uid = (int)$this->obj->get('id');
        $name = trim((string)filter_input(INPUT_POST, 'newtokenname'));

        // Required, and required here rather than only by the form's
        // required attribute -- this endpoint is reachable without the
        // form. A nameless token is the one nobody can ever revoke with
        // confidence: the whole point of the last-used column is deciding
        // what to delete, and "(no name), never used" is not a decision
        // anybody will act on.
        if ('' === $name) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('Give the token a name saying what it is for.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        // A token for ANOTHER user is a credential for them: their
        // permissions and sites must be inside the issuer's. generate()
        // checks it too, as the backstop.
        $denial = TokenIssueForm::subsetDenial(
            (int)self::$FOGUser->get('id'),
            $uid,
            Audit::TOKEN_ISSUED,
            (string)$this->obj->get('name')
        );
        if ('' !== $denial) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => $denial,
                    'title' => _('API Token Failed')
                ]
            );
        }

        // Access mode, permission list and expiry. A refusal here is the
        // administrator's input, so it is a 400 and not a server fault.
        $access = TokenIssueForm::fromPost(
            $uid,
            (int)self::$FOGUser->get('id')
        );
        if (isset($access['error'])) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => $access['error'],
                    'title' => _('API Token Failed')
                ]
            );
        }

        // The acting user is the issuer: generate() holds a token issued for
        // someone else to what the issuer holds (#2737).
        $token = $uid > 0
            ? APIToken::generate(
                $uid,
                $name,
                $access['scopes'],
                $access['expires'],
                (int)self::$FOGUser->get('id')
            )
            : false;
        $refusal = TokenIssueForm::refusal($token);
        if (null !== $refusal) {
            // Not one status for all: see refusalCode().
            $this->_jsonExit(
                TokenIssueForm::refusalCode($token),
                [
                    'error' => $refusal,
                    'title' => _('API Token Failed')
                ]
            );
        }
        if (APIToken::DUPLICATE_NAME === $token) {
            // A user's token names are unique so the list stays readable
            // when it comes time to revoke one. Refused rather than
            // silently made unique, because a name the administrator did
            // not choose is no more identifying than no name at all.
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('This account already has a token called '
                            . '"%s". Pick a different name.'),
                        $name
                    ),
                    'title' => _('API Token Failed')
                ]
            );
        }
        if (false === $token) {
            // generate() returns false when the row did not store, so this
            // is "there is no token", not "there might be one you cannot
            // see". Reported as a server fault because nothing the user
            // typed can cause it.
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => _('Could not issue the token!'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_CREATED,
            [
                'msg' => _('API token issued!'),
                'title' => _('API Token Created'),
                'token' => $token,
                'name' => $name,
                'created' => self::storageNow()
            ]
        );
    }
    /**
     * Present the roles tab.
     *
     * @return void
     */
    public function userRole()
    {
        $this->renderAssocTab(
            'user-role',
            _('Role Associations'),
            _('Role Name'),
            'role'
        );
    }
    /**
     * Update the user's role associations.
     *
     * @return void
     */
    public function userRolePost()
    {
        $this->assocPost('addRole', 'removeRole');
        // assocPost only mutates the in-memory list; the save happens in
        // editPost after this returns, so throwing here aborts the change.
        Authorization::assertAdminRemains(
            [
                'userRoles' => [
                    (int)$this->obj->get('id') => (array)$this->obj->get('roles')
                ]
            ]
        );
    }
    /**
     * Present the user groups tab.
     *
     * @return void
     */
    public function userGroup()
    {
        $this->renderAssocTab(
            'user-group',
            _('User Group Associations'),
            _('Group Name'),
            'usergroup'
        );
    }
    /**
     * Update the user's group associations.
     *
     * @return void
     */
    public function userGroupPost()
    {
        $this->assocPost('addGroup', 'removeGroup');
        // assocPost only mutates the in-memory list; the save happens in
        // editPost after this returns, so throwing here aborts the change.
        Authorization::assertAdminRemains(
            [
                'userGroups' => [
                    (int)$this->obj->get('id') => (array)$this->obj->get('usergroups')
                ]
            ]
        );
    }
    /**
     * Enable user to edit a user.
     *
     * @return void
     */
    public function edit()
    {
        // "Signs In With" is the same label the General tab uses for
        // authsource, and it is the one fact here that changes what the
        // rest of the page will let you do -- an external account has no
        // Password tab at all.
        $authSource = trim((string)$this->obj->get('authsource'));
        $this->notes = [
            _('User') => $this->obj->get('name'),
            _('Friendly Name') => $this->obj->get('display'),
            _('Signs In With') => ($authSource ?: _('FOG')),
            _('API Enabled') => ($this->obj->get('api') ? _('Yes') : _('No'))
        ];
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value.
        $this->noteSources = [
            _('User') => '#user',
            _('Friendly Name') => '#display'
        ];
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'user-general',
            'generator' => function () {
                $this->userGeneral();
            }
        ];

        /*
         * Password Changing -- only for an account that authenticates here.
         *
         * User::passwordValidate() refuses a local credential outright for
         * an account carrying uAuthSource, so on a directory-owned account
         * this tab could only ever store a password that nothing would
         * accept. That is worse than useless: it reads as "I have set them
         * a password", which is exactly the thing an admin would rely on in
         * an outage and find does not work.
         *
         * To give such an account a local password, clear its auth source
         * first -- that is the supported recovery direction, and
         * User::save() deliberately permits it (see
         * _assertAuthSourceKeepsBreakGlass).
         *
         * An API-only account is refused by the same method for its own
         * reason, so it is in exactly the same position and the tab is
         * hidden for it too. To give such an account a usable password,
         * untick API Only first.
         *
         * The General tab shows both the auth source and the API-only box,
         * so the missing tab has an explanation on the same page.
         */
        if ('' === trim((string)$this->obj->get('authsource'))
            && !$this->obj->isAPIOnly()
        ) {
            $tabData[] = [
                'name' => _('Password'),
                'id' => 'user-changepw',
                'generator' => function () {
                    $this->userChangePW();
                }
            ];
        }

        // API Updating
        $tabData[] = [
            'name' => _('API'),
            'id' => 'user-api',
            'generator' => function () {
                $this->userAPI();
            }
        ];

        // Roles
        $tabData[] = [
            'name' => _('Roles'),
            'id' => 'user-role',
            'generator' => function () {
                $this->userRole();
            }
        ];

        // User Groups
        $tabData[] = [
            'name' => _('Groups'),
            'id' => 'user-group',
            'generator' => function () {
                $this->userGroup();
            }
        ];
        // Site
        $tabData[] = [
            'name' => _('Site'),
            'id' => 'user-site',
            'generator' => function () {
                $this->userSite();
            }
        ];

        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Actually save the edits.
     *
     * @return void
     */
    public function editPost()
    {
        $this->handleEditPost(
            'User',
            'USER_EDIT',
            _('User updated!'),
            _('User Update Success'),
            _('User Update Fail'),
            function (&$serverFault) {
                global $tab;
                $apiWasOff = !$this->obj->get('api');
                switch ($tab) {
                    case 'user-site':
                        $this->userSitePost();
                        break;
                    case 'user-general':
                        $this->userGeneralPost();
                        break;
                    case 'user-changepw':
                        $this->userChangePWPost();
                        break;
                    case 'user-api':
                        $this->userAPIPost();
                        break;
                    case 'user-role':
                        $this->userRolePost();
                        break;
                    case 'user-group':
                        $this->userGroupPost();
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('User update failed!'));
                }
                if ('user-role' === $tab || 'user-group' === $tab) {
                    Authorization::resetCache();
                }
                if ('user-api' === $tab && $apiWasOff && $this->obj->get('api')) {
                    $this->editPostWarning = implode(' ', $this->_apiLimitNotes($this->obj));
                }
            },
            _('User Update Warning')
        );
    }
    /**
     * Gets the role list for the roles association tab.
     *
     * @return void
     */
    public function getRolesList()
    {
        return $this->assocItemsList(
            'role',
            'roleuserassociation',
            'roleUserAssoc',
            '`roles`.`rID`',
            '`roleUserAssoc`.`ruaRoleID`',
            '`roleUserAssoc`.`ruaUserID`',
            [
                [
                    'db' => 'userAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Gets the user group list for the groups association tab.
     *
     * @return void
     */
    public function getGroupsList()
    {
        return $this->assocItemsList(
            'usergroup',
            'usergroupmember',
            'userGroupMembers',
            '`userGroups`.`ugID`',
            '`userGroupMembers`.`ugmGroupID`',
            '`userGroupMembers`.`ugmUserID`',
            [
                [
                    'db' => 'userAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }

    /**
     * Presents the site tab.
     *
     * @return void
     */
    public function userSite()
    {
        $this->renderSiteTab('user', $this->obj);
    }
    /**
     * Updates the site.
     *
     * @return void
     */
    public function userSitePost()
    {
        $this->siteTabPost('user', $this->obj);
    }
    /**
     * The "Include password hashes" option on the user export (GH-1987).
     *
     * Shown only to a holder of user.export, the same check
     * exportSecretsToKeep() makes, so nobody sees a box that does nothing.
     *
     * @return string
     */
    protected function exportOptions()
    {
        if (!Authorization::can('user.export')) {
            return '';
        }
        return '<div class="form-check mb-3">'
            . '<input class="form-check-input fog-export-option" '
            . 'type="checkbox" name="includehashes" value="1" '
            . 'id="export-includehashes"/>'
            . '<label class="form-check-label" for="export-includehashes">'
            . _('Include password hashes in "CSV (All)" and "JSON (All)"')
            . '</label>'
            . '<div class="form-text">'
            . _('Use this only to move users to another FOG server. The '
                . 'hashes are not the passwords, but anyone who holds the '
                . 'file can try to crack them offline. API tokens are never '
                . 'exported; issue new ones on the other server.')
            . '</div>'
            . '</div>';
    }
    /**
     * Keep the password hash in the download when asked and allowed.
     *
     * user.export, not the user.view the export route itself checks: the
     * plain export carries nothing a viewer cannot already read, and the
     * hashes are a credential. Recorded in the audit trail, because nothing
     * else shows that every password hash left the server.
     *
     * @return array
     */
    protected function exportSecretsToKeep()
    {
        if (!filter_input(INPUT_POST, 'includehashes')
            || !Authorization::can('user.export')
        ) {
            return [];
        }
        Audit::record(
            [
                'type' => 'user.export.hashes',
                'subjectType' => 'user',
                'permission' => 'user.export',
                'renderable' => 1,
                'text' => 'exported user password hashes'
            ]
        );
        return ['password'];
    }
}
