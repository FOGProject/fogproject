<?php
/**
 * Moves the stock boot menu entries that hold '' as their arguments into their
 * submenus (#4191). gh3052-menu-submenus and gh3052-keyreg-into-tools move a
 * stock entry only when its arguments are NULL, but a save on the entry's edit
 * page stores ''. FOG boots both the same way.
 *
 * An entry with the order that those steps give was moved by them, and an
 * administrator put it back on top, so it stays. The stock values are
 * literals, because a step must not read a class that can change.
 *
 * Each submenu is one transaction that locks the menu first. So a second
 * updater waits and then finds nothing to move, and a stop partway cannot
 * leave the WinPE submenu on top when the Imaging entries have moved.
 */
return [
    'id' => 'gh4191-menu-empty-args',
    'requires' => ['gh3052-keyreg-into-tools'],
    'run' => function (): array {
        $db = self::$DB; // @phpstan-ignore outOfClass.self
        // The parameters as the positional steps wrote them.
        $nicTail = 'isset ${netX/mac} && param macboot ${netX/mac} ||';
        for ($nic = 1; $nic <= 7; $nic++) {
            $nicTail .= "\n" . sprintf(
                'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac}'
                . ' || goto bootme',
                $nic
            );
        }
        $login = static function (string $flags) use ($nicTail): string {
            return 'login' . "\n"
                . 'params' . "\n"
                . 'param mac0 ${net0/mac}' . "\n"
                . 'param arch ${arch}' . "\n"
                . 'param username ${username}' . "\n"
                . 'param password ${password}' . "\n"
                . $flags . "\n"
                . $nicTail;
        };
        $pin = static function (string $what, string $flag) use ($nicTail): string {
            return 'echo -n Please enter the ' . $what . ' PIN > ' . "\n"
                . 'read bootpin' . "\n"
                . 'params' . "\n"
                . 'param mac0 ${net0/mac}' . "\n"
                . 'param arch ${arch}' . "\n"
                . 'param bootpin ${bootpin}' . "\n"
                . $flag . "\n"
                . $nicTail;
        };
        // Submenu name => its description, and its entries: name =>
        // [description, parameters, regMenu, the order the old steps give].
        $groups = [
            'fog.menu.imaging' => ['Imaging', [
                'fog.deployimage' => ['Deploy Image', $login('param qihost 1'), 2, 10],
                'fog.deployimagepin' => [
                    'Deploy Image by PIN',
                    $pin('image', 'param imagePinDeploy 1'),
                    2,
                    20,
                ],
                'fog.multijoin' => [
                    'Join Multicast Session',
                    $login('param sessionJoin 1'),
                    2,
                    30,
                ],
                'fog.multijoinpin' => [
                    'Join Multicast Session by PIN',
                    $pin('session', 'param sessionPinJoin 1'),
                    2,
                    40,
                ],
            ]],
            'fog.menu.secureboot' => ['Secure Boot Enrollment', [
                'fog.enrollsecureboot' => [
                    'Enroll Secure Boot Key (MOK attended setup)',
                    '',
                    2,
                    10,
                ],
            ]],
            'fog.menu.tools' => ['Tools', [
                'fog.memtest' => ['Run Memtest86+', '', 2, 20],
                'fog.fwinventory' => [
                    'Firmware Inventory',
                    $login("param fwTask 1\nparam fwtype inventory"),
                    1,
                    40,
                ],
                'fog.fwupdate' => [
                    'Firmware Update',
                    $login("param fwTask 1\nparam fwtype update"),
                    1,
                    50,
                ],
                'fog.keyreg' => ['Update Product Key', $login('param keyreg 1'), 1, 60],
            ]],
        ];
        // A row on the top level that nobody gave a default, a hotkey or
        // WinPE media.
        $plainTop = "(`pxeParentID` IS NULL OR `pxeParentID` = 0) "
            . "AND `pxeDefault` = 0 "
            . "AND CAST(`pxeHotKeyEnable` AS CHAR) = '0' "
            . "AND BINARY `pxeKeySequence` = '' "
            . "AND `pxeWinpeID` IS NULL";
        // The stock row of an entry. The edit form once stored the parameters
        // with CRLF line ends (#3054), so each CR is left out.
        $stock = $plainTop . " AND `pxeSubmenu` = 0 "
            . "AND BINARY `pxeName` = :name AND BINARY `pxeDesc` = :desc "
            . "AND BINARY REPLACE(`pxeParams`, CHAR(13), '') = :params "
            . "AND `pxeRegOnly` = :reg AND BINARY `pxeArgs` = '' "
            . "AND NOT (`pxeOrder` <=> :ord)";
        // Every query below runs in a transaction, where a failed one throws.
        $count = static function (string $from, array $params) use ($db): int {
            return (int)$db->query(
                "SELECT COUNT(*) AS `c` FROM " . $from,
                [],
                $params
            )->fetch()->get('c');
        };
        // The condition that a submenu holds no menu password and no network
        // scope. The boot menu applies both to every item in the submenu. A
        // table that the database does not have holds none.
        $ungated = static function (int $subID) use ($count): string {
            $sql = '';
            foreach ([
                'pxeMenuPasswords' => 'pmpMenuID',
                'pxeMenuScopes' => 'pmsMenuID',
            ] as $table => $column) {
                $exists = $count(
                    "`information_schema`.`TABLES` WHERE "
                    . "`TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table",
                    [':table' => $table]
                );
                if ($exists > 0) {
                    $sql .= " AND NOT EXISTS (SELECT 1 FROM `$table` "
                        . "WHERE `$column` = $subID)";
                }
            }
            return $sql;
        };
        $moveGroup = static function (
            string $subName,
            string $subDesc,
            array $items
        ) use (
            $db,
            $plainTop,
            $stock,
            $count,
            $ungated
        ): void {
            // No WHERE, so this locks every row and the gap after the last.
            $rows = (array)$db->query(
                "SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, "
                . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID` "
                . "FROM `pxeMenu` FOR UPDATE"
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $byName = [];
            foreach ($rows as $row) {
                $byName[(string)$row['pxeName']][] = $row;
            }
            $moves = [];
            foreach ($items as $name => list($desc, $params, $regMenu, $order)) {
                $values = [
                    ':name' => $name,
                    ':desc' => $desc,
                    ':params' => $params,
                    ':reg' => $regMenu,
                    ':ord' => $order,
                ];
                // A name that two rows hold is an administrator's.
                if (1 === count($byName[$name] ?? [])
                    && 1 === $count("`pxeMenu` WHERE " . $stock, $values)
                ) {
                    $moves[] = $values;
                }
            }
            if ([] === $moves) {
                return;
            }
            $there = $byName[$subName] ?? [];
            if ([] === $there) {
                $db->query(
                    "INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, "
                    . "`pxeParams`, `pxeRegOnly`, `pxeArgs`, `pxeDefault`, "
                    . "`pxeHotKeyEnable`, `pxeKeySequence`, `pxeOrder`, "
                    . "`pxeParentID`, `pxeSubmenu`, `pxeWinpeID`) VALUES "
                    . "(:name, :desc, '', 2, NULL, 0, '0', '', 1, "
                    . "NULL, 1, NULL)",
                    [],
                    [':name' => $subName, ':desc' => $subDesc]
                );
                $subID = $db->insertId();
            } elseif (1 === count($there)
                && 1 === (int)$there[0]['pxeSubmenu']
                && 0 === (int)$there[0]['pxeParentID']
                && null === $there[0]['pxeWinpeID']
                && $subDesc === (string)$there[0]['pxeDesc']
                && 2 === (int)$there[0]['pxeRegOnly']
            ) {
                $subID = (int)$there[0]['pxeID'];
            } else {
                // An administrator's own row has the name.
                return;
            }
            $ungatedSql = $ungated($subID);
            $moved = 0;
            foreach ($moves as $values) {
                $moved += $db->query(
                    "UPDATE `pxeMenu` SET `pxeParentID` = :sub, "
                    . "`pxeOrder` = :neword WHERE " . $stock . $ungatedSql,
                    [],
                    $values + [':sub' => $subID, ':neword' => $values[':ord']]
                )->affectedRows();
            }
            // gh3104-winpe-submenu of 1.9 leaves the WinPE submenu on top
            // when there is no Imaging submenu yet.
            if ('fog.menu.imaging' === $subName
                && $moved > 0
                && 1 === count($byName['fog.menu.winpe'] ?? [])
            ) {
                $db->query(
                    "UPDATE `pxeMenu` SET `pxeParentID` = :sub WHERE "
                    . $plainTop . " AND `pxeSubmenu` = 1 "
                    . "AND BINARY `pxeName` = 'fog.menu.winpe' "
                    . "AND BINARY `pxeDesc` = 'WinPE' "
                    . "AND `pxeRegOnly` = 2 AND `pxeOrder` = 50" . $ungatedSql,
                    [],
                    [':sub' => $subID]
                );
            }
        };
        $statements = [];
        foreach ($groups as $subName => list($subDesc, $items)) {
            $statements[] = static function () use ($db, $moveGroup, $subName, $subDesc, $items) {
                try {
                    $db->retryTransaction(
                        static function () use ($moveGroup, $subName, $subDesc, $items): void {
                            $moveGroup($subName, $subDesc, $items);
                        }
                    );
                } catch (\Throwable $e) {
                    return $e->getMessage();
                }
                return true;
            };
        }
        return $statements;
    },
];
