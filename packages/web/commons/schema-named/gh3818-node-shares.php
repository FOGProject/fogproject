<?php
/**
 * The marked shares of each node, and what an administrator asked for each
 * one (#3818, ADR 0068). FOG\Net\NodeShares reads and writes it.
 *
 * No grant and no view: a storage node never reads this table.
 */
return [
    'id' => 'gh3818-node-shares',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['nodeShares']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(37);
            },
        ];
    },
];
