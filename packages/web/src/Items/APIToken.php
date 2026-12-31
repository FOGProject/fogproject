<?php
/**
 * One hashed API token belonging to one user.
 *
 * PHP version 7.4+
 *
 * @category APIToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Auth\TokenScope;
use FOG\Base\FOGController;

/**
 * One hashed API token belonging to one user.
 *
 * ADR 0027. A Bearer credential, separate from users.uAPIToken rather than a
 * new spelling of it: uAPIToken keeps working as fog-user-token beside
 * fog-api-token (stored as a hash since #3169). These are the only thing
 * Authorization: Bearer accepts.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses. A token-management REST
 * surface would let one API credential mint another, which turns any leaked
 * token into a permanent foothold that survives revoking the one that leaked.
 * Creation and revocation are UI actions, behind a session and CSRF.
 *
 * @category APIToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class APIToken extends FOGController
{
    /**
     * Prefix every issued token carries.
     *
     * Present so a token is recognizable on sight -- in a log, a pasted
     * config, a support ticket -- and so leaked-credential scanners have
     * something to match. It is part of the token: the hash covers the whole
     * string, so there is nothing to parse at verification time.
     *
     * @var string
     */
    const PREFIX = 'fog_';

    /**
     * How stale atLastUsed may get before a request refreshes it.
     *
     * Recording last use is what makes it safe to delete a token nobody can
     * account for. Writing it on EVERY request would put an UPDATE on the
     * hot path of every API call, so it is refreshed at most this often --
     * the question the column answers is "was this used this month", and
     * five minutes of resolution answers it just as well.
     *
     * @var int
     */
    const LAST_USED_TTL = 300;

    /**
     * generate()'s answer when the owner already has a token by that name.
     *
     * A distinct sentinel rather than false, because the caller has to tell
     * "you already used that name" from "the write failed" -- the first is
     * something the administrator fixes by typing a different word, the
     * second is not.
     *
     * NOT a UNIQUE index on (atUserID, atName), which is the obvious way to
     * do this and is actively dangerous here: FOGController::save() writes
     * with INSERT ... ON DUPLICATE KEY UPDATE, so a duplicate name would
     * not be rejected -- it would UPDATE the existing row, replacing a live
     * credential's hash with a new one. The old token would stop working,
     * the new one would appear to be the old one, and no audit row would
     * say a token had been revoked. See the silent-overwrite bug class.
     *
     * @var string
     */
    const DUPLICATE_NAME = 'duplicate-name';

    /**
     * generate()'s answer when a requested scope is empty or does not parse.
     *
     * @var string
     */
    const INVALID_SCOPE = 'invalid-scope';

    /**
     * generate()'s answer when a requested scope is wider than the owner,
     * the bound token or the issuer holds. A token never gets more than the
     * party that creates it.
     *
     * @var string
     */
    const SCOPE_NOT_HELD = 'scope-not-held';

    /**
     * generate()'s answer when the issuer is not the owner and the owner's
     * permissions or sites are not inside the issuer's. The callers refuse
     * this first (TokenIssueForm::subsetRefusal()); this is the backstop.
     * The callers answer it with a 403.
     *
     * @var string
     */
    const SUBSET_NOT_HELD = 'subset-not-held';

    /**
     * generate()'s answer when the expiry is not a future storage-zone
     * datetime, or is later than FOG_API_TOKEN_MAX_DAYS allows.
     *
     * @var string
     */
    const INVALID_EXPIRY = 'invalid-expiry';

    /**
     * expiryLimit()'s and generate()'s answer when FOG_API_TOKEN_MAX_DAYS
     * could not be read, so it is not known whether a maximum is set.
     *
     * @var string
     */
    const LIMIT_UNREAD = 'limit-unread';

    /**
     * generate()'s answer when the token would name a task type and the task
     * types could not be read. The stored list would miss it for good (#4504).
     *
     * @var string
     */
    const TYPES_UNREAD = 'types-unread';

    /**
     * checkClientScopes()'s answer for a scope a machine client may never
     * hold: '*', or a scope that equals or lies under one of
     * Authorization::CLIENT_EXCLUDED_NODES (ADR 0054 D3).
     *
     * @var string
     */
    const SCOPE_EXCLUDED = 'scope-excluded';

    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'apiTokens';

    /**
     * Friendly names to column names.
     *
     * createdTime and createdBy are spelled as history, taskLog and auditLog
     * spell them, so one viewer reads all of them.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'atID',
        'userID' => 'atUserID',
        'name' => 'atName',
        'hash' => 'atHash',
        'enabled' => 'atEnabled',
        'createdTime' => 'atCreatedTime',
        'createdBy' => 'atCreatedBy',
        'lastUsed' => 'atLastUsed',
        'scopes' => 'atScopes',
        'expires' => 'atExpires',
        // ADR 0054: the OAuth client that issued this token. NULL is a token
        // a person minted in the UI.
        'clientID' => 'atClientID'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'userID',
        'hash'
    ];

    /**
     * Hashes a presented token into what the table stores.
     *
     * Unsalted SHA-256, and that is a decision rather than an omission.
     *
     * A salt defeats PRECOMPUTATION -- one rainbow table or one dictionary
     * pass cracking many hashes at once -- and that requires a guessable
     * input. A token from generate() is 512 bits of CSPRNG output: there is
     * no dictionary and no constructible table, so a salt protects against
     * nothing here while costing the ability to look a token up at all. With
     * a per-row salt you cannot compute the hash until you already know
     * which row you are checking, which means either scanning every token
     * per request or embedding a lookup id in the token.
     *
     * A pepper is the same story plus a rotation problem: changing the key
     * invalidates every token at once. bcrypt is wrong for a different
     * reason -- it is deliberately slow, and that cost would be paid on
     * every API request rather than once per login.
     *
     * THE INVARIANT THIS RESTS ON: tokens stay CSPRNG-generated and at least
     * 256 bits. If one is ever shortened, made user-choosable, or derived
     * from anything predictable, this reasoning is void and salting becomes
     * necessary. See ADR 0027.
     *
     * @param string $token The presented token, exactly as sent.
     *
     * @return string 64 hex characters.
     */
    public static function hashToken($token)
    {
        return hash('sha256', (string)$token);
    }

    /**
     * Issues a new token for a user and stores only its hash.
     *
     * Returns the plaintext, which is the ONLY time it exists anywhere. The
     * caller shows it once; nothing -- not this class, not the UI, not the
     * database -- can produce it again.
     *
     * ADR 0052: a token may carry a scope list and an expiry. A token never
     * gets more than the owner holds, more than the token this request came
     * in on holds, or more than the issuer holds (#2737).
     *
     * With no scope list, and an issuer who is not the owner and has no full
     * access, the token stores the issuer's own permissions as its scopes.
     *
     * @param int         $userID   The owner.
     * @param string      $name     What the token is for.
     * @param array|null  $scopes   The scope list; null for full access.
     * @param string|null $expires  Storage-zone 'Y-m-d H:i:s', or null.
     * @param int|null    $issuerID The user who issues it, when not the owner.
     *
     * @return string|false The plaintext token, false if it did not store,
     *                      or self::DUPLICATE_NAME if the owner already has
     *                      one by that name, or INVALID_SCOPE,
     *                      SCOPE_NOT_HELD, SUBSET_NOT_HELD, INVALID_EXPIRY,
     *                      LIMIT_UNREAD or TYPES_UNREAD.
     */
    public static function generate(
        $userID,
        $name = '',
        $scopes = null,
        $expires = null,
        $issuerID = null
    ) {
        $userID = (int)$userID;
        if ($userID < 1) {
            return false;
        }
        $name = trim((string)$name);
        if ('' === $name) {
            return false;
        }
        // Unique per USER, not per server. Two people can each have a
        // token called "backup script" without ambiguity; one person with
        // two of them cannot tell which row to revoke, which is the whole
        // job this page exists to do.
        //
        // Checked here rather than by a unique index -- see DUPLICATE_NAME
        // for why an index would silently overwrite instead of refusing.
        // That leaves a check-then-insert race, which is the right trade
        // for a button a human clicks: the worst case is two rows with one
        // name, which is untidy, against an index whose worst case is a
        // working credential replaced without a trace.
        if (self::nameTaken($userID, $name)) {
            return self::DUPLICATE_NAME;
        }
        if (is_array($scopes) && self::_typesUnread($scopes)) {
            return self::TYPES_UNREAD;
        }
        $refusal = self::_checkScopes($userID, $scopes, $issuerID);
        if (null !== $refusal) {
            return $refusal;
        }
        // A token for ANOTHER user is a credential for them, so their
        // permissions and sites must be inside the issuer's. The callers
        // check this first and write the audit row; this is the backstop for
        // a caller that does not. The owner may always issue their own. It
        // runs after the scope check, so a scope the issuer lacks keeps its
        // more specific SCOPE_NOT_HELD answer. Nothing is written before it.
        $forAnother = 0 !== (int)$issuerID && (int)$issuerID !== $userID;
        if ($forAnother
            && '' !== Identity::subsetRefusal((int)$issuerID, $userID)
        ) {
            return self::SUBSET_NOT_HELD;
        }
        $expires = self::_checkExpiry($expires);
        if (self::INVALID_EXPIRY === $expires
            || self::LIMIT_UNREAD === $expires
        ) {
            return $expires;
        }
        // The owner may gain permissions later. Without a list the token
        // would follow them past what its issuer could give.
        if (null === $scopes && $forAnother) {
            $held = Authorization::getPermissions((int)$issuerID);
            if (!in_array('*', $held, true)) {
                if (self::_typesUnread($held)) {
                    return self::TYPES_UNREAD;
                }
                // A permission that is not a valid scope is left out.
                $scopes = array_filter(
                    self::normalizeScopes($held),
                    [self::class, 'scopeParses']
                );
            }
        }
        // 512 bits, the same generator users.uAPIToken uses. The prefix is
        // part of the token and therefore part of what gets hashed.
        $token = self::PREFIX . bin2hex(random_bytes(64));
        $row = (new APIToken())
            ->set('userID', $userID)
            ->set('name', $name)
            ->set('hash', self::hashToken($token))
            ->set('enabled', '1');
        // Written only with a value. A column left unset takes its NULL
        // default, so '' never reaches either column.
        if (null !== $scopes) {
            $row->set('scopes', json_encode(self::normalizeScopes($scopes)));
        }
        if (null !== $expires) {
            $row->set('expires', $expires);
        }
        if (!$row->save()) {
            // save() has a history of returning $this over a swallowed SQL
            // error, so a token whose hash did not store must not be handed
            // back as though it works -- it would authenticate nothing and
            // the user would have no way to tell.
            return false;
        }
        $row->audit(Audit::TOKEN_ISSUED, 'apitoken.create');
        return $token;
    }

    /**
     * Does this user already have a token by this name?
     *
     * Compared case-insensitively and on the trimmed value, because the
     * column exists to be read by a person deciding what to revoke and
     * "Backup" beside "backup " is the ambiguity the uniqueness rule is
     * there to prevent -- an exact-match check would let both exist.
     *
     * @param int    $userID The owner.
     * @param string $name   The proposed name.
     *
     * @return bool
     */
    public static function nameTaken($userID, $name)
    {
        $userID = (int)$userID;
        $name = trim((string)$name);
        if ($userID < 1 || '' === $name) {
            return false;
        }
        $rows = self::$DB
            ->query(
                'SELECT COUNT(*) AS `cnt` FROM `apiTokens`'
                . ' WHERE `atUserID` = :uid'
                . ' AND LOWER(TRIM(`atName`)) = LOWER(:name)',
                [],
                [':uid' => $userID, ':name' => $name]
            )
            ->fetch()
            ->get();
        return (int)($rows['cnt'] ?? 0) > 0;
    }
    /**
     * Enables or disables this token, recording the change.
     *
     * Here rather than at the call sites because there are two of them --
     * the user's API tab and the central pane -- and an audit trail with a
     * hole in it is worse than none: it invites the conclusion that nothing
     * happened.
     *
     * A token an OAuth client's secret was exchanged for is read-only here:
     * it can be disabled, never enabled again. Its client decides whether a
     * new one is issued (ADR 0054 D6), and re-enabling one that a rotation or
     * a disable ended would undo that.
     *
     * @param bool $enabled What to set it to.
     *
     * @return bool Whether anything changed.
     */
    public function setEnabled($enabled)
    {
        $want = $enabled ? '1' : '0';
        if ($enabled && (int)$this->get('clientID') > 0) {
            return false;
        }
        if ($want === (string)$this->get('enabled')) {
            // Not a no-op worth recording. A save button that touches
            // nothing should not fill the audit log with rows saying so.
            return false;
        }
        $this->set('enabled', $want)->save();
        $this->audit(
            $enabled ? Audit::TOKEN_ENABLED : Audit::TOKEN_DISABLED,
            'apitoken.edit'
        );
        return true;
    }

    /**
     * Deletes this token, recording it first.
     *
     * Recorded before the destroy because afterward there is nothing left
     * to read the owner and name off, and nothing else in the system
     * remembers that this token existed. What that ordering costs, and why
     * the row is shaped the way it is, is in audit() below.
     *
     * @return void
     */
    public function revoke()
    {
        $this->audit(Audit::TOKEN_DELETED, 'apitoken.delete');
        $this->destroy();
    }

    /**
     * Writes one audit row about this token.
     *
     * WHY THE SUBJECT IS THE TOKEN AND THE OWNER IS IN THE TEXT, which is
     * the opposite of what it looks like it should be.
     *
     * Audit::record() sets itself as Audit::$_current, and
     * FOGController::destroy() calls Audit::identify() -- which REVISES
     * $_current in place, stamping the destroyed object's own type, id and
     * name over whatever was there (ADR 0021 Decision 7: a delete's header
     * is the only record it leaves). So a row written here naming the OWNER
     * as its subject silently becomes a row naming the TOKEN, moments
     * later, with nothing logged and no error.
     *
     * Reordering does not fix it. Recording AFTER destroy() works for one
     * token and corrupts the previous one in a loop, because the next
     * destroy()'s identify() reaches back into the row the last record()
     * left as $_current -- which is exactly what the central pane's
     * multi-delete does.
     *
     * So every row here uses the subject identify() would impose anyway.
     * The two agree, the rewrite is a no-op, and the owner goes in `text`,
     * which identify() does not touch. All four token events are written
     * the same way so the log reads uniformly rather than the delete being
     * shaped differently from its siblings.
     *
     * The token and its hash are never recorded: a credential does not go
     * in a log (#1261/#1262).
     *
     * @param string $type       An Audit TOKEN_* constant.
     * @param string $permission The permission this exercised.
     *
     * @return void
     */
    public function audit($type, $permission)
    {
        $ownerID = (int)$this->get('userID');
        $owner = new User($ownerID);
        Audit::record(
            [
                'type' => $type,
                'subjectType' => 'apitoken',
                'subjectID' => (int)$this->get('id'),
                'subjectLabel' => (string)$this->get('name'),
                'permission' => $permission,
                // The fact the subject cannot carry. A token id means
                // nothing once the row is gone; whose credential it was is
                // the whole question anybody brings to this log.
                'text' => sprintf(
                    'owner=%s (%d)',
                    $owner->isValid() ? $owner->get('name') : '(deleted user)',
                    $ownerID
                ),
                'affectedCount' => 1,
                'renderable' => 1
            ]
        );
    }

    /**
     * Normalizes a scope list: trimmed, lowercase, unique, sorted.
     *
     * @param array $scopes The requested scopes.
     *
     * @return array
     */
    public static function normalizeScopes(array $scopes)
    {
        $out = [];
        foreach ($scopes as $scope) {
            $out[] = strtolower(trim((string)$scope));
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Does the scope parse against the permission registry?
     *
     * '*', 'node.*' with a registered node, or 'node.action' with an action
     * the node declares.
     *
     * @param string $scope A normalized scope.
     *
     * @return bool
     */
    public static function scopeParses($scope)
    {
        if ('*' === $scope) {
            return true;
        }
        $registry = Authorization::registry();
        $parts = Authorization::splitPermission($scope);
        if (null === $parts || !isset($registry[$parts[0]])) {
            return false;
        }
        list($node, $action) = $parts;
        if ('*' === $action) {
            return true;
        }
        return in_array($action, array_map('strval', (array)$registry[$node]), true);
    }

    /**
     * The effective permissions of the scoped token this request came in on.
     *
     * @return array|null Null when no scoped token is bound (no token, or a
     *                    full-access one), so nothing narrows.
     */
    private static function _boundPermissions()
    {
        return Authorization::boundTokenPermissions();
    }

    /**
     * Does the list name a task type while the task types cannot be read?
     *
     * Then scopeParses() refuses 'tasktype.<id>' as a type that does not
     * exist. 'tasktype.*' needs no list, so it is not affected.
     *
     * @param array $scopes The scopes or permissions.
     *
     * @return bool
     */
    private static function _typesUnread(array $scopes)
    {
        return [] !== preg_grep('/^tasktype\.(?!\*$)/', self::normalizeScopes($scopes))
            && null === Authorization::readTaskTypes();
    }

    /**
     * Do the owner's permissions nest inside the issuer's?
     *
     * A full token hands over everything the owner holds, so the owner has
     * to nest inside the issuer by the rule impersonation uses: '*' needs
     * '*', and each of the owner's wildcards is expanded to the node's
     * declared actions (Identity::expandPermissions) before comparing.
     * Issuer actions held one by one therefore cover a 'node.*'. This is
     * rule 5 of _checkScopes() for a null scope list, and the rule an
     * OAuth client's rotate and enable follow (ADR 0054 D6).
     *
     * @param array $ownerPerms  The owner's permissions.
     * @param array $issuerPerms The issuer's permissions.
     *
     * @return bool
     */
    public static function ownerNestsInside(array $ownerPerms, array $issuerPerms)
    {
        if (in_array('*', $ownerPerms, true)) {
            return in_array('*', $issuerPerms, true);
        }
        $held = Identity::expandPermissions($issuerPerms);
        $needs = array_keys(Identity::expandPermissions($ownerPerms));
        foreach ($needs as $need) {
            if (!isset($held[$need])
                && !Authorization::covers($issuerPerms, $need)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Applies the scope rules of generate(), in order.
     *
     * @param int        $userID   The owner.
     * @param mixed      $scopes   The requested scopes; an array or null.
     * @param int|null   $issuerID The issuer, when not the owner.
     *
     * @return string|null A refusal constant, or null when allowed.
     */
    private static function _checkScopes($userID, $scopes, $issuerID)
    {
        // 1 and 2: an empty list is not "no scope", it is a token that can
        // do nothing, and every entry has to parse.
        if (null !== $scopes) {
            if (!is_array($scopes) || [] === $scopes) {
                return self::INVALID_SCOPE;
            }
            $scopes = self::normalizeScopes($scopes);
            foreach ($scopes as $scope) {
                if ('' === $scope || !self::scopeParses($scope)) {
                    return self::INVALID_SCOPE;
                }
            }
        }
        $ownerPerms = Authorization::ownerPermissions($userID);
        // 3: the owner has to hold every scope.
        if (null !== $scopes) {
            foreach ($scopes as $scope) {
                if (!Authorization::covers($ownerPerms, $scope)) {
                    return self::SCOPE_NOT_HELD;
                }
            }
        }
        // 4: a token issued on a scoped token cannot widen past it, and
        // cannot be a full-access token.
        if (TokenScope::bound() && null !== TokenScope::boundScopes()) {
            if (null === $scopes) {
                return self::SCOPE_NOT_HELD;
            }
            $boundPerms = self::_boundPermissions();
            foreach ($scopes as $scope) {
                if (!Authorization::covers($boundPerms, $scope)) {
                    return self::SCOPE_NOT_HELD;
                }
            }
        }
        // 5: #2737, an issuer cannot hand over more than they hold.
        if (null !== $issuerID && (int)$issuerID !== (int)$userID) {
            $issuerPerms = Authorization::getPermissions((int)$issuerID);
            if (null === $scopes) {
                if (!self::ownerNestsInside($ownerPerms, $issuerPerms)) {
                    return self::SCOPE_NOT_HELD;
                }
            } else {
                foreach ($scopes as $scope) {
                    if (!Authorization::covers($issuerPerms, $scope)) {
                        return self::SCOPE_NOT_HELD;
                    }
                }
            }
        }
        return null;
    }

    /**
     * The scope check for an OAuth client (ADR 0054 D3), a public wrapper
     * over _checkScopes() with the client rules in front of it.
     *
     * NULL (full access) is refused, because a client always names its
     * scopes. A scope that is '*', or equals or lies under one of
     * Authorization::CLIENT_EXCLUDED_NODES, is refused, so a client can never
     * mint or widen a credential or change who holds which permission. What
     * is left goes through _checkScopes(): every scope must parse, and the
     * bound user and the issuer must both hold it.
     *
     * @param int        $userID   The user the client is bound to.
     * @param mixed      $scopes   The requested scopes; an array. NULL is refused.
     * @param int|null   $issuerID The user who creates the client.
     *
     * @return string|null A refusal constant, or null when allowed.
     */
    public static function checkClientScopes($userID, $scopes, $issuerID = null)
    {
        if (!is_array($scopes) || [] === $scopes) {
            return self::INVALID_SCOPE;
        }
        foreach (self::normalizeScopes($scopes) as $scope) {
            if (self::isScopeExcluded($scope)) {
                return self::SCOPE_EXCLUDED;
            }
        }
        return self::_checkScopes($userID, $scopes, $issuerID);
    }

    /**
     * Is a normalized scope one a machine client may never hold?
     *
     * @param string $scope A normalized scope.
     *
     * @return bool
     */
    public static function isScopeExcluded($scope)
    {
        if ('*' === $scope) {
            return true;
        }
        foreach (Authorization::CLIENT_EXCLUDED_NODES as $node) {
            if ($scope === $node || 0 === strpos($scope, $node . '.')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stores a token an OAuth client's secret was exchanged for (ADR 0054 D2).
     *
     * An ordinary apiTokens row: the owner is the client's bound user, the
     * name is oauth:<client_id>, and atClientID names the client. The name is
     * not unique, unlike generate()'s: a client holds many live tokens at
     * once. The caller has already decided the scopes and the expiry, so this
     * checks neither.
     *
     * @param OAuthClient $client  The client.
     * @param array       $scopes  The scopes granted.
     * @param string      $expires Storage-zone 'Y-m-d H:i:s'.
     *
     * @return string|false The plaintext token, shown once, or false when the
     *                      row did not store.
     */
    public static function issueForClient(OAuthClient $client, array $scopes, $expires)
    {
        $token = self::PREFIX . bin2hex(random_bytes(64));
        $label = 'oauth:' . (string)$client->get('clientID');
        $row = (new APIToken())
            ->set('userID', (int)$client->get('userID'))
            ->set('name', $label)
            ->set('hash', self::hashToken($token))
            ->set('enabled', '1')
            ->set('createdBy', $label)
            ->set('scopes', json_encode(self::normalizeScopes($scopes)))
            ->set('expires', (string)$expires)
            ->set('clientID', (int)$client->get('id'));
        if (!$row->save()) {
            return false;
        }
        return $token;
    }

    /**
     * The latest expiry FOG_API_TOKEN_MAX_DAYS allows. The web form clamps
     * its last day to this value, so both read it from here.
     *
     * A failed read is not "no cap" (#3909): it answers LIMIT_UNREAD, and
     * the caller issues no token. An empty value or a missing row is no cap.
     *
     * @return string|null Storage-zone 'Y-m-d H:i:s', null for no cap, or
     *                     LIMIT_UNREAD.
     */
    public static function expiryLimit()
    {
        $days = self::getSetting('FOG_API_TOKEN_MAX_DAYS');
        if (null === $days && !self::settingHasNoRow('FOG_API_TOKEN_MAX_DAYS')) {
            return self::LIMIT_UNREAD;
        }
        if ((int)$days < 1) {
            return null;
        }
        return self::niceDate('now')
            ->modify('+' . (int)$days . ' days')
            ->format('Y-m-d H:i:s');
    }

    /**
     * Validates the requested expiry against now and the maximum lifetime.
     *
     * @param string|null $expires Storage-zone 'Y-m-d H:i:s', or null.
     *
     * @return string|null The value to store, INVALID_EXPIRY or LIMIT_UNREAD.
     */
    private static function _checkExpiry($expires)
    {
        $now = strtotime(self::storageNow());
        if (null !== $expires) {
            $expires = trim((string)$expires);
            if (1 !== preg_match(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                $expires
            )) {
                return self::INVALID_EXPIRY;
            }
            $at = strtotime($expires);
            if (false === $at || $at <= $now) {
                return self::INVALID_EXPIRY;
            }
        }
        $limit = self::expiryLimit();
        if (self::LIMIT_UNREAD === $limit) {
            return $limit;
        }
        if (null !== $limit) {
            if (null === $expires) {
                return $limit;
            }
            if (strtotime($expires) > strtotime($limit)) {
                return self::INVALID_EXPIRY;
            }
        }
        return $expires;
    }

    /**
     * The read-only scope list for an owner: 'node.view' for every node that
     * declares 'view' and that the owner holds, narrowed to what the token
     * this request came in on allows.
     *
     * @param int      $userID   The owner.
     * @param int|null $issuerID Who issues it. When it is another user, a
     *                           view permission the issuer lacks is left
     *                           out, so generate()'s issuer rule (#2737)
     *                           trims the list instead of refusing it.
     *
     * @return array Empty when nothing qualifies; the caller reports
     *               SCOPE_NOT_HELD.
     */
    public static function readOnlyScopes($userID, $issuerID = null)
    {
        $held = self::_heldFilter($userID, $issuerID);
        $out = [];
        foreach (Authorization::registry() as $node => $actions) {
            if (!in_array('view', array_map('strval', (array)$actions), true)) {
                continue;
            }
            $perm = $node . '.view';
            if ($held($perm)) {
                $out[] = $perm;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * The scope list of an OAuth client that holds "everything it can"
     * (ADR 0054 D3: a client always stores an explicit list).
     *
     * For each registry node whose 'node.*' a client may hold: 'node.*' when
     * the owner, the bound token and the issuer all cover it, else each
     * 'node.action' they all cover. The list is a snapshot: a permission
     * added later, for example by a plugin, is not in it.
     *
     * @param int      $userID   The owner.
     * @param int|null $issuerID Who issues it. See readOnlyScopes().
     *
     * @return array Sorted. Empty when nothing qualifies.
     */
    public static function clientFullScopes($userID, $issuerID = null)
    {
        $held = array_flip(self::heldScopes($userID, $issuerID, true));
        $out = [];
        foreach (Authorization::registry() as $node => $actions) {
            if (isset($held[$node . '.*'])) {
                $out[] = $node . '.*';
                continue;
            }
            foreach ((array)$actions as $action) {
                if (isset($held[$node . '.' . $action])) {
                    $out[] = $node . '.' . $action;
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Every scope string the owner, this request's token and the issuer all
     * hold: what a picker may let somebody tick. Display only; generate()
     * and OAuthClient::create() stay the authority.
     *
     * @param int      $userID    The owner.
     * @param int|null $issuerID  Who issues it. See readOnlyScopes().
     * @param bool     $forClient True to leave out what a client may never
     *                            hold (isScopeExcluded()).
     *
     * @return array '*' when held, each 'node.*' held, and each
     *               'node.action' held, sorted.
     */
    public static function heldScopes($userID, $issuerID = null, $forClient = false)
    {
        $held = self::_heldFilter($userID, $issuerID);
        $out = [];
        if (!$forClient && $held('*')) {
            $out[] = '*';
        }
        foreach (Authorization::registry() as $node => $actions) {
            $scopes = [$node . '.*'];
            foreach ((array)$actions as $action) {
                $scopes[] = $node . '.' . $action;
            }
            foreach ($scopes as $scope) {
                if (!($forClient && self::isScopeExcluded($scope))
                    && $held($scope)
                ) {
                    $out[] = $scope;
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * A test for "does the owner, this request's token and the issuer all
     * hold this permission?" Shared by readOnlyScopes() and heldScopes(),
     * which clientFullScopes() is built on.
     *
     * @param int      $userID   The owner.
     * @param int|null $issuerID See readOnlyScopes().
     *
     * @return callable (string $perm): bool
     */
    private static function _heldFilter($userID, $issuerID)
    {
        $ownerPerms = Authorization::ownerPermissions((int)$userID);
        $boundPerms = self::_boundPermissions();
        $issuerPerms = (null !== $issuerID && (int)$issuerID !== (int)$userID)
            ? Authorization::getPermissions((int)$issuerID)
            : null;
        return static function ($perm) use (
            $ownerPerms,
            $boundPerms,
            $issuerPerms
        ) {
            if (!Authorization::covers($ownerPerms, $perm)) {
                return false;
            }
            if (null !== $boundPerms
                && !Authorization::covers($boundPerms, $perm)
            ) {
                return false;
            }
            return null === $issuerPerms
                || Authorization::covers($issuerPerms, $perm);
        };
    }

    /**
     * This token's scope list.
     *
     * @return array|null Null for a token with no list (full access). An
     *                    unreadable list is [] -- deny all -- so a damaged
     *                    value fails closed.
     */
    public function scopes()
    {
        return self::decodeScopes($this->get('scopes'));
    }

    /**
     * Whether the scope list holds this permission by its own name. A token
     * with no list, or with a wildcard, does not name it.
     *
     * @param string $permission The permission.
     *
     * @return bool
     */
    public function namesScope(string $permission): bool
    {
        return in_array($permission, $this->scopes() ?? [], true);
    }

    /**
     * Decodes a stored atScopes value. scopes() reads through this, and so
     * does the token grid, which holds raw rows and not models.
     *
     * @param mixed $value The column value.
     *
     * @return array|null As scopes().
     */
    public static function decodeScopes($value)
    {
        $raw = trim((string)$value);
        if ('' === $raw) {
            return null;
        }
        $list = json_decode($raw, true);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $scope) {
            if (!is_string($scope)) {
                return [];
            }
            $out[] = $scope;
        }
        return $out;
    }

    /**
     * This token's expiry.
     *
     * @return string|null Storage-zone datetime, or null for none.
     */
    public function expires()
    {
        $raw = trim((string)$this->get('expires'));
        return '' === $raw ? null : $raw;
    }

    /**
     * Finds the token row for a presented token and checks it is usable.
     *
     * The order is the point. An unknown hash, a disabled token and a token
     * whose owner is gone all answer 'invalid'. Expiry is checked LAST, so a
     * token that is both disabled and expired says 'invalid' and the expiry
     * reason is only given for a token that would otherwise work.
     *
     * 'disabled' is a token whose owner is disabled (#3158 U5a). It exists
     * for the audit row only: a caller answers it exactly as it answers
     * 'invalid', so the answer does not say the account exists.
     *
     * @param string      $token  The presented token, exactly as sent.
     * @param string|null $reason Set to 'invalid', 'disabled' or 'expired' on
     *                            a refusal.
     *
     * @return APIToken|null The row, or null when the token is unusable.
     */
    public static function lookup($token, &$reason = null)
    {
        $reason = 'invalid';
        $token = trim((string)$token);
        if ('' === $token) {
            return null;
        }
        $row = (new APIToken())
            ->set('hash', self::hashToken($token))
            ->load('hash');
        $refusal = $row->refusal();
        if (null !== $refusal) {
            $reason = $refusal;
            return null;
        }
        $reason = null;
        $row->touch();
        return $row;
    }

    /**
     * Why this loaded token row is unusable, or null when it is usable.
     *
     * lookup() and content.php's transfer-token check (ADR 0055, D4) both
     * call this, so the two cannot drift. The order is the point. An unknown
     * row, a disabled token and a token whose owner is gone all answer
     * 'invalid'. Expiry is checked LAST, so a token that is both disabled and
     * expired says 'invalid' and the expiry reason is only given for a token
     * that would otherwise work. A token whose owner is disabled answers
     * 'disabled', after the token's own checks and before expiry, and every
     * caller answers that as it answers 'invalid' (#3158 U5a).
     *
     * @return string|null 'invalid', 'disabled', 'expired', or null.
     */
    public function refusal()
    {
        if (!$this->isValid()) {
            return 'invalid';
        }
        // The per-token kill switch. Independent of users.uAllowAPI, which
        // governs fog-user-token and is not consulted here (ADR 0027).
        if ('1' !== (string)$this->get('enabled')) {
            return 'invalid';
        }
        $user = new User((int)$this->get('userID'));
        if (!$user->isValid()) {
            // The owner is gone but the token is not. Destroying a user is
            // supposed to destroy its tokens; refuse rather than authenticate
            // as nobody, so a missed cascade fails closed instead of leaving
            // a working ownerless credential.
            return 'invalid';
        }
        // A disabled owner's tokens stop with the account, and work again
        // when it is enabled. Read from the row loaded above, on this
        // request, so a disable takes effect on the token's next use.
        if ($user->isDisabled()) {
            return 'disabled';
        }
        // ADR 0054 D6, the fail-closed net behind the disable, delete and
        // rotate transactions. A token an OAuth client issued stops working
        // when its client is missing or disabled, or when its owner is no
        // longer API-only, even if the cascade or the transaction that
        // should have disabled the row never ran. A token a person minted
        // (no client) is untouched.
        $clientID = (int)$this->get('clientID');
        if ($clientID > 0) {
            $client = new OAuthClient($clientID);
            if (!$client->isValid()
                || '1' !== (string)$client->get('enabled')
                || !$user->isAPIOnly()
            ) {
                return 'invalid';
            }
        }
        $expires = $this->expires();
        if (null !== $expires
            && strtotime($expires) <= strtotime(self::storageNow())
        ) {
            return 'expired';
        }
        return null;
    }

    /**
     * Records that this token was used, at most once per LAST_USED_TTL.
     *
     * @return void
     */
    public function touch()
    {
        $last = trim((string)$this->get('lastUsed'));
        // Only ever written with a real datetime. FOG has a standing defect
        // class where save() puts '' into a date column and the cleared
        // sql_mode stores it as 0000-00-00, which would make "never used"
        // indistinguishable from "used at the epoch" -- the fact this column
        // exists to record.
        if ('' !== $last && self::niceDate($last)->getTimestamp() > time() - self::LAST_USED_TTL) {
            return;
        }
        $this
            ->set('lastUsed', self::storageNow())
            ->save();
    }
}
