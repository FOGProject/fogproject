<?php
/**
 * The address of a storage node on a separate network for image copies, and
 * whether its pull may use the normal network when that one fails (#4248,
 * ADR 0076). '' and 0 leave every node as it was.
 */
return [
    'id' => 'gh4248-replication-address',
    'requires' => [],
    'run' => function (): array {
        $add = static function (string $column, string $definition): \Closure {
            return static function () use ($column, $definition) {
                // The reconcile at step 290 may have added the column.
                if (\FOG\Db\DatabaseManager::getColumns('nfsGroupMembers', $column) > 0) {
                    return true;
                }
                $db = self::$DB; // @phpstan-ignore outOfClass.self
                $db->query("ALTER TABLE `nfsGroupMembers` ADD COLUMN `$column` $definition");
                return false === $db->error ? true : $db->error;
            };
        };
        return [
            $add('ngmReplicationIP', "varchar(45) NOT NULL DEFAULT ''"),
            $add('ngmReplicationFallback', 'tinyint(1) NOT NULL DEFAULT 0'),
        ];
    },
];
