<?php
// Whether a WIM deploy turns Fast Startup off in the deployed Windows, per
// image (#3790). The default is 0, so an existing image deploys as it did.
// The step reads information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3790-wim-fast-startup-off',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageWimFastStartupOff')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageWimFastStartupOff` "
            . "tinyint(1) NOT NULL DEFAULT 0",
        ];
    },
];
