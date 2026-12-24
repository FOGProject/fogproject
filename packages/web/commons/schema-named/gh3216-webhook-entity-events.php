<?php
// Host, image and snapin webhook events (#3216, ADR 0051). An entity event
// has no task, so webhookEvents.wevTaskID must accept NULL. A constant 0
// would collide on UNIQUE (wevTaskID, wevWireName) at the second event of
// one kind. NULLs do not collide in a UNIQUE index, and a task event keeps
// its task id. The step reads information_schema first and alters only a
// column that is still NOT NULL, so a second run changes nothing.
//
// wevAudience (TEXT NULL) is set on a `*.deleted` row only. It holds the
// JSON list of owner ids that could see the object at the delete. The
// object is gone when the sender runs, so the audience is decided before the
// DELETE and stored with the event. It is never part of wevPayload. The step
// adds the column only when it is absent.
return [
    'id' => 'gh3216-webhook-entity-events',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                $res = $db->query(
                    "SELECT `IS_NULLABLE` AS `nullable` "
                    . "FROM `information_schema`.`COLUMNS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'webhookEvents' "
                    . "AND `COLUMN_NAME` = 'wevTaskID'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ('NO' !== (string)$res->fetch()->get('nullable')) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `webhookEvents` "
                    . "MODIFY `wevTaskID` int(11) NULL DEFAULT NULL"
                );
                return false === $res->error ? true : (string)$db->error;
            },
            static function () use ($db) {
                $res = $db->query(
                    "SELECT COUNT(*) AS `found` "
                    . "FROM `information_schema`.`COLUMNS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'webhookEvents' "
                    . "AND `COLUMN_NAME` = 'wevAudience'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('found') > 0) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `webhookEvents` "
                    . "ADD COLUMN `wevAudience` text NULL DEFAULT NULL"
                );
                return false === $res->error ? true : (string)$db->error;
            }
        ];
    },
];
