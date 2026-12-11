<?php
/**
 * Evaluates the WHERE of a statement against fixture rows.
 *
 * For a test that fakes the database with a responder and wants a query to
 * see only the rows it names. It reads `col` = :name and `col` IN (:a,:b)
 * conditions joined by AND, which is the shape Route::getIds(), getList()
 * and deletemass() build. It reads nothing else: OR, LIKE and sub-selects
 * are not evaluated, so a statement that uses them keeps every row.
 */

/**
 * The fixture rows a statement's WHERE keeps.
 *
 * @param array  $rows the table's rows, each keyed by column name
 * @param string $sql  the statement
 * @param array  $bare the bound values, keyed without the leading colon
 *
 * @return array the rows that match, re-indexed
 */
function fakeTableFilter(array $rows, $sql, array $bare)
{
    $pos = strpos($sql, ' WHERE ');
    if (false === $pos) {
        return $rows;
    }
    $where = (string)substr($sql, $pos);
    // `col` = :name
    preg_match_all('/`(\w+)`\s*=\s*:(\w+)/', $where, $eq, PREG_SET_ORDER);
    foreach ($eq as $cond) {
        $rows = array_values(array_filter(
            $rows,
            function ($r) use ($cond, $bare) {
                return isset($r[$cond[1]], $bare[$cond[2]])
                    && (string)$r[$cond[1]] === (string)$bare[$cond[2]];
            }
        ));
    }
    // `col` IN (:a,:b)
    preg_match_all('/`(\w+)` IN \(([^)]*)\)/', $where, $in, PREG_SET_ORDER);
    foreach ($in as $cond) {
        preg_match_all('/:(\w+)/', $cond[2], $names);
        $want = [];
        foreach ($names[1] as $n) {
            $want[] = (string)($bare[$n] ?? '');
        }
        $rows = array_values(array_filter(
            $rows,
            function ($r) use ($cond, $want) {
                return isset($r[$cond[1]])
                    && in_array((string)$r[$cond[1]], $want, true);
            }
        ));
    }
    // 1=0, which deletemass() writes for an empty id list.
    if (false !== strpos($where, '1=0')) {
        return [];
    }
    return $rows;
}
