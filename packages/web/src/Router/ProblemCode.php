<?php
/**
 * The registry of REST API problem codes (ADR 0049).
 *
 * PHP version 7.4+
 *
 * @category ProblemCode
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;

/**
 * The registry of REST API problem codes.
 *
 * A code is `<area>.<condition>` in lowercase snake case. A client branches
 * on the code, never on the title or the detail, because both are translated.
 * Core codes come from core(). An entity code, `<class>.not_found`, is built
 * from the route class, or from the v2 noun on `/api/v2`, and is not listed. A plugin adds codes through the
 * `API_PROBLEM_CODES` hook, inside its own `plugin.<name>.` namespace.
 *
 * @category ProblemCode
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ProblemCode extends FOGBase
{
    /**
     * The shape a plugin code must have. Group 1 is the plugin name.
     */
    const PLUGIN_PATTERN = '/^plugin\.([a-z0-9_]+)\.[a-z0-9_.]+$/';
    /**
     * Objects the API names in a 404 that are not in Route::$validClasses.
     */
    const EXTRA_ENTITIES = ['bootpin', 'webhook', 'imagetransfer', 'snapintransfer', 'printercatalog'];
    /**
     * The service classes that only v2 names in a 404. v1 answers one of its
     * own codes there, and keeps it.
     */
    const V2_ENTITIES = ['agentenrolltoken', 'agentenrollment'];
    /**
     * The core codes, built once: code => [default status, translated title].
     *
     * Every title is a literal _() call so xgettext can find it.
     *
     * @var array|null
     */
    private static $_core = null;
    /**
     * The plugin codes the hook gave and the registry accepted.
     *
     * @var array|null
     */
    private static $_plugin = null;
    /**
     * What the hook offered, by reference, before it is checked.
     *
     * @var array
     */
    private static $_offered = [];
    /**
     * The core codes: code => [default status, title].
     *
     * @return array
     */
    public static function core()
    {
        if (null === self::$_core) {
            self::$_core = [
                'request.invalid' => [400, _('Bad request')],
                'request.body_not_object' => [400, _('The request body must be a JSON object')],
                'request.unknown_filter' => [400, _('Unknown filter field')],
                'request.method_not_allowed' => [405, _('Method not allowed')],
                'request.refused' => [406, _('The request was refused')],
                'request.conflict' => [409, _('Conflict')],
                // A create hit a unique key (#2756). Nothing was written.
                'resource.duplicate' => [409, _('The item already exists')],
                'request.too_large' => [413, _('The request is too large')],
                // Write safety (phase 4): If-Match, Idempotency-Key and the
                // rate limits. The server.busy code is a 503 that carries
                // Retry-After: the object lock was not free in time.
                'request.precondition_failed' => [412, _('The object changed since you read it')],
                // The object has no ETag to compare (ADR 0050). Only v2
                // answers it.
                'request.if_match_refused' => [422, _('This operation takes no If-Match')],
                'idempotency.key_invalid' => [400, _('The Idempotency-Key header is not valid')],
                'idempotency.key_reused' => [422, _('The Idempotency-Key was used for a different request')],
                'idempotency.in_progress' => [409, _('The first request with this Idempotency-Key has no answer')],
                'task.active_conflict' => [409, _('The requested task conflicts with existing work.')],
                'task.confirmation_changed' => [409, _('The task changed. Refresh its details and confirm again.')],
                'rate_limit.exceeded' => [429, _('Too many requests')],
                'rate_limit.auth_failures' => [429, _('Too many failed sign-in attempts')],
                'server.busy' => [503, _('The server is busy')],
                'auth.unauthenticated' => [401, _('Authentication required')],
                'auth.token_invalid' => [401, _('The token is not valid')],
                'auth.token_expired' => [401, _('The token expired')],
                'auth.token_revoked' => [401, _('The token was revoked')],
                // The image transfer grant needs a Bearer API token (ADR
                // 0055, D3). A session, basic auth or the legacy pair
                // cannot name the token that minted the grant.
                'auth.bearer_required' => [401, _('This route needs a Bearer API token')],
                // FOG_API_REFUSE_LEGACY_AUTH is on (#3216): Basic auth and
                // the fog-api-token/fog-user-token pair are refused.
                'auth.legacy_refused' => [401, _('Basic auth and the legacy token headers are turned off')],
                'auth.forbidden' => [403, _('Forbidden')],
                'auth.csrf_invalid' => [403, _('The CSRF token is not valid')],
                'auth.out_of_scope' => [403, _('The object is outside your scope')],
                'auth.network_denied' => [403, _('Access from this network is denied')],
                'auth.tls_required' => [403, _('An API credential needs HTTPS')],
                'validation.required' => [400, _('A required field is empty')],
                'validation.invalid' => [400, _('A field value is not valid')],
                'validation.unknown_field' => [400, _('Unknown field')],
                'validation.failed' => [422, _('Validation failed')],
                'route.not_found' => [404, _('Not found')],
                'server.internal' => [500, _('Internal error')],
                'server.database' => [500, _('Internal error')],
                'server.not_implemented' => [501, _('Not implemented')],
                'server.unavailable' => [503, _('Service unavailable')],
                // The v2 live lists: FOG reads them from GitHub or from a
                // storage node, and never answers an empty list for no answer.
                'upstream.unavailable' => [503, _('A service that FOG reads from does not answer')],
                'storagenode.unavailable' => [503, _('The storage node does not answer')],
                // Webhooks (ADR 0051 section 6). The signing key file is
                // missing or bad, so a secret cannot be stored. Nothing was
                // saved. A 503 so the client does not take it for its own
                // fault.
                'webhook.key_unavailable' => [503, _('The webhook signing key is not available')],
                // The image transfer grant (ADR 0055, D3). No node holds a
                // verified copy of the current generation, or one does but
                // none can serve it over HTTPS. Or the image is a WIM image
                // and the caller did not name that engine (#3577).
                'imagetransfer.not_verified' => [409, _('No server holds a verified copy of this image')],
                'imagetransfer.no_serving_node' => [409, _('No server that holds this image can serve it over HTTPS')],
                'imagetransfer.engine_unsupported' => [409, _('The pulling server did not name the imaging engine of this image')],
                // The snapin transfer grant (#3089).
                'snapintransfer.no_serving_node' => [409, _('No server can serve this snapin over HTTPS')],
                // The storage pools of a node (#4095). not_found is a node or
                // a pool that is not there, or that the caller cannot see.
                'storage_pool.invalid' => [400, _('The request for the storage pool is not valid')],
                'storage_pool.not_found' => [404, _('Storage pool or storage node not found')],
                'storage_pool.conflict' => [409, _('The storage pool cannot be used or changed now')],
                // The image stores (#4248). not_found is also a store whose
                // storage nodes the caller cannot see.
                'image_store.invalid' => [400, _('The request for the image store is not valid')],
                'image_store.not_found' => [404, _('Image store not found')],
            ];
        }

        return self::$_core;
    }
    /**
     * Whether $class is an object the API can answer a not-found for.
     *
     * @param string $class The lowercase class name.
     *
     * @return bool
     */
    public static function isEntity($class)
    {
        return '' !== $class
            && (in_array($class, self::entities(), true)
            || (ApiVersion::isV2() && in_array($class, self::V2_ENTITIES, true)));
    }
    /**
     * Every class that has a `<class>.not_found` code on v1.
     *
     * @return array
     */
    public static function entities()
    {
        return array_merge(
            (array)Route::$validClasses,
            self::EXTRA_ENTITIES,
            array_diff(array_keys(V2Routes::SERVICES), self::V2_ENTITIES)
        );
    }
    /**
     * The not-found code of every class. v2 names a class by its noun
     * (V2Routes::codeName()), and has no route for the entities that only v1
     * names.
     *
     * @param bool $v2 Whether for v2.
     *
     * @return array
     */
    private static function _notFoundCodes($v2)
    {
        $names = $v2
            ? array_map([V2Routes::class, 'codeName'], array_merge((array)Route::$validClasses, array_keys(V2Routes::SERVICES)))
            : self::entities();

        return array_map(
            static function ($name) {
                return $name . '.not_found';
            },
            $names
        );
    }
    /**
     * Every code this server can answer, the plugin codes included, sorted.
     *
     * Problem::build() replaces a code that is not one of these.
     *
     * @param bool $v2 Whether on v2.
     *
     * @return array
     */
    public static function all($v2 = false)
    {
        $codes = array_merge(array_keys(self::core() + self::_pluginCodes()), self::_notFoundCodes($v2));
        $codes = array_values(array_unique($codes));
        sort($codes);

        return $codes;
    }
    /**
     * Whether $code is an entity not-found code of the version the request is
     * on, `<class>.not_found`.
     *
     * @param string $code The code to test.
     *
     * @return bool
     */
    private static function _isEntityNotFound($code)
    {
        if ('.not_found' !== substr($code, -10)) {
            return false;
        }
        if (ApiVersion::isV2()) {
            return in_array($code, self::_notFoundCodes(true), true);
        }

        return self::isEntity(substr($code, 0, -10));
    }
    /**
     * Fires the plugin hook once and keeps the entries it may keep.
     *
     * Each refusal is logged: a plugin outside its namespace, a plugin that is
     * not installed, and a code that shadows a core code.
     *
     * @return array
     */
    private static function _pluginCodes()
    {
        if (null !== self::$_plugin) {
            return self::$_plugin;
        }
        self::$_plugin = [];
        // The hook may touch the database (the first processEvent() of an
        // event name saves a row). This runs while an error is being
        // answered, and the error can be a dead database. A failure here
        // must cost the plugin codes, not the response.
        try {
            self::$HookManager->processEvent(
                'API_PROBLEM_CODES',
                ['codes' => &self::$_offered]
            );
        } catch (\Throwable $e) {
            error_log('FOG API: API_PROBLEM_CODES failed: ' . $e->getMessage());
            return self::$_plugin;
        }
        $installed = array_map('strtolower', (array)self::$pluginsinstalled);
        foreach ((array)self::$_offered as $code => $entry) {
            if (is_string($code)
                && (isset(self::core()[$code]) || self::_isEntityNotFound($code))
            ) {
                error_log("FOG API: refused problem code '$code': it shadows a core code");
                continue;
            }
            if (!is_string($code) || !preg_match(self::PLUGIN_PATTERN, $code, $m)) {
                $shown = is_string($code) ? $code : gettype($code);
                error_log("FOG API: refused problem code '$shown': not in a plugin.<name>. namespace");
                continue;
            }
            if (!in_array($m[1], $installed, true)) {
                error_log("FOG API: refused problem code '$code': plugin '{$m[1]}' is not installed");
                continue;
            }
            $entry = (array)$entry;
            self::$_plugin[$code] = [
                (int)($entry[0] ?? 400),
                (string)($entry[1] ?? $code)
            ];
        }

        return self::$_plugin;
    }
    /**
     * Forgets the plugin codes, so the hook fires again. For tests.
     *
     * @return void
     */
    public static function reset()
    {
        self::$_plugin = null;
        self::$_offered = [];
    }
    /**
     * Looks a code up.
     *
     * @param mixed $code The code.
     *
     * @return array|null [status, title], or null when the code is unknown.
     */
    public static function lookup($code)
    {
        if (!is_string($code) || '' === $code) {
            return null;
        }
        if (isset(self::core()[$code])) {
            return self::core()[$code];
        }
        if (self::_isEntityNotFound($code)) {
            return [404, _('Not found')];
        }
        // The hook runs only for a code the core does not know, so an
        // ordinary error never pays for it.
        $plugin = self::_pluginCodes();

        return $plugin[$code] ?? null;
    }
    /**
     * The anchor on the problem codes page that explains a code.
     *
     * A core code has its own anchor. The generated `<class>.not_found`
     * codes share `class.not_found`, and every plugin code shares
     * `plugin-codes`: the page cannot list codes that depend on the classes
     * and the plugins one server has.
     *
     * @param string $code The code.
     *
     * @return string
     */
    public static function typeAnchor($code)
    {
        $code = (string)$code;
        if (isset(self::core()[$code])) {
            return $code;
        }
        if (self::_isEntityNotFound($code)) {
            return 'class.not_found';
        }
        if (preg_match(self::PLUGIN_PATTERN, $code)) {
            return 'plugin-codes';
        }

        return $code;
    }
    /**
     * Whether a code is registered.
     *
     * @param mixed $code The code.
     *
     * @return bool
     */
    public static function isRegistered($code)
    {
        return null !== self::lookup($code);
    }
    /**
     * The translated title of a registered code.
     *
     * @param mixed $code The code.
     *
     * @return string The title, or '' for an unknown code.
     */
    public static function title($code)
    {
        $found = self::lookup($code);

        return null === $found ? '' : $found[1];
    }
}
