<?php
/**
 * An in-memory storageScriptRevisions table for a fake database (#2322).
 *
 * Shared by tests/storage-script-revisions.test.php and
 * tests/postdownload-history-endpoints.test.php. install() sets the
 * responder of a FogFakeDb to answer the statements of
 * StorageScriptRevisionManager from an array of rows: the INSERT, the three
 * SELECT shapes (by script, by id, the prune boundary) and the DELETE. It
 * reads the WHERE of the statements the manager really emits, so a manager
 * that changes its SQL shape fails the tests instead of passing on a stub.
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
        $match = function ($row) use ($params) {
            foreach ([':root' => 'ssrRoot', ':name' => 'ssrName'] as $k => $c) {
                if (isset($params[$k]) && $params[$k] !== $row[$c]) {
                    return false;
                }
            }
            if (isset($params[':grp'])
                && (int)$params[':grp'] !== (int)$row['ssrStorageGroupID']
            ) {
                return false;
            }
            if (isset($params[':id']) && (int)$params[':id'] !== (int)$row['ssrID']) {
                return false;
            }
            foreach ([':cut', ':max'] as $k) {
                if (isset($params[$k]) && (int)$row['ssrID'] > (int)$params[$k]) {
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
