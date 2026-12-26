<?php
// Classify old rows once, after the export origin columns are present.
return [
    'id' => 'gh3089-peer-export-origins',
    'requires' => ['gh3089-peer-export'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                try {
                    $db->transaction(static function () use ($db) {
                        $pdo = $db->link();
                        $retention = $pdo->query(
                            "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_AUDIT_RETENTION_DAYS'"
                        )->fetchAll(\PDO::FETCH_COLUMN);
                        $swept = $pdo->query(
                            "SELECT 1 FROM auditLog WHERE alType = 'audit.retention.sweep'"
                            . " AND alSubjectType = 'auditlog' AND alAffectedCount > 0 LIMIT 1"
                        )->fetchColumn();
                        $complete = ['0'] === $retention && false === $swept;
                        // Gaps or a high-water mark beyond the last visible row
                        // mean the log cannot establish a negative. This also
                        // conservatively covers rollbacks that consumed an ID.
                        foreach (['auditLog' => 'alID', 'auditChange' => 'acID'] as $table => $id) {
                            if (!$complete) {
                                break;
                            }
                            $row = $pdo->query(
                                "SELECT COUNT(*) AS n, COALESCE(MAX(`$id`), 0) AS lastId FROM `$table`"
                            )->fetch(\PDO::FETCH_ASSOC);
                            $next = $pdo->query(
                                'SELECT AUTO_INCREMENT FROM information_schema.TABLES'
                                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
                            )->fetchColumn();
                            $complete = (int)$row['n'] > 0 && (int)$row['n'] === (int)$row['lastId']
                                && (int)$next === (int)$row['lastId'] + 1;
                        }
                        foreach (['host' => 'hosts', 'group' => 'groups'] as $type => $table) {
                            $column = $type . 'ExportOrigin';
                            $id = $type . 'ID';
                            $pdo->exec(
                                "UPDATE `$table` AS item INNER JOIN `auditChange` AS changeRow"
                                . " ON changeRow.acSubjectID = item.`$id` AND changeRow.acSubjectType = '$type'"
                                . ' INNER JOIN auditLog AS event ON event.alID = changeRow.acAuditID'
                                . " SET item.`$column` = 'imported'"
                                . " WHERE item.`$column` = 'unknown' AND event.alType = 'access.page'"
                                . " AND event.alPermission = 'remoteserver.edit' AND event.alSubjectType = 'remoteserver'"
                                . " AND changeRow.acField = 'name' AND changeRow.acOldValue = '' AND changeRow.acNewValue <> ''"
                            );
                            if ($complete) {
                                $pdo->exec("UPDATE `$table` SET `$column` = 'local' WHERE `$column` = 'unknown'");
                            }
                        }
                    });
                    return true;
                } catch (\Exception $e) {
                    return $e->getMessage();
                }
            },
        ];
    },
];
