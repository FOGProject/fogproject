<?php
/**
 * Stores 0 or 1 in every scheduledTasks.stIsGroup (#3697). The column is text,
 * and the API stored what a client sent. A value that the scheduler runs as a
 * group becomes 1, so no schedule changes what it runs. The scheduler reads the
 * text as PHP does: it trims it, and '' and '0' are not a group. HEX() gives
 * that same answer in every collation. The first list is what trim() removes,
 * and 30 is '0'.
 */
return [
    'id' => 'gh3697-scheduled-task-group-flag',
    'requires' => [],
    'run' => function (): array {
        $space = '(20|09|0A|0B|0D|00)*';

        return [
            'UPDATE `scheduledTasks` SET `stIsGroup` = '
            . "IF(HEX(`stIsGroup`) REGEXP '^{$space}(30){0,1}{$space}\$', '0', '1') "
            . "WHERE HEX(`stIsGroup`) NOT IN ('30', '31')",
        ];
    },
];
