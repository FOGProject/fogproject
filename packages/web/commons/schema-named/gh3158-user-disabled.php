<?php
// A disabled user (#3158, Phase 3 unit 5a). users.uDisabled = 1 turns an
// account off without deleting it: every way in refuses it (User::
// isDisabled()), and the admin guards count only enabled administrators.
// 0 by default, so no account changes on upgrade. The ALTER reads
// information_schema first, so a second run changes nothing. The users table
// comes from the frozen steps, which run before this directory, so nothing
// is required.
return [
    'id' => 'gh3158-user-disabled',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                if (\FOG\Db\DatabaseManager::getColumns('users', 'uDisabled')) {
                    return true;
                }
                $res = $db->query(
                    'ALTER TABLE `users` '
                    . 'ADD COLUMN `uDisabled` tinyint(1) NOT NULL DEFAULT 0'
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
