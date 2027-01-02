<?php

return [
    'id' => 'gh4495-client-capture',
    'requires' => ['gh2914-pxemenu-winpe', 'gh3052-menu-submenus'],
    'run' => function (): array {
        return [
            "CREATE TABLE IF NOT EXISTS `clientCaptureRequests` ("
            . "`ccToken` char(64) NOT NULL,"
            . "`ccHost` int NOT NULL,`ccUser` int NOT NULL,"
            . "`ccSelection` text NOT NULL,`ccStage` tinyint NOT NULL DEFAULT 0,"
            . "`ccExpires` datetime NOT NULL,`ccTask` int DEFAULT NULL,"
            . "PRIMARY KEY (`ccToken`), UNIQUE KEY `ccTask` (`ccTask`),"
            . "KEY `ccExpires` (`ccExpires`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) VALUES "
            . "('FOG_CLIENT_CAPTURE_INIT_SHA256','SHA-256 of the installed FOS init that supports "
            . "Capture Image failure recovery. Leave empty to hide Capture Image.','','FOG Boot Settings')",
            "INSERT INTO `pxeMenu` (`pxeName`,`pxeDesc`,`pxeParams`,`pxeRegOnly`,"
            . "`pxeArgs`,`pxeDefault`,`pxeHotKeyEnable`,`pxeKeySequence`,`pxeOrder`,"
            . "`pxeParentID`,`pxeSubmenu`,`pxeWinpeID`) "
            . "SELECT 'fog.captureimage','Capture Image','',1,NULL,0,'0','',50,"
            . "(SELECT MIN(`pxeID`) FROM `pxeMenu` WHERE `pxeName`='fog.menu.imaging' AND `pxeSubmenu`=1),0,NULL "
            . "WHERE NOT EXISTS (SELECT 1 FROM `pxeMenu` WHERE `pxeName`='fog.captureimage')",
        ];
    },
];
