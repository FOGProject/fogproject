<?php
/**
 * Loads our global values
 *
 * PHP version 7.4+
 *
 * @category LoadGlobals
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Auth\Identity;
use FOG\Db\DatabaseManager;
use FOG\Items\User;
use FOG\Net\FOGFTP;
use FOG\Net\FOGSSH;
use FOG\Net\FOGURLRequests;

/**
 * Loads our global values
 *
 * @category LoadGlobals
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LoadGlobals extends FOGBase
{
    /**
     * Used to tell if it has already been loaded.
     *
     * @var bool
     */
    private static $_loadedglobals;
    /**
     * Initialize the class.
     *
     * @return void
     */
    private static function _init()
    {
        if (self::$_loadedglobals) {
            return;
        }
        $GLOBALS['FOGFTP'] = new FOGFTP();
        $GLOBALS['FOGSSH'] = new FOGSSH();
        $GLOBALS['FOGCore'] = new FOGCore();
        DatabaseManager::establish();
        $GLOBALS['DB'] = DatabaseManager::getDB();
        if (!$GLOBALS['DB']) {
            return;
        }
        $GLOBALS['HookManager'] = new HookManager();
        $GLOBALS['EventManager'] = new EventManager();
        $GLOBALS['FOGURLRequests'] = new FOGURLRequests();
        FOGCore::setEnv();
        $currentUser = new User(User::sessionUserID());
        // Before the session is judged: a database fault refuses this
        // request, it does not end the session or an impersonation.
        if (self::$pluginsUnread && $currentUser->isValid()) {
            if (DatabaseManager::isApiRequest(get_included_files())) {
                // Route refuses an API request, in the form that an API error
                // has. Nobody is signed in for it, and the session stays.
                $currentUser = new User(0);
            } elseif (!self::_isSignOut(get_included_files())) {
                // JSON for any other script: FOGURLRequests reads status/*.php
                // of this server with the user's cookie, and it does not send
                // X-Requested-With.
                self::requirePlugins(self::_isManagement(get_included_files()));
            }
        }
        /*
         * The one place an EXISTING session becomes the acting user, for the
         * web UI, its AJAX calls and session-authenticated REST calls alike.
         * Nothing downstream re-checks the account: User::_isLoggedIn()
         * returning false is ignored by most of its callers, so a refusal
         * there alone leaves the session working. So the session is dropped
         * here when the account may no longer use it:
         *
         *   - its roles restrict it to networks this request is not from
         *     (#2107: a session that moved address, a role edited while
         *     signed in, or a session cookie replayed from elsewhere);
         *   - it is API-only (marked while signed in);
         *   - it is disabled (#3158 U5a), which is also audited: once, since
         *     the session does not survive the drop.
         *
         * Tested on the REAL account, before impersonation binds a mask
         * below, so an administrator cannot reach a restricted network's
         * session through impersonating someone unrestricted.
         *
         * Clearing FOG_USER, not destroying the session: the next request
         * lands on the login form, and signing in there gives the reason
         * (User::establishSession()).
         *
         * Without the plugins only a sign-out has a user here. It ends the
         * session anyway, and its audit row must name the person, also when
         * the same fault hides the networks.
         */
        if (!self::$pluginsUnread) {
            if ($currentUser->isValid() && !$currentUser->sessionPermittedHere()) {
                if ($currentUser->isDisabled()) {
                    $currentUser->auditDisabledSession();
                }
                unset($_SESSION['FOG_USER']);
                $currentUser = new User(0);
            }
        }
        $GLOBALS['currentUser'] = $currentUser;
        $GLOBALS['HookManager']->load();
        $GLOBALS['EventManager']->load();
        // Impersonation binds the MASK over the real user, and it has to
        // happen here rather than three lines up: Identity::bind() rechecks
        // the subset tests on every request, those expand permission
        // wildcards against Authorization::registry(), and the registry is
        // core-only until PERMISSION_REGISTRY_DATA has had listeners to fire
        // at. Bound any earlier, an administrator's `oidc.*` would expand to
        // nothing while the target's literal `oidc.view` survived, and every
        // legal impersonation on an install with plugin permissions would be
        // refused. See ADR 0033.
        //
        // $_SESSION['FOG_USER'] still holds the REAL administrator either
        // way; this reassignment is what every "what does this user see"
        // read follows, because FOGBase binds self::$FOGUser as a reference
        // to this global.
        //
        // Without the plugins it would refuse and end a legal impersonation,
        // for the reason above. Only a sign-out has a user then, and it ends
        // the impersonation itself, in management/index.php.
        if (!self::$pluginsUnread) {
            Identity::bind();
        }
        // Nobody signed in: the login page, and the OIDC callback before it
        // signs anyone in, use the install's default language. A sign-in
        // then replaces it with the account's own (User::applyLanguagePref).
        //
        // Browsers only: Initiator starts a session only for a browser, so
        // FOS, iPXE, the agents, the services and token REST keep English.
        if (!$currentUser->isValid()
            && session_status() === PHP_SESSION_ACTIVE
        ) {
            \Initiator::language((string)self::getSetting('FOG_DEFAULT_LOCALE'));
        }
        // A vestigial copy of the configure/authorize/requestClientInfo
        // dispatch used to sit here, guarded by isset($sub) on a variable
        // this scope never declared -- so it has never run, on this branch
        // or on 1.5. That was load-bearing. Initiator::startInit() populates
        // the global $sub from GET/POST *before* base.inc.php constructs
        // LoadGlobals, so adding the `global $sub;` that the isset() invites
        // would have made the branch live and answered all three subs with a
        // dashboard render plus exit -- pre-empting FOGPage::_init(), which
        // dispatches exactly these three to their real handlers
        // (FOGPage::requestClientInfo() and friends). Removed rather than
        // commented so the trap cannot be sprung by tidying it.

        // The administrator's own SMBIOS placeholder values (#2323). The
        // reader runs only when a request checks an identity. Nothing here
        // depends on the order. But "SmbiosIdentity::" contains "Identity::",
        // and tests/role-allowed-networks.test.php finds the first
        // "Identity::" by substring. So this call stays after Identity::bind().
        SmbiosIdentity::ignoreFrom(
            function () {
                return (string)self::getSetting('FOG_HOST_IDENTIFY_SMBIOS_IGNORE');
            }
        );
        self::$_loadedglobals = true;
    }
    /**
     * Does management/index.php run? management/login.php includes it, so it
     * is in the list for both. See DatabaseManager::isPluginRoute() for why
     * the list of files says which script runs, and not SCRIPT_NAME.
     *
     * @param string[] $files the files that PHP runs, get_included_files()
     *
     * @return bool
     */
    private static function _isManagement(array $files): bool
    {
        return count(preg_grep('#/management/index\.php$#D', $files)) > 0;
    }
    /**
     * Is this request a sign-out, and nothing else?
     *
     * It is the one request of a signed-in user that goes on without the
     * plugins, so it must not reach any other code. $node is the value that
     * management/index.php tests, read once by Initiator::startInit(): a
     * second read of the query could see another node. That file always ends
     * the request for this node.
     *
     * No sub: FOGPage::__construct() answers configure, authorize and
     * requestClientInfo for any node, before the sign-out runs.
     *
     * @param string[] $files the files that PHP runs, get_included_files()
     *
     * @return bool
     */
    private static function _isSignOut(array $files): bool
    {
        global $node;
        global $sub;
        return 'logout' === $node
            && '' === (string)$sub
            && self::_isManagement($files);
    }
    /**
     * Initializes directly.
     *
     * @return void
     */
    public function __construct()
    {
        self::_init();
        parent::__construct();
    }
}
