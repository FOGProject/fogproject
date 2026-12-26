<?php
// The ou plugin is retired (#3688). This writes the OU of each linked host into
// the host's own Organizational Unit, then removes what the plugin left, except
// the `ou` and `ouAssoc` tables: Directory Groups imports from them when it is
// installed.
//
// PluginRetirement::retire() holds the rules that every retirement has: one
// transaction, only an active plugin, one Audit Log row, safe to run again.
//
// The plugin replaced the host's OU at each check-in, so its OU replaces the
// host's own here. An old table can link a host to several OUs. OUChangeItems
// then walked Route::getList('ouassociation'), which has no name column and so
// is in the order of oaID, and each valid OU replaced the one before it. So the
// last link to an OU with a name and a DN wins. An OU with no name or no DN was
// not valid: a link to it changes nothing here, and the report names it.
//
// A host in the core group of a directory group keeps its OU: Directory Groups
// writes that one. Only `hostADOU` changes. It is a longtext, so each DN fits.
return [
    'id' => 'gh3688-retire-ou',
    'requires' => [],
    'run' => function (): array {
        $convert = static function (): array {
            $rows = [\FOG\Db\PluginRetirement::class, 'rows'];
            $managed = [];
            if (\FOG\Db\PluginRetirement::isActive('directorygroups')
                && \FOG\Db\PluginRetirement::hasTables('directoryOUs', 'groupMembers')
                && \FOG\Db\DatabaseManager::getColumns('directoryOUs', 'doGroupID')
            ) {
                $managed = array_column(
                    $rows(
                        'SELECT DISTINCT `gmHostID` FROM `groupMembers`'
                        . ' JOIN `directoryOUs` ON `doGroupID` = `gmGroupID`'
                    ),
                    'gmHostID',
                    'gmHostID'
                );
            }
            $report = ['text' => '', 'count' => 0, 'missed' => [], 'notes' => []];
            $winners = [];
            if (\FOG\Db\PluginRetirement::hasTables('ouAssoc')) {
                foreach (
                    $rows(
                        'SELECT `hostID`, `hostName`, `hostADOU`, `ouName`, `ouDN` FROM `ouAssoc`'
                        . ' JOIN `ou` ON `ouID` = `oaOUID` JOIN `hosts` ON `hostID` = `oaHostID` ORDER BY `oaID`'
                    ) as $row
                ) {
                    if ('' !== trim((string)$row['ouName']) && '' !== trim((string)$row['ouDN'])) {
                        $winners[$row['hostID']] = $row;
                        continue;
                    }
                    $report['missed'][] = sprintf(
                        /* translators: %1$s is a host, %2$s is the name of an OU, %3$s is its DN */
                        _('"%1$s": It does not get the OU "%2$s" (DN "%3$s"), because that OU has no name or no DN.'),
                        $row['hostName'],
                        $row['ouName'],
                        $row['ouDN']
                    );
                }
            }
            $byDN = [];
            foreach ($winners as $hostID => $row) {
                $differs = $row['hostADOU'] !== $row['ouDN'];
                // With no OU of its own, a managed host used the one of the plugin.
                if (isset($managed[$hostID]) && '' !== trim((string)$row['hostADOU'])) {
                    if ($differs) {
                        $report['missed'][] = sprintf(
                            /* translators: %1$s is a host, %2$s and %3$s are OUs */
                            _('"%1$s": Directory Groups manages this host, so it keeps the OU "%2$s". The OU plugin gave it "%3$s".'),
                            $row['hostName'],
                            $row['hostADOU'],
                            $row['ouDN']
                        );
                    }
                    continue;
                }
                $byDN[$row['ouDN']][] = (int)$hostID;
                $report['count']++;
                if ($differs && '' !== trim((string)$row['hostADOU'])) {
                    $report['notes'][] = sprintf(
                        /* translators: %1$s is a host, %2$s and %3$s are OUs */
                        _('"%1$s": Its own OU was "%2$s", but the OU plugin won over it. It is now "%3$s".'),
                        $row['hostName'],
                        $row['hostADOU'],
                        $row['ouDN']
                    );
                }
            }
            foreach ($byDN as $dn => $hostIDs) {
                foreach (array_chunk($hostIDs, 500) as $chunk) {
                    \FOG\Db\PluginRetirement::run(
                        'UPDATE `hosts` SET `hostADOU` = ? WHERE `hostID` IN (' . implode(',', $chunk) . ')',
                        [(string)$dn]
                    );
                }
            }
            $report['text'] = sprintf(
                /* translators: %d counts hosts */
                _('%d host(s) have the OU of the OU plugin as their own Organizational Unit.'),
                $report['count']
            );
            return $report;
        };
        return [
            static function () use ($convert) {
                return \FOG\Db\PluginRetirement::retire(
                    'ou',
                    _('OU plugin'),
                    [],
                    [
                        'system' => _('The plugin system was turned off, so no OU was converted.'),
                        'plugin' => _('The OU plugin was not installed and active, so no OU was converted.')
                    ],
                    $convert
                );
            },
            static function () {
                return \FOG\Db\PluginRetirement::removeLeftovers('ou', 'ouAssoc', 'ou');
            }
        ];
    },
];
