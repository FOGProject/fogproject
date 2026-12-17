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
    ],
];
