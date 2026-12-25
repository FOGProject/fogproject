<?php
/**
 * The site of a multicast session (#3535). NULL is all sites. Only a host of
 * that site, or of no site, may join it (MulticastSession::acceptsHost()), and
 * that site's users may see and cancel it while it has no host. A session made
 * before this step has no site.
 */
return [
    'id' => 'gh3535-multicast-session-site',
    'requires' => [],
    'run' => function (): array {
        return [
            static function () {
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $res = $db->query(
                    'SELECT COUNT(*) AS `n` FROM information_schema.COLUMNS '
                    . "WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'multicastSessions' "
                    . "AND COLUMN_NAME = 'msSiteID'"
                );
                // A failed read does not say whether the column is there.
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('n') > 0) {
                    return true;
                }
                $db->query(
                    'ALTER TABLE `multicastSessions` '
                    . 'ADD COLUMN `msSiteID` INT(11) NULL DEFAULT NULL'
                );
                return false === $db->error ? true : $db->error;
            },
            static function () {
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $res = $db->query(
                    'SELECT COUNT(*) AS `n` FROM information_schema.TABLE_CONSTRAINTS '
                    . "WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'multicastSessions' "
                    . "AND CONSTRAINT_NAME = 'fk_multicastSessions_msSiteID'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                if ((int)$res->fetch()->get('n') > 0) {
                    return true;
                }
                $db->query(
                    'ALTER TABLE `multicastSessions` '
                    . 'ADD CONSTRAINT `fk_multicastSessions_msSiteID` '
                    . 'FOREIGN KEY (`msSiteID`) REFERENCES `sites` (`siteID`) '
                    . 'ON DELETE SET NULL'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
