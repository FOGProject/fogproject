<?php
/**
 * The instant this install started storing dates in UTC, and what was true
 * before it.
 *
 * Nothing that was already stored is ever converted. Up to five different
 * clocks have written FOG's date columns -- PHP through FOG_TZ_INFO, MySQL
 * NOW() in hand-written statements, MySQL DEFAULT current_timestamp(), the
 * display-zone regression fixed in #1491, and the fog-client's own clock on
 * check-in -- and no sweep can know which one wrote any given row. A
 * conversion is also one-way: once 10:13:47 has become 15:13:47 there is
 * nothing left saying which it was. So the convention change is RECORDED
 * and every reader compares against it.
 *
 * Full reasoning, including the alternatives rejected and why:
 * docs/development/utc-storage-boundary.md.
 *
 * @category Base
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Db\PDODB;

/**
 * Reads the one row schema step 396 wrote, and answers the two questions
 * every date on the way to a screen has to ask of it.
 *
 * @category Base
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageEpoch extends FOGBase
{
    /**
     * Hours either side of the boundary in which a value cannot be
     * classified, and is treated as pre-boundary.
     *
     * UTC-12 to UTC+14 is the full span of real offsets, so 26 hours is safe
     * on any install without having to trust a recorded zone. A narrower
     * band computed from seZone and seDbZone would be more precise and is
     * not worth it: the cost of being too wide is that a handful of values
     * written in the day around a one-time upgrade are labeled unadjusted
     * when they could have been labeled exactly, and the cost of being too
     * narrow is a timestamp silently an hour wrong and presented as right.
     * That asymmetry is the whole argument.
     *
     * @var int
     */
    const BAND_HOURS = 26;
    /**
     * What follows a value that predates the boundary.
     *
     * TEXT, not markup, and that is not a stylistic choice. Both display
     * sites escape what they are given -- renderInfoCard()'s docblock says a
     * page wanting markup there "has to grow an explicit opt-in rather than
     * smuggling it through a value", and a grid cell that carries HTML in its
     * DATA rather than in a renderer prints the tags literally and exports
     * them to CSV (GH-1245, GH-1446). A marker that survives htmlspecialchars
     * is the only kind that can ride a value at all.
     *
     * The grids do get a real muted glyph, but the browser adds it to the
     * cell's DOM from a sibling flag; nothing decorated ever enters the value.
     *
     * @var string
     */
    const MARKER = ' *';
    /**
     * The pause before the row is asked for again when there is none. An old
     * database has none for good, so this is longer than READ_PAUSE_SECONDS.
     *
     * @var int
     */
    const NONE_PAUSE_SECONDS = 60;
    /**
     * The row, once read. False while no read has given one. A null, which
     * only a test sets, is "no boundary" for good.
     *
     * @var array|null|false
     */
    private static $_row = false;
    /**
     * Whether the last read found no table.
     *
     * @var bool
     */
    private static $_noTable = false;
    /**
     * The parsed boundary, memoized.
     *
     * @var \DateTime|null
     */
    private static $_boundary = null;
    /**
     * Reads the row, and keeps it for the process.
     *
     * Only a row is kept. A read that failed is asked again after the pause of
     * readIsDue(). Kept as "no boundary", it made a service store local time in
     * columns that hold UTC until it was restarted (#4529). No row, or no such
     * table (an older install, or the installer before the schema exists), is
     * asked again after NONE_PAUSE_SECONDS: a service that starts while a
     * backup is restored finds the row later.
     *
     * Until then the row that PDODB read when it connected answers. PDODB
     * hands out no connection when that read failed, so a date that can be
     * written is not a guess after a failed read. With no connection at all
     * this answers "no boundary", and nothing can be written then.
     *
     * @return array|null
     */
    private static function _row()
    {
        if (false !== self::$_row) {
            return self::$_row;
        }
        if (!self::$DB) {
            return null;
        }
        $row = self::readIsDue('storageEpoch') ? self::_read() : null;
        $row = $row ?? PDODB::epochRow();
        if (null === $row || empty($row['seBoundary'])) {
            return null;
        }
        self::readIsDone('storageEpoch');
        self::$_row = $row;
        // The clock of the server follows, for NOW() and the column defaults.
        PDODB::useEpochRow($row);

        return self::$_row;
    }
    /**
     * One read of the row.
     *
     * A missing table is a failed statement, which is logged. So after the
     * first one this asks information_schema for the table instead.
     *
     * @return array|null null when there is no row, and when the read failed
     */
    private static function _read()
    {
        $row = null;
        try {
            if (self::$_noTable) {
                self::$_noTable = !self::$DB
                    ->query(
                        'SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLES` '
                        . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'storageEpoch'"
                    )
                    ->fetch()
                    ->get('c');
            }
            if (!self::$_noTable) {
                $row = self::$DB
                    ->query(
                        'SELECT `seBoundary`, `seZone`, `seDbZone`, `seSchema` '
                        . 'FROM `storageEpoch` ORDER BY `seID` LIMIT 1'
                    )
                    ->fetch()
                    ->get();
            }
        } catch (\Throwable $e) {
            // Inside a transaction a failed read throws. ->error has it.
        }
        $missing = self::tableIsMissing();
        self::$_noTable = self::$_noTable || $missing;
        if ($missing || empty(self::$DB->error)) {
            self::pauseRead('storageEpoch', self::NONE_PAUSE_SECONDS);
        }

        return is_array($row) && empty(self::$DB->error) ? $row : null;
    }
    /**
     * Whether this install has crossed the boundary.
     *
     * This is the switch for the whole feature. Until the row exists,
     * storageTimeZone() keeps answering FOG_TZ_INFO and the database session
     * keeps its own zone, so a half-upgraded install behaves exactly as it
     * did before rather than in some third way.
     *
     * @return bool
     */
    public static function active()
    {
        return null !== self::_row();
    }
    /**
     * The boundary instant, in UTC.
     *
     * @return \DateTime|null
     */
    public static function boundary()
    {
        if (null !== self::$_boundary) {
            return self::$_boundary;
        }
        $row = self::_row();
        if (null === $row) {
            return null;
        }
        try {
            self::$_boundary = new \DateTime(
                (string)$row['seBoundary'],
                new \DateTimeZone('UTC')
            );
        } catch (\Exception $e) {
            return null;
        }

        return self::$_boundary;
    }
    /**
     * The zone pre-boundary values were written in, as far as anything can
     * say.
     *
     * seZone is a RECORD of what FOG_TZ_INFO was when the boundary was
     * stamped, not a live read of it. That is the point: after the boundary
     * FOG_TZ_INFO becomes a display setting an admin may change freely, and
     * changing it must not silently re-interpret every old row.
     *
     * @return \DateTimeZone
     */
    public static function priorZone()
    {
        $row = self::_row();
        $name = null === $row ? '' : trim((string)$row['seZone']);
        if ('' === $name) {
            return new \DateTimeZone('UTC');
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Exception $e) {
            // A zone name this PHP no longer knows -- tzdata moved, or the
            // setting held something unusable even then.
            return new \DateTimeZone('UTC');
        }
    }
    /**
     * Whether the prior zone is really known: seZone is set and names a zone
     * this PHP knows. priorZone() answers UTC otherwise; a caller that must
     * not guess (the v1 date shaping) asks this first.
     *
     * @return bool
     */
    public static function priorZoneKnown()
    {
        $row = self::_row();
        $name = null === $row ? '' : trim((string)$row['seZone']);
        if ('' === $name) {
            return false;
        }
        try {
            new \DateTimeZone($name);
        } catch (\Exception $e) {
            return false;
        }

        return true;
    }
    /**
     * The one-line explanation shown wherever a value is marked unadjusted.
     *
     * Built here rather than at each of the three display sites -- the info
     * card, the grids, and the browser by way of the grid payload -- so all
     * three say the same thing, and so the msgid is a literal that xgettext
     * can see. A string assembled in JS never reaches the .pot at all, and a
     * msgid built at runtime from a variable never translates (GH-1090).
     *
     * Names the zone rather than saying "some other zone", because the reader
     * usually knows perfectly well what the value meant and the zone is what
     * lets them confirm it. seZone is a record of what was true then, which is
     * exactly what makes it safe to print next to an old value.
     *
     * Says "can be", not "was written in", because BAND_HOURS also marks the
     * values written in the first 26 hours AFTER the boundary, and those are
     * UTC. A capture finished an hour after the upgrade was marked with a
     * note that called its UTC time local (forum 18305). The note is one
     * sentence per card or grid, so it has to be true of both kinds.
     *
     * @return string
     */
    public static function note()
    {
        return sprintf(
            /* translators: %s is a time zone name, e.g. America/Chicago */
            _('recorded before or near the time this server moved to UTC; it can be in %s time or in UTC'),
            self::priorZone()->getName()
        );
    }
    /**
     * Whether a stored value predates the boundary, and so does NOT mean UTC.
     *
     * The column type decides more than the value does, and getting that
     * backwards is the one way this can make a correct timestamp wrong:
     *
     *  - A TIMESTAMP column has ALWAYS held a UTC instant. MySQL converts it
     *    on the way in and out using the session zone, so once the session
     *    runs at +00:00 the string handed back is UTC for every row in the
     *    table, however old. Those are never pre-boundary.
     *  - A DATETIME column is stored verbatim and means whatever the clock
     *    that wrote it meant. Only those can be pre-boundary.
     *
     * @param string $value      The stored value.
     * @param bool   $isDatetime Whether the column is DATETIME rather than
     *                           TIMESTAMP.
     *
     * @return bool
     */
    public static function isPreBoundary($value, $isDatetime = true)
    {
        if (!$isDatetime || !self::active()) {
            return false;
        }
        $boundary = self::boundary();
        if (null === $boundary) {
            return false;
        }
        $value = trim((string)$value);
        if ('' === $value || !self::validDate($value)) {
            return false;
        }
        try {
            // Read in UTC, which is what the value claims to be if it is
            // post-boundary. The band is what covers it being wrong by an
            // offset if it is not.
            $when = new \DateTime($value, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return false;
        }
        $cutoff = clone $boundary;
        $cutoff->modify('+' . self::BAND_HOURS . ' hours');

        return $when < $cutoff;
    }
}
