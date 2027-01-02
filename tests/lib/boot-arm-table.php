<?php
/**
 * A one-table stand-in for the boot-arm columns of `tasks` (#2607).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only. It answers the three kinds of statement FOG\Net\TaskBootArm sends, by
 * READING the SQL: it parses the SET list and evaluates the WHERE clause
 * against the row. So a guard the real code leaves out of its WHERE changes
 * the answer here, instead of being papered over by a canned reply. This is
 * what makes "two requests at once release once" a test of the statement and
 * not of the stub.
 *
 * It understands only what TaskBootArm sends: `col = :bind`, `col = 'lit'`,
 * `col = 0`, `col <> 'lit'`, joined by AND. A statement it cannot read throws,
 * so a changed statement fails the test loudly.
 *
 * With a state file, every statement reads the file, applies itself and
 * writes it back under an exclusive lock, so php-cgi children in separate
 * processes share one table and each statement is atomic, as it is in InnoDB.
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
 * The table.
 */
class BootArmTable
{
    /** @var string|null the shared state file, or null for memory only */
    private $_file;
    /** @var array taskID => [taskBootIP, taskBootTime, taskSecretsServed] */
    private $_rows = [];
    /** @var array every statement seen, [sql, binds] */
    public $seen = [];
    /** @var bool count matched rows (FOUND_ROWS), not changed rows */
    public $matched = false;

    /**
     * @param string|null $file the state file, or null
     */
    public function __construct($file = null)
    {
        $this->_file = $file;
    }

    /**
     * Adds a task row, with no boot (BootIP '') unless an IP is given.
     *
     * @param int    $id the task id
     * @param string $ip the IP that armed the task, '' for none
     *
     * @return void
     */
    public function addTask(int $id, string $ip = '')
    {
        $this->_mutate(function (array &$rows) use ($id, $ip) {
            $rows[$id] = [
                'taskBootIP' => $ip,
                'taskBootTime' => '' === $ip ? 0 : 1000,
                'taskSecretsServed' => 0,
            ];
        });
    }

    /**
     * One task's row, as the state file holds it now.
     *
     * @param int $id the task id
     *
     * @return array
     */
    public function row(int $id): array
    {
        $out = [];
        $this->_mutate(function (array &$rows) use ($id, &$out) {
            $out = $rows[$id] ?? [];
        });
        return $out;
    }

    /**
     * Answers one statement.
     *
     * @param string $sql    the statement
     * @param array  $params its binds
     * @param object $db     the fake database; its ->affected is set
     *
     * @return array|null rows for a SELECT, null when this table does not
     *                    handle the statement
     */
    public function answer($sql, array $params, $db)
    {
        $sql = trim((string)preg_replace('/\s+/', ' ', $sql));
        if (false === strpos($sql, '`taskBootIP`')) {
            return null;
        }
        $this->seen[] = [$sql, $params];
        $out = [];
        $this->_mutate(function (array &$rows) use ($sql, $params, $db, &$out) {
            if (1 === preg_match(
                '/^SELECT `taskBootIP`, `taskSecretsServed`, `taskTypeID` FROM `tasks` WHERE `taskID` = :id$/',
                $sql
            )) {
                $row = $rows[(int)$params[':id']] ?? null;
                $out = null === $row ? [] : [$row];
                $db->affected = 0;
                return;
            }
            if (1 !== preg_match(
                '/^UPDATE `tasks` SET (.+?) WHERE (.+)$/',
                $sql,
                $m
            )) {
                throw new \LogicException('boot-arm table cannot read: ' . $sql);
            }
            $hit = 0;
            foreach ($rows as $id => &$row) {
                if (!$this->_where($m[2], $params, $row, (int)$id)) {
                    continue;
                }
                $before = $row;
                foreach (explode(', ', $m[1]) as $set) {
                    if (1 !== preg_match('/^`(\w+)` = (.+)$/', $set, $s)) {
                        throw new \LogicException('cannot read SET: ' . $set);
                    }
                    $row[$s[1]] = $this->_value($s[2], $params);
                }
                // MySQL counts changed rows, as PDO's rowCount() does, unless
                // the connection sets MYSQL_ATTR_FOUND_ROWS: then it counts
                // matched rows. A guard in the WHERE must hold in both.
                if ($this->matched || $row !== $before) {
                    ++$hit;
                }
            }
            unset($row);
            $db->affected = $hit;
        });
        return $out;
    }

    /**
     * The value of a bind, a quoted literal or a number.
     *
     * @param string $token  :name, 'text' or 123
     * @param array  $params the binds
     *
     * @return int|string
     */
    private function _value(string $token, array $params)
    {
        if (':' === $token[0]) {
            $v = $params[$token];
            return is_int($v) ? $v : (string)$v;
        }
        if ("''" === $token) {
            return '';
        }
        if (1 === preg_match('/^-?\d+$/', $token)) {
            return (int)$token;
        }
        throw new \LogicException('cannot read value: ' . $token);
    }

    /**
     * Evaluates a WHERE of AND-joined tests on one row.
     *
     * @param string $where  the clause
     * @param array  $params the binds
     * @param array  $row    the row
     * @param int    $id     the row's task id
     *
     * @return bool
     */
    private function _where(string $where, array $params, array $row, int $id): bool
    {
        foreach (explode(' AND ', $where) as $test) {
            if (1 !== preg_match('/^`(\w+)` (=|<>) (.+)$/', $test, $m)) {
                throw new \LogicException('cannot read WHERE: ' . $test);
            }
            $have = 'taskID' === $m[1] ? $id : ($row[$m[1]] ?? null);
            $want = $this->_value($m[3], $params);
            $equal = (string)$have === (string)$want;
            if (('=' === $m[2]) !== $equal) {
                return false;
            }
        }
        return true;
    }

    /**
     * Runs $work on the rows, under the file lock when there is a file.
     *
     * @param callable $work fn(array &$rows)
     *
     * @return void
     */
    private function _mutate(callable $work)
    {
        if (null === $this->_file) {
            $work($this->_rows);
            return;
        }
        $fh = fopen($this->_file, 'c+');
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $rows = '' === $raw ? [] : (array)json_decode($raw, true);
        // json keys are strings
        $keyed = [];
        foreach ($rows as $k => $v) {
            $keyed[(int)$k] = $v;
        }
        try {
            $work($keyed);
        } finally {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)json_encode($keyed));
            fflush($fh);
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
