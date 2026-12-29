<?php
// Whether FOS removes dead UEFI boot entries after a deploy, per image
// (#3567). The default is 0, so an existing image deploys as it did. The
// step reads information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3567-clean-boot-entries',
    'requires' => [],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageCleanBootEntries')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageCleanBootEntries` "
            . "tinyint(1) NOT NULL DEFAULT 0",
        ];
    },
];
