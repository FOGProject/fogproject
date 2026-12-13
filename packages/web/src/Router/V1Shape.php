<?php
/**
 * The /api/v1 data-layer shapes (ADR 0050 section 9).
 *
 * PHP version 7.4+
 *
 * @category V1Shape
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

/**
 * Pure rules that turn a stored value into its v1 spelling, and a v1 request
 * value into what is stored.
 *
 * Route::printer() calls these only for a /api/v1 request. The class reads no
 * database and no global: the caller passes the column definition (the
 * manifest string, for example `tinyint(1) NOT NULL DEFAULT 0`) and a zone
 * context built by context(). That keeps every rule testable without a
 * server.
 *
 * The column type decides the shape, never the value (a `0` in an int column
 * stays `0`):
 *
 *  - datetime and timestamp: RFC 3339 in UTC with `Z`; a zero date or an
 *    unusable value is null.
 *  - date: `YYYY-MM-DD`; a zero date is null.
 *  - tinyint(1) and enum('0','1'): true or false.
 *  - an int column with '' is null; a nullable column with '' is null.
 *  - a key with no known column is left as it is.
 *
 * @category V1Shape
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class V1Shape
{
    /**
     * The column kinds kind() answers.
     */
    const TIMESTAMP = 'timestamp';
    const DATETIME = 'datetime';
    const DATE = 'date';
    const BOOL = 'bool';
    const INT = 'int';
    const OTHER = 'other';
    const UNKNOWN = '';
    /**
     * The shape of an instant on the wire: RFC 3339, UTC.
     */
    const WIRE = 'Y-m-d\TH:i:s\Z';
    /**
     * The kind of a column, from its manifest definition.
     *
     * @param string $definition The definition, or '' when it is not known.
     *
     * @return string One of the kind constants.
     */
    public static function kind($definition)
    {
        $definition = trim((string)$definition);
        if ('' === $definition) {
            return self::UNKNOWN;
        }
        if (1 === preg_match('/^timestamp\b/i', $definition)) {
            return self::TIMESTAMP;
        }
        if (1 === preg_match('/^datetime\b/i', $definition)) {
            return self::DATETIME;
        }
        if (1 === preg_match('/^date\b/i', $definition)) {
            return self::DATE;
        }
        if (1 === preg_match('/^tinyint\(1\)/i', $definition)
            || 1 === preg_match("/^enum\\(\\s*'0'\\s*,\\s*'1'\\s*\\)/i", $definition)
        ) {
            return self::BOOL;
        }
        if (1 === preg_match('/^(tiny|small|medium|big)?int\b/i', $definition)) {
            return self::INT;
        }

        return self::OTHER;
    }
    /**
     * Whether a column accepts NULL. A column that is not known does not.
     *
     * @param string $definition The manifest definition.
     *
     * @return bool
     */
    public static function nullable($definition)
    {
        $definition = trim((string)$definition);

        return '' !== $definition
            && 1 !== preg_match('/\bNOT\s+NULL\b/i', $definition);
    }
    /**
     * Builds the zone context the date rules read.
     *
     * @param bool               $active   Whether the install has crossed the
     *                                     UTC storage boundary.
     * @param \DateTime|null     $boundary The boundary, in UTC (when active).
     * @param \DateTimeZone|null $prior    The zone values were written in
     *                                     before the boundary (when active).
     * @param \DateTimeZone      $storage  The zone stored datetimes are
     *                                     written in now (UTC when active).
     *
     * @return array
     */
    public static function context(
        $active,
        $boundary,
        $prior,
        \DateTimeZone $storage
    ) {
        $active = (bool)$active;
        // Active with no boundary or no known prior zone: a DATETIME is
        // unknowable, and dateTimeOut() answers null for it.
        $broken = $active && (null === $boundary || null === $prior);
        $window = 0;
        if ($active && !$broken) {
            $window = self::window($boundary, $prior);
        }

        return [
            'active' => $active,
            'broken' => $broken,
            'boundary' => $active && !$broken ? clone $boundary : null,
            'prior' => $active && !$broken ? $prior : null,
            'storage' => $storage,
            'window' => $window,
        ];
    }
    /**
     * The seconds after the boundary in which a stored DATETIME cannot be
     * classified.
     *
     * A value written before the boundary in the prior zone reads, as UTC,
     * at most (the zone's offset) later than the instant it was written. So
     * a value at or after boundary + offset can only be post-boundary UTC.
     * The offset is the larger of the prior zone's offset at the boundary and
     * one day before it (a DST change near the upgrade). A zone at or west of
     * UTC has no window: every value before the boundary is pre-boundary and
     * every value at or after it is UTC.
     *
     * @param \DateTime     $boundary The boundary, in UTC.
     * @param \DateTimeZone $prior    The prior zone.
     *
     * @return int Seconds, 0 or more.
     */
    public static function window(\DateTime $boundary, \DateTimeZone $prior)
    {
        $before = clone $boundary;
        $before->modify('-1 day');

        return max(0, $prior->getOffset($boundary), $prior->getOffset($before));
    }
    /**
     * A stored DATETIME or TIMESTAMP value as RFC 3339 UTC, or null.
     *
     * TIMESTAMP is never pre-boundary: with the boundary recorded the session
     * runs at +00:00, so the string is UTC. With no boundary it is read in
     * the storage zone, like a DATETIME. DATETIME with no boundary is the
     * storage zone. DATETIME with a boundary is the prior zone before it,
     * UTC after the window, and null inside the window (never guessed).
     *
     * @param mixed  $value The stored value.
     * @param string $kind  TIMESTAMP or DATETIME.
     * @param array  $ctx   context().
     *
     * @return string|null
     */
    public static function dateTimeOut($value, $kind, array $ctx)
    {
        if (!is_string($value)) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $naive = self::_parse($value, $utc);
        if (null === $naive) {
            return null;
        }
        if (!$ctx['active']) {
            $zone = $ctx['storage'];
        } elseif (self::TIMESTAMP === $kind) {
            $zone = $utc;
        } elseif ($ctx['broken']) {
            return null;
        } elseif ($naive < $ctx['boundary']) {
            $zone = $ctx['prior'];
        } else {
            $edge = clone $ctx['boundary'];
            $edge->modify('+' . (int)$ctx['window'] . ' seconds');
            if ($naive < $edge) {
                return null;
            }
            $zone = $utc;
        }
        $when = self::_parse($value, $zone);
        if (null === $when) {
            return null;
        }
        $when->setTimezone($utc);

        return $when->format(self::WIRE);
    }
    /**
     * A stored DATE value as YYYY-MM-DD, or null for a zero or unusable one.
     *
     * @param mixed $value The stored value.
     *
     * @return string|null
     */
    public static function dateOut($value)
    {
        if (!is_string($value) || strlen($value) < 10) {
            return null;
        }
        $day = substr($value, 0, 10);
        $date = \DateTime::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $day) {
            return null;
        }

        return $day;
    }
    /**
     * One stored value in its v1 spelling.
     *
     * @param mixed  $value      The value as the emitter holds it.
     * @param string $definition The column's manifest definition, or ''.
     * @param array  $ctx        context().
     *
     * @return mixed
     */
    public static function value($value, $definition, array $ctx)
    {
        $kind = self::kind($definition);
        // An array or object under a column's key is a relation the entity
        // carries in place of the column; it is not the stored value.
        if (null === $value || self::UNKNOWN === $kind
            || is_array($value) || is_object($value)
        ) {
            return $value;
        }
        switch ($kind) {
            case self::TIMESTAMP:
            case self::DATETIME:
                return self::dateTimeOut($value, $kind, $ctx);
            case self::DATE:
                return self::dateOut($value);
            case self::BOOL:
                if (is_bool($value)) {
                    return $value;
                }
                if ('' === $value) {
                    return null;
                }
                if (in_array($value, [0, 1, '0', '1'], true)) {
                    return 1 === (int)$value;
                }

                return $value;
            case self::INT:
                if ('' === $value) {
                    return null;
                }
                // The driver decides whether an integer column arrives as a
                // number or as text: PHP 7.4 and PHP 8 differ, and a zerofill
                // column is padded text ("0000000050") on one of them. v1 sends
                // a number on every driver. A value that does not round-trip
                // (beyond PHP_INT_MAX) stays text. So does negative text that
                // is zero-padded ("-0005"): ltrim() leaves its "-" in front of
                // the zeros, the round trip fails, and that is on purpose. No
                // zerofill column can hold a negative number.
                if (is_string($value) && 1 === preg_match('/^-?[0-9]+$/', $value)) {
                    $norm = ltrim($value, '0');
                    $number = (int)$value;
                    if ((string)$number === ('' === $norm ? '0' : $norm)) {
                        return $number;
                    }
                }

                return $value;
        }

        return '' === $value && self::nullable($definition) ? null : $value;
    }
    /**
     * Shapes one entity (a list row or a single object).
     *
     * A key that is not in $columns is left alone, and so is a key whose
     * column the callback does not know.
     *
     * @param array    $data         The entity.
     * @param array    $columns      key => database column.
     * @param callable $definitionOf column => manifest definition ('' if not
     *                               known).
     * @param array    $ctx          context().
     *
     * @return array
     */
    public static function entity(
        array $data,
        array $columns,
        callable $definitionOf,
        array $ctx
    ) {
        foreach ($columns as $key => $column) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $data[$key] = self::value(
                $data[$key],
                (string)call_user_func($definitionOf, (string)$column),
                $ctx
            );
        }

        return $data;
    }
    /**
     * The v1 list envelope.
     *
     * @param array       $rows   The shaped rows.
     * @param int|null    $start  The first row's offset, null in cursor mode.
     * @param int|null    $length The page size, null when none applies.
     * @param string|null $next   The next page URL, or null.
     * @param string|null $prev   The previous page URL, or null.
     *
     * @return array
     */
    public static function envelope(array $rows, $start, $length, $next, $prev)
    {
        return [
            'data' => array_values($rows),
            'page' => [
                'start' => null === $start ? null : (int)$start,
                'length' => null === $length ? null : (int)$length,
                'returned' => count($rows),
            ],
            'links' => [
                'next' => $next,
                'prev' => $prev,
            ],
        ];
    }
    /**
     * An RFC 3339 instant with a zone, as the stored string in a zone.
     *
     * `2026-12-12T14:03:00Z` and `2026-12-12T08:03:00-06:00` both qualify. A
     * value with no zone does not: it is refused, never read in some zone.
     *
     * @param mixed         $value The request value.
     * @param \DateTimeZone $zone  The zone to store in.
     *
     * @return string|null `Y-m-d H:i:s` in $zone, or null when not valid.
     */
    public static function instantIn($value, \DateTimeZone $zone)
    {
        if (!is_string($value)) {
            return null;
        }
        $ok = preg_match(
            '/^(\d{4}-\d{2}-\d{2})[Tt](\d{2}:\d{2}:\d{2})(?:\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/',
            $value,
            $m
        );
        if (1 !== $ok) {
            return null;
        }
        $offset = 'Z' === strtoupper($m[3]) ? '+00:00' : $m[3];
        $when = \DateTime::createFromFormat(
            'Y-m-d H:i:sP',
            $m[1] . ' ' . $m[2] . $offset
        );
        if (false === $when
            || $when->format('Y-m-d H:i:s') !== $m[1] . ' ' . $m[2]
        ) {
            return null;
        }
        $when->setTimezone($zone);

        return $when->format('Y-m-d H:i:s');
    }
    /**
     * A request value for a column, as it is stored.
     *
     * A datetime or timestamp column takes an RFC 3339 instant with a zone,
     * and a naive value is refused. A JSON true or false in a boolean column
     * becomes 1 or 0. Anything else, and a column that is not known, passes
     * untouched, and so does null (a clear).
     *
     * @param mixed  $value      The request value.
     * @param string $definition The column's manifest definition, or ''.
     * @param array  $ctx        context().
     *
     * @return array [bool accepted, mixed the value to store]
     */
    public static function valueIn($value, $definition, array $ctx)
    {
        $kind = self::kind($definition);
        if (null === $value) {
            return [true, null];
        }
        if (self::TIMESTAMP === $kind || self::DATETIME === $kind) {
            $zone = self::TIMESTAMP === $kind && $ctx['active']
                ? new \DateTimeZone('UTC')
                : $ctx['storage'];
            $stored = self::instantIn($value, $zone);

            return null === $stored ? [false, $value] : [true, $stored];
        }
        if (self::BOOL === $kind && is_bool($value)) {
            return [true, $value ? 1 : 0];
        }

        return [true, $value];
    }
    /**
     * Whether a request datetime (already in its stored form by valueIn())
     * is the same instant a stored value shapes to.
     *
     * A stored value that shapes to null (a value in the unknowable window)
     * is never the same instant as anything.
     *
     * @param mixed  $incoming   The request value, as valueIn() stored it.
     * @param mixed  $stored     The column's stored value.
     * @param string $definition The column's manifest definition.
     * @param array  $ctx        context().
     *
     * @return bool
     */
    public static function sameInstant($incoming, $stored, $definition, array $ctx)
    {
        $kind = self::kind($definition);
        $shaped = self::value($stored, $definition, $ctx);
        if (!is_string($shaped) || !is_string($incoming)) {
            return false;
        }
        $zone = self::TIMESTAMP === $kind && $ctx['active']
            ? new \DateTimeZone('UTC')
            : $ctx['storage'];
        $when = self::_parse($incoming, $zone);
        if (null === $when) {
            return false;
        }
        $when->setTimezone(new \DateTimeZone('UTC'));

        return $when->format(self::WIRE) === $shaped;
    }
    /**
     * A filter operand for a column, as it is compared.
     *
     * A datetime or timestamp column takes an RFC 3339 instant with a zone
     * (stored as in valueIn()). A date column takes YYYY-MM-DD. Every other
     * column is not judged here.
     *
     * @param mixed  $value      The operand.
     * @param string $definition The column's manifest definition, or ''.
     * @param array  $ctx        context().
     *
     * @return array [bool accepted, mixed the operand to compare]
     */
    public static function operandIn($value, $definition, array $ctx)
    {
        $kind = self::kind($definition);
        if (self::DATE === $kind) {
            $ok = is_string($value) && $value === self::dateOut($value);

            return [$ok, $value];
        }
        if (self::TIMESTAMP === $kind || self::DATETIME === $kind) {
            // A `+` in a query string reaches here as a space (the filter is
            // parsed as a query string). RFC 3339 has no space before the
            // offset, so `…T09:00:00 09:00` can only be `…T09:00:00+09:00`.
            if (is_string($value)) {
                $value = preg_replace('/^(\S+T\S+) (\d{2}:\d{2})$/i', '$1+$2', $value);
            }

            return self::valueIn($value, $definition, $ctx);
        }

        return [true, $value];
    }
    /**
     * Reads a stored `Y-m-d H:i:s` in a zone, or null when it is not one.
     *
     * A zero date does not exist, and a date PHP would roll over (Feb 30)
     * does not either.
     *
     * @param string        $value The stored text.
     * @param \DateTimeZone $zone  The zone it is read in.
     *
     * @return \DateTime|null
     */
    private static function _parse($value, \DateTimeZone $zone)
    {
        $when = \DateTime::createFromFormat('!Y-m-d H:i:s', $value, $zone);
        if (false === $when || $when->format('Y-m-d H:i:s') !== $value) {
            return null;
        }

        return $when;
    }
}
