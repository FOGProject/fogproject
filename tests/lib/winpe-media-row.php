<?php
/**
 * One WinPE media that a WIM task can boot.
 *
 * A new WIM task is refused with no such media (#3973). A test with a fake
 * database gives winpeMediaRow() to its responder, and asks winpeMediaList()
 * first in the prepare() of its fake link. A test with a real one calls
 * winpeMediaInsert().
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level only.
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * The row of media 1: complete, and flagged for WIM imaging.
 *
 * @return array
 */
function winpeMediaRow()
{
    $sha = str_repeat('a', 64);
    return ['wpmID' => 1, 'wpmName' => 'pe', 'wpmDescription' => '', 'wpmBcdSHA256' => $sha, 'wpmBcdSize' => 1,
        'wpmSdiSHA256' => $sha, 'wpmSdiSize' => 1, 'wpmWimSHA256' => $sha, 'wpmWimSize' => 1,
        'wpmCreatedTime' => '2026-12-01 10:00:00', 'wpmCreatedBy' => 'fog', 'wpmWimImaging' => 1];
}

/**
 * The ID list that WinpeMedia::forWimTask() reads first.
 *
 * @param string $sql the statement
 *
 * @return FogFakeStatement|null null for any other statement
 */
function winpeMediaList($sql)
{
    return false === strpos($sql, 'SELECT `wpmID` FROM `winpeMedia`') ? null : new FogFakeStatement([1]);
}

/**
 * Writes that row to the test database.
 *
 * @param PDO $pdo the test database
 *
 * @return void
 */
function winpeMediaInsert($pdo)
{
    $row = winpeMediaRow();
    $pdo->prepare(
        'INSERT INTO `winpeMedia` (`' . implode('`, `', array_keys($row)) . '`)'
        . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
    )->execute(array_values($row));
}
