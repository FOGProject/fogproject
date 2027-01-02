<?php
/**
 * Resolves what a host is actually assigned, host-direct plus group-granted.
 *
 * PHP version 7.4+
 *
 * @category Resolver
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Assign;

use FOG\Base\FOGBase;
use FOG\Items\BundleItem;
use FOG\Items\Software;

/**
 * Resolves what a host is actually assigned, host-direct plus group-granted.
 *
 * ADR 0038. A group GRANTS a snapin, a printer or a module; it does not copy
 * rows onto whichever hosts happened to be members when a button was pressed.
 * The grant is a row keyed by group (`groupSnapinAssoc`, `groupPrinterAssoc`,
 * `groupModuleAssoc`), and what a given host ends up with is computed here,
 * from that grant plus the host's own direct associations.
 *
 * Modules are the one of the three that is a SWITCH rather than a thing, so
 * they resolve in more tiers than the other two and a host may hold one OFF
 * against every group that grants it. resolveModules() carries the reasoning.
 *
 * ONE function answers it, for every caller -- task creation, the client's
 * printer request, and any UI preview. Three sorts in three files drift, and
 * the symptom is a preview that does not match what runs, which is
 * unfalsifiable from a bug report and miserable to diagnose. The precedent is
 * SiteScope::_inScopeSelect(), whose docblock states the same reasoning for
 * the same reason.
 *
 * TWO THINGS HERE ARE LOAD-BEARING AND BOTH LOOK LIKE STYLE.
 *
 * 1. THE UNIT IS A SET OF HOSTS, NOT A HOST. GH-707 was exactly this: the
 *    "all snapins" path queried snapinAssoc once per member host inside a
 *    loop -- a thousand round trips for a thousand-host group. A resolver
 *    whose natural unit is one host reintroduces that the first time a group
 *    task calls it. The single-host client path passes a one-element array.
 *
 * 2. IT READS THE ASSOCIATION TABLES DIRECTLY, NOT THROUGH THEIR MANAGERS.
 *    FOGController::buildQuery() walks $databaseFieldClassRelationships
 *    TRANSITIVELY and folds a fourth-element filter into the WHERE rather
 *    than the ON, so every query whose class chain reaches Host picks up
 *    `AND hostMAC.hmPrimary = '1'` from Host's own MACAddressAssociation
 *    declaration. That turns the LEFT JOIN into an effective inner one and
 *    silently drops every host with no primary MAC -- measured on the 1.5
 *    lab as 95 rows where the raw COUNT(*) was 1000. There is no flag that
 *    suppresses it; PR #1233 fixed the same problem the same way. A resolver
 *    that silently omits a host is a printer resolver that strips that host's
 *    printers, so this is not a performance note.
 *
 * ORDER (decision 6). Host-direct first, then group-granted, then bundles
 * (#2707; snapins, software and printers only):
 *
 *   1. host-direct, by the association's sequence, then by its id.
 *   2. group-granted, groups by `groupOrder`, then `groupName`, then
 *      `groupID`; within a group by the grant's own sequence, then its id.
 *   3. the host's own bundles, by `baSequence`, then `baID`; within a bundle
 *      by `biSequence`, then `biID`.
 *   4. each group's bundles, groups in the order of tier 2; within a group
 *      by `gbaSequence`, then `gbaID`; within a bundle as in tier 3.
 *   5. the bundles the host's hardware model grants (#3178), by `hmbaID`;
 *      within a bundle as in tier 3.
 *
 * A bundle printer joins the list but never sets the default printer.
 *
 * The id tiebreaks are not decoration. `saSequence` defaults to 0 and
 * Host::loadSnapins() orders by sequence alone, so any two rows both sitting
 * at 0 -- which is every row Group::addSnapin() wrote before
 * appendSnapinSequence() numbered them -- come back in whatever order the
 * engine chose. Ordering groups on NAME alone was rejected outright: renaming
 * a group must not silently reorder what installs on a thousand machines.
 *
 * DEDUPLICATION TAKES THE HOST'S POSITION (decision 7). A snapin reached both
 * directly and through a group appears once, where the host put it. A group
 * grant does not get to move an order an admin chose. It is done here rather
 * than by leaning on `UNIQUE (stJobID, stSnapinID)`, because insertBatch()
 * UPSERTS -- a duplicate reaching the insert would overwrite the sequence
 * silently instead of being rejected.
 *
 * FAILURE THROWS. It never returns an empty list to mean failure (decision
 * 9). Under printer level `ar` the resolved list is authoritative in both
 * directions -- the client removes what is not on it -- so a resolver that
 * errs by returning nothing strips printers from every machine that polls,
 * one machine at a time, for as long as nobody notices. The shipped client
 * (fog-client 0.13.0, Modules/PrinterManager/PrinterManager.cs) does bail on
 * `if (data.Error) return;` before touching a printer, so an exception is
 * genuinely safe; an empty list that reaches the wire as the string `np` is
 * not, because `np` is the one and only removal-on-empty trigger there.
 *
 * @category Resolver
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Resolver extends FOGBase
{
    /**
     * The printer levels a host can store: 0 off, 1 add/remove managed
     * printers, 2 all printers.
     */
    const PRINTER_LEVELS = ['0', '1', '2'];

    /**
     * The table and id column of each type exists() answers for.
     */
    private const EXISTS_COLUMNS = [
        'printer' => ['printers', 'pID'],
        'software' => ['software', 'swID']
    ];

    /**
     * Resolves the ordered snapin list for each host.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [snapinID, ...] in run order. EVERY host id
     *               passed in is a key, with an empty array when it has
     *               nothing. A missing key would be indistinguishable from
     *               "resolved to nothing" at the call site, and the two want
     *               opposite handling.
     * @throws \RuntimeException on any query failure
     */
    public static function resolveSnapins(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $resolved = [];
        $direct = [];
        $rows = self::_rows(
            'SELECT `saHostID`, `saSnapinID` FROM `snapinAssoc` '
            . 'WHERE `saHostID` IN (' . implode(',', $hostIDs) . ') '
            . 'ORDER BY `saHostID`, `saSequence`, `saID`'
        );
        foreach ($rows as $row) {
            $direct[(int)$row['saHostID']][] = (int)$row['saSnapinID'];
        }

        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gsaGroupID`, `gsaSnapinID` FROM `groupSnapinAssoc` '
                . 'WHERE `gsaGroupID` IN (' . implode(',', $groupIDs) . ') '
                . 'ORDER BY `gsaSequence`, `gsaID`'
            );
            foreach ($rows as $row) {
                $byGroup[(int)$row['gsaGroupID']][] = (int)$row['gsaSnapinID'];
            }
        }
        $ordered = self::_orderedGroupIDs($groupIDs);
        // Tiers three and four: the bundles the host and its groups grant.
        $grants = self::_bundleGrants($hostIDs, $groupsByHost, $ordered);
        $items = self::_bundleItems($grants, BundleItem::TYPE_SNAPIN);

        foreach ($hostIDs as $hostID) {
            $out = $direct[$hostID] ?? [];
            $seen = array_flip($out);
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $snapinID) {
                    if (isset($seen[$snapinID])) {
                        continue;
                    }
                    $seen[$snapinID] = true;
                    $out[] = $snapinID;
                }
            }
            foreach ($grants[$hostID] ?? [] as $grant) {
                foreach ($items[$grant['bundleID']] ?? [] as $item) {
                    if (isset($seen[$item['id']])) {
                        continue;
                    }
                    $seen[$item['id']] = true;
                    $out[] = $item['id'];
                }
            }
            $resolved[$hostID] = $out;
        }

        return $resolved;
    }

    /**
     * Resolves the ordered software set for each host: the same shape and
     * rule as resolveSnapins (direct first, then groups in group order,
     * deduplicated), over the software tables (design 0003). Then one
     * enabled entry per backend and package, the first in that order
     * (_onePerPackage(), GH-2129). The ids of resolveSoftwareDetail().
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [softwareID, ...]; every host id is a key
     * @throws \RuntimeException on any query failure
     */
    public static function resolveSoftware(array $hostIDs)
    {
        $resolved = [];
        foreach (self::resolveSoftwareDetail($hostIDs) as $hostID => $list) {
            $resolved[$hostID] = array_column($list, 'id');
        }
        return $resolved;
    }

    /**
     * Resolves each host's software set, with each entry's state override
     * and the link it came from (GH-2129).
     *
     * An entry's position is set by its first link: the host's own links
     * first, then each group's in group order, then the host's bundles, then
     * each group's bundles (#2707). Its state is the first state
     * SET along that same order: the host's own link if it says 'present'
     * or 'absent', else the first group link that does. A link with no
     * state (NULL, or any value other than those two) has no opinion and
     * does not hide a group's. 'state' is null when no link sets one.
     * 'groupID' is the link that set the state (0 = the host), or the
     * first link when none did. For a bundle link it is the grantor (0 =
     * the host granted the bundle). 'bundleID' is the bundle of that same
     * link, 0 for a direct link. 'effective' is the state that applies: the
     * override, else the entry's own swState.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [['id' => softwareID, 'state' => string|null,
     *               'groupID' => int, 'bundleID' => int,
     *               'effective' => string], ...] in run
     *               order; every host id is a key
     * @throws \RuntimeException on any query failure
     */
    public static function resolveSoftwareDetail(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $resolved = [];
        $direct = [];
        $rows = self::_rows(
            'SELECT `swaHostID`, `swaSoftwareID`, `swaState` FROM `softwareAssoc` '
            . 'WHERE `swaHostID` IN (' . implode(',', $hostIDs) . ') '
            . 'ORDER BY `swaHostID`, `swaSequence`, `swaID`'
        );
        foreach ($rows as $row) {
            $direct[(int)$row['swaHostID']][] = [
                'id' => (int)$row['swaSoftwareID'],
                'state' => Software::linkState($row['swaState']),
                'groupID' => 0,
                'bundleID' => 0
            ];
        }

        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gswaGroupID`, `gswaSoftwareID`, `gswaState` '
                . 'FROM `groupSoftwareAssoc` '
                . 'WHERE `gswaGroupID` IN (' . implode(',', $groupIDs) . ') '
                . 'ORDER BY `gswaSequence`, `gswaID`'
            );
            foreach ($rows as $row) {
                $groupID = (int)$row['gswaGroupID'];
                $byGroup[$groupID][] = [
                    'id' => (int)$row['gswaSoftwareID'],
                    'state' => Software::linkState($row['gswaState']),
                    'groupID' => $groupID,
                    'bundleID' => 0
                ];
            }
        }
        $ordered = self::_orderedGroupIDs($groupIDs);
        // Tiers three and four: the bundles the host and its groups grant.
        $grants = self::_bundleGrants($hostIDs, $groupsByHost, $ordered);
        $items = self::_bundleItems($grants, BundleItem::TYPE_SOFTWARE);

        foreach ($hostIDs as $hostID) {
            $out = $direct[$hostID] ?? [];
            // softwareID => its position in $out.
            $seen = array_flip(array_column($out, 'id'));
            $links = [];
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $link) {
                    $links[] = $link;
                }
            }
            // The host's bundles, then each group's, as grants are ordered.
            foreach ($grants[$hostID] ?? [] as $grant) {
                foreach ($items[$grant['bundleID']] ?? [] as $item) {
                    $links[] = [
                        'id' => $item['id'],
                        'state' => Software::linkState($item['state']),
                        'groupID' => $grant['groupID'],
                        'bundleID' => $grant['bundleID']
                    ];
                }
            }
            foreach ($links as $link) {
                if (!isset($seen[$link['id']])) {
                    $seen[$link['id']] = count($out);
                    $out[] = $link;
                    continue;
                }
                // Already placed by an earlier link that set no state:
                // a link with no state has no opinion, so this later
                // link's state applies, and it is the source. The
                // position stays where the first link put it.
                $at = $seen[$link['id']];
                if (null === $out[$at]['state'] && null !== $link['state']) {
                    $out[$at]['state'] = $link['state'];
                    $out[$at]['groupID'] = $link['groupID'];
                    $out[$at]['bundleID'] = $link['bundleID'];
                }
            }
            $resolved[$hostID] = $out;
        }

        return self::_onePerPackage($resolved);
    }

    /**
     * The key two software entries share when the agent treats them as one
     * package. _onePerPackage() keeps one enabled entry per key on a host.
     * Public so the Software Overview counts the same way.
     *
     * An empty backend is the column default, Chocolatey
     * (Software::DEFAULT_BACKEND). Chocolatey and WinGet package ids are
     * case-insensitive; Flatpak and Snap ids are compared exactly.
     *
     * @param mixed $backend the stored swBackend
     * @param mixed $package the stored swPackage
     *
     * @return string backend."\0".package
     */
    public static function packageKey($backend, $package)
    {
        $backend = strtolower(trim((string)$backend));
        if ('' === $backend) {
            $backend = Software::DEFAULT_BACKEND;
        }
        $package = trim((string)$package);
        if ('choco' === $backend || 'winget' === $backend) {
            $package = strtolower($package);
        }
        return $backend . "\0" . $package;
    }

    /**
     * Keeps one enabled entry per package in each host's resolved list.
     *
     * Two entries can name the same backend and package: only the entry
     * name is unique. Without this, a host that got "everything" Present
     * from a group and a second "everything" entry set Absent directly was
     * sent both, and the agent installed and removed it on every drift
     * pass (GH-2129). The list is already in precedence order -- direct
     * rows first, then groups in group order -- so the first enabled entry
     * for a package is the one that applies, and later ones are dropped.
     *
     * A disabled entry claims nothing and stays in the list: it is not
     * sent (Agent\SoftwareSet::desired), so it must not hide an enabled
     * entry for the same package. An id with no software row also stays,
     * for the caller to skip as it already does.
     *
     * Every kept link also gets 'effective': its override ('state') or,
     * when that is null, the entry's own swState ('' when the entry has no
     * software row).
     *
     * @param array $resolved hostID => [['id' => softwareID, ...], ...] in
     *                        precedence order
     *
     * @return array the same shape, with shadowed entries removed and
     *               'effective' added to each link
     * @throws \RuntimeException on a failed software read
     */
    private static function _onePerPackage(array $resolved)
    {
        $ids = [];
        foreach ($resolved as $list) {
            foreach ($list as $link) {
                $ids[$link['id']] = true;
            }
        }
        if (count($ids) < 1) {
            return $resolved;
        }
        // softwareID => backend."\0".package, for ENABLED entries only. An
        // id with no key here claims nothing and is always kept.
        $enabledKey = [];
        // softwareID => the entry's own swState, for every row read.
        $swState = [];
        $rows = self::_rows(
            'SELECT `swID`, `swBackend`, `swPackage`, `swEnabled`, `swState` '
            . 'FROM `software` '
            . 'WHERE `swID` IN (' . implode(',', array_keys($ids)) . ')'
        );
        foreach ($rows as $row) {
            $swState[(int)$row['swID']] = (string)$row['swState'];
            if (!(int)$row['swEnabled']) {
                continue;
            }
            $enabledKey[(int)$row['swID']] = self::packageKey(
                $row['swBackend'],
                $row['swPackage']
            );
        }
        foreach ($resolved as $hostID => $list) {
            $claimed = [];
            $kept = [];
            foreach ($list as $link) {
                $id = $link['id'];
                if (isset($enabledKey[$id])) {
                    if (isset($claimed[$enabledKey[$id]])) {
                        continue;
                    }
                    $claimed[$enabledKey[$id]] = true;
                }
                $link['effective'] = $link['state'] ?? ($swState[$id] ?? '');
                $kept[] = $link;
            }
            $resolved[$hostID] = $kept;
        }
        return $resolved;
    }

    /**
     * Resolves the printer list and default printer for each host.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => ['printers' => [printerID, ...],
     *               'default' => printerID|null]. Every host id passed in is
     *               a key; see resolveSnapins() for why.
     * @throws \RuntimeException on any query failure
     */
    public static function resolvePrinters(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $resolved = [];
        $direct = [];
        $directDefault = [];
        $rows = self::_rows(
            'SELECT `paHostID`, `paPrinterID`, `paIsDefault` '
            . 'FROM `printerAssoc` '
            . 'WHERE `paHostID` IN (' . implode(',', $hostIDs) . ') '
            . 'ORDER BY `paHostID`, `paID`'
        );
        foreach ($rows as $row) {
            $hostID = (int)$row['paHostID'];
            $printerID = (int)$row['paPrinterID'];
            $direct[$hostID][] = $printerID;
            // Schema 426 made paIsDefault a tinyint(1), so it now carries
            // 0 or 1 like gpaIsDefault below and is read the same way. It
            // was a varchar(2) carrying '1', '0' and '' -- a 1.5-origin
            // column that predated booleans-are-tinyint -- and the upgrade
            // normalizes the empty string to 0 before retyping.
            if ((int)$row['paIsDefault'] > 0
                && !isset($directDefault[$hostID])
            ) {
                $directDefault[$hostID] = $printerID;
            }
        }

        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        $groupDefault = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gpaGroupID`, `gpaPrinterID`, `gpaIsDefault` '
                . 'FROM `groupPrinterAssoc` '
                . 'WHERE `gpaGroupID` IN (' . implode(',', $groupIDs) . ') '
                . 'ORDER BY `gpaID`'
            );
            foreach ($rows as $row) {
                $groupID = (int)$row['gpaGroupID'];
                $printerID = (int)$row['gpaPrinterID'];
                $byGroup[$groupID][] = $printerID;
                if ((int)$row['gpaIsDefault'] > 0
                    && !isset($groupDefault[$groupID])
                ) {
                    $groupDefault[$groupID] = $printerID;
                }
            }
        }
        $ordered = self::_orderedGroupIDs($groupIDs);
        // Tiers three and four: the bundles the host and its groups grant.
        $grants = self::_bundleGrants($hostIDs, $groupsByHost, $ordered);
        $items = self::_bundleItems($grants, BundleItem::TYPE_PRINTER);

        foreach ($hostIDs as $hostID) {
            $out = $direct[$hostID] ?? [];
            $seen = array_flip($out);
            // A host-direct default wins outright. Otherwise the default
            // comes from the FIRST group in the resolved order that names
            // one -- same precedence as the list itself, so an admin who can
            // predict the order can predict the default.
            $default = $directDefault[$hostID] ?? null;
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $printerID) {
                    if (isset($seen[$printerID])) {
                        continue;
                    }
                    $seen[$printerID] = true;
                    $out[] = $printerID;
                }
                if (null === $default && isset($groupDefault[$groupID])) {
                    $default = $groupDefault[$groupID];
                }
            }
            // A bundle printer joins the list and never sets the default.
            foreach ($grants[$hostID] ?? [] as $grant) {
                foreach ($items[$grant['bundleID']] ?? [] as $item) {
                    if (isset($seen[$item['id']])) {
                        continue;
                    }
                    $seen[$item['id']] = true;
                    $out[] = $item['id'];
                }
            }
            $resolved[$hostID] = ['printers' => $out, 'default' => $default];
        }

        return $resolved;
    }

    /**
     * Resolves the client certificates of each host (#4440, ADR 0073): the
     * host's own grants, then its groups', then those of the bundles it and
     * its groups and hardware model grant. Each certificate once. A
     * certificate list has no order and no default.
     *
     * Membership needs no right: the right was asked when the grant was made.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [certificateID, ...]. Every host id passed in
     *               is a key; see resolveSnapins() for why.
     * @throws \RuntimeException on any query failure, so that a failed read
     *                           never gives a shorter list
     */
    public static function resolveCertificates(array $hostIDs)
    {
        return array_map('array_keys', self::certificateSources($hostIDs));
    }

    /**
     * The certificates of resolveCertificates(), in its order, each with
     * every grant that gives it. The host tab shows these, so that it and the
     * agent read one resolution.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [certificateID => [['groupID' => int,
     *               'bundleID' => int], ...]]. Both are 0 for the host's own
     *               grant. A bundle grant of the host or its hardware model
     *               has groupID 0.
     * @throws \RuntimeException on any query failure
     */
    public static function certificateSources(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $direct = [];
        $rows = self::_rows(
            'SELECT `caHostID`, `caCertificateID` FROM `certificateAssoc` '
            . 'WHERE `caHostID` IN (' . implode(',', $hostIDs) . ') '
            . 'ORDER BY `caID`'
        );
        foreach ($rows as $row) {
            $direct[(int)$row['caHostID']][] = (int)$row['caCertificateID'];
        }
        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gcaGroupID`, `gcaCertificateID` FROM `groupCertificateAssoc` '
                . 'WHERE `gcaGroupID` IN (' . implode(',', $groupIDs) . ') '
                . 'ORDER BY `gcaID`'
            );
            foreach ($rows as $row) {
                $byGroup[(int)$row['gcaGroupID']][] = (int)$row['gcaCertificateID'];
            }
        }
        $ordered = self::_orderedGroupIDs($groupIDs);
        $grants = self::_bundleGrants($hostIDs, $groupsByHost, $ordered);
        $items = self::_bundleItems($grants, BundleItem::TYPE_CERTIFICATE);

        $resolved = [];
        foreach ($hostIDs as $hostID) {
            $out = [];
            foreach ($direct[$hostID] ?? [] as $id) {
                $out[$id][] = ['groupID' => 0, 'bundleID' => 0];
            }
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $id) {
                    $out[$id][] = ['groupID' => $groupID, 'bundleID' => 0];
                }
            }
            foreach ($grants[$hostID] ?? [] as $grant) {
                foreach ($items[$grant['bundleID']] ?? [] as $item) {
                    $out[$item['id']][] = [
                        'groupID' => $grant['groupID'],
                        'bundleID' => $grant['bundleID']
                    ];
                }
            }
            $resolved[$hostID] = $out;
        }

        return $resolved;
    }

    /**
     * The printer level a host with no level of its own gets.
     *
     * FOG_CLIENT_PRINTERMANAGER_DEFAULT_LEVEL (schema step 459). A value
     * outside 0-2 reads as 0, the level that changes nothing on the machine.
     *
     * @return int 0, 1 or 2
     */
    public static function printerLevelDefault()
    {
        $default = (string)self::getSetting(
            'FOG_CLIENT_PRINTERMANAGER_DEFAULT_LEVEL'
        );

        return in_array($default, self::PRINTER_LEVELS, true)
            ? (int)$default
            : 0;
    }

    /**
     * The printer level a host runs at.
     *
     * The level is the host's own, never a group grant. A host can be in
     * several groups, and a grant only adds; it cannot overrule. Level 2
     * also removes printers, so "highest group wins" would let joining a
     * group strip printers from a machine.
     *
     * So it resolves like a module (GH-1972) without the group tier:
     *
     *   host stores 0, 1 or 2   the host's level. Beats the default.
     *   anything else ('')      not set: the server default.
     *
     * '' is what the column holds on a host nobody set a level on. 1.5 never
     * wrote one at creation, so upgraded hosts keep '' or the value someone
     * saved. With the default at 0 every host resolves as before.
     *
     * @param mixed $stored the host's `hostPrinterLevel`
     *
     * @return int 0, 1 or 2
     */
    public static function resolvePrinterLevel($stored)
    {
        $stored = trim((string)$stored);

        return in_array($stored, self::PRINTER_LEVELS, true)
            ? (int)$stored
            : self::printerLevelDefault();
    }

    /**
     * Resolves the enabled module list for each host.
     *
     * MODULES ARE THE THIRD DECLARATIVE GRANT, and they are not shaped like
     * the other two. A snapin or a printer is a thing a host either has or
     * does not; a module is a switch, and a host is allowed to hold it OFF
     * against every group that grants it. So this is a tiered answer, not a
     * two-tier union:
     *
     *   host row, msState = 0   the host says OFF. Beats everything.
     *   host row, msState = 1   the host says ON.
     *   group grant             any group the host is in says ON.
     *   module default          `modules`.`default` = 1 says ON.
     *   otherwise               OFF.
     *
     * Lowest tier wins, and only the host is allowed to say OFF. A group
     * grant is presence-only -- `groupModuleAssoc` has no state column -- so
     * two groups can only ever union and can never contradict each other.
     * That is the whole reason the table is shaped that way: "this group
     * says disable, that one says enable, which wins?" is a question with no
     * defensible answer, so the schema refuses to let it be asked.
     *
     * WHY THE MODULE DEFAULT IS A TIER (GH-1972, ADR 0038 amendment). A
     * host with no row for a module has said nothing, so "Not set" follows
     * `modules`.`default`. The default used to be copied into a host's rows
     * once, at creation, and "nothing anywhere" was OFF. Changing a default
     * therefore never reached an existing host, and a host left "Not set"
     * was off. Resolving the default at read time fixes both, and creation
     * no longer stamps rows.
     *
     * WHY THAT IS SAFE AT UPGRADE. Before group grants, a host's rows in
     * `moduleStatusByHost` WERE its enabled set, and 1.5 turned a module off
     * by deleting the row. On an upgraded install a missing row therefore
     * meant OFF, and a default tier would switch those modules on across the
     * fleet. Schema step 443 writes an explicit OFF row for every host and
     * default module that has neither a row nor a group grant, so every
     * host keeps the state it has today.
     *
     * WHY msState CAN BE TRUSTED NOW. It was a varchar(1) that only ever
     * held '1', because the only writer -- FOGController::addRemItem() --
     * hardcodes it. Schema step 409 makes it the tinyint(1) it always was.
     * A host row that means OFF was new then, and only step 443 or the host
     * Modules tab writes one now.
     *
     * Order is by module id. Modules have no sequence anywhere in the
     * schema -- unlike snapins, nothing runs them in turn -- so the order is
     * for determinism only, and sorting by id keeps it stable across the
     * host-direct and group-granted halves rather than exposing which half a
     * module arrived through.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [moduleID, ...] ascending. Every host id
     *               passed in is a key, with an empty array when it has
     *               nothing; see resolveSnapins() for why.
     * @throws \RuntimeException on any query failure
     */
    public static function resolveModules(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $resolved = [];
        $on = [];
        $off = [];
        $rows = self::_rows(
            'SELECT `msHostID`, `msModuleID`, `msState` '
            . 'FROM `moduleStatusByHost` '
            . 'WHERE `msHostID` IN (' . implode(',', $hostIDs) . ')'
        );
        foreach ($rows as $row) {
            $hostID = (int)$row['msHostID'];
            $moduleID = (int)$row['msModuleID'];
            if ((int)$row['msState'] > 0) {
                $on[$hostID][$moduleID] = true;
                continue;
            }
            $off[$hostID][$moduleID] = true;
        }

        // The default tier. One query per call, not per host. `default` is
        // a reserved word, so it is quoted. `modules` has no active or
        // enabled column; the global switch (FOG_SERVICE_*_ENABLED) is
        // applied by the client paths, not here, same as for grants.
        $defaults = [];
        foreach (self::_rows(
            'SELECT `id` FROM `modules` WHERE `default` = 1'
        ) as $row) {
            $defaults[(int)$row['id']] = true;
        }

        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gmaGroupID`, `gmaModuleID` FROM `groupModuleAssoc` '
                . 'WHERE `gmaGroupID` IN (' . implode(',', $groupIDs) . ')'
            );
            foreach ($rows as $row) {
                $byGroup[(int)$row['gmaGroupID']][] = (int)$row['gmaModuleID'];
            }
        }

        foreach ($hostIDs as $hostID) {
            $out = $on[$hostID] ?? [];
            foreach (array_keys($groupsByHost[$hostID] ?? []) as $groupID) {
                foreach ($byGroup[$groupID] ?? [] as $moduleID) {
                    // The host's OFF is checked here rather than by
                    // subtracting at the end, so a module the host turned
                    // off can never be in $out even momentarily -- there is
                    // no ordering of the two halves that could leak it.
                    if (isset($off[$hostID][$moduleID])) {
                        continue;
                    }
                    $out[$moduleID] = true;
                }
            }
            foreach ($defaults as $moduleID => $unused) {
                // Same OFF check as the grants: a host's own OFF row beats
                // the default.
                if (isset($off[$hostID][$moduleID])) {
                    continue;
                }
                $out[$moduleID] = true;
            }
            $ids = array_keys($out);
            sort($ids);
            $resolved[$hostID] = $ids;
        }

        return $resolved;
    }
    /**
     * Resolves the power-management SCHEDULES for each host.
     *
     * ADR 0038. Host-direct `powerManagement` rows unioned with the grants of
     * every group the host belongs to, in the order decision 6 sets.
     *
     * SCHEDULES ONLY -- `pmOndemand` rows are excluded, and that is not a
     * filter for convenience. An on-demand row is an immediate shutdown,
     * reboot or wake that the client consumes and deletes on its next
     * check-in: it is a task, acting on the membership at the moment it was
     * created, and it has no group-granted counterpart to union with. There
     * is no `gpmOndemand` column for the same reason.
     *
     * EVERY ACTION IS RETURNED, `wol` included, and the caller filters. Two
     * very different consumers read these rows -- the FOG client, which runs
     * shutdown and reboot itself on a Quartz cron, and TaskScheduler, which
     * sends the magic packet for `wol` because a sleeping machine cannot ask
     * for anything. Filtering here would mean two resolvers, and two orderings
     * that drift; the same reasoning the class docblock gives for there being
     * one of these at all.
     *
     * THE IDENTITY OF A SCHEDULE IS ITS CRON PLUS ITS ACTION, which is what
     * deduplication keys on. That is the same key `powerManagement`.`cron` and
     * `groupPowerManagement`.`gpmCron` are unique on, and it is the only key
     * that means anything: two rows saying "reboot at 03:00" are one
     * instruction however many places they arrived from, and running the
     * second would reboot a machine that had just come back up.
     *
     * @param array $hostIDs the hosts to resolve for
     *
     * @return array hostID => [['cron' => string, 'action' => string], ...].
     *               Every host id passed in is a key, with an empty array when
     *               it has nothing; see resolveSnapins() for why.
     * @throws \RuntimeException on any query failure
     */
    public static function resolvePowerManagement(array $hostIDs)
    {
        $hostIDs = self::_ids($hostIDs);
        if (count($hostIDs) < 1) {
            return [];
        }
        $resolved = [];
        $direct = [];
        $rows = self::_rows(
            'SELECT `pmHostID`, `pmMin`, `pmHour`, `pmDom`, `pmMonth`, '
            . '`pmDow`, `pmAction` FROM `powerManagement` '
            . 'WHERE `pmHostID` IN (' . implode(',', $hostIDs) . ') '
            // `= 0` rather than `<> 1`: the column is NOT NULL DEFAULT 0, so
            // there is no third state to be careful about, and an explicit
            // equality is what an index can use.
            . 'AND `pmOndemand` = 0 '
            . 'ORDER BY `pmHostID`, `pmID`'
        );
        foreach ($rows as $row) {
            $direct[(int)$row['pmHostID']][] = self::_schedule($row, 'pm');
        }

        list($groupsByHost, $groupIDs) = self::_membership($hostIDs);
        $byGroup = [];
        if (count($groupIDs) > 0) {
            $rows = self::_rows(
                'SELECT `gpmGroupID`, `gpmMin`, `gpmHour`, `gpmDom`, '
                . '`gpmMonth`, `gpmDow`, `gpmAction` '
                . 'FROM `groupPowerManagement` '
                . 'WHERE `gpmGroupID` IN (' . implode(',', $groupIDs) . ') '
                . 'ORDER BY `gpmID`'
            );
            foreach ($rows as $row) {
                $byGroup[(int)$row['gpmGroupID']][] = self::_schedule(
                    $row,
                    'gpm'
                );
            }
        }
        $ordered = self::_orderedGroupIDs($groupIDs);

        foreach ($hostIDs as $hostID) {
            $out = [];
            $seen = [];
            foreach ($direct[$hostID] ?? [] as $schedule) {
                $key = $schedule['cron'] . '|' . $schedule['action'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $schedule;
            }
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $schedule) {
                    $key = $schedule['cron'] . '|' . $schedule['action'];
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $out[] = $schedule;
                }
            }
            $resolved[$hostID] = $out;
        }

        return $resolved;
    }

    /**
     * Joins five cron fields into the one expression everything else reads.
     *
     * PUBLIC because it is the only implementation. The host table and the
     * group table must format the same five fields identically -- the
     * deduplication key in resolvePowerManagement() is the formatted string,
     * so a stray space would make one schedule look like two and run it twice
     * -- and the group page's grid has to show the admin the same expression
     * the client will be given. GroupPowerManagement::getCron() calls this
     * rather than repeating it.
     *
     * `-1` for the weekday becomes `7`. FOG's cron picker writes 0 to 6, with
     * Sunday as 0, but a hand-entered `-1` means Sunday, and Quartz, which the
     * client schedules against, will not take it. FOGCron reads `-1` as
     * Sunday too, so the server and the client agree.
     * Client\PM::json() normalized it inline and nothing else did, which is
     * how the server-side WOL path came to disagree with the client one.
     *
     * THE is_numeric() GUARD IS A BUG FIX, not defensive padding. The inline
     * version read `if ($dow < 0)`, and on PHP 8 `'*' < 0` is TRUE: comparing
     * a non-numeric string with a number casts the NUMBER to string, and '*'
     * (42) sorts below '0' (48). So every schedule with a wildcard weekday --
     * which is every daily schedule anyone has ever set -- was handed to the
     * client as `... 7`, meaning Sundays only. On PHP 7.4 the same expression
     * is false, because that version cast the string to int instead, so the
     * defect appeared when a server was upgraded past PHP 8 and nothing about
     * FOG changed. Verified both ways, 2026-09-01.
     *
     * @param string $min   the minute field
     * @param string $hour  the hour field
     * @param string $dom   the day-of-month field
     * @param string $month the month field
     * @param string $dow   the day-of-week field
     *
     * @return string the five-field cron expression
     */
    public static function cronExpression($min, $hour, $dom, $month, $dow)
    {
        $dow = trim((string)$dow);
        if (is_numeric($dow) && (int)$dow < 0) {
            $dow = 7;
        }

        return sprintf(
            '%s %s %s %s %s',
            trim((string)$min),
            trim((string)$hour),
            trim((string)$dom),
            trim((string)$month),
            $dow
        );
    }

    /**
     * Turns one schedule row into a cron expression and an action.
     *
     * @param array  $row    the row, as an associative array
     * @param string $prefix the column prefix, `pm` or `gpm`
     *
     * @return array ['cron' => string, 'action' => string]
     */
    private static function _schedule(array $row, $prefix)
    {
        return [
            'cron' => self::cronExpression(
                $row[$prefix . 'Min'],
                $row[$prefix . 'Hour'],
                $row[$prefix . 'Dom'],
                $row[$prefix . 'Month'],
                $row[$prefix . 'Dow']
            ),
            'action' => (string)$row[$prefix . 'Action']
        ];
    }

    /**
     * Reads group membership for a set of hosts.
     *
     * Straight off `groupMembers`, for the transitive-filter reason in the
     * class docblock: a membership read that goes through a manager drops
     * every host with no primary MAC.
     *
     * @param array $hostIDs the hosts, already sanitized
     *
     * @return array [hostID => [groupID => true], [groupID, ...]]
     * @throws \RuntimeException on any query failure
     */
    private static function _membership(array $hostIDs)
    {
        $byHost = [];
        $groupIDs = [];
        $rows = self::_rows(
            'SELECT `gmHostID`, `gmGroupID` FROM `groupMembers` '
            . 'WHERE `gmHostID` IN (' . implode(',', $hostIDs) . ')'
        );
        foreach ($rows as $row) {
            $groupID = (int)$row['gmGroupID'];
            $byHost[(int)$row['gmHostID']][$groupID] = true;
            $groupIDs[$groupID] = true;
        }

        return [$byHost, array_keys($groupIDs)];
    }

    /**
     * Reads the bundles the hardware model of each host grants it (#3178).
     *
     * The one query for the model arm of _bundleGrants(), and for the host
     * Bundles tab, so the two cannot disagree. A host gets a grant when it
     * holds the model and the grant names no OS (NULL) or the OS of the
     * host's image. A host with no image has no OS, so it never matches a
     * grant that names one. Grants of one model come in `hmbaID` order. A
     * bundle that the host or a group also grants is not removed here:
     * _bundleGrants() does that.
     *
     * @param array $hostIDs the hosts
     *
     * @return array hostID => [['bundleID' => int, 'modelID' => int], ...]
     * @throws \RuntimeException on any query failure
     */
    public static function modelBundleGrants(array $hostIDs)
    {
        $hostIDs = array_values(
            array_filter(
                array_map('intval', $hostIDs),
                static function ($id) {
                    return $id > 0;
                }
            )
        );
        if (count($hostIDs) < 1) {
            return [];
        }
        $out = [];
        $rows = self::_rows(
            'SELECT h.`hostID`, a.`hmbaBundleID`, a.`hmbaModelID` '
            . 'FROM `hosts` h '
            . 'INNER JOIN `hardwareModelBundleAssoc` a '
            . 'ON a.`hmbaModelID` = h.`hostHardwareModelID` '
            . 'LEFT JOIN `images` i ON i.`imageID` = h.`hostImage` '
            . 'WHERE h.`hostID` IN (' . implode(',', $hostIDs) . ') '
            . 'AND (a.`hmbaOSID` IS NULL OR a.`hmbaOSID` = i.`imageOSID`) '
            . 'ORDER BY h.`hostID`, a.`hmbaID`'
        );
        foreach ($rows as $row) {
            $out[(int)$row['hostID']][] = [
                'bundleID' => (int)$row['hmbaBundleID'],
                'modelID' => (int)$row['hmbaModelID']
            ];
        }
        return $out;
    }

    /**
     * Reads the bundles each host gets, in resolved order (#2707).
     *
     * The host's own grants first (`bundleAssoc`, by sequence then id), then
     * each of its groups' (`groupBundleAssoc`, by sequence then id), groups
     * in $ordered order, then the grants of the host's hardware model
     * (`hardwareModelBundleAssoc`, by id; #3178), with groupID 0 as for a
     * host grant. One query per table for the whole host set. A bundle
     * granted twice to one host keeps its first position.
     *
     * @param array $hostIDs     the hosts, already sanitized
     * @param array $groupsByHost [hostID => [groupID => true]] from
     *                            _membership()
     * @param array $ordered      the host's groups, from _orderedGroupIDs()
     *
     * @return array hostID => [['bundleID' => int, 'groupID' => int], ...]
     *               where groupID is the grantor, 0 for the host
     * @throws \RuntimeException on any query failure
     */
    private static function _bundleGrants(
        array $hostIDs,
        array $groupsByHost,
        array $ordered
    ) {
        $direct = [];
        $rows = self::_rows(
            'SELECT `baHostID`, `baBundleID` FROM `bundleAssoc` '
            . 'WHERE `baHostID` IN (' . implode(',', $hostIDs) . ') '
            . 'ORDER BY `baHostID`, `baSequence`, `baID`'
        );
        foreach ($rows as $row) {
            $direct[(int)$row['baHostID']][] = (int)$row['baBundleID'];
        }
        $byGroup = [];
        if (count($ordered) > 0) {
            $rows = self::_rows(
                'SELECT `gbaGroupID`, `gbaBundleID` FROM `groupBundleAssoc` '
                . 'WHERE `gbaGroupID` IN (' . implode(',', $ordered) . ') '
                . 'ORDER BY `gbaSequence`, `gbaID`'
            );
            foreach ($rows as $row) {
                $byGroup[(int)$row['gbaGroupID']][] = (int)$row['gbaBundleID'];
            }
        }
        // A model's grants (#3178): the hosts of the model, whose image has
        // the OS a grant names (NULL names any). A host with no image has no
        // OS, so it never matches a grant that names one.
        $byModel = [];
        foreach (self::modelBundleGrants($hostIDs) as $hostID => $list) {
            foreach ($list as $grant) {
                $byModel[$hostID][] = $grant['bundleID'];
            }
        }
        $grants = [];
        foreach ($hostIDs as $hostID) {
            $seen = [];
            $list = [];
            foreach ($direct[$hostID] ?? [] as $bundleID) {
                if (isset($seen[$bundleID])) {
                    continue;
                }
                $seen[$bundleID] = true;
                $list[] = ['bundleID' => $bundleID, 'groupID' => 0];
            }
            foreach ($ordered as $groupID) {
                if (!isset($groupsByHost[$hostID][$groupID])) {
                    continue;
                }
                foreach ($byGroup[$groupID] ?? [] as $bundleID) {
                    if (isset($seen[$bundleID])) {
                        continue;
                    }
                    $seen[$bundleID] = true;
                    $list[] = [
                        'bundleID' => $bundleID,
                        'groupID' => $groupID
                    ];
                }
            }
            foreach ($byModel[$hostID] ?? [] as $bundleID) {
                if (isset($seen[$bundleID])) {
                    continue;
                }
                $seen[$bundleID] = true;
                $list[] = ['bundleID' => $bundleID, 'groupID' => 0];
            }
            if (count($list) > 0) {
                $grants[$hostID] = $list;
            }
        }

        return $grants;
    }

    /**
     * Reads the items of one type for every bundle in a set of grants.
     *
     * ONE query for all bundles, ordered by sequence then id.
     *
     * @param array  $grants _bundleGrants() result
     * @param string $type   one of BundleItem::TYPES
     *
     * @return array bundleID =>[['id' => itemID, 'state' => mixed], ...]
     * @throws \InvalidArgumentException when $type is not a bundle item type
     * @throws \RuntimeException on any query failure
     */
    private static function _bundleItems(array $grants, $type)
    {
        // $type is written into the SQL below, so only a known one passes.
        if (!in_array($type, BundleItem::TYPES, true)) {
            throw new \InvalidArgumentException(
                'Unknown bundle item type: ' . (string)$type
            );
        }
        $bundleIDs = [];
        foreach ($grants as $list) {
            foreach ($list as $grant) {
                $bundleIDs[$grant['bundleID']] = true;
            }
        }
        $items = [];
        if (count($bundleIDs) < 1) {
            return $items;
        }
        $rows = self::_rows(
            'SELECT `biBundleID`, `biItemID`, `biState` FROM `bundleItems` '
            . 'WHERE `biBundleID` IN (' . implode(',', array_keys($bundleIDs)) . ') '
            . "AND `biType` = '" . $type . "' "
            . 'ORDER BY `biSequence`, `biID`'
        );
        foreach ($rows as $row) {
            $items[(int)$row['biBundleID']][] = [
                'id' => (int)$row['biItemID'],
                'state' => $row['biState']
            ];
        }

        return $items;
    }

    /**
     * Puts group ids into the one order every resolution uses.
     *
     * Factored out so the snapin list, the printer list and the default
     * printer are ordered by ONE piece of code. Decision 6 is a promise about
     * what an admin sees, and a promise implemented three times is a promise
     * that stops holding somewhere without anything failing.
     *
     * @param array $groupIDs the groups to order, already sanitized
     *
     * @return array the ids, ordered
     * @throws \RuntimeException on any query failure
     */
    private static function _orderedGroupIDs(array $groupIDs)
    {
        if (count($groupIDs) < 1) {
            return [];
        }
        $rows = self::_rows(
            'SELECT `groupID` FROM `groups` '
            . 'WHERE `groupID` IN (' . implode(',', $groupIDs) . ') '
            // groupID last, and kept even though the manifest declares
            // groupName UNIQUE. It costs one clause, and it is the
            // difference between a resolver that is deterministic and one
            // that is deterministic as long as an index nobody re-checks is
            // still there. roles.rName is the precedent for the manifest and
            // the disk disagreeing; schema step 401 exists because of it.
            . 'ORDER BY `groupOrder`, `groupName`, `groupID`'
        );
        $ordered = [];
        foreach ($rows as $row) {
            $ordered[] = (int)$row['groupID'];
        }

        return $ordered;
    }

    /**
     * Whether an item's row exists, for a caller that could not load it.
     *
     * A resolved list can name a deleted item (a bundle can hold one), and
     * that one is skipped. An item that exists but was not read must not be
     * skipped: the client can remove what is not on the list. Ask only for
     * an item that was not found, so a normal request runs no extra query.
     *
     * @param string $type 'printer' or 'software'
     * @param int    $id   the item id
     *
     * @return bool
     * @throws \InvalidArgumentException for any other type
     * @throws \RuntimeException when the read failed
     */
    public static function exists(string $type, int $id): bool
    {
        if (!isset(self::EXISTS_COLUMNS[$type])) {
            throw new \InvalidArgumentException(
                sprintf('Unknown item type: %s', $type)
            );
        }
        list($table, $column) = self::EXISTS_COLUMNS[$type];
        $rows = self::_rows(
            "SELECT `$column` FROM `$table` WHERE `$column` = $id"
        );

        return count($rows) > 0;
    }

    /**
     * Runs a read and returns its rows, or throws.
     *
     * PDODB::query() does NOT throw by default -- it records the message on
     * ->error and hands the object back, so an unchecked caller reads a
     * successful-looking empty result out of a failed query. That is the
     * exact shape decision 9 forbids here, so every read goes through this.
     *
     * The check comes AFTER the fetch, so that one check covers both halves
     * of the read: fetch() records its own failure on ->error and keeps the
     * one query() set. FOGController::load() does the same.
     *
     * @param string $sql the statement to run
     *
     * @return array the rows, as associative arrays
     * @throws \PDOException when the query or the fetch failed
     */
    private static function _rows($sql)
    {
        $res = self::$DB->query($sql);
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (false !== $res->error) {
            // The agent routes and the legacy client answer the generic text.
            throw self::statementRefused('Assignment resolution failed: ');
        }

        return (array)$rows;
    }

    /**
     * Sanitizes an id list.
     *
     * @param array $ids the ids
     *
     * @return array positive ints, deduplicated, renumbered
     */
    private static function _ids(array $ids)
    {
        return array_values(
            array_unique(
                array_filter(
                    array_map('intval', $ids),
                    function ($id) {
                        return $id > 0;
                    }
                )
            )
        );
    }
}
