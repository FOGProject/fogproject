<?php
/**
 * The unversioned-prefix shim: the logical path and the webroot, and the v1 shaping that sets the two prefixes apart.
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

use FOG\Base\FOGBase;
use FOG\Base\StorageEpoch;

/**
 * The unversioned-prefix shim: the logical path and the webroot, and the v1 shaping that sets the two prefixes apart.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RoutePrefixShim extends FOGBase
{
    /**
     * The version a request path carries and the path without the version.
     *
     * Only <webroot>api/v1 itself, or <webroot>api/v1/..., is versioned.
     * /fog/api/v1x/... and /fog/api/v10/... are not: they are ordinary
     * unversioned paths that no route owns.
     *
     * @param string $path        The request path, with the webroot, no query.
     * @param string $webrootbase The webroot in '/x/' form.
     *
     * @return array [int version, string logical path]. The logical path is
     *               the webroot plus the remainder after api/v1/, or $path
     *               unchanged for an unversioned request.
     */
    public static function _logicalPath($path, $webrootbase)
    {
        $path = (string)$path;
        $prefix = $webrootbase . Route::API_V1_SEGMENT;
        if ($path !== $prefix && 0 !== strpos($path, $prefix . '/')) {
            return [0, $path];
        }
        // One slash only: /api/v1//x is /<webroot>/x, which no route owns,
        // exactly as the unversioned //x does not match either.
        $rest = (string)substr($path, strlen($prefix));
        if (0 === strpos($rest, '/')) {
            $rest = substr($rest, 1);
        }

        return [1, $webrootbase . $rest];
    }
    /**
     * The configured webroot, normalized with a leading and trailing slash.
     *
     * Exposed so OpenAPI can build servers[].url from the same value the
     * router anchors its paths to, rather than reconstructing it from the
     * setting and risking the two disagreeing (GH-529).
     *
     * @return string
     */
    public static function webrootbase()
    {
        return Route::$_webrootbase;
    }
    /**
     * Reads ?fields= for the emitter, once the keys are known to be valid.
     *
     * Records the trim for printer() to apply after the secret strip. The
     * trim is only ever armed for the dispatched list or single GET; see
     * ReadScope::queryRoute().
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class being read.
     * @param string $kind  'list' or 'single'.
     *
     * @return void
     */
    public static function _armFields(ReadScope $scope, $class, $kind)
    {
        $scope->emitFields = null;
        $raw = RouteRequest::queryParam('fields');
        if (null === $raw || '' === trim($raw)) {
            return;
        }
        $items = RouteQuery::_checkedKeyList($raw, $class, false);
        if (count($items) < 1) {
            return;
        }
        if (count($items) > Route::FIELDS_MAX_KEYS) {
            $message = sprintf(_('fields takes at most %d names'), Route::FIELDS_MAX_KEYS);
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                RouteEntityWrite::_fieldProblem('fields', 'validation.invalid', $message)
            );
        }
        $scope->emitFields = [
            'kind' => $kind,
            'class' => strtolower((string)$class),
            'keys' => array_column($items, 'key')
        ];
    }
    /**
     * Arms the /api/v1 data-layer shaping for the emitter (ADR 0050
     * section 9). A request that is not on the v1 prefix arms nothing, so
     * every unversioned body is untouched.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $kind      'list', 'single', or one of the value-only
     *                          kinds: 'names', 'ids', 'unisearch',
     *                          'savedfilters' (scorecard row 13).
     * @param string $classname The class being read.
     * @param array  $columns   A list's output key => database column. For
     *                          'ids' the selected column under 'value'; for
     *                          'unisearch' bucket => class; for
     *                          'savedfilters' key => column.
     * @param string $table     A list's table.
     *
     * @return void
     */
    public static function _armV1(ReadScope $scope, $kind, $classname, array $columns = [], $table = '')
    {
        $scope->v1Arm = null;
        if (!Problem::$strict) {
            return;
        }
        $scope->v1Arm = [
            'kind' => $kind,
            'class' => strtolower((string)$classname),
            'table' => (string)$table,
            'columns' => $columns
        ];
    }
    /**
     * The output key => database column map of a list's grid columns.
     *
     * A column with no `db` (a computed one) has no stored type and is left
     * out, so its value is never reshaped.
     *
     * @param array $columns The grid columns after the CUSTOMIZE_DT_COLUMNS
     *                       hook.
     *
     * @return array
     */
    public static function _v1ColumnMap($columns)
    {
        $map = [];
        foreach ((array)$columns as $column) {
            if (isset($column['dt'], $column['db'])
                && is_string($column['dt'])
                && is_string($column['db'])
            ) {
                $map[$column['dt']] = $column['db'];
            }
        }
        return $map;
    }
    /**
     * The zone context V1Shape reads, from the storage boundary.
     *
     * @return array
     */
    public static function _v1Context()
    {
        $active = StorageEpoch::active();
        // An active epoch with no usable boundary or prior zone cannot say
        // what a DATETIME meant: V1Shape fails closed (null), rather than
        // reading priorZone()'s UTC fallback.
        return V1Shape::context(
            $active,
            $active ? StorageEpoch::boundary() : null,
            $active && StorageEpoch::priorZoneKnown()
                ? StorageEpoch::priorZone()
                : null,
            self::storageTimeZone()
        );
    }
    /**
     * Shapes one entity of a known class, and the entities nested in it.
     *
     * The nesting comes from ReadScope::nestedClasses(), as in stripEntity(): embed()
     * and expandRelations() record the class of every nested object, so an
     * expanded relation is shaped by its own class's table (P3-4). The keys
     * of a single object are property names, so the map is the class's
     * databaseFields.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname The class this data is.
     * @param mixed  $data      The serialized entity.
     * @param array  $ctx       V1Shape::context().
     * @param int    $depth     Recursion guard.
     * @param array|null $columns key => column; the class's own when null.
     * @param string     $table   The table of $columns; the class's own when ''.
     *
     * @return mixed
     */
    private static function _v1Entity(
        ReadScope $scope,
        $classname,
        $data,
        array $ctx,
        $depth = 0,
        $columns = null,
        $table = ''
    ) {
        return RouteFieldPolicy::_walkNested(
            $scope,
            $classname,
            $data,
            static function ($class, $entity, $top) use ($ctx, $columns, $table) {
                // The caller's columns are for the top-level entity only;
                // a nested entity is shaped by its own class's table.
                if (!$top || null === $columns || '' === $table) {
                    $vars = RouteRead::_classVars($class);
                    $columns = (array)($vars['databaseFields'] ?? []);
                    $table = (string)($vars['databaseTable'] ?? '');
                }
                return V1Shape::entity(
                    $entity,
                    $columns,
                    static function ($column) use ($table) {
                        return self::columnType($table, $column);
                    },
                    $ctx
                );
            },
            $depth
        );
    }
    /**
     * Applies the armed /api/v1 shaping to a payload on its way out.
     *
     * Runs in printer() after the secret strip, ?fields= and the Link header,
     * so those see the stored shapes. Only for a v1 request, a status under
     * 400 and a route that armed it (P3-1). A list becomes
     * {data, page, links} with `DT_RowId` gone; a single object keeps its
     * keys. Consumed on use.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed    $data The payload after the secret strip and the trim.
     * @param bool|int $code The status the caller will send.
     *
     * @return mixed
     */
    public static function _v1Shape(ReadScope $scope, $data, $code)
    {
        $arm = $scope->v1Arm;
        if (null === $arm || !Problem::$strict || !is_array($data)
            || (false !== $code && (int)$code >= 400)
        ) {
            return $data;
        }
        $scope->v1Arm = null;
        $ctx = self::_v1Context();
        if ('single' === $arm['kind']) {
            return self::_v1Entity($scope, $arm['class'], $data, $ctx);
        }
        // Scorecard row 13: these four re-type stored values in place. They
        // add no key, drop no key and wrap nothing.
        if (in_array(
            $arm['kind'],
            ['names', 'ids', 'unisearch', 'savedfilters'],
            true
        )) {
            return self::_v1ValuesOnly($arm, $data, $ctx);
        }
        if (!isset($data['data']) || !is_array($data['data'])) {
            return $data;
        }
        $rows = [];
        foreach ($data['data'] as $row) {
            if (is_array($row)) {
                unset($row['DT_RowId']);
                $row = self::_v1Entity(
                    $scope,
                    $arm['class'],
                    $row,
                    $ctx,
                    0,
                    $arm['columns'],
                    $arm['table']
                );
            }
            $rows[] = $row;
        }
        return V1Shape::envelope(
            $rows,
            $scope->v1Page['start'],
            $scope->v1Page['length'],
            $data['nextUrl'] ?? null,
            $data['prevUrl'] ?? null
        );
    }
    /**
     * The definition of a table's column, as V1Shape reads it.
     *
     * @param string $table The table.
     *
     * @return callable column => manifest definition ('' if not known)
     */
    private static function _v1DefinitionOf($table)
    {
        return static function ($column) use ($table) {
            return self::columnType((string)$table, (string)$column);
        };
    }
    /**
     * One {id, name} row of a class, with both values typed by the class's
     * own columns. A class or a row it cannot read is left as it is.
     *
     * Direct, not through _walkNested(): the row holds no nested class.
     *
     * @param string $classname The class the row came from.
     * @param mixed  $row       The row.
     * @param array  $ctx       V1Shape::context().
     *
     * @return mixed
     */
    private static function _v1NamedRow($classname, $row, array $ctx)
    {
        if (!is_array($row) || '' === (string)$classname) {
            return $row;
        }
        $vars = RouteRead::_classVars($classname);
        $id = $vars['databaseFields']['id'] ?? null;
        $name = $vars['databaseFields']['name'] ?? null;
        if (null === $id || null === $name) {
            return $row;
        }
        return V1Shape::entity(
            $row,
            ['id' => $id, 'name' => $name],
            self::_v1DefinitionOf($vars['databaseTable'] ?? ''),
            $ctx
        );
    }
    /**
     * Shapes the routes that only re-type stored values (scorecard row 13).
     *
     * names: each {id, name} row. ids: each scalar, by the selected column.
     * unisearch: each bucket's rows, by the class that bucket queried.
     * savedfilters: the `modified` of each filter. The keys and the
     * envelope stay as the unversioned body has them.
     *
     * @param array $arm  The armed shaping.
     * @param array $data The payload.
     * @param array $ctx  V1Shape::context().
     *
     * @return array
     */
    private static function _v1ValuesOnly(array $arm, array $data, array $ctx)
    {
        switch ($arm['kind']) {
            case 'names':
                foreach ((array)($data['data'] ?? []) as $i => $row) {
                    $data['data'][$i] = self::_v1NamedRow($arm['class'], $row, $ctx);
                }
                break;
            case 'ids':
                $definitionOf = self::_v1DefinitionOf($arm['table']);
                $column = (string)($arm['columns']['value'] ?? '');
                foreach ((array)($data['data'] ?? []) as $i => $value) {
                    $data['data'][$i] = V1Shape::value(
                        $value,
                        (string)call_user_func($definitionOf, $column),
                        $ctx
                    );
                }
                break;
            case 'unisearch':
                foreach ($arm['columns'] as $bucket => $class) {
                    if (!isset($data[$bucket]) || !is_array($data[$bucket])) {
                        continue;
                    }
                    foreach ($data[$bucket] as $i => $row) {
                        $data[$bucket][$i] = self::_v1NamedRow($class, $row, $ctx);
                    }
                }
                break;
            case 'savedfilters':
                $definitionOf = self::_v1DefinitionOf($arm['table']);
                foreach ((array)($data['filters'] ?? []) as $i => $row) {
                    if (is_array($row)) {
                        $data['filters'][$i] = V1Shape::entity(
                            $row,
                            $arm['columns'],
                            $definitionOf,
                            $ctx
                        );
                    }
                }
                break;
        }
        return $data;
    }
    /**
     * The keys an ?expand= request names, with their companions.
     *
     * By token, not by what a row gained: an expanded relation can replace a
     * key the row already had (a host row has `groups`). A token is kept as
     * a key, with <token>_total and <token>_truncated. expand=all names
     * every relation of the class.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname The lowercased class.
     *
     * @return array keys
     */
    private static function _expandKeys(ReadScope $scope, $classname)
    {
        $tokens = $scope->expandAll
            ? array_keys(Route::relationMap($classname))
            : $scope->expand;
        $keys = [];
        foreach ($tokens as $token) {
            $keys[] = $token;
            $keys[] = $token . '_total';
            $keys[] = $token . '_truncated';
        }
        return $keys;
    }
    /**
     * Applies ?fields= to a payload that has been through the secret strip.
     *
     * Keeps the requested keys, 'id', and the keys expand= asked for (see
     * _expandKeys()). Everything else goes, grid-only keys such as DT_RowId
     * and mainlink and the pluginItems envelope included. The
     * list envelope (recordsTotal and the rest) is not touched. Consumed on
     * use, so a later emit in the same process is never trimmed.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed    $data The payload after stripSensitivePayload().
     * @param bool|int $code The status the caller will send.
     *
     * @return mixed
     */
    public static function _trimFields(ReadScope $scope, $data, $code)
    {
        $spec = $scope->emitFields;
        if (null === $spec || !is_array($data)
            || (false !== $code && (int)$code >= 400)
        ) {
            return $data;
        }
        $keep = array_flip(
            array_merge($spec['keys'], self::_expandKeys($scope, $spec['class']), ['id'])
        );
        if ('list' === $spec['kind']) {
            if (!isset($data['data']) || !is_array($data['data'])) {
                return $data;
            }
            $scope->emitFields = null;
            foreach ($data['data'] as $i => $row) {
                if (is_array($row)) {
                    $data['data'][$i] = array_intersect_key($row, $keep);
                }
            }
            return $data;
        }
        $scope->emitFields = null;
        return array_intersect_key($data, $keep);
    }
    /**
     * Turns the v1 spellings in a create or update body into what is stored
     * (ADR 0050 section 9). Only on the v1 prefix.
     *
     * A datetime or timestamp field must carry `Z` or `+hh:mm`; it is stored
     * in the storage zone. A naive value is 422 validation.invalid naming the
     * field. A JSON true or false in a boolean column is stored as 1 or 0.
     * Runs before the length and type checks, which judge the stored form.
     * Returns a clone: the bulk edit applies one shared body to many
     * objects, and a second pass over a converted value would refuse it.
     *
     * The create passes $problems: each refused field is added to it, by
     * field, and left out of the returned body, so the create can name every
     * problem in one answer (#3294). Without it the first problem is
     * answered at once.
     *
     * @param array      $classVars The class's reflected variables.
     * @param object     $vars      The decoded request body.
     * @param array|null $problems  Collects the problems instead, field =>
     *                              errors[] entry.
     *
     * @return object The body to use: the same object off v1, a clone on v1.
     */
    public static function _v1NormalizeBody($classVars, $vars, &$problems = null)
    {
        if (!Problem::$strict) {
            return $vars;
        }
        $vars = clone $vars;
        $table = (string)($classVars['databaseTable'] ?? '');
        $ctx = self::_v1Context();
        foreach ((array)($classVars['databaseFields'] ?? []) as $property => $column) {
            if (!property_exists($vars, $property)) {
                continue;
            }
            list($ok, $stored) = V1Shape::valueIn(
                $vars->$property,
                self::columnType($table, (string)$column),
                $ctx
            );
            if (!$ok) {
                $message = sprintf(
                    _('%s must be a date and time with a zone, for example 2026-12-12T14:03:00Z'),
                    $property
                );
                if (is_array($problems)) {
                    $problems[$property] = RouteEntityWrite::_fieldProblem(
                        (string)$property,
                        'validation.invalid',
                        $message
                    )['errors'][0];
                    // Not judged again by the checks that follow.
                    unset($vars->$property);
                    continue;
                }
                throw RouteProblem::message(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    RouteEntityWrite::_fieldProblem((string)$property, 'validation.invalid', $message)
                );
            }
            $vars->$property = $stored;
        }
        return $vars;
    }
    /**
     * Sends the Location header of a v1 create (ADR 0050 section 9).
     *
     * `<webroot>api/v1/<class>/<id>`, from the same webroot the router
     * anchors its paths to.
     *
     * @param string $classname The lowercased class.
     * @param mixed  $id        The new object's id.
     *
     * @return void
     */
    public static function _v1Location($classname, $id)
    {
        if (headers_sent()) {
            return;
        }
        header('Location: ' . self::_v1Url($classname, $id));
    }
    /**
     * The v1 URL of one object: `<webroot>api/v1/<class>/<id>`.
     *
     * @param string $classname The lowercased class.
     * @param mixed  $id        The object's id.
     *
     * @return string
     */
    public static function _v1Url($classname, $id)
    {
        return Route::$_webrootbase . Route::API_V1_SEGMENT . '/'
            . rawurlencode((string)$classname) . '/' . rawurlencode((string)$id);
    }
}
