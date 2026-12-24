<?php
// The capone plugin is retired (#3584). This converts its rules to hardware
// models, then removes what it left, except the `capone` table: its rows stay.
//
// The conversion is the first statement and one transaction. If it fails, the
// step stops there with nothing converted and nothing removed. Each distinct
// key becomes one hardware model with its images and one exact rule of any
// manufacturer, because Capone compared one DMI value and no manufacturer. A
// key whose rule exists is skipped, so a second run makes no second model.
//
// "Deploy by Hardware Model" then offers the images with no login. So a menu
// password, a network limit and "Not Registered Hosts" of the Capone menu item
// are copied to it. When the item had another limit, or the copy is not
// possible, nothing converts.
//
// The foreign keys of `capone` are RESTRICT, so a leftover rule would block
// the delete of an image or an OS, with no page left to remove the rule. They
// are read from information_schema, so their names do not matter. A server
// that never had the plugin has no table and no rows, and each statement does
// nothing there.
return [
    'id' => 'gh3584-retire-capone',
    'requires' => ['gh3584-rule-any-manufacturer'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        // Returns null when there is nothing to convert or to report, else
        // the counts, what did not convert, and what to know about the rest.
        $convert = static function () use ($db): ?array {
            $pdo = $db->link();
            $read = static function (string $sql, array $values = []) use ($pdo): array {
                $q = $pdo->prepare($sql);
                $q->execute($values);
                return $q->fetchAll(\PDO::FETCH_ASSOC);
            };
            if (!$read(
                'SELECT 1 FROM information_schema.TABLES'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'capone'"
            )) {
                return null;
            }
            // The 1.5 table has 0 for no image. The join gives NULL for that,
            // and for an image that is gone.
            $rows = $read(
                'SELECT `cKey`, `imageID` FROM `capone`'
                . ' LEFT JOIN `images` ON `imageID` = `cImageID` ORDER BY `cID`'
            );
            $settings = array_column(
                $read(
                    'SELECT `settingKey`, `settingValue` FROM `globalSettings` WHERE `settingKey`'
                    . " IN ('FOG_PLUGIN_CAPONE_DMI', 'FOG_PLUGIN_CAPONE_SHUTDOWN')"
                ),
                'settingValue',
                'settingKey'
            );
            $plugin = $read(
                "SELECT `pInstalled`, `pState` FROM `plugins` WHERE LOWER(`pName`) = 'capone'"
            );
            // No settings and no plugins row: this step removed them before.
            if (!$rows || (!$settings && !$plugin)) {
                return null;
            }
            $report = [
                'rows' => count($rows),
                'converted' => 0,
                'models' => 0,
                'missed' => [],
                'notes' => []
            ];
            if (1 === (int)($settings['FOG_PLUGIN_CAPONE_SHUTDOWN'] ?? 0)) {
                $report['notes'][] = _(
                    'Capone was set to shut the machine down after the deploy. '
                    . 'Deploy by Hardware Model does not do that.'
                );
            }
            // Off means that an administrator turned it off. The upgrade must
            // not turn deploys with no login on again.
            if (!$plugin
                || 1 !== (int)$plugin[0]['pInstalled']
                || 1 !== (int)$plugin[0]['pState']
            ) {
                $report['missed'][] = _(
                    'The Capone plugin was not installed and active, so no '
                    . 'rule was converted.'
                );
                return $report;
            }
            // The dmidecode field Capone compared, and the rule source that
            // holds the same value.
            $sources = [
                'system-product-name' => 'sysproduct',
                'system-version' => 'sysversion',
                'baseboard-product-name' => 'mbproductname',
                'system-serial-number' => 'sysserial',
                'chassis-asset-tag' => 'caseasset'
            ];
            $dmi = trim((string)($settings['FOG_PLUGIN_CAPONE_DMI'] ?? ''));
            if (!isset($sources[$dmi])) {
                $report['missed'][] = '' === $dmi
                    ? _('Capone had no DMI field set, so no rule was converted.')
                    : sprintf(
                        /* translators: %s is a dmidecode field name */
                        _('Capone compared the DMI field "%s". A hardware model rule cannot, so no rule was converted.'),
                        $dmi
                    );
                return $report;
            }
            $source = $sources[$dmi];
            $keys = [];
            foreach ($rows as $row) {
                $typed = (string)$row['cKey'];
                $pattern = \FOG\Util\HardwareModelMatcher::normalize($typed);
                $why = \FOG\Util\HardwareModelMatcher::ruleRefusal($source, 'exact', $pattern);
                // The columns are utf8mb3. An entity can decode to a
                // character they do not hold, and the insert would then fail
                // the whole upgrade.
                if (null === $why && 0 !== preg_match('/[\x{10000}-\x{10FFFF}]/u', $pattern)) {
                    $why = _('The key holds a character that the database cannot store.');
                }
                if (null === $why && null === $row['imageID']) {
                    $why = _('The rule has no image, or its image is gone.');
                }
                if (null !== $why) {
                    $report['missed'][] = sprintf('"%s": %s', $typed, $why);
                    continue;
                }
                if (!isset($keys[$pattern])) {
                    $keys[$pattern] = [
                        'name' => (string)preg_replace(
                            '/^\s+|\s+$/u',
                            '',
                            html_entity_decode($typed, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                        ),
                        'rows' => 0,
                        'images' => []
                    ];
                }
                $keys[$pattern]['rows']++;
                $keys[$pattern]['images'][(int)$row['imageID']] = true;
            }
            // The rules that name a manufacturer, as they are before the
            // conversion. They win over a rule of any manufacturer.
            $own = \FOG\Util\HardwareModelAssignment::catalog();
            $own['rules'] = array_filter(
                $own['rules'],
                static function (array $rule): bool {
                    return null !== $rule['manufacturer'];
                }
            );
            $own['manufacturers'] = array_intersect_key(
                $own['manufacturers'],
                array_flip(array_column($own['rules'], 'manufacturer'))
            );
            $placeholders = array_map(
                [\FOG\Util\HardwareModelMatcher::class, 'normalize'],
                \FOG\Base\SmbiosIdentity::PLACEHOLDERS
            );
            // The converted images are offered by fog.deploymodel, with no
            // login. They must not get fewer limits than Capone had. $carry
            // is the menu password, the networks and "Not Registered Hosts" of
            // the Capone item itself: they can be copied. $other is every
            // limit that cannot.
            $menu = array_column(
                $read('SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeParentID` FROM `pxeMenu`'),
                null,
                'pxeID'
            );
            $locked = array_column($read('SELECT `pmpMenuID` FROM `pxeMenuPasswords`'), 'pmpMenuID', 'pmpMenuID');
            $networks = [];
            foreach (
                $read(
                    "SELECT `pmsMenuID`, CONCAT(`nsName`, ' (', `nsNetwork`, '/', `nsPrefix`, ')') AS `network`"
                    . ' FROM `pxeMenuScopes` LEFT JOIN `networkScopes` ON `nsID` = `pmsScopeID` ORDER BY `pmsScopeID`'
                ) as $row
            ) {
                $networks[$row['pmsMenuID']][] = (string)$row['network'];
            }
            $limits = static function (int $id) use ($locked, $networks): array {
                $found = [];
                if (isset($locked[$id])) {
                    $found[] = _('a menu password');
                }
                if (isset($networks[$id])) {
                    /* translators: %s is a list of networks */
                    $found[] = sprintf(_('only the networks %s'), implode(', ', $networks[$id]));
                }
                return $found;
            };
            // Only 2 (All Hosts) shows an item to every machine that
            // fog.deploymodel serves. 0 leaves out a pending machine, and
            // every machine when registration is off.
            $shown = static function (array $item): array {
                /* translators: %s is who sees a menu item, such as "Registered Hosts" */
                return 2 === (int)$item['pxeRegOnly'] ? [] : [sprintf(
                    _('shown only with "%s"'),
                    \FOG\Managers\PXEMenuOptionsManager::regText((int)$item['pxeRegOnly'])
                        ?: $item['pxeRegOnly']
                )];
            };
            $capones = array_map(
                'intval',
                array_column($read("SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName` = 'fog.capone'"), 'pxeID')
            );
            $carry = [];
            $other = [];
            foreach ($capones as $id) {
                $carry = array_merge($carry, $limits($id));
                if (0 === (int)$menu[$id]['pxeRegOnly']) {
                    $carry = array_merge($carry, $shown($menu[$id]));
                } else {
                    $other = array_merge($other, $shown($menu[$id]));
                }
                $seen = [];
                for ($up = (int)$menu[$id]['pxeParentID']; $up > 0; $up = (int)$menu[$up]['pxeParentID']) {
                    if (!isset($menu[$up]) || isset($seen[$up])) {
                        $other[] = _('a submenu that never opens');
                        break;
                    }
                    $seen[$up] = true;
                    foreach (array_merge($limits($up), $shown($menu[$up])) as $limit) {
                        $other[] = sprintf(
                            /* translators: %1$s is a submenu, %2$s a limit on it */
                            _('on the submenu "%1$s": %2$s'),
                            $menu[$up]['pxeDesc'] ?: $menu[$up]['pxeName'],
                            $limit
                        );
                    }
                }
            }
            $deploy = array_map(
                'intval',
                array_column(
                    $read("SELECT `pxeID` FROM `pxeMenu` WHERE BINARY `pxeName` = 'fog.deploymodel'"),
                    'pxeID'
                )
            );
            // Why the limits cannot be carried over, '' when they can or when
            // there are none. A copy must take nothing away from anyone, so
            // fog.deploymodel must have no limit and no image to offer yet.
            $blocked = '';
            if ($other || ($carry && 1 !== count($capones))) {
                $blocked = _('only a password, networks and "Not Registered Hosts" on one Capone item can be carried over');
            } elseif ($carry && 1 !== count($deploy)) {
                $blocked = _('the boot menu does not have that entry exactly once');
            } elseif ($carry && array_merge($limits($deploy[0]), $shown($menu[$deploy[0]]))) {
                $blocked = _('that entry has limits of its own');
            } elseif ($carry && $read('SELECT 1 FROM `hardwareModelImageAssoc` LIMIT 1')) {
                $blocked = _('a hardware model has images already');
            }
            $held = false;
            foreach ($keys as $pattern => $key) {
                // PHP makes an integer of an array key such as "5400".
                $pattern = (string)$pattern;
                if (\FOG\Items\HardwareModelRule::anyRuleExists($source, 'exact', $pattern)) {
                    $report['missed'][] = sprintf(
                        /* translators: %s is a Capone key */
                        _('"%s": A rule of any manufacturer for this value is there already. It was not changed, and no image was added.'),
                        $key['name']
                    );
                    continue;
                }
                // After the check above, so a rerun does not blame a limit
                // that the first run carried over.
                if ('' !== $blocked) {
                    $held = true;
                    continue;
                }
                $winners = [];
                foreach ($own['manufacturers'] as $manufacturer) {
                    $found = \FOG\Util\HardwareModelMatcher::match(
                        $manufacturer['name'],
                        [$source => $pattern],
                        $own
                    );
                    $ids = null === $found['modelID'] ? $found['candidates'] : [$found['modelID']];
                    foreach ($ids as $id) {
                        $winners[$id] = '"' . $own['models'][$id] . '"';
                    }
                }
                if ($winners) {
                    $report['notes'][] = sprintf(
                        /* translators: %1$s is a Capone key, %2$s a list of hardware models */
                        _('"%1$s": A rule with a manufacturer matches this value too: %2$s. It wins for the machines of that manufacturer, so set the images of that model by hand.'),
                        $key['name'],
                        implode(', ', $winners)
                    );
                }
                if (in_array($pattern, $placeholders, true)) {
                    $report['notes'][] = sprintf(
                        /* translators: %s is a Capone key */
                        _('"%s": This is a placeholder that firmware ships, not a real value. The rule matches every machine that reports it, as the Capone rule did.'),
                        $key['name']
                    );
                }
                // The first free name: the key, "key (Capone)", then
                // "key (Capone 2)". The column holds 250 characters.
                $n = 0;
                do {
                    $suffix = [0 => '', 1 => ' (Capone)'][$n] ?? " (Capone $n)";
                    $name = mb_substr(
                        $key['name'],
                        0,
                        \FOG\Util\HardwareModelMatcher::MAX_LENGTH - strlen($suffix),
                        'UTF-8'
                    ) . $suffix;
                    $n++;
                } while ($read('SELECT 1 FROM `hardwareModels` WHERE `hwmName` = ?', [$name]));
                $pdo->prepare(
                    'INSERT INTO `hardwareModels` (`hwmName`, `hwmDescription`, `hwmCreatedBy`) VALUES (?, ?, ?)'
                )->execute(
                    [
                        $name,
                        _('Converted from a Capone rule by the upgrade to FOG 1.9.'),
                        \FOG\Audit\Audit::MACHINE_ACTOR
                    ]
                );
                $modelID = (int)$pdo->lastInsertId();
                $pdo->prepare(
                    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
                    . " VALUES (?, NULL, ?, 'exact', ?)"
                )->execute([$modelID, $source, $pattern]);
                $image = $pdo->prepare(
                    'INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (?, ?)'
                );
                foreach (array_keys($key['images']) as $imageID) {
                    $image->execute([$modelID, $imageID]);
                }
                $report['models']++;
                $report['converted'] += $key['rows'];
            }
            // First in its list, so a long list does not cut it.
            if ($held) {
                array_unshift(
                    $report['missed'],
                    sprintf(
                        /* translators: %1$s is a list of limits, %2$s says why they cannot be kept */
                        _('The Capone menu item had limits that "Deploy by Hardware Model" cannot take over, so no rule was converted. The limits: %1$s. Why: %2$s.'),
                        implode('; ', array_merge($carry, $other)),
                        $blocked
                    )
                );
            }
            if ($carry && $report['models'] > 0) {
                // The stored values, as they are. No hash reaches PHP.
                $pdo->prepare(
                    'INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`, `pmpSetBy`, `pmpSetAt`)'
                    . ' SELECT ?, `pmpHash`, `pmpSetBy`, `pmpSetAt` FROM `pxeMenuPasswords` WHERE `pmpMenuID` = ?'
                )->execute([$deploy[0], $capones[0]]);
                $pdo->prepare(
                    'INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`)'
                    . ' SELECT ?, `pmsScopeID` FROM `pxeMenuScopes` WHERE `pmsMenuID` = ?'
                )->execute([$deploy[0], $capones[0]]);
                // 0 or 2 here: another value is in $other, so nothing converts.
                $pdo->prepare('UPDATE `pxeMenu` SET `pxeRegOnly` = ? WHERE `pxeID` = ?')
                    ->execute([(int)$menu[$capones[0]]['pxeRegOnly'], $deploy[0]]);
                array_unshift(
                    $report['notes'],
                    sprintf(
                        /* translators: %s is a list of limits */
                        _('The limits of the Capone menu item were carried over to "Deploy by Hardware Model": %s.'),
                        implode('; ', $carry)
                    )
                );
            }
            return $report;
        };
        return [
            static function () use ($db, $convert) {
                try {
                    $report = $db->transaction($convert);
                } catch (\Throwable $e) {
                    return $e->getMessage();
                }
                if (null === $report) {
                    return true;
                }
                // The conversion is stored. A report that fails must not fail
                // the step.
                try {
                    $text = sprintf(
                        /* translators: %1$d and %2$d count Capone rules, %3$d counts hardware models */
                        _('%1$d of %2$d Capone rule(s) converted to %3$d hardware model(s).'),
                        $report['converted'],
                        $report['rows'],
                        $report['models']
                    );
                    error_log('FOG Capone conversion: ' . $text);
                    foreach (
                        [
                            [_('Not converted:'), $report['missed']],
                            [_('Check:'), $report['notes']]
                        ] as list($head, $lines)
                    ) {
                        if (!$lines) {
                            continue;
                        }
                        // One line for each entry: a stored key can hold a
                        // line break.
                        $lines = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $lines);
                        foreach ($lines as $line) {
                            error_log("FOG Capone conversion: $head $line");
                        }
                        // The row stays readable. The log has every line.
                        $text .= " $head " . implode(' ', array_slice($lines, 0, 50));
                        if (count($lines) > 50) {
                            $text .= ' ' . sprintf(
                                /* translators: %d is a count of report lines */
                                _('And %d more: see the PHP error log.'),
                                count($lines) - 50
                            );
                        }
                    }
                    \FOG\Audit\Audit::record(
                        [
                            'type' => 'schema.capone.convert',
                            'subjectType' => 'schema',
                            'subjectID' => 0,
                            'subjectLabel' => _('Capone rules'),
                            'outcome' => $report['missed']
                                ? \FOG\Audit\Audit::PARTIAL
                                : \FOG\Audit\Audit::ALLOWED,
                            'affectedCount' => $report['models'],
                            'renderable' => 1,
                            'text' => $text
                        ]
                    );
                } catch (\Throwable $e) {
                    error_log('FOG Capone conversion: the report failed: ' . $e->getMessage());
                }
                return true;
            },
            static function () use ($db) {
                $res = $db->query(
                    'SELECT `CONSTRAINT_NAME` AS `n` FROM information_schema.TABLE_CONSTRAINTS'
                    . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'capone'"
                    . " AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
                );
                if (false !== $res->error) {
                    return (string)$db->error;
                }
                $keys = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                foreach ((array)$keys as $key) {
                    if (empty($key['n'])) {
                        continue;
                    }
                    $res = $db->query(
                        'ALTER TABLE `capone` DROP FOREIGN KEY `' . $key['n'] . '`'
                    );
                    if (false !== $res->error) {
                        return (string)$db->error;
                    }
                }
                return true;
            },
            // Every foreign key that points at pxeMenu is CASCADE or SET NULL.
            "DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.capone'",
            'DELETE FROM `globalSettings` WHERE `settingKey` IN ('
            . "'FOG_PLUGIN_CAPONE_DMI', 'FOG_PLUGIN_CAPONE_REGEX', "
            . "'FOG_PLUGIN_CAPONE_SHUTDOWN')",
            // The role grants, as an uninstall removes them
            // (Authorization::purgePermissions()).
            "DELETE FROM `rolePermissions` WHERE `rpName` = 'capone'"
            . " OR `rpName` LIKE 'capone.%'",
            "DELETE FROM `plugins` WHERE LOWER(`pName`) = 'capone'",
        ];
    },
];
