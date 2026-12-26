<?php
// One minimum per model and fwupd device GUID.
return [
    'id' => 'gh3148-hardware-model-firmware-minimums',
    'requires' => ['gh2651-hardware-models'],
    'run' => function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `hardwareModelFirmwareMinimums` ( '
            . '`hfmModelID` int(11) NOT NULL, '
            . '`hfmGuid` varchar(36) NOT NULL, '
            . '`hfmVersion` varchar(128) NOT NULL, '
            . '`hfmVersionFormat` varchar(32) NOT NULL, '
            . 'PRIMARY KEY (`hfmModelID`,`hfmGuid`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(32);
            },
        ];
    },
];
