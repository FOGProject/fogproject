<?php

return [
    'id' => 'gh2145-installed-software-mappings',
    'requires' => [],
    'run' => static function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `installedSoftwareMappings` ('
            . "`ismSource` varchar(16) NOT NULL DEFAULT '', "
            . "`ismName` varchar(255) NOT NULL DEFAULT '', "
            . '`ismSoftwareID` int(11) NOT NULL, '
            . 'PRIMARY KEY (`ismSource`, `ismName`), '
            . 'KEY `fk_installedSoftwareMappings_ismSoftwareID` (`ismSoftwareID`), '
            . 'CONSTRAINT `fk_installedSoftwareMappings_ismSoftwareID` '
            . 'FOREIGN KEY (`ismSoftwareID`) REFERENCES `software` (`swID`) ON DELETE CASCADE'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC'
        ];
    },
];
