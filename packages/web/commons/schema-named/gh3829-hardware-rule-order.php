<?php
/**
 * The order of the hardware model rules (#3829). FOG tries the rules in this
 * order and stops at the first match.
 *
 * hwrOrder NULL is "after every rule with a number, by hwrID". A rule that
 * SQL inserts, as gh3584-retire-capone does, has NULL. So this step runs after
 * that one.
 *
 * The rules that exist are numbered as FOG ranked them before: a named
 * manufacturer before any manufacturer, then Equals before the other modes,
 * then hwrID. So a machine that has a model today gets the same model. A
 * machine that matched two models at one level had none, and now gets the
 * first.
 *
 * They are numbered once: when a rule has a number, a user may have set the
 * order, so nothing changes. All numbers are one transaction, so a step that
 * was interrupted starts again.
 */
return [
    'id' => 'gh3829-hardware-rule-order',
    'requires' => ['gh3584-retire-capone'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                // The reconcile at step 290 may have added the column.
                if (\FOG\Db\DatabaseManager::getColumns('hardwareModelRules', 'hwrOrder') > 0) {
                    return true;
                }
                $res = $db->query(
                    'ALTER TABLE `hardwareModelRules` '
                    . 'ADD COLUMN `hwrOrder` int(11) NULL DEFAULT NULL'
                );
                return false === $res->error ? true : (string)$db->error;
            },
            static function () use ($db) {
                try {
                    $db->retryTransaction(
                        static function () use ($db): void {
                            $rows = (array)$db->query(
                                'SELECT `hwrID`, `hwrOrder` FROM `hardwareModelRules` '
                                . 'ORDER BY `hwrManufacturerID` IS NULL, '
                                . "`hwrMode` <> 'exact', `hwrID` FOR UPDATE"
                            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                            foreach ($rows as $row) {
                                if (null !== $row['hwrOrder']) {
                                    return;
                                }
                            }
                            foreach (array_values($rows) as $i => $row) {
                                $db->query(
                                    'UPDATE `hardwareModelRules` SET `hwrOrder` = :order WHERE `hwrID` = :id',
                                    [],
                                    [':order' => $i + 1, ':id' => (int)$row['hwrID']]
                                );
                            }
                        }
                    );
                } catch (\Throwable $e) {
                    return $e->getMessage();
                }
                return true;
            },
        ];
    },
];
