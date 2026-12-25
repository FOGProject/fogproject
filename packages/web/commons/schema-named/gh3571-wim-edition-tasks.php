<?php
/**
 * The edition that a deploy task applies (#3571). taskImageID names the image
 * that holds the WIM file. These columns keep the index in that file, the
 * applied size of the index, the generation of the file when the task was
 * made, and the edition. An index of 0 is a task that uses the index of its
 * own image, which every task is before this step. SET NULL: a finished task
 * stays when its edition is deleted.
 */
return [
    'id' => 'gh3571-wim-edition-tasks',
    'requires' => ['gh3571-wim-editions'],
    'run' => function (): array {
        $steps = [];
        $columns = [
            'taskWimIndex' => 'INT(10) UNSIGNED NOT NULL DEFAULT 0',
            'taskWimAppliedBytes' => 'BIGINT(20) UNSIGNED NOT NULL DEFAULT 0',
            'taskWimGeneration' => 'INT(10) UNSIGNED NOT NULL DEFAULT 0',
            'taskWimEditionID' => 'INT(11) NULL DEFAULT NULL',
        ];
        foreach ($columns as $column => $definition) {
            $steps[] = static function () use ($column, $definition) {
                if (\FOG\Db\DatabaseManager::getColumns('tasks', $column) > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query("ALTER TABLE `tasks` ADD COLUMN `$column` $definition");
                return false === $db->error ? true : $db->error;
            };
        }
        $steps[] = static function () {
            $db = self::$DB; // @phpstan-ignore outOfClass.self
            $found = $db->query(
                'SELECT COUNT(*) AS `n` FROM information_schema.TABLE_CONSTRAINTS '
                . "WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME = 'tasks' "
                . "AND CONSTRAINT_NAME = 'fk_tasks_taskWimEditionID'"
            )->fetch()->get('n');
            if ((int)$found > 0) {
                return true;
            }
            $db->query(
                'ALTER TABLE `tasks` '
                . 'ADD CONSTRAINT `fk_tasks_taskWimEditionID` '
                . 'FOREIGN KEY (`taskWimEditionID`) REFERENCES `images` (`imageID`) '
                . 'ON DELETE SET NULL'
            );
            return false === $db->error ? true : $db->error;
        };
        return $steps;
    },
];
