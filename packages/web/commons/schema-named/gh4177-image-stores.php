<?php
/**
 * The image store ID that FOG read in each folder of a node (#4177).
 * ispPath is the FTP path of the folder. ispPathDigest is the sha256 of that
 * path with its letter case, so /mnt/A and /mnt/a are two places. ispStoreID
 * is the first line of the .fog-store-id file. It is not unique: two nodes on one
 * store have the same one. FOG\Util\StorePlaces reads and writes
 * the table.
 *
 * A storage node reads the table without the IDs (NodeReadSchema, #4248).
 */
return [
    'id' => 'gh4177-image-stores',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['imageStorePlaces']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(42);
            },
        ];
    },
];
