<?php
/**
 * The address that got the upload token of a task (#4130), or
 * UploadToken::ASKED_AGAIN after that PC called hostinfo.php again without
 * contentup=1. '' for a task that has no token, and for a token from before
 * this step.
 */
return [
    'id' => 'gh4130-task-upload-ip',
    'requires' => [],
    'run' => function (): array {
        return [
            static function () {
                if (\FOG\Db\DatabaseManager::getColumns('tasks', 'taskUploadIP') > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query(
                    'ALTER TABLE `tasks` '
                    . "ADD COLUMN `taskUploadIP` varchar(45) NOT NULL DEFAULT ''"
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
