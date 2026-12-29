<?php
// Main-server records for a move of one node's current image copy (#3128).
return [
    'id' => 'gh3128-current-move-jobs',
    'requires' => ['gh3128-storage-paths', 'gh3643-image-engine-jobs'],
    'run' => static function (): array {
        return [
            (require dirname(__DIR__) . '/schema-expected.php')['tables']['imageMoveJobs']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(44);
            },
        ];
    },
];
