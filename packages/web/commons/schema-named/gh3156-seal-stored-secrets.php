<?php
/**
 * Seal the stored credentials (#3156).
 *
 * 1. Widen hosts.hostADPass, nfsGroupMembers.ngmPass and
 *    nfsGroupMembers.ngmKey from varchar(250) to TEXT. A sealed value is
 *    "fogsec1:" and two hex strings, so it is longer than the plain value.
 *    Each column is read from information_schema first. A column that is
 *    already a TEXT type is left alone, so a second run changes nothing.
 *    The empty default stays, written the way Schema::createTable() writes
 *    it (Schema::emptyDefaultFor()).
 * 2. Seal every plain stored secret (StoredSecret::sweep()). The sweep runs
 *    after the ALTER statements, because a statement list runs in order.
 *    It returns true in every case: a missing or wrong stored.key seals
 *    nothing and logs one line. A failed step would lock the UI. The
 *    dashboard warns instead, and the sweep that ends every schema deploy
 *    seals the values once the key is back.
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
return [
    'id' => 'gh3156-seal-stored-secrets',
    'requires' => ['gh3169-hash-api-tokens'],
    'run' => function (): array {
        $db = \FOG\Db\DatabaseManager::getDB();
        $statements = [];
        $columns = [
            ['hosts', 'hostADPass'],
            ['nfsGroupMembers', 'ngmPass'],
            ['nfsGroupMembers', 'ngmKey'],
        ];
        foreach ($columns as $column) {
            $res = $db->query(
                'SELECT `DATA_TYPE` AS `dataType` '
                . 'FROM `information_schema`.`COLUMNS` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '
                . $db->escape($column[0])
                . ' AND `COLUMN_NAME` = ' . $db->escape($column[1])
            );
            $type = strtolower((string)$res->fetch()->get('dataType'));
            // No row: the table does not have the column, nothing to widen.
            if ('' === $type || false !== strpos($type, 'text')) {
                continue;
            }
            $default = \FOG\Items\Schema::emptyDefaultFor('text');
            $statements[] = sprintf(
                'ALTER TABLE `%s` MODIFY `%s` TEXT NOT NULL%s',
                $column[0],
                $column[1],
                null === $default ? '' : ' DEFAULT ' . $default
            );
        }
        $statements[] = function () {
            try {
                \FOG\Util\StoredSecret::sweep(
                    \FOG\Db\DatabaseManager::getLink()
                );
            } catch (\Throwable $e) {
                error_log('Stored secrets were not sealed: ' . $e->getMessage());
            }
            return true;
        };
        return $statements;
    },
];
