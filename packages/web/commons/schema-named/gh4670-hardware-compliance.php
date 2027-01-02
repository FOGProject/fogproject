<?php

use FOG\Db\SchemaReconciler;

return [
    'id' => 'gh4670-hardware-compliance',
    'requires' => ['gh2651-hardware-models'],
    'run' => static function (): array {
        $engine = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC';
        $association = ' (`hcaTargetID` int(11) NOT NULL, `hcaProfileID` int(11) NOT NULL,'
            . ' PRIMARY KEY (`hcaTargetID`,`hcaProfileID`), KEY `hcaProfileID` (`hcaProfileID`))';
        return [
            'CREATE TABLE IF NOT EXISTS `hardwareComplianceProfiles` ('
                . ' `hcpID` int(11) NOT NULL AUTO_INCREMENT, `hcpName` varchar(180) NOT NULL,'
                . ' `hcpRevision` int(11) NOT NULL, PRIMARY KEY (`hcpID`), UNIQUE KEY `hcpName` (`hcpName`))' . $engine,
            'CREATE TABLE IF NOT EXISTS `hardwareComplianceRevisions` ('
                . ' `hcrProfileID` int(11) NOT NULL, `hcrRevision` int(11) NOT NULL,'
                . ' `hcrRules` longtext NOT NULL, `hcrCreated` datetime NOT NULL,'
                . ' PRIMARY KEY (`hcrProfileID`,`hcrRevision`))' . $engine,
            'CREATE TABLE IF NOT EXISTS `hardwareComplianceGroups`' . $association . $engine,
            'CREATE TABLE IF NOT EXISTS `hardwareComplianceModels`' . $association . $engine,
            static function () {
                return SchemaReconciler::applyConstraints(47);
            }
        ];
    }
];
