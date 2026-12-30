<?php
/**
 * Historical imaging measurements for the Performance Report.
 *
 * PHP version 7.4+
 *
 * @category ImagingPerformanceStats
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Auth\Authorization;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Router\Route;

/**
 * Read-only join of task transitions and the retained last reported rate.
 */
class ImagingPerformanceStats extends WindowedStats
{
    /**
     * Terminal runs of visible hosts, newest first. The terminal timestamp
     * selects the window. An earlier state can have occurred before it.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _runsSql()
    {
        $terminal = implode(',', TaskState::getTerminalStates());
        $imaging = implode(',', TaskType::imagingIDs());
        $complete = (int)TaskState::getCompleteState();
        $progress = (int)TaskState::getProgressState();
        $state = TaskLog::TYPE_STATE;

        return "SELECT `runs`.*,
                       TIMESTAMPDIFF(SECOND, (
                           SELECT `start`.`createTime`
                             FROM `taskLog` AS `start`
                            WHERE `start`.`taskID` = `runs`.`taskID`
                              AND `start`.`logHostID` = `runs`.`hostID`
                              AND `start`.`logType` = '$state'
                              AND `start`.`taskStateID` = $progress
                              AND `start`.`id` < `runs`.`eventID`
                            ORDER BY `start`.`id` ASC LIMIT 1
                       ), `runs`.`ended`) AS `duration`,
                       CASE WHEN `runs`.`stateID` = $complete THEN (
                           SELECT `rate`.`hirRateBytes`
                             FROM `hostImagingRates` AS `rate`
                            WHERE `rate`.`hirHostID` = `runs`.`hostID`
                              AND `rate`.`hirTaskID` = `runs`.`taskID`
                              AND `rate`.`hirTaskTypeID` = `runs`.`typeID`
                            ORDER BY `rate`.`hirRecordedAt` DESC, `rate`.`hirID` DESC
                            LIMIT 1
                       ) END AS `rate`
                  FROM (
                       SELECT `taskLog`.`id` AS `eventID`,
                              `taskLog`.`taskID`, `taskLog`.`createTime` AS `ended`,
                              `taskLog`.`taskStateID` AS `stateID`,
                              `taskLog`.`logTaskTypeID` AS `typeID`,
                              `hosts`.`hostID`, `hosts`.`hostName`,
                              `hosts`.`hostHardwareModelID` AS `modelID`,
                              `hardwareModels`.`hwmName` AS `modelName`,
                              `inventory`.`iSysman` AS `sysman`,
                              `inventory`.`iSysproduct` AS `sysproduct`
                         FROM `taskLog`
                         JOIN `hosts` ON `hosts`.`hostID` = `taskLog`.`logHostID`
                    LEFT JOIN `hardwareModels` ON `hardwareModels`.`hwmID` = `hosts`.`hostHardwareModelID`
                    LEFT JOIN `inventory` ON `inventory`.`iHostID` = `hosts`.`hostID`
                        WHERE `taskLog`.`createTime` BETWEEN :start AND :end
                          AND `taskLog`.`logType` = '$state'
                          AND `taskLog`.`taskStateID` IN ($terminal)
                          AND `taskLog`.`logTaskTypeID` IN ($imaging)
                          AND NOT EXISTS (
                              SELECT 1 FROM `taskLog` AS `prior`
                               WHERE `prior`.`taskID` = `taskLog`.`taskID`
                                 AND `prior`.`logHostID` = `taskLog`.`logHostID`
                                 AND `prior`.`id` < `taskLog`.`id`
                                 AND `prior`.`logType` = '$state'
                                 AND `prior`.`taskStateID` IN ($terminal)
                          )" . Route::visibleSql('host')
                . Route::visibleSql('tasklog') . "
                        ORDER BY `taskLog`.`createTime` DESC, `taskLog`.`id` DESC
                        LIMIT " . (self::MAX_ROWS + 1) . "
                       ) AS `runs`
                 ORDER BY `runs`.`ended` DESC, `runs`.`eventID` DESC";
    }

    /**
     * Read the bounded history under both the host and task permissions.
     *
     * @param \DateTimeInterface $start Inclusive terminal timestamp bound
     * @param \DateTimeInterface $end   Inclusive terminal timestamp bound
     *
     * @return array
     */
    public static function report(\DateTimeInterface $start, \DateTimeInterface $end)
    {
        if (!Authorization::can('host.view') || !Authorization::can('task.view')) {
            return ['rows' => [], 'truncated' => false];
        }
        $rows = self::readWindow(self::_runsSql(), $start, $end);

        return [
            'rows' => array_slice($rows, 0, self::MAX_ROWS),
            'truncated' => count($rows) > self::MAX_ROWS
        ];
    }
}
