<?php

return [
    'id' => 'gh3089-remote-apply',
    'requires' => ['gh3089-peer-export-origins'],
    'run' => function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `remoteApplyPeers` ('
            . '`rapServerID` char(32) NOT NULL, `rapRemoteID` int(11) DEFAULT NULL,'
            . " `rapPin` varchar(64) NOT NULL DEFAULT '',"
            . ' PRIMARY KEY (`rapServerID`), UNIQUE KEY `rapRemoteID` (`rapRemoteID`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            'CREATE TABLE IF NOT EXISTS `remoteApplyObjects` ('
            . '`raoServerID` char(32) NOT NULL, `raoType` varchar(24) NOT NULL,'
            . ' `raoSourceID` int(11) NOT NULL, `raoLocalID` int(11) DEFAULT NULL,'
            . ' `raoSeen` longtext NOT NULL, `raoApplied` longtext NOT NULL,'
            . ' `raoMissing` tinyint(1) NOT NULL DEFAULT 0,'
            . ' PRIMARY KEY (`raoServerID`,`raoType`,`raoSourceID`),'
            . ' UNIQUE KEY `raoLocalObject` (`raoType`,`raoLocalID`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
        ];
    },
];
