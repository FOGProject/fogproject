<?php
// The metrics endpoint counts the hosts whose agent checked in within a window
// (#3290, ADR 0067 D7). hostAgents had no index on haCheckin, so each scrape
// would read the whole table. ADD INDEX has no IF NOT EXISTS on every server
// FOG supports, so the step reads information_schema first.
return [
    'id' => 'gh3290-agent-checkin-index',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                $res = $db->query(
                    "SELECT COUNT(*) AS `found` "
                    . "FROM `information_schema`.`STATISTICS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'hostAgents' "
                    . "AND `INDEX_NAME` = 'idx_haCheckin'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('found') > 0) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `hostAgents` "
                    . "ADD INDEX `idx_haCheckin` (`haCheckin`)"
                );
                return false === $res->error ? true : (string)$db->error;
            }
        ];
    },
];
