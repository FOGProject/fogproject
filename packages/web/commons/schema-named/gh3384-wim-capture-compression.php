<?php
// The DISM /Compress level of a WIM capture, per image (#3384): none, fast
// or max. The default is max, the level every capture used before, so an
// existing image captures as it did. The step reads information_schema
// first, so a second run changes nothing.
return [
    'id' => 'gh3384-wim-capture-compression',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageWimCompress')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageWimCompress` "
            . "varchar(8) NOT NULL DEFAULT 'max'",
        ];
    },
];
