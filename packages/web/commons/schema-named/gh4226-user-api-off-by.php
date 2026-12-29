<?php
// Who turned the API access of a user off (#4226). users.uAPIOffBy is
// 'signin' when a sign-in plugin did, so a later sign-in may turn it on
// again. '' means an administrator, or nobody knows: no sign-in turns it on.
// Every account starts with '', so no account changes on upgrade. The ALTER
// reads information_schema first, so a second run changes nothing. The users
// table comes from the frozen steps, which run before this directory, so
// nothing is required.
return [
    'id' => 'gh4226-user-api-off-by',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                if (\FOG\Db\DatabaseManager::getColumns('users', 'uAPIOffBy')) {
                    return true;
                }
                $res = $db->query(
                    'ALTER TABLE `users` '
                    . "ADD COLUMN `uAPIOffBy` varchar(20) NOT NULL DEFAULT ''"
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
