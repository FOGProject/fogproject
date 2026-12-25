<?php
/**
 * A site-only network scope may have no network (#3688). NULL in both
 * columns is no network, so the unique key on (nsNetwork, nsPrefix) allows
 * many such rows. Hosts are pinned to such a site by hand. No row changes.
 */
return [
    'id' => 'gh3688-site-without-network',
    'requires' => [],
    'run' => function (): array {
        return [
            static function () {
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $res = $db->query(
                    'SELECT COUNT(*) AS `n` FROM information_schema.COLUMNS '
                    . "WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'networkScopes' "
                    . "AND COLUMN_NAME IN ('nsNetwork','nsPrefix') "
                    . "AND IS_NULLABLE = 'NO'"
                );
                // A failed read is not "no column to change".
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('n') < 1) {
                    return true;
                }
                $db->query(
                    'ALTER TABLE `networkScopes` '
                    . 'MODIFY COLUMN `nsNetwork` varchar(45) NULL DEFAULT NULL,'
                    . 'MODIFY COLUMN `nsPrefix` tinyint(3) unsigned NULL DEFAULT NULL'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
