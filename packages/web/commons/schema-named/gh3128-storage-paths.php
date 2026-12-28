<?php

return [
    'id' => 'gh3128-storage-paths',
    'requires' => ['gh3257-storage-node-external'],
    'run' => static function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `storageNodePaths` ('
            . '`snpID` int(11) NOT NULL AUTO_INCREMENT, '
            . '`snpNodeID` int(11) NOT NULL, '
            . '`snpPath` longtext NOT NULL, '
            . '`snpFtpPath` longtext NOT NULL, '
            . '`snpDefault` tinyint(1) DEFAULT NULL, '
            . '`snpEnabled` tinyint(1) NOT NULL DEFAULT 1, '
            . '`snpFilesystemUUID` varchar(128) DEFAULT NULL, '
            . '`snpMinFree` bigint(20) unsigned NOT NULL DEFAULT 0, '
            . 'PRIMARY KEY (`snpID`), UNIQUE KEY `snpNodeDefault` (`snpNodeID`, `snpDefault`), '
            . 'CONSTRAINT `fk_storageNodePaths_snpNodeID` FOREIGN KEY (`snpNodeID`) '
            . 'REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            'CREATE TABLE IF NOT EXISTS `imageOnNode` ('
            . '`ionImageID` int(11) NOT NULL, '
            . '`ionNodeID` int(11) NOT NULL, '
            . '`ionPathID` int(11) NOT NULL, '
            . '`ionMoving` tinyint(1) NOT NULL DEFAULT 0, '
            . 'PRIMARY KEY (`ionImageID`, `ionNodeID`), '
            . 'KEY `fk_imageOnNode_ionNodeID` (`ionNodeID`), KEY `fk_imageOnNode_ionPathID` (`ionPathID`), '
            . 'CONSTRAINT `fk_imageOnNode_ionImageID` FOREIGN KEY (`ionImageID`) '
            . 'REFERENCES `images` (`imageID`) ON DELETE CASCADE, '
            . 'CONSTRAINT `fk_imageOnNode_ionNodeID` FOREIGN KEY (`ionNodeID`) '
            . 'REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE, '
            . 'CONSTRAINT `fk_imageOnNode_ionPathID` FOREIGN KEY (`ionPathID`) '
            . 'REFERENCES `storageNodePaths` (`snpID`) ON DELETE RESTRICT'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            [\FOG\Util\StoragePaths::class, 'backfillDefaults'],
        ];
    },
];
