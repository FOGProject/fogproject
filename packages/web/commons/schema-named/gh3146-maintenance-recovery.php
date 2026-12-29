<?php

return [
    'id' => 'gh3146-maintenance-recovery',
    'requires' => ['gh3146-maintenance-update'],
    'run' => static function (): array {
        $sql = [];
        foreach (['taskMaintenanceDeadline' => 'datetime', 'taskMaintenanceResult' => 'longtext'] as $name => $type) {
            if (!\FOG\Db\DatabaseManager::getColumns('tasks', $name)) {
                $sql[] = "ALTER TABLE `tasks` ADD `$name` $type DEFAULT NULL";
            }
        }
        // A grant made by the previous beta still has to retain its MAC.
        // It lacks device evidence, so it can expire only as outcome unknown.
        $sql[] = 'UPDATE tasks SET taskMaintenanceDeadline = DATE_ADD(COALESCE(taskCheckIn, taskCreateTime), INTERVAL 7 DAY) '
            . "WHERE taskMaintenanceMode = 'update' AND taskMaintenanceGrants IS NOT NULL AND taskMaintenanceDeadline IS NULL";
        return $sql;
    },
];
