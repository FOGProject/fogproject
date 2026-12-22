<?php
// A delete locks the rows that name the deleted object (#3327). bundleItems
// had no index that starts with biItemID, and scheduledTasks none on
// stGroupHostID, so each locking read scanned the whole table. It runs after
// plain reads in the delete transaction, and on MariaDB 11.6+ a scanned row
// that another connection changed raises error 1020. ADD INDEX has no
// IF NOT EXISTS on every server FOG supports, so the step looks first.
return [
    'id' => 'gh3327-owner-lookup-indexes',
    // Both tables come from the frozen positional steps.
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $add = static function ($table, $index, $columns) use ($db) {
            return static function () use ($db, $table, $index, $columns) {
                if (\FOG\Db\DatabaseManager::hasIndex($table, $index)) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `$table` ADD INDEX `$index` ($columns)"
                );
                return false === $res->error ? true : (string)$db->error;
            };
        };
        return [
            $add('bundleItems', 'biItemType', '`biItemID`, `biType`'),
            $add('scheduledTasks', 'stGroupHostID', '`stGroupHostID`, `stIsGroup`'),
        ];
    },
];
