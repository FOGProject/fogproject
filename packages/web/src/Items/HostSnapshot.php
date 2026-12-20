<?php
/**
 * Recovery policy for host configuration and associations.
 *
 * PHP version 7.4+
 *
 * @category HostSnapshot
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;

/** Host policy for the generic row engine. */
class HostSnapshot extends FOGBase
{
    // An allowlist keeps future credential and task columns out of the bin.
    private const FIELDS = [
        'hostID', 'hostName', 'hostDesc', 'hostIP', 'hostImage', 'hostBuilding',
        'hostCreateDate', 'hostLastDeploy', 'hostCreateBy', 'hostPrinterLevel',
        'hostSoftwareLevel', 'hostKernelArgs', 'hostKernel', 'hostDevice',
        'hostInit', 'hostPending', 'hostExitBios', 'hostExitEfi', 'hostEnforce',
        'hostArchID', 'hostHardwareModelID', 'hostHardwareModelManual',
        'hostSiteScopeID'
    ];

    // Host FK first, then the optional other parent and its scope node.
    private const LINKS = [
        'siteHostMembers' => ['shmHostID', 'shmSiteID', 'sites', 'siteID', 'site'],
        'hostMAC' => ['hmHostID'],
        'inventory' => ['iHostID'],
        'hostAutoLogOut' => ['haloHostID'],
        'groupMembers' => ['gmHostID', 'gmGroupID', 'groups', 'groupID', 'group'],
        'snapinAssoc' => ['saHostID', 'saSnapinID', 'snapins', 'sID', 'snapin'],
        'printerAssoc' => ['paHostID', 'paPrinterID', 'printers', 'pID', 'printer'],
        'moduleStatusByHost' => ['msHostID', 'msModuleID', 'modules', 'id', 'module'],
        'softwareAssoc' => ['swaHostID', 'swaSoftwareID', 'software', 'swID', 'software'],
        'bundleAssoc' => ['baHostID', 'baBundleID', 'bundles', 'bID', 'bundle']
    ];

    private const FOREIGN_KEYS = [
        'hostImage' => ['images', 'imageID', 'image'],
        'hostArchID' => ['architectures', 'archID', 'architecture'],
        'hostHardwareModelID' => ['hardwareModels', 'hwmID', 'hardwaremodel'],
        'hostSiteScopeID' => ['networkScopes', 'nsID', 'networkscope']
    ];

    private const RUNTIME = [
        'tasks' => ['taskHostID'],
        'snapinJobs' => ['sjHostID'],
        'scheduledTasks' => ['stGroupHostID', 'stIsGroup' => 0],
        'nfsFailures' => ['nfHostID'],
        'powerManagement' => ['pmHostID']
    ];

    /** Captures only qualified host configuration, plus counts of discarded work. */
    public static function capture(array $row)
    {
        $id = (int)$row['hostID'];
        if (!Authorization::objectInScope('host', $id)) {
            throw new \RuntimeException(_('The host is outside your sites.'), 403);
        }
        $tables = [];
        foreach (self::LINKS as $table => $definition) {
            $tables[$table] = RowSnapshot::matching($table, [$definition[0] => $id]);
        }
        $omitted = [];
        foreach (self::RUNTIME as $table => $definition) {
            $column = $definition[0];
            unset($definition[0]);
            $rows = RowSnapshot::matching($table, [$column => $id] + $definition);
            if ($rows) {
                $omitted[$table] = count($rows);
            }
            if ('snapinJobs' === $table) {
                foreach ($rows as $job) {
                    $count = count(RowSnapshot::matching('snapinTasks', ['stJobID' => $job['sjID']]));
                    if ($count) {
                        $omitted['snapinTasks'] = ($omitted['snapinTasks'] ?? 0) + $count;
                    }
                }
            }
        }
        return RowSnapshot::encode('hosts', array_intersect_key($row, array_flip(self::FIELDS)), $tables, $omitted);
    }

    /** Tests the archived scope independently of any live row using the ID. */
    public static function inScope(array $snapshot)
    {
        if (Authorization::can('*')) {
            return true;
        }
        $actor = (int)(self::$FOGUser ? self::$FOGUser->get('id') : 0);
        if ($actor < 1) {
            return false;
        }
        $sites = array_column((array)($snapshot['tables']['siteHostMembers'] ?? []), 'shmSiteID');
        if (!$sites && !SiteScope::sitesInUse()) {
            return true;
        }
        return SiteScope::isUnscoped($actor)
            || (bool)array_intersect($sites, SiteScope::userSiteIDs($actor));
    }

    /** Restores the host and those links whose other parent is still usable. */
    public static function restore($id, $name, array $snapshot)
    {
        $row = $snapshot['root']['row'] ?? [];
        if (($snapshot['version'] ?? null) !== 1 || ($snapshot['root']['table'] ?? '') !== 'hosts'
            || (int)($row['hostID'] ?? 0) !== $id || ($row['hostName'] ?? null) !== $name
        ) {
            throw new \RuntimeException(_('The host snapshot is incomplete or invalid.'), 409);
        }
        $report = ['skipped' => [], 'defaultOff' => [], 'omitted' => $snapshot['omitted'] ?? []];
        $row = array_intersect_key($row, array_flip(self::FIELDS));
        foreach (self::FOREIGN_KEYS as $column => list($table, $key, $node)) {
            $owner = (int)($row[$column] ?? 0);
            if ($owner && !self::_parent($table, $key, $node, $owner, $report)) {
                if ('hostSiteScopeID' === $column) {
                    throw new \RuntimeException(_('The saved host network scope is unavailable.'), 409);
                }
                $row[$column] = null;
                if ('hostHardwareModelID' === $column) {
                    $row['hostHardwareModelManual'] = 0;
                }
            }
        }
        foreach (['hostID' => $id, 'hostName' => $name] as $column => $value) {
            $existing = RowSnapshot::matching('hosts', [$column => $value]);
            if ($existing) {
                throw new \RuntimeException(
                    sprintf(_('The original host ID or name conflicts with live host #%d.'), $existing[0]['hostID']),
                    409
                );
            }
        }
        RowSnapshot::insert('hosts', $row);
        foreach (self::LINKS as $table => $definition) {
            foreach ($snapshot['tables'][$table] ?? [] as $link) {
                if ((int)($link[$definition[0]] ?? 0) !== $id) {
                    throw new \RuntimeException(_('The snapshot contains an invalid host assignment.'), 409);
                }
                if (isset($definition[1])) {
                    list(, $foreign, $ownerTable, $ownerKey, $node) = $definition;
                    $owner = (int)$link[$foreign];
                    if (!self::_parent($ownerTable, $ownerKey, $node, $owner, $report)) {
                        continue;
                    }
                }
                if ('hostMAC' === $table) {
                    $existing = RowSnapshot::matching($table, ['hmMAC' => $link['hmMAC']]);
                    if ($existing) {
                        throw new \RuntimeException(
                            sprintf(_('A saved MAC address already belongs to live host #%d.'), $existing[0]['hmHostID']),
                            409
                        );
                    }
                }
                if ('printerAssoc' === $table) {
                    $link['paAppliedAt'] = null;
                    $link['paError'] = '';
                }
                RowSnapshot::insert($table, $link);
            }
        }
        if (!Authorization::objectInScope('host', $id)) {
            throw new \RuntimeException(_('The restored host would be outside your sites.'), 403);
        }
        return $report;
    }

    /** Locks an existing parent and reports dependencies that cannot be used. */
    private static function _parent($table, $key, $node, $id, array &$report)
    {
        if (!RowSnapshot::matching($table, [$key => $id])) {
            $report['skipped'][] = ['type' => $node, 'id' => $id, 'reason' => 'missing'];
            return false;
        }
        if (!Authorization::objectInScope($node, $id)
            || ('site' === $node && !self::inScope(['tables' => ['siteHostMembers' => [['shmSiteID' => $id]]]]))
        ) {
            $report['skipped'][] = ['type' => $node, 'id' => $id, 'reason' => 'scope'];
            return false;
        }
        return true;
    }
}
