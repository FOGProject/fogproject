<?php
// Latest firmware discovery evidence and chosen-release results.
return [
    'id' => 'gh4330-firmware-evidence',
    'requires' => ['gh3148-firmware-version-format'],
    'run' => static function (): array {
        return [
            "CREATE TABLE IF NOT EXISTS `firmwareDiscovery` (
                `hostID` int NOT NULL,
                `attemptTime` bigint NOT NULL,
                `result` varchar(16) NOT NULL,
                `reason` varchar(255) NOT NULL,
                `checkedTime` bigint DEFAULT NULL,
                `catalogTime` bigint DEFAULT NULL,
                `catalogHash` char(64) DEFAULT NULL,
                `coverage` longtext DEFAULT NULL,
                PRIMARY KEY (`hostID`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
            "CREATE TABLE IF NOT EXISTS `firmwareUpdateResult` (
                `id` bigint NOT NULL AUTO_INCREMENT,
                `taskID` int NOT NULL,
                `hostID` int NOT NULL,
                `deviceID` char(40) NOT NULL,
                `component` varchar(128) NOT NULL,
                `previousVersion` varchar(128) NOT NULL,
                `targetVersion` varchar(128) NOT NULL,
                `checkedVersion` varchar(128) NOT NULL,
                `result` varchar(16) NOT NULL,
                `reason` varchar(255) NOT NULL,
                `observedAt` bigint DEFAULT NULL,
                `endedAt` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `taskDevice` (`taskID`, `deviceID`),
                KEY `hostDevice` (`hostID`, `deviceID`, `id`),
                KEY `retention` (`endedAt`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
        ];
    },
];

