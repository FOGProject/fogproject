<?php
/**
 * The address that got the upload token of a task (#4130). A later boot from
 * the same address that captures over NFS ends that token
 * (UploadToken::forTask()). '' for a task that has none, and for a token from
 * before this step: no boot ends that one.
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
