<?php

return [
    'id' => 'gh3089-remote-snapin-pick',
    'requires' => ['gh3089-snapin-transfer'],
    'run' => static function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['remoteSnapins']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(35);
            },
        ];
    },
];
