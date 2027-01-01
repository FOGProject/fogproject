<?php
/**
 * One record for each image store, and which folder of which node leads to it
 * (#4248, ADR 0076). istStoreID is the ID of ADR 0071. ispAttachedStoreID is
 * NULL for a folder that FOG did not prove. FOG\Util\StoreAttachments writes
 * both. This step writes no rows: it cannot reach the nodes.
 *
 * A storage node cannot read imageStores. It reads imageStorePlaces without
 * the IDs (NodeReadSchema).
 */
return [
    'id' => 'gh4248-image-store-records',
    'requires' => ['gh4177-image-stores'],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['imageStores']['create'],
            static function () {
                // A new install has both from the step that makes the table. The
                // reconciler can have added the column, and it adds no key.
                $adds = [];
                if (\FOG\Db\DatabaseManager::getColumns('imageStorePlaces', 'ispAttachedStoreID') < 1) {
                    $adds[] = 'ADD COLUMN `ispAttachedStoreID` int(11) DEFAULT NULL';
                }
                if (!\FOG\Db\DatabaseManager::hasIndex('imageStorePlaces', 'ispAttachedStoreID')) {
                    $adds[] = 'ADD KEY `ispAttachedStoreID` (`ispAttachedStoreID`)';
                }
                if ([] === $adds) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query('ALTER TABLE `imageStorePlaces` ' . implode(', ', $adds));
                return false === $db->error ? true : $db->error;
            },
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(46);
            },
        ];
    },
];
