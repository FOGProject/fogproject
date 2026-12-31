<?php
// What a capture stored for each disk and partition, as JSON with the
// generation and the image path it describes (#4025). FOG\Util\CaptureFacts
// reads and writes it. The Image model does not map the column. The step reads
// information_schema first, so a second run changes nothing.
return [
    'id' => 'gh4025-image-capture-facts',
    'requires' => [],
    'run' => function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('images', 'imageCaptureFacts')) {
            return [];
        }
        return [
            "ALTER TABLE `images` ADD COLUMN `imageCaptureFacts` text DEFAULT NULL",
        ];
    },
];
