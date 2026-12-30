<?php
// Keep BIOS credentials local and outside the generic host entity.
return [
    'id' => 'gh4069-host-bios-credentials',
    'requires' => ['gh3156-seal-stored-secrets'],
    'run' => function (): array {
        return [
            'CREATE TABLE IF NOT EXISTS `hostBiosCredentials` ( '
            . '`hbcHostID` int(11) NOT NULL, '
            . '`hbcSealed` text NOT NULL, '
            . 'PRIMARY KEY (`hbcHostID`) '
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(46);
            },
        ];
    },
];
