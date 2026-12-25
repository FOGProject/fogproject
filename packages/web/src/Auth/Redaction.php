<?php
/**
 * Decides whether a field's VALUE may be written down.
 *
 * PHP version 7.4+
 *
 * @category Redaction
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Auth;

use FOG\Base\FOGBase;
use FOG\Base\HookManager;
use FOG\Items\Setting;
use FOG\Items\Task;
use FOG\Router\Route;
use FOG\Router\RouteFieldPolicy;

/**
 * Decides whether a field's VALUE may be written down.
 *
 * ADR 0021 Decision 6. The audit trail records what changed, and the HARD
 * constraint on it is that a secret's value must never land in a row. That
 * question -- "is this field a credential?" -- is not an API-emitter concern
 * any more, so it gets an owner of its own here.
 *
 * WHY THIS IS NOT ANOTHER LIST. Two credential leaks landed in one week and
 * both had an opt-in registry that somebody forgot to add to:
 *
 *   - 58483d6: storagenode.pass was never declared, and the storage GROUP
 *     grid embeds the whole master node object, so the node's FTP password
 *     went to anyone holding storagegroup.view. Checking /storagenode/list
 *     said clean.
 *   - #1261/#1262: the SQL fault log -- a mechanism added days earlier
 *     specifically to record failures -- wrote the failed statement's bound
 *     values, passwords included, into a 0755 file.
 *
 * An audit trail is a third mechanism whose whole job is writing down what
 * happened, at greater volume and with a longer retention. So this defaults
 * CLOSED: a field whose name looks like a credential is redacted whether or
 * not anyone remembered to declare it, and the cost of forgetting is a
 * redacted field rather than a leaked one.
 *
 * THREE LAYERS, because one was what failed, plus a fourth list that is not
 * a layer of Route's emit tiers (item 4):
 *
 *   1. CREDENTIAL_PATTERN over the friendly key. Modeled directly on
 *      Route::SENSITIVE_SETTING_PATTERN, which exists so a credential
 *      setting added later is masked by default instead of leaking until
 *      somebody remembers. A field that matches and is NOT a credential goes
 *      on $patternExempt -- an explicit, reviewable act. A plugin's model
 *      declares its exemptions through the 'exempt' bucket of
 *      API_SENSITIVE_FIELDS, so core names no plugin here; read them through
 *      isPatternExempt(), never the property, for the same reason layer 2
 *      gives below.
 *   2. Route's own registry, for credentials the pattern misses. host's
 *      sec_tok and prev_sec_tok are the live examples: "tok" is not "token".
 *      Read through Route::sensitiveFieldMap(), never the properties, or
 *      plugin-declared fields are skipped -- that accessor's own docblock
 *      says so and it is the same mistake as 58483d6.
 *   3. tests/audit-redaction-coverage.test.php, which walks every model and
 *      fails on a key that matches the pattern and is classified nowhere. A
 *      new credential column is caught by CI, not by memory.
 *   4. COPIED_VALUE_SECRETS, for values that may embed a credential and
 *      match neither the pattern nor Route's registry (Printer uri, Snapin
 *      args and runWithArgs, PXEMenuOptions params). It is a copy-site list
 *      only: values() and the edit-conflict entry read it. It is NOT a
 *      Route emit tier, so API reads, filters and exports keep the values.
 *
 * TIER-2 SEMANTICS FOR BOTH TIERS. Route's tier 1 is stripped from lists and
 * kept on a single GET; it holds list-only state such as host.sec_time, not
 * secrets. An audit row has no reason to keep either tier, so anything in
 * either tier is redacted here.
 *
 * @category Redaction
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Redaction extends FOGBase
{
    /**
     * A friendly key matching this is a credential until said otherwise.
     *
     * Substring, not whole word, and that is the point: ADPass, ADPassLegacy
     * and clientSecret are all credentials and none of them is the bare word.
     * The cost of the wide net is the exempt list below, which is four
     * entries and reviewable.
     *
     * KEY is in it because productKey, pub_key and storagenode.key are all
     * secrets. It is also the noisiest term, which is why hotkey and
     * keysequence are exempted rather than the term being dropped.
     *
     * @var string
     */
    const CREDENTIAL_PATTERN = '#(PASS|PWD|SECRET|TOKEN|KEY)#i';
    /**
     * Keys that match the pattern and are not credentials.
     *
     * Per class, not per key name: `hotkey` being harmless on a PXE menu says
     * nothing about a field of that name appearing on some other model later.
     *
     * CORE classes only. A plugin's models are not named here and must not
     * be: this list is checked against the tree, and the bundled plugins are
     * a fetched artifact that a fresh clone or a CI runner does not have, so
     * an entry for one would fail the moment the tree is absent. Plugins
     * declare through the 'exempt' bucket of API_SENSITIVE_FIELDS instead --
     * see Route::sensitiveFieldMap().
     *
     * Every entry is checked against the tree by
     * tests/audit-redaction-coverage.test.php, so an exemption cannot outlive
     * the column it was written for and silently cover a future one.
     *
     * @var array class => [friendly keys]
     */
    public static $patternExempt = [
        // hostInfoLock: a boolean saying the host's info key is locked, not
        // the key itself. host.token IS the key and is in Route's tier 2.
        // tokenlocktime is the unix time that key was issued, not the key.
        'host' => [
            'tokenlock',
            'tokenlocktime',
        ],
        // A session "key" is the operating system's own session identifier --
        // a WTS session number like "2", or a logind id like "110" (design
        // 0008). It is an opaque local handle that the machine hands out and
        // that means nothing off the host: it authenticates nobody, and it is
        // the column the reconcile matches on, so redacting it would make the
        // session list unreadable while protecting nothing.
        'hostusersession' => [
            'sessionkey',
        ],
        // A menu hotkey is a keyboard key, and keysequence is the Konami-code
        // style unlock sequence for a menu entry -- neither is a secret, and
        // the sequence is already rendered into the iPXE menu in clear.
        'pxemenuoptions' => [
            'hotkey',
            'keysequence',
        ],
        // passreset is "reset the password on next boot", a flag; and
        // bypassbitlocker matches only because "bypass" contains "pass".
        // secretsServed is a 0/1 flag: the FOS secrets went out for this
        // boot (#2607). It matches on "secret", like the entries above: it
        // is named for what it counts and holds no secret.
        'task' => [
            'passreset',
            'bypassbitlocker',
            'secretsserved',
        ],
        // A preference's NAME -- 'dt.host.list.dataTable' and the like. It
        // matches only because the field is called "key"; there is no secret
        // in a userPrefs row at all, and redacting it would blank the one
        // column that says which preference a row is.
        'userpref' => [
            'key',
        ],
        // "Collect the BIOS product key at registration" is a 0/1 flag. It
        // matches only because it is named for what it asks the machine for.
        // The key itself is host.productKey, which Route's tier 2 holds.
        'regprofile' => [
            'productkey',
        ],
        // When the previous webhook signing secret stops working after a
        // rotation: a datetime. It matches only because it is named for the
        // secret it limits. The secret itself is in Route's tier 2.
        'webhookendpoint' => [
            'prevsecretexpires',
        ],
    ];
    /**
     * Values that may embed a credential but are ordinary data on read.
     *
     * A printer URI can be ipp://user:pass@host, and a command line can carry
     * a password. They do not match CREDENTIAL_PATTERN, and they are not in
     * Route's tiers because the API, the filters and the export must keep
     * returning them (the export round-trips through import).
     *
     * So they are redacted only where a value is copied into a record that
     * another reader sees: the audit change row and the edit-conflict entry.
     * This is deliberately NOT a Route emit tier. Nothing here changes what
     * the API emits, what a request may filter on, or which columns export.
     *
     * Friendly keys, lowercased, per class (the same keys as $patternExempt).
     *
     * @var array class => [friendly keys]
     */
    const COPIED_VALUE_SECRETS = [
        // The iPXE menu item's parameter text.
        'pxemenuoptions' => ['params'],
        // The snapin command line and the runner's arguments.
        'snapin' => ['args', 'runwithargs'],
        // The device URI.
        'printer' => ['uri'],
    ];
    /**
     * Cached per-class union of both Route tiers.
     *
     * @var array|null
     */
    private static $_map = null;
    /**
     * Cached per-class exemptions, core's and every plugin's.
     *
     * Separate from $_map because the two answer opposite questions and
     * isSensitive() has to be able to let the registry beat the exemption.
     *
     * @var array|null
     */
    private static $_exemptMap = null;
    /**
     * How many API_SENSITIVE_FIELDS listeners $_map was built with.
     *
     * A map built before HookManager::load() holds no plugin field, so a
     * different count means a rebuild. See RouteFieldPolicy::$_sensitiveMapListeners.
     *
     * @var int|null
     */
    private static $_mapListeners = null;
    /**
     * Normalizes a class name to the key Route's registries use.
     *
     * Callers arrive with 'Host', 'FOG\Host' and 'host' depending on whether
     * they had an object, a class string or a route parameter.
     *
     * @param mixed $class object or class name
     *
     * @return string
     */
    private static function _key($class)
    {
        return strtolower(trim(self::shortName($class)));
    }
    /**
     * Builds both per-class maps once: the sensitive union and the exemptions.
     *
     * One method rather than two because both come out of a single
     * sensitiveFieldMap() call, and that call fires a hook event.
     *
     * @return void
     */
    private static function _load()
    {
        $booted = self::$HookManager instanceof HookManager;
        $listeners = $booted
            ? self::$HookManager->listenerCount('API_SENSITIVE_FIELDS')
            : 0;
        if (null !== self::$_map && $listeners === self::$_mapListeners) {
            return;
        }
        // sensitiveFieldMap() fires API_SENSITIVE_FIELDS, and processEvent()
        // reaches Route::getIds('hookevent') -- so it needs a booted FOG with
        // a database. Outside one (CI, the test harness) read the core lists
        // directly.
        //
        // This is the same degradation Route itself performs: it pre-memoizes
        // with the core tiers BEFORE firing the event, so a re-entrant caller
        // also sees core-only. A caller can therefore miss a PLUGIN-declared
        // field, never a core one -- and anything credential-shaped is still
        // caught by CREDENTIAL_PATTERN, which is the whole reason the pattern
        // is the first layer.
        //
        // The exemptions degrade the safe way round for the same reason: a
        // plugin exemption that is missed leaves a field redacted that did
        // not need to be, which costs an audit row a value it could have
        // kept. The opposite mistake would hand out a secret.
        //
        // Not a try/catch around a maybe-API: the condition is a fact about
        // whether FOG is booted, tested directly.
        $map = $booted
            ? Route::sensitiveFieldMap()
            : [
                'fields' => Route::$sensitiveFields,
                'always' => Route::$sensitiveAlwaysFields,
                'exempt' => self::$patternExempt
            ];
        $merged = [];
        foreach (['fields', 'always'] as $tier) {
            foreach ((array)($map[$tier] ?? []) as $cls => $keys) {
                $cls = self::_key($cls);
                foreach ((array)$keys as $key) {
                    $merged[$cls][strtolower($key)] = true;
                }
            }
        }
        self::$_map = $merged;
        $exempt = [];
        foreach ((array)($map['exempt'] ?? []) as $cls => $keys) {
            $cls = self::_key($cls);
            foreach ((array)$keys as $key) {
                $exempt[$cls][strtolower($key)] = true;
            }
        }
        self::$_exemptMap = $exempt;
        // Last, so a build that failed runs again.
        self::$_mapListeners = $listeners;
    }
    /**
     * The declared-sensitive keys for a class, both tiers unioned.
     *
     * @param mixed $class object or class name
     *
     * @return array lowercased friendly keys
     */
    public static function declaredFor($class)
    {
        self::_load();

        return array_keys(self::$_map[self::_key($class)] ?? []);
    }
    /**
     * Is this field exempted from the pattern for this class?
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     *
     * @return bool
     */
    public static function isPatternExempt($class, $field)
    {
        self::_load();
        $exempt = self::$_exemptMap[self::_key($class)] ?? [];

        return isset($exempt[strtolower((string)$field)]);
    }
    /**
     * Must this field's value be withheld?
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     *
     * @return bool
     */
    public static function isSensitive($class, $field)
    {
        $field = strtolower(trim((string)$field));
        if ('' === $field) {
            return false;
        }
        // The registry wins outright. A declared credential is a credential
        // even if somebody also, wrongly, exempted it.
        if (in_array($field, self::declaredFor($class), true)) {
            return true;
        }
        if (in_array(
            $field,
            self::COPIED_VALUE_SECRETS[self::_key($class)] ?? [],
            true
        )) {
            return true;
        }
        if (self::isPatternExempt($class, $field)) {
            return false;
        }

        return 1 === preg_match(self::CREDENTIAL_PATTERN, $field);
    }
    /**
     * The pair of values an auditChange row may record for this field.
     *
     * Redacted means no value in either column and `redacted = 1`. Not a
     * masked string, not a length, not a hash: the fact worth keeping is
     * "this column changed", and anything derived from the value is a
     * disclosure with extra steps.
     *
     * The nulls returned here reach the database as '' rather than NULL --
     * FOGController::save() writes emptyValueFor() for an empty optional
     * field, which is '' on a text column (GH-1245). So `redacted` is the
     * authoritative signal and the value columns are not; the two cannot
     * disagree, because this method decides all three at once.
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     * @param mixed  $old   value before
     * @param mixed  $new   value after
     *
     * @return array ['old' => mixed, 'new' => mixed, 'redacted' => int]
     */
    public static function values($class, $field, $old, $new)
    {
        // A Setting row is a key/value pair: the field is always 'value', so
        // the field name says nothing. Whether the value is a secret depends
        // on the row's key, which Route::isSensitiveSetting() classifies from
        // static arrays only (no autoload re-entry).
        if (self::isSensitive($class, $field)
            || self::_isSensitiveSettingValue($class, $field)
            || self::_isScopedField($class, $field)
            || self::_isOwnerOfEdition($class, $field)
        ) {
            return ['old' => null, 'new' => null, 'redacted' => 1];
        }

        return ['old' => $old, 'new' => $new, 'redacted' => 0];
    }
    /**
     * Whether this field has the ID of a row that a reader may not see.
     *
     * An API reply hides such an ID from a user without that row in scope
     * (RouteFieldPolicy::SCOPED_FIELDS, #3571). An audit row has many readers
     * and none of them asks that, so the ID is not written.
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     *
     * @return bool
     */
    private static function _isScopedField($class, $field)
    {
        return in_array(
            strtolower(trim((string)$field)),
            array_map('strtolower', RouteFieldPolicy::SCOPED_FIELDS[self::_key($class)] ?? []),
            true
        );
    }
    /**
     * Whether this is the image of a task that deploys an edition (#3571).
     *
     * That column names the image that holds the WIM file, which a reader of
     * the audit log may not see. It counts too when this change ends it: the
     * old value is that image then.
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     *
     * @return bool
     */
    private static function _isOwnerOfEdition($class, $field)
    {
        return $class instanceof Task
            && 'imageid' === strtolower(trim((string)$field))
            && $class->isOrWasEdition();
    }
    /**
     * Whether this is the value field of a sensitive Setting row.
     *
     * @param mixed  $class object or class name
     * @param string $field friendly key
     *
     * @return bool
     */
    private static function _isSensitiveSettingValue($class, $field)
    {
        if (!$class instanceof Setting
            || 'value' !== strtolower(trim((string)$field))
        ) {
            return false;
        }

        return Route::isSensitiveSetting((string)$class->get('name'));
    }
    /**
     * Drops the memoized map. For tests that mutate the registries.
     *
     * @return void
     */
    public static function resetCache()
    {
        self::$_map = null;
    }
}
