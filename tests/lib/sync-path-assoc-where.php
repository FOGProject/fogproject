<?php
/**
 * The WHERE of a syncPathGroupAssoc statement, for a fake database.
 *
 * Shared by tests/syncpath-model.test.php and
 * tests/storage-scripts-picker.test.php (#2322), which each carried a copy.
 * A test keeps its rows as [id, path, group, primary] and asks matches()
 * whether one row passes the WHERE of a statement.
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
class SyncPathAssocWhere
{
    /** @var array column name => key of a test row */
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
     *
     * @return bool
     */
    public static function matches(array $row, string $sql, array $params): bool
    {
        preg_match_all(
            '/`(spga\w+)`\s*(?:=\s*:(\w+)|IN\s*\(([^)]*)\))/',
            substr($sql, (int)strpos($sql, 'WHERE')),
            $m,
            PREG_SET_ORDER
        );
        foreach ($m as $cond) {
            if (!empty($cond[3])) {
                preg_match_all('/:(\w+)/', $cond[3], $names);
                $wants = [];
                foreach ($names[1] as $name) {
                    $wants[] = (int)($params[$name] ?? $params[':' . $name] ?? -1);
                }
                if (!in_array((int)$row[self::COLS[$cond[1]]], $wants, true)) {
                    return false;
                }
                continue;
            }
            $want = $params[$cond[2]] ?? $params[':' . $cond[2]] ?? null;
            if ((int)$row[self::COLS[$cond[1]]] !== (int)$want) {
                return false;
            }
        }
        return true;
    }
}
