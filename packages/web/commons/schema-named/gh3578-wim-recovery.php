<?php
// Whether a WIM deploy makes a recovery partition with WinRE, per image
// (#3578). The default is 0, so an existing image deploys as it did. The
// step reads information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3578-wim-recovery',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageWimRecovery')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageWimRecovery` "
            . "tinyint(1) NOT NULL DEFAULT 0",
        ];
    },
];
