<?php
/**
 * Which fields a class exposes, accepts on write and hides: the per-class field policy the read and write paths share.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Auth\Redaction;
use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;
use FOG\Db\SchemaReconciler;
use FOG\Util\WimEdition;

/**
 * Which fields a class exposes, accepts on write and hides: the per-class field policy the read and write paths share.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteFieldPolicy extends FOGBase
{
    /**
     * Fields with the ID of another row of the same class, which a reply
     * holds only for a user with that row in scope (#3571). A request may not
     * filter, search or sort on one: the rows it finds would tell the ID.
     */
    const SCOPED_FIELDS = ['image' => ['wimSourceID']];

    /** Fields used by Core that are absent from API schemas and grid columns. */
    const INTERNAL_FIELDS = ['snapinjob' => ['taskID' => 'sjTaskID']];
    /**
     * Fields that a request sees with another value than the column holds, and
     * the SQL of that value. shownValue() is the same rule for one object.
     *
     * The task of an edition stores the image that holds the WIM file, and
     * shows the edition (#3571). A filter, a search and a sort use this SQL
     * too: the rows they find on the column would tell the stored image.
     */
    const SHOWN_SQL = ['task' => ['imageID' => WimEdition::SHOWN_IMAGE_SQL]];
    /**
     * Memoized union of the core tiers (Route::$sensitiveFields and the
     * tiers beside it) and what plugins declare through
     * API_SENSITIVE_FIELDS. Null until first built.
     *
     * @var array|null
     */
    private static $_sensitiveMap = null;
    /**
     * How many API_SENSITIVE_FIELDS listeners $_sensitiveMap was built with.
     *
     * The map is first built at boot, inside getActivePlugins(), before
     * HookManager::load() registers any plugin hook. Kept forever, that
     * first map held the core tiers only, and the API emitted every
     * plugin-declared secret. A different count means a rebuild.
     *
     * @var int|null
     */
    private static $_sensitiveMapListeners = null;
    /**
     * Memoized union of Route::$serverOwnedFields and what plugins declare
     * through API_SERVER_OWNED_FIELDS. Null until first built.
     *
     * @var array|null
     */
    private static $_serverOwnedMap = null;
    /**
     * How many API_SERVER_OWNED_FIELDS listeners $_serverOwnedMap was built
     * with. See $_sensitiveMapListeners.
     *
     * @var int|null
     */
    private static $_serverOwnedMapListeners = null;
    /**
     * The value of a field that a request sees (SHOWN_SQL).
     *
     * An edit compares a sent value with this one, so a reply that is sent
     * back changes nothing.
     *
     * @param string $classname The lowercased class name.
     * @param object $entity    The loaded object.
     * @param string $key       The friendly field name.
     *
     * @return mixed
     */
    public static function shownValue($classname, $entity, $key)
    {
        return 'task' === $classname && 'imageID' === $key
            ? WimEdition::shownImageID($entity)
            : $entity->get($key);
    }
    /**
     * The class definition for a read that a request asked for: with the SQL
     * of SHOWN_SQL, which RouteQuery then uses in place of the column.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     *
     * @return array
     */
    public static function withShownSql($classname, array $classVars): array
    {
        return isset(self::SHOWN_SQL[$classname])
            ? $classVars + ['shownSql' => self::SHOWN_SQL[$classname]]
            : $classVars;
    }
    /**
     * Gives each list column of a SHOWN_SQL field its SQL, as 'shown'.
     *
     * FOGManagerController then selects, searches and sorts that SQL in place
     * of the column. Keyed on 'db', so a column that a formatter or a plugin
     * builds from the same stored field is covered too.
     *
     * @param array $columns   The list columns.
     * @param array $classVars What withShownSql() answered.
     *
     * @return array the columns
     */
    public static function _showColumns($columns, array $classVars)
    {
        foreach ($classVars['shownSql'] ?? [] as $key => $sql) {
            foreach ($columns as $ci => $col) {
                if ($classVars['databaseFields'][$key] === ($col['db'] ?? '')) {
                    $columns[$ci]['shown'] = $sql;
                }
            }
        }
        return $columns;
    }
    /**
     * The keys of the sensitive settings, read from the table.
     *
     * isSensitiveSetting() is the one rule; this only lists the rows it
     * names.
     *
     * @param array $classVars The setting class's reflected variables.
     *
     * @return array the keys
     */
    private static function _sensitiveSettingKeys($classVars)
    {
        // One read per request: the search mark and the filter exclusion
        // both ask, and the table does not change between the two.
        static $memo = [];
        $memoKey = (string)$classVars['databaseTable'];
        if (isset($memo[$memoKey])) {
            return $memo[$memoKey];
        }
        $keyColumn = (string)$classVars['databaseFields']['name'];
        $rows = self::$DB->query(
            'SELECT `' . $keyColumn . '` FROM `' . $classVars['databaseTable'] . '`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        $keys = [];
        foreach ((array)$rows as $row) {
            $key = (string)((array)$row)[$keyColumn];
            if (self::isSensitiveSetting($key)) {
                $keys[] = $key;
            }
        }
        return $memo[$memoKey] = $keys;
    }
    /**
     * Marks the setting value column so a search cannot match a masked value.
     *
     * The grid column gets 'searchHide': the key column and the sensitive
     * keys. FOGManagerController searches that column as
     * CASE WHEN key IN (the keys) THEN NULL ELSE value END, so a sensitive
     * row can match a search on its key, description or category, and never
     * on its value. This is in the SQL, so rows, recordsFiltered and /count
     * agree. The DataTables column search, the global search and SearchBuilder
     * all go through that one expression.
     *
     * @param array $columns   The grid columns.
     * @param array $classVars The setting class's reflected variables.
     *
     * @return array the columns
     */
    public static function _hideSensitiveValueSearch($columns, $classVars)
    {
        $keys = self::_sensitiveSettingKeys($classVars);
        if (count($keys) < 1) {
            return $columns;
        }
        foreach ($columns as $ci => $col) {
            if ('value' === ($col['dt'] ?? '')) {
                $columns[$ci]['searchHide'] = [
                    'keyColumn' => (string)$classVars['databaseFields']['name'],
                    'keys' => $keys
                ];
            }
        }
        return $columns;
    }
    /**
     * `key` NOT IN (the sensitive settings), values bound.
     *
     * For an explicit filter on value (equality, a list, like, an operator),
     * where a match can only be a match on the value. A guess about a
     * sensitive setting's value must not change a count, a list or a
     * recordsFiltered. A search box is not this: it may match the key, and
     * is handled by _hideSensitiveValueSearch().
     *
     * Added only when the filter has a value key, so a plain listing still
     * returns every setting with its value masked.
     *
     * @param array $classVars  The setting class's reflected variables.
     * @param mixed $whereItems The normalized filter.
     * @param array $bindings   The bindings; the keys are added.
     *
     * @return string the clause, or '' when it is not needed
     */
    public static function _sensitiveSettingExclusion(
        $classVars,
        $whereItems,
        &$bindings
    ) {
        if (!is_array($whereItems) || !array_key_exists('value', $whereItems)) {
            return '';
        }
        $keyColumn = (string)$classVars['databaseFields']['name'];
        $local = $bindings;
        $marks = [];
        foreach (self::_sensitiveSettingKeys($classVars) as $key) {
            $marks[] = FOGManagerController::bind($local, $key, \PDO::PARAM_STR);
        }
        if (count($marks) < 1) {
            return '';
        }
        $bindings = $local;
        return sprintf(
            '`%s`.`%s` NOT IN (%s)',
            $classVars['databaseTable'],
            $keyColumn,
            implode(',', $marks)
        );
    }
    /**
     * Fields whose value is hidden for some rows, so a request may not sort
     * by them. A sensitive setting's value is removed from the response
     * (maskSensitiveSetting()), and its row position would give it away.
     *
     * @param string $class The class being listed.
     *
     * @return array friendly field names
     */
    public static function _hiddenValueFields($class)
    {
        return 'setting' === strtolower((string)$class) ? ['value'] : [];
    }
    /**
     * Fields a REQUEST may never filter or search on.
     *
     * The same list the emitter strips, read from the same place, because
     * two lists that must agree are two lists that will not. Plugin secrets
     * declared through API_SENSITIVE_FIELDS are included by construction --
     * sensitiveFieldMap() fires that event -- so a plugin gets this
     * protection without knowing the rule exists. SCOPED_FIELDS are in it
     * too. The emitter keeps those, or makes them null.
     *
     * Both tiers, deliberately. 'always' is never returned at all; 'fields'
     * is returned on a direct single-entity GET and stripped everywhere
     * else. Filtering is neither: it is a question asked of every row at
     * once, which is exactly the shape a single-GET exemption is not meant
     * to cover.
     *
     * NOT the place for globalSettings values. A setting's value is
     * ordinary configuration for all but a handful of keys, so it is
     * filtered per ROW against isSensitiveSetting() rather than blocked
     * per FIELD -- blocking the field would take "which setting holds
     * bzImage" away to protect four passwords.
     *
     * @param string $class The entity being filtered.
     *
     * @return array friendly field names
     */
    public static function unfilterableFields($class)
    {
        $map = self::sensitiveFieldMap();
        $classname = strtolower(trim((string)$class));
        return array_values(
            array_unique(
                array_merge(
                    (array)($map['always'][$classname] ?? []),
                    (array)($map['fields'][$classname] ?? []),
                    self::SCOPED_FIELDS[$classname] ?? []
                )
            )
        );
    }
    /**
     * Refuses a request that filters on a field the emitter would strip.
     *
     * Rejected rather than silently ignored. Dropping the key would answer
     * with the UNFILTERED set, which is a worse surprise than an error --
     * a caller asking for one host would get all of them. The field names
     * are in the OpenAPI document, which any signed-in caller may read, so
     * naming them here tells the caller nothing new.
     *
     * @param array  $whereItems The request-supplied filter.
     * @param string $class      The entity being filtered.
     *
     * @return void
     */
    public static function _assertNoSensitiveFilter($whereItems, $class)
    {
        $blocked = array_intersect(
            array_keys((array)$whereItems),
            self::unfilterableFields($class)
        );
        if (count($blocked) < 1) {
            return;
        }
        throw new RouteProblem(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => sprintf(
                        _('Cannot filter %s on: %s'),
                        strtolower($class),
                        implode(', ', $blocked)
                    )
                ]
            )
        );
    }
    /**
     * Removes sensitive columns from a list payload on its way out of the API.
     *
     * Stripping used to happen only inside listem()'s ?expand branch, so a
     * PLAIN list -- overwhelmingly the common call -- returned the raw grid row
     * untouched and handed ldap.bindPwd (and host.productKey wherever one is
     * set) to any API caller. Whether a row was decorated with ?expand has
     * nothing to do with whether it may carry a secret, so the guard has to be
     * unconditional or it is not a guard.
     *
     * It belongs HERE, in the single emitter every API route returns through,
     * and deliberately not in listem(). listem() is shared with the web tier:
     * the LDAP login path calls Route::listem('ldap') and needs bindPwd to
     * bind at all, and the Product Keys report calls Route::listem('host') and
     * needs productKey to have anything to report. Both read the result with
     * getData() and never reach printer(), so stripping at the emitter closes
     * the API surface without breaking the internal callers that legitimately
     * want the value. Stripping inside listem() would have broken LDAP
     * authentication outright.
     *
     * Only list-shaped payloads are touched -- those carrying both the '_lang'
     * classname stamp and a 'data' array. A single-entity GET is a flat object
     * with neither, so it loses only the $sensitiveAlwaysFields tier. Every
     * secret is in that tier, so a single GET carries none of them.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed $data The payload about to be encoded.
     * @param string|null $emitClass The class of a payload with no '_lang'
     *                               stamp. Null: the class the scope's own
     *                               read recorded.
     *
     * @return mixed
     */
    public static function stripSensitivePayload(ReadScope $scope, $data, $emitClass = null)
    {
        if (!is_array($data)) {
            return $data;
        }
        // is_scalar, because '_lang' is not always the classname stamp this
        // was written for. unisearch() builds it as an ARRAY -- a heading per
        // entity plus 'AllResults' -- so the cast produced the literal string
        // "Array", a PHP "Array to string conversion" warning on every
        // universal search, and a classname of "array" that matches nothing
        // in the sensitive map. Stripping therefore did nothing at all on
        // that path while appearing to run.
        //
        // Falling through to the scope's emit class is right for it: a multi-entity
        // payload has no single classname, and guessing one would strip the
        // wrong entity's fields. What keeps that safe is upstream -- the
        // unisearch query selects exactly two columns and each row is rebuilt
        // as ['id' => ..., 'name' => ...], so no secret can reach here. If
        // that ever selects more, this needs a per-entity pass, not a cast.
        $classname = isset($data['_lang']) && is_scalar($data['_lang'])
            ? strtolower((string)$data['_lang'])
            : ($emitClass ?? $scope->emitClass());
        if ('' === $classname) {
            return $data;
        }
        if (isset($data['data']) && is_array($data['data'])) {
            // List payload: both tiers, every row, and every entity nested
            // inside a row.
            foreach ($data['data'] as $i => $row) {
                $data['data'][$i] = self::stripEntity($scope, $classname, $row, false);
            }
            return $data;
        }
        // Single-entity payload: tier 2 at the top level. Its nested
        // entities lose both tiers -- see stripEntity().
        return self::stripEntity($scope, $classname, $data, true);
    }
    /**
     * Strips one serialized entity, then everything nested inside it.
     *
     * The nesting comes from ReadScope::nestedClasses(), which embed() and
     * expandRelations() fill in as they build the payload, so this knows what
     * class each nested object is without a hand-kept table to fall out of
     * date. Both the one-object and the many-objects shapes are handled: an
     * expanded to-many relation is a list of entities under a single key.
     *
     * $alwaysOnly is TRUE only for the payload's top-level object on a direct
     * single-entity GET, and never propagates into the nesting. Tier 1 is
     * list-only state, not secrets, so it survives on the record a caller
     * asked for -- but a host nested inside a task is not that request, and
     * GET /task/{id} was handing out the host's client token and the storage
     * node's FTP password because nothing walked into it.
     *
     * Depth is capped rather than tracked by identity. The recursion follows
     * the DATA, which is finite and already built, so it terminates on its
     * own; the cap is there so a future embed that does contain a cycle
     * degrades into an unstripped inner object rather than an exhausted
     * stack, and it sits well above the three levels anything reaches today
     * (task -> host -> inventory).
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname  The class this data is.
     * @param mixed  $data       The serialized entity.
     * @param bool   $alwaysOnly Tier 2 only, for the top-level single GET.
     * @param int    $depth      Recursion guard.
     *
     * @return mixed
     */
    protected static function stripEntity(
        ReadScope $scope,
        $classname,
        $data,
        $alwaysOnly = false,
        $depth = 0
    ) {
        return self::_walkNested(
            $scope,
            $classname,
            $data,
            static function ($class, $entity, $top) use ($alwaysOnly) {
                // Tier 2 only for the top-level object, never nested.
                return self::stripSensitive($class, $entity, $top && $alwaysOnly);
            },
            $depth
        );
    }
    /**
     * Applies one per-entity step to an entity and to the entities nested in
     * it, as ReadScope::nestedClasses() records them.
     *
     * The one walk behind stripEntity() and _v1Entity(): the registry lookup,
     * the list test and the depth cap live here only.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string   $classname The class this data is.
     * @param mixed    $data      The serialized entity.
     * @param callable $each      (class, entity, isTop) => the entity.
     * @param int      $depth     Recursion guard.
     *
     * @return mixed
     */
    public static function _walkNested(ReadScope $scope, $classname, $data, $each, $depth = 0)
    {
        if (!is_array($data) || $depth > Route::STRIP_MAX_DEPTH) {
            return $data;
        }
        $data = $each($classname, $data, 0 === $depth);
        $nested = (array)($scope->nestedClasses()[strtolower((string)$classname)]
            ?? $scope->nestedClasses()[$classname]
            ?? []);
        foreach ($nested as $key => $child) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                continue;
            }
            $value = $data[$key];
            // A to-many relation is a list of entities; a to-one is the
            // entity itself. An entity is an associative array, so a list
            // is the case where the keys are 0..n-1.
            $isList = $value === []
                || array_keys($value) === range(0, count($value) - 1);
            if ($isList) {
                foreach ($value as $j => $item) {
                    $value[$j] = self::_walkNested(
                        $scope,
                        $child,
                        $item,
                        $each,
                        $depth + 1
                    );
                }
                $data[$key] = $value;
                continue;
            }
            $data[$key] = self::_walkNested($scope, $child, $value, $each, $depth + 1);
        }
        return $data;
    }
    /**
     * Both secret-field tiers, with what plugins declare folded in.
     *
     * A plugin's own table can hold a credential just as core's can -- an
     * API token, a webhook URL, a bind password -- and before this hook the
     * only way to keep one out of REST output was to hand-write it into the
     * core arrays above, which is exactly what the LDAP plugin's bindPwd
     * needed and no third-party plugin could ever do. Listeners append to
     * either tier by class name, e.g.
     *
     *   $arguments['always']['ldap'][] = 'bindPwd';
     *
     * A third bucket, 'exempt', carries the opposite declaration: a friendly
     * key that matches Redaction::CREDENTIAL_PATTERN and is NOT a credential.
     * Without it a plugin could only ever say "this is a secret", so a name
     * like windowskeyassociation's 'windowskeyID' -- a row ID, not a product
     * key -- had nowhere to be classified. Core's own answers live in
     * Redaction::$patternExempt and seed this bucket; a plugin appends to it
     * the same way:
     *
     *   $arguments['exempt']['windowskeyassociation'][] = 'windowskeyID';
     *
     * It rides this event rather than one of its own because it is read by
     * the same call, and because a second event would fire every listener
     * twice for one question.
     *
     * Memoized per request: the tiers are read on every serialized object,
     * so firing the event each time would put a hook pass in the middle of
     * every list payload's inner loop.
     *
     * @return array ['fields' => tier-1, 'always' => tier-2, 'exempt' => map]
     */
    public static function sensitiveFieldMap()
    {
        $listeners = self::$HookManager->listenerCount('API_SENSITIVE_FIELDS');
        if (null !== self::$_sensitiveMap
            && $listeners === self::$_sensitiveMapListeners
        ) {
            return self::$_sensitiveMap;
        }
        self::$_sensitiveMapListeners = $listeners;
        $fields = Route::$sensitiveFields;
        $always = Route::$sensitiveAlwaysFields;
        $exempt = Redaction::$patternExempt;
        // Memoized with the CORE tiers BEFORE the event fires, and again with
        // the plugin-augmented ones after. The pre-set is what makes this
        // re-entrant, and it has to be: HookManager::processEvent() populates
        // its $knownEvents list by calling Route::getIds('hookevent'), so
        // firing ANY event can re-enter Route -- and any Route path that
        // consults this map then arrives here with $_sensitiveMap still null
        // and fires the event again, forever. That is not hypothetical; it is
        // an OOM in ~40 frames, and today only the accident that ids() never
        // asked for the map keeps the cycle finite:
        //
        //   sensitiveFieldMap -> processEvent -> getIds -> ids
        //     -> unfilterableFields -> sensitiveFieldMap -> ...
        //
        // A re-entrant caller sees the core tiers, never a smaller set, so it
        // can only ever miss a PLUGIN-declared field for the duration of that
        // one nested call -- and the only re-entrant caller is the hookevent
        // name lookup, whose class declares no secrets at all. Losing a
        // plugin field for that is the safe side of the trade; the unsafe
        // side is the process dying.
        //
        // Same shape, same fix, in serverOwnedFields() below.
        self::$_sensitiveMap = [
            'fields' => (array)$fields,
            'always' => (array)$always,
            'exempt' => (array)$exempt
        ];
        try {
            self::$HookManager->processEvent(
                'API_SENSITIVE_FIELDS',
                [
                    'fields' => &$fields,
                    'always' => &$always,
                    'exempt' => &$exempt
                ]
            );
        } catch (\Throwable $e) {
            // A transaction can run again (#3799). The core tiers must not
            // stay as the answer, or a plugin's secret would be shown.
            self::$_sensitiveMap = null;
            throw $e;
        }
        return self::$_sensitiveMap = [
            'fields' => (array)$fields,
            'always' => (array)$always,
            'exempt' => (array)$exempt
        ];
    }
    /**
     * The fields of a class that only the server may write.
     *
     * @param string $class The class name (any case).
     *
     * @return array friendly keys
     */
    public static function serverOwnedFields($class)
    {
        $listeners = self::$HookManager->listenerCount('API_SERVER_OWNED_FIELDS');
        if (null === self::$_serverOwnedMap
            || $listeners !== self::$_serverOwnedMapListeners
        ) {
            self::$_serverOwnedMapListeners = $listeners;
            $fields = Route::$serverOwnedFields;
            // Pre-set before the event, then again after -- see the long note
            // in sensitiveFieldMap(). Not currently reachable re-entrantly
            // (no path from processEvent() consults this map), but it is the
            // same construction one call site away from the same OOM.
            self::$_serverOwnedMap = (array)$fields;
            try {
                self::$HookManager->processEvent(
                    'API_SERVER_OWNED_FIELDS',
                    ['fields' => &$fields]
                );
            } catch (\Throwable $e) {
                // As in sensitiveFieldMap().
                self::$_serverOwnedMap = null;
                throw $e;
            }
            self::$_serverOwnedMap = (array)$fields;
        }
        $classname = strtolower((string)$class);
        return isset(self::$_serverOwnedMap[$classname])
            ? (array)self::$_serverOwnedMap[$classname]
            : [];
    }
    /**
     * The nullable references a create must still name, by class. A 0 or a
     * null says "none" on purpose; a missing or an empty value is refused.
     *
     * A hardware model rule with no manufacturer matches a machine of any
     * manufacturer (#3584), so a forgotten field must not make one.
     *
     * @var array
     */
    const EXPLICIT_NONE = ['hardwaremodelrule' => ['manufacturerID']];
    /**
     * The body lists of link ids, by class: list field => the class each id
     * names.
     *
     * @var array
     */
    const LIST_REFERENCES = [
        'group' => [
            'hosts' => 'host',
            'modules' => 'module',
            'printers' => 'printer',
            'snapins' => 'snapin',
        ],
        'host' => [
            'groups' => 'group',
            'modules' => 'module',
            'printers' => 'printer',
            'snapins' => 'snapin',
        ],
        'image' => ['hosts' => 'host', 'storagegroups' => 'storagegroup'],
        'printer' => ['hosts' => 'host'],
        'snapin' => ['hosts' => 'host', 'storagegroups' => 'storagegroup'],
    ];
    /**
     * Whether a list in a request body is over the limit. For ids that is the
     * largest page that a list can answer, so a client can send back every id
     * of a page. The writers take a JSON object as a list too.
     *
     * A write replaces the whole list. So an edit of the members of an object
     * counts only the ids that it adds: a group with more hosts than the limit
     * can still get or lose one.
     *
     * @param mixed      $value  The value of the field.
     * @param array|null $stored The ids of the stored list, on such an edit.
     * @param int|null   $max    The limit of a list that holds no ids.
     *
     * @return bool
     */
    public static function isListTooLong($value, ?array $stored = null, $max = null)
    {
        if (!is_array($value) && !is_object($value)) {
            return false;
        }
        $max = $max ?? Route::EXPAND_MAX_ITEMS;
        $value = (array)$value;
        $added = count($value);
        if ($added <= $max || !$stored) {
            return $added > $max;
        }
        $known = array_fill_keys($stored, true);
        foreach ($value as $id) {
            if ((is_int($id) || is_string($id)) && isset($known[$id])) {
                // Once: a repeated id is not free.
                unset($known[$id]);
                $added--;
            }
        }

        return $added > $max;
    }
    /**
     * The refusal of a list that is too long.
     *
     * @param bool     $members Whether only the added ids count.
     * @param int|null $max     The limit of a list that holds no ids. The text
     *                          then says items, and $members is not used.
     *
     * @return string
     */
    public static function listTooLongMessage($members = false, $max = null)
    {
        if (null !== $max) {
            return sprintf(_('This list takes at most %d items.'), $max);
        }

        return sprintf(
            $members ? _('A request can add at most %d ids to this list.') : _('This list takes at most %d ids.'),
            Route::EXPAND_MAX_ITEMS
        );
    }
    /**
     * Refuses a list that is too long. Problem makes the 400 a 422 on a
     * versioned prefix.
     *
     * @param string     $field  The field, by its API name.
     * @param mixed      $value  The value of the field.
     * @param array|null $stored As in isListTooLong().
     * @param int|null   $max    The limit of a list that holds no ids.
     *
     * @throws RouteProblem 400 when it is too long.
     *
     * @return void
     */
    public static function assertListSize($field, $value, ?array $stored = null, $max = null)
    {
        if (self::isListTooLong($value, $stored, $max)) {
            $message = self::listTooLongMessage(null !== $stored, $max);
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                RouteEntityWrite::_fieldProblem($field, 'validation.invalid', $message)
            );
        }
    }
    /**
     * Every body field of a class that answers validation.invalid when it
     * names no object. The API document lists them.
     *
     * Three of them answer request.invalid instead, from a rule of their own
     * with no field list: host.hardwareModelID, host.siteScopeID and
     * pxemenuoptions.winpeID.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return array Field names.
     */
    public static function checkedReferenceFields($classname, $classVars)
    {
        $columns = self::_referenceColumns((string)($classVars['databaseTable'] ?? ''));
        $server = array_merge(
            ['id'],
            (array)($classVars['databaseFieldsToIgnore'] ?? []),
            self::serverOwnedFields($classname),
            // A rule of the class answers these first, with another status.
            [
                'pxemenuoptions' => ['parent'],
                'rolepermission' => ['roleID'],
                'scheduledtask' => ['taskTypeID'],
                'task' => ['typeID'],
            ][$classname] ?? []
        );
        $fields = [];
        foreach ((array)($classVars['databaseFields'] ?? []) as $field => $column) {
            if (isset($columns[$column]) && !in_array($field, $server, true)) {
                $fields[] = $field;
            }
        }
        if ('scheduledtask' === $classname) {
            $fields[] = 'hostID';
        }
        if ('group' === $classname) {
            $fields[] = 'imageID';
        }
        return array_merge($fields, array_keys(self::LIST_REFERENCES[$classname] ?? []));
    }
    /**
     * The fields of a class that are NOT NULL references (#3392).
     *
     * A create that leaves one out writes a 0 that no parent row has, and the
     * foreign key answers 500. So a create requires it. Not in
     * $databaseFieldsRequired: save() and the pages read that list too. A
     * field the server writes is left out, because a client cannot send it.
     * Core tables only: the manifest has no plugin table.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     *
     * @return string[] The field names.
     */
    public static function createReferenceFields($classname, $classVars)
    {
        $table = (string)($classVars['databaseTable'] ?? '');
        $manifest = SchemaReconciler::manifest();
        $columns = (array)($manifest['tables'][$table]['columns'] ?? []);
        $references = self::_referenceColumns($table);
        $server = array_merge(
            ['id'],
            (array)($classVars['databaseFieldsToIgnore'] ?? []),
            self::serverOwnedFields($classname)
        );
        $fields = [];
        foreach ((array)($classVars['databaseFields'] ?? []) as $field => $column) {
            if (isset($references[$column])
                && !in_array($field, $server, true)
                && isset($columns[$column])
                && !V1Shape::nullable($columns[$column])
            ) {
                $fields[] = $field;
            }
        }
        return $fields;
    }
    /**
     * The reference fields a row cannot do without: NOT NULL ones, and the
     * ones the model requires.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return array Field names.
     */
    public static function _requiredReferenceFields($classname, $classVars)
    {
        $columns = self::_referenceColumns((string)$classVars['databaseTable']);
        return array_merge(
            self::createReferenceFields($classname, $classVars),
            array_filter(
                (array)$classVars['databaseFieldsRequired'],
                function ($key) use ($classVars, $columns) {
                    return isset($columns[$classVars['databaseFields'][$key] ?? '']);
                }
            )
        );
    }
    /**
     * The columns of a table that have a declared foreign key.
     *
     * @param string $table The database table.
     *
     * @return array column => true
     */
    public static function _referenceColumns($table)
    {
        $columns = [];
        foreach (SchemaReconciler::constraints() as $key) {
            if (!empty($key['enabled']) && $key['child'] === $table) {
                $columns[$key['column']] = true;
            }
        }
        return $columns;
    }
    /**
     * Refuses a write to a server-maintained field.
     *
     * Answers 400 rather than dropping the field, so a caller that meant
     * to set it learns that it did not happen -- silently ignoring a
     * requested write is how a client ends up believing state it never
     * achieved.
     *
     * But it refuses only an actual CHANGE. Reading an object and PUTting
     * the whole thing back is ordinary REST, a single-entity GET returns
     * these fields, and a body that carries a value identical to the
     * stored one is asking for nothing. Rejecting that would break every
     * round-tripping client to close a hole none of them are in.
     *
     * @param object $class The loaded object, or null on create.
     * @param string $key   The friendly key being written.
     * @param mixed  $value The value the body supplied.
     * @param array  $classVars The class's reflected variables (edit only).
     *
     * @return void
     */
    public static function _refuseServerOwned($class, $key, $value, $classVars = null)
    {
        if (null !== $class) {
            $stored = $class->get($key);
            // v1: a datetime is judged by instant. The body value was
            // converted to the storage form; the stored value is shaped the
            // way a GET showed it, so a GET then PUT round trip is unchanged
            // even for a value written in the prior zone before the epoch.
            if (Problem::$strict && null !== $classVars) {
                $definition = self::columnType(
                    (string)($classVars['databaseTable'] ?? ''),
                    (string)($classVars['databaseFields'][$key] ?? '')
                );
                $kind = V1Shape::kind($definition);
                if (V1Shape::DATETIME === $kind || V1Shape::TIMESTAMP === $kind) {
                    if (null === $value
                        || V1Shape::sameInstant(
                            $value,
                            $stored,
                            $definition,
                            RoutePrefixShim::_v1Context()
                        )
                    ) {
                        return;
                    }
                    $message = sprintf(
                        _('%s is maintained by the server and cannot be set'),
                        $key
                    );
                    throw RouteProblem::message(
                        $message,
                        HTTPResponseCodes::HTTP_BAD_REQUEST,
                        RouteEntityWrite::_fieldProblem((string)$key, 'validation.invalid', $message)
                    );
                }
            }
            // Scalars only: a non-scalar can never equal a column value,
            // and casting an array to string is a fatal.
            if (is_scalar($value) || null === $value) {
                if ((string)$value === (string)$stored) {
                    return;
                }
            }
        } elseif (null === $value
            || (is_scalar($value) && '' === trim((string)$value))
        ) {
            // On create there is nothing to compare against, so the test
            // is "did you ask for a value". An empty one is what the
            // server was going to store anyway.
            return;
        }
        $message = sprintf(
            _('%s is maintained by the server and cannot be set'),
            $key
        );
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            RouteEntityWrite::_fieldProblem((string)$key, 'validation.invalid', $message)
        );
    }
    /**
     * Removes decrypted secrets from a related/list object so they are only
     * ever exposed on a direct single-entity GET.
     *
     * The value of a scoped field becomes null when the user may not see the
     * row that it names. Every API reply with whole rows comes through here:
     * stripEntity() for v1 and the unversioned API, and V2Entity::rows().
     * RouteRead::ids() and a page grid that reads the columns itself do not,
     * so they refuse or skip unfilterableFields().
     *
     * @param string $classname The class the data belongs to.
     * @param mixed  $data      The serialized object (assoc array).
     *
     * @return mixed
     */
    public static function stripSensitive($classname, $data, $alwaysOnly = false)
    {
        if (!is_array($data)) {
            return $data;
        }
        $map = self::sensitiveFieldMap();
        $fields = (array)($map['always'][$classname] ?? []);
        if (!$alwaysOnly) {
            $fields = array_merge(
                $fields,
                (array)($map['fields'][$classname] ?? [])
            );
        }
        foreach ($fields as $field) {
            unset($data[$field]);
        }
        foreach (self::SCOPED_FIELDS[$classname] ?? [] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $id = (int)$data[$field];
            $data[$field] = $id > 0 && Authorization::objectInScope($classname, $id) ? $id : null;
        }
        if ('setting' === $classname) {
            $data = self::maskSensitiveSetting($data);
        }
        return $data;
    }
    /**
     * Blanks the value of a globalSettings row that holds a credential.
     *
     * Unlike every other class the sensitive part of a setting is not a
     * column but the value of a particular key, so this keys off the row's
     * name. The name/description/category stay, so the setting is still
     * visible -- only its value goes.
     *
     * @param mixed $data A serialized setting row.
     *
     * @return mixed
     */
    public static function maskSensitiveSetting($data)
    {
        if (!is_array($data) || !isset($data['name'])) {
            return $data;
        }
        if (self::isSensitiveSetting((string)$data['name'])) {
            unset($data['value']);
        }
        return $data;
    }
    /**
     * Whether a globalSettings key holds a credential.
     *
     * @param string $key The settingKey to test.
     *
     * @return bool
     */
    public static function isSensitiveSetting($key)
    {
        if (in_array($key, Route::$sensitiveSettingsExempt, true)) {
            return false;
        }
        // Case-insensitive, like the pattern below.
        if (in_array(
            strtoupper($key),
            array_map('strtoupper', Route::$sensitiveSettings),
            true
        )) {
            return true;
        }
        if (1 === preg_match(Route::SENSITIVE_SETTING_PATTERN, $key)) {
            return true;
        }
        // The settings cache's own rule (pass, minus valid/min; privkey,
        // private_key, apikey, etag_key). Union, fail closed: a key either
        // rule calls a credential is one here.
        return self::_isSensitiveSettingKey($key);
    }
}
