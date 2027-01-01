<?php
/**
 * The text screen that FOS posts to POST /fos/v1/task/screen (#4012).
 *
 * PHP version 7.4+
 *
 * @category FosScreen
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Service\NodeWrites;

/**
 * Checks, stores and reads the last screen of a task.
 *
 * FOS sends what Linux has in /dev/vcsa1: two bytes for each position, the
 * character and its color. The browser draws it as text, so no picture is made.
 *
 * @category FosScreen
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class FosScreen extends FOGBase
{
    /**
     * The most rows and columns: a 4K screen with an 8x16 font has 135 and 480.
     */
    const MAX_ROWS = 300;
    const MAX_COLS = 600;
    /**
     * The longest base64 text of the gzip data.
     */
    const MAX_BASE64 = 262144;
    /**
     * Seconds to the next post: while a person looks, and while nobody does.
     */
    const WATCHED_SECONDS = 3;
    const IDLE_SECONDS = 15;
    /**
     * A person looks when the last read is not older than this.
     */
    const WATCHED_FOR = 10;
    /**
     * A post sooner than this after the last one is not stored.
     */
    const MIN_SECONDS = 2;
    /**
     * The age at which the last screen of a task that ended is deleted: 7 days
     * after FOS sent it.
     */
    const KEEP_SECONDS = 604800;

    /**
     * The screen in a body, checked.
     *
     * @param array $body the decoded JSON body: rows, cols and screen, the
     *                    base64 text of the gzip data
     *
     * @return array|string rows, cols and data, or the reason it was refused
     */
    public static function parse(array $body)
    {
        foreach (['rows' => self::MAX_ROWS, 'cols' => self::MAX_COLS] as $key => $max) {
            $value = $body[$key] ?? null;
            if (!is_int($value) || $value < 1 || $value > $max) {
                return sprintf('%s must be an integer from 1 to %d', $key, $max);
            }
        }
        $text = $body['screen'] ?? null;
        if (!is_string($text) || '' === $text || strlen($text) > self::MAX_BASE64) {
            return sprintf('screen must be base64 text of at most %d characters', self::MAX_BASE64);
        }
        $data = base64_decode($text, true);
        if (false === $data || null === self::_cells($data, $body['rows'], $body['cols'])) {
            return 'screen must be gzip data with two bytes for each position';
        }
        return ['rows' => $body['rows'], 'cols' => $body['cols'], 'data' => $data];
    }
    /**
     * Stores a screen that parse() accepted.
     *
     * @param int   $taskID the task
     * @param array $screen what parse() returned
     *
     * @return int the seconds FOS waits before it sends the next one
     */
    public static function store(int $taskID, array $screen): int
    {
        $link = self::$DB->link();
        $now = time();
        $get = $link->prepare('SELECT `tscTime`, `tscViewTime` FROM `taskScreens` WHERE `tscTaskID` = ?');
        $get->execute([$taskID]);
        // fetchAll(): PDODB is unbuffered, so the next statement fails while this
        // one is open.
        $row = $get->fetchAll(\PDO::FETCH_ASSOC)[0] ?? ['tscTime' => 0, 'tscViewTime' => 0];
        $next = (int)$row['tscViewTime'] >= $now - self::WATCHED_FOR
            ? self::WATCHED_SECONDS
            : self::IDLE_SECONDS;
        if ($now - (int)$row['tscTime'] < self::MIN_SECONDS) {
            return $next;
        }
        $put = $link->prepare(
            'INSERT INTO `taskScreens` (`tscTaskID`, `tscRows`, `tscCols`, `tscData`, `tscTime`, `tscViewTime`)'
            . ' VALUES (?, ?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE `tscRows` = VALUES(`tscRows`),'
            . ' `tscCols` = VALUES(`tscCols`), `tscData` = VALUES(`tscData`), `tscTime` = VALUES(`tscTime`)'
        );
        foreach ([$taskID, $screen['rows'], $screen['cols'], $screen['data'], $now] as $i => $value) {
            $put->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_LOB);
        }
        $put->execute();
        return $next;
    }
    /**
     * Deletes the screens of the tasks that ended, when the screen is older
     * than KEEP_SECONDS. FOGTaskScheduler calls it on each pass. It reads
     * first and deletes by the key, so that it holds no lock that a computer
     * or a task waits for. A storage node runs that service too, but it may
     * not read or write this table: the main server does it.
     *
     * @return void
     */
    public static function purge(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        $link = self::$DB->link();
        $ended = $link->query(
            'SELECT `tscTaskID` FROM `taskScreens` INNER JOIN `tasks` ON `taskID` = `tscTaskID`'
            . ' WHERE `taskStateID` NOT IN (' . implode(',', self::_activeStates()) . ')'
            . ' AND `tscTime` < ' . (time() - self::KEEP_SECONDS)
        )->fetchAll(\PDO::FETCH_COLUMN);
        if ($ended) {
            $link->exec(
                'DELETE FROM `taskScreens` WHERE `tscTaskID` IN (' . implode(',', array_map('intval', $ended)) . ')'
            );
        }
    }
    /**
     * The last screen of a task, for the browser and the API. For a task that
     * is active it also records that a person looks, so that FOS sends faster.
     * The caller checks the access.
     *
     * @param int $taskID the task
     *
     * @return array|null rows, cols, age in seconds, ended and lines. Each
     *                    line is a list of [text, color]. Null when there is
     *                    no screen
     */
    public static function view(int $taskID): ?array
    {
        $link = self::$DB->link();
        $now = time();
        $get = $link->prepare(
            'SELECT `tscRows`, `tscCols`, `tscData`, `tscTime`, `taskStateID` FROM `taskScreens`'
            . ' INNER JOIN `tasks` ON `taskID` = `tscTaskID` WHERE `tscTaskID` = ?'
        );
        $get->execute([$taskID]);
        $row = $get->fetchAll(\PDO::FETCH_ASSOC)[0] ?? null;
        if (!$row) {
            return null;
        }
        $ended = !in_array((int)$row['taskStateID'], self::_activeStates(), true);
        if (!$ended) {
            $link->prepare('UPDATE `taskScreens` SET `tscViewTime` = ? WHERE `tscTaskID` = ?')->execute([$now, $taskID]);
        }
        $cells = self::_cells((string)$row['tscData'], (int)$row['tscRows'], (int)$row['tscCols']);
        if (null === $cells) {
            return null;
        }
        return [
            'rows' => (int)$row['tscRows'],
            'cols' => (int)$row['tscCols'],
            'age' => max(0, $now - (int)$row['tscTime']),
            'ended' => $ended,
            'lines' => array_map([__CLASS__, '_runs'], str_split($cells, 2 * (int)$row['tscCols']))
        ];
    }
    /**
     * The tasks of a list that have a screen.
     *
     * @param array $taskIDs the tasks
     *
     * @return array<int, bool> task ID => true
     */
    public static function present(array $taskIDs): array
    {
        if (!$taskIDs) {
            return [];
        }
        $rows = self::$DB->link()->query(
            'SELECT `tscTaskID` FROM `taskScreens` WHERE `tscTaskID` IN ('
            . implode(',', array_map('intval', $taskIDs)) . ')'
        );
        return array_fill_keys(array_map('intval', $rows->fetchAll(\PDO::FETCH_COLUMN)), true);
    }
    /**
     * The states of a task that has not ended.
     *
     * @return int[]
     */
    private static function _activeStates(): array
    {
        return array_map('intval', array_merge(self::getQueuedStates(), [self::getProgressState()]));
    }
    /**
     * The bytes of a screen, or null when the data is not one.
     *
     * @param string $data the gzip data
     * @param int    $rows the rows
     * @param int    $cols the columns
     *
     * @return string|null
     */
    private static function _cells(string $data, int $rows, int $cols): ?string
    {
        $size = 2 * $rows * $cols;
        // The limit stops small data that becomes very large. @: bad data is
        // an answer here, not a fault.
        $cells = @gzdecode($data, $size + 1);
        return is_string($cells) && strlen($cells) === $size ? $cells : null;
    }
    /**
     * One line of the screen as runs of one color.
     *
     * @param string $line two bytes for each position
     *
     * @return array each [text, color]
     */
    private static function _runs(string $line): array
    {
        $runs = [];
        $last = -1;
        foreach (str_split($line, 2) as $cell) {
            $code = ord($cell[0]);
            $color = ord($cell[1]) & 0x7f;
            if ($color !== $last) {
                $runs[] = ['', $color];
                $last = $color;
            }
            // The font of the console is CP437. The codes under 32 are symbols
            // there, and iconv reads them as control characters.
            $runs[count($runs) - 1][0] .= $code < 32 || 127 === $code ? ' ' : $cell[0];
        }
        foreach ($runs as &$run) {
            $run[0] = (string)iconv('CP437', 'UTF-8//IGNORE', $run[0]);
        }
        unset($run);
        return $runs;
    }
}
