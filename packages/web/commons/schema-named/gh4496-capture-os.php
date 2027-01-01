<?php

use FOG\Db\DatabaseManager;

return [
    'id' => 'gh4496-capture-os',
    'requires' => [],
    'run' => static function (): array {
        $columns = [
            'images' => [
                'imageDetectOS' => 'tinyint(1) NOT NULL DEFAULT 0',
                'imageDetectedOS' => 'text DEFAULT NULL',
            ],
            'tasks' => ['taskCaptureOS' => 'text DEFAULT NULL'],
        ];
        $statements = [];
        foreach ($columns as $table => $fields) {
            foreach ($fields as $column => $type) {
                if (!DatabaseManager::getColumns($table, $column)) {
                    $statements[] = "ALTER TABLE `$table` ADD COLUMN `$column` $type";
                }
            }
        }
        return $statements;
    },
];
