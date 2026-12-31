<?php
/**
 * Named schema steps.
 *
 * PHP version 7.4+
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Db\DatabaseManager;
use FOG\Db\SchemaReconciler;

/*
 * Every schema step after the positional cutoff (FOG_SCHEMA, 570) lives here.
 * Nothing is added to commons/schema.php after step 570, on any branch.
 *
 * WHY. A positional step has only its place in the array for an identity, and
 * schemaVersion.vValue counts them. Two branches that both append a step give
 * the same place to different steps: a database that ran one skips the other
 * after the merge, with no error (#2894). A named step has an ID. The table
 * schemaNamedSteps records the IDs a database has run, and the updater runs
 * every ID in this file that the table does not hold.
 *
 * HOW TO ADD A STEP. Append one element to `steps`, at the end of the list.
 *
 *   [
 *       'id' => 'gh2651-hardware-model',
 *       'requires' => ['gh2892-site-column'],
 *       'run' => function (): array {
 *           return ["ALTER TABLE ..."];
 *       },
 *   ],
 *
 *   - id: lowercase letters, digits and single hyphens. It starts with a
 *     letter and has 64 characters or fewer. Use gh<issue>-<slug>.
 *   - requires: optional. The IDs this step needs. Each one must appear
 *     EARLIER in this list, and the step runs after it. Steps from two
 *     branches must not require each other unless the required step has
 *     already merged.
 *   - run: a Closure that returns a list of statements, like one positional
 *     step. A statement is a SQL string or a callable. A callable returns
 *     true, or an error string. The Closure is called when the step runs, so
 *     it can read the database first.
 *
 * A step must guard itself: it must succeed whether or not a step from
 * another branch has run, and a second run must change nothing. Write
 * CREATE TABLE IF NOT EXISTS, INSERT IGNORE, and a check of
 * information_schema before an ALTER. A guard reads before it writes: it
 * never relies on an error such as a duplicate column to mean "already done".
 * tests/schema-named-self-guard-db.test.php enforces this.
 *
 * The list is in run order. Add a step at the end. Never reorder, rename or
 * remove one: a database records the ID.
 */
// Both #3053 steps use the same guard. A recorded original ID skips that
// step entirely, so the repair also needs its own ID.
$ensureRegistrationPendingColumn = static function ($db) {
    $result = $db->query(
        "SELECT COLUMN_TYPE AS columnType FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hosts' "
        . "AND COLUMN_NAME = 'hostSbRegistrationPending'"
    );
    if (false !== $result->error) {
        return (string) $db->error;
    }
    $columnType = $result->fetch()->get('columnType');
    $type = is_string($columnType) ? strtolower($columnType) : '';
    if ($type === 'varchar(85)') {
        return true;
    }
    if ($type === '') {
        $operation = 'ADD COLUMN';
    } elseif (in_array($type, ['timestamp', 'tinyint(1)'], true)) {
        // Old drafts stored only a deadline or a flag. Their converted text
        // cannot match the new deadline:hash format or authorize a report.
        $operation = 'MODIFY COLUMN';
    } else {
        return _('Unexpected Secure Boot registration pending column type');
    }
    $result = $db->query(
        'ALTER TABLE hosts ' . $operation . ' hostSbRegistrationPending varchar(85) NULL DEFAULT NULL'
    );
    return false === $result->error ? true : (string) $db->error;
};

return [
    'steps' => [
        [
            // Hardware models (#2651, ADR 0056). The hosts columns and the
            // hosts key are each guarded on their own, as steps 312, 314,
            // 360, 555 and 565 are: an install that crossed between branches
            // may already carry them. The guards read information_schema in
            // the closure, so they see the database at step time.
            'id' => 'gh2651-hardware-models',
            'run' => function (): array {
                $hasColumn = static function (string $column): bool {
                    return (bool)DatabaseManager::getColumns('hosts', $column);
                };
                $step = [
                    // A manufacturer, by the name its SMBIOS sysman string
                    // reports. The name is unique. Every rule names one
                    // manufacturer (ADR 0056 D3). The key on the name is the
                    // unique key. The foreign keys that name this table are
                    // declared in commons/schema-constraints.php (group 23).
                    "CREATE TABLE IF NOT EXISTS `hardwareManufacturers` ( "
                    . "`hwfID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`hwfName` varchar(250) NOT NULL, "
                    . "`hwfCreatedTime` timestamp NOT NULL DEFAULT current_timestamp(), "
                    . "`hwfCreatedBy` varchar(50) NOT NULL DEFAULT '', "
                    . "PRIMARY KEY (`hwfID`), "
                    . "UNIQUE KEY `hwfName` (`hwfName`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    // Another spelling of a manufacturer name. hwaAlias is
                    // stored in the normalized form
                    // (HardwareModelMatcher::normalize()), so the unique key
                    // refuses two spellings that match the same sysman
                    // string.
                    "CREATE TABLE IF NOT EXISTS `hardwareManufacturerAliases` ( "
                    . "`hwaID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`hwaManufacturerID` int(11) NOT NULL, "
                    . "`hwaAlias` varchar(250) NOT NULL, "
                    . "PRIMARY KEY (`hwaID`), "
                    . "UNIQUE KEY `hwaAlias` (`hwaAlias`), "
                    . "KEY `hwaManufacturerID` (`hwaManufacturerID`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    // A hardware model: a name an administrator gives to a
                    // kind of machine.
                    "CREATE TABLE IF NOT EXISTS `hardwareModels` ( "
                    . "`hwmID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`hwmName` varchar(250) NOT NULL, "
                    . "`hwmDescription` longtext NOT NULL DEFAULT '', "
                    . "`hwmCreatedTime` timestamp NOT NULL DEFAULT current_timestamp(), "
                    . "`hwmCreatedBy` varchar(50) NOT NULL DEFAULT '', "
                    . "PRIMARY KEY (`hwmID`), "
                    . "UNIQUE KEY `hwmName` (`hwmName`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    // A rule: one literal pattern on one SMBIOS source of one
                    // manufacturer names one model. hwrSource and hwrMode are
                    // varchar, not enum: an enum stores an index, and an
                    // ALTER can invert it. The values are fixed in
                    // HardwareModelRule. hwrPattern is stored in the
                    // normalized form, a bare literal with no wildcard
                    // character. The unique key keeps one rule for one
                    // pattern.
                    "CREATE TABLE IF NOT EXISTS `hardwareModelRules` ( "
                    . "`hwrID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`hwrModelID` int(11) NOT NULL, "
                    . "`hwrManufacturerID` int(11) NOT NULL, "
                    . "`hwrSource` varchar(20) NOT NULL, "
                    . "`hwrMode` varchar(10) NOT NULL, "
                    . "`hwrPattern` varchar(250) NOT NULL, "
                    . "PRIMARY KEY (`hwrID`), "
                    . "UNIQUE KEY `hwrRule` (`hwrManufacturerID`,`hwrSource`,`hwrMode`,`hwrPattern`), "
                    . "KEY `hwrModelID` (`hwrModelID`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                ];
                // The model of a host. NULL is no model. The explicit DEFAULT
                // NULL keeps a later ALTER from re-deriving a default for it.
                // The key is for the foreign key on this column (group 23).
                if (!$hasColumn('hostHardwareModelID')) {
                    $step[] = "ALTER TABLE `hosts` "
                        . "ADD COLUMN `hostHardwareModelID` int(11) NULL DEFAULT NULL";
                }
                // The key on its own, as step 455 does for step 416's key. On
                // a 1.5 upgrade the reconcile at step 290 adds the column from
                // the manifest first, with no key, so a combined ALTER is
                // skipped and the key is lost. The key is added only when it
                // is missing.
                if (!DatabaseManager::hasIndex('hosts', 'hostHardwareModelID')) {
                    $step[] = "ALTER TABLE `hosts` ADD KEY `hostHardwareModelID` (`hostHardwareModelID`)";
                }
                // The flag is set when a person chose the model (or chose
                // none). Inventory never changes the model of such a host.
                if (!$hasColumn('hostHardwareModelManual')) {
                    $step[] = "ALTER TABLE `hosts` "
                        . "ADD COLUMN `hostHardwareModelManual` tinyint(1) NOT NULL DEFAULT 0";
                }
                return $step;
            },
        ],
        [
            // The firmware policy of a hardware model (#2651 unit 2, ADR
            // 0057). '' means use the global setting. The column is varchar,
            // not enum: an ALTER can invert an enum index. The guard reads
            // the column first, because the reconcile at step 290 may have
            // added it from the manifest.
            'id' => 'gh2651-model-firmware-policy',
            'requires' => ['gh2651-hardware-models'],
            'run' => function (): array {
                if (DatabaseManager::getColumns('hardwareModels', 'hwmFirmwarePolicy')) {
                    return [];
                }
                return [
                    "ALTER TABLE `hardwareModels` "
                    . "ADD COLUMN `hwmFirmwarePolicy` varchar(20) NOT NULL DEFAULT ''",
                ];
            },
        ],
        [
            // #2892: a multicast session can run on a site node.
            //
            // msNodeID  the site node that sends the session. NULL keeps
            //           today's behavior: the group master sends it.
            // msParentID the session this one was split from, for the
            //           clients of one site. NULL for an ordinary session.
            //
            // Both are nullable foreign keys, ON DELETE SET NULL (the same
            // rule as msSenderNode): a deleted node or parent must not take
            // the session with it. The unique key allows one child for each
            // (parent, site node). Every ALTER reads information_schema
            // first (DatabaseManager for a column or an index, a direct query
            // for the foreign key), so a second run changes nothing.
            'id' => 'gh2892-multicast-site-node',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                // True when the information_schema query finds a row. Only
                // the foreign key uses it: a column and an index have
                // DatabaseManager::getColumns() and hasIndex().
                $exists = static function (string $sql) use ($db): bool {
                    $res = $db->query($sql);
                    return 0 < (int)$res->fetch()->get('c');
                };
                // Run one ALTER and return true, or the error text.
                $alter = static function (string $sql) use ($db) {
                    $res = $db->query($sql);
                    return false === $res->error ? true : (string)$db->error;
                };
                $addColumn = static function (string $column) use ($alter) {
                    return static function () use ($column, $alter) {
                        if (DatabaseManager::getColumns('multicastSessions', $column)) {
                            return true;
                        }
                        return $alter(
                            "ALTER TABLE `multicastSessions` "
                            . "ADD COLUMN `$column` INT(11) NULL DEFAULT NULL"
                        );
                    };
                };
                $addForeignKey = static function (string $column, string $parent, string $pcolumn) use ($exists, $alter) {
                    return static function () use ($column, $parent, $pcolumn, $exists, $alter) {
                        $name = "fk_multicastSessions_$column";
                        if ($exists(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'multicastSessions' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = '$name'"
                        )) {
                            return true;
                        }
                        return $alter(
                            "ALTER TABLE `multicastSessions` "
                            . "ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) "
                            . "REFERENCES `$parent` (`$pcolumn`) ON DELETE SET NULL"
                        );
                    };
                };
                return [
                    $addColumn('msNodeID'),
                    $addColumn('msParentID'),
                    function () use ($alter) {
                        if (DatabaseManager::hasIndex(
                            'multicastSessions',
                            'uq_multicastSessions_parent_node'
                        )) {
                            return true;
                        }
                        return $alter(
                            "ALTER TABLE `multicastSessions` "
                            . "ADD UNIQUE KEY `uq_multicastSessions_parent_node` "
                            . "(`msParentID`, `msNodeID`)"
                        );
                    },
                    $addForeignKey('msNodeID', 'nfsGroupMembers', 'ngmID'),
                    $addForeignKey('msParentID', 'multicastSessions', 'msID'),
                ];
            },
        ],
        [
            // #2892 phase 2: a scope can serve the FOS kernel and init from a
            // site node.
            //
            // networkScopes.nsBootFiles  the switch. 0 (the default) keeps
            //           every client on the master's files.
            // bootFileNodes  what the master has proven about one boot file
            //           on one node: the SHA-256 the node served, whether it
            //           served the same bytes over http and over https, the
            //           TLS pin the https check passed with (bfnTlsPin), and
            //           when the master checked. Only the master writes it.
            //
            // The foreign key makes a deleted node take its rows with it.
            // Every ALTER reads information_schema first (DatabaseManager
            // for the column, a direct query for the foreign key), and the
            // table is CREATE TABLE IF NOT EXISTS, so a second run changes
            // nothing.
            'id' => 'gh2892-site-boot-files',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('networkScopes', 'nsBootFiles')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `networkScopes` "
                            . "ADD COLUMN `nsBootFiles` tinyint(1) NOT NULL DEFAULT 0"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    "CREATE TABLE IF NOT EXISTS `bootFileNodes` ("
                    . "`bfnID` int(10) unsigned NOT NULL AUTO_INCREMENT, "
                    . "`bfnNodeID` int(11) NOT NULL, "
                    . "`bfnName` varchar(191) NOT NULL DEFAULT '', "
                    . "`bfnSHA256` char(64) NOT NULL DEFAULT '', "
                    . "`bfnHttp` tinyint(1) NOT NULL DEFAULT 0, "
                    . "`bfnHttps` tinyint(1) NOT NULL DEFAULT 0, "
                    . "`bfnETagHttp` varchar(128) NOT NULL DEFAULT '', "
                    . "`bfnETagHttps` varchar(128) NOT NULL DEFAULT '', "
                    . "`bfnTlsPin` varchar(128) NOT NULL DEFAULT '', "
                    . "`bfnCheckedAt` datetime DEFAULT NULL, "
                    . "PRIMARY KEY (`bfnID`), "
                    . "UNIQUE KEY `bfnNodeName` (`bfnNodeID`,`bfnName`), "
                    . "KEY `bfnName` (`bfnName`)"
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 "
                    . "COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    function () use ($db) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'bootFileNodes' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = 'fk_bootFileNodes_bfnNodeID'"
                        );
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `bootFileNodes` "
                            . "ADD CONSTRAINT `fk_bootFileNodes_bfnNodeID` "
                            . "FOREIGN KEY (`bfnNodeID`) "
                            . "REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // WinPE boot media (#2914). One row names one set of three
            // files: a BCD store, boot.sdi and boot.wim. The files live
            // outside the database, under <FOG_BASE_DIR>/winpe/<wpmID>/ with
            // fixed names (WinpeStore). For each file the row holds the
            // SHA-256 and the size of the bytes the upload stored. Both stay
            // empty (and 0) until all three files are in place, so a row
            // with an empty hash is incomplete and never usable
            // (WinpeMedia::isComplete()). The name is unique. The table has
            // no foreign key: the menu entry that points at it comes in a
            // later step. CREATE TABLE IF NOT EXISTS makes a second run
            // change nothing.
            'id' => 'gh2914-winpe-media',
            'run' => function (): array {
                return [
                    "CREATE TABLE IF NOT EXISTS `winpeMedia` ( "
                    . "`wpmID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`wpmName` varchar(250) NOT NULL, "
                    . "`wpmDescription` longtext NOT NULL DEFAULT '', "
                    . "`wpmBcdSHA256` char(64) NOT NULL DEFAULT '', "
                    . "`wpmBcdSize` bigint(20) NOT NULL DEFAULT 0, "
                    . "`wpmSdiSHA256` char(64) NOT NULL DEFAULT '', "
                    . "`wpmSdiSize` bigint(20) NOT NULL DEFAULT 0, "
                    . "`wpmWimSHA256` char(64) NOT NULL DEFAULT '', "
                    . "`wpmWimSize` bigint(20) NOT NULL DEFAULT 0, "
                    . "`wpmCreatedTime` timestamp NOT NULL DEFAULT current_timestamp(), "
                    . "`wpmCreatedBy` varchar(50) NOT NULL DEFAULT '', "
                    . "PRIMARY KEY (`wpmID`), "
                    . "UNIQUE KEY `wpmName` (`wpmName`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                ];
            },
        ],
        [
            // A WinPE menu entry (#2914). pxeMenu.pxeWinpeID names the media
            // an entry boots through wimboot. NULL (the default) is any other
            // entry. The type matches winpeMedia.wpmID exactly (int(11),
            // signed). The foreign key is ON DELETE RESTRICT: media that an
            // entry boots cannot be deleted, so the entry never turns into
            // a plain entry that boots FOS. Every ALTER
            // reads information_schema first (DatabaseManager for the
            // column, a direct query for the key), so a second run changes
            // nothing, and the reconcile at step 290 may have added the
            // column from the manifest already.
            'id' => 'gh2914-pxemenu-winpe',
            'requires' => ['gh2914-winpe-media'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('pxeMenu', 'pxeWinpeID')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `pxeMenu` "
                            . "ADD COLUMN `pxeWinpeID` int(11) NULL DEFAULT NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'pxeMenu' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = 'fk_pxeMenu_pxeWinpeID'"
                        );
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `pxeMenu` "
                            . "ADD CONSTRAINT `fk_pxeMenu_pxeWinpeID` "
                            . "FOREIGN KEY (`pxeWinpeID`) "
                            . "REFERENCES `winpeMedia` (`wpmID`) ON DELETE RESTRICT"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The site scope a host is pinned to (#2959).
            // hosts.hostSiteScopeID names the network scope whose site nodes
            // serve the host. NULL (the default) uses the host's address, as
            // before. The type matches networkScopes.nsID (int(10) unsigned).
            // The foreign key is ON DELETE SET NULL: a deleted scope clears
            // the pin and the host stays. No data is written, so no host
            // changes on upgrade. Every ALTER reads information_schema first,
            // so a second run changes nothing. The key has its own guard: on
            // a 1.5 upgrade the reconcile at step 290 adds the column from
            // the manifest with no key.
            'id' => 'gh2959-host-site-scope',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('hosts', 'hostSiteScopeID')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `hosts` "
                            . "ADD COLUMN `hostSiteScopeID` int(10) unsigned NULL DEFAULT NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        if (DatabaseManager::hasIndex('hosts', 'hostSiteScopeID')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `hosts` ADD KEY `hostSiteScopeID` (`hostSiteScopeID`)"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'hosts' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = 'fk_hosts_hostSiteScopeID'"
                        );
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `hosts` "
                            . "ADD CONSTRAINT `fk_hosts_hostSiteScopeID` "
                            . "FOREIGN KEY (`hostSiteScopeID`) "
                            . "REFERENCES `networkScopes` (`nsID`) ON DELETE SET NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The storage group a site scope takes its nodes from (#2960).
            // networkScopes.nsStorageGroupID names a storage group; the
            // scope then serves the group's enabled nodes, read at each
            // boot. NULL (the default) keeps the explicit node list, or the
            // nodes inside the network, as before. The type matches
            // nfsGroups.ngID (int(11), signed). The foreign key is ON DELETE
            // SET NULL: a deleted group clears the column and the scope
            // stays. No data is written, so no scope changes on upgrade.
            // Every ALTER reads information_schema first, so a second run
            // changes nothing. The key has its own guard: on a 1.5 upgrade
            // the reconcile at step 290 adds the column from the manifest
            // with no key.
            'id' => 'gh2960-scope-storage-group',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('networkScopes', 'nsStorageGroupID')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `networkScopes` "
                            . "ADD COLUMN `nsStorageGroupID` int(11) NULL DEFAULT NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        if (DatabaseManager::hasIndex('networkScopes', 'nsStorageGroupID')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `networkScopes` ADD KEY `nsStorageGroupID` (`nsStorageGroupID`)"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'networkScopes' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = 'fk_networkScopes_nsStorageGroupID'"
                        );
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `networkScopes` "
                            . "ADD CONSTRAINT `fk_networkScopes_nsStorageGroupID` "
                            . "FOREIGN KEY (`nsStorageGroupID`) "
                            . "REFERENCES `nfsGroups` (`ngID`) ON DELETE SET NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The key a storage node signs its reports with (#2974, ADR
            // 0059). nodeIdentities holds one row per node record: the
            // approved public key and its fingerprint (SHA-256 of the DER
            // key, hex), and a pending key that waits for an admin. The
            // fingerprint is NOT unique: several records can share one
            // machine, and so one key (service/nodecert.php already gives
            // every record at an address the same pin). niNodeID is unique:
            // a record holds one approved key. nodeReportNonces holds the
            // nonce of each signed request until its time window is over, so
            // a captured request cannot be sent twice. The fogstorage
            // database user gets no right on either table. Both are
            // CREATE TABLE IF NOT EXISTS and the foreign key reads
            // information_schema first, so a second run changes nothing.
            'id' => 'gh2974-node-identities',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    "CREATE TABLE IF NOT EXISTS `nodeIdentities` ("
                    . "`niID` int(10) unsigned NOT NULL AUTO_INCREMENT, "
                    . "`niNodeID` int(11) NOT NULL, "
                    . "`niPublicKey` text NOT NULL, "
                    . "`niFingerprint` char(64) NOT NULL, "
                    . "`niPendingKey` text DEFAULT NULL, "
                    . "`niPendingFingerprint` char(64) DEFAULT NULL, "
                    . "`niEnrolledAt` datetime NOT NULL DEFAULT current_timestamp(), "
                    . "`niApprovedAt` datetime DEFAULT NULL, "
                    . "PRIMARY KEY (`niID`), "
                    . "UNIQUE KEY `niNodeID` (`niNodeID`), "
                    . "KEY `niFingerprint` (`niFingerprint`)"
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 "
                    . "COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    "CREATE TABLE IF NOT EXISTS `nodeReportNonces` ("
                    . "`nrnNonce` char(64) NOT NULL, "
                    . "`nrnFingerprint` char(64) NOT NULL, "
                    . "`nrnTime` int(10) unsigned NOT NULL, "
                    . "PRIMARY KEY (`nrnNonce`), "
                    . "KEY `nrnTime` (`nrnTime`)"
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 "
                    . "COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    function () use ($db) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLE_CONSTRAINTS` "
                            . "WHERE `CONSTRAINT_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = 'nodeIdentities' "
                            . "AND `CONSTRAINT_TYPE` = 'FOREIGN KEY' "
                            . "AND `CONSTRAINT_NAME` = 'fk_nodeIdentities_niNodeID'"
                        );
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `nodeIdentities` "
                            . "ADD CONSTRAINT `fk_nodeIdentities_niNodeID` "
                            . "FOREIGN KEY (`niNodeID`) "
                            . "REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The group that holds the newest copy of an image (#2961).
            // imageGroupAssoc.igaNewest is 1 (landed) or 2 (landing, until
            // the capture's upload has moved) on the one row whose group got
            // the last capture, 0 everywhere else. 0 for every row means
            // the primary group is the replication source, as before, so
            // no data is written and no image changes on upgrade. The flag
            // lives on the association row, so it clears itself when the
            // image leaves the group, or the group is deleted (the
            // existing CASCADE). The ALTER reads information_schema first,
            // so a second run changes nothing.
            'id' => 'gh2961-image-newest-copy',
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('imageGroupAssoc', 'igaNewest')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `imageGroupAssoc` "
                            . "ADD COLUMN `igaNewest` tinyint(1) NOT NULL DEFAULT 0"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The database time a landing flag (igaNewest = 2) was written
            // (#2961). A 2 older than 15 minutes with no capture pending is
            // a stuck landing: the replicator logs it and the image page
            // offers two actions. NULL for every row, so no data is written
            // and no image changes on upgrade. The ALTER reads
            // information_schema first, so a second run changes nothing.
            'id' => 'gh2961-image-newest-since',
            'run' => function (): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('imageGroupAssoc', 'igaNewestSince')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `imageGroupAssoc` "
                            . "ADD COLUMN `igaNewestSince` datetime DEFAULT NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // Image capture upload over HTTPS (#3028). A node setting
            // (ngmAcceptUpload, 0 by default, so no node changes on
            // upgrade) and the hash of the per-task upload token
            // (taskUploadTokenHash, '' by default). The token has its own
            // column because ContentToken::forTask() clears the read token
            // hash for every capture. Each ALTER reads information_schema
            // first, so a second run changes nothing.
            'id' => 'gh3028-capture-upload',
            'run' => function (): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('nfsGroupMembers', 'ngmAcceptUpload')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `nfsGroupMembers` "
                            . "ADD COLUMN `ngmAcceptUpload` tinyint(1) NOT NULL DEFAULT 0"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                    function () use ($db) {
                        if (DatabaseManager::getColumns('tasks', 'taskUploadTokenHash')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `tasks` "
                            . "ADD COLUMN `taskUploadTokenHash` char(64) NOT NULL DEFAULT ''"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The page that lists deleted iPXE menu items is named Deleted
            // Menu Items now (#3040), so the retention setting's description
            // names it too. The UPDATE matches the exact old text, so it
            // changes nothing on a row that holds any other text, and a
            // second run finds no row to change.
            'id' => 'gh3040-recyclebin-desc-deleted-menu-items',
            'run' => function (): array {
                return [
                    "UPDATE `globalSettings` SET `settingDesc` = "
                    . "'How many days a deleted item stays in Deleted Menu "
                    . "Items before it is removed for good. 0 keeps it until "
                    . "someone deletes it permanently. (Default 30)' "
                    . "WHERE `settingKey` = 'FOG_RECYCLEBIN_RETENTION_DAYS' "
                    . "AND `settingDesc` = 'How many days a deleted item "
                    . "stays in Recently Deleted before it is removed for "
                    . "good. 0 keeps it until someone deletes it "
                    . "permanently. (Default 30)'",
                ];
            },
        ],
        [
            // Group the stock iPXE menu into submenus (#3052): Registration,
            // Imaging, Secure Boot Enrollment and Tools. fog.local,
            // fog.keyreg, fog.advanced and fog.advancedlogin stay on top.
            //
            // The stock values below are literals, because a step is frozen
            // and must not read a class that can change. A row moves only
            // when it is the stock row, byte for byte: description,
            // parameters, arguments and visibility, no default, no hotkey,
            // no WinPE media, top level, not a submenu. An administrator's
            // edit keeps the row on the top menu. A password or a network
            // limit on a row is not a change: both hold at any depth. A
            // registration profile's entry (fog.reg.<slug>) moves the same
            // way, when it is what the profile wrote.
            //
            // A group gets statements only when one of its rows moves.
            // run() reads the rows and plans. Each statement then re-checks
            // when it runs: the submenu is found by name and inserted only
            // when none exists, and a row moves by a compare-and-set UPDATE.
            // So a second updater, a row edited between the read and the
            // write, or a stop partway cannot move a row twice or leave two
            // submenus. The submenu goes in before its items, so a stop
            // leaves a valid tree (at worst an empty submenu, which the boot
            // menu hides), and the next run finishes the work.
            //
            // Each submenu is visible to every host (regMenu 2): the boot
            // menu hides a submenu with nothing visible in it. Registration
            // holds only entries for an unregistered host, so a registered
            // host does not see it. An item order of 20 is left free in
            // Registration, for Replace Existing Host (#3049).
            'id' => 'gh3052-menu-submenus',
            'requires' => ['gh2914-pxemenu-winpe'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                // The login chain and the NIC lines, as the positional steps
                // wrote them.
                $nicTail = 'isset ${netX/mac} && param macboot ${netX/mac} ||';
                for ($nic = 1; $nic <= 7; $nic++) {
                    $nicTail .= "\n" . sprintf(
                        'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac}'
                        . ' || goto bootme',
                        $nic
                    );
                }
                $login = function (string $flags) use ($nicTail): string {
                    return 'login' . "\n"
                        . 'params' . "\n"
                        . 'param mac0 ${net0/mac}' . "\n"
                        . 'param arch ${arch}' . "\n"
                        . 'param username ${username}' . "\n"
                        . 'param password ${password}' . "\n"
                        . $flags . "\n"
                        . $nicTail;
                };
                $pin = function (string $what, string $flag) use ($nicTail): string {
                    return 'echo -n Please enter the ' . $what . ' PIN > ' . "\n"
                        . 'read bootpin' . "\n"
                        . 'params' . "\n"
                        . 'param mac0 ${net0/mac}' . "\n"
                        . 'param arch ${arch}' . "\n"
                        . 'param bootpin ${bootpin}' . "\n"
                        . $flag . "\n"
                        . $nicTail;
                };
                // The stock row of one entry: description, parameters,
                // arguments (null for none), regMenu and order.
                $stock = function (
                    string $desc,
                    string $params,
                    ?string $args,
                    int $regMenu,
                    int $order
                ): array {
                    return [
                        'desc' => $desc,
                        'params' => $params,
                        'args' => $args,
                        'regMenu' => $regMenu,
                        'order' => $order,
                    ];
                };
                $groups = [
                    'registration' => [
                        'name' => 'fog.menu.registration',
                        'desc' => 'Registration',
                        'items' => [
                            'fog.reginput' => $stock(
                                'Perform Full Host Registration and Inventory',
                                '',
                                'mode=manreg',
                                0,
                                10
                            ),
                            'fog.reg' => $stock(
                                'Quick Registration and Inventory',
                                '',
                                'mode=autoreg',
                                0,
                                30
                            ),
                        ],
                    ],
                    'imaging' => [
                        'name' => 'fog.menu.imaging',
                        'desc' => 'Imaging',
                        'items' => [
                            'fog.deployimage' => $stock(
                                'Deploy Image',
                                $login('param qihost 1'),
                                null,
                                2,
                                10
                            ),
                            'fog.deployimagepin' => $stock(
                                'Deploy Image by PIN',
                                $pin('image', 'param imagePinDeploy 1'),
                                null,
                                2,
                                20
                            ),
                            'fog.multijoin' => $stock(
                                'Join Multicast Session',
                                $login('param sessionJoin 1'),
                                null,
                                2,
                                30
                            ),
                            'fog.multijoinpin' => $stock(
                                'Join Multicast Session by PIN',
                                $pin('session', 'param sessionPinJoin 1'),
                                null,
                                2,
                                40
                            ),
                        ],
                    ],
                    'secureboot' => [
                        'name' => 'fog.menu.secureboot',
                        'desc' => 'Secure Boot Enrollment',
                        'items' => [
                            'fog.enrollsecureboot' => $stock(
                                'Enroll Secure Boot Key (MOK attended setup)',
                                '',
                                null,
                                2,
                                10
                            ),
                            'fog.enrollsecurebootunattended' => $stock(
                                'Enroll Secure Boot Key (Unattended - secure '
                                . 'boot in setup mode required)',
                                '',
                                'mode=enrollsb',
                                2,
                                20
                            ),
                        ],
                    ],
                    'tools' => [
                        'name' => 'fog.menu.tools',
                        'desc' => 'Tools',
                        'items' => [
                            'fog.sysinfo' => $stock(
                                'Client System Information (Compatibility)',
                                '',
                                'mode=sysinfo',
                                2,
                                10
                            ),
                            'fog.memtest' => $stock(
                                'Run Memtest86+',
                                '',
                                null,
                                2,
                                20
                            ),
                            'fog.debug' => $stock(
                                'Debug Mode',
                                $login('param debugAccess 1'),
                                'mode=onlydebug',
                                3,
                                30
                            ),
                            'fog.fwinventory' => $stock(
                                'Firmware Inventory',
                                $login('param fwTask 1' . "\n"
                                    . 'param fwtype inventory'),
                                null,
                                1,
                                40
                            ),
                            'fog.fwupdate' => $stock(
                                'Firmware Update',
                                $login('param fwTask 1' . "\n"
                                    . 'param fwtype update'),
                                null,
                                1,
                                50
                            ),
                        ],
                    ],
                ];
                $res = $db->query(
                    "SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, "
                    . "`pxeRegOnly`, `pxeArgs`, `pxeDefault`, "
                    . "CAST(`pxeHotKeyEnable` AS CHAR) AS `hotkey`, "
                    . "`pxeKeySequence`, `pxeParentID`, `pxeSubmenu`, "
                    . "`pxeWinpeID` FROM `pxeMenu`"
                );
                if (false !== $res->error) {
                    $error = (string)$db->error;
                    return [
                        function () use ($error) {
                            return $error;
                        },
                    ];
                }
                $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                $byName = [];
                $byID = [];
                foreach ((array)$rows as $row) {
                    $byName[(string)$row['pxeName']][] = $row;
                    $byID[(int)$row['pxeID']] = $row;
                }
                // Whether a row is the stock row: every value that decides
                // what the entry does, and nothing an admin may set by the
                // menu's own controls (a password, a network limit, order).
                // The parameters are compared with every CR removed: the edit
                // form posted them with CRLF line ends (#3054), so a row an
                // administrator only gave a password or a network limit
                // holds the same lines with another line end.
                $unchanged = function (
                    array $row,
                    array $stock
                ): bool {
                    return (string)$row['pxeDesc'] === $stock['desc']
                        && str_replace("\r", '', (string)$row['pxeParams'])
                            === $stock['params']
                        && (null === $stock['args']
                            ? null === $row['pxeArgs']
                            : (string)$row['pxeArgs'] === $stock['args']
                                && null !== $row['pxeArgs'])
                        && (int)$row['pxeRegOnly'] === $stock['regMenu']
                        && 0 === (int)$row['pxeDefault']
                        && '0' === (string)$row['hotkey']
                        && '' === (string)$row['pxeKeySequence']
                        && (null === $row['pxeParentID']
                            || 0 === (int)$row['pxeParentID'])
                        && 0 === (int)$row['pxeSubmenu']
                        && null === $row['pxeWinpeID'];
                };
                // A submenu row that is already there, and may be reused.
                $usableSubmenu = function (array $row, array $group): bool {
                    return 1 === (int)$row['pxeSubmenu']
                        && (null === $row['pxeParentID']
                            || 0 === (int)$row['pxeParentID'])
                        && null === $row['pxeWinpeID']
                        && (string)$row['pxeDesc'] === $group['desc']
                        && 2 === (int)$row['pxeRegOnly'];
                };
                // Whether a row with a submenu's name blocks the group: more
                // than one, or one that cannot be reused, is an
                // administrator's. No second row is made and nothing moves.
                $blocked = function (array $there, array $group) use ($usableSubmenu): bool {
                    return count($there) > 1
                        || (1 === count($there)
                            && !$usableSubmenu($there[0], $group));
                };
                // A read that fails fails the step: it must never plan no
                // moves and be recorded as run.
                $failWith = function () use ($db): array {
                    $error = (string)$db->error;
                    return [
                        function () use ($error) {
                            return $error;
                        },
                    ];
                };
                // The registration profiles' entries: each profile names the
                // entry it owns by id.
                $res = $db->query(
                    "SELECT COUNT(*) AS `c` FROM `information_schema`.`TABLES` "
                    . "WHERE `TABLE_SCHEMA` = DATABASE() "
                    . "AND `TABLE_NAME` = 'regProfiles'"
                );
                if (false !== $res->error) {
                    return $failWith();
                }
                $profiles = [];
                if (0 < (int)$res->fetch()->get('c')) {
                    $res = $db->query(
                        "SELECT `rpName`, `rpSlug`, `rpEnabled`, `rpMenuID` "
                        . "FROM `regProfiles` WHERE `rpMenuID` IS NOT NULL"
                    );
                    if (false !== $res->error) {
                        return $failWith();
                    }
                    $profiles = (array)$res->fetch(
                        \PDO::FETCH_ASSOC,
                        'fetch_all'
                    )->get();
                }
                $ids = [];
                $statements = [];
                foreach ($groups as $key => $group) {
                    $moves = [];
                    $there = $byName[$group['name']] ?? [];
                    $quickRegMoves = false;
                    foreach ($group['items'] as $name => $item) {
                        $found = $byName[$name] ?? [];
                        if (1 === count($found)
                            && $unchanged($found[0], $item)
                        ) {
                            $moves[] = [(int)$found[0]['pxeID'], $item];
                            $quickRegMoves = $quickRegMoves || 'fog.reg' === $name;
                        }
                    }
                    if ('registration' === $key) {
                        // The profile entries follow fog.reg: they move when
                        // it moves in this run, or when it is already in the
                        // Registration submenu this step owns. If it stays
                        // (edited, renamed, or in an administrator's
                        // submenu), they stay.
                        $quickReg = $byName['fog.reg'] ?? [];
                        $follows = $quickRegMoves
                            || (1 === count($quickReg)
                                && 1 === count($there)
                                && !$blocked($there, $group)
                                && (int)$quickReg[0]['pxeParentID']
                                    === (int)$there[0]['pxeID']);
                        foreach ($follows ? $profiles : [] as $profile) {
                            $row = $byID[(int)$profile['rpMenuID']] ?? null;
                            $item = $stock(
                                'Register: ' . $profile['rpName'],
                                '',
                                'mode=autoreg regprofile=' . $profile['rpSlug'],
                                (int)$profile['rpEnabled'] ? 0 : 7,
                                31
                            );
                            if (null !== $row
                                && 'fog.reg.' . $profile['rpSlug']
                                    === (string)$row['pxeName']
                                && $unchanged($row, $item)
                            ) {
                                // Third element: a profile entry, which
                                // moves only once fog.reg is in the submenu.
                                $moves[] = [(int)$row['pxeID'], $item, true];
                            }
                        }
                    }
                    if ([] === $moves || $blocked($there, $group)) {
                        continue;
                    }
                    $statements[] = function () use ($db, $group, $key, &$ids, $blocked) {
                        $res = $db->query(
                            "SELECT `pxeID`, `pxeDesc`, `pxeRegOnly`, "
                            . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID` "
                            . "FROM `pxeMenu` WHERE BINARY `pxeName` = :name",
                            [],
                            [':name' => $group['name']]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $there = (array)$res->fetch(
                            \PDO::FETCH_ASSOC,
                            'fetch_all'
                        )->get();
                        if ($blocked($there, $group)) {
                            $ids[$key] = null;
                            return true;
                        }
                        if (1 === count($there)) {
                            $ids[$key] = (int)$there[0]['pxeID'];
                            return true;
                        }
                        $res = $db->query(
                            "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                            . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                            . "`pxeDefault`, `pxeHotKeyEnable`, "
                            . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                            . "`pxeSubmenu`, `pxeWinpeID`) VALUES "
                            . "(:name, :desc, '', 2, NULL, 0, '0', '', 1, "
                            . "NULL, 1, NULL)",
                            [],
                            [':name' => $group['name'], ':desc' => $group['desc']]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $ids[$key] = $db->insertId();
                        return true;
                    };
                    foreach ($moves as $move) {
                        $statements[] = function () use ($db, $key, $move, &$ids) {
                            if (empty($ids[$key])) {
                                return true;
                            }
                            $item = $move[1];
                            if (!empty($move[2])) {
                                // A profile entry follows fog.reg. The plan
                                // saw fog.reg move, but an edit between the
                                // plan and fog.reg's own compare-and-set can
                                // have kept it on top. Re-read where it is.
                                $res = $db->query(
                                    "SELECT `pxeParentID` FROM `pxeMenu` "
                                    . "WHERE BINARY `pxeName` = 'fog.reg'",
                                    []
                                );
                                if (false !== $res->error) {
                                    return (string)$db->error;
                                }
                                $quickReg = (array)$res->fetch(
                                    \PDO::FETCH_ASSOC,
                                    'fetch_all'
                                )->get();
                                if (1 !== count($quickReg)
                                    || (int)$quickReg[0]['pxeParentID'] !== (int)$ids[$key]
                                ) {
                                    return true;
                                }
                            }
                            $params = [
                                ':sub' => $ids[$key],
                                ':ord' => $item['order'],
                                ':id' => $move[0],
                                ':desc' => $item['desc'],
                                ':params' => $item['params'],
                                ':reg' => $item['regMenu'],
                            ];
                            if (null !== $item['args']) {
                                $params[':args'] = $item['args'];
                            }
                            // Compare-and-set: the row moves only while it
                            // still is the stock row at the top level. The
                            // parameters are compared with every CR removed,
                            // as in $unchanged.
                            $res = $db->query(
                                "UPDATE `pxeMenu` SET `pxeParentID` = :sub, "
                                . "`pxeOrder` = :ord WHERE `pxeID` = :id "
                                . "AND (`pxeParentID` IS NULL "
                                . "OR `pxeParentID` = 0) "
                                . "AND BINARY REPLACE(`pxeParams`, "
                                . "CHAR(13), '') = :params "
                                . "AND BINARY `pxeDesc` = :desc "
                                . "AND `pxeRegOnly` = :reg AND "
                                . (null === $item['args']
                                    ? "`pxeArgs` IS NULL"
                                    : "BINARY `pxeArgs` = :args")
                                . " AND `pxeDefault` = 0 "
                                . "AND CAST(`pxeHotKeyEnable` AS CHAR) = '0' "
                                . "AND BINARY `pxeKeySequence` = '' "
                                . "AND `pxeWinpeID` IS NULL "
                                . "AND `pxeSubmenu` = 0",
                                [],
                                $params
                            );
                            return false === $res->error
                                ? true
                                : (string)$db->error;
                        };
                    }
                }
                return $statements;
            },
        ],
        [
            // Capture repairs a damaged partition table by default (fos#283).
            // FOG_CAPTURE_AUTO_REPAIR is 1 (on) on every server, so an
            // upgrade changes no capture. INSERT IGNORE keeps a value an
            // admin already set, and a second run changes nothing.
            'id' => 'gh283-capture-auto-repair-setting',
            'requires' => ['gh3052-menu-submenus'],
            'run' => function (): array {
                return [
                    "INSERT IGNORE INTO `globalSettings` "
                    . "(`settingKey`, `settingDesc`, `settingValue`, "
                    . "`settingCategory`) VALUES "
                    . "('FOG_CAPTURE_AUTO_REPAIR', 'When a capture finds a "
                    . "damaged partition table on the source disk, FOS repairs "
                    . "it with fixparts and records the repair in the task log. "
                    . "Off: the capture stops instead and the disk is not "
                    . "changed. (Default on)', '1', 'General Settings')",
                ];
            },
        ],
        [
            'id' => 'gh3034-recyclebin-desc-recently-deleted',
            'requires' => ['gh3040-recyclebin-desc-deleted-menu-items'],
            'run' => function (): array {
                return [
                    "UPDATE `globalSettings` SET `settingDesc` = "
                    . "'How many days deleted printers and iPXE menu items "
                    . "stay in Recently Deleted. 0 keeps them until someone "
                    . "deletes them permanently. (Default 30)' "
                    . "WHERE `settingKey` = 'FOG_RECYCLEBIN_RETENTION_DAYS' "
                    . "AND `settingDesc` = 'How many days a deleted item stays "
                    . "in Deleted Menu Items before it is removed for good. "
                    . "0 keeps it until someone deletes it permanently. (Default 30)'",
                ];
            },
        ],
        [
            // Move the stock Update Product Key entry (fog.keyreg) into the
            // Tools submenu (#3052). gh3052-menu-submenus left it on top, and
            // that step is frozen, so this is a new step. The entry shows to
            // registered hosts only (regMenu 1), as Firmware Inventory and
            // Firmware Update do in Tools: the boot menu hides an entry per
            // host, so the submenu stays hidden from a host with nothing
            // visible in it.
            //
            // The stock values are literals, because a step is frozen and
            // must not read a class that can change. The row moves only when
            // it is the stock row, by the criteria gh3052 uses: description,
            // parameters (every CR removed), no arguments, regMenu 1, no
            // default, hotkey, key sequence or WinPE media, top level, not a
            // submenu. An administrator's edit keeps it on top.
            //
            // A Tools submenu that holds a menu password or a network scope
            // is not reused: the boot menu applies both to every item under
            // a submenu, so the move would gate the entry. It stays on top.
            // The compare-and-set re-checks this at write time.
            //
            // run() reads and plans. Each statement re-checks when it runs:
            // the Tools submenu is found by name and inserted only when none
            // exists (the same row gh3052 writes), and the row moves by a
            // compare-and-set UPDATE. So a second run, a second updater, or
            // an edit between the read and the write changes nothing. The
            // submenu goes in before the item, so a stop leaves a valid tree.
            // Item order 60 follows Firmware Update (50).
            'id' => 'gh3052-keyreg-into-tools',
            'requires' => ['gh3052-menu-submenus'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $failWith = function () use ($db): array {
                    $error = (string)$db->error;
                    return [
                        function () use ($error) {
                            return $error;
                        },
                    ];
                };
                // The login chain and the NIC lines, as the positional steps
                // wrote them, and as gh3052 builds them.
                $nicTail = 'isset ${netX/mac} && param macboot ${netX/mac} ||';
                for ($nic = 1; $nic <= 7; $nic++) {
                    $nicTail .= "\n" . sprintf(
                        'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac}'
                        . ' || goto bootme',
                        $nic
                    );
                }
                $stockParams = 'login' . "\n"
                    . 'params' . "\n"
                    . 'param mac0 ${net0/mac}' . "\n"
                    . 'param arch ${arch}' . "\n"
                    . 'param username ${username}' . "\n"
                    . 'param password ${password}' . "\n"
                    . 'param keyreg 1' . "\n"
                    . $nicTail;
                $stockDesc = 'Update Product Key';
                $toolsName = 'fog.menu.tools';
                $toolsDesc = 'Tools';
                $res = $db->query(
                    "SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, "
                    . "`pxeRegOnly`, `pxeArgs`, `pxeDefault`, "
                    . "CAST(`pxeHotKeyEnable` AS CHAR) AS `hotkey`, "
                    . "`pxeKeySequence`, `pxeParentID`, `pxeSubmenu`, "
                    . "`pxeWinpeID` FROM `pxeMenu` WHERE BINARY `pxeName` "
                    . "IN ('fog.keyreg', 'fog.menu.tools')"
                );
                if (false !== $res->error) {
                    return $failWith();
                }
                $keyreg = [];
                $tools = [];
                foreach ((array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
                    if ('fog.keyreg' === (string)$row['pxeName']) {
                        $keyreg[] = $row;
                    } else {
                        $tools[] = $row;
                    }
                }
                // A Tools row that is there already may be reused only when
                // it is a visible-to-all, top-level submenu with that
                // description. More than one, or one that is not, is an
                // administrator's: no second row is made and nothing moves.
                $blocked = function (array $there) use ($toolsDesc): bool {
                    return count($there) > 1
                        || (1 === count($there)
                            && !(1 === (int)$there[0]['pxeSubmenu']
                                && (null === $there[0]['pxeParentID']
                                    || 0 === (int)$there[0]['pxeParentID'])
                                && null === $there[0]['pxeWinpeID']
                                && (string)$there[0]['pxeDesc'] === $toolsDesc
                                && 2 === (int)$there[0]['pxeRegOnly']));
                };
                // The gates an administrator can put on a submenu: a menu
                // password and a network scope. The boot menu applies each
                // to every item under the submenu, so moving a row under a
                // gated Tools would silently gate it. A table the database
                // does not have holds no gate. Returns the tables that exist
                // as [table, column] pairs, or null when the read fails.
                $gateTables = function () use ($db): ?array {
                    $found = [];
                    foreach ([
                        ['pxeMenuPasswords', 'pmpMenuID'],
                        ['pxeMenuScopes', 'pmsMenuID'],
                    ] as $gate) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM "
                            . "`information_schema`.`TABLES` WHERE "
                            . "`TABLE_SCHEMA` = DATABASE() "
                            . "AND `TABLE_NAME` = '" . $gate[0] . "'"
                        );
                        if (false !== $res->error) {
                            return null;
                        }
                        if (0 < (int)$res->fetch()->get('c')) {
                            $found[] = $gate;
                        }
                    }
                    return $found;
                };
                // Whether a gate references the submenu with this id: true or
                // false, or null when a read fails.
                $isGated = function (int $id) use ($db, $gateTables): ?bool {
                    $tables = $gateTables();
                    if (null === $tables) {
                        return null;
                    }
                    foreach ($tables as $gate) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `" . $gate[0]
                            . "` WHERE `" . $gate[1] . "` = :id",
                            [],
                            [':id' => $id]
                        );
                        if (false !== $res->error) {
                            return null;
                        }
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                    }
                    return false;
                };
                // The stock row, byte for byte, as gh3052's $unchanged.
                if (1 !== count($keyreg)
                    || (string)$keyreg[0]['pxeDesc'] !== $stockDesc
                    || str_replace("\r", '', (string)$keyreg[0]['pxeParams']) !== $stockParams
                    || null !== $keyreg[0]['pxeArgs']
                    || 1 !== (int)$keyreg[0]['pxeRegOnly']
                    || 0 !== (int)$keyreg[0]['pxeDefault']
                    || '0' !== (string)$keyreg[0]['hotkey']
                    || '' !== (string)$keyreg[0]['pxeKeySequence']
                    || (null !== $keyreg[0]['pxeParentID']
                        && 0 !== (int)$keyreg[0]['pxeParentID'])
                    || 0 !== (int)$keyreg[0]['pxeSubmenu']
                    || null !== $keyreg[0]['pxeWinpeID']
                    || $blocked($tools)
                ) {
                    return [];
                }
                if (1 === count($tools)) {
                    $gated = $isGated((int)$tools[0]['pxeID']);
                    if (null === $gated) {
                        return $failWith();
                    }
                    if ($gated) {
                        return [];
                    }
                }
                $keyregID = (int)$keyreg[0]['pxeID'];
                $subID = 0;
                return [
                    function () use ($db, $toolsName, $toolsDesc, $blocked, $isGated, &$subID) {
                        $res = $db->query(
                            "SELECT `pxeID`, `pxeDesc`, `pxeRegOnly`, "
                            . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID` "
                            . "FROM `pxeMenu` WHERE BINARY `pxeName` = :name",
                            [],
                            [':name' => $toolsName]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $there = (array)$res->fetch(
                            \PDO::FETCH_ASSOC,
                            'fetch_all'
                        )->get();
                        if ($blocked($there)) {
                            return true;
                        }
                        if (1 === count($there)) {
                            // A gate added since the plan blocks the move.
                            $gated = $isGated((int)$there[0]['pxeID']);
                            if (null === $gated) {
                                return (string)$db->error;
                            }
                            $subID = $gated ? 0 : (int)$there[0]['pxeID'];
                            return true;
                        }
                        $res = $db->query(
                            "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                            . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                            . "`pxeDefault`, `pxeHotKeyEnable`, "
                            . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                            . "`pxeSubmenu`, `pxeWinpeID`) VALUES "
                            . "(:name, :desc, '', 2, NULL, 0, '0', '', 1, "
                            . "NULL, 1, NULL)",
                            [],
                            [':name' => $toolsName, ':desc' => $toolsDesc]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $subID = $db->insertId();
                        return true;
                    },
                    function () use ($db, $keyregID, $stockDesc, $stockParams, $gateTables, &$subID) {
                        if (empty($subID)) {
                            return true;
                        }
                        $tables = $gateTables();
                        if (null === $tables) {
                            return (string)$db->error;
                        }
                        // A gate on the submenu added after the check above
                        // makes the compare-and-set miss: NOT EXISTS per
                        // gate table that the database has.
                        $gateSql = '';
                        $gateParams = [];
                        foreach ($tables as $n => $gate) {
                            $gateSql .= " AND NOT EXISTS (SELECT 1 FROM `"
                                . $gate[0] . "` WHERE `" . $gate[1]
                                . "` = :g" . $n . ")";
                            $gateParams[':g' . $n] = $subID;
                        }
                        // Compare-and-set: the row moves only while it still
                        // is the stock row at the top level.
                        $res = $db->query(
                            "UPDATE `pxeMenu` SET `pxeParentID` = :sub, "
                            . "`pxeOrder` = 60 WHERE `pxeID` = :id "
                            . "AND (`pxeParentID` IS NULL "
                            . "OR `pxeParentID` = 0) "
                            . "AND BINARY REPLACE(`pxeParams`, "
                            . "CHAR(13), '') = :params "
                            . "AND BINARY `pxeDesc` = :desc "
                            . "AND `pxeRegOnly` = 1 AND `pxeArgs` IS NULL "
                            . "AND `pxeDefault` = 0 "
                            . "AND CAST(`pxeHotKeyEnable` AS CHAR) = '0' "
                            . "AND BINARY `pxeKeySequence` = '' "
                            . "AND `pxeWinpeID` IS NULL "
                            . "AND `pxeSubmenu` = 0" . $gateSql,
                            [],
                            [
                                ':sub' => $subID,
                                ':id' => $keyregID,
                                ':params' => $stockParams,
                                ':desc' => $stockDesc,
                            ] + $gateParams
                        );
                        return false === $res->error
                            ? true
                            : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // Server identity on every signed-in page (#3044). A label and a
            // color tell several FOG servers apart. Both default to '' (off),
            // so an upgrade changes no page. INSERT IGNORE keeps a value an
            // admin already set, and a second run changes nothing.
            'id' => 'gh3044-server-identity',
            'run' => function (): array {
                return [
                    "INSERT IGNORE INTO `globalSettings` "
                    . "(`settingKey`, `settingDesc`, `settingValue`, "
                    . "`settingCategory`) VALUES "
                    . "('FOG_SERVER_LABEL', 'A short name shown on every "
                    . "page of this server, e.g. Production, Test, Backup, "
                    . "Remote Site.', '', 'Rebranding'),"
                    . "('FOG_SERVER_COLOR', 'Hex color (6 digits) for the "
                    . "label and a stripe at the top of every page of this "
                    . "server.', '', 'Rebranding')",
                ];
            },
        ],
        [
            // Every WinPE media gets a boot menu entry by itself (#3104),
            // inside a stock WinPE submenu (fog.menu.winpe) that sits in the
            // stock Imaging submenu (fog.menu.imaging). The boot menu hides
            // an empty submenu and an entry whose media cannot boot, so the
            // menu needs no render change.
            //
            // The WinPE submenu is made only when no row of that name
            // exists. A row of that name that is not a submenu, or more than
            // one, is an administrator's: no submenu and no entries are
            // made. Its parent is the Imaging submenu when exactly one
            // submenu of that name exists, else the top level.
            //
            // A media that a menu entry boots already (an administrator put
            // it on the menu by hand) gets no second entry, and neither does
            // a media whose entry name is taken. Each statement re-checks
            // when it runs, so a second run changes nothing.
            // The entries carry no display order, so they sort by id.
            'id' => 'gh3104-winpe-submenu',
            'requires' => ['gh3052-keyreg-into-tools'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                $subName = 'fog.menu.winpe';
                return [
                    function () use ($db, $subName) {
                        $res = $db->query(
                            "SELECT COUNT(*) AS `c` FROM `pxeMenu` "
                            . "WHERE BINARY `pxeName` = :name",
                            [],
                            [':name' => $subName]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        if (0 < (int)$res->fetch()->get('c')) {
                            return true;
                        }
                        $res = $db->query(
                            "SELECT `pxeID` FROM `pxeMenu` WHERE BINARY "
                            . "`pxeName` = 'fog.menu.imaging' "
                            . "AND `pxeSubmenu` = 1"
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $imaging = (array)$res->fetch(
                            \PDO::FETCH_ASSOC,
                            'fetch_all'
                        )->get();
                        $parent = 1 === count($imaging)
                            ? (string)(int)$imaging[0]['pxeID']
                            : 'NULL';
                        $res = $db->query(
                            "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                            . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                            . "`pxeDefault`, `pxeHotKeyEnable`, "
                            . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                            . "`pxeSubmenu`, `pxeWinpeID`) VALUES "
                            . "(:name, 'WinPE', '', 2, NULL, 0, '0', '', 50, "
                            . $parent . ", 1, NULL)",
                            [],
                            [':name' => $subName]
                        );
                        return false === $res->error
                            ? true
                            : (string)$db->error;
                    },
                    function () use ($db, $subName) {
                        $res = $db->query(
                            "SELECT `pxeID`, `pxeSubmenu` FROM `pxeMenu` "
                            . "WHERE BINARY `pxeName` = :name",
                            [],
                            [':name' => $subName]
                        );
                        if (false !== $res->error) {
                            return (string)$db->error;
                        }
                        $there = (array)$res->fetch(
                            \PDO::FETCH_ASSOC,
                            'fetch_all'
                        )->get();
                        if (1 !== count($there) || 1 !== (int)$there[0]['pxeSubmenu']) {
                            return true;
                        }
                        $res = $db->query(
                            "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                            . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                            . "`pxeDefault`, `pxeHotKeyEnable`, "
                            . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                            . "`pxeSubmenu`, `pxeWinpeID`) "
                            . "SELECT CONCAT('fog.winpe.', `m`.`wpmID`), "
                            . "`m`.`wpmName`, '', 2, NULL, 0, '0', '', NULL, "
                            . ":sub, 0, `m`.`wpmID` FROM `winpeMedia` `m` "
                            . "WHERE NOT EXISTS (SELECT 1 FROM `pxeMenu` `p` "
                            . "WHERE `p`.`pxeWinpeID` = `m`.`wpmID`) "
                            . "AND NOT EXISTS (SELECT 1 FROM `pxeMenu` `q` "
                            . "WHERE BINARY `q`.`pxeName` = "
                            . "CONCAT('fog.winpe.', `m`.`wpmID`)) "
                            . "ORDER BY `m`.`wpmID`",
                            [],
                            [':sub' => (int)$there[0]['pxeID']]
                        );
                        return false === $res->error
                            ? true
                            : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // #3043: a NEW storage node serves images over HTTPS. Only the
            // column default moves, so every existing row keeps its value
            // (an upgrade changes no node). ALTER COLUMN ... SET DEFAULT
            // rewrites no row and leaves the type and NULL rule alone. It
            // reads information_schema first, so a second run changes nothing.
            'id' => 'gh3043-serve-https-default',
            'run' => function (): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        $rows = $db->query(
                            "SELECT `COLUMN_DEFAULT` AS `d` FROM information_schema.COLUMNS "
                            . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'nfsGroupMembers' "
                            . "AND `COLUMN_NAME` = 'ngmServeHttps'"
                        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                        if (!is_array($rows) || [] === $rows) {
                            return true; // no column: nothing to change
                        }
                        if ('1' === trim((string)$rows[0]['d'], "'")) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `nfsGroupMembers` ALTER COLUMN `ngmServeHttps` SET DEFAULT 1"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // #3043: the stock role Remote Image Replication. It holds what
            // Remote FOG Servers Test checks a source token for, and nothing
            // more: imagetransfer.pull, group.view and host.view. The
            // Create replication token card grants it to the API-only users
            // it makes. No user gets it from this step.
            //
            // A role of this name that exists is left alone, whatever it
            // holds: an administrator's role is never widened or narrowed.
            // The role and its three rows are one transaction, so a stop
            // cannot leave an empty role that a re-run would skip.
            'id' => 'gh3043-remote-replication-role',
            'run' => function (): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        $rows = $db->query(
                            "SELECT `rID` FROM `roles` WHERE `rName` = 'Remote Image Replication'"
                        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                        if (!is_array($rows)) {
                            return (string)$db->error;
                        }
                        if ([] !== $rows) {
                            return true;
                        }
                        try {
                            $db->transaction(
                                function () use ($db) {
                                    $db->query(
                                        "INSERT INTO `roles` (`rName`,`rDesc`,`rCreatedBy`,`rCreatedTime`) "
                                        . "VALUES ('Remote Image Replication',"
                                        . "'Lets another FOG server pull images, and read groups and hosts, "
                                        . "from this server (Remote FOG Servers). The users the Create "
                                        . "replication token card makes hold it.','fog',NOW())"
                                    );
                                    $roleID = (int)$db->insertId();
                                    if ($roleID < 1) {
                                        throw new \RuntimeException((string)$db->error);
                                    }
                                    foreach (['imagetransfer.pull', 'group.view', 'host.view'] as $name) {
                                        $db->query(
                                            "INSERT INTO `rolePermissions` (`rpRoleID`,`rpName`) VALUES (:r,:n)",
                                            [],
                                            [':r' => $roleID, ':n' => $name]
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
        ],
        [
            // When a host's hardware was replaced from PXE (#3049).
            // hosts.hostReplacedTime is written by FOG\Boot\HostReplace with
            // direct SQL, and service/inventory.php reads it through
            // HostReplace::replacedAt(). It is not a model field, so the
            // API, the CSV import and the edit form cannot set it.
            // inventory.php accepts a tokenless post for
            // HOST_TOKEN_TTL seconds after it, as it does after a host is
            // created: the machine that was just replaced has nothing but
            // its MAC to post with. NULL (the default) changes nothing for
            // any host. The ALTER reads information_schema first, so a
            // second run changes nothing.
            'id' => 'gh3049-host-replaced-time',
            'requires' => ['gh3052-keyreg-into-tools'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    function () use ($db) {
                        if (DatabaseManager::getColumns('hosts', 'hostReplacedTime')) {
                            return true;
                        }
                        $res = $db->query(
                            "ALTER TABLE `hosts` "
                            . "ADD COLUMN `hostReplacedTime` datetime NULL DEFAULT NULL"
                        );
                        return false === $res->error ? true : (string)$db->error;
                    },
                ];
            },
        ],
        [
            // The Replace Existing Host entry of the Registration submenu
            // (#3049). gh3052-menu-submenus left order 20 free in
            // Registration for it. The values are literals, because a step
            // is frozen.
            //
            // The entry goes under the Registration submenu (order 20) when
            // that is the one stock-shaped row: a submenu, top level, no
            // WinPE media, described "Registration", visible to all. A menu
            // password or a network scope on Registration does not block
            // it: the sibling entries carry the same gate, so the
            // administrator gated registration on purpose. Otherwise the
            // entry is top level, at the order of the top-level Full
            // Registration entry when there is exactly one, else with no
            // order (it sorts after by id).
            //
            // An existing fog.replacehost row, an administrator's or an
            // earlier run's, is left alone and no second row is made. The
            // INSERT re-checks that and re-reads the parent when it runs, so
            // a second updater cannot make two rows.
            'id' => 'gh3049-replace-host-menu',
            'requires' => ['gh3052-keyreg-into-tools'],
            'run' => function (): array {
                // This file loads inside Schema, so self::$DB is the
                // application's handle, as in schema.php.
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                // A read that fails fails the step: it must never plan
                // nothing and be recorded as run.
                $failWith = function () use ($db): array {
                    $error = (string)$db->error;
                    return [
                        function () use ($error) {
                            return $error;
                        },
                    ];
                };
                $res = $db->query(
                    "SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, "
                    . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID`, `pxeOrder` "
                    . "FROM `pxeMenu` WHERE BINARY `pxeName` IN "
                    . "('fog.replacehost', 'fog.menu.registration', 'fog.reginput')"
                );
                if (false !== $res->error) {
                    return $failWith();
                }
                $byName = [];
                foreach ((array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
                    $byName[(string)$row['pxeName']][] = $row;
                }
                if (!empty($byName['fog.replacehost'])) {
                    return [];
                }
                $isTop = function (array $row): bool {
                    return null === $row['pxeParentID']
                        || 0 === (int)$row['pxeParentID'];
                };
                $reg = $byName['fog.menu.registration'] ?? [];
                $underRegistration = 1 === count($reg)
                    && 1 === (int)$reg[0]['pxeSubmenu']
                    && $isTop($reg[0])
                    && null === $reg[0]['pxeWinpeID']
                    && 'Registration' === (string)$reg[0]['pxeDesc']
                    && 2 === (int)$reg[0]['pxeRegOnly'];
                $order = 20;
                if (!$underRegistration) {
                    $order = null;
                    $full = $byName['fog.reginput'] ?? [];
                    if (1 === count($full)
                        && $isTop($full[0])
                        && null !== $full[0]['pxeOrder']
                    ) {
                        $order = (int)$full[0]['pxeOrder'];
                    }
                }
                return [
                    function () use ($db, $underRegistration, $order) {
                        $parent = 'NULL';
                        if ($underRegistration) {
                            // The parent is read again, with the same test
                            // and only while it is the one row of that name.
                            $parent = "(SELECT MIN(`r`.`pxeID`) FROM `pxeMenu` `r` "
                                . "WHERE BINARY `r`.`pxeName` = 'fog.menu.registration' "
                                . "AND `r`.`pxeSubmenu` = 1 "
                                . "AND (`r`.`pxeParentID` IS NULL OR `r`.`pxeParentID` = 0) "
                                . "AND `r`.`pxeWinpeID` IS NULL "
                                . "AND BINARY `r`.`pxeDesc` = 'Registration' "
                                . "AND `r`.`pxeRegOnly` = 2 "
                                . "AND (SELECT COUNT(*) FROM `pxeMenu` `c` "
                                . "WHERE BINARY `c`.`pxeName` = 'fog.menu.registration') = 1)";
                        }
                        $res = $db->query(
                            "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                            . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, "
                            . "`pxeDefault`, `pxeHotKeyEnable`, "
                            . "`pxeKeySequence`, `pxeOrder`, `pxeParentID`, "
                            . "`pxeSubmenu`, `pxeWinpeID`) "
                            . "SELECT 'fog.replacehost', 'Replace Existing Host', "
                            . "'', 0, 'mode=replacehost', 0, '0', '', :ord, "
                            . $parent . ", 0, NULL FROM DUAL WHERE NOT EXISTS "
                            . "(SELECT 1 FROM `pxeMenu` `e` "
                            . "WHERE BINARY `e`.`pxeName` = 'fog.replacehost')",
                            [],
                            [':ord' => $order]
                        );
                        return false === $res->error
                            ? true
                            : (string)$db->error;
                    },
                ];
            },
        ],
        [
            'id' => 'gh3089-peer-enrollment-approval',
            'run' => function (): array {
                $step = [];
                if (!DatabaseManager::getColumns('remoteServers', 'rsPeerApprovalPull')) {
                    $step[] = 'ALTER TABLE `remoteServers` ADD `rsPeerApprovalPull` tinyint(1) NOT NULL DEFAULT 0';
                }
                if (!DatabaseManager::getColumns('remoteServers', 'rsPeerApprovalTokenID')) {
                    $step[] = 'ALTER TABLE `remoteServers` ADD `rsPeerApprovalTokenID` int(11) DEFAULT NULL';
                }
                if (!DatabaseManager::hasIndex('remoteServers', 'rsPeerApprovalTokenID')) {
                    $step[] = 'ALTER TABLE `remoteServers` ADD UNIQUE KEY `rsPeerApprovalTokenID` (`rsPeerApprovalTokenID`)';
                }
                $step[] = static function () {
                    return SchemaReconciler::applyConstraints(24);
                };
                return $step;
            },
        ],
        [
            'id' => 'gh3053-registration-secure-boot',
            'run' => function () use ($ensureRegistrationPendingColumn): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    static function () use ($db, $ensureRegistrationPendingColumn) {
                        return $ensureRegistrationPendingColumn($db);
                    },
                    "INSERT IGNORE INTO globalSettings "
                    . "(settingKey, settingDesc, settingValue, settingCategory) VALUES "
                    . "('FOG_REGISTRATION_SB_SETUP', "
                    . "'Enroll Secure Boot during registration in UEFI Setup Mode. "
                    . "This replaces db, KEK and PK. OEM key entries may be lost. "
                    . "Keep the BitLocker recovery key available. (Default off)', "
                    . "'0', 'FOG Boot Settings')",
                ];
            },
        ],
        [
            'id' => 'gh3053-registration-pending-type',
            'requires' => ['gh3053-registration-secure-boot'],
            'run' => function () use ($ensureRegistrationPendingColumn): array {
                // @phpstan-ignore outOfClass.self
                $db = self::$DB;
                return [
                    static function () use ($db, $ensureRegistrationPendingColumn) {
                        return $ensureRegistrationPendingColumn($db);
                    },
                ];
            },
        ],
        [
            // The install default for how dates and times are written (#3154).
            // A user can choose their own in Preferences. INSERT IGNORE
            // leaves a value an administrator already set. The description
            // holds no apostrophe: the SQL is a single-quoted literal.
            'id' => 'gh3154-time-format',
            'run' => function (): array {
                return [
                    "INSERT IGNORE INTO `globalSettings` "
                    . "(`settingKey`, `settingDesc`, `settingValue`, "
                    . "`settingCategory`) VALUES "
                    . "('FOG_TIME_FORMAT','How dates and times are written. "
                    . "Keys: auto picks 12-hour for English and 24-hour for "
                    . "other languages, for example 2026-12-19 5:44:16 PM CST "
                    . "or 2026-12-19 17:44:16 CST; iso is 2026-12-19 17:44:16 "
                    . "CST; iso12 is 2026-12-19 5:44:16 PM CST; dmy is "
                    . "19/12/2026 17:44:16 CST; dmy-dot is 19.12.2026 "
                    . "17:44:16 CST; mdy12 is 12/19/2026 5:44:16 PM CST. "
                    . "Each user can choose their own in Preferences. "
                    . "(Default auto)',"
                    . "'auto','General Settings')",
                ];
            },
        ],
        [
            'id' => 'gh3029-image-engine',
            'run' => function (): array {
                if (DatabaseManager::getColumns('images', 'imageEngine')) {
                    return [];
                }
                return [
                    "ALTER TABLE `images` ADD COLUMN `imageEngine` "
                    . "varchar(16) NOT NULL DEFAULT 'partclone'",
                ];
            },
        ],
        [
            // #3178: a hardware model grants bundles. A grant is one row for
            // one model and one bundle. hmbaOSID is the OS the host's image
            // must have; NULL is any host of the model. hmbaOSID is
            // mediumint(9) because os.osID is, and a foreign key needs the
            // same type. Grants of one model resolve in hmbaID order. The
            // foreign keys are declared in commons/schema-constraints.php
            // (group 25). CREATE TABLE IF NOT EXISTS makes a second run
            // change nothing.
            'id' => 'gh3178-model-bundle-grants',
            'requires' => ['gh2651-hardware-models'],
            'run' => function (): array {
                return [
                    "CREATE TABLE IF NOT EXISTS `hardwareModelBundleAssoc` ( "
                    . "`hmbaID` int(11) NOT NULL AUTO_INCREMENT, "
                    . "`hmbaModelID` int(11) NOT NULL, "
                    . "`hmbaBundleID` int(11) NOT NULL, "
                    . "`hmbaOSID` mediumint(9) NULL DEFAULT NULL, "
                    . "PRIMARY KEY (`hmbaID`), "
                    . "UNIQUE KEY `hmbaModelBundle` (`hmbaModelID`,`hmbaBundleID`), "
                    . "KEY `hmbaBundleID` (`hmbaBundleID`), "
                    . "KEY `hmbaOSID` (`hmbaOSID`) "
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC",
                    static function () {
                        return SchemaReconciler::applyConstraints(25);
                    },
                ];
            },
        ],
        [
            // The Wake-on-LAN relay checks the node signature now (#3168).
            // Nothing reads FOG_NODE_SECRET any more, so the plain shared
            // secret leaves the database. A second run deletes nothing.
            'id' => 'gh3168-drop-node-secret',
            'run' => function (): array {
                return [
                    "DELETE FROM `globalSettings` "
                    . "WHERE `settingKey` = 'FOG_NODE_SECRET'",
                ];
            },
        ],
        [
            // The user API token and FOG_API_TOKEN are stored as hashes
            // (#3169). FOGBase::apiTokenHash() writes 'sha256:' and the
            // lowercase hex SHA-256 of the token, the same as SHA2(x, 256).
            // Every existing token keeps working. A value that already has
            // the prefix is skipped, so a second run changes nothing.
            'id' => 'gh3169-hash-api-tokens',
            'run' => function (): array {
                return [
                    "UPDATE `users` SET `uAPIToken` = "
                    . "CONCAT('sha256:', SHA2(`uAPIToken`, 256)) "
                    . "WHERE `uAPIToken` <> '' "
                    . "AND `uAPIToken` NOT LIKE 'sha256:%'",
                    "UPDATE `globalSettings` SET `settingValue` = "
                    . "CONCAT('sha256:', SHA2(`settingValue`, 256)) "
                    . "WHERE `settingKey` = 'FOG_API_TOKEN' "
                    . "AND `settingValue` <> '' "
                    . "AND `settingValue` NOT LIKE 'sha256:%'",
                ];
            },
        ],
        [
            'id' => 'gh4608-image-post-download-scripts',
            'run' => function (): array {
                return [
                    'CREATE TABLE IF NOT EXISTS `imagePostDownloadScripts` ('
                    . '`imageID` INT NOT NULL, `ownerGroupID` INT NOT NULL, '
                    . '`scriptName` VARBINARY(128) NOT NULL, `position` INT UNSIGNED NOT NULL, '
                    . '`enabled` TINYINT(1) NOT NULL, '
                    . 'PRIMARY KEY (`imageID`, `ownerGroupID`, `scriptName`), '
                    . 'UNIQUE KEY `ipsOrder` (`imageID`, `ownerGroupID`, `position`), '
                    . 'KEY `ipsScript` (`ownerGroupID`, `scriptName`), '
                    . 'CONSTRAINT `ipsImage` FOREIGN KEY (`imageID`) REFERENCES `images` (`imageID`) ON DELETE CASCADE, '
                    . 'CONSTRAINT `ipsOwner` FOREIGN KEY (`ownerGroupID`) REFERENCES `nfsGroups` (`ngID`)'
                    . ') ENGINE=InnoDB',
                    'CREATE TABLE IF NOT EXISTS `deletedImagePostDownloadScriptRefs` ('
                    . '`deletedObjectID` INT UNSIGNED NOT NULL, `ownerGroupID` INT NOT NULL, '
                    . '`scriptName` VARBINARY(128) NOT NULL, '
                    . 'PRIMARY KEY (`deletedObjectID`, `ownerGroupID`, `scriptName`), '
                    . 'KEY `dipsScript` (`ownerGroupID`, `scriptName`), '
                    . 'CONSTRAINT `dipsObject` FOREIGN KEY (`deletedObjectID`) '
                    . 'REFERENCES `deletedObjects` (`doID`) ON DELETE CASCADE, '
                    . 'CONSTRAINT `dipsOwner` FOREIGN KEY (`ownerGroupID`) REFERENCES `nfsGroups` (`ngID`)'
                    . ') ENGINE=InnoDB',
                    static function ($db) {
                        $column = $db->query(
                            'SELECT COLUMN_NAME FROM information_schema.COLUMNS '
                            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'tasks\' '
                            . 'AND COLUMN_NAME = \'taskImageScriptPlan\''
                        )->fetch()->get('COLUMN_NAME');
                        if ($column) {
                            return true;
                        }
                        $change = $db->query(
                            'ALTER TABLE `tasks` ADD COLUMN `taskImageScriptPlan` MEDIUMTEXT NULL'
                        );
                        return false === $change->error ? true : 'Could not add taskImageScriptPlan';
                    },
                ];
            },
        ],
    ],
];
