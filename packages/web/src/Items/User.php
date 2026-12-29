<?php
/**
 * Handler of the user as authenticated
 *
 * PHP version 7.4+
 *
 * @category User
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Auth\SiteScope;
use FOG\Base\FOGController;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Managers\UserPrefManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * Handler of the user as authenticated
 *
 * @category User
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class User extends FOGController
{
    // "@" is allowed so an email address can sign in. The user form accepts
    // one (UserManagement::USERNAME_REGEX), and an account the form can
    // create must be one somebody can sign in as.
    const PATTERN = '/(?=^.{3,50}$)^(?!.*[_\s\-\.]{2,})[\w0-9][\w0-9\s\-\.@]*[\w0-9]$/i';
    /**
     * Says that a sign-in counts for the account that USER_LOGGING_IN gives,
     * whatever name was typed.
     *
     * A directory plugin reads whether this constant exists. Without it, the
     * plugin refuses a person whose typed name is the name of another
     * account. Do not remove it.
     *
     * @var bool
     */
    const SIGN_IN_KEEPS_ACCOUNT = true;
    /**
     * Says that API access stays off when an administrator turned it off
     * (#4226).
     *
     * A sign-in plugin reads whether this constant exists. With it, the
     * plugin uses directoryApi(), endDirectoryApi() and startDirectoryApi(),
     * and never sets `api` itself. Do not remove it.
     *
     * @var bool
     */
    const SIGN_IN_KEEPS_API_OFF = true;
    /**
     * The value of `apiOffBy` when a sign-in turned API access off, so a
     * later sign-in may turn it on again.
     *
     * @var string
     */
    public const API_OFF_BY_SIGN_IN = 'signin';
    /**
     * The sign-in page for local accounts, in place of a domain.
     *
     * USER_LOGGING_IN fires with it, so a plugin can still refuse the sign-in.
     * A directory plugin must not ask its directory then. The colon keeps it
     * apart from every domain: SIGN_IN_DOMAIN refuses it.
     *
     * @var string
     */
    const SIGN_IN_LOCAL = ':local';
    /**
     * What a domain on the sign-in form can look like.
     *
     * @var string
     */
    const SIGN_IN_DOMAIN = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,62}[A-Za-z0-9])?$/D';
    /**
     * A session established by presenting a local password.
     *
     * The default, and the one that must never stop working: break-glass
     * depends on password login remaining reachable when an identity
     * provider is not.
     *
     * @var string
     */
    const AUTH_SOURCE_PASSWORD = 'password';
    /**
     * The user preference that holds this account's interface language.
     *
     * A language code such as 'fr' or 'pl'. Absent means "no preference":
     * FOG_DEFAULT_LOCALE applies.
     */
    const LANGUAGE_PREF = 'display.language';
    /**
     * A session whose provenance was supplied but unusable.
     *
     * Recorded rather than guessed. A provider handing over something that
     * is not a plain slug is a bug in that provider, and "unknown" is the
     * honest entry in an audit trail.
     *
     * @var string
     */
    const AUTH_SOURCE_UNKNOWN = 'unknown';
    /**
     * A hash of random bytes that nobody kept, for _spendPasswordCheck().
     *
     * Its algorithm and cost are the ones generateHash() uses. Change them
     * together: tests/sign-in-same-work.test.php compares the two.
     *
     * @var string
     */
    private const NO_ACCOUNT_HASH = '$2y$11$8EkVIwoms2hBTshpaKOzoOiujOo46X4D9wZDJTnfngn5ZNObzOZ8a';
    /**
     * The users table
     *
     * @var string
     */
    protected $databaseTable = 'users';
    /**
     * The user table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'uId',
        'name' => 'uName',
        'password' => 'uPass',
        'createdTime' => 'uCreateDate',
        'createdBy' => 'uCreateBy',
        'type' => 'uType',
        'display' => 'uDisplay',
        'api' => 'uAllowAPI',
        'token' => 'uAPIToken',
        // '' = local account. Non-empty names the external provider that
        // authenticates this user (e.g. 'ldap'); see schema step 314.
        'authsource' => 'uAuthSource',
        // '1' = this account may hold API credentials but may not sign in.
        // See isAPIOnly() and schema step 360.
        'apionly' => 'uAPIOnly',
        // '1' = the account is turned off: no way in accepts it. See
        // isDisabled() and schema step gh3158-user-disabled.
        'disabled' => 'uDisabled',
        // Who turned `api` off: 'signin' = a sign-in plugin did. '' = an
        // administrator, or nobody knows. Only save() decides it. See
        // directoryApi() and schema step gh4226-user-api-off-by.
        'apiOffBy' => 'uAPIOffBy'
    ];
    /**
     * Whether a sign-in set `api` on this object, for the next save() only.
     *
     * @var bool
     */
    private $_apiBySignIn = false;
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'password'
    ];
    /**
     * Additional fields.
     *
     * @var array
     */
    protected $additionalFields = [
        'roles',
        'usergroups'
    ];
    /**
     * Generates an encrypted hash
     *
     * @param string $password the password
     * @param int    $cost     cost of hash
     *
     * @return string
     */
    public static function generateHash(
        $password,
        $cost = 11
    ) {
        return password_hash(
            $password,
            PASSWORD_BCRYPT,
            ['cost' => $cost]
        );
    }
    /**
     * Whether a value is already a stored password, not a password.
     *
     * The CSV import stores a recognized hash as-is, so a "CSV (All)" file
     * written with "Include password hashes" moves an account between
     * servers with its password intact. Anything else is a password somebody
     * typed into the file, and storing that raw would leave an account no
     * password can ever open, because passwordValidate() compares against a
     * hash.
     *
     * The two shapes are the two passwordValidate() accepts: anything
     * password_hash() produced, and the bare 32-hex MD5 a 1.5 export can
     * carry, which the first login upgrades. A typed password that is
     * exactly 32 hex characters reads as MD5; that is the price of taking a
     * 1.5 file unchanged.
     *
     * @param string $value the imported value
     *
     * @return bool
     */
    public static function isStoredHash($value)
    {
        $value = (string)$value;
        return !empty(password_get_info($value)['algo'])
            || (bool)preg_match('#^[a-f0-9]{32}$#i', $value);
    }
    /**
     * Records a refused credential.
     *
     * Here rather than in validatePw() or loginPost() because this is the
     * one funnel every password check reaches: the web login form goes
     * through validatePw(), the iPXE menu and service/checkcredentials.php
     * call this directly, and authenticateOnly() does too. Auditing at any
     * of those would cover a quarter of them, which is exactly the gap ADR
     * 0021 recorded for fog_login_failed.log -- a file written only by the
     * web form, and retired in merge 9 once this covered all four.
     *
     * NO REASON IS RECORDED, and that is a decision rather than an
     * omission. The reasons available here are "no such account", "wrong
     * password", "account is external and nothing vouched for it" and
     * "wrong user type" -- and writing which one it was into a readable log
     * is user enumeration with an audit badge. The username, the address,
     * the time and the fact of refusal are the facts worth keeping.
     *
     * The subject is the ATTEMPTED name, and subjectID stays 0 unless the
     * account resolved: an id here would assert that the attempt named a
     * real account, which is the same disclosure.
     *
     * The one exception is a disabled account (#3158 U5a), which records
     * $reason. An administrator turned the account off, so the row says that
     * a turned-off account was tried. The caller still gets the answer a
     * wrong password gets, so nothing reaches the person signing in.
     *
     * @param string $username the name that was attempted
     * @param object $tmpUser  the account it resolved to, if any
     * @param string $reason   the text for the row, '' for none
     *
     * @return void
     */
    private static function _auditLoginFailure($username, $tmpUser = null, $reason = '')
    {
        // No name presented is not a failed attempt, it is no attempt.
        // RouteAuth::_testAuth() calls passwordValidate() with whatever basic
        // auth produced, which is a pair of empty strings on every API
        // request that carries no Authorization header at all -- and those
        // are ordinary traffic, not credential guesses. Recording them would
        // bury the real ones.
        if ('' === trim((string)$username)) {
            return;
        }
        Audit::record(
            [
                'type' => Audit::LOGIN_FAILED,
                'outcome' => Audit::DENIED,
                'subjectType' => 'user',
                'subjectID' => 0,
                'subjectLabel' => (string)$username,
                // The actor IS the attempted name. Falling back to the
                // machine actor here would record every failed login as
                // something FOG did to itself.
                'createdBy' => (string)$username,
                'authSource' => $tmpUser instanceof User
                    ? (string)$tmpUser->get('authsource')
                    : '',
                'text' => (string)$reason,
                'renderable' => 1
            ]
        );
    }
    /**
     * Does the work of one password check for a refusal that did none.
     *
     * A refusal without a check answers faster than a wrong password does,
     * and that difference tells a stranger which names exist.
     *
     * Returns nothing, so the result can never accept a sign-in.
     *
     * @param string $username      the name that was attempted
     * @param string $password      the password that was attempted
     * @param bool   $authenticated whether a plugin confirmed the person
     *
     * @return void
     */
    private static function _spendPasswordCheck($username, $password, $authenticated)
    {
        // A confirmed person proved the password to the directory already.
        if (true === $authenticated) {
            return;
        }
        // An API request with no credentials is no attempt. It is ordinary
        // traffic and must stay cheap.
        if ('' === (string)$username && '' === (string)$password) {
            return;
        }
        password_verify((string)$password, self::NO_ACCOUNT_HASH);
    }
    /**
     * The audit text of every refusal of a disabled account.
     *
     * One string, so a search of the audit log for disabled accounts finds
     * every way in that refused one.
     */
    const DISABLED_REASON = 'account disabled';
    /**
     * Whether this account is turned off (#3158 U5a).
     *
     * A disabled account keeps its row, its roles and its tokens, and no way
     * in accepts it: passwordValidate() (the form, the iPXE menu, FOS, Basic),
     * establishSession() (OIDC, LDAP Kerberos), sessionPermittedHere() (an
     * existing session, the remember-me replay), APIToken::refusal(), the
     * legacy fog-user-token, the OAuth token endpoint, impersonation and a
     * boot PIN. Enabling it again gives all of them back.
     *
     * Reads this object's own row. Every caller tests an object it loaded
     * on this request, so the answer is the stored one. Anything that is not
     * a non-zero number reads as enabled: a NULL, and the absent column of a
     * database that has not yet run gh3158-user-disabled. An upgrade must not
     * lock everybody out before its schema step runs. A row that cannot be
     * read at all leaves the account not valid, and every caller refuses an
     * account that is not valid first.
     *
     * A new way in that holds an object it did not load itself (a hook's or
     * a provider's) asks storedDisabled() instead.
     *
     * @return bool
     */
    public function isDisabled()
    {
        return 1 === self::_flag($this->get('disabled'));
    }
    /**
     * Whether the stored account with this id is disabled.
     *
     * For a caller holding an object it did not load: passwordValidate()
     * may get its account from a USER_LOGGING_IN listener, and
     * establishSession() is handed whatever its provider built. A fresh
     * read is the stored answer. An account that cannot be read is refused.
     *
     * @param int $id the account
     *
     * @return bool
     */
    public static function storedDisabled($id)
    {
        $account = new self((int)$id);
        return !$account->isValid() || $account->isDisabled();
    }
    /**
     * Records that a session of this disabled account was refused.
     *
     * For the two session gates, which refuse without a password check of
     * their own: LoadGlobals dropping an existing session, and
     * _isLoggedIn() refusing a remember-me replay. The same denied row as
     * every other refusal of a disabled account.
     *
     * @return void
     */
    public function auditDisabledSession()
    {
        self::_auditLoginFailure(
            (string)$this->get('name'),
            $this,
            self::DISABLED_REASON
        );
    }
    /**
     * Whether this account is barred from interactive sign-in.
     *
     * An API-only account is a service account: it may hold API tokens and
     * act with its roles over REST, and no browser session may ever be made
     * for it. Four separate places enforce that, because FOG has several
     * separate ways a session comes into existence or is reused, and no
     * single one of them sits downstream of the others:
     *
     *   - passwordValidate(), which is where the local password and the
     *     iPXE menu login both land, and which is the ONLY one of these
     *     that runs before the remember-me cookie is minted;
     *   - establishSession(), where a provider that proves an identity by
     *     itself (OIDC today) hands over;
     *   - _isLoggedIn(), which the remember-me replay in ProcessLogin acts
     *     on, and which catches a cookie issued before the flag was set;
     *   - LoadGlobals, which drops an existing session on its next request.
     *     _isLoggedIn() alone did not: most of its callers ignore its
     *     return, so an account marked while signed in kept its session.
     *
     * Reads the column rather than caching the answer: the flag can be set
     * while the account is signed in, and the point of the last check is
     * that the very next request stops.
     *
     * @return bool
     */
    public function isAPIOnly()
    {
        return 1 === self::_flag($this->get('apionly'));
    }
    /**
     * An API-only or disabled value as it is stored: 1 or 0.
     *
     * MySQL stores '01', ' 1' and '1e0' as 1, so a test for '1' alone let
     * them pass the last-administrator guard (#3719). Every number that is
     * not zero is 1, so a doubtful value is judged, not let through.
     * Anything that is not a number has no answer: '1abc' would be stored
     * as 1 and 'true' as 0.
     *
     * @param mixed $value the value to read
     *
     * @return int|null null when the value is not one
     */
    private static function _flag($value)
    {
        if (is_string($value)) {
            // is_numeric() accepts a space at the end only from PHP 8 on.
            $value = trim($value);
        }
        if (null === $value || '' === $value || is_bool($value)) {
            return (int)$value;
        }

        return is_numeric($value) ? (int)(0.0 !== (float)$value) : null;
    }
    /**
     * The per-request cache of allowedNetworks(), keyed by user id.
     *
     * @var array
     */
    private static $_networkCache = [];
    /**
     * Whether the last networkAllows() refused because it could not read the
     * lists. It changes the text of a refusal only, never the answer.
     *
     * @var bool
     */
    private $_networksUnread = false;
    /**
     * Forget the cached allowed networks (after a role write).
     *
     * @return void
     */
    public static function resetNetworkCache()
    {
        self::$_networkCache = [];
    }
    /**
     * The address the current request came from.
     *
     * REMOTE_ADDR and nothing else. X-Forwarded-For is written by the
     * caller, so trusting it would let anyone name an allowed address for
     * themselves (the same rule FOGClient applies). Behind a reverse proxy
     * every request carries the proxy's address, which is why the help text
     * on the field says so. Falls back to $_SERVER because filter_input()
     * returns null under the CLI.
     *
     * @return string The address, or '' when there is none (CLI).
     */
    public static function requestAddress()
    {
        $ip = filter_input(INPUT_SERVER, 'REMOTE_ADDR');
        if (!$ip) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        }
        return trim((string)$ip);
    }
    /**
     * The networks this user may sign in and use the API from.
     *
     * The union of the lists of EVERY role the user holds, directly
     * (roleUserAssoc) or through a user group (userGroupMembers +
     * roleUserGroupAssoc), counting only roles whose list is not empty. An
     * empty result means the user is unrestricted. A role with no list does
     * not open the gate: otherwise holding any harmless role would bypass
     * the restriction a stricter role sets.
     *
     * This is a gate on browser sessions and the REST API only, never a
     * filter on permissions. The iPXE menu checks permissions
     * (IpxeBootMenu), so filtering them by address would break the case the
     * feature exists for: the same user starting a task from the boot menu
     * from any address.
     *
     * @param array $overrides Role id => normalized list, replacing that
     *                         role's stored value. Only the self-lockout
     *                         guard in Role::save() uses this, to ask "what
     *                         if the role said this"; such a call is not
     *                         cached.
     *
     * @return array|null The entries, one address or CIDR each. Null when they
     *                    could not be read.
     */
    public function allowedNetworks(array $overrides = [])
    {
        $userID = (int)$this->get('id');
        if ($userID < 1) {
            return [];
        }
        if (!count($overrides) && isset(self::$_networkCache[$userID])) {
            return self::$_networkCache[$userID];
        }
        $sql = 'SELECT `rID`, `rAllowedNetworks` '
            . 'FROM `roles` '
            . 'JOIN `roleUserAssoc` ON `ruaRoleID` = `rID` '
            . 'WHERE `ruaUserID` = :userid '
            . 'UNION '
            . 'SELECT `rID`, `rAllowedNetworks` '
            . 'FROM `roles` '
            . 'JOIN `roleUserGroupAssoc` ON `rugRoleID` = `rID` '
            . 'JOIN `userGroupMembers` ON `ugmGroupID` = `rugGroupID` '
            . 'WHERE `ugmUserID` = :usergroupid';
        $rows = self::$DB
            ->query(
                $sql,
                [],
                ['userid' => $userID, 'usergroupid' => $userID]
            )
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        // 1146 and 1054: the table or the column is not there yet, before the
        // schema update that an administrator must be able to reach. No role
        // can have a list then.
        if (!empty(self::$DB->error)
            && !in_array((int)self::$DB->errorCode, [1146, 1054], true)
        ) {
            return null;
        }
        $entries = [];
        foreach ((array)$rows as $row) {
            $value = (string)($row['rAllowedNetworks'] ?? '');
            $rid = (int)($row['rID'] ?? 0);
            if (array_key_exists($rid, $overrides)) {
                $value = (string)$overrides[$rid];
            }
            $parts = Role::splitNetworks($value);
            $entries = array_merge($entries, $parts);
        }
        $entries = array_values(array_unique($entries));
        if (!count($overrides)) {
            self::$_networkCache[$userID] = $entries;
        }
        return $entries;
    }
    /**
     * Whether this account may hold a browser session on this request.
     *
     * The one test both session gates run: LoadGlobals for an existing
     * session and _isLoggedIn() for a remember-me replay. One method so the
     * two can never disagree. False for a disabled account, for an API-only
     * account, and for an account whose roles restrict it to networks this
     * request is not from. A disabled account's session ends on its next
     * request, because both callers test an object loaded on this request.
     *
     * @return bool
     */
    public function sessionPermittedHere()
    {
        return !$this->isDisabled()
            && !$this->isAPIOnly()
            && $this->networkAllows(self::requestAddress());
    }
    /**
     * Whether this user may use the web UI and the API from an address.
     *
     * No list means unrestricted. An empty address with a list in force is
     * refused, and so is a list that could not be read, the same as
     * FOGBase::hostKeySourceAllowed().
     *
     * Loopback gets NO exception. A reverse proxy on the FOG server itself
     * makes every request arrive from 127.0.0.1, so an always-allowed
     * loopback would let everyone through from anywhere, and nothing would
     * say so. A role that must allow the server itself lists 127.0.0.1.
     * Recovery from a lockout is another unrestricted administrator, or
     * clearing roles.rAllowedNetworks in the database; Role::save() refuses
     * the edit that would lock out the person making it.
     *
     * The gates are exactly four, and each guards a different way in:
     * establishSession() (a new sign-in, whichever provider vouched for it),
     * LoadGlobals (an existing session, on every request: a session that
     * moved address, a role edited while signed in, a replayed cookie),
     * _isLoggedIn() (the remember-me replay in ProcessLogin, which acts on
     * its return) and Route for token and basic-auth API clients, which
     * never have a session. passwordValidate() and
     * authenticate() get NO check, deliberately: the iPXE menu and
     * service/checkcredentials.php (FOS) share them, and both must keep
     * working from any address.
     *
     * @param string $ip        The address to test.
     * @param array  $overrides See allowedNetworks().
     *
     * @return bool
     */
    public function networkAllows($ip, array $overrides = [])
    {
        $list = $this->allowedNetworks($overrides);
        $this->_networksUnread = null === $list;
        if (null === $list) {
            return false;
        }
        if (!count($list)) {
            return true;
        }
        $ip = trim((string)$ip);
        if ('' === $ip) {
            return false;
        }
        return Role::networkListAllows($ip, $list);
    }
    /**
     * The text for a refusal of networkAllows(): the database when that is
     * the cause, else the text of the caller.
     *
     * @param string $denied The text when the address is not on the list.
     *
     * @return string
     */
    public function networkRefusalText($denied)
    {
        return $this->_networksUnread
            ? _('The allowed networks could not be read from the database. Try again.')
            : $denied;
    }
    /**
     * The domain that a person chose on the sign-in form, in one spelling.
     *
     * @param mixed $domain the choice, null for none
     *
     * @return string|false '' for no choice, SIGN_IN_LOCAL, a domain in lower
     *                      case, or false for a value that no form offers
     */
    private static function _signInDomain($domain)
    {
        if (null === $domain) {
            return '';
        }
        if (!is_string($domain)) {
            return false;
        }
        $domain = strtolower(trim($domain));
        return '' === $domain
            || self::SIGN_IN_LOCAL === $domain
            || 1 === preg_match(self::SIGN_IN_DOMAIN, $domain)
            ? $domain
            : false;
    }
    /**
     * Refuses, and records, a sign-in with a domain that no plugin vouched for.
     *
     * A person who chose a domain means the account of that directory. So
     * the typed name must not lead to a local account with the same name, and
     * the password is not compared with one. A plugin can vouch only for an
     * account of a directory, as in every other sign-in.
     *
     * The refusal writes the audit row and does the work of a wrong password.
     * It gives no reason.
     *
     * @param string|false $domain        the result of _signInDomain()
     * @param string       $username      the name that was attempted
     * @param string       $password      the password that was attempted
     * @param mixed        $account       the account that a plugin gave
     * @param mixed        $authenticated whether a plugin vouched for it
     *
     * @return bool true when the sign-in is refused and recorded
     */
    private static function _refuseUnvouchedDomain($domain, $username, $password, $account, $authenticated)
    {
        if ('' === $domain || self::SIGN_IN_LOCAL === $domain) {
            return false;
        }
        if (true === $authenticated
            && $account instanceof self
            && $account->isValid()
            && '' !== trim((string)$account->get('authsource'))
        ) {
            return false;
        }
        self::_auditLoginFailure($username, $account);
        self::_spendPasswordCheck($username, $password, false);
        return true;
    }
    /**
     * Validates the users password and user
     *
     * The $adminTest parameter is gone. It made the credential typed into
     * the old delete re-authentication prompt belong to a uType 0 account --
     * pre-RBAC shorthand for "not a mobile user". Under roles the tiering is
     * the role's job. That prompt is gone too: delete now asks for
     * confirmation, not a password.
     *
     * @param string            $username the username to test
     * @param string            $password the password to test
     * @param bool              $remember Are we remembering user?
     * @param string|false|null $domain   the domain that the person chose on
     *                                    the directory page, SIGN_IN_LOCAL for
     *                                    the page for local accounts, null or
     *                                    '' without such pages. false, as every
     *                                    other value, is refused
     *
     * @return bool
     */
    public function passwordValidate(
        $username,
        $password,
        $remember = false,
        $domain = null
    ) {
        // The web form and the API answered before this. The logins from
        // iPXE and FOS come here, and theirs is refused, not ended: a quick
        // registration goes on without one.
        if (self::$pluginsUnread) {
            self::_auditLoginFailure($username);
            return false;
        }
        /**
         * Test the username for funky characters and return
         * immediately if found.
         */
        $test = preg_match(
            self::PATTERN,
            $username
        );
        $tmpUser = new User();
        // An external provider (LDAP today, any auth plugin tomorrow) sets
        // this to true to state that it has already proven the identity
        // against its own directory. Without it a plugin had no way to say
        // "this person is who they claim" and its only option was to write
        // the directory password into uPass so the compare below would pass
        // -- which is why FOG has been storing bcrypt hashes of live AD
        // passwords. It is honored ONLY for accounts carrying an
        // authsource stamp, so it can never be used to bypass the password
        // of a local account.
        $authenticated = false;
        $domain = self::_signInDomain($domain);
        // A malformed domain is refused below, and no plugin gets the password.
        if (false !== $domain) {
            // asSignIn(): a directory plugin stores the roles the directory
            // grants here. An account still signed in does not judge them.
            Authorization::asSignIn(
                static function () use ($username, $password, $domain, &$tmpUser, &$authenticated) {
                    self::$HookManager->processEvent(
                        'USER_LOGGING_IN',
                        [
                            'username' => $username,
                            'password' => $password,
                            'domain' => $domain,
                            'user' => &$tmpUser,
                            'authenticated' => &$authenticated
                        ]
                    );
                }
            );
        }
        // On this FOG server only the local password counts. A plugin can
        // refuse the sign-in, and cannot vouch for it.
        if (self::SIGN_IN_LOCAL === $domain) {
            $authenticated = false;
        }
        if (self::_refuseUnvouchedDomain($domain, $username, $password, $tmpUser, $authenticated)) {
            return false;
        }
        $ident = (int)$tmpUser->get('id');
        if (!$tmpUser->isValid()) {
            $tmpUser = (new User())
                ->set('name', $username)
                ->load('name');
        }
        $isExternal = ('' !== trim((string)$tmpUser->get('authsource')));
        // An externally sourced account has no usable local password, so a
        // local credential must never authenticate it. This is the check
        // that makes a leftover shadow row harmless: with the auth plugin
        // uninstalled or its server unreachable nothing vouches for the
        // account, and the row stops being a login. It also replaces the
        // LDAP plugin's own isLdapType() guard, which never fired because
        // USER_TYPE_HOOK rewrote the type it tested one block earlier.
        if ($isExternal && true !== $authenticated) {
            self::_auditLoginFailure($username, $tmpUser);
            self::_spendPasswordCheck($username, $password, $authenticated);
            return false;
        }
        /*
         * An API-only account has no interactive login, whoever vouches for
         * it. Refused HERE rather than only at establishSession() because
         * this method mints the remember-me cookie and its userAuths row a
         * few lines below: refusing downstream would leave a working
         * two-day credential behind for a login that was rejected.
         *
         * Placed after the external check so a directory-sourced service
         * account is still refused for the reason that applies first, and
         * before the password compare so nothing is learned about the
         * stored credential either way.
         *
         * Recorded as an ordinary failed login, which is what it is: the
         * row carries the presented name and the attempt is visible beside
         * every other one rather than in a category of its own.
         */
        if ($tmpUser->isValid() && $tmpUser->isAPIOnly()) {
            self::_auditLoginFailure($username, $tmpUser);
            self::_spendPasswordCheck($username, $password, $authenticated);
            return false;
        }
        /*
         * A disabled account has no way in, whoever vouches for it (#3158
         * U5a). Here, before the password compare and before the remember-me
         * cookie, for the reasons the API-only refusal above gives. Read
         * from the stored row: a USER_LOGGING_IN listener may have handed
         * over an object it built itself. The caller gets false, which is
         * what a wrong password gets.
         */
        if ($tmpUser->isValid() && self::storedDisabled($tmpUser->get('id'))) {
            self::_auditLoginFailure($username, $tmpUser, self::DISABLED_REASON);
            self::_spendPasswordCheck($username, $password, $authenticated);
            return false;
        }
        if (!$isExternal
            && $tmpUser->isValid()
            && preg_match('#^[a-f0-9]{32}$#i', $tmpUser->get('password'))
            && md5($password) === $tmpUser->get('password')
        ) {
            // The person who signs in changes their own row. An account that
            // is still signed in does not judge it.
            Authorization::asSignIn(
                static function () use ($tmpUser, $password) {
                    $tmpUser
                        ->set('password', $password)
                        ->save();
                }
            );
        }
        // $isExternal implies $authenticated by the guard above, which
        // returned for every other external case.
        $passValid = $isExternal ? true : (bool)password_verify(
            $password,
            $tmpUser->get('password')
        );
        $type = $tmpUser->get('type');
        $typeIsValid = self::typeSignsIn($type);
        if (!$test
            || $ident < 0
            || !$tmpUser->isValid()
            || !$typeIsValid
            || !$passValid
        ) {
            self::_auditLoginFailure($username, $tmpUser);
            // password_verify() above does no work when the stored value is
            // no hash: an unknown name has none, and a 1.5 account can hold
            // an MD5.
            if (empty(password_get_info((string)$tmpUser->get('password'))['algo'])) {
                self::_spendPasswordCheck($username, $password, $authenticated);
            }
            return false;
        }
        $this
            ->set('id', $tmpUser->get('id'))
            // Not the typed name. A directory plugin can sign a person in to
            // an account that has another name.
            ->set('name', $tmpUser->get('name'))
            ->set('password', '', true)
            ->set('type', $type);
        unset($tmpUser);
        if ($remember && $passValid) {
            $this->_issueRememberMe();
        }
        return $passValid;
    }
    /**
     * Mints the remember-me cookies and their userAuths row for this user.
     *
     * Split out of passwordValidate() so validatePw() can issue it AFTER
     * establishSession() has accepted the sign-in. Issued before, a sign-in
     * refused by the role network gate would leave a working two-day
     * credential behind. passwordValidate() still calls it when asked to
     * remember, so third-party callers keep their behavior.
     *
     * @return void
     */
    private function _issueRememberMe()
    {
        // Remember-me is per-user, carried by the foguserauth* cookies
        // and UserAuth token below. It must NOT touch the shared
        // FOG_ALWAYS_LOGGED_IN setting -- doing so disabled the
        // inactivity timeout for every user, install-wide.
        // Setup Cookie stuff.
        $current_time = self::nicedate()->getTimestamp();
        $cookieexp = $current_time + (2 * 24 * 60 * 60);
        $password = self::getToken(16);
        $selector = self::getToken(32);
        $expire = self::niceDate()
            ->setTimestamp($cookieexp)
            ->format('Y-m-d H:i:s');
        self::setAuthCookie('foguserauthpass', $password, $cookieexp);
        self::setAuthCookie('foguserauthsel', $selector, $cookieexp);

        // Trim expired tokens before adding a new one; this is the
        // only point at which the userAuths table grows.
        UserAuth::reapExpired();

        // Build and create authorization/authentication system.
        $password_hash = UserAuth::generateHash($password);
        $selector_hash = UserAuth::generateHash($selector);
        $auth = (new UserAuth())
            ->set('userID', $this->get('id'))
            ->set('expire', $expire)
            ->set('selector', $selector_hash)
            ->set('password', $password_hash)
            ->save();

        // Set the id in the cookie for this particular auth item.
        self::setAuthCookie('foguserauthid', $auth->get('id'), $cookieexp);
    }
    /**
     * Proves an identity, and does nothing else.
     *
     * Split out of validatePw() because proving who someone is and giving
     * them a browser session are two different things, and only one of them
     * belongs to a caller that has no browser. The iPXE boot menu and
     * service/ipxe/advanced.php both want a yes/no about a credential; they
     * went through validatePw(), which unconditionally started a PHP session
     * and stamped $_SESSION['FOG_USER'] -- so a PXE menu login minted a
     * server-side authenticated session that nothing would ever present a
     * cookie for. Harmless-looking, but it is an authenticated session
     * created by a request that cannot hold one.
     *
     * No session, no cookies, no login history entry: passwordValidate()
     * touches none of those with $remember false, which is what makes this
     * split clean rather than a reimplementation.
     *
     * @param string $username the username
     * @param string $password the password
     *
     * @return self populated on success, an invalid User otherwise
     */
    public function authenticate($username, $password)
    {
        if (!$this->passwordValidate($username, $password, false)) {
            return new self(0);
        }
        return $this;
    }
    /**
     * How this session was established, or '' when there is no session.
     *
     * Read this rather than users.uAuthSource when the question is about the
     * REQUEST. uAuthSource is a property of the ACCOUNT -- where its identity
     * lives -- and the two genuinely differ: an account homed in LDAP or an
     * IdP can still be carrying a local password, and the point of asking is
     * usually to find out which of the two got someone in just now.
     *
     * Answers after session_write_close() too (Identity::sessionValue()).
     *
     * @return string
     */
    public static function sessionAuthSource()
    {
        return (string)Identity::sessionValue('FOG_AUTH_SOURCE');
    }
    /**
     * Reduce a caller-supplied auth source to something safe to record.
     *
     * Normalized, not trusted: the value reaches the history table and a
     * session key, and a provider plugin supplies it. Anything that is not a
     * plain slug is recorded as unknown rather than passed through, because
     * "we do not know how this session was made" is a fact worth keeping and
     * is safer than storing whatever was handed over.
     *
     * Public so it can be exercised without a database; nothing else calls it.
     *
     * @param string $source The value as supplied.
     *
     * @return string
     */
    public static function normalizeAuthSource($source)
    {
        $source = strtolower(trim((string)$source));
        if (!preg_match('#^[a-z0-9][a-z0-9_-]{0,31}$#', $source)) {
            return self::AUTH_SOURCE_UNKNOWN;
        }
        return $source;
    }
    /**
     * Puts this account's preferred language into the session.
     *
     * Into the SESSION, because that is the only place a request's language
     * can come from: commons/text.php builds $foglang before LoadGlobals
     * knows who is signed in, and Initiator reads $_SESSION['FOG_LANG'] for
     * that. So this is called where a session becomes this account's (a
     * sign-in, a remember-me return, a save of the preference), and the
     * page after it is in the chosen language.
     *
     * No preference means FOG_DEFAULT_LOCALE, the language the login page
     * is shown in. A store that cannot be read is not a reason to refuse a
     * sign-in, so it also means the default.
     *
     * @return void
     */
    public function applyLanguagePref(): void
    {
        if (!$this->isValid()) {
            return;
        }
        $lang = '';
        try {
            $lang = trim(
                (string)(new UserPrefManager())->fetch(
                    (int)$this->get('id'),
                    self::LANGUAGE_PREF
                )
            );
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: this runs inside every sign-in,
            // and an Error from the read must not refuse one.
        }
        \Initiator::language(
            '' !== $lang ? $lang : (string)self::getSetting('FOG_DEFAULT_LOCALE')
        );
    }
    /**
     * Turns an already-proven identity into a logged-in browser session.
     *
     * The other half of the authenticate() split. Everything here needs a
     * session to exist and a browser to carry it, so nothing here may run
     * for the iPXE callers.
     *
     * $source records WHICH mechanism proved the identity, and it exists for
     * two later jobs rather than for its own sake. Audit: "logged in" in the
     * history table cannot presently distinguish a password from an identity
     * provider, so an install adopting SSO loses the ability to answer how
     * someone got in. Break-glass: an IdP outage must leave local password
     * login working, and the checks that guarantee that need to be able to
     * count sessions by how they were made, not by what the account looks
     * like.
     *
     * Defaults to 'password' so every existing caller -- validatePw() and
     * whatever third-party code calls it -- keeps the meaning it already had.
     *
     * @param string $source Slug naming the mechanism, e.g. 'password', 'oidc'.
     *
     * @return self
     */
    public function establishSession($source = self::AUTH_SOURCE_PASSWORD)
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $source = self::normalizeAuthSource($source);
        /*
         * The provider-facing half of the API-only refusal. A provider that
         * proves an identity by its own means never reaches
         * passwordValidate() -- OIDC calls straight in here -- so without
         * this an API-only account would still get a browser session from
         * any configured identity provider.
         *
         * Throws rather than returning an invalid user because the callers
         * differ in what they do with a return value and agree on what they
         * do with an exception: OIDC's flow ignores the return entirely and
         * wraps the whole callback in a catch that shows the message, and
         * ProcessLogin::loginPost() does the same. A quiet return would be
         * a sign-in that appears to succeed and lands nowhere.
         */
        if ($this->isAPIOnly()) {
            throw new \Exception(
                _('This account is for API access only and cannot sign in.')
            );
        }
        if (self::$FOGUser->isValid()) {
            $type = self::$FOGUser->get('type');
            self::$HookManager->processEvent(
                'USER_TYPE_HOOK',
                ['type' => &$type]
            );
            $this
                ->set('id', self::$FOGUser->get('id'))
                ->set('name', self::$FOGUser->get('name'))
                ->set('password', '', true)
                ->set('type', $type);
        }
        /*
         * A disabled account gets no session (#3158 U5a). After the rebind
         * above, for the reason Gate A below gives: the id stamped into the
         * session is the account to test. A provider that proves an identity
         * itself (OIDC, LDAP Kerberos) reaches here without
         * passwordValidate(). Read from the stored row, because a provider
         * hands over an object it built. The message is the one a wrong
         * password shows (ProcessLogin::loginPost()), so the refusal does not
         * say the account exists.
         */
        if (self::storedDisabled($this->get('id'))) {
            self::_auditLoginFailure(
                (string)$this->get('name'),
                $this,
                self::DISABLED_REASON
            );
            throw new \Exception(_('Invalid Login'));
        }
        /*
         * Gate A of the role network restriction (see networkAllows()).
         * AFTER the block above, deliberately: that block can replace this
         * object's id with self::$FOGUser's, and the id written into the
         * session on the next line is the account that must be tested.
         * Testing before it would test an account that never gets the
         * session. Every session is made here, whichever provider vouched
         * for the identity, so one check covers the password form and OIDC.
         * Throws for the same reason the API-only refusal does: OIDC's
         * callback ignores a return value and shows an exception's message.
         *
         * Recorded as a failed login, so the refusal sits beside every other
         * one. A refused sign-in also leaves no remember-me row behind,
         * because validatePw() issues that only after this returns.
         */
        if (!$this->networkAllows(self::requestAddress())) {
            self::_auditLoginFailure((string)$this->get('name'), $this);
            throw new \Exception(
                $this->networkRefusalText(
                    _('Your role does not allow sign-in from this network.')
                )
            );
        }
        $this->_startSignIn();
        $_SESSION['FOG_AUTH_SOURCE'] = $source;
        // Every sign-in comes through here, so this is where the account's
        // preferred language replaces the default the login page was shown
        // in.
        $this->applyLanguagePref();
        // Every successful session is made here -- the password form through
        // validatePw(), OIDC through the plugin, any future provider the
        // same way -- so this is the one call that records a login for all
        // of them. AFTER the stamp above, so Audit reads the source this
        // session was actually made with rather than the one it replaced.
        Audit::record(
            [
                'type' => Audit::LOGIN,
                'outcome' => Audit::ALLOWED,
                'subjectType' => 'user',
                'subjectID' => (int)$this->get('id'),
                'subjectLabel' => (string)$this->get('name'),
                'createdBy' => (string)$this->get('name'),
                'authSource' => $source,
                'renderable' => 1
            ]
        );
        // Tell them if an administrator viewed their account since they were
        // last here (ADR 0033). AFTER the login row above, deliberately: the
        // query bounds on the newest auth.login for this user, so writing it
        // first is what stops this login from being compared against itself
        // and re-announcing the same visit at every sign-in.
        //
        // A toast rather than a mail or a banner, because setMessage()
        // survives the redirect the login is about to do and needs no new
        // delivery mechanism. Off if FOG_IMPERSONATION_NOTIFY says so; the
        // audit row is written either way.
        Identity::notifyViewed((int)$this->get('id'));
        self::log(
            sprintf(
                '%s %s (%s).',
                $this->get('name'),
                _('user successfully logged in'),
                $source
            ),
            0,
            0,
            0,
            $this
        );
        $this->_isLoggedIn(false);
        return $this;
    }
    /**
     * Validates only the user and password
     *
     * Authenticates AND establishes a session, which is what every existing
     * caller expects. Kept whole so third-party callers keep working; the
     * two halves are available separately above.
     *
     * @param string            $username the username
     * @param string            $password the password
     * @param bool              $remember Are we remembering user?
     * @param string|false|null $domain   as for passwordValidate()
     *
     * @return object
     */
    public function validatePw(
        $username,
        $password,
        $remember = false,
        $domain = null
    ) {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        // A name with funky characters is refused before passwordValidate(),
        // so no plugin sees it (#3633). D: the `$` of PATTERN would allow a
        // final newline.
        $test = preg_match(
            self::PATTERN . 'D',
            (string)$username
        );
        // $remember is passed as false: the remember-me credential is issued
        // below, after establishSession() has accepted the sign-in, so a
        // sign-in refused by the role network gate leaves none behind.
        if (!$test) {
            self::_auditLoginFailure($username);
        } elseif ($this->passwordValidate($username, $password, false, $domain)) {
            $session = $this->establishSession();
            if ($remember) {
                $this->_issueRememberMe();
            }
            return $session;
        }
        self::log(
            sprintf(
                '%s %s.',
                $this->get('name'),
                _('user failed to login')
            ),
            0,
            0,
            0,
            $this
        );
        self::$EventManager->notify(
            'LoginFail',
            ['Failure' => $username]
        );
        self::$HookManager->processEvent(
            'LoginFail',
            [
                'username' => &$username,
                'password' => &$password
            ]
        );
        // A refused name is never an account, also on a loaded object.
        return $test ? $this : new self(0);
    }
    /**
     * Sets the passed value
     *
     * @param string $key      the key to set
     * @param mixed  $value    the value to set
     * @param bool   $override to override the setter
     *
     * @return object
     */
    public function set(
        $key,
        $value,
        $override = false
    ) {
        if ($this->key($key) == 'password'
            && !$override
        ) {
            $value = self::generateHash($value);
        }
        // A value that is no flag stays as it came: the API and save() refuse it.
        if (in_array($this->key($key), ['apionly', 'disabled'], true)) {
            $value = self::_flag($value) ?? $value;
        }
        // The API token is stored as its hash (#3169). Loading a row writes
        // $this->data directly, not through set(), so a stored hash is never
        // hashed twice. The token lookup sets the presented token here too,
        // so it finds the row by the same hash.
        if ($this->key($key) == 'token'
            && !$override
        ) {
            $value = self::apiTokenHash($value);
        }
        // Set after a sign-in did, this is the decision of the new caller.
        if ('api' === $this->key($key)) {
            $this->_apiBySignIn = false;
        }
        return parent::set($key, $value);
    }
    /**
     * Applies the "Allow API" of a server or provider at a sign-in (#4226).
     *
     * The rule for every sign-in plugin, and the only place where a sign-in
     * turns API access on for an account that exists:
     *
     *   on,              not allowed       -> off, by the sign-in
     *   off by sign-in,  allowed and sure  -> on
     *   everything else                    -> nothing is written
     *
     * So an off by an administrator stays off. The row is read and locked in
     * the transaction that writes it, so an administrator who turns API
     * access off at the same time wins.
     *
     * @param bool $allowed whether the server or provider allows API access
     * @param bool $sure    false when a server before it did not answer
     *
     * @throws \Throwable when the account cannot be read or stored
     *
     * @return void
     */
    public function directoryApi(bool $allowed, bool $sure): void
    {
        $hasOffBy = self::_hasApiOffBy();
        $this->_withApiLock(function () use ($allowed, $sure, $hasOffBy) {
            $row = self::_lockedApi((int)$this->get('id'), $hasOffBy);
            if (null === $row) {
                throw self::_unreadable();
            }
            // What the row holds now, not what this object loaded.
            $this->data = $row + $this->data;
            $this->original = $row + $this->original;
            unset($this->dirty['api'], $this->dirty['apiOffBy']);
            if (1 === $row['api']) {
                if ($allowed) {
                    return;
                }
                $this->endDirectoryApi();
            } elseif ($allowed && $sure && self::API_OFF_BY_SIGN_IN === ($row['apiOffBy'] ?? '')) {
                $this->startDirectoryApi(true);
            } else {
                return;
            }
            if (!$this->save()) {
                throw new \Exception(
                    _('The API access of the account could not be stored.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
        });
    }
    /**
     * Turns API access off on this object, by the sign-in. An object that is
     * off stays as it is, so an off by an administrator stays theirs.
     *
     * Saves nothing. For a caller that holds the lock on the row already.
     *
     * @return void
     */
    public function endDirectoryApi(): void
    {
        if (1 === self::_flag($this->get('api'))) {
            $this->startDirectoryApi(false);
        }
    }
    /**
     * Sets the API access that a new account of a directory starts with.
     *
     * Saves nothing.
     *
     * @param bool $allowed false: off, until a sure sign-in allows it
     *
     * @return void
     */
    public function startDirectoryApi(bool $allowed): void
    {
        $this->set('api', (int)$allowed)
            ->set('apiOffBy', $allowed ? '' : self::API_OFF_BY_SIGN_IN);
        $this->_apiBySignIn = true;
    }
    /**
     * Whether users.uAPIOffBy exists. New code runs before its schema step
     * does, and nobody may be locked out then.
     *
     * @throws \Exception code 500 when the columns cannot be read
     *
     * @return bool
     */
    private static function _hasApiOffBy(): bool
    {
        try {
            $columns = DatabaseManager::tableColumns('users');
        } catch (\PDOException $e) {
            $columns = [];
        }
        // An empty list is a failed read, not a table without the column.
        if (!$columns) {
            throw self::_unreadable();
        }
        return in_array('uapioffby', $columns, true);
    }
    /**
     * The error of an account that could not be read. Such a read must never
     * count as "no such account" or as "a sign-in did it".
     *
     * @return \Exception
     */
    private static function _unreadable(): \Exception
    {
        return new \Exception(
            _('The account could not be read.'),
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
        );
    }
    /**
     * Reads the API access of a stored account and locks its row.
     *
     * A locking read gives the newest row. A plain SELECT inside a
     * transaction gives the row as it was at the first read.
     *
     * @param int  $id       the account
     * @param bool $hasOffBy the answer of _hasApiOffBy()
     *
     * @throws \Exception when the read fails
     *
     * @return array|null `api` as 0 or 1, and `apiOffBy` when the column
     *                    exists; null when there is no such account
     */
    private static function _lockedApi($id, $hasOffBy): ?array
    {
        try {
            $rows = self::_accountRows(
                'SELECT `uAllowAPI`' . ($hasOffBy ? ', `uAPIOffBy`' : '')
                . ' FROM `users` WHERE `uId` = :value FOR UPDATE',
                $id
            );
        } catch (\PDOException $e) {
            // The transaction is gone, so the error is for its owner (#3437).
            if (PDODB::askedToRestart($e)) {
                throw $e;
            }
            throw self::_unreadable();
        }
        if (!$rows) {
            return null;
        }
        $row = ['api' => (int)(0 !== (int)$rows[0]['uAllowAPI'])];
        if ($hasOffBy) {
            $row['apiOffBy'] = (string)$rows[0]['uAPIOffBy'];
        }
        return $row;
    }
    /**
     * Runs work that locks the row of an account, in the open transaction or
     * in a new one. On a failure this object is as it was before.
     *
     * @param callable $work the work; its return value is returned
     *
     * @throws \Throwable what $work, or the server, threw
     *
     * @return mixed
     */
    private function _withApiLock(callable $work)
    {
        $state = [$this->data, $this->original, $this->dirty, $this->editWritten];
        try {
            return self::$DB->hasActiveTransaction()
                ? $work()
                : self::$DB->transaction($work);
        } catch (\Throwable $e) {
            [$this->data, $this->original, $this->dirty, $this->editWritten] = $state;
            throw $e;
        }
    }
    /**
     * Tests if an object is valid
     *
     * @return bool
     */
    public function isValid()
    {
        if ($this->get('id') < 1) {
            return false;
        }
        if (!$this->get('name')) {
            return false;
        }
        return true;
    }
    /**
     * The number of the sign-in that this request uses, or ''.
     *
     * @var string
     */
    private static $_signIn = '';
    /**
     * The user that the current session is signed in as, or 0.
     *
     * session_regenerate_id(false) leaves a copy of the session under each
     * old ID, for the requests that still send it. A logout deletes one copy
     * only. So all copies carry the number of their sign-in, and the logout
     * marks that number as ended (#3771).
     *
     * @return int
     */
    public static function sessionUserID(): int
    {
        if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['FOG_USER'])) {
            return 0;
        }
        if (!isset($_SESSION['FOG_SIGNIN'])) {
            // A session from before this check.
            $_SESSION['FOG_SIGNIN'] = bin2hex(random_bytes(16));
        }
        self::$_signIn = (string)$_SESSION['FOG_SIGNIN'];
        if (file_exists(self::_endedFile())) {
            $_SESSION = [];
            self::$_signIn = '';
        }

        return (int)($_SESSION['FOG_USER'] ?? 0);
    }
    /**
     * Signs this user in to the current session, with a new session ID. Only
     * the messages and the language go along: the form token, a mask of
     * Impersonate and the rest belong to whoever used the session before.
     *
     * @return void
     */
    private function _startSignIn(): void
    {
        self::_endSignIn();
        $_SESSION = array_intersect_key($_SESSION, ['FOG_MESSAGES' => 1, 'FOG_LANG' => 1]);
        if (!headers_sent()) {
            session_regenerate_id(false);
        }
        self::$_signIn = $_SESSION['FOG_SIGNIN'] = bin2hex(random_bytes(16));
        $_SESSION['FOG_USER'] = $this->get('id');
        $_SESSION['sessioncreated'] = time();
    }
    /**
     * Ends the sign-in of this request in each copy of the session. A sign-in
     * plugin can have emptied $_SESSION before, so the number is kept apart.
     *
     * @return void
     */
    private static function _endSignIn(): void
    {
        // One hour ahead: the mark must not go before the last copy does.
        if ('' !== self::$_signIn && !@touch(self::_endedFile(), time() + 3600)) {
            error_log('FOG: cannot store the end of a sign-in in the session directory. An older session ID of this browser can stay signed in.');
        }
    }
    /**
     * The file that marks the sign-in of this request as ended. It is
     * in the session directory and has the name of a session, so PHP removes
     * it by the same rule as the sessions.
     *
     * @return string
     */
    private static function _endedFile(): string
    {
        // The setting can be "depth;mode;directory".
        $parts = explode(';', (string)session_save_path());
        $dir = end($parts);

        return ('' === $dir ? sys_get_temp_dir() : $dir) . '/sess_ended' . self::$_signIn;
    }
    /**
     * Returns this user if logged in, else an invalid User(0).
     *
     * An OBJECT either way, so it is always truthy: test the result's
     * isValid(), never the return itself.
     *
     * @param bool $signIn true signs the user in when the session has nobody:
     *                     the remember-me cookie is checked already
     *
     * @return User
     */
    public function isLoggedIn($signIn = false)
    {
        return $this->_isLoggedIn($signIn) ? $this : new User(0);
    }
    /**
     * Tests if user is logged in
     *
     * @param bool $signIn see isLoggedIn()
     *
     * @return bool
     */
    private function _isLoggedIn($signIn)
    {
        if (!$this->isValid() || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        /*
         * The disabled and API-only refusals and Gate B of the role network
         * restriction, for a session this request did not create: a
         * remember-me cookie
         * that ProcessLogin::processMainLogin() replays without ever calling
         * establishSession(), minted before the flag was set or from another
         * address. ProcessLogin acts on this return; LoadGlobals runs the
         * same test for an existing session.
         */
        if (!$this->sessionPermittedHere()) {
            if ($this->isDisabled()) {
                $this->auditDisabledSession();
            }
            return false;
        }
        $keys = [
            'FOG_ALWAYS_LOGGED_IN',
            'FOG_INACTIVITY_TIMEOUT',
            'FOG_REGENERATE_TIMEOUT'
        ];
        list(
            $ali,
            $ist,
            $rst
        ) = self::getSetting($keys);
        if (!isset($_SESSION['sessioncreated'])) {
            // First authenticated request in this session (fresh login or
            // remember-me auto-login). Stamp the creation time now so the
            // regenerate cadence is measured from here. Without this the
            // unset case fell through to time()-0, which dwarfs regenTime
            // and forced a regeneration on every brand-new session.
            $_SESSION['sessioncreated'] = time();
        }
        $authTime = time() - $_SESSION['sessioncreated'];
        $regenTime = $rst * 60 * 60;
        if ($authTime > $regenTime) {
            // Rotate the session ID to prevent fixation. Pass false so the
            // old session is NOT deleted immediately: FOG pages fire many
            // AJAX requests in parallel, and any sibling still carrying the
            // previous cookie would otherwise land on a deleted ID and --
            // with session.use_strict_mode -- be handed a new empty session,
            // silently logging the user out. The old session expires via gc.
            // Note: session_regenerate_id() returns bool, not the new ID.
            session_regenerate_id(false);
            $_SESSION['sessioncreated'] = time();

            $id = filter_input(INPUT_COOKIE, 'foguserauthid');
            $userauth = new UserAuth($id);
            if ($userauth->isValid()) {
                // Do NOT rotate the remember-me secret here. FOG fires many
                // AJAX requests in parallel; when several cross this 30-minute
                // regenerate boundary at once, each one used to mint a fresh
                // selector/password and overwrite the single userAuths row --
                // desyncing the browser cookie from the stored hash, so the
                // next remember-me auto-login failed password_verify() and
                // silently logged the user out. The secret is now rotated only
                // at a real login. Here we merely slide the 2-day expiry
                // forward, re-using the existing cookie values so concurrent
                // requests stay idempotent (same secret, only the expiry moves).
                $password = filter_input(INPUT_COOKIE, 'foguserauthpass');
                $selector = filter_input(INPUT_COOKIE, 'foguserauthsel');
                if ($password && $selector) {
                    $cookieexp = self::niceDate()->getTimestamp()
                        + (2 * 24 * 60 * 60);
                    $expire = self::niceDate()
                        ->setTimestamp($cookieexp)
                        ->format('Y-m-d H:i:s');
                    self::setAuthCookie('foguserauthpass', $password, $cookieexp);
                    self::setAuthCookie('foguserauthsel', $selector, $cookieexp);
                    self::setAuthCookie('foguserauthid', $userauth->get('id'), $cookieexp);
                    $userauth
                        ->set('expire', $expire)
                        ->save();
                }
            }
        }
        if (!isset($_SESSION['FOG_USER'])) {
            if (!$signIn) {
                // Another request logged out while this one ran without its
                // session. Do not sign the empty session in (#3771).
                return false;
            }
            $this->_startSignIn();
        }
        if (!$ali) {
            $timeout = $ist * 60 * 60;
            if (!isset($lastactivity)) {
                $lastactivity = 0;
            }
            if (isset($_SESSION['lastactivity'])) {
                $lastactivity = time() - $_SESSION['lastactivity'];
            }
            // Never re-trip the inactivity redirect on the logout/login
            // requests themselves. Page is constructed (and calls back into
            // isLoggedIn) before index.php runs the logout handler, so firing
            // here would redirect to node=logout again before logout() ever
            // runs -- an infinite node=logout loop that also prevents the
            // preserved "Session Expired" toast from ever reaching login.
            $node = filter_input(INPUT_GET, 'node');
            // A valid remember-me cookie for THIS user outranks the idle
            // timeout. The logout below clears the foguserauth* cookies, so
            // without this check Remember Me lasted only until the first
            // idle hour (forum 18315). It went unseen while PHP's 24-minute
            // session GC deleted the session first: the cookie replay in
            // ProcessLogin then signed the user back in silently. #1306 gave
            // FOG its own 86400s session store, so the session now outlives
            // the timeout and this branch fires first.
            if ($lastactivity > $timeout
                && !in_array($node, ['logout', 'login'], true)
                && !$this->_rememberMeCookieHolds()
            ) {
                self::setMessage(
                    _('You were logged out due to inactivity.'),
                    _('Session Expired'),
                    'warning'
                );
                self::redirect('../management/index.php?node=logout');
                // redirect() returns for a service request. Falling through
                // used to accept the idle session and reset lastactivity, so
                // one such request revived it for every request after
                // (GHSA-vxpq-fhqw-cff2). An expired session is not logged in.
                return false;
            }
        }
        $_SESSION['lastactivity'] = time();
        return true;
    }
    /**
     * Does the request carry a valid remember-me cookie for this user?
     *
     * @return bool
     */
    private function _rememberMeCookieHolds()
    {
        // $_COOKIE, not filter_input(): Initiator::sanitizeItems() has
        // already cleaned it, and filter_input() reads the raw request,
        // which a CLI test cannot supply. That is what lets
        // tests/remember-me-outlives-inactivity.test.php run this path.
        // The regenerate branch above keeps its filter_input() reads; this
        // fix does not change that path.
        $id = (int)($_COOKIE['foguserauthid'] ?? 0);
        if ($id < 1) {
            return false;
        }
        return (new UserAuth($id))->matches(
            (int)$this->get('id'),
            (string)($_COOKIE['foguserauthsel'] ?? ''),
            (string)($_COOKIE['foguserauthpass'] ?? '')
        );
    }
    /**
     * Perform logout cleanup
     *
     * Returns where the browser should go next, which is normally nothing --
     * the caller then uses its own default. A USER_LOGGING_OUT listener may
     * set it to send the browser somewhere else instead, and the one case
     * that needs this is an external identity provider: destroying FOG's
     * session leaves the provider's SSO session untouched, so clicking the
     * provider button again signs straight back into the same account and
     * there is no way to become somebody else (fog-plugins#15). Ending that
     * session is a redirect to the provider's end_session_endpoint, and
     * only the plugin that started the session knows the URL.
     *
     * The hook runs BEFORE the session is destroyed on purpose: whatever a
     * listener needs to build that URL -- an id_token_hint, the endpoint it
     * cached at sign-in -- is in $_SESSION, and a moment later it is not.
     *
     * A listener that sets nothing changes nothing, so this is inert on an
     * install with no such plugin.
     *
     * @return string somewhere to redirect, or '' for the caller's default
     */
    public function logout()
    {
        $redirect = '';
        self::$HookManager
            ->processEvent(
                'USER_LOGGING_OUT',
                ['redirect' => &$redirect]
            );
        // BEFORE the identity is cleared below. set('id', 0) three lines
        // down empties the object, so a record written after it says a
        // nameless nobody logged out.
        //
        // The administrator signs out, never the mask. index.php ends a span
        // first, but Identity::end() does nothing in a closed session.
        $masked = Identity::isImpersonating();
        Audit::record(
            [
                'type' => Audit::LOGOUT,
                'outcome' => Audit::ALLOWED,
                'subjectType' => 'user',
                'subjectID' => $masked ? Identity::realUserID() : (int)$this->get('id'),
                'subjectLabel' => $masked ? Identity::realUserName() : (string)$this->get('name'),
                // null: Audit names the actor.
                'createdBy' => $masked ? null : (string)$this->get('name'),
                'renderable' => 1
            ]
        );
        // Clear all the cookies
        self::clearAuthCookie();

        // Unset the user item.
        $this
            ->set('id', 0)
            ->set('name', '')
            ->set('password', '', true);

        self::_endSignIn();
        // If the session is already gone, return. Still hands back whatever
        // the hook asked for: a listener that recorded its provider's
        // end-session URL from a cookie rather than the session is still
        // owed the redirect, and silently dropping it here would make single
        // logout work or not depending on session state.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // After session_write_close() the values are still here, and the
            // rest of this request must not read them as signed in.
            $_SESSION = [];
            return $redirect;
        }
        // Preserve any queued flash messages across the session rebuild so
        // they can toast on the login page after we redirect (e.g. the
        // "logged out due to inactivity" notice).
        $messages = self::getMessage();
        // Destroy session
        session_unset();
        session_destroy();
        session_write_close();
        session_start();
        $_SESSION = [];
        if ($messages) {
            $_SESSION['FOG_MESSAGES'] = $messages;
        }
        return $redirect;
    }

    /**
     * Emit a remember-me auth cookie with hardened attributes.
     *
     * HttpOnly keeps it out of JS, SameSite=Lax blocks CSRF-style
     * cross-site sends while still allowing top-level navigation
     * (so auto-login on a fresh page load still works), and Secure is
     * only set when the request is HTTPS so plain-HTTP LAN installs are
     * not broken. Path/domain are left at the default so the cookie
     * scope matches the prior positional-setcookie behavior.
     *
     * @param string $name     the cookie name
     * @param string $value    the cookie value
     * @param int    $cookieexp the expiry timestamp
     *
     * @return void
     */
    private static function setAuthCookie($name, $value, $cookieexp)
    {
        $secure = !empty($_SERVER['HTTPS'])
            && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        setcookie(
            $name,
            (string)$value,
            [
                'expires' => $cookieexp,
                'httponly' => true,
                'secure' => $secure,
                'samesite' => 'Lax',
            ]
        );
    }

    /**
     * If the user has a friendly name, this will return the friendly name of the user.
     * Otherwise, it will return their username.
     *
     * @return string
     */
    public function getDisplayName()
    {
        $displayName = $this->get('display');
        if (!empty($displayName) && isset($displayName)) {
            return $displayName;
        }

        return $this->get('name');
    }
    /**
     * Does this user hold the given permission?
     *
     * @param string|null $perm permission string (e.g. 'host.edit')
     *
     * @return bool
     */
    public function can($perm)
    {
        return Authorization::can($perm, (int)$this->get('id'));
    }
    /**
     * Refuses a save that gives, or takes away, access the caller does not
     * hold.
     *
     * Roles and user groups are one way. The fields that decide how an
     * account signs in are the other: whoever sets them can sign in as it.
     * Turning an account off takes its access away, so it needs the same.
     *
     * The bulk edit asks this before its transaction.
     *
     * @param int|null $storedApi the stored `api` when save() has locked the
     *                            row, null to read it here
     *
     * @throws \Exception code 403 when the caller may not make the change
     *
     * @return void
     */
    public function assertAssignable($storedApi = null)
    {
        Authorization::assertCanAssignRoles($this->assocAdded('RoleUser', 'role'));
        Authorization::assertCanJoinUserGroups(
            $this->assocAdded('UserGroupMember', 'usergroup', true)
        );
        Authorization::assertCanAssignRoles($this->assocDropped('RoleUser', 'role'), true);
        Authorization::assertCanJoinUserGroups(
            $this->assocDropped('UserGroupMember', 'usergroup', true),
            true
        );
        $id = $this->_storedID();
        $stored = new self($id);
        $differs = function ($key) use ($stored, $storedApi) {
            // Off is stored as '0', '' or null. Names compare without case,
            // as the column does.
            $was = trim((string)('api' === $key && null !== $storedApi ? $storedApi : $stored->get($key))) ?: '';
            $now = trim((string)$this->get($key)) ?: '';
            if ('name' === $key && 0 === strcasecmp($was, $now)) {
                return false;
            }
            // An old edit page posts back the old value, and save() does not
            // write it. Only for a value that is stored as it is compared.
            if (('name' === $key || in_array((string)$this->get($key), ['0', '1'], true))
                && $this->editUntouched($key)
            ) {
                return false;
            }
            return $was !== $now;
        };
        // A sign-in plugin finds its account by name and source, so these
        // decide which person in the directory gets this account.
        if ($differs('authsource')
            || ($id > 0 && '' !== trim((string)$stored->get('authsource')) && $differs('name'))
        ) {
            Authorization::assertCanChangeSignIn($id, true);
        }
        // Off as well as on: a disable takes away the use of everything the
        // account holds (#3767).
        if ($id > 0
            && count(array_filter(['name', 'password', 'type', 'api', 'token', 'apionly', 'disabled'], $differs))
        ) {
            Authorization::assertCanChangeSignIn($id);
        }
    }
    /**
     * The id of the account a save of this object writes, 0 for a new one.
     *
     * @throws \Exception code 500 when the read fails
     *
     * @return int
     */
    private function _storedID()
    {
        $id = (int)$this->get('id');
        if ($id < 1 && !$this->plainInsertCreate) {
            // Without plainInsert() a taken name overwrites that account.
            // The name is trimmed, as save() stores it. A read that fails is
            // not a free name.
            $rows = self::_accountRows(
                'SELECT `uId` FROM `users` WHERE `uName` = :value',
                trim((string)$this->get('name'))
            );
            $id = (int)($rows[0]['uId'] ?? 0);
        }
        return $id;
    }
    /**
     * Runs one read of the account a save writes, or refuses.
     *
     * @param string $sql   the SELECT, with :value
     * @param mixed  $value the value it matches
     *
     * @throws \Exception code 500 when the read fails
     *
     * @return array the rows
     */
    private static function _accountRows($sql, $value)
    {
        $res = self::$DB->query($sql, [], ['value' => $value]);
        $rows = empty($res->error)
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : [];
        if (!empty($res->error)) {
            throw self::_unreadable();
        }
        return $rows ?: [];
    }
    /**
     * Stores the user, syncing role associations when loaded.
     * assocSetter no-ops unless 'roles' has been loaded/set, so save
     * paths that never touch roles (e.g. password migration) are safe.
     *
     * A brand new user is put in the catch-all site, but only while no real
     * site exists. Schema step 333 enrolled every account that was on the
     * server the day it upgraded; without this the next account created
     * would be the only one on that server in no site at all, and site
     * scope is deny-all, so it would see nothing. That asymmetry -- every
     * old account works, every new one is blank -- is the bug. Once an
     * admin has created a real site, which sites a new user belongs to is
     * their decision and defaulting it to "all of them" would be an
     * access-control call made by accident, so the gate stays.
     *
     * It lives here rather than in the creation pages because two of the
     * four creation paths involve nobody clicking anything: a REST POST and
     * the ldap plugin auto-provisioning on first login. FOGController::save
     * fires no event, so a hook could not have covered them either.
     *
     * @return bool
     */
    public function save()
    {
        // The mark lasts for one save, also for one that fails.
        $bySignIn = $this->_apiBySignIn;
        $this->_apiBySignIn = false;
        // A user built from an array did not pass through set().
        $refusals = [
            'apionly' => _('The API-only setting must be 0 or 1.'),
            'disabled' => _('The disabled setting must be 0 or 1.')
        ];
        foreach ($refusals as $key => $refusal) {
            if (!isset($this->data[$key])) {
                continue;
            }
            $flag = self::_flag($this->data[$key]);
            if (null === $flag) {
                throw new \Exception($refusal);
            }
            $this->data[$key] = $flag;
        }
        // The database rounds 1.6 to 2 and clamps a number too large for the
        // column. Store that number, so the guard judges what is stored (#3791).
        if (isset($this->data['type']) && is_numeric($this->data['type'])) {
            $this->data['type'] = (int)round(
                max(-2147483648, min(2147483647, (float)$this->data['type']))
            );
        }
        // #3719: two saves at once must not each count the other account.
        $taken = $this->_signInTaken();
        $adminLocked = count($taken) > 0;
        if ($adminLocked) {
            Authorization::lockAdminGuard();
        }
        try {
            $this->_assertAuthSourceKeepsBreakGlass($taken);
            $this->_assertApiOnlyKeepsInteractiveLogin($taken);
            $this->_assertTypeKeepsSignIn($taken);
            $this->_assertDisableAllowed($taken);
            // Captured before the save, because that is what stamps the id on.
            $isNew = (int)$this->get('id') < 1;
            // Propagate a failed write rather than reporting success; the
            // association work below has no row to attach to either. See
            // tests/save-propagates-failure.test.php.
            if (!$this->_saveRow($bySignIn)) {
                return false;
            }
            if ($isNew && !SiteScope::sitesInUse()) {
                SiteScope::joinCatchAll((int)$this->get('id'));
            }
            return $this
                ->assocSetter('RoleUser', 'role')
                ->assocSetter('UserGroupMember', 'usergroup', true)
                ->load();
        } finally {
            if ($adminLocked) {
                Authorization::unlockAdminGuard();
            }
        }
    }
    /**
     * Writes the row, and decides `apiOffBy` when the save writes `api`.
     *
     * '' for everybody but a sign-in, so an off by the page, the API, a bulk
     * edit or an import is the decision of an administrator, also when API
     * access was off already. A value that other code set is not stored.
     *
     * @param bool $bySignIn whether a sign-in set `api` (see directoryApi())
     *
     * @throws \Exception as assertAssignable(); code 500 when the row cannot
     *                    be read
     *
     * @return bool|object false when the write failed
     */
    private function _saveRow($bySignIn)
    {
        unset($this->data['apiOffBy'], $this->dirty['apiOffBy'], $this->editBaseline['apiOffBy']);
        if (isset($this->original['apiOffBy'])) {
            $this->data['apiOffBy'] = $this->original['apiOffBy'];
        }
        // A row that load() did not find is written whole; see parent::save().
        $whole = !$this->found || (int)$this->get('id') < 1;
        $writesApi = $whole
            ? (int)$this->get('id') > 0 || array_key_exists('api', $this->data)
            : $this->isDirty('api') && !$this->editUntouched('api');
        // With a taken name, a new object can write an account that exists.
        $id = $writesApi ? $this->_storedID() : 0;
        $offBy = $bySignIn && 1 !== self::_flag($this->get('api'))
            ? self::API_OFF_BY_SIGN_IN
            : '';
        if ($id < 1) {
            if ($whole) {
                unset($this->data['apiOffBy']);
            }
            // The column starts as '', so only a sign-in has to name it.
            if ($writesApi && '' !== $offBy && self::_hasApiOffBy()) {
                parent::set('apiOffBy', $offBy);
            }
            // Before the row is written, so a refusal leaves no half-made user.
            $this->assertAssignable();
            return parent::save();
        }
        // Before the transaction: they are no part of what is locked.
        $hasOffBy = self::_hasApiOffBy();
        $mayDecide = $bySignIn || 1 === self::_flag($this->get('api')) || Authorization::coversAccount($id);
        $fields = $this->databaseFields;
        try {
            return $this->_withApiLock(function () use ($id, $whole, $bySignIn, $offBy, $hasOffBy, $mayDecide) {
                $row = self::_lockedApi($id, $hasOffBy);
                if (null !== $row) {
                    // Never over an off by an administrator, also when a new
                    // account has the name of one that exists.
                    if ($bySignIn && 0 === $row['api']
                        && self::API_OFF_BY_SIGN_IN !== ($row['apiOffBy'] ?? '')
                    ) {
                        parent::set('api', 0);
                        $offBy = '';
                    }
                    // An off that was off already is no refused change. But a
                    // caller with less access does not decide that it stays off.
                    if (!$mayDecide && 0 === $row['api']) {
                        $offBy = $row['apiOffBy'] ?? '';
                    }
                    if (!$whole) {
                        // parent::save() writes what differs from this.
                        $this->original = $row + $this->original;
                    }
                }
                if ($hasOffBy) {
                    parent::set('apiOffBy', $offBy);
                } else {
                    unset($this->databaseFields['apiOffBy']);
                }
                $this->assertAssignable($row['api'] ?? null);
                if ($bySignIn && null !== $row && $row['api'] !== self::_flag($this->get('api'))) {
                    if ($whole) {
                        // The change rows need the old values too, when a new
                        // object has the name of this account.
                        $this->original = $row + $this->original;
                    }
                    return $this->_saveSignInApi($id);
                }
                return parent::save();
            });
        } catch (\PDOException $e) {
            // Inside a caller's transaction the caller's work is gone too, so
            // the error is the caller's, which runs it again (#3437).
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            self::logFault($e->getMessage());
            return false;
        } finally {
            $this->databaseFields = $fields;
        }
    }
    /**
     * Writes the row of an account whose API access a sign-in changes, with an
     * audit row for the change rows to attach to: a sign-in has none yet.
     *
     * A failure to store the audit row does not stop the sign-in.
     *
     * @param int $id the account
     *
     * @throws \Throwable as parent::save(); the rollback removes the audit row
     *
     * @return bool|object false when the write failed
     */
    private function _saveSignInApi($id)
    {
        $name = (string)$this->get('name');
        $header = Audit::current();
        $audit = Audit::record(
            [
                'type' => Audit::USER_API_SIGN_IN,
                'outcome' => Audit::ALLOWED,
                'subjectType' => 'user',
                'subjectID' => $id,
                'subjectLabel' => $name,
                'createdBy' => $name,
                'renderable' => 1
            ]
        );
        try {
            $saved = parent::save();
            if (!$saved && $audit) {
                Audit::markOutcome(Audit::FAILED);
            }
            return $saved;
        } finally {
            Audit::restoreCurrent($header);
        }
    }
    /**
     * Does the password sign-in accept this account type?
     *
     * Plugins see it first: one maps its own types to 0 or 1, or refuses.
     * passwordValidate() and the last-administrator guard both ask here, so
     * they give one answer (#3791).
     *
     * @param mixed $type a users.uType, stored or proposed; a plugin may
     *                    rewrite it
     *
     * @return bool
     */
    public static function typeSignsIn(&$type)
    {
        $typeIsValid = true;
        self::$HookManager->processEvent(
            'USER_TYPE_HOOK',
            ['type' => &$type]
        );
        self::$HookManager->processEvent(
            'USER_TYPE_VALID',
            [
                'type' => &$type,
                'typeIsValid' => &$typeIsValid
            ]
        );
        return $typeIsValid && in_array($type, [0, 1]);
    }
    /**
     * The sign-in source, API-only, disabled, or account type that the password
     * sign-in refuses, that this save newly sets on an account that exists. The
     * four guards below judge exactly these, and only they need the
     * last-administrator lock.
     *
     * Compared with the stored row, not with isDirty() alone: set() marks a
     * field dirty when it holds the same value. A change that only gives a
     * sign-in back is never here.
     *
     * @throws \Exception code 500 when the account cannot be read
     *
     * @return array the changes for Authorization::adminExistsGiven():
     *               'authSources' => [id => source], 'apiOnly' => [id => true],
     *               'disabled' => [id => true], 'types' => [id => type]
     */
    private function _signInTaken()
    {
        // A row that load() did not find is written whole; see parent::save().
        $whole = !$this->found || (int)$this->get('id') < 1;
        $source = $whole || $this->isDirty('authsource')
            ? trim((string)$this->get('authsource'))
            : '';
        $apiOnly = ($whole || $this->isDirty('apionly')) && $this->isAPIOnly();
        $disabled = ($whole || $this->isDirty('disabled')) && $this->isDisabled();
        $type = 0;
        $typeBlocks = false;
        if ($whole || $this->isDirty('type')) {
            // save() made a number the integer that the column will hold.
            $type = (int)$this->get('type');
            $asked = $type;
            $typeBlocks = !self::typeSignsIn($asked);
        }
        if ('' === $source && !$apiOnly && !$disabled && !$typeBlocks) {
            return [];
        }
        $id = $this->_storedID();
        // Every column: a database that has not yet run gh3158-user-disabled
        // has no uDisabled to name.
        $rows = $id < 1 ? [] : self::_accountRows(
            'SELECT * FROM `users` WHERE `uId` = :value',
            $id
        );
        $taken = [];
        if (!$rows) {
            return $taken;
        }
        if ('' !== $source && $source !== trim((string)$rows[0]['uAuthSource'])) {
            $taken['authSources'] = [$id => $source];
        }
        if ($apiOnly && 0 === (int)$rows[0]['uAPIOnly']) {
            $taken['apiOnly'] = [$id => true];
        }
        if ($disabled && 0 === (int)($rows[0]['uDisabled'] ?? 0)) {
            $taken['disabled'] = [$id => true];
        }
        if ($typeBlocks && $type !== (int)$rows[0]['uType']) {
            $taken['types'] = [$id => $type];
        }
        return $taken;
    }
    /**
     * Refuses to hand the last local administrator to a directory.
     *
     * Writing users.uAuthSource takes local password login away from the
     * account it is written to (see passwordValidate() above). Doing that to
     * the last administrator who still has one leaves the install reachable
     * only while its identity provider is: an outage, an expired client
     * secret or a mistyped issuer then locks everybody out of their own
     * server, with no way back in that does not involve the database.
     *
     * It sits on save() rather than on each caller because there are three
     * ways to get here and they have nothing in common: a REST
     * PUT /fog/user/{id} (uAuthSource is an ordinary field and is not in
     * Route::$serverOwnedFields), a plugin's own set()/save(), and the CSV
     * import. Guarding the write is what makes it a standing property
     * instead of something each new caller has to remember. Delete is
     * covered separately, by Authorization::assertAdminRemainsAfterDelete().
     *
     * Neither bundled auth plugin can reach this: LDAP returns early for an
     * account that exists and is not already its own, and OIDC stamps only
     * accounts it created itself. It is the deliberate administrative paths
     * that were open.
     *
     * A new account takes no login away from anybody. But users.uName is
     * UNIQUE, so a new object with a taken name updates that account, unless
     * the create is a plain INSERT (#2756). _signInTaken() names the account
     * the save lands on, so that save is judged too.
     *
     * @param array $taken the answer of _signInTaken()
     *
     * @throws Exception when the last local administrator would be lost
     * @return void
     */
    private function _assertAuthSourceKeepsBreakGlass(array $taken)
    {
        if (empty($taken['authSources'])) {
            return;
        }
        Authorization::assertLocalAdminRemains(
            ['authSources' => $taken['authSources']]
        );
    }
    /**
     * Refuses to take the last administrator anybody signs in as.
     *
     * Writing users.uAPIOnly takes the UI away from the account it is
     * written to (see isAPIOnly() above). Doing that to the last
     * administrator who can still reach the UI leaves the install
     * administrable only over REST -- which is fine if a token already
     * exists, and a brick if one does not, because issuing one takes a UI
     * session. The failure mode this is really guarding is the ordinary
     * one: ticking the box on your own account.
     *
     * It sits on save() for the same reason the auth-source guard does:
     * uAPIOnly is an ordinary field and is not in Route::$serverOwnedFields,
     * so a REST PUT /fog/user/{id}, a plugin's own set()/save() and the CSV
     * import all reach it and have nothing in common. Guarding the write is
     * what makes it a standing property rather than something each new
     * caller has to remember. Delete is covered separately, by
     * Authorization::assertAdminRemainsAfterDelete().
     *
     * A new object with a taken name is judged as that account, for the
     * reason given on the auth-source guard.
     *
     * @param array $taken the answer of _signInTaken()
     *
     * @throws Exception when the last interactive administrator, or the last
     *                   one who needs no directory, would be lost
     * @return void
     */
    private function _assertApiOnlyKeepsInteractiveLogin(array $taken)
    {
        if (empty($taken['apiOnly'])) {
            return;
        }
        Authorization::assertInteractiveAdminRemains(
            ['apiOnly' => $taken['apiOnly']],
            'user',
            array_keys($taken['apiOnly'])
        );
        // The directory administrators left may all depend on one server (#3747).
        Authorization::assertLocalAdminRemains(
            ['apiOnly' => $taken['apiOnly']]
        );
    }
    /**
     * Refuses a disable that locks someone out (#3158 U5a).
     *
     * On save() for the reason the two guards above are: users.uDisabled is
     * an ordinary field, so the edit page, a REST PUT /fog/user/{id}, the CSV
     * import and a plugin all reach it here. Authorization::assertMayDisable()
     * refuses a user turning off their own account, and turning off the last
     * enabled administrator.
     *
     * A new account cannot lock anybody out, so it may be created disabled.
     * Enabling only ever gives a way in back. A new object with a taken name
     * is judged as that account, for the reason given on the auth-source
     * guard.
     *
     * @param array $taken the answer of _signInTaken()
     *
     * @throws \Exception when the disable is refused
     * @return void
     */
    private function _assertDisableAllowed(array $taken)
    {
        if (empty($taken['disabled'])) {
            return;
        }
        Authorization::assertMayDisable(key($taken['disabled']));
    }
    /**
     * Refuses to give the last administrator who can sign in, or the last one
     * who needs no directory, an account type that the password sign-in refuses
     * (#3791). The result is the same as for API-only above.
     *
     * @param array $taken the answer of _signInTaken()
     *
     * @throws \Exception when that administrator would be lost
     * @return void
     */
    private function _assertTypeKeepsSignIn(array $taken)
    {
        if (empty($taken['types'])) {
            return;
        }
        $changes = ['types' => $taken['types']];
        Authorization::assertInteractiveAdminRemains(
            $changes,
            'user',
            array_keys($taken['types'])
        );
        Authorization::assertLocalAdminRemains($changes);
    }
    /**
     * Adds roles to the user.
     *
     * @param array $addArray the roles to add
     *
     * @return object
     */
    public function addRole($addArray)
    {
        return $this->addRemItem(
            'roles',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes roles from the user.
     *
     * @param array $removeArray the roles to remove
     *
     * @return object
     */
    public function removeRole($removeArray)
    {
        return $this->addRemItem(
            'roles',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Loads the user's roles.
     *
     * @return void
     */
    protected function loadRoles()
    {
        $this->set(
            'roles',
            (array)Route::getIds(
                'roleuserassociation',
                ['userID' => $this->get('id')],
                'roleID'
            )
        );
    }
    /**
     * Adds the user to the given groups.
     *
     * @param array $addArray the group ids to add
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addRemItem(
            'usergroups',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes the user from the given groups.
     *
     * @param array $removeArray the group ids to remove
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->addRemItem(
            'usergroups',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Loads the groups this user belongs to.
     *
     * @return void
     */
    protected function loadUsergroups()
    {
        $this->set(
            'usergroups',
            (array)Route::getIds(
                'usergroupmember',
                ['userID' => $this->get('id')],
                'usergroupID'
            )
        );
    }
}
