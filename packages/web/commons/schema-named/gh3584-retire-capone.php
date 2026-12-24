<?php
// The capone plugin is retired (#3584). This removes what it left, except the
// `capone` table: its rows stay, and they are not converted.
//
// Its foreign keys are RESTRICT, so a leftover rule would block the delete of
// an image or an OS, with no page left to remove the rule. They are read from
// information_schema, so their names do not matter. A server that never had
// the plugin has no table and no rows, and each statement does nothing there.
return [
    'id' => 'gh3584-retire-capone',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                $res = $db->query(
                    'SELECT `CONSTRAINT_NAME` AS `n` FROM information_schema.TABLE_CONSTRAINTS'
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'capone'"
                    . " AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                $keys = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                foreach ((array)$keys as $key) {
                    if (empty($key['n'])) {
                        continue;
                    }
                    $res = $db->query(
                        'ALTER TABLE `capone` DROP FOREIGN KEY `' . $key['n'] . '`'
                    );
                    if (false !== $res->error) {
                        return (string)$db->error;
                    }
                }
                return true;
            },
            // Every foreign key that points at pxeMenu is CASCADE or SET NULL.
            "DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.capone'",
            'DELETE FROM `globalSettings` WHERE `settingKey` IN ('
            . "'FOG_PLUGIN_CAPONE_DMI', 'FOG_PLUGIN_CAPONE_REGEX', "
            . "'FOG_PLUGIN_CAPONE_SHUTDOWN')",
            // The role grants, as an uninstall removes them
            // (Authorization::purgePermissions()).
            "DELETE FROM `rolePermissions` WHERE `rpName` = 'capone'"
            . " OR `rpName` LIKE 'capone.%'",
            "DELETE FROM `plugins` WHERE LOWER(`pName`) = 'capone'",
        ];
    },
];
