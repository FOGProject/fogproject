<?php
// Whether an image waits for data after its imaging engine was changed
// (#3690). 0 is normal, so an existing image deploys as it did. The step
// reads information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3643-image-data-state',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageDataState')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageDataState` "
            . "tinyint(1) NOT NULL DEFAULT 0",
        ];
    },
];
