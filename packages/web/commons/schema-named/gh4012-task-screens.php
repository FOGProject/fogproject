<?php
/**
 * The text screen that FOS sends while a task runs (#4012). One row for each
 * task, written again by each post. tscData is the gzip data of the screen,
 * two bytes for each position: the character and its color.
 * FOG\TaskHandling\FosScreen reads and writes the table.
 */
return [
    'id' => 'gh4012-task-screens',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['taskScreens']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(46);
            },
        ];
    },
];
