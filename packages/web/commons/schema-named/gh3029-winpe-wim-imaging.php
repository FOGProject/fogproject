<?php
// WinPE media for WIM imaging (#3029). A WIM task boots a WinPE media that
// an administrator flagged, because only a media built with the PowerShell
// components can run the FOG script. wpmWimImaging is 0 by default, so no
// media is flagged on upgrade. The step reads information_schema first, so
// a second run changes nothing.
return [
    'id' => 'gh3029-winpe-wim-imaging',
    'requires' => ['gh2914-winpe-media', 'gh3259-snapin-hash-source'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                if (\FOG\Db\DatabaseManager::getColumns('winpeMedia', 'wpmWimImaging')) {
                    return true;
                }
                $res = $db->query(
                    "ALTER TABLE `winpeMedia` "
                    . "ADD COLUMN `wpmWimImaging` tinyint(1) NOT NULL DEFAULT 0"
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
