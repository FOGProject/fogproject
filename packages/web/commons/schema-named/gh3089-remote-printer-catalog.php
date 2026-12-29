<?php

return [
    'id' => 'gh3089-remote-printer-catalog',
    'requires' => [],
    'run' => static function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['remotePrinters']['create'],
            static fn () => \FOG\Db\SchemaReconciler::applyConstraints(44),
        ];
    },
];
