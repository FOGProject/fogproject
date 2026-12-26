<?php
// The last Sync now of each sync item on each storage node (#3848). One row
// for an item and a node: who asked, and what the service of the source node
// did with it.
return [
    'id' => 'gh3848-sync-now',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['syncNow']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(38);
            },
        ];
    },
];
