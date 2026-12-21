<?php
// External storage node (#3257). A node can be a NAS or other storage that
// runs no FOG software. ngmIsExternal is 0 by default, so no node changes on
// upgrade. The step reads information_schema first, so a second run changes
// nothing.
return [
    'id' => 'gh3257-storage-node-external',
    'requires' => ['gh3028-capture-upload'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                if (\FOG\Db\DatabaseManager::getColumns('nfsGroupMembers', 'ngmIsExternal')) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `nfsGroupMembers` "
                    . "ADD COLUMN `ngmIsExternal` tinyint(1) NOT NULL DEFAULT 0"
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
