<?php
/**
 * "Use the network driver of iPXE" of a hardware model (#4477). The boot menu
 * loads ipxe.efi first on a computer of such a model.
 */
return [
    'id' => 'gh4477-model-ipxe-driver',
    'requires' => ['gh2651-hardware-models'],
    'run' => function (): array {
        return [
            static function () {
                $columns = \FOG\Db\DatabaseManager::getColumns(
                    'hardwareModels',
                    'hwmIpxeDriver'
                );
                if ($columns > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query(
                    'ALTER TABLE `hardwareModels` '
                    . 'ADD COLUMN `hwmIpxeDriver` TINYINT(1) NOT NULL DEFAULT 0'
                );
                return false === $db->error ? true : $db->error;
            },
        ];
    },
];
