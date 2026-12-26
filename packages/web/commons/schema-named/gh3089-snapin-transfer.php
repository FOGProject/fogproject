<?php

return [
    'id' => 'gh3089-snapin-transfer',
    'requires' => ['gh3259-snapin-hash-source'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            static function () use ($db, $tables) {
                if (\FOG\Db\DatabaseManager::getColumns('snapins', 'sAllowRemotePull')) {
                    return true;
                }
                $definition = $tables['snapins']['columns']['sAllowRemotePull'];
                $result = $db->query('ALTER TABLE snapins ADD COLUMN sAllowRemotePull ' . $definition);
                return false === $result->error ? true : (string)$db->error;
            },
            $tables['snapinTransfers']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(34);
            },
        ];
    },
];
