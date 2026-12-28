<?php
/**
 * A hardware model rule may have several conditions, and all of them must
 * match (#3828).
 *
 * The first condition stays in hwrSource, hwrMode and hwrPattern.
 * hwrConditions holds the others as a JSON list, NULL for none.
 * hwrConditionsKey is the SHA-256 of that list, '' for none. It has a default,
 * because gh3584-retire-capone inserts rules by SQL and names neither column.
 *
 * The unique key takes hwrConditionsKey as its last column, so two rules may
 * have the same first condition and different others. One ALTER TABLE drops
 * the old key and adds the new one, so the table always has one of them. A
 * stored rule has '' there, so no two rules can clash.
 */
return [
    'id' => 'gh3828-rule-conditions',
    'requires' => ['gh3829-hardware-rule-order'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $alter = static function (string $change) use ($db) {
            $res = $db->query('ALTER TABLE `hardwareModelRules` ' . $change);
            return false === $res->error ? true : (string)$db->error;
        };
        // The reconcile at step 290 may have added a column.
        $add = static function (string $column, string $type) use ($alter) {
            return static function () use ($alter, $column, $type) {
                if (\FOG\Db\DatabaseManager::getColumns('hardwareModelRules', $column) > 0) {
                    return true;
                }
                return $alter("ADD COLUMN `$column` $type");
            };
        };
        return [
            $add('hwrConditions', 'text NULL DEFAULT NULL'),
            $add('hwrConditionsKey', "varchar(64) NOT NULL DEFAULT ''"),
            static function () use ($db, $alter) {
                $res = $db->query(
                    'SELECT `COLUMN_NAME` AS `name` FROM `information_schema`.`STATISTICS` '
                    . 'WHERE `TABLE_SCHEMA` = DATABASE() '
                    . "AND `TABLE_NAME` = 'hardwareModelRules' "
                    . "AND `INDEX_NAME` = 'hwrRule' ORDER BY `SEQ_IN_INDEX`"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                $has = array_column(
                    (array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get(),
                    'name'
                );
                $want = [
                    'hwrManufacturerID', 'hwrSource', 'hwrMode', 'hwrPattern',
                    'hwrConditionsKey'
                ];
                if ($want === $has) {
                    return true;
                }
                return $alter(
                    ($has ? 'DROP INDEX `hwrRule`, ' : '')
                    . 'ADD UNIQUE KEY `hwrRule` (`' . implode('`, `', $want) . '`)'
                );
            },
        ];
    },
];
