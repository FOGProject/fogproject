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

use FOG\Assign\CertificateGrants;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\SchemaReconciler;
use FOG\Util\WimEdition;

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
        'hostSiteScopeID',
        // Without it a restored host has no origin and leaves the Remote FOG
        // export (#3089).
        'hostExportOrigin'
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
        'bundleAssoc' => ['baHostID', 'baBundleID', 'bundles', 'bID', 'bundle'],
        'certificateAssoc' => ['caHostID', 'caCertificateID', 'certificates', 'certID', 'certificate']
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
        $tables = RowSnapshot::captureTables($id, array_map(static function (array $relation) {
            return $relation[0];
        }, self::LINKS));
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
        // Agent-reported state goes with the host and is not restored: the
        // agent sends it again. Count it, so the restore report names it.
        foreach (self::agentStateTables(self::_installedKeys()) as $table => $columns) {
            foreach ($columns as $column) {
                $count = self::_countRows($table, $column, $id);
                if ($count) {
                    $omitted[$table] = ($omitted[$table] ?? 0) + $count;
                }
            }
        }
        return RowSnapshot::encode('hosts', array_intersect_key($row, array_flip(self::FIELDS)), $tables, $omitted);
    }

    /**
     * The core tables an installed CASCADE key removes with a host, less
     * the tables this policy restores or counts as runtime work. Plugin
     * tables (a string group) are captured by RowSnapshot::captureExtensions().
     * A declared key that is not installed removes nothing, so it is skipped.
     *
     * @param array $installed SchemaReconciler::constraintSnapshot()
     *
     * @return array table => host key columns
     */
    public static function agentStateTables(array $installed)
    {
        $known = self::LINKS + self::RUNTIME;
        $tables = [];
        foreach (SchemaReconciler::constraints() as $relation) {
            if ('hosts' !== ($relation['parent'] ?? '') || 'CASCADE' !== ($relation['action'] ?? '')
                || empty($relation['enabled']) || is_string($relation['group'] ?? null)
                || isset($known[$relation['child']])
                || 'CASCADE' !== ($installed[strtolower(SchemaReconciler::constraintName($relation))]['action'] ?? '')
            ) {
                continue;
            }
            $tables[$relation['child']][] = $relation['column'];
        }
        return $tables;
    }

    /** The installed foreign keys, read on the delete connection. */
    private static function _installedKeys()
    {
        $installed = SchemaReconciler::constraintSnapshot();
        if (null === $installed) {
            throw new \PDOException('Unable to read installed host constraints');
        }
        return $installed;
    }

    /** Counts the host rows a CASCADE key is about to remove. */
    private static function _countRows($table, $column, $id)
    {
        $query = self::$DB->query(
            'SELECT COUNT(*) AS `c` FROM `' . $table . '` WHERE `' . $column . '` = :id',
            [],
            [':id' => (int)$id]
        );
        if (false !== $query->error) {
            throw new \PDOException('Unable to count host state rows');
        }
        $rows = (array)$query->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return (int)($rows[0]['c'] ?? 0);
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
        // Runtime work and agent-reported state get separate report lines.
        $omitted = (array)($snapshot['omitted'] ?? []);
        $runtime = array_intersect_key($omitted, self::RUNTIME + ['snapinTasks' => true]);
        $report = [
            'skipped' => [],
            'defaultOff' => [],
            'omitted' => $runtime,
            'omittedState' => array_diff_key($omitted, $runtime)
        ];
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
                    Authorization::objectInScope('host', (int)$existing[0]['hostID'])
                        ? sprintf(_('The original host ID or name conflicts with live host #%d.'), $existing[0]['hostID'])
                        : _('The original host ID or name is already in use.'),
                    409
                );
            }
        }
        RowSnapshot::insert('hosts', $row);
        RowSnapshot::restoreTables(
            $id,
            // A copy from before #4440 has no certificate grants.
            ($snapshot['tables'] ?? []) + ['certificateAssoc' => []],
            array_map(static function (array $relation) {
                return $relation[0];
            }, self::LINKS),
            static function ($table, array $link) use (&$report) {
                return self::_prepareLink($table, $link, $report);
            }
        );
        if (!Authorization::objectInScope('host', $id)) {
            throw new \RuntimeException(_('The restored host would be outside your sites.'), 403);
        }
        return $report;
    }

    /** Applies host-specific parent, MAC and printer rules to a dependent row. */
    private static function _prepareLink($table, array $link, array &$report)
    {
        $definition = self::LINKS[$table];
        if (isset($definition[1])) {
            list(, $foreign, $ownerTable, $ownerKey, $node) = $definition;
            if (!self::_parent($ownerTable, $ownerKey, $node, (int)$link[$foreign], $report)) {
                return null;
            }
        }
        if ('hostMAC' === $table) {
            $existing = RowSnapshot::matching($table, ['hmMAC' => $link['hmMAC']]);
            if ($existing) {
                $owner = (int)$existing[0]['hmHostID'];
                throw new \RuntimeException(
                    Authorization::objectInScope('host', $owner)
                        ? sprintf(_('A saved MAC address already belongs to live host #%d.'), $owner)
                        : _('A saved MAC address is already in use.'),
                    409
                );
            }
        }
        if ('printerAssoc' === $table) {
            $link['paAppliedAt'] = null;
            $link['paError'] = '';
        }
        // A restore is a grant of a certificate too (#4440). The row is
        // inserted in this transaction, after this record.
        $granted = CertificateGrants::restoring($table, $link, 'hosts');
        if (null !== $granted['skip']) {
            $report['skipped'][] = $granted['skip'];
            return null;
        }
        CertificateGrants::record($granted['changes']);
        return $link;
    }

    /** Locks an existing parent and reports dependencies that cannot be used. */
    private static function _parent($table, $key, $node, $id, array &$report)
    {
        if (!RowSnapshot::matching($table, [$key => $id])) {
            $report['skipped'][] = ['type' => $node, 'id' => $id, 'reason' => 'missing'];
            return false;
        }
        if (!Authorization::objectInScope($node, $id)
            || ('site' === $node && !self::_siteInScope($id))
            // A host gets an edition only with its owner in scope too (#3571).
            || ('image' === $node && !WimEdition::mayGive((int)$id))
        ) {
            $report['skipped'][] = ['type' => $node, 'id' => $id, 'reason' => 'scope'];
            return false;
        }
        return true;
    }

    /** Checks whether the actor can reattach the host to this specific site. */
    private static function _siteInScope($id)
    {
        if (Authorization::can('*')) {
            return true;
        }
        $actor = (int)self::$FOGUser->get('id');
        return SiteScope::isUnscoped($actor) || in_array($id, SiteScope::userSiteIDs($actor), true);
    }

}
