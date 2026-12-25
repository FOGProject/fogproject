<?php

// #3574: the index and the applied size of a WIM file that an admin imports.
// imageWimAppliedBytes 0 means a FOG capture, which every image is today. A
// capture has one index, so 1 is right for every row.
return [
    'id' => 'gh3574-wim-import',
    'requires' => ['gh3029-image-engine'],
    'run' => function (): array {
        $columns = [
            'imageWimIndex' => 'int(10) unsigned NOT NULL DEFAULT 1',
            'imageWimAppliedBytes' => 'bigint(20) unsigned NOT NULL DEFAULT 0'
        ];
        $sql = [];
        foreach ($columns as $column => $type) {
            if (!\FOG\Db\DatabaseManager::getColumns('images', $column)) {
                $sql[] = "ALTER TABLE `images` ADD COLUMN `$column` $type";
            }
        }
        return $sql;
    },
];
