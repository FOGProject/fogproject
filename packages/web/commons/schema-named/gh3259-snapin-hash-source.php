<?php
// Snapin hashes on a remote master (#3259). The scanner reads the whole file
// over SFTP, so it stores what it hashed: the mtime and the source. A file
// with the same size, mtime and source is not read again. Both columns are
// empty by default, so the first pass hashes each remote snapin once. The
// step reads information_schema first, so a second run changes nothing.
return [
    'id' => 'gh3259-snapin-hash-source',
    'requires' => ['gh3257-storage-node-external'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $add = static function (string $column, string $definition) use ($db) {
            return static function () use ($db, $column, $definition) {
                if (\FOG\Db\DatabaseManager::getColumns('snapins', $column)) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `snapins` "
                    . "ADD COLUMN `{$column}` {$definition}"
                );
                return false === $res->error ? true : (string)$db->error;
            };
        };
        return [
            $add('sFileMtime', 'bigint(20) NOT NULL DEFAULT 0'),
            $add('sFileSource', "varchar(255) NOT NULL DEFAULT ''"),
        ];
    },
];
