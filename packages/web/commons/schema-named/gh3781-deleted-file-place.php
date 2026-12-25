<?php
// Where the files of an image or a snapin in Recently Deleted are (#3781).
// A capture must not replace them, and a file delete must not remove them.
// Both read the saved copy for that, and one damaged copy stopped every
// capture. So the path (as the item's own row has it) and the storage group
// IDs (a JSON list) get their own columns. NULL is "not known", also for the
// types that hold no files.
//
// The entries that exist are filled from their copies. When a copy cannot be
// read, the file deletes that the entry holds (#3158) say the path and the
// groups. An entry with neither keeps NULL. Each ALTER reads
// information_schema first and the fill takes only entries with NULL, so a
// second run changes nothing.
return [
    'id' => 'gh3781-deleted-file-place',
    'requires' => ['gh3158-held-file-deletes'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $run = [];
        foreach (['doFilePath', 'doFileGroups'] as $column) {
            if (!\FOG\Db\DatabaseManager::getColumns('deletedObjects', $column)) {
                $run[] = "ALTER TABLE `deletedObjects` ADD COLUMN `$column` text DEFAULT NULL";
            }
        }
        $run[] = static function () use ($db) {
            try {
                $link = $db->link();
                $ids = $link->query(
                    'SELECT `doID` FROM `deletedObjects` WHERE (`doFilePath` IS NULL OR `doFileGroups` IS NULL)'
                    . " AND `doType` IN ('" . implode("','", array_keys(\FOG\Items\RecyclePolicy::HELD_FILES)) . "')"
                )->fetchAll(\PDO::FETCH_COLUMN);
                // One at a time: a copy can be many megabytes.
                $copy = $link->prepare(
                    'SELECT `doType`, IF(JSON_VALID(`doSnapshot`), `doSnapshot`, NULL) AS `doSnapshot`'
                    . ' FROM `deletedObjects` WHERE `doID` = ?'
                );
                $held = $link->prepare(
                    'SELECT `fdqStorageGroupID`, `fdqPathName` FROM `fileDeleteQueue` WHERE `fdqHoldDoID` = ?'
                    . ' ORDER BY `fdqStorageGroupID`'
                );
                $fill = $link->prepare('UPDATE `deletedObjects` SET `doFilePath` = ?, `doFileGroups` = ? WHERE `doID` = ?');
                foreach ($ids as $id) {
                    $copy->execute([$id]);
                    $entry = $copy->fetch(\PDO::FETCH_ASSOC);
                    $copy->closeCursor();
                    // Exact: the column collation matches 'IMAGE' to 'image'.
                    if (!$entry || !isset(\FOG\Items\RecyclePolicy::HELD_FILES[$entry['doType']])) {
                        continue;
                    }
                    $place = \FOG\Items\RecycleBin::filePlace(
                        $entry['doType'],
                        json_decode((string)$entry['doSnapshot'], true)
                    );
                    if (null === $place) {
                        // One row for each storage group, all with one path.
                        // Rows that differ do not say which path is right.
                        $held->execute([$id]);
                        $rows = $held->fetchAll(\PDO::FETCH_KEY_PAIR);
                        if (1 !== count(array_unique($rows))) {
                            continue;
                        }
                        $place = ['path' => reset($rows), 'groups' => array_keys($rows)];
                    }
                    $fill->execute([$place['path'], json_encode($place['groups']), $id]);
                }
                return true;
            } catch (\Exception $e) {
                return $e->getMessage();
            }
        };
        return $run;
    },
];
