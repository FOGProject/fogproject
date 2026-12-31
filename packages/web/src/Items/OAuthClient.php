<?php
/**
 * One OAuth 2.0 client, bound to one API-only user.
 *
 * PHP version 7.4+
 *
 * @category OAuthClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Base\FOGController;

/**
 * One OAuth 2.0 client, bound to one API-only user.
 *
 * ADR 0054. A machine client trades a secret for a short-lived access token
 * at POST /api/v1/oauth/token (FOG\Router\OAuthToken). The access token is an
 * ordinary apiTokens row (APIToken::issueForClient()), so request checking
 * is the existing Bearer path.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, for the reason APIToken is:
 * a generic REST class would expose the secret hash on GET and let a PUT
 * mass-assign the user, the hash and the scopes. Creating, rotating,
 * disabling and deleting a client are UI actions, behind a session and CSRF.
 *
 * The secret is 32 random bytes, base64url, shown once, stored as SHA-256.
 * The same reasoning as APIToken::hashToken(): a 256-bit random secret
 * cannot be guessed, so a slow hash would cost every token request and add
 * nothing. A client never chooses its own secret.
 *
 * @category OAuthClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class OAuthClient extends FOGController
{
    /**
     * Prefix every client id carries, so one is recognizable on sight.
     *
     * @var string
     */
    const ID_PREFIX = 'fogc_';

    /**
     * create()'s answer when the bound user is missing or is not API-only.
     * A client for any other user would give that account a second way in
     * that does not need its password (ADR 0054 D3).
     *
     * @var string
     */
    const NOT_API_ONLY = 'not-api-only';

    /**
     * The token lifetime in seconds when FOG_OAUTH_TOKEN_TTL is unset.
     *
     * @var int
     */
    const DEFAULT_TTL = 3600;

    /**
     * The shortest and the longest lifetime a token may be given, in seconds.
     * The setting is clamped to this range in tokenTTL().
     *
     * @var int
     */
    const MIN_TTL = 60;
    const MAX_TTL = 86400;

    /**
     * A user id no account holds, loaded in place of the bound user when the
     * client id is unknown, so every authenticate() path does one user load
     * (ADR 0054 D4). It is the largest value of the int(11) column.
     *
     * @var int
     */
    const DUMMY_USER_ID = 2147483647;

    /**
     * What an unknown client id is compared against, so the compare costs the
     * same as a real one. 64 hex characters, never the hash of a secret
     * anyone holds.
     *
     * @var string
     */
    const DUMMY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'oauthClients';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ocID',
        'clientID' => 'ocClientID',
        'secretHash' => 'ocSecretHash',
        'userID' => 'ocUserID',
        'name' => 'ocName',
        'scopes' => 'ocScopes',
        'enabled' => 'ocEnabled',
        'createdTime' => 'ocCreatedTime',
        'createdBy' => 'ocCreatedBy',
        'lastUsed' => 'ocLastUsed'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'clientID',
        'userID',
        'secretHash',
        'scopes'
    ];

    /**
     * Keys that end in "id" without being a foreign key. The client id is a
     * public random string, so the ORM must not treat it as a row id.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'clientID'
    ];

    /**
     * Hashes a presented secret into what the table stores.
     *
     * @param string $secret The presented secret, exactly as sent.
     *
     * @return string 64 hex characters.
     */
    public static function hashSecret($secret)
    {
        return hash('sha256', (string)$secret);
    }

    /**
     * A new secret: 32 random bytes, base64url, no padding.
     *
     * @return string
     */
    private static function _newSecret()
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * The lifetime in seconds of a token a client is issued.
     *
     * FOG_OAUTH_TOKEN_TTL, 3600 when unset, held to 60..86400 here and not
     * only in the settings page, because the row can be written by anything.
     * OAuthToken then shortens it to FOG_API_TOKEN_MAX_DAYS (ADR 0054 D5).
     *
     * @return int
     */
    public static function tokenTTL()
    {
        $ttl = (int)self::getSetting('FOG_OAUTH_TOKEN_TTL');
        if ($ttl < 1) {
            return self::DEFAULT_TTL;
        }
        return max(self::MIN_TTL, min(self::MAX_TTL, $ttl));
    }

    /**
     * Creates a client and returns its id and its secret, shown once.
     *
     * Refuses a bound user who is missing or not API-only, and scopes that
     * APIToken::checkClientScopes() refuses. Both the bound user and the
     * creating user must hold every scope (ADR 0052 D1 and D3).
     *
     * @param int    $userID   The API-only user the client is bound to.
     * @param string $name     What the client is for.
     * @param mixed  $scopes   The scope list. NULL is refused.
     * @param int    $issuerID The user who creates it.
     *
     * @return array|string|false ['client' => OAuthClient, 'clientID' =>
     *                            string, 'secret' => string]; or a refusal:
     *                            NOT_API_ONLY, or one of APIToken's INVALID_SCOPE,
     *                            SCOPE_NOT_HELD, TYPES_UNREAD or SCOPE_EXCLUDED;
     *                            or false when it did not store.
     */
    public static function create($userID, $name, $scopes, $issuerID)
    {
        $userID = (int)$userID;
        $name = trim((string)$name);
        if ($userID < 1 || '' === $name) {
            return false;
        }
        $user = new User($userID);
        if (!$user->isValid() || !$user->isAPIOnly()) {
            return self::NOT_API_ONLY;
        }
        $refusal = APIToken::checkClientScopes($userID, $scopes, $issuerID);
        if (null !== $refusal) {
            return $refusal;
        }
        $clientID = self::ID_PREFIX . bin2hex(random_bytes(16));
        $secret = self::_newSecret();
        // The acting user, by the id passed in, not by whoever the session
        // global names: the issuer is the one the scope rules were applied to.
        $issuer = new User((int)$issuerID);
        $row = (new OAuthClient())
            ->set('clientID', $clientID)
            ->set('secretHash', self::hashSecret($secret))
            ->set('userID', $userID)
            ->set('name', $name)
            ->set(
                'scopes',
                json_encode(APIToken::normalizeScopes((array)$scopes))
            )
            ->set('enabled', '1');
        if ($issuer->isValid()) {
            $row->set('createdBy', trim((string)$issuer->get('name')));
        }
        if (!$row->save() || !(int)$row->get('id')) {
            return false;
        }
        $row->audit(Audit::OAUTH_CLIENT_CREATED, 'oauthclient.create');
        return [
            'client' => $row,
            'clientID' => $clientID,
            'secret' => $secret
        ];
    }

    /**
     * This client's scope list.
     *
     * @return array An unreadable or empty list is [] (deny all), so a damaged
     *               value fails closed. A client never has a NULL list.
     */
    public function scopes()
    {
        $list = APIToken::decodeScopes($this->get('scopes'));
        return null === $list ? [] : $list;
    }

    /**
     * Finds the client for a presented id and secret (ADR 0054 D4).
     *
     * EVERY path does one hash compare and one user load, whether or not the
     * id exists: an unknown id is compared against DUMMY_HASH and loads
     * DUMMY_USER_ID. The results are combined only after both have run, so
     * neither the compare nor the lookup shows whether an id exists. Matches
     * only when the id exists and is enabled, the bound user is valid and
     * API-only, and the secret's hash is equal.
     *
     * The id column is case-insensitive, so the stored id is compared again
     * exactly. An id that differs only in case is not this client.
     *
     * @param string $clientID The presented client id.
     * @param string $secret   The presented secret, exactly as sent.
     *
     * @return OAuthClient|null The client, or null for every failure.
     */
    public static function authenticate($clientID, $secret)
    {
        $clientID = (string)$clientID;
        $row = null;
        if ('' !== $clientID) {
            $row = (new OAuthClient())
                ->set('clientID', $clientID)
                ->load('clientID');
        }
        $known = null !== $row
            && $row->isValid()
            && hash_equals((string)$row->get('clientID'), $clientID);
        $stored = $known ? (string)$row->get('secretHash') : self::DUMMY_HASH;
        $userID = $known ? (int)$row->get('userID') : self::DUMMY_USER_ID;
        $hashEqual = hash_equals($stored, self::hashSecret($secret));
        $user = new User($userID);
        $usable = $known
            && '1' === (string)$row->get('enabled')
            && $user->isValid()
            && $user->isAPIOnly();
        if ($hashEqual && $usable) {
            return $row;
        }
        return null;
    }

    /**
     * Records that a token was issued to this client.
     *
     * One targeted UPDATE, never save(): a save() would write this object's
     * whole row back, and a rotate or a disable that ran since it was loaded
     * would be undone with its old secret hash.
     *
     * @return void
     */
    public function touch()
    {
        self::$DB->query(
            'UPDATE `oauthClients` SET `ocLastUsed` = :now WHERE `ocID` = :id',
            [],
            [':now' => self::storageNow(), ':id' => (int)$this->get('id')]
        );
    }

    /**
     * Enables or disables this client, recording the change.
     *
     * Disabling also disables every token the client issued, in the same
     * transaction (ADR 0054 D6). Enabling does not re-enable them.
     *
     * @param bool $enabled What to set it to.
     *
     * @return bool Whether anything changed.
     */
    public function setEnabled($enabled)
    {
        $want = $enabled ? '1' : '0';
        if ($want === (string)$this->get('enabled')) {
            return false;
        }
        $id = (int)$this->get('id');
        try {
            self::$DB->transaction(
                static function () use ($want, $id) {
                    self::$DB->query(
                        'UPDATE `oauthClients` SET `ocEnabled` = :e'
                        . ' WHERE `ocID` = :id',
                        [],
                        [':e' => $want, ':id' => $id]
                    );
                    if ('0' === $want) {
                        self::_disableTokens($id);
                    }
                }
            );
        } catch (\Throwable $e) {
            self::logFault(
                sprintf('OAuth client %d was not changed: %s', $id, $e->getMessage())
            );
            return false;
        }
        $this->set('enabled', $want);
        $this->audit(
            $enabled ? Audit::OAUTH_CLIENT_ENABLED : Audit::OAUTH_CLIENT_DISABLED,
            'oauthclient.edit'
        );
        return true;
    }

    /**
     * Replaces the secret and disables every token already issued, in one
     * transaction (ADR 0054 D6): a leaked secret means the holder already has
     * tokens.
     *
     * @return string|false The new secret, shown once, or false when nothing
     *                      changed.
     */
    public function rotate()
    {
        $id = (int)$this->get('id');
        $secret = self::_newSecret();
        $hash = self::hashSecret($secret);
        try {
            self::$DB->transaction(
                static function () use ($id, $hash) {
                    self::$DB->query(
                        'UPDATE `oauthClients` SET `ocSecretHash` = :h'
                        . ' WHERE `ocID` = :id',
                        [],
                        [':h' => $hash, ':id' => $id]
                    );
                    self::_disableTokens($id);
                }
            );
        } catch (\Throwable $e) {
            self::logFault(
                sprintf('OAuth client %d was not rotated: %s', $id, $e->getMessage())
            );
            return false;
        }
        $this->set('secretHash', $hash);
        $this->audit(Audit::OAUTH_CLIENT_ROTATED, 'oauthclient.edit');
        return $secret;
    }

    /**
     * Deletes this client and every token it issued, in one transaction.
     *
     * Recorded after the transaction succeeds, so a delete that rolled back
     * leaves no row saying it happened. This object still holds the name and
     * the bound user the row is written from. The tokens are disabled before
     * the delete, so a skipped cascade still leaves none usable
     * (APIToken::lookup() refuses a token whose client is missing).
     *
     * @return bool Whether it was deleted.
     */
    public function revoke()
    {
        $id = (int)$this->get('id');
        try {
            self::$DB->transaction(
                static function () use ($id) {
                    self::_disableTokens($id);
                    self::$DB->query(
                        'DELETE FROM `oauthClients` WHERE `ocID` = :id',
                        [],
                        [':id' => $id]
                    );
                }
            );
        } catch (\Throwable $e) {
            self::logFault(
                sprintf('OAuth client %d was not deleted: %s', $id, $e->getMessage())
            );
            return false;
        }
        $this->audit(Audit::OAUTH_CLIENT_DELETED, 'oauthclient.delete');
        return true;
    }

    /**
     * Disables every token a client issued.
     *
     * @param int $id The client's ocID.
     *
     * @return void
     */
    private static function _disableTokens($id)
    {
        self::$DB->query(
            'UPDATE `apiTokens` SET `atEnabled` = 0 WHERE `atClientID` = :id',
            [],
            [':id' => (int)$id]
        );
    }

    /**
     * Writes one audit row about this client.
     *
     * The subject is the client and its bound user is in the text, for the
     * reason APIToken::audit() gives: destroy() restamps the subject of the
     * current audit row with the destroyed object. The secret and its hash
     * are never recorded (#1261/#1262).
     *
     * @param string $type       An Audit OAUTH_CLIENT_* constant.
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
                'subjectType' => 'oauthclient',
                'subjectID' => (int)$this->get('id'),
                'subjectLabel' => (string)$this->get('name'),
                'permission' => $permission,
                'text' => sprintf(
                    'client_id=%s user=%s (%d)',
                    (string)$this->get('clientID'),
                    $owner->isValid() ? $owner->get('name') : '(deleted user)',
                    $ownerID
                ),
                'affectedCount' => 1,
                'renderable' => 1
            ]
        );
    }
}
