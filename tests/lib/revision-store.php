<?php
/**
 * An in-memory storageScriptRevisions table for a fake database (#2322).
 *
 * Shared by tests/storage-script-revisions.test.php and
 * tests/postdownload-history-endpoints.test.php. install() sets the
 * responder of a FogFakeDb to answer the statements of
 * StorageScriptRevisionManager from an array of rows: the INSERT, the three
 * SELECT shapes (by script, by id, the prune boundary) and the DELETE. It
 * applies every `column` OP :name fragment of the statement's own WHERE to
 * each row, so a manager that drops a condition or changes an operator
 * changes the answer. The name and root columns compare under the collation
 * the shipped step 504 gives them (a _ci column ignores case, a _bin column
 * does not), so two names that differ only in case share a history on a
 * schema that declares them _ci, as they do on a server.
 *
 * It does not check that SQL is valid on a server. Statements that name
 * another table are left to the caller's own responder.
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

class RevisionStore
{
    /** @var array[] the rows, each keyed by column name */
    public $rows = [];

    /** @var int the next id */
    public $nextId = 1;

    /** @var bool make the INSERT fail, as a refused statement does */
    public $failInsert = false;

    /**
     * Sets the responder of $db for the revision table.
     *
     * @param FogFakeDb     $db    the fake
     * @param callable|null $other answers every other statement
     *
     * @return void
     */
    public function install(FogFakeDb $db, ?callable $other = null)
    {
        $db->responder = function ($sql, $params) use ($other, $db) {
            if (false === strpos($sql, '`storageScriptRevisions`')) {
                return null === $other ? null : $other($sql, $params);
            }
            return $this->answer($sql, $params, $db);
        };
    }

    /**
     * The collation of each string column, read from the shipped step 504.
     * A column with no COLLATE has the table's, utf8mb3_general_ci.
     *
     * @return string[] column => collation
     */
    private function _collations()
    {
        // Read once per process: compare() runs for every row and fragment.
        static $out = null;
        if (null !== $out) {
            return $out;
        }
        $schema = (string)file_get_contents(
            dirname(__DIR__, 2) . '/packages/web/commons/schema.php'
        );
        preg_match('/\n\/\/ 504\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m);
        $step = eval('return ' . $m[1] . ';');
        $create = (string)($step[0] ?? '');
        preg_match_all(
            '/`(ssr\w+)` (?:var)?char\(\d+\)(?: CHARACTER SET \w+ COLLATE (\w+))?/',
            $create,
            $cols,
            PREG_SET_ORDER
        );
        $out = [];
        foreach ($cols as $c) {
            $out[$c[1]] = $c[2] ?? 'utf8mb3_general_ci';
        }
        return $out;
    }

    /**
     * One comparison, as the server makes it. A _ci column ignores case, a
     * _bin column does not, and an integer column compares as a number.
     *
     * @param string $column the column
     * @param string $op     =, <, <=, > or >=
     * @param mixed  $have   the stored value
     * @param mixed  $want   the bound value
     *
     * @return bool
     */
    public function compare($column, $op, $have, $want)
    {
        $collations = $this->_collations();
        if (isset($collations[$column])) {
            $bin = '_bin' === substr($collations[$column], -4);
            $order = $bin
                ? strcmp((string)$have, (string)$want)
                : strcasecmp((string)$have, (string)$want);
        } else {
            $order = (int)$have <=> (int)$want;
        }
        switch ($op) {
            case '=':
                return 0 === $order;
            case '<':
                return $order < 0;
            case '<=':
                return $order <= 0;
            case '>':
                return $order > 0;
            default:
                return $order >= 0;
        }
    }

    /**
     * Rows of one script in one group, oldest first.
     *
     * @param string $root  the root
     * @param string $name  the file name
     * @param int    $group the group
     *
     * @return array[]
     */
    public function of($root, $name, $group)
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($root === $row['ssrRoot'] && $name === $row['ssrName']
                && (int)$group === (int)$row['ssrStorageGroupID']
            ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Answers one statement.
     *
     * @param string    $sql    the statement
     * @param array     $params the bound values
     * @param FogFakeDb $db     the fake, to report an error on
     *
     * @return array|null
     */
    public function answer($sql, array $params, FogFakeDb $db)
    {
        $db->error = false;
        if (0 === strpos($sql, 'INSERT')) {
            if ($this->failInsert) {
                $db->error = 'refused';
                return [];
            }
            $this->rows[] = [
                'ssrID' => $this->nextId++,
                'ssrRoot' => $params[':root'],
                'ssrName' => $params[':name'],
                'ssrStorageGroupID' => (int)$params[':grp'],
                'ssrAction' => $params[':action'],
                'ssrHash' => $params[':hash'],
                'ssrContent' => $params[':content'],
                'ssrCreatedBy' => $params[':user'],
                'ssrCreatedTime' => $params[':time'],
            ];
            return [];
        }
        // The WHERE of the statement, as the statement says it: every
        // `column` OP :name fragment is applied to each row, so a manager
        // that drops a condition or changes its operator changes the answer.
        $wherePos = strpos($sql, ' WHERE ');
        if (false === $wherePos) {
            throw new \LogicException('a revision statement with no WHERE: ' . $sql);
        }
        $tail = substr($sql, $wherePos);
        $tail = (string)preg_replace('/\s+(ORDER BY|LIMIT)\s.*$/s', '', $tail);
        preg_match_all('/`(ssr\w+)`\s*(<=|>=|<|>|=)\s*:(\w+)/', $tail, $frags, PREG_SET_ORDER);
        if (count($frags) < 1) {
            throw new \LogicException('no condition could be read from: ' . $sql);
        }
        $match = function ($row) use ($frags, $params) {
            foreach ($frags as $f) {
                $column = $f[1];
                $want = $params[':' . $f[3]] ?? null;
                if (!$this->compare($column, $f[2], $row[$column], $want)) {
                    return false;
                }
            }
            return true;
        };
        if (0 === strpos($sql, 'DELETE')) {
            $this->rows = array_values(
                array_filter(
                    $this->rows,
                    function ($row) use ($match) {
                        return !$match($row);
                    }
                )
            );
            return [];
        }
        // A SELECT.
        $hits = array_values(array_filter($this->rows, $match));
        usort(
            $hits,
            function ($a, $b) use ($sql) {
                return false !== strpos($sql, 'DESC')
                    ? $b['ssrID'] <=> $a['ssrID']
                    : $a['ssrID'] <=> $b['ssrID'];
            }
        );
        $offset = preg_match('/OFFSET (\d+)/', $sql, $o) ? (int)$o[1] : 0;
        $limit = preg_match('/LIMIT (\d+)/', $sql, $l) ? (int)$l[1] : null;
        $hits = array_slice($hits, $offset, $limit);
        preg_match('/^SELECT\s+(.*?)\s+FROM/s', $sql, $c);
        $cols = array_map(
            function ($col) {
                return trim($col, '` ');
            },
            explode(',', $c[1])
        );
        return array_map(
            function ($row) use ($cols) {
                return array_intersect_key($row, array_flip($cols));
            },
            $hits
        );
    }
}
