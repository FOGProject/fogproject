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
