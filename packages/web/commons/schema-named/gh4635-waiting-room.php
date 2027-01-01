<?php
/**
 * Site-local Waiting Room presence and durable native task identity.
 *
 * PHP version 7.4+
 */
return [
    'id' => 'gh4635-waiting-room',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory) VALUES "
            . "('FOG_WAITING_ROOM_ENABLED','Enable the native Waiting Room menu and task page.',"
            . "'0','FOG Boot Settings'),"
            . "('FOG_WAITING_ROOM_INTERVAL','Waiting Room polling interval (15 to 60 seconds).',"
            . "'15','FOG Boot Settings')",
            "INSERT INTO pxeMenu (pxeName,pxeDesc,pxeParams,pxeRegOnly) "
            . "SELECT 'fog.waitingroom','Waiting Room','',2 FROM DUAL "
            . "WHERE NOT EXISTS (SELECT 1 FROM pxeMenu WHERE pxeName='fog.waitingroom')",
            "CREATE TABLE IF NOT EXISTS `waitingRooms` ("
            . "id int NOT NULL AUTO_INCREMENT, siteID int NOT NULL, activeSite int NULL DEFAULT NULL, "
            . "createdBy int NOT NULL, endsAt bigint NOT NULL, closedAt bigint NOT NULL DEFAULT 0, "
            . "signIn tinyint(1) NOT NULL DEFAULT 1, PRIMARY KEY (id), UNIQUE KEY (activeSite), "
            . "KEY (closedAt)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci",
            "CREATE TABLE IF NOT EXISTS `waitingRoomSessions` ("
            . "roomID int NOT NULL, hostID int NOT NULL, bootMac char(17) NOT NULL, "
            . "uuid varchar(255) NOT NULL, serialNumber varchar(255) NOT NULL, tokenHash char(64) NOT NULL, "
            . "joinedAt bigint NOT NULL, lastSeen bigint NOT NULL, staleAt bigint NOT NULL, "
            . "sequence int unsigned NOT NULL DEFAULT 0, conflicted tinyint(1) NOT NULL DEFAULT 0, "
            . "taskID int NOT NULL DEFAULT 0, PRIMARY KEY (roomID,hostID), UNIQUE KEY (tokenHash), KEY (hostID)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci",
            "CREATE TABLE IF NOT EXISTS `waitingRoomJoinRate` ("
            . "roomID int NOT NULL, bucket bigint NOT NULL, sourceAddress varchar(45) NOT NULL, "
            . "attempts int NOT NULL, PRIMARY KEY (roomID,bucket,sourceAddress)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci",
            static function () {
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                foreach (['taskWaitingUuid', 'taskWaitingSerial'] as $column) {
                    $r = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS "
                        . "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tasks' AND COLUMN_NAME=:column",
                        [], [':column' => $column]);
                    if (false !== $r->error) {
                        return (string)$db->error;
                    }
                    if (!$r->fetch()->get('COLUMN_NAME')) {
                        $result = $db->query("ALTER TABLE tasks ADD COLUMN $column varchar(255) NULL DEFAULT NULL");
                        if (false !== $result->error) {
                            return (string)$db->error;
                        }
                    }
                }
                foreach (['waitingRoomSessions' => 'waitingSessionRoom', 'waitingRoomJoinRate' => 'waitingRateRoom'] as $table => $name) {
                    $r = $db->query("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS "
                        . "WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:table AND CONSTRAINT_NAME=:name",
                        [], [':table' => $table, ':name' => $name]);
                    if (false !== $r->error) {
                        return (string)$db->error;
                    }
                    if (!$r->fetch()->get('CONSTRAINT_NAME')) {
                        $result = $db->query("ALTER TABLE $table ADD CONSTRAINT $name FOREIGN KEY (roomID) "
                            . "REFERENCES waitingRooms(id) ON DELETE CASCADE");
                        if (false !== $result->error) {
                            return (string)$db->error;
                        }
                    }
                }
                return true;
            },
        ];
    },
];
