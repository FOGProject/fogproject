<?php
// The capone plugin is retired (#3584). This converts its rules to hardware
// models, then removes what it left, except the `capone` table: its rows stay.
//
// The first statement is one transaction: the conversion, its Audit Log row
// and the delete of the plugins row and the settings. If it fails, the step
// stops there with nothing converted and nothing removed. With no active row
// and no setting, the conversion was decided before, so a rerun after an
// interruption converts nothing and reports nothing. The row alone does not
// show that: Plugin::getPlugins() inserts a blank one at each boot while the
// release still bundles capone. The later statements remove the menu item with
// its limits, so the conversion must not run again after them.
//
// Each distinct key becomes one hardware model with its images and one exact
// rule of any manufacturer, because Capone compared one DMI value and no
// manufacturer.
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
    'requires' => ['gh3584-rule-any-manufacturer', 'gh3584-model-shutdown'],
    'run' => function (): array {
        // This file loads inside Schema, so self::$DB is the application's
        // handle, as in schema-named.php.
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        $read = static function (string $sql, array $values = []) use ($db): array {
            $q = $db->link()->prepare($sql);
            $q->execute($values);
            return $q->fetchAll(\PDO::FETCH_ASSOC);
        };
        $owned = "'FOG_PLUGIN_CAPONE_DMI', 'FOG_PLUGIN_CAPONE_REGEX', 'FOG_PLUGIN_CAPONE_SHUTDOWN'";
        // The limits of the Capone menu item, which fog.deploymodel must not
        // have fewer of. 'carry' is what can be copied from the item 'from' to
        // the item 'to': a menu password, networks and "Not Registered Hosts"
        // of the Capone item itself. 'limits' is every limit, in words.
        // 'blocked' says why nothing may convert, '' when it may.
        $menuLimits = static function () use ($read): array {
            $menu = array_column(
                $read('SELECT `pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeParentID` FROM `pxeMenu`'),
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
                return 2 === (int)$item['pxeRegOnly'] ? [] : [sprintf(
                    /* translators: %s is who sees a menu item, such as "Registered Hosts" */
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
            $above = false;
            foreach ($capones as $id) {
                $carry = array_merge($carry, $limits($id));
                if (0 === (int)$menu[$id]['pxeRegOnly']) {
                    $carry = array_merge($carry, $shown($menu[$id]));
                } else {
                    $other = array_merge($other, $shown($menu[$id]));
                }
                // Parameters run in place of the item's kernel line, so they
                // can hold a check. Every Capone version left them empty. They
                // are not reported: they can hold a secret.
                if ('' !== trim((string)$menu[$id]['pxeParams'])) {
                    $other[] = _('its own parameters');
                }
                $seen = [];
                for ($up = (int)$menu[$id]['pxeParentID']; $up > 0; $up = (int)$menu[$up]['pxeParentID']) {
                    // A loop, or a submenu that is gone: it never opens.
                    if (!isset($menu[$up]) || isset($seen[$up])) {
                        $above = true;
                        break;
                    }
                    $seen[$up] = true;
                    foreach (array_merge($limits($up), $shown($menu[$up])) as $limit) {
                        $above = true;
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
            // A copy must take nothing away from anyone, so fog.deploymodel
            // must have no limit and no image to offer yet.
            $blocked = '';
            if ($above) {
                $blocked = _('a submenu above it has a limit');
            } elseif ($other || ($carry && 1 !== count($capones))) {
                $blocked = _('only a password, networks and "Not Registered Hosts" on one Capone item can be carried over');
            } elseif ($carry && 1 !== count($deploy)) {
                $blocked = _('the boot menu does not have that entry exactly once');
            } elseif ($carry && array_merge($limits($deploy[0]), $shown($menu[$deploy[0]]))) {
                $blocked = _('that entry has limits of its own');
            } elseif ($carry && $read('SELECT 1 FROM `hardwareModelImageAssoc` LIMIT 1')) {
                $blocked = _('a hardware model has images already');
            }
            return [
                'carry' => $carry,
                'limits' => array_merge($carry, $other),
                'blocked' => $blocked,
                'from' => $capones[0] ?? 0,
                'to' => $deploy[0] ?? 0
            ];
        };
        // Returns null when there is nothing to convert or to report, else
        // the counts, what did not convert, and what to know about the rest.
        $convert = static function () use ($db, $read, $menuLimits, $owned): ?array {
            if (!$read(
                'SELECT 1 FROM information_schema.TABLES'
                . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'capone'"
            )) {
                return null;
            }
            // The 1.5 table has 0 for no image. The join gives NULL for that,
            // and for an image that is gone.
            $rows = $read(
                'SELECT `cKey`, `imageID`, `imagePath`, `imageTypeID`, `osName` FROM `capone`'
                . ' LEFT JOIN `images` ON `imageID` = `cImageID`'
                . ' LEFT JOIN `os` ON `osID` = `imageOSID` ORDER BY `cID`'
            );
            $plugin = $read(
                "SELECT `pInstalled`, `pState` FROM `plugins` WHERE LOWER(`pName`) = 'capone'"
            );
            $active = $plugin && 1 === (int)$plugin[0]['pInstalled'] && 1 === (int)$plugin[0]['pState'];
            $settings = array_column(
                $read("SELECT `settingKey`, `settingValue` FROM `globalSettings` WHERE `settingKey` IN ($owned)"),
                'settingValue',
                'settingKey'
            );
            // The second: decided before, see the top of the file.
            if (!$rows || (!$active && !$settings)) {
                return null;
            }
            $report = [
                'rows' => count($rows),
                'converted' => 0,
                'models' => 0,
                'missed' => [],
                'notes' => []
            ];
            // Capone had one setting for every rule, so each new model gets it.
            $shutdown = 1 === (int)($settings['FOG_PLUGIN_CAPONE_SHUTDOWN'] ?? 0);
            if ($shutdown) {
                $report['notes'][] = _(
                    'Capone was set to shut the machine down after the deploy. '
                    . '"Shut down after deploy" is on for each hardware model that '
                    . 'the upgrade made from a Capone rule. Set it on a model that '
                    . 'you make yourself.'
                );
            }
            // Off means that an administrator turned it off. The upgrade must
            // not turn deploys with no login on again. The switch of the
            // plugin system turns every plugin off, and no row is off, as in
            // FOGBase::getActivePlugins(). It is read here and not through
            // getSetting(), whose cache can be older than this transaction.
            $switch = $read("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_PLUGINSYS_ENABLED'");
            if (!trim((string)($switch[0]['settingValue'] ?? ''))) {
                $report['missed'][] = _('The plugin system was turned off, so no rule was converted.');
                return $report;
            }
            if (!$active) {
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
                if ('0' === $pattern) {
                    // if (!$key) in the plugin: it answered no such computer.
                    $why = _('Capone read this key as no key.');
                }
                // The columns are utf8mb3. An entity can decode to a
                // character they do not hold, and the insert would then fail
                // the whole upgrade.
                if (null === $why && 0 !== preg_match('/[\x{10000}-\x{10FFFF}]/u', $pattern)) {
                    $why = _('The key holds a character that the database cannot store.');
                }
                if (null === $why && null === $row['imageID']) {
                    $why = _('The rule has no image, or its image is gone.');
                }
                // Capone left out an image that Image::isValid() or
                // OS::isValid() refused. These are the fields they require.
                if (null === $why && '' === trim((string)$row['osName'])) {
                    $why = _('The operating system of the image is not valid.');
                }
                if (null === $why && ('' === trim((string)$row['imagePath']) || (int)$row['imageTypeID'] < 1)) {
                    $why = _('The image has no path or no image type.');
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
            // The rules that name a manufacturer, in the order that
            // gh3829-hardware-rule-order gives them: before each rule of any
            // manufacturer. Read here, not with
            // HardwareModelAssignment::catalog(), which reads hwrOrder. That
            // column does not exist yet.
            $own = [];
            foreach (
                $read(
                    'SELECT `hwrManufacturerID`, `hwfName`, `hwrModelID`, `hwmName`, `hwrSource`, `hwrMode`, `hwrPattern`'
                    . ' FROM `hardwareModelRules`'
                    . ' INNER JOIN `hardwareManufacturers` ON `hwfID` = `hwrManufacturerID`'
                    . ' INNER JOIN `hardwareModels` ON `hwmID` = `hwrModelID`'
                    . " ORDER BY `hwrMode` <> 'exact', `hwrID`"
                ) as $row
            ) {
                $maker = (int)$row['hwrManufacturerID'];
                $own['manufacturers'][$maker] = ['name' => (string)$row['hwfName']];
                $own['models'][(int)$row['hwrModelID']] = (string)$row['hwmName'];
                $own['rules'][] = [
                    'model' => (int)$row['hwrModelID'],
                    'manufacturer' => $maker,
                    'source' => (string)$row['hwrSource'],
                    'mode' => (string)$row['hwrMode'],
                    'pattern' => (string)$row['hwrPattern']
                ];
            }
            $placeholders = array_map(
                [\FOG\Util\HardwareModelMatcher::class, 'normalize'],
                \FOG\Base\SmbiosIdentity::PLACEHOLDERS
            );
            $menu = $menuLimits();
            $held = false;
            foreach ($keys as $pattern => $key) {
                // PHP makes an integer of an array key such as "5400".
                $pattern = (string)$pattern;
                // The database compares as HardwareModelRule::anyRuleExists()
                // does: "CAFÉ" is equal to "CAFE". The matcher sees two values.
                $same = array_column(
                    $read(
                        'SELECT `hwrPattern` FROM `hardwareModelRules` WHERE `hwrManufacturerID` IS NULL'
                        . " AND `hwrSource` = ? AND `hwrMode` = 'exact' AND `hwrPattern` = ?",
                        [$source, $pattern]
                    ),
                    'hwrPattern'
                );
                if (in_array($pattern, $same, true)) {
                    $report['missed'][] = sprintf(
                        /* translators: %s is a Capone key */
                        _('"%s": A rule of any manufacturer for this value is there already. It was not changed, and no image was added.'),
                        $key['name']
                    );
                    continue;
                }
                if ($same) {
                    $report['missed'][] = sprintf(
                        /* translators: %1$s is a Capone key, %2$s the value of a rule */
                        _('"%1$s": The database treats this value as equal to the rule "%2$s", so it cannot have its own rule. A computer that reports it does not match that rule.'),
                        $key['name'],
                        $same[0]
                    );
                    continue;
                }
                if ('' !== $menu['blocked']) {
                    $held = true;
                    continue;
                }
                $winners = [];
                foreach ($own['manufacturers'] ?? [] as $manufacturer) {
                    $id = \FOG\Util\HardwareModelMatcher::match(
                        $manufacturer['name'],
                        [$source => $pattern],
                        $own
                    )['modelID'];
                    if (null !== $id) {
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
                $pdo = $db->link();
                $pdo->prepare(
                    'INSERT INTO `hardwareModels` (`hwmName`, `hwmDescription`, `hwmCreatedBy`, `hwmShutdown`)'
                    . ' VALUES (?, ?, ?, ?)'
                )->execute(
                    [
                        $name,
                        _('Converted from a Capone rule by the upgrade to FOG 1.9.'),
                        \FOG\Audit\Audit::MACHINE_ACTOR,
                        (int)$shutdown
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
                $line = sprintf(
                    /* translators: %s says why */
                    _('The limits of the Capone menu item could not be copied to "Deploy by Hardware Model", so no rule was converted: %s.'),
                    $menu['blocked']
                );
                if ($menu['limits']) {
                    /* translators: %s is a list of limits */
                    $line .= ' ' . sprintf(_('The limits: %s.'), implode('; ', $menu['limits']));
                }
                array_unshift($report['missed'], $line);
            }
            if ($menu['carry'] && $report['models'] > 0) {
                // Not PxeMenuPassword::copy(): it replaces who set it and when.
                $db->link()->prepare(
                    'INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`, `pmpSetBy`, `pmpSetAt`)'
                    . ' SELECT ?, `pmpHash`, `pmpSetBy`, `pmpSetAt` FROM `pxeMenuPasswords` WHERE `pmpMenuID` = ?'
                )->execute([$menu['to'], $menu['from']]);
                // A failed write throws in a transaction.
                (new \FOG\Managers\NetworkScopeManager())->copyMenuScopes($menu['from'], $menu['to']);
                // 0 or 2 here: another value is a limit that blocks.
                $db->link()->prepare(
                    'UPDATE `pxeMenu` AS `t` JOIN `pxeMenu` AS `f` ON `f`.`pxeID` = ?'
                    . ' SET `t`.`pxeRegOnly` = `f`.`pxeRegOnly` WHERE `t`.`pxeID` = ?'
                )->execute([$menu['from'], $menu['to']]);
                array_unshift(
                    $report['notes'],
                    sprintf(
                        /* translators: %s is a list of limits */
                        _('The limits of the Capone menu item were carried over to "Deploy by Hardware Model": %s.'),
                        implode('; ', $menu['carry'])
                    )
                );
            }
            return $report;
        };
        $write = static function (array $lines): void {
            foreach ($lines as $line) {
                error_log("FOG Capone conversion: $line");
            }
        };
        // Writes the Audit Log row. Returns the lines that are still to be
        // written to the error log, after the commit.
        $record = static function (array $report) use ($write): array {
            $text = sprintf(
                /* translators: %1$d and %2$d count Capone rules, %3$d counts hardware models */
                _('%1$d of %2$d Capone rule(s) converted to %3$d hardware model(s).'),
                $report['converted'],
                $report['rows'],
                $report['models']
            );
            $log = [$text];
            foreach (
                [
                    [_('Not converted:'), $report['missed']],
                    [_('Check:'), $report['notes']]
                ] as list($head, $lines)
            ) {
                if (!$lines) {
                    continue;
                }
                // One line for each entry: a stored key can hold a line break.
                $lines = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $lines);
                foreach ($lines as $line) {
                    $log[] = "$head $line";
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
            // A row that cannot be stored must not stop the upgrade: record()
            // then answers false.
            $stored = \FOG\Audit\Audit::record(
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
            if (false === $stored) {
                // The only report now, so a crash after the commit must not
                // lose it.
                $write($log);
                return [];
            }
            return $log;
        };
        return [
            static function () use ($db, $convert, $record, $write, $owned) {
                try {
                    $log = $db->transaction(
                        static function () use ($db, $convert, $record, $owned): array {
                            $report = $convert();
                            $log = null === $report ? [] : $record($report);
                            $db->query("DELETE FROM `plugins` WHERE LOWER(`pName`) = 'capone'");
                            $db->query("DELETE FROM `globalSettings` WHERE `settingKey` IN ($owned)");
                            return $log;
                        }
                    );
                } catch (\Throwable $e) {
                    return $e->getMessage();
                }
                $write($log);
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
            // The role grants, as an uninstall removes them
            // (Authorization::purgePermissions()).
            "DELETE FROM `rolePermissions` WHERE `rpName` = 'capone'"
            . " OR `rpName` LIKE 'capone.%'"
        ];
    },
];
