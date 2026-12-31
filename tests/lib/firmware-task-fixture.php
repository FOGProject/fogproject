<?php
/**
 * A fake database with one host and one task, as the Firmware Update gate
 * looks them up (#2465).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only. FirmwareCache::resolve() finds the host by MAC, then loads the host,
 * then its task id, then the task. The responder answers those four
 * statements and returns null for any other, so a change to the lookup sees
 * no row instead of a canned one.
 */

require_once __DIR__ . '/hostless-fixture.php';

/**
 * A FogFakeDb responder for host 12, found by one MAC, with one task.
 *
 * Every row carries every column the schema manifest lists, so the ORM
 * reads no missing key.
 *
 * @param string        $mac         the MAC that finds host 12; any other
 *                                   finds no host
 * @param callable      $task        returns the task the database holds:
 *                                   ['hasTask' => bool, 'type' => int,
 *                                   'state' => int, 'firmwareFirst' => '0'|'1']
 * @param callable|null $onMacLookup called on each lookup by MAC
 *
 * @return callable
 */
function firmwareTaskResponder(string $mac, callable $task, ?callable $onMacLookup = null)
{
    $manifest = require dirname(__DIR__, 2)
        . '/packages/web/commons/schema-expected.php';
    $row = function (array $tables) use ($manifest) {
        $out = [];
        foreach ($tables as $table) {
            foreach ($manifest['tables'][$table]['columns'] as $column => $type) {
                $out[$column] = '';
            }
        }
        return $out;
    };
    $hostRow = array_merge(
        $row(['hosts']),
        ['hostID' => 12, 'hostName' => 'lab-12']
    );
    $taskRow = $row(['tasks', 'images', 'imageTypes', 'imagePartitionTypes']);
    return function ($sql, $params) use ($mac, $task, $onMacLookup, $hostRow, $taskRow) {
        $sql = (string)preg_replace('/\s+/', ' ', $sql);
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            if (null !== $onMacLookup) {
                $onMacLookup();
            }
            return false !== strpos((string)json_encode($params), $mac)
                ? [['hmHostID' => 12]]
                : [];
        }
        // The firmware policy of the host's hardware model (#2651, ADR 0057):
        // the task array names it with 'firmwarePolicy'. No key is a host
        // with no model (a NULL from the LEFT JOIN). ADR 0057: the read must
        // not depend on hostHardwareModelManual. A read that names the flag
        // gets no row for a pinned host ('manual' 1), so a policy that
        // applied only to automatic hosts fails the pinned-host cases.
        if (false !== strpos($sql, '`hwmFirmwarePolicy`')) {
            if (false !== stripos($sql, 'Manual') && !empty($task()['manual'])) {
                return [];
            }
            return [['hwmFirmwarePolicy' => $task()['firmwarePolicy'] ?? null]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        // $task() is called only for the two task statements: it may itself
        // query, as TaskState::getProgressState() does, and a call for every
        // statement would recurse.
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return $task()['hasTask'] ? [['taskID' => 7]] : [];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            $held = $task();
            return array_merge($taskRow, hostlessRow([
                'taskID' => 7,
                'taskHostID' => 12,
                'taskStateID' => $held['state'],
                'taskTypeID' => $held['type'],
                'taskReportTokenHash' => $held['reportTokenHash'] ?? '',
                // Update firmware first (#2457); '0' when the case names none.
                'taskFirmwareFirst' => $held['firmwareFirst'] ?? '0',
            ]));
        }
        return null;
    };
}
