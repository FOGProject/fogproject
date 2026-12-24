<?php
// The location plugin is retired (#3688). This converts its locations to sites
// with no network, pins their hosts to them, then removes what the plugin left,
// except the `location` and `locationAssoc` tables: their rows stay.
//
// PluginRetirement::retire() holds the rules that every retirement has: one
// transaction, only an active plugin, one Audit Log row, safe to run again.
//
// A location with its own storage node that exists becomes a site with that
// node, else one with its storage group, as ScopeMigration::sourceFor() of the
// plugin did. With neither it does not convert, and its hosts keep the site
// they have.
//
// A pin that a host has already is replaced, because Location won over it. An
// old table can link a host to several locations. LocationChangeItems then
// walked Route::getList('locationassociation'), which has no name column and so
// is in the order of laID, and each location that gave a node replaced the one
// before it. So the last link wins, and one whose location gave no node wins
// only when no other did.
//
// NetworkScopes::MAX_SCOPES is no limit on the boot path or on the host page:
// both read NetworkScopeManager::all(). Only the DHCP Scopes page stops there.
// So every location with hosts converts, whatever the count, and a location
// with no hosts converts only below the limit.
return [
    'id' => 'gh3688-retire-location',
    'requires' => [
        'gh2892-site-boot-files', 'gh2959-host-site-scope',
        'gh2960-scope-storage-group', 'gh3688-site-without-network'
    ],
    'run' => function (): array {
        $convert = static function (): array {
            $rows = [\FOG\Db\PluginRetirement::class, 'rows'];
            $run = [\FOG\Db\PluginRetirement::class, 'run'];
            $locations = array_column(
                $rows(
                    'SELECT `lID`, `lName`, `lDesc`, `lTftpEnabled`, `lStorageNodeID`, `ngmID`, `ngID`,'
                    . ' (SELECT COUNT(*) FROM `nfsGroupMembers` AS `e`'
                    . " WHERE `e`.`ngmGroupID` = `ngID` AND `e`.`ngmIsEnabled` = '1'"
                    . ' AND `e`.`ngmMaxClients` > 0) AS `enabled`'
                    . ' FROM `location` LEFT JOIN `nfsGroupMembers` ON `ngmID` = `lStorageNodeID`'
                    . ' LEFT JOIN `nfsGroups` ON `ngID` = `lStorageGroupID` ORDER BY `lID`'
                ),
                null,
                'lID'
            );
            $links = \FOG\Db\PluginRetirement::hasTables('locationAssoc') ? $rows(
                'SELECT `hostID`, `laLocationID` FROM `locationAssoc`'
                . ' JOIN `hosts` ON `hostID` = `laHostID` ORDER BY `laID`'
            ) : [];
            // host => [location, whether it gave a node]
            $winners = [];
            $unplaced = [];
            foreach ($links as $link) {
                $l = $locations[$link['laLocationID']] ?? null;
                if (null === $l) {
                    continue;
                }
                if (null === $l['ngmID'] && null === $l['ngID']) {
                    $unplaced[$l['lID']][$link['hostID']] = true;
                    continue;
                }
                // The plugin needed a name, and the group also for a location
                // with a node.
                $gave = '' !== trim((string)$l['lName']) && null !== $l['ngID']
                    && ((int)$l['lStorageNodeID'] > 0 ? null !== $l['ngmID'] : $l['enabled'] > 0);
                if ($gave || empty($winners[$link['hostID']][1])) {
                    $winners[$link['hostID']] = [$l['lID'], $gave];
                }
            }
            $hosts = [];
            foreach ($winners as $hostID => $winner) {
                $hosts[$winner[0]][] = $hostID;
            }
            // Text that the DHCP Scopes page accepts: see NetworkScopes::TEXT.
            $clean = static function ($text): string {
                return trim((string)preg_replace('/[\p{C}\x{10000}-\x{10FFFF}]+/u', ' ', (string)$text));
            };
            $max = \FOG\Net\NetworkScopes::MAX_SCOPES;
            $total = (int)$rows('SELECT COUNT(*) AS `n` FROM `networkScopes`')[0]['n'];
            $report = ['text' => '', 'count' => 0, 'missed' => [], 'notes' => []];
            // The locations with hosts come first, so they get the places.
            foreach (array_keys($hosts + $locations) as $id) {
                $l = $locations[$id];
                if (null === $l['ngmID'] && null === $l['ngID']) {
                    $report['missed'][] = sprintf(
                        /* translators: %1$s is a location, %2$d counts hosts */
                        _('"%1$s": It has no storage node and no storage group that exist. Its %2$d host(s) do not get a site from it.'),
                        $l['lName'],
                        count($unplaced[$id] ?? [])
                    );
                    continue;
                }
                if (!isset($hosts[$id]) && $total >= $max) {
                    $report['missed'][] = sprintf(
                        /* translators: %1$s is a location, %2$d counts scopes */
                        _('"%1$s": It has no hosts, and FOG has %2$d scopes, the most that the DHCP Scopes page can manage.'),
                        $l['lName'],
                        $total
                    );
                    continue;
                }
                // The first free name: the location, "location (Location)",
                // then "location (Location 2)". Characters, not bytes. The
                // database compares as the unique key does.
                $n = 0;
                $base = $clean($l['lName']);
                $base = '' === $base ? "Location $id" : $base;
                do {
                    $suffix = [0 => '', 1 => ' (Location)'][$n] ?? " (Location $n)";
                    $name = rtrim(
                        mb_substr($base, 0, \FOG\Net\NetworkScopes::NAME_MAX - strlen($suffix), 'UTF-8')
                    ) . $suffix;
                    $n++;
                } while ($rows('SELECT 1 FROM `networkScopes` WHERE `nsName` = ?', [$name]));
                // The row that NetworkScopeManager::add() stores for such a
                // site. The other columns have the default that it writes.
                $run(
                    'INSERT INTO `networkScopes` (`nsName`, `nsDescription`, `nsKind`, `nsNetwork`, `nsPrefix`,'
                    . ' `nsRangeStart`, `nsRangeEnd`, `nsFamily`, `nsStorageGroupID`, `nsBootFiles`,'
                    . ' `nsCreatedAt`, `nsEnabled`)'
                    . " VALUES (?, ?, 'relay', NULL, NULL, '', '', 'v4', ?, ?, ?, 0)",
                    [
                        $name,
                        rtrim(
                            mb_substr($clean($l['lDesc']), 0, \FOG\Net\NetworkScopes::DESCRIPTION_MAX, 'UTF-8')
                        ),
                        null === $l['ngmID'] ? $l['ngID'] : null,
                        // An ENUM in an old table: read as text, never as SQL.
                        (int)('1' === (string)$l['lTftpEnabled']),
                        \FOG\Base\FOGBase::storageNow()
                    ]
                );
                $scopeID = (int)$rows('SELECT LAST_INSERT_ID() AS `id`')[0]['id'];
                if (null !== $l['ngmID']) {
                    $run(
                        'INSERT INTO `networkScopeNodes` (`nsnScopeID`, `nsnNodeID`) VALUES (?, ?)',
                        [$scopeID, $l['ngmID']]
                    );
                }
                $total++;
                $report['count']++;
                foreach (array_chunk($hosts[$id] ?? [], 500) as $chunk) {
                    $in = implode(',', array_map('intval', $chunk));
                    foreach (
                        $rows(
                            'SELECT `hostName`, `nsName` FROM `hosts` JOIN `networkScopes`'
                            . " ON `nsID` = `hostSiteScopeID` WHERE `hostID` IN ($in) ORDER BY `hostID`"
                        ) as $pinned
                    ) {
                        $report['notes'][] = sprintf(
                            /* translators: %1$s is a host, %2$s and %3$s are sites */
                            _('"%1$s": Its site was "%2$s", but Location won over it. Its site is now "%3$s".'),
                            $pinned['hostName'],
                            $pinned['nsName'],
                            $name
                        );
                    }
                    $run("UPDATE `hosts` SET `hostSiteScopeID` = ? WHERE `hostID` IN ($in)", [$scopeID]);
                }
            }
            if ($report['count'] > 0 && $total > $max) {
                // First in its list, so a long list does not cut it.
                array_unshift(
                    $report['notes'],
                    sprintf(
                        /* translators: %1$d and %2$d count scopes */
                        _('FOG has %1$d scopes. The DHCP Scopes page shows only the first %2$d, and it saves no scope until you delete some. Every host still uses its site.'),
                        $total,
                        $max
                    )
                );
            }
            $report['text'] = sprintf(
                /* translators: %1$d and %2$d count locations, %3$d counts hosts */
                _('%1$d of %2$d location(s) converted to sites with no network. %3$d host(s) are pinned to them.'),
                $report['count'],
                count($locations),
                count($winners)
            );
            return $report;
        };
        return [
            static function () use ($convert) {
                return \FOG\Db\PluginRetirement::retire(
                    'location',
                    _('Locations'),
                    ['FOG_SNAPIN_LOCATION_SEND_ENABLED'],
                    [
                        'system' => _('The plugin system was turned off, so no location was converted.'),
                        'plugin' => _('The Location plugin was not installed and active, so no location was converted.')
                    ],
                    $convert
                );
            },
            static function () {
                return \FOG\Db\PluginRetirement::dropForeignKeys('locationAssoc', 'location');
            },
            // The role grants, as an uninstall removes them
            // (Authorization::purgePermissions()).
            "DELETE FROM `rolePermissions` WHERE `rpName` = 'location'"
            . " OR `rpName` LIKE 'location.%'"
        ];
    },
];
