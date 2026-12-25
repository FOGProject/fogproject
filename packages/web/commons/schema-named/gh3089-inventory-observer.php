<?php

return [
    'id' => 'gh3089-inventory-observer',
    'requires' => ['gh3089-remote-apply'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $steps = [];
        $columns = (require dirname(__DIR__) . '/schema-expected.php')['tables']['inventory']['columns'];
        foreach (['iObserverServerID', 'iObservation'] as $column) {
            $steps[] = static function () use ($db, $column, $columns) {
                $present = $db->link()->prepare(
                    "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory' AND COLUMN_NAME=?"
                );
                $present->execute([$column]);
                $exists = (bool)$present->fetchColumn();
                $present->closeCursor();
                if ($exists) {
                    return true;
                }
                $result = $db->query("ALTER TABLE inventory ADD COLUMN `$column` " . $columns[$column]);
                return false === $result->error ? true : (string)$db->error;
            };
        }
        $steps[] = static function () use ($db) {
            try {
                $db->transaction(static function () use ($db): void {
                    $pdo = $db->link();
                    $pdo->exec(
                        "UPDATE inventory i JOIN peerExportIdentity p ON p.peiSlot=1"
                        . " LEFT JOIN remoteApplyObjects r ON r.raoType='inventory' AND r.raoLocalID=i.iID"
                        . " SET i.iObserverServerID=CASE WHEN r.raoServerID IS NOT NULL AND"
                        . " (i.iObservedAt IS NULL OR JSON_EXTRACT(r.raoApplied,'$.collectedAt') IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(r.raoApplied,'$.collectedAt')) <=>"
                        . " DATE_FORMAT(i.iObservedAt,'%Y-%m-%d %H:%i:%s')) THEN r.raoServerID"
                        . " WHEN i.iObservedAt IS NOT NULL THEN p.peiServerID ELSE '' END"
                        . " WHERE i.iObserverServerID=''"
                    );
                    // A legacy timestamp establishes provenance, not which individual fields were reported.
                    // So ask the agent again, also for a received row: its host can report here too.
                    $pdo->exec(
                        "UPDATE hostFactState f JOIN inventory i ON i.iHostID=f.hfsHostID"
                        . " SET f.hfsHash='' WHERE f.hfsKind='inventory' AND i.iObserverServerID<>''"
                        . " AND i.iObservation IS NULL"
                    );
                });
            } catch (\Exception $error) {
                return $error->getMessage();
            }
            return true;
        };
        return $steps;
    },
];
