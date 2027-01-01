<?php

use FOG\Db\DatabaseManager;
use FOG\Db\SchemaReconciler;

return [
    'id' => 'gh4608-image-post-download-scripts',
    'run' => static function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        $statements = [
            $tables['imagePostDownloadScripts']['create'],
            $tables['deletedImagePostDownloadScriptRefs']['create'],
            static function () {
                return SchemaReconciler::applyConstraints(46);
            },
        ];
        if (!DatabaseManager::getColumns('tasks', 'taskImageScriptPlan')) {
            $statements[] = 'ALTER TABLE `tasks` ADD COLUMN `taskImageScriptPlan` MEDIUMTEXT NULL';
        }
        return $statements;
    },
];
