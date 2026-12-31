<?php
// The API version of the body a webhook gets (#3387, ADR 0051). Every webhook
// that exists reads v1, so its body does not change. The step adds the column
// only when it is absent, so a second run changes nothing.
return [
    'id' => 'gh3387-webhook-api-version',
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
                    . "FROM `information_schema`.`COLUMNS` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'webhookEndpoints' "
                    . "AND `COLUMN_NAME` = 'wepApiVersion'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('found') > 0) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `webhookEndpoints` "
                    . "ADD COLUMN `wepApiVersion` varchar(8) NOT NULL DEFAULT 'v1'"
                );
                return false === $res->error ? true : (string)$db->error;
            }
        ];
    },
];
