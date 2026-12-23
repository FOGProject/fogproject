<?php
// Existing hosts and groups may have come from Pull group, which did not
// record provenance. Keep those rows and raw database inserts unknown.
// The native model records local or imported ownership on its own inserts.
return [
    'id' => 'gh3089-peer-export',
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $ensureColumn = static function (string $table, string $column, string $definition) use ($db) {
            $result = $db->query(
                'SELECT COUNT(*) AS found FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col',
                [],
                ['tbl' => $table, 'col' => $column]
            );
            if (false !== $result->error) {
                return (string)$db->error;
            }
            if ((int)$result->fetch()->get('found') > 0) {
                return true;
            }
            $result = $db->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            return false === $result->error ? true : (string)$db->error;
        };
        return [
            'CREATE TABLE IF NOT EXISTS `peerExportIdentity` ('
                . '`peiSlot` tinyint NOT NULL, `peiServerID` char(32) NOT NULL, PRIMARY KEY (`peiSlot`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC',
            static function () use ($db) {
                $result = $db->query(
                    'INSERT INTO `peerExportIdentity` (`peiSlot`, `peiServerID`) VALUES (1, :id) '
                    . 'ON DUPLICATE KEY UPDATE `peiSlot` = `peiSlot`',
                    [],
                    ['id' => bin2hex(random_bytes(16))]
                );
                return false === $result->error ? true : (string)$db->error;
            },
            static function () use ($ensureColumn) {
                return $ensureColumn('hosts', 'hostExportOrigin', "varchar(8) NOT NULL DEFAULT 'unknown'");
            },
            static function () use ($ensureColumn) {
                return $ensureColumn('groups', 'groupExportOrigin', "varchar(8) NOT NULL DEFAULT 'unknown'");
            },
            static function () use ($ensureColumn) {
                return $ensureColumn(
                    'inventory', 'iObservedAt', 'timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP'
                );
            },
        ];
    },
];
