<?php
/**
 * The WHERE of an association-table statement, for a fake database.
 *
 * Shared by tests/syncpath-model.test.php,
 * tests/storage-scripts-picker.test.php (#2322), and
 * tests/primary-group-removal.test.php. Each carried a copy.
 * A test keeps its rows as arrays and asks matches() whether one row
 * passes the WHERE of a statement.
 *
 * The default column map is the syncPathGroupAssoc table: rows of
 * [id, path, group, primary]. A test for another table passes its own
 * map as the fourth argument (imageGroupAssoc, snapinGroupAssoc).
 * A column that is not in the map is skipped.
 *
 * Reads `col` = :name, `col` IN (:a, :b), and an UPDATE's
 * `table`.`col`=:name, in the shape the real query builder emits them.
 * A value arrives named `where_0` or as `:id`.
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
 * The matcher.
 */
class AssocWhere
{
    /** @var array default column map: column name => key of a test row */
    public const COLS = [
        'spgaID' => 'id',
        'spgaSyncPathID' => 'path',
        'spgaStorageGroupID' => 'group',
        'spgaPrimary' => 'primary',
    ];

    /**
     * Does one row pass the WHERE of a statement?
     *
     * @param array  $row    The test row.
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     * @param array  $cols   Column name => key of a test row.
     *
     * @return bool
     */
    public static function matches(
        array $row,
        string $sql,
        array $params,
        array $cols = self::COLS
    ): bool {
        preg_match_all(
            '/`(\w+)`\s*(?:=\s*:(\w+)|IN\s*\(([^)]*)\))/',
            substr($sql, (int)strpos($sql, 'WHERE')),
            $m,
            PREG_SET_ORDER
        );
        foreach ($m as $cond) {
            if (!isset($cols[$cond[1]])) {
                continue;
            }
            if (!empty($cond[3])) {
                preg_match_all('/:(\w+)/', $cond[3], $names);
                $wants = [];
                foreach ($names[1] as $name) {
                    $wants[] = (int)($params[$name] ?? $params[':' . $name] ?? -1);
                }
                if (!in_array((int)$row[$cols[$cond[1]]], $wants, true)) {
                    return false;
                }
                continue;
            }
            $want = $params[$cond[2]] ?? $params[':' . $cond[2]] ?? null;
            if ((int)$row[$cols[$cond[1]]] !== (int)$want) {
                return false;
            }
        }
        return true;
    }
}
