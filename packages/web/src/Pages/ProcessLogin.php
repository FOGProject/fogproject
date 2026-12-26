<?php
/**
 * Processes the current login.
 *
 * PHP version 7.4+
 *
 * @category ProcessLogin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Base\FOGPage;
use FOG\Items\User;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\RateLimit;
use FOG\Router\Route;
use FOG\Util\WebLogo;

/**
 * Processes the current login.
 *
 * @category ProcessLogin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ProcessLogin extends FOGPage
{
    /**
     * The language menu.
     *
     * @var string
     */
    private $_langMenu;
    /**
     * Whether two plugins wanted to redirect this visit. index.php sets it.
     *
     * @var bool
     */
    public static $redirectConflict = false;
    /**
     * Redirect if no direct page to go to.
     *
     * @return void
     */
    public function index(...$args)
    {
        if (self::$FOGUser->isValid()) {
            self::redirect('../management/index.php?node=home');
        }
        self::mainLoginForm();
    }
    /**
     * The processing post form.
     *
     * @return void
     */
    public static function loginPost()
    {
        header('Content-type: application/json');
        // The failed sign-in limit of the API, on the bucket basic auth uses
        // for this name (#3633). The domain is not in the key, so another
        // domain gives no new tries. Asked before any password or plugin is
        // tested. A missing name or an array reads as ''.
        $uname = filter_input(INPUT_POST, 'uname');
        $identity = RateLimit::nameIdentity((string)$uname);
        $wait = RateLimit::blockedFor(User::requestAddress(), [$identity]);
        if ($wait > 0) {
            self::_refuseBlockedSignIn((string)$uname, $wait);
        }
        $signedIn = false;
        try {
            // No language field: the language is each user's preference,
            // applied by establishSession(), or FOG_DEFAULT_LOCALE.
            $upass = filter_input(INPUT_POST, 'upass');
            $rememberme = isset($_POST['remember-me']);
            // An array reads as false, and passwordValidate() refuses it.
            $domain = filter_input(INPUT_POST, 'domain');
            // While there is a directory page, a form without a domain is for
            // local accounts. Without it, a directory plugin looks for the
            // person itself.
            if ('' === trim((string)$domain) && false !== $domain && self::loginDomains()) {
                $domain = User::SIGN_IN_LOCAL;
            }
            $type = self::$FOGUser->get('type');
            self::$HookManager->processEvent(
                'USER_TYPE_HOOK',
                ['type' => &$type]
            );
            self::$FOGUser = self::attemptLogin(
                $uname,
                $upass,
                $rememberme,
                $domain
            );
            if (!self::$FOGUser->isValid()) {
                throw new \Exception(_('Invalid Login'));
            }
            $signedIn = true;
            // Setup language stuff
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => _('Login successful!'),
                    'title' => _('Login Success')
                ]
            );
            self::$HookManager->processEvent(
                'LoginSuccess',
                [
                    'username' => self::$FOGUser->get('name')
                ]
            );
        } catch (\Exception $e) {
            $code = HTTPResponseCodes::HTTP_FORBIDDEN;
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Login Failed')
                ]
            );
        } finally {
            // Every sign-in that does not succeed counts, also one that
            // throws. A success counts nothing and clears nothing.
            if (!$signedIn) {
                RateLimit::authFailed($identity);
            }
        }
        self::jsonSend($code, $msg);
    }
    /**
     * Answers a sign-in from a blocked address and name, and ends the request.
     *
     * The same answer for every name, whether it exists or not. No password is
     * tested, so LoginFail does not fire. One audit row a minute per address.
     *
     * @param string $name the typed user name
     * @param int    $wait the seconds until the window ends
     *
     * @return never
     */
    private static function _refuseBlockedSignIn($name, $wait)
    {
        $reason = 'too many failed sign-ins';
        $suppressed = RateLimit::auditSlot(User::requestAddress(), $reason);
        if (null !== $suppressed) {
            // The fields of User::_auditLoginFailure(). Never the password.
            Audit::record(
                [
                    'type' => Audit::LOGIN_FAILED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    'subjectID' => 0,
                    'subjectLabel' => $name,
                    'createdBy' => $name,
                    'authSource' => '',
                    'text' => $suppressed > 0 ? "$reason suppressed=$suppressed" : $reason,
                    'renderable' => 1
                ]
            );
        }
        header('Retry-After: ' . $wait);
        $minutes = max(1, (int)ceil($wait / 60));
        self::jsonSend(
            HTTPResponseCodes::HTTP_TOO_MANY_REQUESTS,
            json_encode(
                [
                    'error' => sprintf(
                        ngettext(
                            'Too many failed sign-ins. Try again in %d minute.',
                            'Too many failed sign-ins. Try again in %d minutes.',
                            $minutes
                        ),
                        $minutes
                    ),
                    'title' => _('Login Failed')
                ]
            )
        );
    }
    /**
     * Processes the login.
     *
     * @return void
     */
    public static function processMainLogin()
    {
        if (self::$reqmethod == 'POST') {
            if (isset($_POST['login'])) {
                self::requirePlugins();
                self::loginPost();
            }
        } else {
            if (self::$FOGUser->isValid()) {
                return;
            } else {
                $id = filter_input(INPUT_COOKIE, 'foguserauthid');
                // While the plugins are not known the cookie signs nobody in.
                // Not a 503: this runs for the schema page too, and that
                // page must open for a browser with no session.
                if (!$id || self::$pluginsUnread) {
                    return self::mainLoginForm();
                }
                $selector = filter_input(INPUT_COOKIE, 'foguserauthsel');
                $password = filter_input(INPUT_COOKIE, 'foguserauthpass');
                // getItem(), not indiv(): a userauth row that vanished mid
                // login used to end the response with a 404 instead of
                // falling through to the normal "not authenticated" path.
                $userauth = Route::getItem('userauth', $id);
                if (!$userauth) {
                    return self::mainLoginForm();
                }
                $current_date = self::niceDate()->format('Y-m-d H:i:s');
                $expireTime = self::niceDate($userauth->expire)->format('Y-m-d H:i:s');
                $isExpired = (bool)(
                    $userauth->isExpired
                    || $current_date > $expireTime
                );
                $isSelectorVerified = (bool)password_verify(
                    $selector,
                    $userauth->selector
                );
                $isPasswordVerified = (bool)password_verify(
                    $password,
                    $userauth->password
                );
                if (!$isSelectorVerified || !$isPasswordVerified || $isExpired) {
                    self::clearAuthCookie();
                    Route::delete(
                        'userauth',
                        $userauth->id
                    );
                    return self::mainLoginForm();
                }
                self::$FOGUser = new User($userauth->userID);
                // isLoggedIn() returns a User (see its docblock), so test its
                // isValid(). Testing the return as a boolean accepted every
                // account the cookie named, which made the API-only and role
                // network refusals in _isLoggedIn() dead on this path.
                if (self::$FOGUser->isLoggedIn(true)->isValid()) {
                    // A remember-me return starts a fresh session without
                    // establishSession(), so the preferred language is
                    // applied here too. This page was already built in the
                    // session's old language; the next one is not.
                    self::$FOGUser->applyLanguagePref();
                    return;
                }
                // Unbind the account the cookie named. self::$FOGUser is
                // bound by reference to the global $currentUser, and
                // management/index.php and FOGPageManager test only
                // isValid(). Left bound, an account isLoggedIn() refused
                // (API-only, or a role network that does not cover this
                // address, #2107) had the login form echoed into the
                // buffer and the requested page rendered anyway, on every
                // request until the cookie expired.
                self::$FOGUser = new User(0);
                self::mainLoginForm();
            }
        }
    }
    /**
     * Presents the login form.
     *
     * @return void
     */
    public static function mainLoginForm()
    {
        $domains = self::loginDomains();
        // management/login.php?directory=1 is the page for directory accounts.
        $directory = $domains && '1' === filter_input(INPUT_GET, 'directory');
        echo '<div class="login-box">';
        echo '<div class="login-logo">';
        $webLogo = WebLogo::url();
        if ($webLogo !== '') {
            printf(
                '<img class="fog-web-logo fog-web-logo-login" src="%s" alt="%s">',
                \Initiator::e($webLogo),
                \Initiator::e(_('Organization logo'))
            );
        }
        echo '<a href="./index.php"><b>FOG</b> Project</a>';
        echo '</div>';
        echo '<div class="card">';
        echo '<div class="card-body login-card-body">';
        echo '<p class="login-box-msg">';
        echo $directory
            ? _('Sign in with your directory account')
            : _('Sign in to start your session');
        echo '</p>';
        if (self::$redirectConflict) {
            echo '<div class="alert alert-warning" role="alert">';
            echo \Initiator::e(_('FOG did not redirect you, because more than one sign-in method asks for it. Choose how to sign in.'));
            echo '</div>';
        }
        echo self::makeFormTag(
            '',
            'loginForm',
            '../management/index.php?node=home&sub=login',
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        // Username -- trailing user icon (AdminLTE 4 input-group pattern).
        echo '<div class="input-group mb-3">';
        echo self::makeInput(
            'form-control',
            'uname',
            // _() at render, not $foglang: $foglang is built before
            // LoadGlobals applies FOG_DEFAULT_LOCALE to a signed-out
            // request, so it would show the previous language.
            _('Username'),
            'text',
            'uname',
            '',
            true
        );
        echo '<div class="input-group-text"><span class="fas fa-user"></span></div>';
        echo '</div>';
        // Password -- the trailing icon is a button that shows/hides the value
        // so the user can confirm what they typed (see fog.common.js).
        echo '<div class="input-group mb-3">';
        echo self::makeInput(
            'form-control',
            'upass',
            _('Password'),
            'password',
            'upass',
            '',
            true
        );
        echo '<button type="button" class="input-group-text fog-password-toggle"'
            . ' aria-label="' . \Initiator::e(_('Show password')) . '"'
            . ' aria-pressed="false" tabindex="-1">'
            . '<span class="far fa-eye"></span></button>';
        echo '</div>';
        if ($directory) {
            echo self::_domainSelect($domains);
        }
        echo '<div class="row align-items-center">';
        echo '<div class="col-7">';
        echo '<div class="form-check">';
        echo self::makeInput(
            'form-check-input',
            'remember-me',
            '',
            'checkbox',
            'remember-me',
            ''
        );
        echo '<label class="form-check-label" for="remember-me">';
        echo _('Remember Me');
        echo '</label>';
        echo '</div>';
        echo '</div>';
        echo '<div class="col-5">';
        echo self::makeButton(
            'loginSubmit',
            _('Sign In'),
            'btn btn-primary w-100'
        );
        echo '</div>';
        echo '</div>';
        echo self::makeInput(
            '',
            'login',
            '',
            'hidden',
            'login',
            '1',
            true
        );
        echo '</form>';
        if ($directory) {
            echo '<p class="mb-0 mt-3 text-center">';
            echo '<a href="../management/login.php">' . \Initiator::e(_('Sign in with a FOG account')) . '</a>';
            echo '</p>';
        } else {
            echo self::loginProviders((bool)$domains);
        }
        // 1.5 linked the legacy FOG Client here; 1.6 hosts are meant to run
        // the FOG Agent, so point new installs at its latest release instead.
        echo '<p class="mb-0 mt-3 text-center">';
        echo '<a href="https://github.com/FOGProject/fog-agent/releases/latest"'
            . ' target="_blank" rel="noopener noreferrer">';
        echo _('Download the FOG Agent');
        echo '</a>';
        echo '</p>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * The domains that directory plugins give, in lower case and in order.
     *
     * They are the same for every visitor, so they say nothing about a
     * username. FOG asks a directory only when a person chooses its domain.
     *
     * A plugin that fails must not take the sign-in form away.
     *
     * @return array
     */
    public static function loginDomains()
    {
        /** @var mixed $domains a listener can put anything in it */
        $domains = [];
        try {
            self::$HookManager->processEvent(
                'LOGIN_PAGE_DOMAINS',
                ['domains' => &$domains]
            );
        } catch (\Throwable $e) {
            error_log('FOG sign-in form: no list of domains: ' . $e->getMessage());
            return [];
        }
        $names = [];
        foreach (is_array($domains) ? $domains : [] as $domain) {
            if (is_string($domain) && 1 === preg_match(User::SIGN_IN_DOMAIN, $domain)) {
                $names[] = strtolower($domain);
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        return $names;
    }
    /**
     * The select of the directory page. One domain is chosen already.
     *
     * @param array $domains from loginDomains()
     *
     * @return string
     */
    private static function _domainSelect(array $domains)
    {
        $options = count($domains) < 2
            ? ''
            : '<option value="">' . \Initiator::e(_('Choose a domain')) . '</option>';
        foreach ($domains as $name) {
            $options .= '<option value="' . \Initiator::e($name) . '">' . \Initiator::e($name) . '</option>';
        }
        return '<div class="mb-3">'
            . self::makeLabel('form-label', 'domain', \Initiator::e(_('Domain')))
            . '<select class="form-select" name="domain" id="domain" required>' . $options . '</select>'
            . '</div>';
    }
    /**
     * "Sign in with ..." buttons contributed by authentication plugins.
     *
     * Closes ADR 0009's third gap. This page fired exactly two hooks --
     * USER_TYPE_HOOK before the credential check and LoginSuccess after it --
     * and neither contributes markup, so a provider had nowhere to put a
     * button. Password login is the only thing a visitor could ever be
     * offered.
     *
     * A provider supplies a label, a start URL and optionally an icon class:
     *
     *   $providers[] = [
     *       'label' => _('Sign in with Acme'),
     *       'url'   => '/fog/ext/oidc/start',
     *       'icon'  => 'fas fa-key'
     *   ];
     *
     * The URL is the only part with teeth, and it is checked rather than
     * trusted: a same-origin absolute path, or an https:// URL, and nothing
     * else. Without that, a plugin -- or anything that can register a hook --
     * could put a javascript: or data: URI on the one page every
     * unauthenticated visitor sees. http:// is refused too: an authentication
     * handshake that starts in clear text is not one worth starting.
     *
     * Everything rendered goes through Initiator::e(), including the icon
     * class, which is attacker-supplied markup as much as the label is.
     *
     * @param bool $directory whether to add the button of the directory page
     *
     * @return string
     */
    public static function loginProviders($directory = false)
    {
        $providers = [];
        if (self::$HookManager) {
            // A plugin that fails must not take the sign-in form away.
            try {
                self::$HookManager->processEvent(
                    'LOGIN_PAGE_PROVIDERS',
                    ['providers' => &$providers]
                );
            } catch (\Throwable $e) {
                error_log('FOG sign-in form: no buttons of plugins: ' . $e->getMessage());
                $providers = [];
            }
        }
        $buttons = [];
        foreach ((array)$providers as $provider) {
            if (!is_array($provider)) {
                continue;
            }
            $label = isset($provider['label']) ? trim((string)$provider['label']) : '';
            $url = isset($provider['url']) ? trim((string)$provider['url']) : '';
            $icon = isset($provider['icon']) ? trim((string)$provider['icon']) : '';
            if ('' === $label || '' === $url) {
                continue;
            }
            // A path must be site-absolute and must not be protocol-relative
            // ("//evil.example" is a URL, not a path). Anything else has to
            // spell out https.
            $sameOrigin = 0 === strpos($url, '/') && 0 !== strpos($url, '//');
            if (!$sameOrigin && 0 !== stripos($url, 'https://')) {
                error_log(
                    sprintf(
                        'FOG login provider: refusing "%s" -- a start URL must '
                        . 'be a site-absolute path or an https:// URL.',
                        $label
                    )
                );
                continue;
            }
            if (!preg_match('#^[A-Za-z0-9 _-]*$#', $icon)) {
                $icon = '';
            }
            $buttons[] = '<a class="btn btn-outline-secondary w-100 mb-2"'
                . ' href="' . \Initiator::e($url) . '">'
                . ('' === $icon
                    ? ''
                    : '<span class="' . \Initiator::e($icon) . ' me-2" aria-hidden="true"></span>')
                . \Initiator::e($label)
                . '</a>';
        }
        if ($directory) {
            array_unshift(
                $buttons,
                '<a class="btn btn-outline-secondary w-100 mb-2" href="../management/login.php?directory=1">'
                    . '<span class="fas fa-address-book me-2" aria-hidden="true"></span>'
                    . \Initiator::e(_('Directory sign-in'))
                    . '</a>'
            );
        }
        if (0 === count($buttons)) {
            return '';
        }
        return '<div class="text-center text-muted my-3">'
            . \Initiator::e(_('or'))
            . '</div>'
            . implode('', $buttons);
    }
}
