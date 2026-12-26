<?php
/**
 * An in-memory model of the multicast session tables, for tests with no DB.
 *
 * Shared by tests/multicast-start-now.test.php and
 * tests/multicast-retry-hosts.test.php (#2259), which each carried a copy.
 * Install its answer() as the fake database's responder.
 *
 * Answers the statements the code under test issues, in the shape the real
 * query builder emits them: `col` = :p and `col` IN (:p0,:p1) joined by
 * AND, for SELECT, DELETE and UPDATE. A table answers only when the test put
 * rows for it in $rows; any other table gets the harness's default answer. An
 * INSERT is counted, not applied: FOGController::save() writes an upsert.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * The model.
 */
class MulticastSessionTables
{
    /** @var array table name => list of rows */
    public $rows = [];

    /** @var array every UPDATE as [table, set, hits] */
    public $updates = [];

    /** @var int how many INSERT statements arrived */
    public $inserts = 0;

    /** @var int how many statements that write (INSERT, UPDATE, DELETE) */
    public $writes = 0;

    /**
     * Rows of $table matching the WHERE clause of $sql.
     *
     * @param string $table  The table.
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     *
     * @return array row indexes
     */
    public function match($table, $sql, $params)
    {
        $conds = [];
        if (preg_match('/WHERE (.+?)(ORDER BY|LIMIT|$)/s', $sql, $m)) {
            preg_match_all(
                '/(?:`\w+`\.)?`(\w+)`\s*(=|IN)\s*\(?([:\w,]+)\)?/',
                $m[1],
                $parts,
                PREG_SET_ORDER
            );
            foreach ($parts as $p) {
                $vals = [];
                foreach (explode(',', $p[3]) as $name) {
                    $vals[] = self::param($params, $name);
                }
                $conds[$p[1]] = $vals;
            }
        }
        $out = [];
        foreach ($this->rows[$table] ?? [] as $i => $row) {
            foreach ($conds as $col => $vals) {
                if (!in_array($row[$col] ?? null, $vals)) {
                    continue 2;
                }
            }
            $out[] = $i;
        }
        return $out;
    }

    /**
     * A bound value, whichever way the builder keyed it.
     *
     * @param array  $params The bound values.
     * @param string $name   The placeholder, with or without its colon.
     *
     * @return mixed
     */
    public static function param($params, $name)
    {
        // Plain SQL (TaskManager::cancelTaskRows()) writes the ids in place.
        if (ctype_digit($name)) {
            return (int)$name;
        }
        $bare = ltrim($name, ':');
        return $params[$bare] ?? $params[':' . $bare] ?? null;
    }

    /**
     * The fake database's responder.
     *
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     *
     * @return array|null
     */
    public function answer($sql, $params)
    {
        if (!preg_match(
            '/^\s*(SELECT|DELETE|UPDATE|INSERT)\b.*?`(multicastSessionsAssoc|multicastSessions|tasks|taskStates|hosts|images)`/s',
            $sql,
            $m
        ) || !isset($this->rows[$m[2]])) {
            return null;
        }
        $table = $m[2];
        if ('SELECT' !== $m[1]) {
            $this->writes++;
        }
        if ('INSERT' === $m[1]) {
            $this->inserts++;
            return [];
        }
        $hits = $this->match($table, $sql, $params);
        switch ($m[1]) {
            case 'DELETE':
                foreach ($hits as $i) {
                    unset($this->rows[$table][$i]);
                }
                return [];
            case 'UPDATE':
                preg_match('/SET (.+?) WHERE/s', $sql, $s);
                $set = [];
                preg_match_all(
                    '/`(\w+)`\s*=\s*:(\w+)/',
                    $s[1],
                    $f,
                    PREG_SET_ORDER
                );
                foreach ($f as $pair) {
                    $set[$pair[1]] = self::param($params, $pair[2]);
                }
                foreach ($hits as $i) {
                    $this->rows[$table][$i] = array_merge(
                        $this->rows[$table][$i],
                        $set
                    );
                }
                $this->updates[] = [$table, $set, $hits];
                return [];
        }
        if (preg_match('/SELECT\s+COUNT/i', $sql)) {
            return [['total' => count($hits)]];
        }
        // The single-row loader selects `table`.* and reads ONE row.
        if (false !== strpos($sql, '.*') || 'SELECT `msSessClients`' === substr($sql, 0, 22)) {
            return $hits ? $this->rows[$table][$hits[0]] : [];
        }
        $cols = FogFakePdo::selectedColumns($sql);
        $rows = [];
        foreach ($hits as $i) {
            $rows[] = array_intersect_key(
                $this->rows[$table][$i],
                array_flip($cols)
            );
        }
        return $rows;
    }

    /**
     * The task ids that still have an association row in a session.
     *
     * @param int $msID The session.
     *
     * @return array
     */
    public function assocTasks($msID)
    {
        $out = [];
        foreach ($this->rows['multicastSessionsAssoc'] as $row) {
            if ($row['msID'] == $msID) {
                $out[] = $row['tID'];
            }
        }
        sort($out);
        return $out;
    }

    /**
     * A task's state now.
     *
     * @param int $id The task.
     *
     * @return int
     */
    public function taskState($id)
    {
        foreach ($this->rows['tasks'] as $row) {
            if ($row['taskID'] == $id) {
                return (int)$row['taskStateID'];
            }
        }
        return -1;
    }

    /**
     * A session's sessclients now.
     *
     * @param int $msID The session.
     *
     * @return int
     */
    public function sessClients($msID)
    {
        foreach ($this->rows['multicastSessions'] as $row) {
            if ($row['msID'] == $msID) {
                return (int)$row['msSessClients'];
            }
        }
        return -1;
    }

    /**
     * Every row as one string, to prove a refusal changed nothing.
     *
     * @return string
     */
    public function snapshot()
    {
        return json_encode($this->rows) . count($this->updates) . $this->inserts;
    }
}
