<?php
// The images whose newest copy waits for the files of a storage node (#4190).
// One row for an image and a node: since when, the last report of the
// replicator, and the code of the reason.
return [
    'id' => 'gh4190-image-copy-waits',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['imageCopyWaits']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(42);
            },
        ];
    },
];
