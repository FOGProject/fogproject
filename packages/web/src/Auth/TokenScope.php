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
 * strings. Route::_testBearer() binds the owner and the list here after the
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
     * Binds a token's owner and scope list to this request.
     *
     * @param int        $ownerID The token's owner.
     * @param array|null $scopes  The scope list, null for no narrowing.
     *
     * @return void
     */
    public static function bind($ownerID, $scopes)
    {
        self::$_bound = true;
        self::$_owner = (int)$ownerID;
        self::$_scopes = null === $scopes ? null : array_values($scopes);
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
