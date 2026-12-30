<?php
/**
 * The scope list of the API token that authenticated this request.
 *
 * PHP version 7.4+
 *
 * @category TokenScope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Auth;

/**
 * The scope list of the API token that authenticated this request.
 *
 * ADR 0052. A token acts as its owner, narrowed to a list of permission
 * strings. RouteAuth::_testBearer() binds the owner and the list here after the
 * token resolves. Authorization::getPermissions() reads it AFTER its own
 * cache, so the cache always holds the owner's unnarrowed permissions.
 *
 * The list is bound to ONE user id. A question about any other user (an
 * impersonation target, a permission check on behalf of someone else) is
 * answered with that user's own permissions, never the token's.
 *
 * NULL scopes means a token with no scope list (full access). It narrows
 * nothing.
 *
 * @category TokenScope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TokenScope
{
    /**
     * Is a token bound to this request?
     *
     * @var bool
     */
    private static $_bound = false;

    /**
     * The owner of the bound token.
     *
     * @var int
     */
    private static $_owner = 0;

    /**
     * The bound scope list, or null for no narrowing.
     *
     * @var array|null
     */
    private static $_scopes = null;

    /**
     * Did the bound token come from an OAuth client (apiTokens.atClientID)?
     *
     * ADR 0054 D3. Request-scoped, like everything here: bind() sets it from
     * the token row, clear() resets it, and it is never written to a shared
     * cache. Authorization reads it to refuse the credential-management
     * routes whatever the token's scopes say.
     *
     * @var bool
     */
    private static $_client = false;

    /**
     * Binds a token's owner and scope list to this request.
     *
     * @param int        $ownerID  The token's owner.
     * @param array|null $scopes   The scope list, null for no narrowing.
     * @param bool       $isClient Whether an OAuth client issued the token.
     *
     * @return void
     */
    public static function bind($ownerID, $scopes, $isClient = false)
    {
        self::$_bound = true;
        self::$_owner = (int)$ownerID;
        self::$_scopes = null === $scopes ? null : array_values($scopes);
        self::$_client = (bool)$isClient;
    }

    /**
     * Forgets the bound token.
     *
     * @return void
     */
    public static function clear()
    {
        self::$_bound = false;
        self::$_owner = 0;
        self::$_scopes = null;
        self::$_client = false;
    }

    /**
     * Was the token this request came in on issued to an OAuth client?
     *
     * @param int|null $userID The user asked about. Null is the acting user.
     *                         Another user's question is never answered with
     *                         this request's token, as scopesFor() does not.
     *
     * @return bool
     */
    public static function isClientToken($userID = null)
    {
        if (!self::$_bound || !self::$_client) {
            return false;
        }
        return null === $userID || (int)$userID === self::$_owner;
    }

    /**
     * The scope list that applies to this user.
     *
     * @param int $userID The user asked about.
     *
     * @return array|null The list only when the user is the bound owner and
     *                    the bound list is not null; otherwise null.
     */
    public static function scopesFor($userID)
    {
        if (!self::$_bound
            || null === self::$_scopes
            || (int)$userID !== self::$_owner
        ) {
            return null;
        }
        return self::$_scopes;
    }

    /**
     * Is a token bound to this request?
     *
     * @return bool
     */
    public static function bound()
    {
        return self::$_bound;
    }

    /**
     * The bound scope list.
     *
     * @return array|null
     */
    public static function boundScopes()
    {
        return self::$_scopes;
    }

    /**
     * The bound token's owner.
     *
     * @return int
     */
    public static function boundOwner()
    {
        return self::$_owner;
    }
}
