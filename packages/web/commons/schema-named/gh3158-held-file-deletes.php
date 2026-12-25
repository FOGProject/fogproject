<?php
// Held file deletes (#3158, Phase 3 unit 4). An image or a snapin deleted
// with its files goes to Recently Deleted, and the file delete it queues
// waits there: fileDeleteQueue.fdqHoldDoID names the Recently Deleted entry
// that holds the row, and FOGFileDeleter skips a held row. A restore cancels
// the row. A purge or the retention sweep removes the entry, and the foreign
// key (ON DELETE SET NULL) releases the row, so the files go then. The type
// matches deletedObjects.doID (int(10) unsigned). NULL is "not held", which
// every row written before this step is. Each ALTER reads
// information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3158-held-file-deletes',
    'requires' => [],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                if (\FOG\Db\DatabaseManager::getColumns('fileDeleteQueue', 'fdqHoldDoID')) {
                    return true;
                }
                $res = $db->query(
                    'ALTER TABLE `fileDeleteQueue` '
                    . 'ADD COLUMN `fdqHoldDoID` int(10) unsigned DEFAULT NULL'
                );
                return false === $res->error ? true : (string)$db->error;
            },
            static function () use ($db) {
                $res = $db->query(
                    'SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` '
                    . 'WHERE `CONSTRAINT_SCHEMA` = DATABASE() '
                    . "AND `TABLE_NAME` = 'fileDeleteQueue' "
                    . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                    . "AND `CONSTRAINT_NAME` = 'fk_fileDeleteQueue_fdqHoldDoID'"
                );
                if (0 < (int)$res->fetch()->get('c')) {
                    return true;
                }
                // The key also makes the index of the same name.
                $res = $db->query(
                    'ALTER TABLE `fileDeleteQueue` '
                    . 'ADD CONSTRAINT `fk_fileDeleteQueue_fdqHoldDoID` '
                    . 'FOREIGN KEY (`fdqHoldDoID`) '
                    . 'REFERENCES `deletedObjects` (`doID`) ON DELETE SET NULL'
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
